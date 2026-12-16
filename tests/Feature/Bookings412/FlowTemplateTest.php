<?php

namespace Tests\Feature\Bookings412;

use App\Models\Appointment;
use App\Models\ChatbotFlow;
use App\Services\Bookings\BookingFlow;
use App\Services\Bookings\BookingSettings;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\TableApi;
use App\Services\Chatbot\TableSettings;
use App\Services\Chatbot\TableSources;
use App\Services\Chatbot\TableStepFailed;
use App\Services\Chatbot\WebhookHosts;
use App\Services\Chatbot\WebhookUrl;
use App\Support\Company;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Spec 412 "Booking flow template": the ready-made API sources (internal, the company's own site host trusted, the
 * company's key) and "Create booking flow" (existing step types only, never over a page's flow). The sources are then
 * called the way a table step calls them (TableApi), with the call answered by this app (no network).
 */
class FlowTemplateTest extends BookingTestCase
{
    private const SITE = 'https://book.likha.example';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPage();
        DB::table('app_settings')->updateOrInsert(['key' => 'company.likha.url'], ['value' => self::SITE]);
        Company::flush();
        $this->app->instance(WebhookHosts::class, new class extends WebhookHosts {
            public function __construct()
            {
            }

            public function resolve(string $host): array
            {
                return ['book.likha.example' => ['93.184.216.40']][strtolower($host)] ?? [];
            }
        });
        // A call to the site is answered by this app, as the server would.
        Http::fake(function (ClientRequest $r) {
            $u = parse_url($r->url());
            if (($u['host'] ?? '') !== 'book.likha.example') return Http::response('', 599);
            $res = $this->call($r->method(), $u['path'] . (isset($u['query']) ? '?' . $u['query'] : ''), [], [], [],
                ['HTTP_X_BOOKING_KEY' => $r->header('X-Booking-Key')[0] ?? '', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $r->body());

            return Http::response($res->getContent(), $res->getStatusCode(), ['Content-Type' => 'application/json']);
        });
    }

    private function source(string $id): array
    {
        return Company::as('likha', fn () => app(TableSources::class)->find($id));
    }

    public function test_the_sources_are_made_once_internal_on_the_trusted_site_host_with_the_company_key(): void
    {
        $ids = Company::as('likha', fn () => app(BookingFlow::class)->ensureSources('likha', null));
        $this->assertSame(['open', 'book', 'change'], array_keys($ids));
        Company::as('likha', fn () => $this->assertContains('book.likha.example', app(TableSettings::class)->apiHosts()));
        $key = app(BookingSettings::class)->apiKey('likha');
        $this->assertStringStartsWith('bk_', $key);

        $open = $this->source($ids['open']);
        $this->assertSame(['Bookings: open times', 'GET', true, true, 'X-Booking-Key', $key], [$open['name'], $open['method'], $open['internal'], $open['lookup_only'], $open['auth_header'], $open['secret']]);
        $this->assertSame(self::SITE . '/api/bookings/flow/open-times?q={{value}}', $open['url']);
        $book = $this->source($ids['book']);
        $this->assertContains('preferred_branch', array_column($book['fields'], 'column'), 'the custom field keys of the services');
        $this->assertSame('POST', $this->source($ids['change'])['method']);

        // Again: the same three, not six.
        $again = Company::as('likha', fn () => app(BookingFlow::class)->ensureSources('likha', null));
        $this->assertSame($ids, $again);
        $this->assertCount(3, Company::as('likha', fn () => app(TableSources::class)->all()));
        // Another company does not see them.
        $this->assertSame([], Company::as('incepxion', fn () => app(TableSources::class)->all()));
    }

    public function test_the_sources_book_and_change_through_the_table_step_api(): void
    {
        $ids = Company::as('likha', fn () => app(BookingFlow::class)->ensureSources('likha', null));
        $api = fn (string $k) => new TableApi($this->source($ids[$k]), app(WebhookUrl::class));
        $text = fn (array $v) => array_map(fn ($x) => ['text' => (string) $x], $v);

        Company::as('likha', function () use ($api, $text) {
            $lookup = 'Luna Dental | 2026-12-16 | Cleaning | any';
            $found = $api('open')->find('lookup', $lookup, false, ['times', 'count', 'first', 'date_label']);
            $this->assertSame(1, $found['total']);
            $this->assertSame(['lookup' => $lookup, 'times' => $found['rows'][0]['values']['times'], 'count' => '24', 'first' => '9:00 AM', 'date_label' => 'Wednesday, Dec 16'], $found['rows'][0]['values']);

            $api('book')->insert($text(['page' => 'Luna Dental', 'psid' => '7001', 'customer_name' => 'Isabel Mendoza', 'service' => 'Cleaning', 'date' => '2026-12-16', 'time' => '9:00 AM']));
            $this->assertSame(1, Appointment::count());
            $api('book')->insert($text(['page' => 'Luna Dental', 'psid' => '7002', 'customer_name' => 'Marco Diaz', 'service' => 'Cleaning', 'date' => '2026-12-16', 'time' => '9:00 AM']));
            try {
                $api('book')->insert($text(['page' => 'Luna Dental', 'psid' => '7003', 'customer_name' => 'Ana Cruz', 'service' => 'Cleaning', 'date' => '2026-12-16', 'time' => '9:00 AM']));
                $this->fail('both doctors are booked at 9:00');
            } catch (TableStepFailed $e) {
                $this->assertSame('The API answered HTTP 409: That time was just taken. Pick another time.', $e->getMessage(), 'the failed port knows why');
            }

            $this->assertSame('updated', $api('change')->write('update', 'psid', '7001', $text(['page' => 'Luna Dental', 'action' => 'cancel', 'reason' => 'Sick'])));
            $this->assertSame('cancelled', Appointment::where('psid', '7001')->value('status'));
            try {
                $api('change')->write('update', 'psid', '9999', $text(['page' => 'Luna Dental', 'action' => 'cancel']));
                $this->fail('no booking');
            } catch (TableStepFailed $e) {
                $this->assertSame('No row found', $e->getMessage());
            }
        });
    }

    public function test_create_booking_flow_links_a_published_flow_and_never_replaces_one(): void
    {
        $flow = Company::as('likha', fn () => app(BookingFlow::class)->create('likha', self::PAGE, null));
        $this->assertNotNull($flow->published_at);
        $this->assertSame('Booking – Luna Dental', $flow->name);
        $this->assertSame($flow->id, app(BookingFlow::class)->pageFlow(self::PAGE)?->id, 'linked to the page');
        Company::as('likha', function () use ($flow) {
            $this->assertSame($flow->graph, FlowGraph::clean($flow->graph), 'a valid graph');
            $this->assertNull(FlowGraph::publishProblems($flow->graph), 'its sources are the company\'s');
        });
        $types = array_unique(array_column($flow->graph['nodes'], 'type'));
        sort($types);
        $this->assertSame(['ai', 'condition', 'get_row', 'insert_row', 'send', 'start'], $types, 'existing step types only');
        $this->assertStringContainsString('Cleaning, Filling', json_encode($flow->graph), 'the page\'s services in the instructions');
        $this->assertStringContainsString('Dr. Sofia Reyes, Dr. Carlo Lim', json_encode($flow->graph), 'and its staff');

        // Amendment 412-2: the customer fields the flow saves, and the booking takes them.
        $saved = array_values(array_filter(array_map(fn ($n) => $n['config']['save_to'] ?? null, $flow->graph['nodes'])));
        foreach (['booking_date', 'booking_service', 'booking_staff', 'customer_phone', 'booking_time', 'booking_preferred_branch', 'booking_payment_method'] as $f) {
            $this->assertContains(\App\Services\Chatbot\ChatbotVars::norm($f), $saved, 'saved as the editor names it');
        }
        $byId = array_column($flow->graph['nodes'], null, 'id');
        $insert = collect($flow->graph['nodes'])->firstWhere('type', 'insert_row');
        $this->assertSame(['page', 'psid', 'customer_name', 'phone', 'service', 'staff', 'date', 'time', 'preferred_branch', 'payment_method'], array_column($insert['config']['values'], 'column'));
        // Filling's fields are asked only for Filling.
        $ask = collect($flow->graph['nodes'])->first(fn ($n) => ($n['config']['save_to'] ?? '') === 'booking preferred branch');
        $into = collect($flow->graph['edges'])->where('to', $ask['id'])->all();
        $this->assertCount(1, $into);
        $cond = $byId[array_values($into)[0]['from']];
        $this->assertSame('condition', $cond['type']);
        $this->assertSame([['variable' => 'booking_service', 'rule' => 'is', 'value' => 'Filling']], $cond['config']['rows']);

        try {
            Company::as('likha', fn () => app(BookingFlow::class)->create('likha', self::PAGE, null));
            $this->fail('the page has a flow');
        } catch (\App\Services\Bookings\BookingError $e) {
            $this->assertSame('invalid', $e->errorCode);
        }
        $this->assertSame(1, ChatbotFlow::count());

        // A page whose flow is another one keeps it.
        $this->fbPage('Sol Spa', '5002');
        $mine = ChatbotFlow::create(['name' => 'My own flow', 'graph' => ['nodes' => [['id' => 'n1', 'type' => 'start', 'x' => 0, 'y' => 0, 'config' => []]], 'edges' => []]]);
        app(ChatbotPage::class)->link('Sol Spa', $mine, null);
        $this->expectException(\App\Services\Bookings\BookingError::class);
        try {
            Company::as('likha', fn () => app(BookingFlow::class)->create('likha', 'Sol Spa', null));
        } finally {
            $this->assertSame($mine->id, app(BookingFlow::class)->pageFlow('Sol Spa')->id);
        }
    }

    public function test_the_setup_buttons_are_for_the_ceo_and_owner_of_an_appointments_company(): void
    {
        $this->allowIp('likha', '127.0.0.1');
        $ceo = $this->person('likha', 'CEO');
        $staff = $this->person('likha', 'Marketing');
        $this->navAllows('Marketing');

        $this->actingAs($staff)->postJson('/bookings/setup/sources')->assertStatus(403);
        $this->actingAs($staff)->postJson('/bookings/setup/flow', ['page' => self::PAGE])->assertStatus(403);
        $this->actingAs($ceo)->postJson('/bookings/setup/sources')->assertOk()->assertJsonStructure(['sources' => ['open', 'book', 'change']]);
        $key = $this->actingAs($ceo)->postJson('/bookings/setup/api-key')->assertOk()->json('key');
        $this->assertSame($key, $this->source(Company::as('likha', fn () => app(BookingFlow::class)->ensureSources('likha', null))['book'])['secret'], 'the sources take a new key');
        $this->actingAs($ceo)->postJson('/bookings/setup/flow', ['page' => self::PAGE])->assertStatus(201)->assertJsonPath('flow.name', 'Booking – Luna Dental');

        \App\Support\BusinessType::set('likha', 'orders');
        $this->actingAs($ceo)->postJson('/bookings/setup/sources')->assertStatus(404);
    }
}
