<?php

namespace Tests\Feature\Chatblast;

use App\Console\Commands\ChatbotProblemsWarm;
use App\Services\Chatbot\BotHealth;
use App\Services\Chatbot\ChatEchoes;
use App\Services\Chatbot\ProblemsPanel;
use App\Services\ChatblastSetupCheck;
use App\Services\PageSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Spec 317: the problems banner (ProblemsPanel) and the echo Bot Health (ChatEchoes::health) are computed only by
 * chatbot:problems-warm and stored; a page reads the stored result and never runs the banner's queries. The "older CBB
 * echo" check looks back ECHO_LOOKBACK_DAYS (7, amendment 317-1) before the window, per page, in chunks of PSID_CHUNK.
 * Now: 2026-10-27 12:00; the echo window is 11:00–12:00 (its early edge 10:59:30).
 */
class ProblemsBannerBackgroundTest extends ChatblastTestCase
{
    private const RESTRICTED = 'Botcake said "You are temporarily restricted from sending messages" (HTTP 200)';
    private const APP = ['chatbot_builder' => '573598697063667', 'forbeast' => '1115162827653315'];
    private const MAIN_FLOW = 7;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_22_100000_widen_source_on_botcake_psids.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_inbox_indexes.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_28_100000_create_chatbot_ai_requests_table.php',
            'database/migrations/2026_10_29_100000_create_botcake_send_requests_table.php',
            'database/migrations/2026_10_30_098000_add_raw_to_chatbot_replies.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
            'database/migrations/2026_11_06_100000_add_chat_index_to_chatbot_replies.php',
            'database/migrations/2026_11_08_100000_create_chatbot_comment_events_table.php',
            'database/migrations/2026_11_09_100000_add_via_to_chatbot_replies.php',
        ]]);
        $this->travelTo('2026-10-27 12:00:00');
        $this->page('Page Uno', '1001');
        DB::table('page_settings')->insert(['page_name' => 'Page Uno', 'provider' => 'chatbot', 'key' => 'flow_id', 'value' => (string) self::MAIN_FLOW,
            'active' => true, 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00']);
        DB::table('macro_output')->insert(['PAGE' => 'Page Uno', 'ts_date' => '2026-10-27']);
        Cache::put('chat-echoes:page:1001', now()->getTimestamp(), 3600); // naka-hook sa echo ng Forbeast
    }

    private function chat(string $psid, string $at): void
    {
        DB::table('botcake_chats')->insert(['page_id' => '1001', 'page_name' => 'Page Uno', 'psid' => $psid, 'message' => 'hi',
            'payload' => json_encode(['source' => 'gateway']), 'received_at' => $at]);
    }

    private function echo(string $psid, string $sender, string $at): void
    {
        DB::table('chatbot_events')->insert(['page_id' => 1001, 'psid' => (int) $psid, 'type' => ChatEchoes::TYPE, 'created_at' => $at,
            'detail' => json_encode(['mid' => 'm_' . $psid . '_' . $sender . '_' . $at, 'app_id' => self::APP[$sender], 'sender' => $sender, 'hash' => 'x', 'text' => 'Hi'])]);
    }

    /** A customer answered by the CBB and by the Likha bot's main flow at 11:MM (a main-flow double when new). */
    private function doubled(string $psid, string $hhmm): void
    {
        $this->chat($psid, '2026-10-27 ' . $hhmm . ':00');
        $this->echo($psid, 'chatbot_builder', '2026-10-27 ' . $hhmm . ':05');
        DB::table('chatbot_replies')->insert(['page_id' => 1001, 'psid' => (int) $psid, 'flow_id' => self::MAIN_FLOW, 'node_id' => 'n1', 'kind' => 'send',
            'status' => 'sent', 'sent_at' => '2026-10-27 ' . $hhmm . ':08']);
        $this->echo($psid, 'forbeast', '2026-10-27 ' . $hhmm . ':10');
    }

    private function restricted(): void
    {
        foreach (['11:20:00', '11:30:00', '11:40:00'] as $t) {
            DB::table('chatbot_replies')->insert(['page_id' => 1001, 'psid' => 7001, 'node_id' => 'n1', 'kind' => 'send', 'status' => 'failed',
                'error' => self::RESTRICTED, 'http' => 200, 'sent_at' => '2026-10-27 ' . $t]);
        }
    }

    private function setupX(): void
    {
        app(PageSettings::class)->set('Page Uno', 'botcake', ChatblastSetupCheck::CHECK_KEY,
            json_encode(['at' => '2026-10-27 11:00:00', 'ok' => false, 'x' => ['No flow named UPDATE SHIPPING STATUS 2026']]), false, null, true);
    }

    /** The banner's lines on a page (text only), and the SQL the request ran. */
    private function visit(string $url = '/chatbot/inbox'): array
    {
        $sql = [];
        DB::listen(function ($q) use (&$sql) {
            $sql[] = $q->sql;
        });
        $html = $this->get($url)->assertOk()->getContent();
        preg_match_all('#<li data-level="(\w+)" data-kind="[^"]*"[^>]*>(.*?)(?=<a |<span|</li>)#s', $html, $m, PREG_SET_ORDER);

        return ['html' => $html, 'lines' => array_map(fn ($x) => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($x[2])))), $m), 'sql' => $sql];
    }

    private function bannerSql(array $sql): array
    {
        return array_values(array_filter($sql, fn ($s) => preg_match('#\b(from|join)\s+["`]?(chatbot_events|chatbot_ai_requests)\b#i', $s)));
    }

    // ── PB-1 ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_S_317_1_1_an_empty_store_renders_checking_and_runs_no_banner_query_on_the_request(): void
    {
        $this->restricted();
        $this->setupX();
        $this->doubled('7001', '11:20');
        Log::spy();

        $this->actingAs($this->user());
        foreach (['/chatbot', '/chatbot/inbox', '/chatblast/page-settings'] as $url) {
            $p = $this->visit($url);
            $this->assertStringContainsString('data-alert="problems-checking"', $p['html'], $url);
            $this->assertStringContainsString('Checking for problems…', $p['html']);
            $this->assertStringNotContainsString('with problems (', $p['html'], 'no banner computed inline');
            $this->assertSame([], $this->bannerSql($p['sql']), $url . ': no banner query on the web request ' . json_encode($this->bannerSql($p['sql'])));
        }
        $this->assertSame(['pages' => [], 'measured' => 0, 'at' => null], app(ChatEchoes::class)->health(), 'the echo health is not computed inline either');
        // One warning for the missing store (the scheduler may not run), not one per page.
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains((string) $m, 'nothing stored yet'))->once();
    }

    public function test_S_317_1_2_two_overlapping_runs_the_second_skips_and_the_schedule_is_one_at_a_time(): void
    {
        $this->setupX();
        $held = Cache::lock(ChatbotProblemsWarm::LOCK, 60);
        $this->assertTrue($held->get());
        Log::spy();
        $this->assertSame(0, Artisan::call('chatbot:problems-warm'));
        $this->assertNull(Cache::get(ProblemsPanel::STORE), 'the second run stored nothing');
        Log::shouldHaveReceived('info')->withArgs(fn ($m) => str_contains((string) $m, 'skipped: the previous run is still going'))->once();

        $held->release();
        $this->assertSame(0, Artisan::call('chatbot:problems-warm'));
        $this->assertNotNull(Cache::get(ProblemsPanel::STORE));

        Artisan::call('schedule:list'); // loads routes/console.php
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'chatbot:problems-warm'));
        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(15, $event->expiresAt);
        $this->assertTrue($event->onOneServer);
        $this->assertTrue($event->runInBackground);
        $this->assertGreaterThan(60, ProblemsPanel::STORE_SECONDS, 'the store outlives the interval');
        $this->assertGreaterThan(60, ChatEchoes::HEALTH_STORE_SECONDS);
    }

    public function test_S_317_1_3_a_stored_result_shows_the_same_banner_and_the_page_reads_only_the_store(): void
    {
        $this->restricted();
        $this->setupX();
        $this->doubled('7101', '11:30');
        $this->assertSame(0, Artisan::call('chatbot:problems-warm'));

        $this->actingAs($this->user());
        $p = $this->visit();
        $this->assertStringContainsString('⚠ 1 page with problems (1 urgent)', $p['html']);
        $this->assertSame([
            '🟠 Page restricted by Facebook: 3 of 4 sends failed since 11:20',
            '🟠 Main flow double: 1 new customer answered by both CBB and the Likha bot in the last 60 min (new customers: 1, answered by CBB: 1)',
            '🟠 No shipping status setup: No flow named UPDATE SHIPPING STATUS 2026',
        ], $p['lines'], json_encode($p['lines'], JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('data-problems-age', $p['html'], 'fresh: no age shown');
        $this->assertSame([], $this->bannerSql($p['sql']), 'the page reads the store, not the tables');

        // /chatbot/health reads the same stored echo numbers.
        $row = collect($this->get('/chatbot/health')->assertOk()->viewData('echoes')['pages'])->firstWhere('page_id', '1001');
        $this->assertSame([1, 1, 1], [$row['main_doubles'], $row['new_customers'], $row['cbb_new']]);
    }

    public function test_S_317_1_4_a_failed_run_keeps_the_last_good_result_with_its_age_and_logs_one_warning(): void
    {
        $this->restricted();
        $this->setupX();
        Artisan::call('chatbot:problems-warm');

        $this->travel(4)->minutes(); // 12:04: two runs missed already
        $this->mock(BotHealth::class, fn ($m) => $m->shouldReceive('problems')->andThrow(new \RuntimeException('Lost connection to MySQL server')));
        Log::spy();
        $this->assertSame(1, Artisan::call('chatbot:problems-warm'));
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains((string) $m, 'chatbot:problems-warm failed sends'))->once();

        $this->actingAs($this->user());
        $p = $this->visit();
        $this->assertContains('🟠 Page restricted by Facebook: 3 of 3 sends failed since 11:20', $p['lines'], 'the last good send line stays ' . json_encode($p['lines'], JSON_UNESCAPED_UNICODE));
        $this->assertMatchesRegularExpression('#data-problems-age>· as of 12:00<#', $p['html'], 'with its age');

        // A part older than STORE_SECONDS is no longer shown (an old problem is worse than none).
        // 12:16: the store written at 12:04 is still alive, but its send part is from 12:00: not shown, on the page or by a run.
        $this->travel(12)->minutes();
        $lines = $this->visit()['lines'];
        $this->assertNotContains('🟠 Page restricted by Facebook: 3 of 3 sends failed since 11:20', $lines);
        $this->assertContains('🟠 No shipping status setup: No flow named UPDATE SHIPPING STATUS 2026', $lines, 'the parts that ran stay');
        Artisan::call('chatbot:problems-warm');
        $this->assertNotContains('🟠 Page restricted by Facebook: 3 of 3 sends failed since 11:20', $this->visit()['lines']);

        // The whole run failing (not one part): nothing is written over the stored result; one warning.
        $before = Cache::get(ProblemsPanel::STORE);
        $this->mock(ProblemsPanel::class, fn ($m) => $m->shouldReceive('warm')->andThrow(new \RuntimeException('boom')));
        Log::spy();
        $this->assertSame(1, Artisan::call('chatbot:problems-warm'));
        $this->assertSame($before, Cache::get(ProblemsPanel::STORE));
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains((string) $m, 'chatbot:problems-warm failed run'))->once();
    }

    // ── PB-2 ────────────────────────────────────────────────────────────────────────────────────────────────────

    private function echoRow(): array
    {
        return collect(app(ChatEchoes::class)->warm()['pages'])->firstWhere('page_id', '1001');
    }

    public function test_S_317_2_1_an_older_cbb_echo_within_7_days_still_marks_the_customer_old(): void
    {
        $this->echo('7201', 'chatbot_builder', '2026-10-21 09:00:00');  // 6 days before the window: a CBB loop
        $this->doubled('7201', '11:20');
        $this->echo('7202', 'chatbot_builder', '2026-10-20 10:59:30');  // exactly 7 days before the early edge: still inside
        $this->doubled('7202', '11:30');

        $row = $this->echoRow();
        $this->assertSame([0, 0, 0, 2], [$row['new_customers'], $row['cbb_new'], $row['main_doubles'], $row['leftovers']], 'old customers: leftovers, as before');
    }

    public function test_S_317_2_2_an_older_cbb_echo_beyond_7_days_no_longer_marks_the_customer_old(): void
    {
        $this->echo('7301', 'chatbot_builder', '2026-10-20 10:59:29'); // one second beyond the 7 days
        $this->doubled('7301', '11:20');
        $this->echo('7302', 'chatbot_builder', '2026-09-01 10:00:00'); // long ago
        $this->doubled('7302', '11:30');

        $row = $this->echoRow();
        $this->assertSame([2, 2, 2, 0], [$row['new_customers'], $row['cbb_new'], $row['main_doubles'], $row['leftovers']],
            'documented edge: a customer last answered by the CBB more than 7 days before the window counts as new again');
        $this->assertSame(7, ChatEchoes::ECHO_LOOKBACK_DAYS, 'one named constant');
    }

    public function test_S_317_2_3_the_older_echo_query_is_per_page_bounded_chunked_and_uses_the_page_psid_created_at_index(): void
    {
        $rows = [];
        for ($i = 0; $i < 450; $i++) {
            $rows[] = ['page_id' => '1001', 'page_name' => 'Page Uno', 'psid' => (string) (800000 + $i), 'message' => 'hi',
                'payload' => json_encode(['source' => 'gateway']), 'received_at' => '2026-10-27 11:30:00'];
        }
        foreach (array_chunk($rows, 100) as $chunk) DB::table('botcake_chats')->insert($chunk);
        $this->echo('800007', 'chatbot_builder', '2026-10-25 08:00:00'); // known to the CBB 2 days ago

        $older = [];
        DB::listen(function ($q) use (&$older) {
            if (preg_match('#from\s+["`]?chatbot_events["`]?#i', $q->sql) && str_contains($q->sql, '"created_at" <')) $older[] = $q;
        });
        $row = $this->echoRow();
        $this->assertSame(449, $row['new_customers'], 'the one known to the CBB is not new');

        $this->assertCount(3, $older, '450 customers in chunks of ' . ChatEchoes::PSID_CHUNK);
        foreach ($older as $q) {
            $this->assertMatchesRegularExpression('#"page_id" = \?#', $q->sql, 'one page per query');
            $this->assertStringContainsString('"created_at" >= ?', $q->sql, 'a lower bound');
            $this->assertContains('2026-10-20 10:59:30', $q->bindings, 'the window start (minus 30 s) minus 7 days');
            $this->assertContains('2026-10-27 10:59:30', $q->bindings);
        }
        $this->assertSame(ChatEchoes::PSID_CHUNK + 5, count($older[0]->bindings), 'the psids of one chunk, the page, two dates, the type and the sender');

        $plan = implode(' | ', array_map(fn ($r) => (string) $r->detail, DB::select('EXPLAIN QUERY PLAN ' . $older[0]->sql, $older[0]->bindings)));
        $this->assertStringContainsString('USING INDEX chatbot_events_page_id_psid_created_at_index', $plan, $plan);
    }
}
