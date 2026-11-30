<?php

namespace Tests\Feature\OrderEncode;

use App\Models\MacroOutput;
use App\Models\PageSetting;
use App\Services\Chatbot\ProblemAcks;
use App\Services\Chatbot\ProblemsPanel;
use App\Services\OrderEncode\PurchaseEvents;
use App\Services\OrderEncode\PurchaseEventsTable;
use App\Services\PageSettings;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 327, amendment 1: ang mga tanggi bago ang Meta (desisyon 1), ang setup code ng Meta (2), ang ulit ng migration (3), ang
 * alert na walang row sa feed (4) at ang oras ng huling failure (5).
 */
class PurchaseEventsAmendment1Test extends PurchaseEventsTestCase
{
    private static function refusal(int $http, ?string $code): array
    {
        return [$http, $code === null ? '<html>' : ['error' => ['code' => $code, 'message' => 'SENTINEL']]];
    }

    private function state(MacroOutput $row): string
    {
        return (string) $this->event($row)->state;
    }

    private function now(): int
    {
        return now()->getTimestamp();
    }

    /** Ang linya ng alert ng page sa banner, pagkatapos ng warm. @return array<int, array> */
    private function banner(string $page = self::PAGE): array
    {
        app(ProblemsPanel::class)->warm();
        $panel = app(ProblemsPanel::class)->panel();
        $lines = [];
        foreach ($panel['pages'] ?? [] as $p) {
            if ($p['page'] === $page) foreach ($p['lines'] as $l) if (str_contains($l['text'], 'Purchase events')) $lines[] = $l;
        }

        return $lines;
    }

    // ---- Desisyon 1: ang tanggi bago ang Meta ----

    /** @return array<string, array{0: int, 1: ?string, 2: string}> http, code ng gateway, error_code */
    public static function refusals(): array
    {
        return [
            '401 unauthorized' => [401, 'unauthorized', 'unauthorized'], '401 without a code' => [401, null, 'http_401'],
            '403 page_kept' => [403, 'page_kept', 'page_kept'], '403 without a code' => [403, null, 'http_403'],
            '404 page_not_found' => [404, 'page_not_found', 'page_not_found'], '404 unknown_host' => [404, 'unknown_host', 'unknown_host'],
            '404 no endpoint yet' => [404, null, 'http_404'], '409 app_not_connected' => [409, 'app_not_connected', 'app_not_connected'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_s_327_a1_1_a_refusal_before_meta_holds_the_order_unused_and_it_is_sent_later_with_the_same_data(int $http, ?string $code, string $stored): void
    {
        $this->answers = [self::refusal($http, $code), [200, self::SENT]];
        $row = $this->newOrder();
        $this->work();
        $this->assertSame(['waiting', $stored, 0], $this->outcome($row));
        $this->assertSame([1800, $http, $this->now()], [$this->next($row), (int) $this->event($row)->http_status, (int) $this->event($row)->failed_at]);
        $this->assertNotSame('Other', PurchaseEvents::cause($stored));

        MacroOutput::whereKey($row->id)->update(['COD' => '1']);
        $this->at(1799);
        $this->sweep();
        $this->assertCount(1, $this->seen);
        $this->at(1800);
        $this->sweep();

        $this->assertSame(['sent', null, 1], $this->outcome($row));
        $this->assertNull($this->event($row)->failed_at);
        $this->assertSame([$this->seen[0]->url(), $this->seen[0]->data()], [$this->seen[1]->url(), $this->seen[1]->data()]);
    }

    public function test_s_327_a1_1_the_fixed_causes_are_all_different(): void
    {
        $causes = array_map(fn ($r) => PurchaseEvents::cause($r[2]), array_values(self::refusals()));
        $this->assertCount(8, array_unique($causes));
    }

    /** @return array<string, array{0: mixed}> */
    public static function ambiguous(): array
    {
        return ['no answer' => [0], '409 in_progress' => [self::refusal(409, 'in_progress')], '429' => [[429, '']], '500' => [[500, '']],
            '502 without a Meta code' => [self::meta(null)], '502 rate limit' => [self::meta(4)], 'an unconfirmed 200' => [[200, '<html>']], '202' => [[202, self::SENT]]];
    }

    #[DataProvider('ambiguous')]
    public function test_s_327_a1_1_after_an_ambiguous_answer_a_refusal_is_final(mixed $first): void
    {
        $this->answers = [$first, self::refusal(404, null)];
        $row = $this->newOrder();
        $this->work();
        $this->at(60);
        $this->sweep();
        $this->assertSame(['failed:setup', 'http_404', 2], $this->outcome($row));

        $this->answers = [[200, self::SENT]];
        $this->at(86400);
        $this->sweep();
        $this->assertCount(2, $this->seen, 'never resent');
        $this->assertSame('failed:setup', $this->state($row));
    }

    public function test_s_327_a1_1_a_refusal_then_an_ambiguous_answer_then_a_refusal_is_final(): void
    {
        $this->answers = [self::refusal(404, null), 0, self::refusal(403, 'page_kept')];
        $row = $this->newOrder();
        $this->work();
        $this->at(1800);
        $this->sweep();
        $this->assertSame([['waiting', 'no_answer', 1], null], [$this->outcome($row), $this->event($row)->failed_at]);
        $this->at(1860);
        $this->sweep();

        $this->assertSame(['failed:setup', 'page_kept', 2], $this->outcome($row));
    }

    public function test_s_327_a1_1_an_interrupted_call_counts_as_ambiguous(): void
    {
        $row = $this->newOrder();
        DB::table(PurchaseEvents::TABLE)->where('macro_output_id', $row->id)->update(['state' => 'sending', 'attempts' => 1, 'next_at' => $this->now() + 600]);
        $this->answers = [self::refusal(404, null)];
        $this->at(600);
        $this->sweep();

        $this->assertSame(['failed:setup', 'http_404', 2], $this->outcome($row));
    }

    public function test_s_327_a1_1_refusals_and_meta_setup_codes_pause_the_page_together(): void
    {
        $this->answers = [self::refusal(401, 'unauthorized'), self::meta(200), self::refusal(409, 'app_not_connected')];
        $rows = [$this->newOrder(), $this->newOrder(), $this->newOrder(), $this->newOrder()];
        foreach ($rows as $r) $this->send($r);

        $this->assertSame(['waiting', 'failed:setup', 'waiting', 'paused'], array_map(fn ($r) => $this->state($r), $rows));
        $this->assertCount(3, $this->seen);
        $this->answers = [[200, self::SENT]];
        foreach ([1800, 1860, 1920] as $at) {
            $this->at($at);
            $this->sweep();
        }
        $this->assertSame(['sent', 'failed:setup', 'sent', 'sent'], array_map(fn ($r) => $this->state($r), $rows), 'Meta was called for the second: never resent');
    }

    public function test_s_327_a1_1_a_held_order_past_6_days_fails_without_another_call(): void
    {
        $this->answers = [self::refusal(404, null)];
        $row = $this->newOrder();
        $this->work();
        $this->at(6 * 86400 + 1);
        $this->sweep();

        $this->assertSame([['failed', 'too_old', 0], 1], [$this->outcome($row), count($this->seen)]);
    }

    public function test_s_327_a1_1_a_held_order_takes_a_corrected_address_with_the_same_reference(): void
    {
        $this->answers = [self::refusal(404, 'unknown_host'), 0, [200, self::SENT]];
        $row = $this->newOrder();
        $this->work();
        config(['services.gateway.url' => 'https://fixed.example.test/api']);
        $this->at(1800);
        $this->sweep();
        $this->assertSame('https://fixed.example.test/api/v1/pages/1001/purchase-events', $this->seen[1]->url());
        $this->assertSame($this->seen[0]->data(), $this->seen[1]->data());

        // Pagkatapos ng sagot na hindi tiyak, nakapirmi na ang address.
        config(['services.gateway.url' => 'https://third.example.test/api']);
        $this->at(1860);
        $this->sweep();
        $this->assertSame([['failed', 'target_changed', 1], 2], [$this->outcome($row), count($this->seen)]);
    }

    public function test_s_327_a1_1_a_held_order_never_takes_a_new_reference_or_page_id(): void
    {
        $this->answers = [self::refusal(404, null)];
        [$a, $b] = [$this->newOrder(), $this->newOrder()];
        $this->send($a);
        $this->send($b);
        config(['order_encode.forbeast.site' => 'incepxion']);
        $this->at(1800);
        app(PurchaseEvents::class)->sweep();
        $this->send($a);
        config(['order_encode.forbeast.site' => 'likha']);
        $this->setting('botcake', 'page_id', '9009');
        $this->send($b);

        $this->assertSame([['failed', 'target_changed', 0], ['failed', 'target_changed', 0]], [$this->outcome($a), $this->outcome($b)]);
        $this->assertCount(2, $this->seen);
    }

    /** @return array<string, array{0: mixed}> */
    public static function finals(): array
    {
        return ['422 validation' => [[422, ['message' => 'x']]], '422 page_not_connected' => [self::refusal(422, 'page_not_connected')],
            '422 page_not_sendable' => [self::refusal(422, 'page_not_sendable')], '409 unknown' => [self::refusal(409, 'other')], '418' => [[418, '']]];
    }

    #[DataProvider('finals')]
    public function test_s_327_a1_1_a_422_and_other_4xx_stay_final_and_pause_nothing(mixed $answer): void
    {
        $this->answers = [$answer];
        for ($i = 0; $i < 5; $i++) $this->send($row = $this->newOrder());

        $this->assertSame(['failed', 1, 5], [$this->state($row), (int) $this->event($row)->attempts, count($this->seen)]);
        $this->assertSame([null, []], [Cache::get(PurchaseEvents::pauseKey(self::PAGE_ID)), $this->banner()]);
    }

    /** @return array<string, array{0: mixed}> */
    public static function trials(): array
    {
        return ['refused' => [self::refusal(404, null)], 'no answer' => [0], '500' => [[500, '']], 'a Meta setup code' => [self::meta(200)]];
    }

    #[DataProvider('trials')]
    public function test_s_327_a1_1_one_page_makes_one_trial_call_per_30_minutes_whatever_the_answer(mixed $answer): void
    {
        $this->answers = [self::refusal(404, null)];
        for ($i = 0; $i < 3; $i++) $this->send($this->newOrder());
        $this->seen = [];
        $this->answers = [$answer];
        $calls = [];
        for ($minute = 30; $minute < 120; $minute++) {
            $this->at($minute * 60);
            $this->send($this->newOrder()); // ang bagong order sa page na naka-pause ay hindi dagdag na tawag
            $this->sweep();
            $calls[$minute] = count($this->seen);
        }

        $this->assertSame([1, 1, 2, 2, 3, 3], [$calls[30], $calls[59], $calls[60], $calls[89], $calls[90], $calls[119]]);
    }

    #[DataProvider('trials')]
    public function test_s_327_a1_1_100_paused_pages_make_at_most_100_calls_per_30_minutes_and_10_a_minute(mixed $answer): void
    {
        $settings = $orders = $events = [];
        for ($p = 1; $p <= 100; $p++) {
            $base = ['page_name' => 'Page ' . $p, 'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()];
            foreach ([['botcake', 'page_id', (string) (5000 + $p)], ['forbeast', 'token', 'fbp_' . $p], ['meta', 'purchase_events', 'on']] as [$provider, $key, $value]) {
                $settings[] = $base + ['provider' => $provider, 'key' => $key, 'value' => $value];
            }
            for ($i = 0; $i < 4; $i++) {
                $id = 100000 + $p * 10 + $i;
                $orders[] = ['id' => $id, 'PAGE' => 'Page ' . $p, 'botcake_psid' => (string) $id, 'COD' => '998', 'created_at' => now(), 'updated_at' => now()];
                $events[] = ['macro_output_id' => $id, 'page_id' => (string) (5000 + $p), 'value' => '998.00', 'event_time' => $this->now(), 'state' => 'paused',
                    'next_at' => $this->now() + 6 * 86400, 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()];
            }
            Cache::put(PurchaseEvents::pauseKey((string) (5000 + $p)), $this->now() + 1800, 604800);
        }
        foreach ([['page_settings', $settings], ['macro_output', $orders], [PurchaseEvents::TABLE, $events]] as [$table, $rows]) {
            foreach (array_chunk($rows, 100) as $chunk) DB::table($table)->insert($chunk);
        }
        $this->answers = [$answer];
        $times = [];
        for ($minute = 0; $minute < 100; $minute++) {
            $this->at($minute * 60);
            $before = count($this->seen);
            $this->sweep();
            $this->assertLessThanOrEqual(10, count($this->seen) - $before, 'minute ' . $minute);
            foreach (array_slice($this->seen, $before) as $r) $times[$r->url()][] = $minute;
        }

        $this->assertSame([100, 300], [count($times), count($this->seen)], 'three windows: one call per page in each');
        foreach ($times as $url => $minutes) {
            for ($i = 1; $i < count($minutes); $i++) $this->assertGreaterThanOrEqual(30, $minutes[$i] - $minutes[$i - 1], $url);
        }
    }

    public function test_s_327_a1_1_a_busy_worker_gets_one_trial_job_per_page_and_a_lost_cache_makes_at_most_3_calls(): void
    {
        $this->answers = [self::refusal(404, null)];
        for ($i = 0; $i < 12; $i++) $this->send($this->newOrder());
        $this->assertCount(3, $this->seen);
        $jobs = $this->pushed();
        for ($minute = 30; $minute < 50; $minute++) {
            $this->at($minute * 60 - 1 + ($minute === 30 ? 1 : 0));
            DB::table(PurchaseEvents::TABLE)->where('state', 'waiting')->update(['next_at' => $this->now() + 9999]); // ang mga trial lang
            app(PurchaseEvents::class)->sweep();
        }
        $this->assertSame(1, $this->pushed() - $jobs, 'the worker is busy: no second job is added each minute');

        Cache::flush();
        $this->seen = [];
        for ($i = 0; $i < 5; $i++) $this->sweep();
        $this->assertLessThanOrEqual(3, count($this->seen));
    }

    // ---- Desisyon 2 ----

    public function test_s_327_a1_2_a_meta_setup_code_stays_failed_with_no_retry(): void
    {
        foreach ([3, 10, 102, 190, 200, 299] as $code) {
            $this->answers = [self::meta($code)];
            Cache::flush();
            $row = $this->newOrder();
            $this->send($row);
            $this->at(86400);
            $this->answers = [[200, self::SENT]];
            $this->sweep();
            $this->assertSame(['failed:setup', 1], [$this->state($row), (int) $this->event($row)->attempts], 'Meta ' . $code);
            $this->at(0);
        }
    }

    // ---- Desisyon 3: ang ulit ng migration ----

    private function migration(): object
    {
        return require base_path(self::MIGRATION);
    }

    /** @return array<string, array<int, string>> */
    private function indexes(): array
    {
        return collect(Schema::getIndexes(PurchaseEvents::TABLE))->reject(fn ($i) => $i['primary'])->mapWithKeys(fn ($i) => [$i['name'] => $i['columns']])->sortKeys()->all();
    }

    public function test_s_327_a1_3_a_rerun_adds_only_the_missing_indexes_and_ready_waits_for_the_last_one(): void
    {
        $all = $this->indexes();
        $this->assertSame(collect(PurchaseEventsTable::INDEXES)->sortKeys()->all(), $all);
        $kept = $this->newOrder();
        $before = (array) $this->event($kept);
        for ($made = 0; $made < count($all); $made++) {
            // Huminto ang up() pagkatapos ng $made na index.
            foreach (array_slice(array_keys(PurchaseEventsTable::INDEXES), $made) as $name) Schema::table(PurchaseEvents::TABLE, fn (Blueprint $t) => $t->dropIndex($name));
            Cache::flush();
            $this->assertFalse(PurchaseEvents::ready());
            $pushed = $this->pushed();
            $row = $this->newOrder();
            $this->assertSame([null, $pushed], [$this->event($row), $this->pushed()], 'the order is made and nothing is queued');

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->migration()->up();
            DB::disableQueryLog();
            $ddl = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => preg_match('/^(create|alter|drop|insert|update|delete)/i', $q)));
            $this->assertCount(count($all) - $made, $ddl, 'only the missing ones');
            foreach ($ddl as $q) $this->assertStringStartsWith('create index', $q);
            $this->assertSame($all, $this->indexes());
            $this->assertTrue(PurchaseEvents::ready());
            $this->assertEquals($before, (array) $this->event($kept));
        }
    }

    public function test_s_327_a1_3_a_complete_table_comes_through_unchanged(): void
    {
        $row = $this->newOrder();
        $schema = fn () => [DB::select("select sql from sqlite_master where tbl_name = ? order by name", [PurchaseEvents::TABLE]), (array) $this->event($row)];
        $before = $schema();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->migration()->up();
        DB::disableQueryLog();

        $this->assertEquals($before, $schema());
        $this->assertSame([], array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => preg_match('/^(create|alter|drop|insert|update|delete)/i', $q)));
    }

    /** @return array<string, array{0: \Closure, 1: string}> */
    public static function brokenTables(): array
    {
        $make = fn (array $skip = [], array $types = [], bool $primary = true) => function () use ($skip, $types, $primary) {
            Schema::create(PurchaseEvents::TABLE, function (Blueprint $t) use ($skip, $types, $primary) {
                foreach (PurchaseEventsTable::COLUMNS as $name => [, $sqlite, $nullable]) {
                    if (in_array($name, $skip, true)) continue;
                    $col = match ($types[$name] ?? $sqlite) {
                        'integer' => $t->unsignedBigInteger($name), 'datetime' => $t->timestamp($name), 'text' => $t->text($name), default => $t->string($name),
                    };
                    if ($nullable) $col->nullable();
                    if ($name === 'macro_output_id' && $primary) $col->primary();
                }
            });
        };

        return [
            'a missing column' => [$make(['failed_at']), 'column failed_at is missing'],
            'another type' => [$make([], ['page_id' => 'integer']), 'column page_id is integer, not varchar'],
            'no primary key' => [$make([], [], false), 'the primary key is not (macro_output_id)'],
            'an index with other columns' => [function () use ($make) {
                $make()();
                Schema::table(PurchaseEvents::TABLE, fn (Blueprint $t) => $t->index(['page_id'], 'macro_output_purchase_due_idx'));
            }, 'index macro_output_purchase_due_idx is on (page_id)'],
        ];
    }

    #[DataProvider('brokenTables')]
    public function test_s_327_a1_3_a_different_table_stops_with_a_clear_message_and_is_never_changed(\Closure $make, string $message): void
    {
        Schema::drop(PurchaseEvents::TABLE);
        $make();
        Cache::flush();
        $sql = fn () => DB::select('select sql from sqlite_master where tbl_name = ? order by name', [PurchaseEvents::TABLE]);
        $before = $sql();
        try {
            $this->migration()->up();
            $this->fail('the migration did not stop');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertStringContainsString(PurchaseEvents::TABLE, $e->getMessage());
        }

        $this->assertEquals($before, $sql());
        $this->assertFalse(PurchaseEvents::ready());
        $this->newOrder();
        $this->assertSame([1, 0], [MacroOutput::count(), $this->pushed()]);
    }

    public function test_s_327_a1_3_the_mysql_types_are_checked_with_and_without_a_display_width(): void
    {
        $mysql = fn (array $over = []) => array_map(fn ($name, $c) => ['name' => $name, 'type' => $over[$name] ?? $c[0], 'nullable' => $c[2]],
            array_keys(PurchaseEventsTable::COLUMNS), PurchaseEventsTable::COLUMNS);
        $this->assertSame([], PurchaseEventsTable::columnProblems($mysql(), 'mysql'));
        $this->assertSame([], PurchaseEventsTable::columnProblems($mysql(['event_time' => 'int(10) unsigned', 'attempts' => 'tinyint(3) unsigned', 'macro_output_id' => 'bigint(20) unsigned']), 'mariadb'));
        $this->assertSame(['column value is varchar(5), not varchar(12)'], PurchaseEventsTable::columnProblems($mysql(['value' => 'varchar(5)']), 'mysql'));
        $this->assertSame(['column event_time is int, not int unsigned'], PurchaseEventsTable::columnProblems($mysql(['event_time' => 'int']), 'mysql'));
        $cols = $mysql();
        $cols[2]['nullable'] = false;
        $this->assertSame(['column value must allow null'], PurchaseEventsTable::columnProblems($cols, 'mysql'));
    }

    // ---- Desisyon 4: ang alert ----

    private function pause(int $orders = 3): void
    {
        $this->answers = [self::refusal(404, null)];
        for ($i = 0; $i < $orders; $i++) $this->send($this->newOrder());
    }

    public function test_s_327_a1_4_the_alert_writes_no_setting_and_the_events_feed_stays_empty(): void
    {
        config(['services.chatbot.events_key' => 'feed-test-key']);
        $last = PageSetting::max('id');
        $settings = fn () => PageSetting::orderBy('id')->get()->map->getAttributes()->all();
        $before = $settings();
        $this->pause();
        $line = $this->banner()[0];

        $this->assertSame($before, $settings(), 'no settings row is added or changed, so no reader of them can see it');
        $feed = $this->getJson('/api/chatbot/provider-events?since=' . $last, ['X-CHATBOT-EVENTS-KEY' => 'feed-test-key'])->assertOk();
        $this->assertStringNotContainsString('urchase', $feed->getContent());
        $this->assertSame('botcake', \App\Services\Chatbot\ChatbotProvider::name(self::PAGE), 'the page did not move');
        $this->assertSame('Purchase events paused (replies are not affected): ' . PurchaseEvents::cause('http_404') . '. Orders: 3', $line['text']);
        $this->assertSame('yellow', $line['level']);
        $this->assertStringNotContainsString('Failover', json_encode($this->banner()));
        $this->assertStringNotContainsString('GatewayFailover', (string) file_get_contents(app_path('Services/OrderEncode/PurchaseEvents.php')));
    }

    public function test_s_327_a1_4_the_other_banner_lines_and_the_urgent_count_do_not_change(): void
    {
        $this->setting('chatbot', 'auto_switch_alert', json_encode(['alert' => 'no_working_bot', 'error' => 'No working bot', 'at' => now()->toIso8601String()]));
        $view = function () {
            app(ProblemsPanel::class)->warm();
            $p = app(ProblemsPanel::class)->panel();
            foreach ($p['pages'] as &$page) $page['lines'] = array_values(array_filter($page['lines'], fn ($l) => !str_contains($l['text'], 'Purchase events')));

            return [array_values(array_filter($p['pages'], fn ($x) => $x['lines'])), $p['urgent'], $p['stale'], $p['at']];
        };
        $before = $view();
        $this->assertStringContainsString('Failover at 10:20: No working bot', json_encode($before));
        $this->pause();
        $this->assertCount(1, $this->banner());
        $this->assertSame($before, $view());

        // Pumapalya ang pinagmulan nito: walang linya, at ang iba (pati ang oras ng banner) ay gaya ng dati.
        Schema::drop(PurchaseEvents::TABLE);
        $this->assertSame([[], $before], [$this->banner(), $view()]);
        config(['purchase_events.since' => '']);
        $this->assertSame([[], $before], [$this->banner(), $view()]);
    }

    public function test_s_327_a1_4_done_hides_it_for_the_manila_day_and_the_next_day_has_one_more(): void
    {
        $user = $this->user();
        $this->pause();
        $line = $this->banner()[0];
        $this->at(60);
        app(ProblemAcks::class)->set(self::PAGE, $line['kind'], 'done', 'noted', null, 'yellow', $user);
        $this->assertSame([], $this->banner());

        // Ibang dahilan at panibagong pause sa parehong araw: iisang alert pa rin.
        $this->answers = [self::refusal(401, 'unauthorized')];
        for ($minute = 30; $minute <= 300; $minute += 30) {
            $this->at($minute * 60);
            $this->newOrder();
            $this->sweep();
        }
        $this->assertSame([], $this->banner());

        Carbon::setTestNow(Carbon::parse('2026-10-24 01:00:00', 'Asia/Manila'));
        $this->sweep();
        $this->assertCount(1, $this->banner());
        $this->answers = [[200, self::SENT]];
        Carbon::setTestNow(Carbon::parse('2026-10-24 01:30:00', 'Asia/Manila'));
        $this->sweep();
        $this->assertSame([], $this->banner(), 'the page works again');
    }

    // ---- Desisyon 5: ang oras ng huling failure ----

    public function test_s_327_a1_5_the_panel_shows_when_the_last_failure_happened_not_when_the_order_was_made(): void
    {
        $this->answers = [0, self::refusal(404, null), self::refusal(422, 'page_not_connected')];
        $old = $this->newOrder();
        $this->work(); // 10:20
        $new = $this->newOrder(); // mas bagong order, pero mas naunang pumalya
        $this->answers = [self::refusal(422, 'page_not_connected')];
        $this->send($new);
        $this->at(3600);
        $this->sweep(); // ang lumang order ay pumalya 11:20

        $this->assertSame(['failed', 'page_not_connected', 2], $this->outcome($old));
        $problems = PurchaseEvents::panel()['problems'];
        $this->assertSame([['page' => 'Page Uno', 'cause' => PurchaseEvents::cause('page_not_connected'), 'count' => 2, 'last' => '2026-10-23 11:20']], $problems);
        $this->actingAs($this->user())->get('/order-encode/purchase-events')->assertOk()->assertSee('Last failure')->assertDontSee('Last order');
    }

    public function test_s_327_a1_5_held_orders_are_problems_until_sent_and_waiting_without_a_call_keeps_the_time(): void
    {
        $this->pause();
        $at = (int) DB::table(PurchaseEvents::TABLE)->max('failed_at');
        $this->assertSame(['count' => 3, 'last' => '2026-10-23 10:20'], array_intersect_key(PurchaseEvents::panel()['problems'][0], ['count' => 1, 'last' => 1]));
        Cache::put(PurchaseEvents::pauseKey(self::PAGE_ID), $this->now() + 7200, 604800);
        $this->at(1800);
        $this->sweep(); // ang tatlo ay hindi tinawagan: naka-pause pa ang page
        $this->assertSame([3, $at], [DB::table(PurchaseEvents::TABLE)->where('state', 'paused')->count(), (int) DB::table(PurchaseEvents::TABLE)->max('failed_at')]);

        $this->answers = [[200, self::SENT]];
        Cache::forget(PurchaseEvents::pauseKey(self::PAGE_ID));
        $this->at(1900);
        $this->sweep();
        $this->assertSame([], PurchaseEvents::panel()['problems']);
    }

    public function test_s_327_a1_5_a_skipped_or_sent_order_is_not_a_problem(): void
    {
        $this->newOrder();
        $this->work();
        $off = $this->newOrder();
        $this->turn('off');
        $this->work();

        $this->assertSame(['skipped:off', null], [$this->state($off), $this->event($off)->failed_at]);
        $this->assertSame([], PurchaseEvents::panel()['problems']);
        app(PageSettings::class)->get(self::PAGE, 'meta', 'purchase_events');
    }
}
