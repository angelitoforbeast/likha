<?php

namespace Tests\Feature\Chatblast;

use App\Models\BotcakeChat;
use App\Models\ChatbotFlow;
use App\Models\ChatbotReply;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\ChatbotRunner;
use App\Services\Chatbot\DefaultFlows;
use App\Services\Chatbot\FlowFields;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\PageValues;
use App\Services\PageSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 441, the page side: a page with no linked flow of its own runs the default flow of its type (DefaultFlows), in
 * the engine (ChatbotRunner), the gateway flow API the bot reads and the page settings editor; a page with its own flow
 * keeps it; nothing of any page is written. Page Uno and Page Tres are Orders pages (the company is Orders), Page Tres
 * has its own flow; Page Dos is an Appointments page. 437's text defaults are gone (441-7). The day is fixed:
 * 2026-12-20 10:00 Manila.
 */
class DefaultFlow441Test extends ChatblastTestCase
{
    private const DAY = '2026-12-20';
    private const SECRET = 'page-uno-webhook-secret-441-q1w2';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php', 'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php', 'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
            'database/migrations/2026_11_14_100000_add_template_code_to_chatbot_flows.php']]);
        config(['services.chatbot.replies_enabled' => true]);
        $this->travelTo(Carbon::parse(self::DAY . ' 10:00:00', 'Asia/Manila'));
        $this->page('Page Uno', '1001');
        $this->page('Page Dos', '2002');
        $this->page('Page Tres', '3003');
        $s = app(PageSettings::class);
        $s->set('Page Uno', 'chatbot', 'main_flow', 'Own main flow ng Uno');
        $s->set('Page Dos', 'chatbot', 'page_type', 'appointments');
        $s->set('Page Uno', 'forbeast', 'webhook_secret', self::SECRET, true, null, true);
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

    private function signed(string $url)
    {
        $ts = time();

        return $this->call('GET', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_GATEWAY_TIMESTAMP' => (string) $ts,
            'HTTP_X_GATEWAY_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $ts . '.', self::SECRET)]);
    }

    public function test_441_1_an_orders_page_with_no_flow_replies_with_the_orders_default_and_an_own_flow_stays(): void
    {
        Http::fake(['botcake.io/*' => Http::response(['success' => true])]);
        $x = $this->flow('Orders default X', 'Default X: {{last_input}}');
        $this->assertNull($this->runs('Page Uno'), 'no default: no flow, as today');
        $this->assertNull($this->reply('Page Uno', '1001', 'before'));

        $this->def('orders', $x);
        // The engine: the page with no flow runs X; the page with its own flow still runs its own; Appointments has none.
        $this->assertSame($x->id, $this->runs('Page Uno'));
        $this->assertTrue(app(ChatbotPage::class)->runs('Page Uno'));
        $this->assertSame('Default X: hello', $this->reply('Page Uno', '1001', 'hello'));
        $this->assertSame('Own ng Tres: hi', $this->reply('Page Tres', '3003', 'hi'));
        $this->assertNull($this->runs('Page Dos'), 'an Appointments page does not take the Orders default');
        // A page switched Off stays off.
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'active', '0', false, null, true);
        $this->assertNull($this->runs('Page Uno'));
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'active', '1', false, null, true);

        // The gateway API the bot reads (GET /api/gateway/pages/{id}/flow) and the values API's flow (FlowFields::pageFlow).
        $this->assertSame($x->id, app(FlowFields::class)->pageFlow('Page Uno')?->id);
        $r = $this->signed('/api/gateway/pages/1001/flow')->assertOk();
        $this->assertSame([$x->id, 'Orders default X', 'default', ['type' => 'orders', 'type_label' => 'Orders', 'since' => self::DAY]],
            [$r->json('flow.id'), $r->json('flow.name'), $r->json('source'), $r->json('default')]);

        // A flow that is not published cannot be picked.
        $draft = $this->flow('Never published', 'x', false);
        $this->assertSame('"Never published" is not published yet. Publish it in the flow editor first.', DefaultFlows::save('orders', $draft->id, self::DAY, 7));
        $this->assertSame('Effective from: today or a later date.', DefaultFlows::save('orders', $x->id, '2026-12-19', 7));
        $this->assertSame('Pick a flow.', DefaultFlows::save('orders', '', self::DAY, 7));
        $this->assertSame('Pick Orders or Appointments.', DefaultFlows::save('shop', $x->id, self::DAY, 7));
    }

    public function test_441_2_a_scheduled_default_starts_at_00_00_manila_of_its_date(): void
    {
        $v1 = $this->flow('Orders v1', 'v1');
        $v2 = $this->flow('Orders v2', 'v2');
        $this->def('orders', $v2, '2026-12-22');
        $this->assertNull($this->runs('Page Uno'), 'before its date: the previous default (none)');
        $this->def('orders', $v1);
        $this->assertSame($v1->id, $this->runs('Page Uno'));
        $this->assertSame(['2026-12-22'], array_column(DefaultFlows::scheduled('orders'), 'from'));

        $this->travelTo(Carbon::parse('2026-12-21 23:59:59', 'Asia/Manila'));
        $this->assertSame($v1->id, $this->runs('Page Uno'));
        $this->travelTo(Carbon::parse('2026-12-22 00:00:00', 'Asia/Manila'));
        $this->assertSame($v2->id, $this->runs('Page Uno'));
        $this->assertSame('2026-12-22', DefaultFlows::inUse('orders')['from']);
        $this->assertSame(['earlier', 'in_use'], array_column(DefaultFlows::history('orders'), 'state'), 'newest save first: v1 saved after v2');
    }

    public function test_441_3_removing_the_default_leaves_pages_without_a_flow_again(): void
    {
        $x = $this->flow('Orders X', 'x');
        $next = $this->flow('Orders next', 'n');
        $this->def('orders', $x);
        $this->def('orders', $next, '2026-12-25');
        $this->assertSame($x->id, $this->runs('Page Uno'));
        $this->assertNull(DefaultFlows::remove('orders', self::DAY, 7));
        $this->assertNull($this->runs('Page Uno'), 'no flow again, as today');
        $this->assertNull(app(FlowFields::class)->pageFlow('Page Uno'));
        // The scheduled one still starts on its date, unless cancelled.
        $this->assertSame(['2026-12-25'], array_column(DefaultFlows::scheduled('orders'), 'from'));
        $this->assertNull(DefaultFlows::remove('orders', '2026-12-25', 7));
        $this->travelTo(Carbon::parse('2026-12-25 08:00:00', 'Asia/Manila'));
        $this->assertNull($this->runs('Page Uno'));
        $this->assertSame(['removed', 'removed'], array_column(DefaultFlows::history('orders'), 'state'));
        $this->assertSame('This default is not set.', DefaultFlows::remove('orders', '2026-12-25', 7));
    }

    public function test_441_4_a_type_switch_changes_which_default_applies(): void
    {
        $orders = $this->flow('Orders default', 'o');
        $appts = $this->flow('Appointments default', 'a');
        $this->def('orders', $orders);
        $this->def('appointments', $appts);
        $this->assertSame([$orders->id, $appts->id, $this->runs('Page Tres')], [$this->runs('Page Uno'), $this->runs('Page Dos'), $this->runs('Page Tres')]);
        $this->actingAs($this->user());
        $this->postJson('/chatbot/pages-api/save', ['page' => '1001', 'changes' => [], 'page_type' => 'appointments'])->assertOk();
        $this->assertSame($appts->id, $this->runs('Page Uno'));
        $this->postJson('/chatbot/pages-api/save', ['page' => '1001', 'changes' => [], 'page_type' => 'orders'])->assertOk();
        $this->assertSame($orders->id, $this->runs('Page Uno'));
    }

    public function test_441_6_no_page_row_changes_when_defaults_are_set_scheduled_or_removed(): void
    {
        $before = $this->pageRows();
        $x = $this->flow('Orders X', 'x');
        $y = $this->flow('Orders Y', 'y');
        $this->def('orders', $x);
        $this->def('orders', $y);              // saved again for the same date
        $this->def('orders', $x, '2026-12-28');
        $this->def('appointments', $y);
        $this->assertNull(DefaultFlows::remove('orders', '2026-12-28', 7));
        $this->assertNull(DefaultFlows::remove('appointments', self::DAY, 7));
        $this->runs('Page Uno');
        $this->runs('Page Dos');
        $this->actingAs($this->user());
        $this->getJson('/chatbot/pages-api/page?page=1001')->assertOk();
        $this->assertEquals($before, $this->pageRows(), 'saving, scheduling, replacing and removing defaults and reading pages write no page row');
        $this->assertSame(['removed', 'in_use', 'replaced'], array_column(DefaultFlows::history('orders'), 'state'), 'every change is kept as history');

        // The generic page settings routes neither show nor change the defaults' rows, nor take new ones.
        $id = DefaultFlows::inUse('orders')['id'];
        $this->post('/chatblast/page-settings/' . $id . '/deactivate')->assertNotFound();
        $this->getJson('/chatblast/page-settings/history?page_name=_all&provider=page_default&key=orders.flow.20261220')->assertNotFound();
        $this->assertSame(['provider' => 'Default flows are set by the platform admins.'],
            app(PageSettings::class)->validate(DefaultFlows::PAGE, DefaultFlows::PROVIDER, 'orders.flow.20261220', '1', true));
        $this->assertSame($y->id, $this->runs('Page Uno'));
    }

    public function test_441_7_the_text_defaults_of_437_are_gone_and_their_old_keys_are_ignored(): void
    {
        $own = app(\App\Services\Chatbot\ChatbotPage::class)->botfields('Page Uno');
        // Rows 437 would have written (an Orders field default and a flow-like field name): read by nothing.
        foreach (['orders.fill_up_form.20261220' => 'Old default form', 'orders.main_flow.20261220' => 'Old main flow', 'orders.flow.20261220' => 'not an id'] as $key => $value) {
            DB::table('page_settings')->insert(['page_name' => DefaultFlows::PAGE, 'provider' => DefaultFlows::PROVIDER, 'key' => $key, 'value' => $value,
                'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        PageSettings::forget(DefaultFlows::PAGE);
        $this->assertSame([], DefaultFlows::versions(), 'only <type>.flow.<date> rows with a flow id count');
        $this->assertNull($this->runs('Page Uno'));

        // Replies: the page's own values only.
        $bot = app(ChatbotPage::class)->botfields('Page Uno');
        $this->assertSame($own, $bot);
        $this->assertSame('Own main flow ng Uno', $bot['main_flow']);
        $this->assertArrayNotHasKey('fill_up_form', $bot);
        // The editor: no default badges or placeholders (no source/default/default_since).
        $this->actingAs($this->user());
        $fields = collect($this->getJson('/chatbot/pages-api/page?page=1001')->assertOk()->json('fields'))->keyBy('key');
        foreach (['source', 'default', 'default_since'] as $k) $this->assertArrayNotHasKey($k, $fields['fill_up_form']);
        // The gateway values API: no default fields either.
        $read = collect(app(PageValues::class)->read('Page Uno'))->keyBy('key');
        foreach (['source', 'default_value', 'default_since'] as $k) $this->assertArrayNotHasKey($k, $read['fill_up_form']);
        $this->assertFalse(class_exists('App\\Services\\Chatbot\\PageDefaults'));
        // The editor script has no "Content in use" card or default badges.
        $js = file_get_contents(public_path('js/chatbot-page-editor.js'));
        foreach (['contentCard', 'Content in use', 'data-uses-default', 'contentSource'] as $gone) $this->assertStringNotContainsString($gone, $js);
    }

    public function test_441_9_the_overview_says_own_flow_default_flow_since_or_no_flow(): void
    {
        $this->actingAs($this->user());
        $page = fn (string $ref) => $this->getJson('/chatbot/pages-api/page?page=' . $ref)->assertOk()->json('page');
        $none = $page('1001');
        $this->assertSame(['none', null], [$none['flow_in_use']['source'], $none['flow_in_use']['name']]);
        $this->assertSame('No flow picked', $none['status']['text']);

        $x = $this->flow('Orders default X', 'x');
        $this->def('orders', $x);
        $uno = $page('1001');
        $this->assertSame(['source' => 'default', 'flow_id' => $x->id, 'name' => 'Orders default X', 'type' => 'orders', 'type_label' => 'Orders', 'since' => self::DAY], $uno['flow_in_use']);
        $this->assertNull($uno['flow'], 'the Flow select stays the page\'s own (none)');
        $this->assertNotSame('No flow picked', $uno['status']['text']);
        $tres = $page('3003');
        $this->assertSame(['own', 'Tres own flow'], [$tres['flow_in_use']['source'], $tres['flow_in_use']['name']]);

        // The words, in node: Own flow / Default flow (<type>): <name> · since <date> / No flow.
        $script = <<<'JS'
            global.window = {}; global.document = {getElementById: () => null};
            require(process.argv[2]);
            const t = window.CbPageEditor.flowInUseText;
            console.log(JSON.stringify([t(UNO), t(TRES), t({source: 'none'}), t(null)]));
            JS;
        $script = 'const UNO = ' . json_encode($uno['flow_in_use']) . ', TRES = ' . json_encode($tres['flow_in_use']) . ';' . "\n" . $script;
        $file = tempnam(sys_get_temp_dir(), 'js441');
        file_put_contents($file, $script);
        $out = shell_exec('node ' . escapeshellarg($file) . ' ' . escapeshellarg(public_path('js/chatbot-page-editor.js')) . ' 2>&1');
        @unlink($file);
        $this->assertSame(['Default flow (Orders): Orders default X · since ' . self::DAY, 'Own flow: Tres own flow', 'No flow', 'No flow'], json_decode(trim((string) $out), true), (string) $out);
    }

    public function test_441_10_a_default_flow_cannot_be_deleted_and_a_gone_flow_stops_applying_with_a_message(): void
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

        // A flow gone another way (not through the editor): the default stops applying and the screen says why.
        DB::table('chatbot_flows')->where('id', $x->id)->delete();
        \App\Services\Chatbot\BotConfigCache::forgetFlow($x->id);
        $this->assertNull($this->runs('Page Uno'));
        $this->assertSame('Flow #' . $x->id . ' was deleted: this default does not apply to any page. Pick another flow.', DefaultFlows::problem(DefaultFlows::inUse('orders')));
        // After the default moves on, the old flow can be deleted.
        $other = $this->flow('Orders other', 'z');
        $this->def('appointments', $other, '2026-12-30');
        $this->deleteJson('/chatbot/flows/' . $later->id)->assertOk();
    }
}
