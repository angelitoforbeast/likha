<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\PageSettingsScreen;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 421b: the list's "Bot type" column (what answers for each page) and its column filters, filtered by the site
 * from the list's own small rows (never each page's values), and the editor header's Bot type.
 */
class PageSettings421bTest extends ChatblastTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake();
        // incepxionbot set up on this site (no call is made: Http is faked), so the page answers through it.
        config(['services.incepxionbot.url' => 'https://bot.example.test', 'services.incepxionbot.key' => 'test-key-421b']);
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php', 'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php']]);
        $s = app(PageSettings::class);
        foreach ([['Page Uno', '1001'], ['Page Dos', '2002'], ['Page Tres', '3003']] as [$p, $id]) $this->page($p, $id);
        $s->set('Page Uno', 'chatbot', 'product_name', 'Kape Slim Coffee');
        $s->set('Page Uno', 'chatbot', 'price', '1 pack - 399');
        $s->set('Page Dos', 'chatbot', 'provider', 'gateway', false, null, true);
        $s->set('Page Dos', 'chatbot', 'gateway', 'incepxionbot', false, null, true);
        $s->set('Page Dos', 'chatbot', 'product_name', 'Glow Collagen');
        $s->set('Page Tres', 'chatbot', 'active', '0', false, null, true);
        $flow = \App\Models\ChatbotFlow::create(['name' => 'Main Flow (from Copy, long name)', 'graph' => ['nodes' => [], 'edges' => []]]);
        app(\App\Services\Chatbot\ChatbotPage::class)->link('Page Uno', $flow, null);
    }

    private function list(array $query = []): array
    {
        return $this->getJson('/chatbot/pages-api/list' . ($query ? '?' . http_build_query($query) : ''))->assertOk()->json();
    }

    private function names(array $data): array
    {
        return array_column($data['pages'], 'page');
    }

    public function test_421b_2_each_page_has_its_bot_type_and_the_editor_header_shows_it(): void
    {
        $this->actingAs($this->user());
        $data = $this->list();
        $type = array_column($data['pages'], 'bot_type', 'page');
        ksort($type);
        $this->assertSame(['Page Dos' => 'IncepxionBot', 'Page Tres' => 'Botcake', 'Page Uno' => 'Botcake'], $type);
        $this->assertSame(['Botcake', 'IncepxionBot'], $data['facets']['type']);
        $this->assertSame('IncepxionBot', $this->getJson('/chatbot/pages-api/page?page=2002')->assertOk()->json('page.bot_type'));
    }

    public function test_421b_b_the_column_filters_are_applied_by_the_site_and_combine(): void
    {
        $this->actingAs($this->user());
        $this->assertCount(3, $this->list()['pages']);
        $this->assertSame(['Page Dos'], $this->names($this->list(['f_type' => 'IncepxionBot'])));
        $this->assertSame(['Page Tres'], $this->names($this->list(['f_active' => 'off'])));
        $this->assertSame(['Page Uno'], $this->names($this->list(['f_flow' => rawurlencode('Main Flow (from Copy, long name)')])), 'a flow name with a comma');
        $this->assertEqualsCanonicalizing(['Page Dos', 'Page Tres'], $this->names($this->list(['f_flow' => '(none)'])));
        $this->assertSame(['Page Uno'], $this->names($this->list(['f_product' => 'kape'])));
        // Two filters at once: both must hold.
        $this->assertSame([], $this->names($this->list(['f_type' => 'IncepxionBot', 'f_product' => 'kape'])));
        $this->assertSame(['Page Uno'], $this->names($this->list(['f_type' => 'Botcake', 'f_active' => 'on'])));
        // Status, chats today, last edited.
        $this->assertSame(['Page Uno'], $this->names($this->list(['f_status' => 'ready'])));
        $this->assertCount(3, $this->list(['f_today_min' => '0'])['pages']);
        $this->assertSame([], $this->list(['f_today_min' => '1'])['pages']);
        $this->assertSame([], $this->list(['f_by' => 'Nobody here'])['pages']);
        $this->assertSame([], $this->list(['f_since' => now()->addDay()->toDateString()])['pages']);
        // The answer says what it filtered with, and how many pages there are without the filters.
        $data = $this->list(['f_type' => 'IncepxionBot', 'f_unknown' => 'x']);
        $this->assertSame(['type' => ['IncepxionBot']], $data['filters']);
        $this->assertSame(3, $data['total']);
    }

    public function test_421b_b_filtering_reads_no_page_values(): void
    {
        $this->actingAs($this->user());
        $this->list();
        DB::enableQueryLog();
        $this->list(['f_type' => 'Botcake', 'f_product' => 'kape', 'f_flow' => '(none)']);
        $long = array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'page_settings') && preg_match('/main_flow|seq_|prompt_/', json_encode($q['bindings'])));
        $this->assertSame([], array_values($long), 'no long values are read to filter');
    }

    public function test_421b_2_the_list_says_what_really_answers_like_the_editor(): void
    {
        // A page set to incepxionbot on a site where it is not set up answers through the default gateway: the list says so,
        // as the editor does (before, the list said Incepxionbot and the editor Forbeast).
        config(['services.incepxionbot.url' => '']);
        $this->actingAs($this->user());
        $row = collect($this->list()['pages'])->firstWhere('page', 'Page Dos');
        $this->assertSame($this->getJson('/chatbot/pages-api/page?page=2002')->assertOk()->json('page.bot_type'), $row['bot_type']);
        $this->assertSame('IncepxionBot', $row['bot_type']); // spec 426: Bot type is IncepxionBot on either gateway
        $this->assertSame('Forbeast', $row['replies_via'], 'Replies via still names the gateway that answers');
    }

    public function test_421b_b_filter_params_are_cleaned(): void
    {
        $this->assertSame(['type' => ['A,B', 'C'], 'today_min' => '2'], PageSettingsScreen::filterParams(['f_type' => 'A%2CB,C', 'f_today_min' => '2', 'f_today_max' => '', 'f_x' => '1', 'page' => '9']));
        $this->assertSame([], PageSettingsScreen::filterParams(['f_active' => 'maybe', 'f_today_min' => 'lots', 'f_since' => 'yesterday']));
    }
}
