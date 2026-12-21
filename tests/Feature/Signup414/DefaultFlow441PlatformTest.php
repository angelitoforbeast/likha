<?php

namespace Tests\Feature\Signup414;

use App\Models\ChatbotFlow;
use App\Services\Bookings\GenericBookingFlow;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\DefaultFlows;
use App\Services\PageSettings;
use App\Support\BusinessType;
use App\Support\Company;
use App\Support\PageType;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

require_once __DIR__ . '/Signup414TestCase.php';

/**
 * Spec 441, the platform side: /platform/page-defaults is the "Default flow" screen of the platform admins (441-5), on
 * the platform's own host only (amendment 441-1: incepxion.pro; likhaaitech.com is 404 even for a platform admin), and
 * amendment 441-2 puts /platform/companies under the same host rule. The defaults apply to every company's pages
 * (441-4: a Likha page's type is read in Likha, under the Incepxion context). Incepxion is the server's company at
 * https://incepxion.pro, Likha the second one at https://likhaaitech.com; both are Orders companies.
 */
class DefaultFlow441PlatformTest extends Signup414TestCase
{
    private const URL = self::INCEPXION . '/platform/page-defaults';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_17_100000_create_page_settings_table.php',
            'database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php',
            'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
        ], '--force' => true]);
        foreach ([['Luna Skin', '5001', 'likha'], ['Sol Shop', '6001', 'incepxion']] as [$name, $id, $co]) {
            DB::table('page_settings')->insert(['page_name' => $name, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $id,
                'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            $this->tagPage($name, $co);
        }
    }

    private function today(): string
    {
        return now('Asia/Manila')->toDateString();
    }

    private function published(string $name): ChatbotFlow
    {
        $flow = ChatbotFlow::create(['name' => $name, 'graph' => ['nodes' => [['id' => 'n1', 'type' => 'start', 'x' => 0, 'y' => 0, 'config' => []]], 'edges' => []]]);
        DB::table('chatbot_flows')->where('id', $flow->id)->update(['published_at' => now()]);

        return $flow->fresh();
    }

    public function test_441_5_the_platform_admin_sets_schedules_cancels_removes_and_reads_the_history(): void
    {
        $admin = $this->platformAdmin();
        $x = $this->published('Orders main X');
        $y = $this->published('Orders main Y');
        ChatbotFlow::create(['name' => 'Draft only', 'graph' => ['nodes' => [], 'edges' => []]]);
        $this->actingAs($admin);
        $page = $this->get(self::URL)->assertOk();
        $page->assertSee('Default flow')->assertSee('Orders pages')->assertSee('Appointments pages')->assertSee('Effective from')->assertSee('For NEW pages only')
            ->assertSee('Orders main X')->assertDontSee('Draft only')->assertSee('Create generic booking flow')
            ->assertSee('data-platform-menu', false)->assertSee('Companies')
            ->assertDontSee('Default page content')->assertDontSee('Fill-up form');
        $this->get(self::INCEPXION . '/platform/companies')->assertOk()->assertSee('Default flow');

        $tomorrow = now('Asia/Manila')->addDay()->toDateString();
        $this->post(self::URL, ['type' => 'orders', 'flow_id' => $x->id, 'from' => $this->today()])->assertRedirect()->assertSessionHas('success');
        $this->post(self::URL, ['type' => 'orders', 'flow_id' => $y->id, 'from' => $tomorrow])->assertRedirect();
        $list = $this->get(self::URL)->assertOk();
        $list->assertSee('Since ' . $this->today())->assertSee('From ' . $tomorrow)->assertSee('Cancel scheduled')->assertSee('Remove');
        $this->assertSame($x->id, DefaultFlows::inUse('orders')['flow_id']);

        // Cancel the scheduled one, then Remove the one in use; History keeps every change.
        $this->post(self::URL . '/remove', ['type' => 'orders', 'from' => $tomorrow])->assertRedirect()->assertSessionHas('success');
        $this->assertSame([], DefaultFlows::scheduled('orders'));
        $this->post(self::URL . '/remove', ['type' => 'orders', 'from' => $this->today()])->assertRedirect();
        $this->assertNull(DefaultFlows::inUse('orders'));
        $this->get(self::URL)->assertOk()->assertSee('None: new pages get no flow.');
        $history = DefaultFlows::history('orders');
        $this->assertSame([['Orders main Y', 'removed'], ['Orders main X', 'removed']], array_map(fn ($v) => [$v['flow'], $v['state']], $history));
        $this->assertSame($admin->name, $history[0]['saved_by']);
        $this->get(self::URL . '/history?type=orders')->assertOk()->assertSee('History: default flow of Orders pages')->assertSee('Orders main Y')->assertSee('Removed');

        // Refused: a past date, no flow, an unpublished flow, an unknown type; nothing stored.
        $rows = DB::table('page_settings')->where('provider', DefaultFlows::PROVIDER)->count();
        $draft = ChatbotFlow::where('name', 'Draft only')->value('id');
        $this->post(self::URL, ['type' => 'orders', 'flow_id' => $x->id, 'from' => now('Asia/Manila')->subDay()->toDateString()])->assertSessionHasErrors(['default' => 'Effective from: today or a later date.']);
        $this->post(self::URL, ['type' => 'orders', 'flow_id' => '', 'from' => $this->today()])->assertSessionHasErrors(['default' => 'Pick a flow.']);
        $this->post(self::URL, ['type' => 'orders', 'flow_id' => $draft, 'from' => $this->today()])->assertSessionHasErrors('default');
        $this->post(self::URL, ['type' => 'shop', 'flow_id' => $x->id, 'from' => $this->today()])->assertSessionHasErrors('default');
        $this->assertSame($rows, DB::table('page_settings')->where('provider', DefaultFlows::PROVIDER)->count());
    }

    public function test_441_8_create_generic_booking_flow_from_the_screen_once(): void
    {
        $this->actingAs($this->platformAdmin());
        $this->post(self::URL . '/generic-booking-flow')->assertRedirect()->assertSessionHas('success');
        $this->post(self::URL . '/generic-booking-flow')->assertRedirect();
        $this->assertSame(1, ChatbotFlow::where('name', GenericBookingFlow::NAME)->count());
        $flow = GenericBookingFlow::find();
        $this->assertNotNull($flow->published_at);
        $page = $this->get(self::URL)->assertOk();
        $page->assertDontSee('Create generic booking flow')->assertSee('Generic booking flow:')->assertSee('Booking – default');
        $this->post(self::URL, ['type' => 'appointments', 'flow_id' => $flow->id, 'from' => $this->today()])->assertRedirect()->assertSessionHas('success');
        $this->assertSame($flow->id, DefaultFlows::inUse('appointments')['flow_id']);
    }

    public function test_441_5_company_users_cannot_open_or_call_the_screen_and_no_bot_route_reaches_it(): void
    {
        $admin = $this->platformAdmin();
        $x = $this->published('Orders main X');
        $this->assertNull(DefaultFlows::save('orders', $x->id, $this->today(), $admin->id));
        $before = DB::table('page_settings')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        foreach ([['incepxion', 'CEO'], ['incepxion', 'Owner'], ['likha', 'CEO'], ['likha', 'Owner'], ['likha', 'Admin'], ['likha', 'Staff']] as [$co, $role]) {
            $this->actingAs($this->person($co, $role, null, 'Active', $role . ' ' . $co . ' ' . uniqid()));
            $this->get(self::URL)->assertNotFound();
            $this->get(self::URL . '/history?type=orders')->assertNotFound();
            $this->post(self::URL, ['type' => 'orders', 'flow_id' => $x->id, 'from' => $this->today()])->assertNotFound();
            $this->post(self::URL . '/remove', ['type' => 'orders', 'from' => $this->today()])->assertNotFound();
            $this->post(self::URL . '/generic-booking-flow')->assertNotFound();
            $this->signOut();
        }
        $this->get(self::URL)->assertRedirect('/login');
        // On likhaaitech.com: 404 before sign-in too (the host check runs before auth).
        foreach ([self::LIKHA . '/platform/page-defaults', self::LIKHA . '/platform/page-defaults/history?type=orders', self::LIKHA . '/platform/companies'] as $u) $this->get($u)->assertNotFound();
        $this->post(self::LIKHA . '/platform/companies/likha/business-type', ['business_type' => 'orders'])->assertNotFound();
        $this->post(self::LIKHA . '/platform/page-defaults', ['type' => 'orders'])->assertNotFound();
        $this->get(self::INCEPXION . '/platform/companies')->assertRedirect('/login');
        $this->assertEquals($before, DB::table('page_settings')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame(0, ChatbotFlow::where('name', GenericBookingFlow::NAME)->count());
        $uris = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'page-default'))->map(fn ($r) => $r->uri())->values()->all();
        // Spec 456 adds the Generate templates' Save and Reset (same middleware: tested in PlatformGenerate456Test).
        $this->assertSame(['platform/page-defaults', 'platform/page-defaults', 'platform/page-defaults/remove', 'platform/page-defaults/generic-booking-flow',
            'platform/page-defaults/templates', 'platform/page-defaults/templates/reset', 'platform/page-defaults/history'], $uris);
    }

    public function test_amendment_441_1_the_default_flow_screen_answers_on_incepxion_pro_only(): void
    {
        $admin = $this->platformAdmin();
        $x = $this->published('Orders main X');
        $this->actingAs($admin);
        $this->get(self::INCEPXION . '/platform/page-defaults')->assertOk();
        $this->get('https://www.incepxion.pro/platform/page-defaults')->assertOk();
        foreach ([self::LIKHA, 'https://www.likhaaitech.com'] as $host) {
            $this->get($host . '/platform/page-defaults')->assertNotFound();
            $this->get($host . '/platform/page-defaults/history?type=orders')->assertNotFound();
            $this->post($host . '/platform/page-defaults', ['type' => 'orders', 'flow_id' => $x->id, 'from' => $this->today()])->assertNotFound();
            $this->post($host . '/platform/page-defaults/remove', ['type' => 'orders', 'from' => $this->today()])->assertNotFound();
            $this->post($host . '/platform/page-defaults/generic-booking-flow')->assertNotFound();
        }
        $this->assertSame([], DefaultFlows::versions(), 'nothing was saved from likhaaitech.com');
        // The defaults apply to the NEW pages of every company (amendment 441-4); the existing ones are not changed.
        $this->post(self::URL, ['type' => 'orders', 'flow_id' => $x->id, 'from' => $this->today()])->assertRedirect();
        $this->assertNull(Company::as('likha', fn () => app(ChatbotPage::class)->flow('Luna Skin')));
        $this->assertNull(Company::as('incepxion', fn () => app(ChatbotPage::class)->flow('Sol Shop')));
        $this->assertSame($x->id, $this->newPage('Luna Two', '5002', 'likha')?->id);
        $this->assertSame($x->id, $this->newPage('Sol Two', '6002', 'incepxion')?->id);
        // A Likha platform admin on likhaaitech.com: 404 too.
        $this->signOut();
        $this->actingAs($this->platformAdmin('likha', 'likha.admin@example.test'));
        $this->get(self::LIKHA . '/platform/page-defaults')->assertNotFound();
        $this->get(self::INCEPXION . '/platform/page-defaults')->assertOk();
    }

    public function test_amendment_441_2_platform_companies_answers_on_incepxion_pro_only_and_the_bot_route_stays(): void
    {
        $admin = $this->platformAdmin();
        $this->actingAs($admin);
        $this->get(self::INCEPXION . '/platform/companies')->assertOk()->assertSee('data-platform-menu', false);
        $this->post(self::INCEPXION . '/platform/companies/likha/business-type', ['business_type' => 'appointments'])->assertRedirect('/platform/companies');
        $this->assertSame('appointments', BusinessType::of('likha'));
        foreach ([self::LIKHA, 'https://www.likhaaitech.com'] as $host) {
            $r = $this->get($host . '/platform/companies')->assertNotFound();
            $this->assertStringNotContainsString('data-platform-menu', (string) $r->getContent(), 'no platform menu on likhaaitech.com');
            $this->post($host . '/platform/companies/likha/business-type', ['business_type' => 'orders'])->assertNotFound();
            $this->post($host . '/platform/companies/admins', ['email' => 'x@example.test'])->assertNotFound();
            $this->post($host . '/platform/companies/new', ['name' => 'Sneaky Co'])->assertNotFound();
        }
        $this->assertSame('appointments', BusinessType::of('likha'), 'nothing changed from likhaaitech.com');
        // The bot's identity route for business type is not host-bound: it works as today.
        $this->signOut();
        $j = $this->api('POST', 'platform/companies/likha/business-type', ['business_type' => 'orders'], $admin);
        $j->assertOk()->assertJsonPath('company.business_type', 'orders');
        $this->assertSame('orders', BusinessType::of('likha'));
        $bot = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => str_ends_with($r->uri(), 'platform/companies/{company}/business-type') && str_starts_with($r->uri(), 'api/'));
        $this->assertNotNull($bot, 'the identity route is there');
        $this->assertNotContains(\App\Http\Middleware\PlatformHostOnly::class, $bot->gatherMiddleware(), 'not host-bound');
        $web = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'platform/companies/{slug}/business-type');
        $this->assertContains(\App\Http\Middleware\PlatformHostOnly::class, $web->gatherMiddleware());
    }

    /**
     * A page added to $co the way every add path does it (amendment 441-4): isNewPage asked before its first row, then
     * its rows (company tag, Botcake ID, its Type when given), then linkNewPage, under the server's context (Incepxion),
     * as a webhook or a command runs. @return ?ChatbotFlow the flow linked
     */
    private function newPage(string $name, string $id, string $co, ?string $type = null): ?ChatbotFlow
    {
        $new = DefaultFlows::isNewPage($name);
        $this->tagPage($name, $co);
        DB::table('page_settings')->insert(['page_name' => $name, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $id,
            'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        PageSettings::forget($name);
        if ($type !== null) Company::as($co, fn () => $this->assertNull(PageType::set($name, $type, null)));

        return DefaultFlows::linkNewPage($name, $new);
    }

    public function test_441_4_a_new_likha_page_takes_the_default_of_its_type_read_in_likha_under_the_incepxion_context(): void
    {
        $orders = $this->published('Orders default');
        $appts = $this->published('Appointments default');
        $this->assertNull(DefaultFlows::save('orders', $orders->id, $this->today(), null));
        $this->assertNull(DefaultFlows::save('appointments', $appts->id, $this->today(), null));
        $this->assertSame('incepxion', Company::current());
        // A new Likha page set to Appointments in Likha (Likha is an Orders company), linked under Incepxion: Appointments.
        $this->assertSame($appts->id, $this->newPage('Luna Spa', '5003', 'likha', 'appointments')?->id);
        // A new Likha page with no Type: its company's business type (Orders), then Appointments once Likha is one.
        $this->assertSame($orders->id, $this->newPage('Luna Shop', '5004', 'likha')?->id);
        $this->assertNull(BusinessType::set('likha', 'appointments'));
        $this->assertSame($appts->id, $this->newPage('Luna Clinic', '5005', 'likha')?->id);
        $this->assertSame($orders->id, $this->newPage('Sol Store', '6003', 'incepxion')?->id, 'Incepxion is still Orders');
        // The link is the page's own flow from then on: a later type switch does not change it, nor the existing pages.
        Company::as('likha', fn () => $this->assertNull(PageType::set('Luna Spa', 'orders', null)));
        $this->assertSame($appts->id, Company::as('likha', fn () => app(ChatbotPage::class)->flow('Luna Spa'))?->id);
        $this->assertNull(Company::as('likha', fn () => app(ChatbotPage::class)->flow('Luna Skin')));
        // An existing page (it has rows) is never linked.
        $this->assertFalse(DefaultFlows::isNewPage('Luna Skin'));
        $this->assertNull(DefaultFlows::linkNewPage('Luna Skin', DefaultFlows::isNewPage('Luna Skin')));
    }
}
