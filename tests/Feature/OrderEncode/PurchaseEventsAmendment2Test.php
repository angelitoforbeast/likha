<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\SendPurchaseEvent;
use App\Models\BotcakeChat;
use App\Models\MacroOutput;
use App\Services\Chatbot\ProblemsPanel;
use App\Services\OrderEncode\PurchaseEvents;
use Carbon\Carbon;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec 327, amendment 2: ang halaga (1), ang banner (5), ang pangalan ng page (7), ang row ng order (8), ang sweep (9-11), ang go-live (12) at ang COD (4). */
class PurchaseEventsAmendment2Test extends PurchaseEventsTestCase
{
    private const NOT_FOUND = [404, '<html>'];

    private function now(): int
    {
        return now()->getTimestamp();
    }

    private function table()
    {
        return DB::table(PurchaseEvents::TABLE);
    }

    /** Mga row ng estado (at ng order nila) nang maramihan. */
    private function rows(int $from, int $count, array $over = [], array $order = []): void
    {
        $at = now()->format('Y-m-d H:i:s');
        $events = $orders = [];
        for ($i = 0; $i < $count; $i++) {
            $events[] = $over + ['macro_output_id' => $from + $i, 'page_id' => self::PAGE_ID, 'page_name' => self::PAGE, 'value' => '998.00', 'event_time' => $this->now(),
                'state' => 'paused', 'next_at' => $this->now() + 6 * 86400, 'attempts' => 0, 'created_at' => $at, 'updated_at' => $at];
            $orders[] = $order + ['id' => $from + $i, 'PAGE' => self::PAGE, 'botcake_psid' => (string) ($from + $i), 'COD' => '998', 'created_at' => $at, 'updated_at' => $at];
        }
        foreach (array_chunk($events, 100) as $c) $this->table()->insert($c);
        foreach (array_chunk($orders, 100) as $c) DB::table('macro_output')->insert($c);
    }

    /** $n na page na naka-set up, may $each na order na naka-pause, at $until na pause. */
    private function pausedPages(int $n, int $each, int $until): void
    {
        $settings = [];
        for ($p = 1; $p <= $n; $p++) {
            $base = ['page_name' => 'Page ' . $p, 'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()];
            foreach ([['botcake', 'page_id', (string) (5000 + $p)], ['forbeast', 'token', 'fbp_' . $p], ['meta', 'purchase_events', 'on']] as [$provider, $key, $value]) {
                $settings[] = $base + ['provider' => $provider, 'key' => $key, 'value' => $value];
            }
            $this->allow(self::BASE, (string) (5000 + $p));
            $this->rows(100000 + $p * 10, $each, ['page_id' => (string) (5000 + $p), 'page_name' => 'Page ' . $p], ['PAGE' => 'Page ' . $p]);
            Cache::put(PurchaseEvents::pauseKey((string) (5000 + $p)), $until, 604800);
        }
        foreach (array_chunk($settings, 100) as $c) DB::table('page_settings')->insert($c);
    }

    // ---- 1: ang halaga ----

    public function test_s_327_a2_1_two_workers_that_read_different_cods_save_and_send_one_value(): void
    {
        $row = $this->newOrder(['COD' => null]);
        MacroOutput::whereKey($row->id)->update(['COD' => '499']);
        $this->table()->update(['state' => 'queued', 'next_at' => $this->now() + 1800]);
        // Nabasa ng unang worker ang row (walang halaga) at ang COD na 499; noon nabago ang COD, at nauna ang halaga ng ikalawa.
        $once = true;
        MacroOutput::retrieved(function () use (&$once, $row) {
            if (!$once) return;
            $once = false;
            DB::table('macro_output')->where('id', $row->id)->update(['COD' => '100']);
            $this->table()->where('macro_output_id', $row->id)->whereNull('value')->update(['value' => '100.00']);
        });
        $this->send($row);
        $this->assertSame([[], '100.00', 'queued'], [$this->seen, $this->event($row)->value, $this->event($row)->state], 'no call with the value it lost');

        $this->send($row);
        $this->assertSame(['100.00', 'sent', 1], [$this->seen[0]['value'], $this->event($row)->state, count($this->seen)]);
    }

    public function test_s_327_a2_1_the_saved_value_is_checked_when_the_call_starts(): void
    {
        $row = $this->newOrder();
        $once = true;
        MacroOutput::retrieved(function () use (&$once, $row) {
            if ($once) $this->table()->where('macro_output_id', $row->id)->update(['value' => '5.00']);
            $once = false;
        });
        $this->send($row);

        $this->assertSame([[], ['queued', null, 0]], [$this->seen, $this->outcome($row)]);
    }

    // ---- 5: ang banner ----

    /** @return array{0: int, 1: array, 2: int} [mga basa ng alerts(), mga linya ng banner, mga basa ng panel()] */
    private function bannerReads(int $pages): array
    {
        $this->table()->delete();
        DB::table('macro_output')->delete();
        DB::table('page_settings')->where('page_name', 'like', 'Page _%')->where('page_name', '!=', self::PAGE)->delete();
        Cache::flush();
        $this->pausedPages($pages, 1, $this->now() + 1800);
        $this->table()->update(['failed_at' => $this->now(), 'error_code' => 'http_404', 'state' => 'waiting']);
        for ($p = 1; $p <= $pages; $p++) Cache::put('purchase-events:alert:' . (5000 + $p) . ':2026-10-23', ['at' => $this->now() - 1000 + $p, 'cause' => 'http_404'], 86400);
        BotcakeChat::pageMap();
        PurchaseEvents::ready();

        $reads = 0;
        Event::listen([RetrievingKey::class, RetrievingManyKeys::class], function () use (&$reads) {
            $reads++;
        });
        DB::listen(function () use (&$reads) {
            $reads++;
        });
        $start = $reads;
        PurchaseEvents::alerts();
        $alerts = $reads - $start;
        app(ProblemsPanel::class)->warm();
        app()->forgetInstance(\App\Services\PageSettings::class);
        $start = $reads;
        $panel = app(ProblemsPanel::class)->panel();
        $lines = [];
        foreach ($panel['pages'] as $p) foreach ($p['lines'] as $l) if (str_contains($l['text'], 'Purchase events')) $lines[] = [$p['page'], $l['text']];

        return [$alerts, $lines, $reads - $start];
    }

    public function test_s_327_a2_5_500_paused_pages_show_3_pages_and_one_line_with_the_same_reads_as_4(): void
    {
        [$few, $fewLines, $fewPanel] = $this->bannerReads(4);
        [$many, $lines, $manyPanel] = $this->bannerReads(500);
        $text = 'Purchase events paused (replies are not affected): ';

        $this->assertEqualsCanonicalizing([['Page 1', $text . PurchaseEvents::cause('http_404') . '. Orders: 1'], ['Page 2', $text . PurchaseEvents::cause('http_404') . '. Orders: 1'],
            ['Page 3', $text . PurchaseEvents::cause('http_404') . '. Orders: 1'], [ProblemsPanel::SITE, $text . 'and 497 more pages']], $lines);
        $this->assertContains([ProblemsPanel::SITE, $text . 'and 1 more page'], $fewLines);
        $this->assertCount(4, $fewLines);
        $this->assertSame([$few, $fewPanel], [$many, $manyPanel], 'the number of reads does not grow with the pages');
        $this->assertLessThanOrEqual(6, $many);
    }

    // ---- 7: dalawang pangalan, isang page id ----

    public function test_s_327_a2_7_turning_one_name_off_stops_only_its_own_orders(): void
    {
        $this->setting('botcake', 'page_id', self::PAGE_ID, false, 'Page Dos');
        $this->turn('on', 'Page Dos');
        Cache::put(PurchaseEvents::pauseKey(self::PAGE_ID), $this->now() + 86400, 604800);
        foreach (['paused', 'waiting'] as $n => $state) {
            $this->rows(100000 + $n * 1000, 250, ['state' => $state]); // ang mas lumang order ay sa pangalang naka-on
            $this->rows(200000 + $n * 1000, 250, ['state' => $state, 'page_name' => 'Page Dos'], ['PAGE' => 'Page Dos']);
        }
        $this->turn('off', 'Page Dos');
        $off = [];
        DB::flushQueryLog();
        DB::enableQueryLog();
        for ($i = 0; $i < 4; $i++) {
            $off[] = app(PurchaseEvents::class)->sweep()['off'];
            if ($i === 0) $queries = count(DB::getQueryLog());
        }
        DB::disableQueryLog();

        $this->assertSame([200, 200, 100, 0], $off);
        $this->assertLessThan(40, $queries, 'the queries do not grow with the orders');
        $this->assertSame(500, $this->table()->where('page_name', 'Page Dos')->where('state', 'skipped:off')->count());
        $this->assertSame(500, $this->table()->where('page_name', self::PAGE)->whereIn('state', ['paused', 'waiting'])->count());
    }

    public function test_s_327_a2_7_an_order_whose_page_was_changed_or_is_gone_neither_stops_wrongly_nor_blocks_the_rest(): void
    {
        $this->rows(100000, 200, ['page_name' => 'Page Off'], ['PAGE' => self::PAGE]); // nailipat na sa pangalang naka-on
        $this->rows(200000, 200, ['page_name' => 'Page Off'], ['PAGE' => 'Page Off']);
        $this->rows(300000, 5, ['page_name' => 'Page Off'], ['PAGE' => 'Page Off']);
        DB::table('macro_output')->whereIn('id', [200000, 200001])->delete();
        Cache::put(PurchaseEvents::pauseKey(self::PAGE_ID), $this->now() + 86400, 604800);
        for ($i = 0; $i < 4; $i++) app(PurchaseEvents::class)->sweep();

        $this->assertSame(200, $this->table()->where('state', 'paused')->where('page_name', self::PAGE)->count());
        $this->assertSame([203, 2], [$this->table()->where('state', 'skipped:off')->count(), $this->table()->where('error_code', 'order_gone')->where('state', 'failed')->count()]);
    }

    // ---- 8: ang row ng order ----

    public function test_s_327_a2_8_a_reused_or_missing_order_row_is_final_without_a_call(): void
    {
        $a = $this->newOrder();
        $b = $this->newOrder();
        $c = $this->newOrder();
        DB::table('macro_output')->where('id', $a->id)->update(['created_at' => '2026-10-23 10:20:01', 'botcake_psid' => '999']);
        DB::table('macro_output')->where('id', $b->id)->delete();
        DB::table('macro_output')->where('id', $c->id)->update(['created_at' => null]);
        $this->work();

        $this->assertSame([['failed', 'order_changed', 0], ['failed', 'order_gone', 0], ['failed', 'order_changed', 0]], [$this->outcome($a), $this->outcome($b), $this->outcome($c)]);
        $this->assertSame([], $this->seen);
    }

    public function test_s_327_a2_8_a_held_order_is_checked_again_before_its_next_call(): void
    {
        $this->answers = [self::NOT_FOUND];
        $row = $this->newOrder();
        $this->work();
        DB::table('macro_output')->where('id', $row->id)->update(['created_at' => '2026-10-23 10:19:59']);
        $this->at(1800);
        $this->sweep();

        $this->assertSame([['failed', 'order_changed', 1], 1], [$this->outcome($row), count($this->seen)]);
    }

    public function test_s_327_a2_8_microseconds_never_make_a_valid_order_differ(): void
    {
        foreach (['10:20:00.000001', '10:20:00.499999', '10:20:00.500000', '10:20:00.999999', '23:59:59.999999'] as $time) {
            Carbon::setTestNow(Carbon::parse('2026-10-23 ' . $time, 'Asia/Manila'));
            $row = $this->newOrder();
            $this->assertSame((int) $this->event($row)->event_time, MacroOutput::find($row->id)->created_at->getTimestamp());
            $this->work();
            $this->assertSame('sent', $this->event($row)->state, $time);
        }
    }

    // ---- 9: walang worker ----

    public function test_s_327_a2_9_without_a_worker_the_extra_jobs_have_a_hard_limit_and_waiting_orders_always_go(): void
    {
        $this->rows(100000, 600, ['state' => 'queued', 'next_at' => $this->now()]); // 600 na nawalan ng job, mas luma
        $this->rows(200000, 300, ['state' => 'waiting', 'next_at' => $this->now() + 1]);
        $jobs = fn () => Queue::pushed(SendPurchaseEvent::class)->countBy(fn ($j) => $j->rowId);
        $this->at(1);
        app(PurchaseEvents::class)->sweep();
        $first = $jobs();
        $waiting = fn ($list) => $list->filter(fn ($n, $id) => $id >= 200000)->count();
        $this->assertGreaterThanOrEqual(50, $waiting($first), 'lost jobs never block waiting orders');
        $this->assertSame(50, $first->count() - $waiting($first));

        for ($minute = 1; $minute < 360; $minute++) {
            $this->at($minute * 60);
            app(PurchaseEvents::class)->sweep();
        }
        $all = $jobs();
        $this->assertSame([300, 300, 50], [$waiting($all), $all->filter(fn ($n, $id) => $id >= 200000)->sum(), $all->count() - $waiting($all)], 'one job per waiting order, 50 extra jobs in 6 hours');
        for ($minute = 360; $minute < 1440; $minute++) {
            if ($minute % 5) continue;
            $this->at($minute * 60);
            app(PurchaseEvents::class)->sweep();
        }
        $this->assertLessThanOrEqual(300 + 4 * 50, $this->pushed(), 'at most 200 extra jobs a day');
    }

    public function test_s_327_a2_9_when_the_worker_is_back_every_order_is_called_once_and_duplicates_do_nothing(): void
    {
        $rows = [];
        for ($i = 0; $i < 60; $i++) $rows[] = $this->newOrder();
        for ($minute = 0; $minute < 480; $minute += 2) {
            $this->at($minute * 60);
            app(PurchaseEvents::class)->sweep();
        }
        $this->assertSame(60 + 100, $this->pushed());
        $this->work();

        $this->assertSame([60, 60, 0], [count($this->seen), $this->table()->where('state', 'sent')->count(), $this->table()->whereNotNull('again_at')->count()]);
        $this->assertCount(60, array_unique(array_map(fn ($r) => $r['order_ref'], $this->seen)));
    }

    public function test_s_327_a2_9_an_order_past_6_days_gets_no_extra_job_and_a_second_sweep_at_once_does_nothing(): void
    {
        $this->rows(100000, 3, ['state' => 'queued', 'next_at' => $this->now()]);
        $this->rows(200000, 3, ['state' => 'waiting', 'next_at' => $this->now()]);
        $lock = Cache::lock('purchase-events:sweep', 300);
        $lock->get();
        $this->assertSame(0, array_sum(app(PurchaseEvents::class)->sweep()));
        $lock->release();
        $this->at(6 * 86400 + 1);
        app(PurchaseEvents::class)->sweep();

        $this->assertSame([6, 0], [$this->table()->where('state', 'failed')->where('error_code', 'too_old')->count(), $this->pushed()]);
    }

    // ---- 10: ang iisang subok ng page ----

    public function test_s_327_a2_10_a_trial_with_no_place_stays_the_pages_only_trial_until_it_runs(): void
    {
        $this->rows(100000, 5);
        Cache::put(PurchaseEvents::pauseKey(self::PAGE_ID), $this->now() - 1, 604800);
        $this->answers = [[200, self::SENT]];
        // Hawak ng dalawang napatay na worker ang dalawang puwesto; ang ikatlong worker ang may subok.
        for ($i = 1; $i <= 2; $i++) $this->assertTrue(Cache::lock(PurchaseEvents::placeKey($i), PurchaseEvents::PLACE_SECONDS)->get());
        foreach ([0, 60] as $at) {
            $this->at($at);
            $this->sweep();
            $this->assertSame([['waiting', null, 0], 4, 0], [$this->outcome(100000), $this->table()->where('state', 'paused')->count(), count($this->seen)]);
            $this->assertNotNull($this->event(100000)->trial_at);
        }
        $this->at(PurchaseEvents::PLACE_SECONDS + 1);
        $this->sweep();

        $this->assertSame([1, 'likha-order-100000', null], [count($this->seen), $this->seen[0]['order_ref'], $this->event(100000)->trial_at]);
    }

    public function test_s_327_a2_10_three_workers_make_two_calls_and_the_third_keeps_its_trial(): void
    {
        $this->secondPage();
        $this->allow(self::BASE, '2002');
        $this->rows(100000, 3, ['page_id' => '2002', 'page_name' => 'Page Dos'], ['PAGE' => 'Page Dos']);
        Cache::put(PurchaseEvents::pauseKey('2002'), $this->now() - 1, 604800);
        app(PurchaseEvents::class)->sweep();
        [$a, $b] = [$this->newOrder(), $this->newOrder()];
        $inside = null;
        $this->answers = [
            function () use ($b) {
                $this->send($b);

                return [200, self::SENT];
            },
            function () use (&$inside) {
                $this->send(100000); // ang ikatlong worker
                app(PurchaseEvents::class)->sweep();
                $inside = [$this->outcome(100000), $this->table()->where('page_id', '2002')->where('state', 'queued')->count(), count($this->seen)];

                return [200, self::SENT];
            },
            [200, self::SENT],
        ];
        $this->send($a);
        $this->assertSame([['waiting', null, 0], 0, 2], $inside);
        $this->at(60);
        $this->sweep();

        $this->assertSame([3, 'likha-order-100000'], [count($this->seen), $this->seen[2]['order_ref']]);
    }

    public function test_s_327_a2_10_a_new_order_is_never_the_trial_of_its_own_accord(): void
    {
        Cache::put(PurchaseEvents::pauseKey(self::PAGE_ID), $this->now() - 1, 604800);
        $this->rows(100000, 1);
        $new = $this->newOrder();
        $this->work();
        $this->assertSame([['paused', null, 0], 0], [$this->outcome($new), count($this->seen)]);
        $this->sweep();
        $this->assertSame('likha-order-' . min(100000, $new->id), $this->seen[0]['order_ref']);
    }

    // ---- 11: patas na pagkakasunod, mabagal ang tawag ----

    /** @return array<string, array{0: int, 1: bool}> */
    public static function slow(): array
    {
        return ['100 pages, 2 workers' => [100, false], '300 pages, 2 workers' => [300, false], '100 pages, 3 workers' => [100, true], '300 pages, 3 workers' => [300, true]];
    }

    #[DataProvider('slow')]
    public function test_s_327_a2_11_every_page_gets_its_trial_in_turn_when_calls_take_60_seconds(int $pages, bool $third): void
    {
        $this->pausedPages($pages, 2, $this->now() - 1);
        $this->answers = [self::NOT_FOUND];
        $times = [];
        $round = max(30, intdiv($pages, 2));
        for ($minute = 0; $minute < 2 * $round + 20; $minute++) {
            $this->at($minute * 60);
            app(PurchaseEvents::class)->sweep();
            $before = count($this->seen);
            $this->work(2); // dalawang tawag na tig-60 segundo
            if ($third) {
                // Habang tumatawag ang dalawa, sinusubukan ng ikatlong worker ang natitirang job: walang puwesto para rito.
                $held = [];
                for ($i = 1; $i <= 2; $i++) ($held[] = Cache::lock(PurchaseEvents::placeKey($i), 59))->get();
                $this->work();
                foreach ($held as $l) $l->release();
            }
            $this->assertLessThanOrEqual(2, count($this->seen) - $before);
            foreach (array_slice($this->seen, $before) as $r) $times[$r->url()][] = $minute;
            $this->assertLessThanOrEqual(10, $this->table()->whereNotNull('trial_at')->count());
        }
        $first = max(array_map(fn ($t) => $t[0], $times));
        $gaps = [];
        foreach ($times as $t) for ($i = 1; $i < count($t); $i++) $gaps[] = $t[$i] - $t[$i - 1];

        $this->assertCount($pages, $times, 'every page had its turn');
        $this->assertGreaterThanOrEqual(30, min($gaps));
        $this->assertLessThanOrEqual(intdiv($pages, 2) + 5, $first);
        $this->assertLessThanOrEqual($round + 10, max($gaps));
        if (getenv('PURCHASE_EVENTS_REPORT')) {
            fwrite(STDERR, sprintf("\n%d pages, %d workers: last first trial at minute %d, gaps %d to %d minutes, %d calls\n", $pages, $third ? 3 : 2, $first, min($gaps), max($gaps), count($this->seen)));
        }
    }

    public function test_s_327_a2_11_no_new_trial_is_chosen_before_one_with_no_place_has_run_even_when_it_is_not_due_yet(): void
    {
        $this->pausedPages(3, 1, $this->now() - 1);
        $this->answers = [self::NOT_FOUND];
        // Ang subok ng unang page ay walang nakuhang puwesto 20 segundo pagkatapos ng sweep: hindi pa ito oras sa susunod na sweep.
        $this->table()->where('page_id', '5001')->update(['state' => 'waiting', 'trial_at' => $this->now(), 'next_at' => $this->now() + 80]);
        $this->at(60);
        app(PurchaseEvents::class)->sweep();
        $this->assertSame([0, 1], [$this->pushed(), $this->table()->whereNotNull('trial_at')->count()]);

        $this->at(120);
        $this->sweep();
        $this->assertStringEndsWith('/pages/5001/purchase-events', $this->seen[0]->url());
        $this->at(180);
        $this->sweep();
        $this->assertCount(3, $this->seen);
    }

    // ---- 12: ang go-live ----

    /** @return array<string, array{0: mixed, 1: bool}> */
    public static function since(): array
    {
        return [
            'offset' => ['2026-10-23T10:20:00+08:00', true], 'Z' => ['2026-10-23T02:20:00Z', true], 'negative offset' => ['2026-10-22T21:20:00-05:00', true],
            'half-hour offset' => ['2026-10-23T07:50:00+05:30', true], 'leap day' => ['2024-02-29T00:00:00+08:00', true], 'offset +14:00' => ['2026-10-23T16:20:00+14:00', true],
            'one second ahead' => ['2026-10-23T10:20:01+08:00', false], 'Z one second ahead' => ['2026-10-23T02:20:01Z', false],
            'yesterday' => ['yesterday', false], 'relative' => ['-1 day', false], 'now' => ['now', false], 'Unix time' => ['1700000000', false], '@ time' => ['@1700000000', false],
            'a date only' => ['2026-01-01', false], 'no seconds' => ['2026-01-01T00:00+08:00', false], 'no offset' => ['2026-01-01T00:00:00', false],
            'a space for T' => ['2026-01-01 00:00:00+08:00', false], 'fractions' => ['2026-01-01T00:00:00.5+08:00', false], 'no colon' => ['2026-01-01T00:00:00+0800', false],
            'lower case' => ['2026-01-01t00:00:00z', false], 'a time zone name' => ['2026-01-01T00:00:00 Asia/Manila', false], '30 February' => ['2026-02-30T00:00:00+08:00', false],
            '29 February 2025' => ['2025-02-29T00:00:00+08:00', false], 'month 13' => ['2025-13-01T00:00:00+08:00', false], 'month 00' => ['2025-00-10T00:00:00+08:00', false],
            'day 00' => ['2025-01-00T00:00:00+08:00', false], 'hour 24' => ['2025-01-01T24:00:00+08:00', false], 'minute 60' => ['2025-01-01T00:60:00+08:00', false],
            'second 60' => ['2025-01-01T00:00:60+08:00', false], 'offset +14:01' => ['2025-01-01T00:00:00+14:01', false], 'offset +08:60' => ['2025-01-01T00:00:00+08:60', false],
            'more text' => ['2025-01-01T00:00:00+08:00 +1 day', false], 'a newline' => ["2025-01-01T00:00:00+08:00\n", false], 'a space first' => [' 2025-01-01T00:00:00+08:00', false],
            'full-width digits' => ['２０２５-01-01T00:00:00+08:00', false], 'empty' => ['', false], 'null' => [null, false], 'true' => [true, false], 'an array' => [['2025-01-01T00:00:00+08:00'], false],
        ];
    }

    #[DataProvider('since')]
    public function test_s_327_a2_12_the_go_live_is_a_full_iso_8601_time_or_the_feature_is_off(mixed $since, bool $on): void
    {
        config(['purchase_events.since' => $since]);
        $this->assertSame($on, PurchaseEvents::since() !== null);
        if ($on) $this->assertSame(strtotime($since), PurchaseEvents::since()->getTimestamp());
        $this->newOrder();
        $this->assertSame($on ? 1 : 0, $this->pushed());
    }

    // ---- 4: ang presyo na nababago bago maging COD (gaya ngayon, walang binago) ----

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> shop, price, COD, halaga */
    public static function prices(): array
    {
        return [
            'a comma as the decimal mark in the price cell' => ['PAGE: Page Uno', '1,29', '129', '129.00'],
            'a range in the PRICE line' => ["PAGE: Page Uno\nPRICE: ₱499-599", '', '499', '499.00'],
            'a European number in the PRICE line' => ["PAGE: Page Uno\nPRICE: ₱1.299,00", '', '1.29', '1.29'],
            'three decimals in the PRICE line' => ["PAGE: Page Uno\nPRICE: ₱499.999", '', '499.99', '499.99'],
        ];
    }

    #[DataProvider('prices')]
    public function test_s_327_a2_4_today_insert_raw_can_change_the_source_price_before_it_is_the_cod(string $shop, string $price, string $cod, string $value): void
    {
        $this->go($this->uploadGraph(['shop' => $shop, 'price' => $price]), runId: 'r1');
        $row = MacroOutput::sole();

        $this->assertSame([$cod, $value], [$row->COD, $this->event($row)->value], 'the value is always the COD of the order');
    }
}
