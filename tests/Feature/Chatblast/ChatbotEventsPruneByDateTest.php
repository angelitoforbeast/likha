<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\ChatbotEvents;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Tests\Feature\Company\S368b\A\TwoCompanies;

require_once __DIR__ . '/../Company/368b/A/TwoCompanies.php';

/**
 * Spec 401: the 30-day clean-up of chatbot_events walks the table by created_at (not by id), within a time budget, and
 * deletes the same rows as the id walk did, per company.
 */
class ChatbotEventsPruneByDateTest extends ChatblastTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php', // the (type, created_at) index, as live
        ]]);
        $this->travelTo('2026-11-20 12:00:00'); // cutoff: 2026-10-21 12:00:00
        Sleep::fake(syncWithCarbon: true);
        config(['chatbot.events_prune.batch' => 2, 'chatbot.events_prune.window_minutes' => 10, 'chatbot.events_prune.pause_ms' => 0]);
    }

    private function event(int $id, int $page, string $at, string $type = 'run_started'): void
    {
        DB::table('chatbot_events')->insert(['id' => $id, 'page_id' => $page, 'psid' => 7001, 'type' => $type, 'detail' => '{}', 'created_at' => $at]);
    }

    /** Rows of both companies and of an unmapped page; ids out of time order (moved-in rows above 1e9). */
    private function seedEvents(): void
    {
        $this->event(1_000_000_001, 1001, '2026-10-01 10:00:00');
        $this->event(1_000_000_002, 2001, '2026-10-01 10:00:01', 'field');
        $this->event(5, 1001, '2026-10-21 11:59:59');                // one second before the cutoff: deleted
        $this->event(6, 2001, '2026-10-21 12:00:00');                // at the cutoff: kept
        $this->event(7, 1001, '2026-09-15 08:00:00', 'order');       // orders are kept
        $this->event(1_000_000_003, 2001, '2026-09-15 08:00:00', 'order');
        $this->event(3, 3001, '2026-10-02 00:00:00');                // a page of no company
        $this->event(4, 2001, '2026-08-01 00:00:00');                // a long gap before the next row
        $this->event(1_000_000_010, 1001, '2026-10-10 23:55:00');    // across a window edge
        $this->event(11, 1001, '2026-10-11 00:04:00');
        $this->event(9, 1001, '2026-11-19 10:00:00');                // recent: kept
        for ($i = 1; $i <= 5; $i++) {                                // more than a batch in one second, both companies
            $this->event(100 + $i, 1001, '2026-10-05 09:00:00');
            $this->event(1_000_000_200 + $i, 2001, '2026-10-05 09:00:00');
        }
        $this->event(150, 1001, '2026-10-05 09:00:00', 'order');
        $this->event(1_000_000_250, 2001, '2026-10-05 09:00:00', 'order');
    }

    /** The ids the id walk (before spec 401) deletes: per served company, its scope, older than 30 days, not an order. */
    private function todaysIds(): array
    {
        $ids = [];
        foreach (Company::served() as $co) {
            Company::as($co, function () use (&$ids) {
                array_push($ids, ...Company::scope(DB::table('chatbot_events'), 'page_id', null, 'id')->where('created_at', '<', now()->subDays(ChatbotEvents::KEEP_DAYS))
                    ->where('type', '<>', 'order')->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all());
            });
        }
        sort($ids);

        return $ids;
    }

    private function ids(): array
    {
        return DB::table('chatbot_events')->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    private function batchSelects(): array
    {
        return array_values(array_filter(DB::getQueryLog(), fn ($q) => str_starts_with($q['query'], 'select') && str_contains($q['query'], '"type" <>')));
    }

    public function test_S_401_1_two_companies_delete_exactly_todays_rows_each_in_its_own_pass(): void
    {
        $this->twoCompanies();
        $this->seedEvents();
        $all = $this->ids();
        $expected = $this->todaysIds();
        $this->assertCount(16, $expected);

        $this->assertSame(16, ChatbotEvents::prune());

        $this->assertSame(array_values(array_diff($all, $expected)), $this->ids());
        $this->assertSame([3, 6, 7, 9, 150, 1_000_000_003, 1_000_000_250], $this->ids());
    }

    public function test_S_401_1_each_pass_deletes_only_its_own_companys_rows(): void
    {
        $this->twoCompanies();
        $this->seedEvents();
        $pageOf = DB::table('chatbot_events')->pluck('page_id', 'id')->map(fn ($v) => (int) $v)->all();
        DB::enableQueryLog();
        ChatbotEvents::prune();

        // The ids each pass deleted, by the pass's batch select before them (the default company, likha, also keeps rows
        // with no page id: its filter has "is null").
        $deleted = [];
        $pass = null;
        foreach (DB::getQueryLog() as $q) {
            if (str_contains($q['query'], '"type" <>')) $pass = str_contains($q['query'], 'is null') ? 'likha' : 'incepxion';
            if (str_starts_with($q['query'], 'delete from "chatbot_events"')) {
                foreach ($q['bindings'] as $id) $deleted[$pass][] = $pageOf[(int) $id];
            }
        }
        $this->assertSame(['likha', 'incepxion'], array_keys($deleted));
        $this->assertSame([1001], array_values(array_unique($deleted['likha'])));
        $this->assertSame([2001], array_values(array_unique($deleted['incepxion'])));
        $this->assertSame([3001, 2001, 1001], DB::table('chatbot_events')->where('type', '<>', 'order')->orderBy('id')->pluck('page_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_S_401_1_one_company_deletes_exactly_todays_rows_with_no_page_clause(): void
    {
        $this->seedEvents();
        $all = $this->ids();
        $expected = $this->todaysIds();
        $this->assertCount(17, $expected); // the unmapped page's row too: one company has every page
        DB::enableQueryLog();

        $this->assertSame(17, ChatbotEvents::prune());

        $this->assertSame(array_values(array_diff($all, $expected)), $this->ids());
        $this->assertStringNotContainsString('page_id', implode("\n", array_column(DB::getQueryLog(), 'query')));
    }

    public function test_S_401_2_each_batch_reads_one_created_at_window_through_the_created_at_index(): void
    {
        $this->twoCompanies();
        $this->seedEvents();
        DB::enableQueryLog();
        ChatbotEvents::prune();

        $batches = $this->batchSelects();
        $this->assertNotEmpty($batches);
        $windows = [];
        foreach ($batches as $q) {
            $this->assertStringContainsString('indexed by chatbot_events_created_at_index', $q['query']);
            $this->assertStringContainsString('"created_at" >= ? and "created_at" < ?', $q['query']);
            $this->assertStringContainsString('order by "created_at" asc, "id" asc limit 2', $q['query']);
            // The window: at most max_window_minutes (60) wide and never past the cutoff.
            [$from, $to] = array_values(array_filter($q['bindings'], fn ($b) => is_string($b) && preg_match('/^\d{4}-\d\d-\d\d /', $b)));
            $windows[] = strtotime($to) - strtotime($from);
            $this->assertLessThanOrEqual(3600, end($windows));
            $this->assertLessThanOrEqual('2026-10-21 12:00:00', $to);
        }
        foreach (array_column(DB::getQueryLog(), 'query') as $sql) {
            if (str_contains($sql, 'chatbot_events')) $this->assertStringNotContainsString('order by "id"', $sql);
        }
        // Each pass starts at the start date (2025-01-01) and the empty months grow the window to an hour (the 60-minute
        // cap): about one probe an hour of the 22 months to the cutoff per company (~16,000), not one per 10 minutes (~95,000).
        $this->assertContains('2025-01-01 00:00:00', $batches[0]['bindings']);
        $this->assertContains(3600, $windows);
        $this->assertLessThan(2 * 16500, count($batches));
    }

    /** Amendment 401-1: with two companies, every prune statement on chatbot_events carries the company filter. */
    public function test_S_401_2_no_prune_statement_reads_chatbot_events_without_the_company_filter(): void
    {
        $this->twoCompanies();
        $this->seedEvents();
        DB::enableQueryLog();
        ChatbotEvents::prune();

        $statements = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_contains($q, '"chatbot_events"')));
        $this->assertNotEmpty($statements);
        $selects = 0;
        foreach ($statements as $sql) {
            if (str_starts_with($sql, 'delete')) {
                // A delete takes only the ids its pass's scoped select returned.
                $this->assertMatchesRegularExpression('/^delete from "chatbot_events" where "id" in \(/', $sql);
                continue;
            }
            $selects++;
            $this->assertMatchesRegularExpression('/"page_id" in \(/', $sql, 'every read has the company filter: ' . $sql);
            $this->assertStringNotContainsString('min(', strtolower($sql));
        }
        $this->assertSame(count($this->batchSelects()), $selects, 'no read but the batch select');
    }

    public function test_S_401_2_the_window_goes_back_to_ten_minutes_where_rows_are(): void
    {
        $this->seedEvents();
        DB::enableQueryLog();
        ChatbotEvents::prune();

        $batches = $this->batchSelects();
        foreach ($batches as $k => $q) {
            if ($k === 0) continue;
            $prev = $batches[$k - 1];
            [$pf, $pt] = [$prev['bindings'][0], $prev['bindings'][1]];
            [$f, $t] = [$q['bindings'][0], $q['bindings'][1]];
            $w = strtotime($t) - strtotime($f);
            $pw = strtotime($pt) - strtotime($pf);
            // A window is at most twice the one before, or back to 10 minutes (or cut by the cutoff).
            $this->assertTrue($w <= 2 * $pw || $w <= 600 || $t === '2026-10-21 12:00:00', "window $f..$t after $pf..$pt");
        }
        // Where rows were found the next window is 10 minutes: the one after the 2026-10-05 09:00 batch.
        $after = array_values(array_filter($batches, fn ($q) => $q['bindings'][0] === '2026-10-05 09:00:00'));
        $this->assertNotEmpty($after);
        $this->assertSame(600, strtotime($after[0]['bindings'][1]) - strtotime($after[0]['bindings'][0]));
    }

    public function test_S_401_3_the_start_date_is_a_setting(): void
    {
        config(['chatbot.events_prune.start' => '2026-09-30 00:00:00']);
        $this->event(1, 1001, '2026-09-29 10:00:00'); // older than the start: not reached (no such row exists live)
        $this->event(2, 1001, '2026-10-01 10:00:00');
        DB::enableQueryLog();
        ChatbotEvents::prune(60);

        $this->assertSame('2026-09-30 00:00:00', $this->batchSelects()[0]['bindings'][0]);
        $this->assertSame([1], $this->ids());
    }
    public function test_S_401_3_the_budget_stops_a_run_and_the_next_run_goes_on_from_there(): void
    {
        config(['chatbot.events_prune.pause_ms' => 1000]);
        for ($i = 0; $i < 10; $i++) $this->event(1_000_000_000 - $i, 1001, sprintf('2026-10-01 10:%02d:00', $i)); // newest has the smallest id
        $this->event(50, 1001, '2026-11-19 10:00:00');

        $first = ChatbotEvents::prune(3); // 1 s pause per batch of 2: three batches, then the budget is spent
        $this->assertSame(6, $first);
        $this->assertSame(['day' => '2026-11-20', 'at' => '2026-10-01 10:05:00'], Cache::get(ChatbotEvents::PRUNE_CURSOR . Company::default()));

        DB::enableQueryLog();
        $this->assertSame(4, ChatbotEvents::prune(60));
        $this->assertSame('2026-10-01 10:05:00', $this->batchSelects()[0]['bindings'][0], 'the next run starts where the last one stopped');
        $this->assertSame([50], $this->ids());
        $this->assertStringStartsWith('2026-10-21 12:00:0', Cache::get(ChatbotEvents::PRUNE_CURSOR . Company::default())['at']);
    }

    public function test_S_401_3_the_first_run_of_a_day_starts_again_from_the_start_date(): void
    {
        $this->event(1, 1001, '2026-10-01 10:00:00');
        ChatbotEvents::prune(60);
        $this->assertSame([], $this->ids());

        // A row moved in later with an old date: the same day's runs go on from the cursor, the next day's from the start date.
        $this->event(2, 1001, '2026-09-01 10:00:00');
        ChatbotEvents::prune(60);
        $this->assertSame([2], $this->ids());

        $this->travelTo('2026-11-21 00:30:00'); // the next day (Manila)
        ChatbotEvents::prune(60);
        $this->assertSame([], $this->ids());
    }

    public function test_S_401_3_the_command_takes_a_budget_and_two_companies_share_it(): void
    {
        $this->twoCompanies();
        config(['chatbot.events_prune.pause_ms' => 1000]);
        for ($i = 0; $i < 10; $i++) {
            $this->event(100 + $i, 1001, sprintf('2026-10-01 10:%02d:00', $i));
            $this->event(200 + $i, 2001, sprintf('2026-10-01 10:%02d:30', $i));
        }

        Artisan::call('botcake:prune-chats', ['--budget' => 4]); // 2 s each: two batches of 2 per company

        $this->assertSame(6, DB::table('chatbot_events')->where('page_id', 1001)->count());
        $this->assertSame(6, DB::table('chatbot_events')->where('page_id', 2001)->count());
        $this->assertStringContainsString('chatbot_events: 8 row(s)', Artisan::output());
    }
}
