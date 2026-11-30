<?php

namespace Tests\Feature\Chatblast;

use App\Jobs\SendChatblastMessage;
use App\Models\BotcakeMessage;
use App\Models\PageSetting;
use App\Services\Broadcast;
use App\Services\ChatblastReady;
use App\Services\ChatblastSender;
use App\Services\ChatblastSetupCheck;
use App\Services\PageSettingsGrid;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Chatblast\Support\BaseChatblastReady;

/**
 * Spec 331: the page-ready check gives the same answers as before, but it reads botcake_messages only when a real send
 * can change the answer, and it finds the page by its stored spellings (no function around page_name).
 */
class ChatblastReadyReadTest extends ChatblastTestCase
{
    private const T0 = '2026-10-18 10:00:00'; // the setup change

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-18 12:00:00');
    }

    /** One active settings row written at $at; $by null = the system (the setup check). */
    private function setting(string $page, string $key, string $value, string $at = self::T0, ?int $by = 7): void
    {
        DB::table('page_settings')->insert(['page_name' => $page, 'provider' => 'botcake', 'key' => $key, 'value' => $value, 'is_secret' => false,
            'active' => true, 'created_by' => $by, 'created_at' => $at, 'updated_at' => $at]);
    }

    /** A complete setup. $by null = the flow and the field were written by the setup check. */
    private function config(string $page, ?int $by = 7): void
    {
        foreach (['page_id' => '1001', 'token' => 'made-up-token', 'flow.shipping' => '9100', 'field.message' => '9200'] as $key => $value) {
            $this->setting($page, $key, $value, self::T0, in_array($key, ['page_id', 'token'], true) ? 7 : $by);
        }
    }

    private function check(string $page, bool $ok, string $at = '2026-10-18 10:05:00', array $extra = []): void
    {
        $this->setting($page, ChatblastSetupCheck::CHECK_KEY, json_encode($extra + ['at' => $at, 'ok' => $ok, 'x' => $ok ? [] : ['No flow named Made Up in Botcake'],
            'names' => ['flow' => 'Made Up', 'field' => 'message'], 'flow' => ['id' => '9100'], 'field' => ['id' => '9200']]), $at, null);
    }

    private function notDelivered(string $page): void
    {
        $this->setting($page, ChatblastSetupCheck::DELIVERY_KEY, json_encode(['status' => 'not_delivered', 'flow_id' => '9100', 'sent' => 12]), self::T0, null);
    }

    private function message(string $page, ?string $queuedAt = '2026-10-18 11:00:00', array $set = []): void
    {
        DB::table('botcake_messages')->insert($set + ['page_name' => $page, 'waybill' => 'WB-' . random_int(1, 999999999), 'kind' => 'in_transit', 'day' => 1,
            'psid' => 'psid-x', 'text' => 'x', 'status' => 'sent', 'queued_at' => $queuedAt, 'sent_at' => $queuedAt, 'attempts' => 1,
            'is_test' => false, 'created_at' => '2026-10-18 09:00:00', 'updated_at' => '2026-10-18 09:00:00']);
    }

    /** The queries on botcake_messages while $do runs (the check that the table exists is not a read of it). */
    private function reads(\Closure $do): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $do();
            $log = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
        }

        return array_values(array_filter($log, fn ($q) => (bool) preg_match('/(from|join)\s+["`]?botcake_messages/i', $q)));
    }

    private function ready(): ChatblastReady
    {
        return app(ChatblastReady::class);
    }

    /** The fresh answer (never the cached one). */
    private function reason(string $page): ?string
    {
        ChatblastReady::forget(app(\App\Services\PageSettings::class)->pageKey($page));

        return $this->ready()->reason($page);
    }

    /**
     * page_name as on production: utf8mb4_unicode_ci (case and accents are equal, trailing spaces are ignored, leading
     * spaces are not), so DISTINCT and GROUP BY return one spelling of each group, and LOWER() also lowers "Ñ". The old
     * logic compares the result of a function, so its collation is named there.
     */
    private function likeProduction(): void
    {
        $fold = fn (string $v) => strtr(mb_strtolower(rtrim($v, ' '), 'UTF-8'), ['ñ' => 'n', 'é' => 'e', 'á' => 'a']);
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateCollation('like_mysql', fn ($a, $b) => strcmp($fold($a), $fold($b)));
        $pdo->sqliteCreateFunction('LOWER', fn ($v) => $v === null ? null : mb_strtolower((string) $v, 'UTF-8'), 1);
        $sql = DB::table('sqlite_master')->where('type', 'table')->where('name', 'botcake_messages')->value('sql');
        $indexes = DB::table('sqlite_master')->where('type', 'index')->where('tbl_name', 'botcake_messages')->whereNotNull('sql')->pluck('sql');
        Schema::drop('botcake_messages');
        DB::statement(preg_replace('/"page_name" varchar/', '"page_name" varchar collate like_mysql', $sql, 1));
        foreach ($indexes as $index) DB::statement($index);
        BaseChatblastReady::$collate = ' COLLATE like_mysql';
    }

    protected function tearDown(): void
    {
        BaseChatblastReady::$collate = '';
        parent::tearDown();
    }

    // ---- S-331.1 Same answer, less reading ----

    public function test_S_331_1_1_a_page_ready_by_its_test_or_by_the_check_never_reads_the_messages(): void
    {
        $this->config('Page Test');
        $this->setting('Page Test', 'test_ok', 'x', '2026-10-18 10:01:00');
        $this->config('Page Check', null);
        $this->check('Page Check', true);
        foreach (['Page Test', 'Page Check'] as $page) $this->message($page);

        $answers = [];
        $this->assertSame([], $this->reads(function () use (&$answers) {
            $answers = [$this->reason('Page Test'), $this->reason('Page Check')];
        }));
        $this->assertSame([null, null], $answers);

        $states = [];
        $this->assertSame([], $this->reads(function () use (&$states) { $states = $this->ready()->states(); }));
        $this->assertSame(['page test' => true, 'page check' => true], array_map(fn ($s) => $s['tested'], $states));
    }

    public function test_S_331_1_2_a_real_send_at_or_after_the_change_is_proof_after_one_lookup_and_one_read(): void
    {
        foreach (['Page Same' => self::T0, 'Page Before' => '2026-10-18 09:59:59', 'Page After' => '2026-10-18 10:00:01'] as $page => $at) {
            $this->config($page);
            $this->message($page, '2026-10-17 08:00:00');
            $this->message($page, $at);
        }

        foreach (['Page Same' => null, 'Page Before' => ChatblastReady::NOT_TESTED, 'Page After' => null] as $page => $expected) {
            $reads = $this->reads(function () use ($page, $expected) { $this->assertSame($expected, $this->reason($page), $page); });
            $this->assertCount(2, $reads, $page . ': one spelling lookup and one existence read');
            $this->assertMatchesRegularExpression('/^select distinct ["`]?page_name["`]? from/i', $reads[0]);
            $this->assertMatchesRegularExpression('/^select exists\(.*["`]page_name["`] in \(/i', $reads[1]);
        }

        $states = $this->ready()->states();
        $this->assertSame(['page same' => true, 'page before' => false, 'page after' => true], array_map(fn ($s) => $s['tested'], $states));
        $this->assertSame(['2026-10-18 10:00:00', '2026-10-18 09:59:59', '2026-10-18 10:00:01'], array_values(array_column($states, 'last_send')),
            'the last send itself, as before');
    }

    public function test_S_331_1_2_no_stored_message_at_all_needs_only_the_spelling_lookup(): void
    {
        $this->config('Page Uno');

        $this->assertCount(1, $this->reads(fn () => $this->assertSame(ChatblastReady::NOT_TESTED, $this->reason('Page Uno'))));
    }

    public function test_S_331_1_3_every_other_reason_is_the_same_text_with_no_read(): void
    {
        $this->config('Page Failed');
        $this->check('Page Failed', false);
        $this->config('Page Flow');
        $this->check('Page Flow', true, '2026-10-18 10:05:00', ['flow' => ['id' => '9999']]);
        $this->config('Page Field');
        $this->check('Page Field', true, '2026-10-18 10:05:00', ['field' => ['id' => '8888']]);
        $this->config('Page Undelivered');
        $this->notDelivered('Page Undelivered');
        $expected = [
            'Page Failed'      => 'Page not ready: No flow named Made Up in Botcake',
            'Page Flow'        => 'Page not ready: the flow ID is not the flow named Made Up (press Test to set it)',
            'Page Field'       => 'Page not ready: the field ID is not the custom field named message (press Test to set it)',
            'Page Undelivered' => 'Page not ready: Sent 12, none delivered (Botcake)',
        ];
        foreach (array_keys($expected) as $page) $this->message($page);

        $answers = [];
        $this->assertSame([], $this->reads(function () use (&$answers, $expected) {
            foreach (array_keys($expected) as $page) $answers[$page] = $this->reason($page);
        }));
        $this->assertSame($expected, $answers);

        $states = [];
        $this->assertSame([], $this->reads(function () use (&$states) { $states = $this->ready()->states(); }));
        $this->assertSame(array_values($expected), array_values(array_column($states, 'blocker')));
    }

    public function test_S_331_1_3_the_settings_screen_still_gets_the_last_send_of_a_page_with_an_x(): void
    {
        // The browser works out Ready again after Test clears the X, with the last_send of the page load.
        $this->config('Page Failed');
        $this->check('Page Failed', false);
        $this->message('Page Failed', '2026-10-18 11:00:00');
        $this->message('PAGE  FAILED', '2026-10-18 11:30:00');

        $row = fn () => collect(app(PageSettingsGrid::class)->build()['rows'])->firstWhere('key', 'page failed');
        $this->assertSame('2026-10-18 11:30:00', $row()['info']['last_send']);
        $this->assertNull($this->ready()->states()['page failed']['last_send'], 'the build does not need it');

        PageSetting::where('key', ChatblastSetupCheck::CHECK_KEY)->update(['active' => false]);
        $this->check('Page Failed', true, '2026-10-18 10:06:00');
        $this->assertNull($this->reason('Page Failed'), 'the same send makes the page Ready on the server');
        $this->assertLessThanOrEqual(2, count($this->reads(fn () => $this->ready()->states(true))));
    }

    public function test_S_331_1_4_tests_broadcasts_unsent_rows_and_rows_with_no_queued_at_are_never_proof(): void
    {
        $this->config('Page Uno');
        $this->message('Page Uno', '2026-10-18 11:00:00', ['is_test' => true]);
        $this->message('Page Uno', '2026-10-18 11:00:00', ['kind' => Broadcast::KIND]);
        foreach (['ready', 'queued', 'sending', 'failed', 'field_mismatch', 'skipped', 'unknown', 'no_config', 'no_psid'] as $status) {
            $this->message('Page Uno', '2026-10-18 11:00:00', ['status' => $status]);
        }
        $this->message('Page Uno', null, ['sent_at' => '2026-10-18 11:00:00']);

        $this->assertSame(ChatblastReady::NOT_TESTED, $this->reason('Page Uno'));
        $this->assertSame([false, null], [$this->ready()->states()['page uno']['tested'], $this->ready()->states()['page uno']['last_send']]);

        $this->message('Page Uno');
        $this->assertNull($this->reason('Page Uno'));
        $this->assertTrue($this->ready()->states()['page uno']['tested']);
    }

    public function test_S_331_1_5_no_setup_and_the_all_pages_name_need_no_read_and_a_missing_table_means_no_send(): void
    {
        $this->setting('_all', 'flow.shipping', '9100');
        $this->setting('Page Only Test', 'test_ok', 'x');
        $this->check('Page Only Check', false);
        foreach (['_all', 'Page Wala', 'Page Only Test', 'Page Only Check'] as $page) $this->message($page);

        $this->assertSame([], $this->reads(function () {
            foreach (['_all', ' _ALL ', 'Page Wala', 'Page Only Test', 'Page Only Check'] as $page) {
                $this->assertSame(ChatblastReady::NOT_TESTED, $this->reason($page), $page);
            }
            $states = $this->ready()->states();
            $this->assertSame(['page only test' => ChatblastReady::NOT_TESTED, 'page only check' => 'Page not ready: No flow named Made Up in Botcake'],
                array_map(fn ($s) => $s['blocker'], $states), 'states() gives the X of a page with no setup, reason() does not: as before');
        }));

        $this->config('Page Uno');
        Schema::drop('botcake_messages');
        $this->assertSame(ChatblastReady::NOT_TESTED, $this->reason('Page Uno'));
        $this->assertSame([false, null], [$this->ready()->states()['page uno']['tested'], $this->ready()->states()['page uno']['last_send']]);
    }

    /** A setup row with no created_at: any real send is at or after it, as before. */
    public function test_S_331_1_5_a_setup_with_no_time_is_proven_by_any_real_send(): void
    {
        $this->setting('Page Uno', 'flow.shipping', '9100');
        DB::table('page_settings')->update(['created_at' => null]);
        $this->assertSame(ChatblastReady::NOT_TESTED, $this->reason('Page Uno'));

        $this->message('Page Uno', '2020-01-01 00:00:00');
        $reads = $this->reads(fn () => $this->assertNull($this->reason('Page Uno')));
        $this->assertStringNotContainsString('"queued_at" >=', $reads[1], 'an empty time is never compared (MySQL refuses it)');
        $this->assertTrue($this->ready()->states()['page uno']['tested']);
    }

    public static function spellings(): array
    {
        return [ // stored spelling => [reason() counts it, states() counts it]
            'exact'            => ['Page Uno', true, true],
            'lower case'       => ['page uno', true, true],
            'upper case'       => ['PAGE UNO', true, true],
            'leading spaces'   => ['  Page Uno', true, true],
            'trailing spaces'  => ['Page Uno  ', true, true],
            'both ends'        => ['   pAGE uNO ', true, true],
            'repeated inside'  => ['Page  Uno', false, true],
            'a tab at the end' => ["Page Uno\t", false, true],
            'another page'     => ['Page Uno 2', false, false],
            'wildcards'        => ['Page%Uno', false, false],
        ];
    }

    /** @dataProvider spellings */
    public function test_S_331_1_6_each_spelling_counts_exactly_where_it_counted_before(string $stored, bool $byReason, bool $byStates): void
    {
        foreach ([false, true] as $production) {
            if ($production) $this->likeProduction();
            DB::table('page_settings')->delete();
            $this->config('Page Uno');
            $this->message($stored);
            $base = app(BaseChatblastReady::class);

            foreach (['Page Uno', ' PAGE   uno '] as $asked) {
                $this->assertSame($byReason, $this->reason($asked) === null);
                $this->assertSame($byReason, $base->reason($asked) === null, 'the old answer');
            }
            $this->assertSame($byStates, $this->ready()->states()['page uno']['tested']);
            $this->assertSame($byStates, $base->states()['page uno']['tested'], 'the old answer');
        }
    }

    public function test_S_331_1_6_on_the_production_collation_an_accent_or_a_collapsed_spelling_still_counts(): void
    {
        $this->likeProduction();
        $this->config('Nina Shop');
        $this->config('Peña Shop');
        // The only spelling in the DISTINCT list is the other one: reason() matched by the collation, states() by the page key.
        $this->message('NIÑA SHOP');
        // DISTINCT returns one spelling of the group: an unsent row with the other accent may hide the spelling of the sends.
        $this->message('Pena Shop', '2026-10-18 11:00:00', ['status' => 'failed']);
        $this->message('Peña Shop');
        $this->message('  PEÑA SHOP ', '2026-10-18 11:30:00');

        $this->assertSame(['Pena Shop'], BotcakeMessage::distinct()->pluck('page_name')->filter(fn ($n) => preg_match('/^pe/iu', $n))->values()->all(),
            'the collation hides "Peña Shop"');
        $base = app(BaseChatblastReady::class);
        foreach (['Nina Shop', 'niña shop', 'Peña Shop', 'PENA SHOP'] as $page) $this->assertSame($base->reason($page), $this->reason($page), $page);
        $this->assertNull($this->reason('Nina Shop'));
        $this->assertNull($this->reason('Peña Shop'));
        $this->assertSame(array_map(fn ($s) => [$s['tested'], $s['blocker']], $base->states()), array_map(fn ($s) => [$s['tested'], $s['blocker']], $this->ready()->states()));
        $this->assertTrue($this->ready()->states()['peña shop']['tested']);
        $this->assertFalse($this->ready()->states()['nina shop']['tested'], 'states() compares the page key, so the accent is another page: as before');

        DB::table('botcake_messages')->where('page_name', 'Peña Shop')->delete();
        $this->assertNull($this->reason('Peña Shop'), 'only the spelling with leading spaces is left');
        $this->assertSame($base->states()['peña shop']['tested'], $this->ready()->states()['peña shop']['tested']);
    }

    /** A page name that is all digits stays text in the IN list. */
    public function test_S_331_1_6_a_page_name_of_digits_is_bound_as_text(): void
    {
        $this->config('12345');
        $this->message('12345');
        $bindings = [];
        DB::listen(function ($q) use (&$bindings) {
            if (str_contains($q->sql, 'botcake_messages') && str_contains($q->sql, ' in (')) array_push($bindings, ...$q->bindings);
        });

        $this->assertNull($this->reason('12345'));
        $this->assertTrue($this->ready()->states()['12345']['tested']);
        $this->assertNotContains(12345, array_filter($bindings, 'is_int'));
        $this->assertContains('12345', array_filter($bindings, 'is_string'));
    }

    public static function databases(): array
    {
        return ['plain SQLite' => [false], 'a collation like production' => [true]];
    }

    /** @dataProvider databases */
    public function test_S_331_1_7_over_every_mix_of_inputs_the_answers_are_those_of_the_old_logic(bool $production): void
    {
        if ($production) $this->likeProduction();
        $setups = [
            'none'   => fn ($p) => null,
            'person' => fn ($p) => $this->config($p),
            'system' => fn ($p) => $this->config($p, null),
            'part'   => fn ($p) => $this->setting($p, 'flow.shipping', '9100', self::T0, null),
        ];
        $checks = [
            'none'      => fn ($p) => null,
            'failed'    => fn ($p) => $this->check($p, false),
            'passed'    => fn ($p) => $this->check($p, true),
            'old'       => fn ($p) => $this->check($p, true, '2026-10-18 09:59:59'),
            'drift'     => fn ($p) => $this->check($p, true, '2026-10-18 10:05:00', ['flow' => ['id' => '9999']]),
            'undelivered' => fn ($p) => $this->notDelivered($p),
            'unreadable'  => fn ($p) => $this->setting($p, ChatblastSetupCheck::CHECK_KEY, 'not json', self::T0, null),
        ];
        $tests = ['none' => null, 'before' => '2026-10-18 09:59:59', 'same' => self::T0];
        $sends = [
            'none'   => fn ($p) => null,
            'before' => fn ($p) => $this->message($p, '2026-10-18 09:59:59'),
            'same'   => fn ($p) => $this->message(mb_strtoupper($p), self::T0),
            'after'  => fn ($p) => $this->message(' ' . $p . '  '),
            'inner'  => fn ($p) => $this->message(str_replace(' ', '  ', $p)),
            'never'  => function ($p) {
                $this->message($p, '2026-10-18 11:00:00', ['is_test' => true]);
                $this->message($p, '2026-10-18 11:00:00', ['kind' => Broadcast::KIND]);
                $this->message($p, '2026-10-18 11:00:00', ['status' => 'failed']);
                $this->message($p, null);
            },
        ];
        $pages = [];
        foreach ($setups as $a => $setup) foreach ($checks as $b => $check) foreach ($tests as $c => $test) foreach ($sends as $d => $send) {
            $pages[] = $page = "Page {$a} {$b} {$c} {$d}";
            $setup($page);
            $check($page);
            if ($test) $this->setting($page, 'test_ok', 'x', $test);
            $send($page);
        }

        $base = app(BaseChatblastReady::class);
        $old = $new = [];
        foreach ($pages as $page) {
            $old[$page] = $base->reason($page);
            $new[$page] = $this->reason($page);
        }
        $this->assertCount(504, $pages);
        $this->assertSame($old, $new);
        $this->assertContains(null, $old);
        $this->assertGreaterThanOrEqual(4, count(array_unique($old)), 'the mix reaches Ready and every kind of reason');

        $was = $base->states();
        $pick = fn (array $states) => array_map(fn ($s) => array_diff_key($s, ['last_send' => 1]), $states);
        foreach ([false, true] as $screen) {
            $now = $this->ready()->states($screen);
            $this->assertSame($pick($was), $pick($now));
            foreach ($now as $pk => $s) {
                $asked = $s['changed'] !== null && ($s['last_send'] !== null || $s['blocker'] === ChatblastReady::NOT_TESTED || ($screen && $s['blocker'] !== null));
                $this->assertSame($asked ? $was[$pk]['last_send'] : null, $s['last_send'], $pk);
            }
        }
    }

    // ---- S-331.2 Load ----

    public function test_S_331_2_1_twenty_sends_to_a_page_run_the_read_once_per_cache_time(): void
    {
        Queue::fake([SendChatblastMessage::class]);
        Http::fake();
        $this->config('Page Uno');
        $this->message('Page Uno', '2026-10-18 09:00:00'); // before the change: every send asks, and the page stays not Ready
        $send = function () {
            $ids = [];
            for ($i = 0; $i < 20; $i++) {
                $ids[] = BotcakeMessage::create(['page_name' => 'Page Uno', 'waybill' => 'WB-S' . $i, 'kind' => 'in_transit', 'day' => 1, 'psid' => 'psid-' . $i,
                    'text' => 'x', 'status' => 'queued', 'queued_at' => now(), 'attempts' => 0, 'is_test' => false])->id;
            }
            $reads = $this->reads(function () use ($ids) {
                foreach ($ids as $id) app(ChatblastSender::class)->process($id);
            });
            $this->assertSame(20, BotcakeMessage::whereIn('id', $ids)->where('status', 'no_config')->where('reason', ChatblastReady::NOT_TESTED)->count());

            return [count(array_filter($reads, fn ($q) => str_starts_with($q, 'select exists('))),
                count(array_filter($reads, fn ($q) => str_starts_with($q, 'select distinct')))];
        };

        $this->assertSame([1, 1], $send(), 'an empty cache: one lookup and one read for the 20 sends');
        $this->assertSame([0, 0], $send(), 'still cached');
        $this->travel(61)->seconds();
        $this->assertSame([1, 1], $send(), 'the 60 s cache expired once');
    }

    public function test_S_331_2_2_no_query_wraps_page_name_and_states_runs_at_most_two_for_any_number_of_pages(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->config('Page ' . $i);
            $this->message('PAGE ' . $i, $i % 2 ? '2026-10-18 11:00:00' : '2026-10-18 09:00:00');
        }
        $this->config('Page Failed');
        $this->check('Page Failed', false);
        $this->message('Page Failed');

        $all = [];
        foreach ([false, true] as $screen) {
            $reads = $this->reads(function () use ($screen) { $this->assertSame(15, count(array_filter(array_column($this->ready()->states($screen), 'tested')))); });
            $this->assertCount(2, $reads);
            $all = array_merge($all, $reads);
        }
        $all = array_merge($all, $this->reads(fn () => $this->reason('Page 1')));
        $this->assertCount(6, $all);
        foreach ($all as $q) {
            $this->assertDoesNotMatchRegularExpression('/\b(?!in\b)[a-z_]+\s*\(\s*["`]?page_name/i', $q, 'no function around page_name');
            $this->assertMatchesRegularExpression('/^select distinct ["`]page_name["`] from ["`]botcake_messages["`]$|["`]page_name["`] in \(/i', $q);
        }
        // SQLite's plan: the read searches through an index that starts with page_name.
        $plan = collect(DB::select('EXPLAIN QUERY PLAN select * from botcake_messages where page_name in (?, ?) and status = ? and is_test = ? and kind <> ? and queued_at is not null and queued_at >= ?',
            ['page 1', 'PAGE 1', 'sent', 0, Broadcast::KIND, self::T0]))->pluck('detail')->implode(' ');
        $this->assertStringContainsString('(page_name=? AND status=?', $plan);
    }
}
