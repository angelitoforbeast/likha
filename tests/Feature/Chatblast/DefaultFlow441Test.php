<?php

namespace Tests\Feature\Chatblast;

use App\Models\BotcakeChat;
use App\Models\ChatbotFlow;
use App\Models\ChatbotReply;
use App\Models\PageSetting;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\ChatbotRunner;
use App\Services\Chatbot\DefaultFlows;
use App\Services\Chatbot\FlowFields;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\ForbeastPageSetup;
use App\Services\Chatbot\PageValues;
use App\Services\PageSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 441 with amendment 441-4, the page side: a default flow applies to NEW pages only. A page that appears after a
 * default is in use for its type is linked to that flow (ChatbotPage::link, source "default flow (<type>)"), through
 * every path that adds a page; a page that already existed keeps what it has (a page with no flow stays without one),
 * and setting, scheduling or removing a default writes no page row. Page Uno and Page Tres are existing Orders pages
 * (Page Tres has its own flow), Page Dos an existing Appointments page. 437's text defaults are gone (441-7). The day is
 * fixed: 2026-12-20 10:00 Manila.
 */
class DefaultFlow441Test extends ChatblastTestCase
{
    private const DAY = '2026-12-20';
    private const SITE_SECRET = 'site-secret-for-441-tests-z9x8c7';
    private const NEW_TOKEN = 'tok-chatbot-new-441-5t6y7u';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php', 'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php', 'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
            'database/migrations/2026_11_14_100000_add_template_code_to_chatbot_flows.php']]);
        config(['services.chatbot.replies_enabled' => true, 'services.gateway.url' => 'https://forbeast.example.test/api', 'services.forbeast_site.key' => 'fbs_test_key',
            'services.forbeast_site.secret' => self::SITE_SECRET]);
        $this->app->instance(ForbeastPageSetup::class, new class(app(PageSettings::class)) extends ForbeastPageSetup {
            public function connect(string $page, ?int $userId = null): array
            {
                return ['status' => 'ok', 'name' => $page, 'error' => null, 'written' => []];
            }
        });
        $this->travelTo(Carbon::parse(self::DAY . ' 10:00:00', 'Asia/Manila'));
        $this->page('Page Uno', '1001');
        $this->page('Page Dos', '2002');
        $this->page('Page Tres', '3003');
        $s = app(PageSettings::class);
        $s->set('Page Uno', 'chatbot', 'main_flow', 'Own main flow ng Uno');
        $s->set('Page Dos', 'chatbot', 'page_type', 'appointments');
        app(ChatbotPage::class)->link('Page Tres', $this->flow('Tres own flow', 'Own ng Tres: {{last_input}}'));
    }

    /** A published flow that answers one text. */
    private function flow(string $name, string $text, bool $published = true): ChatbotFlow
    {
        $flow = ChatbotFlow::create(['name' => $name, 'graph' => FlowGraph::clean(['nodes' => [['id' => 'n1', 'type' => 'start'],
            ['id' => 'n2', 'type' => 'send', 'config' => ['items' => [['type' => 'text', 'value' => $text]]]]], 'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2']]])]);
        if ($published) DB::table('chatbot_flows')->where('id', $flow->id)->update(['published_at' => now()]);

        return $flow->fresh();
    }

    private function def(string $type, ChatbotFlow $flow, string $from = self::DAY): void
    {
        $this->assertNull(DefaultFlows::save($type, $flow->id, $from, 7), $type);
    }

    private function runs(string $page): ?int
    {
        return app(ChatbotPage::class)->flow($page)?->id;
    }

    /** The page's active chatbot.flow_id row: [flow id, source], or null. */
    private function link(string $page): ?array
    {
        $r = app(PageSettings::class)->pageQuery($page)->where('provider', 'chatbot')->where('key', 'flow_id')->where('active', true)->first();

        return $r ? [(int) $r->plainValue(), $r->source] : null;
    }

    /** One chat in, the engine's reply text out (null: no reply). */
    private function reply(string $page, string $pageId, string $message): ?string
    {
        $before = ChatbotReply::max('id') ?? 0;
        $chat = BotcakeChat::create(['page_id' => $pageId, 'page_name' => $page, 'psid' => '7' . $pageId, 'name' => 'Ana Cruz',
            'message' => $message, 'payload' => [], 'received_at' => now()]);
        app(ChatbotRunner::class)->handle($chat->id);
        $r = ChatbotReply::where('id', '>', $before)->orderBy('id')->first();

        return $r ? (string) ($r->content[0]['text'] ?? '') : null;
    }

    /** Every page_settings row of the pages (all but the defaults' own rows), as stored. */
    private function pageRows(): array
    {
        return DB::table('page_settings')->where('page_name', '!=', DefaultFlows::PAGE)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** A request signed as Forbeast (the site pages API: adopt, import). */
    private function site(string $url, array $body)
    {
        $raw = json_encode($body);
        $ts = time();

        return $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_GATEWAY_TIMESTAMP' => (string) $ts, 'HTTP_X_GATEWAY_TRANSFER' => '77',
            'HTTP_X_GATEWAY_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $ts . '.' . $raw, self::SITE_SECRET)], $raw);
    }

    /** "+ Page" on /chatbot (the Botcake ID and token, the setup checks answered OK by the fake Botcake). */
    private function plusPage(string $name, string $pageId)
    {
        return $this->postJson('/chatbot/pages', ['page_name' => $name, 'page_id' => $pageId, 'token' => self::NEW_TOKEN]);
    }

    public function test_441_4_a_default_changes_no_existing_page_and_a_page_without_a_flow_stays_without_one(): void
    {
        Http::fake(['botcake.io/*' => Http::response(['success' => true])]);
        $before = $this->pageRows();
        $x = $this->flow('Orders default X', 'Default X: {{last_input}}');
        $y = $this->flow('Orders Y', 'y');
        $a = $this->flow('Appointments A', 'a');
        $this->def('orders', $x);
        $this->def('orders', $y);              // saved again for the same date
        $this->def('orders', $x, '2026-12-28');
        $this->def('appointments', $a);
        $this->assertNull(DefaultFlows::remove('orders', '2026-12-28', 7));

        // Existing pages: no flow stays no flow (engine, values API, reply); an own flow stays; nothing written.
        $this->assertSame([null, null, $this->runs('Page Tres')], [$this->runs('Page Uno'), $this->runs('Page Dos'), $this->link('Page Tres')[0]]);
        $this->assertNull(app(FlowFields::class)->pageFlow('Page Uno'));
        $this->assertNull($this->reply('Page Uno', '1001', 'hello'));
        $this->assertSame('Own ng Tres: hi', $this->reply('Page Tres', '3003', 'hi'));
        $this->actingAs($this->user());
        $this->getJson('/chatbot/pages-api/page?page=1001')->assertOk();
        $this->travelTo(Carbon::parse('2026-12-28 09:00:00', 'Asia/Manila'));
        $this->assertNull($this->runs('Page Uno'), 'nor on a later day');
        $this->assertEquals($before, $this->pageRows(), 'saving, replacing, scheduling and removing defaults write no page row');
        $this->assertSame(['removed', 'in_use', 'replaced'], array_column(DefaultFlows::history('orders'), 'state'), 'every change is kept as history');

        // The generic page settings routes neither show nor change the defaults' rows, nor take new ones.
        $this->post('/chatblast/page-settings/' . DefaultFlows::inUse('orders')['id'] . '/deactivate')->assertNotFound();
        $this->getJson('/chatblast/page-settings/history?page_name=_all&provider=page_default&key=orders.flow.20261220')->assertNotFound();
        $this->assertSame(['provider' => 'Default flows are set by the platform admins.'],
            app(PageSettings::class)->validate(DefaultFlows::PAGE, DefaultFlows::PROVIDER, 'orders.flow.20261220', '1', true));
    }

    public function test_441_4_a_new_page_added_with_plus_page_gets_the_default_of_its_type_and_can_change_it(): void
    {
        Http::fake(self::setupOkFakes() + ['botcake.io/*' => Http::response(['success' => true, 'data' => []])]);
        $x = $this->flow('Orders default X', 'Default X: {{last_input}}');
        $this->def('orders', $x);
        $this->actingAs($this->user());

        $this->plusPage('Page Cuatro', '4004')->assertOk();
        $this->assertSame([$x->id, 'default flow (orders)'], $this->link('Page Cuatro'), 'linked as its own flow, through the normal link');
        $this->assertSame('Orders default X', app(PageSettings::class)->get('Page Cuatro', 'chatbot', 'flow'));
        $this->assertSame($x->id, $this->runs('Page Cuatro'));
        $this->assertSame($x->id, app(FlowFields::class)->pageFlow('Page Cuatro')?->id);

        // The owner changes it like any own flow; a later default change does not touch it.
        $mine = $this->flow('Cuatro own', 'mine');
        app(ChatbotPage::class)->link('Page Cuatro', $mine, 7);
        $this->def('orders', $this->flow('Orders Z', 'z'));
        $this->assertSame($mine->id, $this->runs('Page Cuatro'));

        // A page that was on the server before (it has a Botcake ID row) is not new: added with + Page, it gets no flow.
        app(PageSettings::class)->set('Page Cinco', 'botcake', 'page_id', '5005');
        $this->postJson('/chatbot/pages', ['page_name' => 'Page Cinco', 'token' => self::NEW_TOKEN])->assertOk();
        $this->assertNull($this->link('Page Cinco'));
    }

    public function test_441_4_a_refused_plus_page_does_not_make_the_page_existing_and_a_removed_page_added_again_does(): void
    {
        $x = $this->flow('Orders default X', 'x');
        $this->def('orders', $x);
        $this->actingAs($this->user());
        // Refused (the token test fails): the rows are undone, marked; nothing linked.
        Http::fake(['botcake.io/*' => Http::response(['success' => false, 'message' => 'Invalid access token'], 401)]);
        $this->plusPage('Page Seis', '6006')->assertStatus(422);
        $this->assertNull($this->link('Page Seis'));
        $this->assertGreaterThan(0, PageSetting::where('page_name', 'Page Seis')->where('replaced_source', DefaultFlows::UNDONE_ADD)->count());
        $this->assertTrue(DefaultFlows::isNewPage('Page Seis'), 'only undone rows: still a new page');
        // Retried and added: new, so linked.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(self::setupOkFakes() + ['botcake.io/*' => Http::response(['success' => true, 'data' => []])]);
        $this->plusPage('Page Seis', '6006')->assertOk();
        $this->assertSame([$x->id, 'default flow (orders)'], $this->link('Page Seis'));

        // A page that was removed (its rows made inactive) and is added again had rows before: existing, not linked.
        $s = app(PageSettings::class);
        $s->set('Page Siete', 'botcake', 'page_id', '7007');
        $s->set('Page Siete', 'botcake', 'token', 'old-token', true);
        foreach ($s->pageQuery('Page Siete')->where('active', true)->get() as $row) $s->deactivate($row);
        $this->assertFalse(DefaultFlows::isNewPage('Page Siete'));
        $this->plusPage('Page Siete', '7007')->assertOk();
        $this->assertNull($this->link('Page Siete'));
        // Reserved settings pages are never pages.
        $this->assertFalse(DefaultFlows::isNewPage('_all'));
        $this->assertFalse(DefaultFlows::isNewPage('_all@likha'));
    }

    public function test_441_4_a_new_page_from_the_page_settings_grid_the_gateway_adopt_and_a_transfer_import_gets_the_default(): void
    {
        $x = $this->flow('Orders default X', 'x');
        $a = $this->flow('Appointments default A', 'a');
        $this->def('orders', $x);
        $this->def('appointments', $a);
        $this->actingAs($this->user());

        // Page settings (Add, and a first cell): the type written at creation decides.
        $this->post('/chatblast/page-settings', ['page_name' => 'Grid Page', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '8008'])->assertRedirect();
        $this->assertSame([$x->id, 'default flow (orders)'], $this->link('Grid Page'));
        $r = $this->postJson('/chatblast/page-settings/cell', ['page_name' => 'Grid Spa', 'provider' => 'chatbot', 'key' => 'page_type', 'value' => 'appointments']);
        $this->assertSame(200, $r->status(), (string) $r->getContent());
        $this->assertSame([$a->id, 'default flow (appointments)'], $this->link('Grid Spa'));
        // An existing page's next cell links nothing.
        $this->postJson('/chatblast/page-settings/cell', ['page_name' => 'Page Uno', 'provider' => 'chatbot', 'key' => 'price', 'value' => '499'])->assertOk();
        $this->assertNull($this->link('Page Uno'));

        // The gateway (Forbeast's page connect, also for sign-up companies): a page not on this site.
        $this->site('/api/gateway/site/pages/9009/adopt', ['name' => 'Taken Page', 'token' => 'fbp_take_441', 'mode' => 'take'])->assertOk();
        $this->assertSame([$x->id, 'default flow (orders)'], $this->link('Taken Page'));
        $this->assertSame('0', app(PageSettings::class)->get('Taken Page', 'chatbot', 'active'), 'a take still starts Off');
        // An adopt of a page that is here already (by its Meta id) links nothing.
        $this->site('/api/gateway/site/pages/1001/adopt', ['name' => 'Page Uno', 'token' => 'fbp_uno_441', 'mode' => 'take'])->assertOk();
        $this->assertNull($this->link('Page Uno'));
        // A transfer's values: without a flow, the new page gets the default; with one (even none), the transferred one.
        $this->site('/api/gateway/site/pages/9010/import?part=values', ['items' => [['key' => 'name', 'value' => 'Moved Page']]])->assertOk();
        $this->assertSame([$x->id, 'default flow (orders)'], $this->link('Moved Page'));
        $this->site('/api/gateway/site/pages/9011/import?part=values', ['items' => [['key' => 'name', 'value' => 'Moved Bare'], ['key' => 'flow', 'value' => null]]])->assertOk();
        $this->assertNull($this->link('Moved Bare'));
    }

    public function test_441_4_no_default_no_flow_a_scheduled_default_from_its_date_and_the_type_decides(): void
    {
        Http::fake(self::setupOkFakes() + ['botcake.io/*' => Http::response(['success' => true, 'data' => []])]);
        $this->actingAs($this->user());
        // No default: a new page gets no flow, as today.
        $this->plusPage('Bare Page', '4101')->assertOk();
        $this->assertNull($this->link('Bare Page'));

        $o = $this->flow('Orders from the 22nd', 'o');
        $this->def('orders', $o, '2026-12-22');
        $this->travelTo(Carbon::parse('2026-12-21 23:59:59', 'Asia/Manila'));
        $this->plusPage('Before Page', '4102')->assertOk();
        $this->assertNull($this->link('Before Page'), 'added before the date: no default yet');
        $this->travelTo(Carbon::parse('2026-12-22 00:00:00', 'Asia/Manila'));
        $this->plusPage('After Page', '4103')->assertOk();
        $this->assertSame([$o->id, 'default flow (orders)'], $this->link('After Page'), 'added on the date: linked');
        $this->assertNull($this->link('Before Page'), 'the page added before stays without a flow');

        // The type: an Appointments company's new page takes the Appointments default; no Appointments default: none.
        $this->assertNull(\App\Support\BusinessType::set(\App\Support\Company::current(), 'appointments'));
        $this->plusPage('Spa Page', '4104')->assertOk();
        $this->assertNull($this->link('Spa Page'), 'no Appointments default in use');
        $a = $this->flow('Appointments default', 'a');
        $this->def('appointments', $a, '2026-12-22');
        $this->plusPage('Spa Two', '4105')->assertOk();
        $this->assertSame([$a->id, 'default flow (appointments)'], $this->link('Spa Two'));
        // A default whose flow is not published is linked to no page.
        $draft = $this->flow('Draft', 'd', false);
        DB::table('page_settings')->where('page_name', DefaultFlows::PAGE)->where('key', 'appointments.flow.20261222')->update(['value' => (string) $draft->id]);
        PageSettings::forget(DefaultFlows::PAGE);
        $this->plusPage('Spa Three', '4106')->assertOk();
        $this->assertNull($this->link('Spa Three'));
    }

    public function test_441_7_the_text_defaults_of_437_are_gone_and_their_old_keys_are_ignored(): void
    {
        $own = app(ChatbotPage::class)->botfields('Page Uno');
        // Rows 437 would have written (an Orders field default and a flow-like field name): read by nothing.
        foreach (['orders.fill_up_form.20261220' => 'Old default form', 'orders.main_flow.20261220' => 'Old main flow', 'orders.flow.20261220' => 'not an id'] as $key => $value) {
            DB::table('page_settings')->insert(['page_name' => DefaultFlows::PAGE, 'provider' => DefaultFlows::PROVIDER, 'key' => $key, 'value' => $value,
                'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        PageSettings::forget(DefaultFlows::PAGE);
        $this->assertSame([], DefaultFlows::versions(), 'only <type>.flow.<date> rows with a flow id count');
        $this->assertFalse(DefaultFlows::isNewPage('Never Seen'), 'no default in use: nothing to link, nothing read');

        $bot = app(ChatbotPage::class)->botfields('Page Uno');
        $this->assertSame($own, $bot);
        $this->assertSame('Own main flow ng Uno', $bot['main_flow']);
        $this->assertArrayNotHasKey('fill_up_form', $bot);
        $this->actingAs($this->user());
        $fields = collect($this->getJson('/chatbot/pages-api/page?page=1001')->assertOk()->json('fields'))->keyBy('key');
        foreach (['source', 'default', 'default_since'] as $k) $this->assertArrayNotHasKey($k, $fields['fill_up_form']);
        $read = collect(app(PageValues::class)->read('Page Uno'))->keyBy('key');
        foreach (['source', 'default_value', 'default_since'] as $k) $this->assertArrayNotHasKey($k, $read['fill_up_form']);
        $this->assertFalse(class_exists('App\\Services\\Chatbot\\PageDefaults'));
        $js = file_get_contents(public_path('js/chatbot-page-editor.js'));
        foreach (['contentCard', 'Content in use', 'data-uses-default', 'contentSource'] as $gone) $this->assertStringNotContainsString($gone, $js);
    }

    public function test_441_9_the_overview_says_own_flow_from_the_default_on_its_date_or_no_flow(): void
    {
        Http::fake(self::setupOkFakes() + ['botcake.io/*' => Http::response(['success' => true, 'data' => []])]);
        $x = $this->flow('Orders default X', 'x');
        $this->def('orders', $x);
        $this->actingAs($this->user());
        $this->plusPage('Page Cuatro', '4004')->assertOk();
        $page = fn (string $ref) => $this->getJson('/chatbot/pages-api/page?page=' . $ref)->assertOk()->json('page');

        $none = $page('1001');
        $this->assertSame(['source' => 'none', 'flow_id' => null, 'name' => null, 'from_default' => null], $none['flow_in_use']);
        $this->assertSame('No flow picked', $none['status']['text'], 'an existing page without a flow still has none');
        $cuatro = $page('4004');
        $this->assertSame(['source' => 'own', 'flow_id' => $x->id, 'name' => 'Orders default X', 'from_default' => ['type' => 'orders', 'type_label' => 'Orders', 'on' => self::DAY]], $cuatro['flow_in_use']);
        $this->assertSame('Orders default X', $cuatro['flow'], 'the Flow select shows it as the page\'s own');
        $tres = $page('3003');
        $this->assertSame(['own', 'Tres own flow', null], [$tres['flow_in_use']['source'], $tres['flow_in_use']['name'], $tres['flow_in_use']['from_default']]);

        // The words, in node.
        $script = <<<'JS'
            global.window = {}; global.document = {getElementById: () => null};
            require(process.argv[2]);
            const t = window.CbPageEditor.flowInUseText;
            console.log(JSON.stringify([t(CUATRO), t(TRES), t({source: 'none'}), t(null)]));
            JS;
        $script = 'const CUATRO = ' . json_encode($cuatro['flow_in_use']) . ', TRES = ' . json_encode($tres['flow_in_use']) . ';' . "\n" . $script;
        $file = tempnam(sys_get_temp_dir(), 'js441');
        file_put_contents($file, $script);
        $out = shell_exec('node ' . escapeshellarg($file) . ' ' . escapeshellarg(public_path('js/chatbot-page-editor.js')) . ' 2>&1');
        @unlink($file);
        $this->assertSame(['Own flow: Orders default X · from the default on ' . self::DAY, 'Own flow: Tres own flow', 'No flow', 'No flow'], json_decode(trim((string) $out), true), (string) $out);
    }

    public function test_441_10_a_default_flow_cannot_be_deleted_and_a_gone_flow_is_linked_to_no_new_page(): void
    {
        $x = $this->flow('Orders default X', 'x');
        $later = $this->flow('Appointments later', 'y');
        $this->def('orders', $x);
        $this->def('appointments', $later, '2026-12-30');
        $this->actingAs($this->user());
        $this->deleteJson('/chatbot/flows/' . $x->id)->assertStatus(422)
            ->assertJsonPath('error', 'This flow is the default flow of Orders pages (since ' . self::DAY . '). A platform admin picks another default flow on Platform → Default flow first.');
        $this->deleteJson('/chatbot/flows/' . $later->id)->assertStatus(422)->assertJsonFragment(['error' => 'This flow is the default flow of Appointments pages (from 2026-12-30). A platform admin picks another default flow on Platform → Default flow first.']);
        $this->assertNotNull(ChatbotFlow::find($x->id));

        // A flow gone another way (not through the editor): no new page gets it, and the screen says why.
        DB::table('chatbot_flows')->where('id', $x->id)->delete();
        \App\Services\Chatbot\BotConfigCache::forgetFlow($x->id);
        $this->assertNull(DefaultFlows::linkNewPage('Brand New', true));
        $this->assertNull($this->link('Brand New'));
        $this->assertSame('Flow #' . $x->id . ' was deleted: new pages do not get this default. Pick another flow.', DefaultFlows::problem(DefaultFlows::inUse('orders')));
        $other = $this->flow('Orders other', 'z');
        $this->def('appointments', $other, '2026-12-30');
        $this->deleteJson('/chatbot/flows/' . $later->id)->assertOk();
    }
}
