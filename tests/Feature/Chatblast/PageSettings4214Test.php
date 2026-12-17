<?php

namespace Tests\Feature\Chatblast;

use App\Models\ChatbotFlow;
use App\Models\PageSetting;
use App\Services\Chatbot\PageSettingsScreen;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Amendment 421-4 (the reviewer's rulings): Save compares and writes line ends the same way (CRLF), Copy values is the
 * old grid's row exactly, the Generate inputs never become grid or Sheets columns, the flow is saved in the same
 * transaction with the same conflict check as the fields, and one page's screens read one page's settings.
 */
class PageSettings4214Test extends ChatblastTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php', 'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php']]);
        $this->page('Page Uno', '1001');
        $this->page('Page Dos', '2002');
        $s = $this->settings();
        $s->set('Page Uno', 'chatbot', 'price', '1 box - 499 / 2 boxes - 899');
        $s->set('Page Uno', 'chatbot', 'item_name_in_jnt_dashboard', 'COLLAGEN COFFEE');
        $s->set('Page Uno', 'chatbot', 'main_flow', 'Hi po {name}!');
        $s->set('Page Dos', 'chatbot', 'main_flow', 'Dos main flow');
    }

    private function settings(): PageSettings
    {
        return app(PageSettings::class);
    }

    private function api(string $action, array $query = [])
    {
        return $this->getJson('/chatbot/pages-api/'.$action.($query ? '?'.http_build_query($query) : ''));
    }

    private function save(array $changes, array $extra = [])
    {
        return $this->postJson('/chatbot/pages-api/save', ['page' => '1001', 'changes' => $changes] + $extra);
    }

    // ---- 1. CRLF ----

    public function test_421_4_1_a_stored_value_with_crlf_saves_without_a_conflict_and_is_written_with_lf(): void
    {
        $this->actingAs($this->user());
        // Stored with Windows line ends (a paste from Sheets into the old grid); the editor loads it with LF.
        $this->settings()->set('Page Uno', 'chatbot', 'seq_1', "Line one\r\nLine two\r\n");
        $loaded = collect($this->api('page', ['page' => '1001'])->assertOk()->json('fields'))->firstWhere('key', 'seq_1')['value'];

        // Unchanged: nothing to write, no conflict.
        $this->save(['seq_1' => ['value' => "Line one\nLine two", 'was' => str_replace("\r\n", "\n", $loaded)]])->assertOk()->assertJsonPath('saved', 0);

        // Changed: saved, with LF only.
        $this->save(['seq_1' => ['value' => "New one\r\nNew two", 'was' => str_replace("\r\n", "\n", $loaded)]])->assertOk()->assertJsonPath('saved', 1);
        $this->assertSame("New one\nNew two", $this->settings()->get('Page Uno', 'chatbot', 'seq_1'));
    }

    // ---- 2. Copy values is the old grid's row ----

    public function test_421_4_2_copy_values_is_exactly_the_old_grid_row(): void
    {
        $this->actingAs($this->user());
        $data = $this->getJson('/chatbot/data')->assertOk()->json();
        $keys = array_values(array_diff(array_column($data['columns'], 'key'), ['flow']));
        $cells = collect($data['rows'])->firstWhere('page', 'Page Uno')['cells'];
        $expected = array_map(fn ($k) => (string) ($cells[$k] ?? ''), $keys);

        $row = $this->api('row', ['page' => '1001'])->assertOk()->json();

        $this->assertSame($keys, $row['columns']);
        $this->assertSame($expected, $row['cells']);
        $this->assertSame(PageSettingsScreen::tsv([$expected]), $row['text']);
        // No page name, page ID, bot or flow in front: the first cell is the first bot field (PRICE).
        $this->assertSame('price', $row['columns'][0]);
        $this->assertSame('1 box - 499 / 2 boxes - 899', $row['cells'][0]);
    }

    // ---- 3. The Generate inputs are not columns ----

    public function test_421_4_3_the_generate_inputs_never_become_grid_or_sheets_columns_and_the_order_is_fixed(): void
    {
        $this->actingAs($this->user());
        $before = array_column($this->getJson('/chatbot/data')->json('columns'), 'key');
        $this->save([
            'product_name' => ['value' => 'Glow Coffee', 'was' => ''],
            'selling_points' => ['value' => '- Sarap', 'was' => ''],
            'who_buys' => ['value' => 'Moms', 'was' => ''],
            'product_photos' => ['value' => 'https://img.example/a.jpg', 'was' => ''],
            'promo' => ['value' => 'Buy 2 get 1', 'was' => ''],
        ])->assertOk()->assertJsonPath('saved', 5);
        app(PageSettings::class)->forget('Page Uno');

        $after = array_column($this->getJson('/chatbot/data')->json('columns'), 'key');
        $this->assertSame($before, $after);
        foreach (PageSettingsScreen::EXTRA_KEYS as $key) {
            $this->assertNotContains($key, $after);
            $this->assertNotContains($key, $this->api('row', ['page' => '1001'])->json('columns'));
            $this->assertNotContains($key, array_column($this->api('page', ['page' => '1001'])->json('row_columns'), 'key'));
        }
        // They are still the editor's fields, with their values.
        $fields = collect($this->api('page', ['page' => '1001'])->json('fields'))->keyBy('key');
        $this->assertSame('Glow Coffee', $fields['product_name']['value']);
        $this->assertSame('product', $fields['product_name']['group']);

        // A key in use that is no default: its place never depends on the order the database returns them in.
        $this->settings()->set('Page Dos', 'chatbot', 'zeta_note', 'z');
        $this->settings()->set('Page Uno', 'chatbot', 'alpha_note', 'a');
        Cache::flush();
        $cols = array_column(app(ChatbotFields::class)->columns(), 'key');
        $this->assertLessThan(array_search('zeta_note', $cols, true), array_search('alpha_note', $cols, true));
    }

    // ---- 10. The flow in the same transaction and conflict check ----

    public function test_421_4_10_the_flow_is_saved_with_the_fields_and_refused_on_a_conflict(): void
    {
        $this->actingAs($this->user());
        $a = ChatbotFlow::create(['name' => 'Flow A', 'graph' => ['nodes' => [], 'edges' => []]]);
        ChatbotFlow::create(['name' => 'Flow B', 'graph' => ['nodes' => [], 'edges' => []]]);
        app(\App\Services\Chatbot\ChatbotPage::class)->link('Page Uno', $a);

        // The editor loaded no flow, but Flow A is linked now: a conflict, and nothing is saved (fields neither).
        $this->save(['main_flow' => ['value' => 'Mine', 'was' => 'Hi po {name}!']], ['flow' => 'Flow B', 'flow_was' => ''])
            ->assertStatus(409)->assertJsonPath('conflicts.0.key', 'flow');
        $this->assertSame('Hi po {name}!', $this->settings()->get('Page Uno', 'chatbot', 'main_flow'));
        $this->assertSame((string) $a->id, $this->settings()->get('Page Uno', 'chatbot', 'flow_id'));

        // Loaded as Flow A: saved together.
        $this->save(['main_flow' => ['value' => 'Mine', 'was' => 'Hi po {name}!']], ['flow' => 'Flow B', 'flow_was' => 'Flow A'])
            ->assertOk()->assertJsonPath('saved', 2)->assertJsonPath('editor.page.flow', 'Flow B');
        $this->assertSame('Mine', $this->settings()->get('Page Uno', 'chatbot', 'main_flow'));

        // A field that fails inside the transaction takes the flow back with it.
        $this->app->bind(\App\Services\Chatbot\ChatbotPage::class, fn () => new class extends \App\Services\Chatbot\ChatbotPage
        {
            public function __construct() {}

            public function link(string $page, ?ChatbotFlow $flow, ?int $userId = null, ?string $source = null): void
            {
                throw new \RuntimeException('link failed');
            }
        });
        $this->withoutExceptionHandling();
        try {
            $this->save(['main_flow' => ['value' => 'Again', 'was' => 'Mine']], ['flow' => 'Flow A', 'flow_was' => 'Flow B', 'force' => false]);
            $this->fail('the link should have failed');
        } catch (\RuntimeException $e) {
            $this->assertSame('link failed', $e->getMessage());
        }
        $this->assertSame('Mine', $this->settings()->get('Page Uno', 'chatbot', 'main_flow'));
    }

    // ---- 5. One page's screens read one page ----

    public function test_421_4_5_the_editor_and_find_read_one_pages_settings_and_report_queries_per_action(): void
    {
        $s = $this->settings();
        $long = str_repeat('Mahabang prompt para sa AI ng page na ito. ', 250);
        for ($i = 1; $i <= 122; $i++) {
            $name = sprintf('Shop %03d', $i);
            $this->page($name, (string) (5000 + $i));
            foreach (['prompt_1', 'main_flow', 'seq_1'] as $k) {
                $s->set($name, 'chatbot', $k, $long);
            }
        }
        $this->actingAs($this->user());
        $queries = 0;
        $models = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        // Rows with a value of another page than the one opened (the list of pages reads names and keys only; the page
        // switcher reads each page's ID, one small row per page).
        Event::listen('eloquent.retrieved: '.PageSetting::class, function (PageSetting $m) use (&$models) {
            if (array_key_exists('value', $m->getAttributes()) && ! in_array($m->page_name, ['Page Uno', 'Shop 007'], true) && $m->key !== 'page_id') {
                $models++;
                if (getenv('DBG4214') && $models === 1) {
                    fwrite(STDERR, implode(' < ', array_map(fn ($f) => basename($f['file'] ?? '').':'.($f['line'] ?? ''), array_filter(debug_backtrace(), fn ($f) => str_contains($f['file'] ?? '', DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR))))."\n");
                }
            }
        });
        $report = [];
        $run = function (string $name, \Closure $call) use (&$queries, &$models, &$report) {
            foreach (['cold', 'warm'] as $when) {
                if ($when === 'cold') {
                    Cache::flush();
                    foreach (['Page Uno', 'Page Dos', 'Shop 007'] as $p) {
                        PageSettings::forget($p);
                    }
                }
                [$queries, $models] = [0, 0];
                $call()->assertOk();
                $report[$name][$when] = [$queries, $models];
            }
        };
        $run('list', fn () => $this->api('list'));
        $run('page', fn () => $this->api('page', ['page' => '1001']));
        $run('page by name', fn () => $this->api('page', ['page' => 'Page Uno']));
        $run('row', fn () => $this->api('row', ['page' => '1001']));
        $run('values', fn () => $this->api('values', ['page' => '5007']));
        $run('editor screen', fn () => $this->get('/chatbot/pages/1001'));
        $lines = array_map(fn ($n, $r) => sprintf('%s: cold %d queries / %d rows, warm %d / %d', $n, $r['cold'][0], $r['cold'][1], $r['warm'][0], $r['warm'][1]), array_keys($report), $report);
        fwrite(STDERR, "\n[421-4 speed, 124 pages] ".implode('; ', $lines)."\n");

        // One page: no value of another page is read (only the names and keys of the list of pages).
        foreach (['page', 'page by name', 'row', 'editor screen'] as $name) {
            $this->assertSame(0, $report[$name]['cold'][1], "$name read {$report[$name]['cold'][1]} settings rows of other pages");
            $this->assertLessThan(45, $report[$name]['cold'][0], "$name: {$report[$name]['cold'][0]} queries");
        }
    }

    /** Note 421-5: spec 419 renames "Marketing" to "Marketing Staff 1"; the set-up rights take both names. */
    public function test_421_5_marketing_staff_1_sets_up_pages_as_marketing_does(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('nav_links')) {
            Artisan::call('migrate', ['--path' => 'database/migrations/2026_05_18_140000_create_nav_links_and_visibility_tables.php', '--force' => true]);
        }
        $link = DB::table('nav_links')->where('route_url', '/chatblast')->value('id')
            ?? DB::table('nav_links')->insertGetId(['key' => 'chatblast4215', 'label' => 'Chatblast', 'route_url' => '/chatblast', 'sort_order' => 99, 'is_active' => true]);
        foreach (['Marketing', 'Marketing Staff 1', 'Marketing Staff 2'] as $role) {
            DB::table('nav_link_role_visibility')->updateOrInsert(['nav_link_id' => $link, 'role' => $role], ['is_visible' => true]);
        }
        \App\Support\Company::flush();

        foreach (['Marketing' => true, 'Marketing Staff 1' => true, 'Marketing Staff 2' => false] as $role => $setUp) {
            $this->actingAs($this->user($role, \Illuminate\Support\Str::slug($role).'@example.test'));
            $this->assertSame($setUp, $this->api('list')->assertOk()->json('can_set_up'), $role);
            $this->assertSame($setUp, $this->api('page', ['page' => '1001'])->assertOk()->json('page.can_set_up'), $role);
            $this->getJson('/chatbot/data')->assertOk();
            // The Owners screen (/chatbot/owners): since spec 419-5 every marketing role opens it (App\Support\Roles), so
            // Marketing Staff 2 too; the set-up rights above stay with the listed names.
            $this->assertSame(200, $this->getJson('/chatbot/owners')->status(), $role.' owners');
        }
    }
}
