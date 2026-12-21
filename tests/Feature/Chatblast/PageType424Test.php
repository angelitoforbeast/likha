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
        $this->assertSame('appointments', $used['gen_business_name']);
        $this->assertSame('appointments', $used['gen_business_services']);
        $this->assertArrayNotHasKey('business_name', $used, 'no field named like a company column');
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

    public function test_424_a_new_column_has_a_used_for_and_adding_the_name_again_never_changes_it(): void
    {
        $this->actingAs($this->user());
        $this->postJson('/chatbot/pages-api/column', ['name' => 'Clinic Note', 'used_for' => 'appointments'])->assertOk()->assertJsonPath('used_for', 'appointments');
        $this->postJson('/chatbot/pages-api/column', ['name' => 'Promo Code', 'used_for' => 'orders'])->assertOk();
        $this->postJson('/chatbot/pages-api/column', ['name' => 'Branch Note'])->assertOk();
        $f = app(ChatbotFields::class);
        $this->assertSame(['appointments', 'orders', 'both'], [$f->usedFor('clinic_note'), $f->usedFor('promo_code'), $f->usedFor('branch_note')]);
        // Amendment 424-1: a name typed again is the same column, unchanged (the answer says it exists).
        $this->postJson('/chatbot/pages-api/column', ['name' => 'Branch Note', 'used_for' => 'appointments'])->assertOk()
            ->assertJsonPath('exists', true)->assertJsonPath('used_for', 'both');
        $this->assertSame('both', app(ChatbotFields::class)->usedFor('branch_note'));
        $this->postJson('/chatbot/pages-api/column', ['name' => 'Bad', 'used_for' => 'shop'])->assertStatus(422);
        $used = array_column($this->getJson('/chatbot/pages-api/page?page=2002')->json('fields'), 'used_for', 'key');
        $this->assertSame('appointments', $used['clinic_note']);
        $this->assertSame('orders', $used['promo_code']);
    }

    public function test_424_1_only_the_set_up_roles_change_a_columns_used_for_with_the_explicit_change(): void
    {
        $this->actingAs($this->user());
        $this->postJson('/chatbot/pages-api/column', ['name' => 'Branch Note'])->assertOk();
        // The explicit change: a CEO or Owner (the set-up roles) changes an existing column.
        $this->postJson('/chatbot/pages-api/column', ['name' => 'Branch Note', 'used_for' => 'appointments', 'change' => true])->assertOk()->assertJsonPath('used_for', 'appointments');
        $this->assertSame('appointments', app(ChatbotFields::class)->usedFor('branch_note'));
        $this->postJson('/chatbot/pages-api/column', ['name' => 'No Such Column', 'used_for' => 'orders', 'change' => true])->assertStatus(422);
        $this->postJson('/chatbot/pages-api/column', ['name' => 'Price', 'used_for' => 'both', 'change' => true])->assertStatus(422);
        $this->assertSame('orders', app(ChatbotFields::class)->usedFor('price'), 'a built-in field keeps its own');

        // Another role with the screen may add a column but not change one.
        Artisan::call('migrate', ['--path' => 'database/migrations/2026_05_18_140000_create_nav_links_and_visibility_tables.php']);
        $db = \Illuminate\Support\Facades\DB::table('nav_links');
        $link = $db->where('route_url', '/chatblast')->value('id') ?? $db->insertGetId(['key' => 'chatblast', 'label' => 'Chatblast', 'route_url' => '/chatblast', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('nav_link_role_visibility')->insert(['nav_link_id' => $link, 'role' => 'Data Encoder', 'is_visible' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->user('Data Encoder', 'enc@example.test'));
        $this->getJson('/chatbot/pages-api/list')->assertOk();
        $this->postJson('/chatbot/pages-api/column', ['name' => 'Branch Note', 'used_for' => 'orders', 'change' => true])->assertForbidden()
            ->assertJsonPath('error', 'Only the CEO or Owner can change what a column is used for.');
        $this->assertSame('appointments', app(ChatbotFields::class)->usedFor('branch_note'));
    }

    public function test_424_1_used_for_is_each_companys_own(): void
    {
        $this->actingAs($this->user());
        \App\Support\Company::as('likha', fn () => $this->postJson('/chatbot/pages-api/column', ['name' => 'Branch Note', 'used_for' => 'appointments'])->assertOk());
        $f = fn (string $co) => \App\Support\Company::as($co, fn () => app(ChatbotFields::class)->usedFor('branch_note'));
        $this->assertSame('appointments', $f('likha'));
        $this->assertSame('both', $f('incepxion'), 'Incepxion keeps its own (Both)');
        \App\Support\Company::as('likha', fn () => $this->postJson('/chatbot/pages-api/column', ['name' => 'Branch Note', 'used_for' => 'orders', 'change' => true])->assertOk());
        $this->assertSame('orders', $f('likha'));
        $this->assertSame('both', $f('incepxion'));
        \App\Support\Company::as('incepxion', fn () => $this->postJson('/chatbot/pages-api/column', ['name' => 'Branch Note', 'used_for' => 'appointments', 'change' => true])->assertOk());
        $this->assertSame(['orders', 'appointments'], [$f('likha'), $f('incepxion')]);
        $this->assertNull(\Illuminate\Support\Facades\DB::table('app_settings')->where('key', ChatbotFields::USED_FOR_SETTING)->value('value'), 'never one row for the whole server');
    }

    public function test_424_1_a_company_column_named_like_a_generate_input_stays_its_column(): void
    {
        $this->actingAs($this->user());
        $this->postJson('/chatbot/pages-api/column', ['name' => 'Business Name'])->assertOk()->assertJsonPath('key', 'business_name');
        $this->postJson('/chatbot/pages-api/column', ['name' => 'Gen Business Name'])->assertStatus(422);
        app(PageSettings::class)->set('Page Dos', 'chatbot', 'business_name', 'Our own column');
        $f = app(ChatbotFields::class);
        $this->assertContains('business_name', array_column($f->columns(), 'key'), 'a grid column');
        $this->assertSame('both', $f->usedFor('business_name'));
        foreach (['1001', '2002'] as $id) {
            $used = array_column($this->getJson('/chatbot/pages-api/page?page=' . $id)->json('fields'), 'used_for', 'key');
            $this->assertSame('both', $used['business_name'] ?? null, 'shown on page ' . $id);
        }
        // Generate never writes it as the business name: that is gen_business_name.
        $form = ['business_name' => 'Glow Spa', 'services' => 'Facial - 60 min - 1200', 'language' => 'Taglish'];
        $token = $this->postJson('/chatbot/pages-api/generate', ['page' => '2002', 'form' => $form])->assertOk()->json('token');
        $g = collect($this->getJson('/chatbot/pages-api/generate-status?token=' . $token)->json('fields'))->keyBy('key');
        $this->assertSame('Glow Spa', $g['gen_business_name']['new']);
        // Spec 456 (was: the own column with a value stays unticked): written by hand only when a person saved it after
        // the page's last Generate; this page was never generated, so it comes ticked like every other field.
        $this->assertTrue($g['business_name']['ticked'], 'not written by hand: the page was never generated');
        // A company column named Promo stays its column on an Appointments page (a name match never hides it).
        $this->postJson('/chatbot/pages-api/column', ['name' => 'Promo'])->assertOk();
        $this->assertSame('both', app(ChatbotFields::class)->usedFor('promo'));
    }

    public function test_424_1_a_type_someone_else_changed_is_a_conflict(): void
    {
        $this->actingAs($this->user());
        // The editor loaded Orders; someone made it Appointments since.
        PageType::set('Page Uno', 'appointments', null);
        $this->postJson('/chatbot/pages-api/save', ['page' => '1001', 'changes' => [], 'page_type' => 'orders', 'page_type_was' => 'orders'])->assertStatus(409)
            ->assertJsonPath('conflicts.0.key', 'page_type')->assertJsonPath('conflicts.0.current', 'Appointments');
        $this->assertSame('appointments', PageType::of('Page Uno'));
        // Force (Save anyway) writes it; the same type as now is no conflict.
        $this->postJson('/chatbot/pages-api/save', ['page' => '1001', 'changes' => [], 'page_type' => 'orders', 'page_type_was' => 'orders', 'force' => true])->assertOk();
        $this->assertSame('orders', PageType::of('Page Uno'));
        $this->postJson('/chatbot/pages-api/save', ['page' => '1001', 'changes' => [], 'page_type' => 'orders', 'page_type_was' => 'appointments'])->assertOk();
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
        $this->assertSame('Glow Spa', $f['gen_business_name']['new']);
        $this->assertSame('Quezon City', $f['gen_business_location']['new']);
        foreach (['price', 'quantity', 'item_name_in_jnt_dashboard', 'product_name', 'who_buys', 'promo', 'promo_code'] as $k) $this->assertArrayNotHasKey($k, $f->all(), $k);
        // Own fields of this type or Both. Spec 456 (was: with a value unticked): the value was not saved by a person after
        // a Generate (the page has none), so it comes ticked too.
        $this->assertTrue($f['clinic_note']['ticked']);
        $this->assertTrue($f['branch_note']['ticked']);
        $this->assertSame('New main_flow', $f['main_flow']['new']);
    }

    public function test_424_an_orders_page_generates_as_before(): void
    {
        $this->actingAs($this->user());
        app(ChatbotFields::class)->add('Clinic Note', 'appointments');
        // Spec 456: an Orders form has a price mode (was: price options).
        $form = ['product_name' => 'Kape', 'price_mode' => 'current', 'current' => ['per_piece' => '399', 'min_qty' => '1', 'shipping_fee' => '0'], 'language' => 'Taglish'];
        $token = $this->postJson('/chatbot/pages-api/generate', ['page' => '1001', 'form' => $form])->assertOk()->json('token');
        $f = collect($this->getJson('/chatbot/pages-api/generate-status?token=' . $token)->json('fields'))->keyBy('key');
        $this->assertStringContainsString('Price: ₱399 for 1 PC (COD, shipping included)', $this->asked[0]['user']);
        $this->assertArrayNotHasKey('clinic_note', $f->all());
        $this->assertArrayNotHasKey('gen_business_name', $f->all());
        $this->assertSame('Kape', $f['product_name']['new']);
    }
}