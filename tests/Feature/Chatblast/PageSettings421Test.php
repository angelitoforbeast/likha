<?php

namespace Tests\Feature\Chatblast;

use App\Models\PageSetting;
use App\Models\User;
use App\Services\PageSettings;
use App\Support\Company;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\TeamPages;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 421: the new /chatbot/pages (list) and /chatbot/pages/{page} (one page's editor) and their API
 * /chatbot/pages-api/{action}: the list's summaries, one page per editor, the one Save with history and conflicts,
 * Copy values in the old grid's order, system keys hidden, and the team page access with the org chart switch.
 */
class PageSettings421Test extends ChatblastTestCase
{
    private const STAFF = 94210;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        $this->page('Page Uno', '1001');
        $this->page('Page Dos', '2002');
        $s = $this->settings();
        $s->set('Page Uno', 'chatbot', 'price', '1 box - 499 / 2 boxes - 899');
        $s->set('Page Uno', 'chatbot', 'item_name_in_jnt_dashboard', 'COLLAGEN COFFEE');
        $s->set('Page Uno', 'chatbot', 'main_flow', 'Hi po {name}!');
        $s->set('Page Uno', 'chatbot', 'prompt_1', str_repeat('Long prompt text. ', 800));
        $s->set('Page Dos', 'chatbot', 'main_flow', 'Dos main flow');
        // System keys that must never be a field on these screens.
        $s->set('Page Uno', 'chatbot', 'problem_ack.abc123', '2026-12-17 10:00', false, null, true);
        $s->set('Page Uno', 'chatbot', 'restricted_until', '2026-12-18 10:00', false, null, true);
        $s->set('Page Uno', 'chatbot', 'restricted_by', 'meta', false, null, true);
    }

    private function settings(): PageSettings
    {
        return app(PageSettings::class);
    }

    private function api(string $action, array $query = [])
    {
        return $this->getJson('/chatbot/pages-api/' . $action . ($query ? '?' . http_build_query($query) : ''));
    }

    public function test_the_list_gives_small_summaries_in_one_request_without_long_texts_or_system_keys(): void
    {
        $this->actingAs($ceo = $this->user());
        // The last edit of a page: its newest value row, with who wrote it (system rows do not count).
        $this->settings()->set('Page Uno', 'chatbot', 'quantity', '2', false, $ceo->id);
        $this->get('/chatbot/pages')->assertOk()->assertSee('Page settings')->assertDontSee(self::TOKEN);

        $res = $this->api('list')->assertOk();
        $data = $res->json();
        $this->assertSame(['Page Dos', 'Page Uno'], array_column($data['pages'], 'page'));
        $uno = collect($data['pages'])->firstWhere('page', 'Page Uno');
        $this->assertSame('1001', $uno['page_id']);
        $this->assertTrue($uno['active']);
        $this->assertSame(['name' => 'Collagen Coffee', 'price' => '1 box ₱499', 'options' => 2], $uno['product']);
        $this->assertSame('No flow picked', $uno['status']['text']);
        $this->assertSame('CEO User', $uno['edited']['by']);
        $this->assertStringNotContainsString('Long prompt text', $res->getContent());
        $this->assertStringNotContainsString('problem_ack', $res->getContent());
        $this->assertStringNotContainsString('restricted_', $res->getContent());
        $this->assertStringNotContainsString(self::TOKEN, $res->getContent());
        // The product name (spec 421) wins over the J&T item name once it is filled.
        $this->settings()->set('Page Uno', 'chatbot', 'product_name', 'Glow Collagen Coffee', false, $ceo->id);
        $this->assertSame('Glow Collagen Coffee', collect($this->api('list')->json('pages'))->firstWhere('page', 'Page Uno')['product']['name']);
    }

    public function test_the_editor_opens_one_page_by_page_id_or_name_and_hides_system_keys(): void
    {
        $this->actingAs($this->user());
        $this->get('/chatbot/pages/1001')->assertOk()->assertSee('Page Uno');
        $this->get('/chatbot/pages/' . rawurlencode('page dos'))->assertOk();
        $this->get('/chatbot/pages/9999')->assertNotFound();

        $res = $this->api('page', ['page' => '1001'])->assertOk();
        $data = $res->json();
        $this->assertSame('Page Uno', $data['page']['page']);
        $fields = collect($data['fields'])->keyBy('key');
        $this->assertSame('Hi po {name}!', $fields['main_flow']['value']);
        $this->assertSame('messages', $fields['main_flow']['group']);
        $this->assertSame('Main flow', $fields['main_flow']['label']);
        $this->assertSame('followups', $fields['seq_img_3']['group']);
        foreach (['selling_points', 'who_buys', 'product_photos', 'promo'] as $k) $this->assertTrue($fields->has($k), $k);
        $this->assertFalse($fields->has('problem_ack.abc123'));
        $this->assertFalse($fields->has('restricted_until'));
        $this->assertFalse($fields->has('restricted_by'));
        $this->assertFalse($fields->has('flow'));
        // One page only: the other page's values are not in it (its name is, for the switcher).
        $this->assertStringNotContainsString('Dos main flow', $res->getContent());
        $this->assertSame(['Page Dos', 'Page Uno'], array_column($data['pages'], 'page'));
        $this->assertStringNotContainsString(self::TOKEN, $res->getContent());

        // The old grid hides the system keys too (Table view).
        $cols = array_column($this->getJson('/chatbot/data')->assertOk()->json('columns'), 'key');
        $this->assertNotContains('problem_ack.abc123', $cols);
        $this->assertNotContains('restricted_until', $cols);
        $this->get('/chatbot/pages/table')->assertOk()->assertSee('data-provider-url', false);
    }

    public function test_one_save_writes_every_change_with_history_and_refuses_conflicts_and_bad_values(): void
    {
        $this->actingAs($ceo = $this->user());
        $save = fn (array $changes, bool $force = false, ?string $flow = null) => $this->postJson('/chatbot/pages-api/save',
            ['page' => '1001', 'changes' => $changes, 'force' => $force] + ($flow !== null ? ['flow' => $flow] : []));

        $save([
            'main_flow' => ['value' => 'Hello po {name}!', 'was' => 'Hi po {name}!'],
            'selling_points' => ['value' => "- One\n- Two", 'was' => ''],
            'product_photos' => ['value' => "https://img.example/a.jpg\n\nhttps://img.example/b.jpg", 'was' => ''],
            'price' => ['value' => '', 'was' => '1 box - 499 / 2 boxes - 899'],
        ])->assertOk()->assertJsonPath('saved', 4);
        $s = $this->settings();
        $this->assertSame('Hello po {name}!', $s->get('Page Uno', 'chatbot', 'main_flow'));
        $this->assertSame("- One\n- Two", $s->get('Page Uno', 'chatbot', 'selling_points'));
        $this->assertSame("https://img.example/a.jpg\nhttps://img.example/b.jpg", $s->get('Page Uno', 'chatbot', 'product_photos'));
        $this->assertNull($s->get('Page Uno', 'chatbot', 'price'));
        $rows = PageSetting::where('page_name', 'Page Uno')->where('key', 'main_flow')->orderBy('id')->get();
        $this->assertSame([false, true], $rows->pluck('active')->map(fn ($a) => (bool) $a)->all());
        $this->assertSame($ceo->id, (int) $rows->last()->created_by);
        $hist = $this->api('history', ['page' => '1001', 'key' => 'main_flow'])->assertOk()->json('versions');
        $this->assertSame(['Hello po {name}!', 'Hi po {name}!'], array_column($hist, 'value'));
        $this->api('history', ['page' => '1001', 'key' => 'who_buys'])->assertOk();

        // Someone else changed it since: nothing is saved (409), unless forced.
        $s->set('Page Uno', 'chatbot', 'main_flow', 'Changed by Ana');
        $save(['main_flow' => ['value' => 'Mine', 'was' => 'Hello po {name}!'], 'who_buys' => ['value' => 'Moms', 'was' => '']])
            ->assertStatus(409)->assertJsonPath('conflicts.0.key', 'main_flow');
        $this->assertNull($s->get('Page Uno', 'chatbot', 'who_buys'));
        $save(['main_flow' => ['value' => 'Mine', 'was' => 'Hello po {name}!']], true)->assertOk();
        $this->assertSame('Mine', $s->get('Page Uno', 'chatbot', 'main_flow'));

        // A bad value or a system key: nothing is saved.
        $save(['picture' => ['value' => 'not a link', 'was' => ''], 'who_buys' => ['value' => 'Moms', 'was' => '']])->assertStatus(422);
        $save(['problem_ack.abc123' => ['value' => 'x', 'was' => '2026-12-17 10:00']])->assertStatus(422);
        $save(['shop_details' => ['value' => 'x', 'was' => '']])->assertStatus(422);
        $save(['product_photos' => ['value' => implode("\n", array_fill(0, 6, 'https://img.example/x.jpg')), 'was' => '']])->assertStatus(422);
        $this->assertNull($s->get('Page Uno', 'chatbot', 'who_buys'));
        $this->assertSame('2026-12-17 10:00', $s->get('Page Uno', 'chatbot', 'problem_ack.abc123'));

        // The flow: a flow name from the list, or none.
        if (Schema::hasTable('chatbot_flows')) {
            $save([], false, 'No such flow')->assertStatus(422);
        }
    }

    public function test_copy_values_is_the_whole_row_in_the_old_grid_order(): void
    {
        $this->actingAs($this->user());
        $row = $this->api('row', ['page' => '1001'])->assertOk()->json();
        $old = array_column($this->getJson('/chatbot/data')->json('columns'), 'key');
        // Amendment 421-4: exactly the old grid's row: its columns without FLOW, no page columns in front.
        $this->assertSame(array_values(array_diff($old, ['flow'])), $row['columns']);
        $this->assertSame('1 box - 499 / 2 boxes - 899', $row['cells'][0]);
        $at = array_search('main_flow', $row['columns'], true);
        $this->assertSame('Hi po {name}!', $row['cells'][$at]);
        $this->assertSame(count($row['columns']), count(explode("\t", explode("\n", $row['text'])[0])) - substr_count($row['text'], "\n") * 0);
        $this->assertStringNotContainsString(self::TOKEN, json_encode($row));
        $this->assertNotContains('problem_ack.abc123', $row['columns']);

        // From another page: its editable values.
        $vals = $this->api('values', ['page' => '2002'])->assertOk()->json('values');
        $this->assertSame('Dos main flow', $vals['main_flow']);
        $this->assertArrayNotHasKey('shop_details', $vals);
    }

    public function test_the_team_page_access_follows_the_org_chart_switch(): void
    {
        $this->teamA(['Page Uno']);
        $staff = User::findOrFail(self::STAFF);

        // Switch off: every page of the company, as before.
        $this->actingAs($staff);
        $this->assertSame(['Page Dos', 'Page Uno'], array_column($this->api('list')->assertOk()->json('pages'), 'page'));

        // Switch on: the team's pages only, on every endpoint.
        TeamPages::setByChart(Company::current(), true);
        $this->actingAs($staff->fresh());
        $this->assertSame(['Page Uno'], array_column($this->api('list')->assertOk()->json('pages'), 'page'));
        $this->api('page', ['page' => '2002'])->assertNotFound();
        $this->api('row', ['page' => '2002'])->assertNotFound();
        $this->api('values', ['page' => 'Page Dos'])->assertNotFound();
        $this->postJson('/chatbot/pages-api/save', ['page' => '2002', 'changes' => ['main_flow' => ['value' => 'x', 'was' => 'Dos main flow']]])->assertNotFound();
        $this->get('/chatbot/pages/2002')->assertNotFound();
        $this->get('/chatbot/pages/1001')->assertOk();
        $this->assertSame(['Page Uno'], array_column($this->getJson('/chatbot/data')->json('rows'), 'page'));
        $this->api('history', ['page' => '2002', 'key' => 'main_flow'])->assertStatus(422);
        $this->assertSame('Dos main flow', $this->settings()->get('Page Dos', 'chatbot', 'main_flow'));

        // The CEO still sees every page.
        $this->actingAs($this->user());
        $this->assertSame(['Page Dos', 'Page Uno'], array_column($this->api('list')->json('pages'), 'page'));
    }

    public function test_replace_uploads_the_picture_through_the_site_to_the_image_host_and_says_when_the_key_is_missing(): void
    {
        $this->actingAs($this->user());
        $upload = fn (string $key, ?UploadedFile $file = null) => $this->withHeader('Accept', 'application/json')
            ->post('/chatbot/pages-api/upload', ['page' => '1001', 'key' => $key, 'file' => $file ?? UploadedFile::fake()->image('step.png', 40, 40)]);

        // No key anywhere: refused with its own code, nothing sent.
        config(['services.image_host.key' => null]);
        $upload('seq_img_2')->assertStatus(422)->assertJsonPath('code', 'image_host_key_missing');

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(['https://botcake.pro/api/v1/images' => Http::response(['id' => 7, 'url' => 'https://botcake.pro/i/abc123.png',
            'folder' => ['id' => 3, 'name' => '1001'], 'width' => 40, 'height' => 40, 'bytes' => 200], 201)]);
        // The company's own key (encrypted, per company) wins over the config.
        config(['services.image_host.key' => 'ih_config_key']);
        \App\Models\AppSetting::set(\App\Services\Chatbot\ImageHost::SETTING, Crypt::encryptString('ih_company_key'));

        $upload('seq_img_2')->assertOk()->assertJsonPath('url', 'https://botcake.pro/i/abc123.png');
        Http::assertSent(fn ($r) => $r->url() === 'https://botcake.pro/api/v1/images' && $r->hasHeader('Authorization', 'Bearer ih_company_key')
            && collect($r->data())->contains(fn ($part) => ($part['name'] ?? '') === 'folder' && ($part['contents'] ?? '') === '1001'));
        // Into the draft only: nothing saved until Save.
        $this->assertNull($this->settings()->get('Page Uno', 'chatbot', 'seq_img_2'));

        // Only picture fields, only real pictures, only the person's pages.
        $upload('main_flow')->assertStatus(422);
        $upload('picture', UploadedFile::fake()->create('notes.txt', 3, 'text/plain'))->assertStatus(422);
        $this->withHeader('Accept', 'application/json')->post('/chatbot/pages-api/upload', ['page' => '9999', 'key' => 'picture',
            'file' => UploadedFile::fake()->image('a.png')])->assertNotFound();
        // The Image Host refusing the key is said plainly.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['https://botcake.pro/*' => Http::response(['error' => 'unauthorized', 'message' => 'x'], 401)]);
        $upload('picture')->assertStatus(422)->assertJsonPath('error', 'The Image Host refused the key.');
    }

    public function test_follow_up_steps_show_the_real_send_timing_of_the_page_sequence(): void
    {
        foreach (['2026_10_23_100000_create_chatbot_tables.php', '2026_10_24_100000_add_draft_to_chatbot_flows.php', '2026_10_26_100000_create_chatbot_sequence_tables.php'] as $m) {
            $table = str_contains($m, 'sequence') ? 'chatbot_sequences' : (str_contains($m, 'draft') ? null : 'chatbot_flows');
            if ($table !== null && Schema::hasTable($table)) continue;
            if ($table === null && Schema::hasColumn('chatbot_flows', 'draft_graph')) continue;
            Artisan::call('migrate', ['--path' => 'database/migrations/' . $m, '--force' => true]);
        }
        $this->actingAs($this->user());
        $node = fn (string $text) => ['nodes' => [['id' => 'n1', 'type' => 'send', 'config' => ['items' => [['type' => 'text', 'value' => $text]]]]], 'edges' => []];
        $f1 = DB::table('chatbot_flows')->insertGetId(['name' => 'FU one', 'graph' => json_encode($node('{{Seq Img 1}} {{Seq 1}}')), 'created_at' => now(), 'updated_at' => now()]);
        $f2 = DB::table('chatbot_flows')->insertGetId(['name' => 'FU two', 'graph' => json_encode($node('{{Seq 2}}')), 'created_at' => now(), 'updated_at' => now()]);
        $seq = DB::table('chatbot_sequences')->insertGetId(['name' => 'Follow-ups', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('chatbot_sequence_steps')->insert([
            ['sequence_id' => $seq, 'position' => 1, 'delay_amount' => 3, 'delay_unit' => 'hours', 'flow_id' => $f1, 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['sequence_id' => $seq, 'position' => 2, 'delay_amount' => 1, 'delay_unit' => 'days', 'flow_id' => $f2, 'active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $main = DB::table('chatbot_flows')->insertGetId(['name' => 'Main', 'graph' => json_encode(['nodes' => [['id' => 's', 'type' => 'sequence', 'config' => ['action' => 'subscribe', 'sequence_id' => $seq]]], 'edges' => []]),
            'created_at' => now(), 'updated_at' => now()]);
        $this->settings()->set('Page Uno', 'chatbot', 'flow_id', (string) $main, false, null, true);

        $this->assertSame(['1' => 'After 3 hours', '2' => 'After 1 day'], $this->api('page', ['page' => '1001'])->assertOk()->json('followup_timing'));
        // A page whose flow has no sequence: no timing (the steps show their order only).
        $this->assertSame([], $this->api('page', ['page' => '2002'])->assertOk()->json('followup_timing'));
    }

    public function test_a_role_without_the_screen_is_refused(): void
    {
        $this->actingAs($this->user('Data Encoder', 'enc@example.test'));
        $this->get('/chatbot/pages')->assertForbidden();
        $this->get('/chatbot/pages/1001')->assertForbidden();
        $this->api('list')->assertForbidden();
        $this->api('nope')->assertNotFound();
    }

    /** Speed (done-when): 124 pages with long prompts and messages: the list is one request under 300 KB. */
    public function test_the_list_of_124_pages_with_long_prompts_is_one_small_request(): void
    {
        $s = $this->settings();
        $long = str_repeat('Mahabang prompt para sa AI ng page na ito. ', 250); // ~11 KB each
        for ($i = 1; $i <= 122; $i++) {
            $name = sprintf('Shop %03d', $i);
            $this->page($name, (string) (5000 + $i));
            foreach (['prompt_1', 'prompt_2', 'prompt_3', 'main_flow', 'seq_1', 'seq_2', 'seq_3'] as $k) $s->set($name, 'chatbot', $k, $long);
            $s->set($name, 'chatbot', 'price', '1 box - 499 / 2 boxes - 899 / 3 boxes - 1199');
            $s->set($name, 'chatbot', 'item_name_in_jnt_dashboard', 'PRODUCT ' . $i);
        }
        $this->actingAs($this->user());
        $queries = 0;
        DB::listen(function () use (&$queries) { $queries++; });
        $t0 = microtime(true);
        $res = $this->api('list')->assertOk();
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $bytes = strlen($res->getContent());

        $this->assertCount(124, $res->json('pages'));
        $this->assertLessThan(300 * 1024, $bytes, "list of 124 pages: {$bytes} bytes");
        $this->assertStringNotContainsString('Mahabang prompt', $res->getContent());
        $this->assertLessThan(60, $queries, "list of 124 pages: {$queries} queries");
        fwrite(STDERR, "\n[421 speed] list 124 pages: {$bytes} bytes, {$queries} queries, {$ms} ms (sqlite)\n");
    }

    /** The company's chart: team A holds $pages, STAFF (Marketing) in it; the identity switch on. */
    private function teamA(array $pages): void
    {
        DB::table('users')->insert(['id' => self::STAFF, 'name' => 'Staff A', 'email' => 'staff.a@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('employee_profiles')->updateOrInsert(['user_id' => self::STAFF], ['name' => 'Staff A', 'role' => 'Marketing', 'status' => 'Active']);
        $co = Company::current();
        $box = fn (int $n) => sprintf('a%011d', $n);
        $chart = ['v' => OrgChart::VERSION, 'adds' => [], 'boxes' => [
            ['id' => $box(1), 'title' => 'CEO', 'parent_id' => null, 'user_id' => null],
            ['id' => $box(3), 'title' => 'Team A', 'parent_id' => $box(1), 'user_id' => null],
            ['id' => $box(4), 'title' => 'Staff A', 'parent_id' => $box(3), 'user_id' => self::STAFF],
        ], 'org' => ['levels' => OrgChart::DEFAULT_LEVELS, 'team_level' => OrgChart::DEFAULT_TEAM_LEVEL,
            'roles' => ['CEO' => 'ceo', 'Marketing' => 'staff'],
            'boxes' => [$box(3) => ['level' => 'team-leader', 'team' => ['name' => 'A', 'pages' => $pages]]], 'held' => []]];
        foreach ([\App\Support\OrgChart\OrgChartStore::class] as $store) {
            $chartKey = (new \ReflectionMethod($store, 'chartKey'))->invoke(null, $co);
            $versionKey = (new \ReflectionMethod($store, 'versionKey'))->invoke(null, $co);
        }
        foreach ([$chartKey => json_encode($chart), $versionKey => '1', 'site_identity.enabled' => '1'] as $k => $v) {
            DB::table('app_settings')->updateOrInsert(['key' => $k], ['value' => $v]);
        }
        if (!Schema::hasTable('nav_links')) {
            Artisan::call('migrate', ['--path' => 'database/migrations/2026_05_18_140000_create_nav_links_and_visibility_tables.php', '--force' => true]);
        }
        $link = DB::table('nav_links')->where('route_url', '/chatblast')->value('id')
            ?? DB::table('nav_links')->insertGetId(['key' => 'chatblast421', 'label' => 'Chatblast', 'route_url' => '/chatblast', 'sort_order' => 99, 'is_active' => true]);
        DB::table('nav_link_role_visibility')->updateOrInsert(['nav_link_id' => $link, 'role' => 'Marketing'], ['is_visible' => true]);
        Company::flush();
    }
}
