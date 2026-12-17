<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\PageGenerateAi;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use App\Support\PageType;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 424: the page type (Orders or Appointments) on the page settings: the list's Type column and filter, the editor's
 * type and its fields by type, the "+ Column" Used for, and Generate by type. The AI is a fake; nothing goes out.
 * Page Uno is an Orders page (the company is Orders); Page Dos is set to Appointments.
 */
class PageType424Test extends ChatblastTestCase
{
    /** @var array<int, array{system: string, user: string}> */
    public array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php', 'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php']]);
        $this->page('Page Uno', '1001');
        $this->page('Page Dos', '2002');
        $s = app(PageSettings::class);
        $s->set('Page Uno', 'chatbot', 'product_name', 'Kape Slim Coffee');
        $s->set('Page Uno', 'chatbot', 'after_order_1', 'Salamat sa order!');
        $s->set('Page Dos', 'chatbot', 'page_type', 'appointments');
        $s->set('Page Dos', 'chatbot', 'after_order_1', 'Salamat sa booking!');

        $test = $this;
        $this->app->instance(PageGenerateAi::class, new class($test) extends PageGenerateAi {
            public function __construct(private PageType424Test $test)
            {
            }

            public function choice(string $page): array
            {
                return ['openai', 'gpt-4.1-mini'];
            }

            public function ask(string $page, string $system, string $user): array
            {
                $this->test->asked[] = compact('system', 'user');
                [$texts, $pics] = array_pad(explode("Pictures to word:", $user), 2, '');
                preg_match_all('/^- ([a-z0-9_]+):/m', $texts, $t);
                preg_match_all('/^- ([a-z0-9_]+):/m', $pics, $p);

                return ['provider' => 'openai', 'model' => 'gpt-4.1-mini', 'tokens_in' => 100, 'tokens_out' => 100, 'ok' => true, 'answer' => [
                    'texts' => array_combine($t[1], array_map(fn ($k) => 'New ' . $k, $t[1])),
                    'images' => array_combine($p[1], array_map(fn ($k) => ['title' => 'T ' . $k, 'sub' => ''], $p[1])),
                ]];
            }
        });
        Http::swap(new Factory());
        Http::preventStrayRequests();
        $n = 0;
        Http::fake(['https://botcake.pro/api/v1/images' => function () use (&$n) {
            $n++;

            return Http::response(['id' => $n, 'url' => 'https://botcake.pro/i/gen-' . $n . '.png', 'folder' => ['id' => 3, 'name' => '2002'], 'width' => 1080, 'height' => 1080, 'bytes' => 1000], 201);
        }]);
        config(['services.image_host.key' => 'ih_test_key']);
    }

    private function list(array $query = []): array
    {
        return $this->getJson('/chatbot/pages-api/list' . ($query ? '?' . http_build_query($query) : ''))->assertOk()->json();
    }

    public function test_424_the_list_has_a_type_column_and_filter(): void
    {
        $this->actingAs($this->user());
        $rows = collect($this->list()['pages'])->keyBy('page');
        $this->assertSame('orders', $rows['Page Uno']['page_type']);
        $this->assertSame('appointments', $rows['Page Dos']['page_type']);
        $this->assertSame(['Page Dos'], array_column($this->list(['f_page_type' => 'appointments'])['pages'], 'page'));
        $this->assertSame(['Page Uno'], array_column($this->list(['f_page_type' => 'orders'])['pages'], 'page'));
        $this->assertSame(['page_type' => 'orders'], $this->list(['f_page_type' => 'orders'])['filters']);
        $this->assertSame([], $this->list(['f_page_type' => 'shop'])['filters'], 'an unknown type is no filter');
        $this->assertSame(['orders' => 'Orders', 'appointments' => 'Appointments'], $this->list()['page_types']);
    }

    public function test_424_the_editor_shows_the_type_and_the_fields_of_that_type_and_saves_a_new_type(): void
    {
        $this->actingAs($this->user());
        $uno = $this->getJson('/chatbot/pages-api/page?page=1001')->assertOk()->json();
        $this->assertSame('orders', $uno['page']['page_type']);
        $used = array_column($uno['fields'], 'used_for', 'key');
        $this->assertSame('orders', $used['price']);
        $this->assertSame('orders', $used['item_name_in_jnt_dashboard']);
        $this->assertSame('both', $used['main_flow']);
        $this->assertSame('both', $used['seq_1']);
        $this->assertSame('appointments', $used['business_name']);
        $this->assertSame('appointments', $used['business_services']);
        $this->assertArrayNotHasKey('page_type', $used, 'the type is no field');
        $this->assertSame('Product', $uno['groups']['product']);
        $this->assertSame('After order 1 text', collect($uno['fields'])->firstWhere('key', 'after_order_1')['label']);

        $dos = $this->getJson('/chatbot/pages-api/page?page=2002')->assertOk()->json();
        $this->assertSame('appointments', $dos['page']['page_type']);
        $this->assertSame(['Services', 'After booking'], [$dos['groups']['product'], $dos['groups']['after_order']]);
        $this->assertSame('After booking 1 text', collect($dos['fields'])->firstWhere('key', 'after_order_1')['label']);
        $this->assertStringContainsString('date and time', collect($dos['fields'])->firstWhere('key', 'fill_up_form')['hint']);
        $this->assertSame('Photos', collect($dos['fields'])->firstWhere('key', 'product_photos')['label']);
        $this->assertSame('Product photos', collect($uno['fields'])->firstWhere('key', 'product_photos')['label']);

        // Overview: a new type, saved with Save (a wrong one is refused, nothing saved).
        $this->postJson('/chatbot/pages-api/save', ['page' => '1001', 'changes' => [], 'page_type' => 'shop'])->assertStatus(422);
        $this->assertSame('orders', PageType::of('Page Uno'));
        $r = $this->postJson('/chatbot/pages-api/save', ['page' => '1001', 'changes' => [], 'page_type' => 'appointments'])->assertOk()->json();
        $this->assertSame(1, $r['saved']);
        $this->assertSame('appointments', $r['editor']['page']['page_type']);
        $this->assertSame('appointments', PageType::of('Page Uno'));
        // The type is no copied value and no grid column.
        $this->assertNotContains('page_type', array_column(app(ChatbotFields::class)->columns(), 'key'));
    }

    public function test_424_a_new_column_has_a_used_for_and_adding_it_again_changes_it(): void
    {
        $this->actingAs($this->user());
        $this->postJson('/chatbot/pages-api/column', ['name' => 'Clinic Note', 'used_for' => 'appointments'])->assertOk();
        $this->postJson('/chatbot/pages-api/column', ['name' => 'Promo Code', 'used_for' => 'orders'])->assertOk();
        $this->postJson('/chatbot/pages-api/column', ['name' => 'Branch Note'])->assertOk();
        $f = app(ChatbotFields::class);
        $this->assertSame(['appointments', 'orders', 'both'], [$f->usedFor('clinic_note'), $f->usedFor('promo_code'), $f->usedFor('branch_note')]);
        $this->postJson('/chatbot/pages-api/column', ['name' => 'Branch Note', 'used_for' => 'appointments'])->assertOk();
        $this->assertSame('appointments', app(ChatbotFields::class)->usedFor('branch_note'));
        $this->postJson('/chatbot/pages-api/column', ['name' => 'Bad', 'used_for' => 'shop'])->assertStatus(422);
        $used = array_column($this->getJson('/chatbot/pages-api/page?page=2002')->json('fields'), 'used_for', 'key');
        $this->assertSame('appointments', $used['clinic_note']);
        $this->assertSame('orders', $used['promo_code']);
    }

    public function test_424_generate_on_an_appointments_page_asks_for_the_business_and_writes_only_its_fields(): void
    {
        $this->actingAs($this->user());
        $fields = app(ChatbotFields::class);
        $fields->add('Promo Code', 'orders');
        $fields->add('Clinic Note', 'appointments');
        $fields->add('Branch Note');
        app(PageSettings::class)->set('Page Dos', 'chatbot', 'branch_note', 'Kept by the team');

        // The Appointments form: the business, not a product.
        $this->postJson('/chatbot/pages-api/generate', ['page' => '2002', 'form' => ['business_name' => '', 'services' => '']])->assertStatus(422)
            ->assertJsonPath('error', 'Fill in the business first.')->assertJsonStructure(['errors' => ['business_name', 'services']]);
        $form = ['business_name' => 'Glow Spa', 'services' => "Facial - 60 min - 1200\nMassage - 90 min - 1500", 'location' => 'Quezon City',
            'hours' => 'Mon-Sat 10 AM - 8 PM', 'selling_points' => 'Licensed therapists', 'language' => 'Taglish'];
        $token = $this->postJson('/chatbot/pages-api/generate', ['page' => '2002', 'form' => $form])->assertOk()->json('token');
        $r = $this->getJson('/chatbot/pages-api/generate-status?token=' . $token)->assertOk()->json();
        $this->assertSame('done', $r['state']);
        $f = collect($r['fields'])->keyBy('key');

        $q = $this->asked[0]['user'];
        $this->assertStringContainsString('Business: Glow Spa', $q);
        $this->assertStringContainsString('Facial - 60 min - 1200', $q);
        $this->assertStringNotContainsString('Price options', $q);
        $this->assertStringContainsString('appointment', $this->asked[0]['system']);
        $this->assertMatchesRegularExpression('/^- fill_up_form: .*preferred date and time/mi', $q);
        $this->assertMatchesRegularExpression('/^- after_order_1: .*booking/m', $q);
        // The business's own values come back as typed; no product field.
        $this->assertSame('Glow Spa', $f['business_name']['new']);
        $this->assertSame('Quezon City', $f['business_location']['new']);
        foreach (['price', 'quantity', 'item_name_in_jnt_dashboard', 'product_name', 'who_buys', 'promo', 'promo_code'] as $k) $this->assertArrayNotHasKey($k, $f->all(), $k);
        // Own fields of this type or Both: empty ticked, with a value unticked.
        $this->assertTrue($f['clinic_note']['ticked']);
        $this->assertFalse($f['branch_note']['ticked']);
        $this->assertSame('New main_flow', $f['main_flow']['new']);
    }

    public function test_424_an_orders_page_generates_as_before(): void
    {
        $this->actingAs($this->user());
        app(ChatbotFields::class)->add('Clinic Note', 'appointments');
        $form = ['product_name' => 'Kape', 'prices' => [['label' => '1 pack', 'price' => '399']], 'language' => 'Taglish'];
        $token = $this->postJson('/chatbot/pages-api/generate', ['page' => '1001', 'form' => $form])->assertOk()->json('token');
        $f = collect($this->getJson('/chatbot/pages-api/generate-status?token=' . $token)->json('fields'))->keyBy('key');
        $this->assertStringContainsString('Price options: 1 pack = PHP 399', $this->asked[0]['user']);
        $this->assertArrayNotHasKey('clinic_note', $f->all());
        $this->assertArrayNotHasKey('business_name', $f->all());
        $this->assertSame('Kape', $f['product_name']['new']);
    }
}