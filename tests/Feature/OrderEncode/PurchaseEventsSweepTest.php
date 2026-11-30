<?php

namespace Tests\Feature\OrderEncode;

use App\Models\MacroOutput;
use App\Services\OrderEncode\PurchaseEvents;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Spec 327: ang pause ng page (S-327.5.3), ang alert (5.4), ang dalawang sabay na tawag (5.5) at ang sweep (5.6). */
class PurchaseEventsSweepTest extends PurchaseEventsTestCase
{
    private const PERMISSION = 200;

    private ?array $inside = null;

    /** Tatlong setup failure: naka-pause na ang page. */
    private function pause(): void
    {
        $this->answers = [self::meta(self::PERMISSION)];
        for ($i = 0; $i < 3; $i++) $this->send($this->newOrder());
    }

    private function state(MacroOutput $row): string
    {
        return (string) $this->event($row)->state;
    }

    /** @return array<int, array> ang mga alert ng page (ang binabasa ng banner) */
    private function alerts(string $page = self::PAGE): array
    {
        \App\Models\BotcakeChat::forgetPageMap();

        return array_values(array_filter(PurchaseEvents::alerts(), fn ($a) => $a['page'] === $page));
    }

    /** Isang row ng estado na walang order (para sa dami at sa mga query). */
    private function raw(int $id, array $over = []): void
    {
        DB::table(PurchaseEvents::TABLE)->insert($over + ['macro_output_id' => $id, 'page_id' => self::PAGE_ID, 'page_name' => self::PAGE, 'value' => '998.00', 'event_time' => now()->getTimestamp(),
            'state' => 'waiting', 'next_at' => now()->getTimestamp(), 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    // ---- S-327.5.3: ang pause ng page ----

    public function test_s_327_5_3_three_setup_failures_in_a_row_pause_the_page_and_its_orders_wait_unused(): void
    {
        $this->answers = [self::meta(200), self::meta(190), [200, self::SENT], self::meta(10), [500, ''], self::meta(10)];
        for ($i = 0; $i < 6; $i++, $this->unhold()) $this->send($this->newOrder()); // ang tagumpay ay nagbabalik ng bilang sa 0; ang 500 ay walang epekto
        $this->answers = [[200, self::SENT]];
        $ok = $this->newOrder();
        $this->send($ok);
        $this->assertSame('sent', $this->state($ok), 'two in a row do not pause');

        $this->pause();
        $calls = count($this->seen);
        $late = $this->newOrder();
        $this->send($late);
        $this->secondPage();
        $this->allow(self::BASE, '2002');
        $this->answers = [[200, self::SENT]];
        $other = $this->newOrder(['PAGE' => 'Page Dos'], '2002');
        $this->send($other);

        $this->assertSame(['paused', null, 0], $this->outcome($late));
        $this->assertSame(6 * 86400, $this->next($late), 'it waits up to the 6-day limit');
        $this->assertSame('sent', $this->state($other), 'other pages go on');
        $this->assertCount($calls + 1, $this->seen);
        $this->at(1799);
        $this->sweep();
        $this->assertSame('paused', $this->state($late), 'not before 30 minutes');
    }

    public function test_s_327_5_3_after_the_pause_one_order_is_tried_and_success_lets_the_rest_go(): void
    {
        $this->pause();
        $rows = array_map(fn () => $this->newOrder(), range(1, 4));
        foreach ($rows as $r) $this->send($r);
        $this->seen = [];
        $this->answers = [[200, self::SENT]];
        $this->at(1800);
        $this->sweep();
        $this->assertSame(['sent', 'paused', 'paused', 'paused'], array_map(fn ($r) => $this->state($r), $rows), 'the oldest alone');

        $this->sweep();
        $this->assertSame(['sent', 'sent', 'sent', 'sent'], array_map(fn ($r) => $this->state($r), $rows));

        // Ang bilang ay nagsimula ulit sa 0: dalawang failure ay hindi pa pause.
        $this->answers = [self::meta(self::PERMISSION), self::meta(self::PERMISSION), [200, self::SENT]];
        for ($i = 0; $i < 2; $i++) $this->send($this->newOrder());
        $last = $this->newOrder();
        $this->send($last);
        $this->assertSame('sent', $this->state($last));
    }

    public function test_s_327_5_3_a_failed_trial_pauses_again_and_failed_orders_are_never_resent(): void
    {
        $this->pause();
        $rows = [$this->newOrder(), $this->newOrder()];
        foreach ($rows as $r) $this->send($r);
        $this->at(1800);
        $this->sweep();
        $this->assertSame(['failed:setup', 'paused'], [$this->state($rows[0]), $this->state($rows[1])]);
        $this->at(3599);
        $this->sweep();
        $this->assertSame('paused', $this->state($rows[1]));

        $this->answers = [[200, self::SENT]];
        foreach ([3600, 3660, 90000] as $at) {
            $this->at($at);
            $this->sweep();
        }
        $this->assertSame('sent', $this->state($rows[1]));
        $this->assertSame(4, DB::table(PurchaseEvents::TABLE)->where('state', 'failed:setup')->count());
        $this->assertCount(5, $this->seen);
    }

    public function test_s_327_5_3_two_workers_after_a_pause_make_only_one_trial_call(): void
    {
        $this->pause();
        [$a, $b] = [$this->newOrder(), $this->newOrder()];
        foreach ([$a, $b] as $r) $this->send($r);
        $this->at(1800);
        app(PurchaseEvents::class)->sweep(); // ang pinakaluma ang napiling subok
        $this->seen = [];
        $this->answers = [function () use ($a, $b) {
            $this->send($a);
            $this->send($b);

            return [500, ''];
        }];
        $this->send($a);

        $this->assertCount(1, $this->seen);
        $this->assertSame([['failed:unconfirmed', 'http_500', 1], ['paused', null, 0]], [$this->outcome($a), $this->outcome($b)]);
    }

    public function test_s_327_5_3_two_workers_after_a_pause_before_either_takes_the_next_30_minutes_make_no_second_call(): void
    {
        $this->pause();
        $row = $this->newOrder();
        $this->send($row);
        $this->at(1800);
        app(PurchaseEvents::class)->sweep();
        $this->assertNotNull($this->event($row)->trial_at);
        $this->seen = [];
        $this->answers = [[200, self::SENT]];
        // Ang isang worker ay nabasa na ang lipas na pause at hawak ang lock ng page, pero hindi pa nito nailalagay ang susunod.
        $other = Cache::lock('purchase-events:trial:' . self::PAGE_ID, 120);
        $this->assertTrue($other->get());
        $this->send($row);
        $this->assertSame([['waiting', null, 0], []], [$this->outcome($row), $this->seen]);
        $this->assertNotNull($this->event($row)->trial_at, 'still the trial of its page');

        $other->release();
        $this->at(1860);
        $this->sweep();
        $this->assertSame([1, 'sent'], [count($this->seen), $this->state($row)]);
    }

    public function test_s_327_5_3_a_paused_order_past_6_days_fails_without_a_call(): void
    {
        $this->pause();
        $row = $this->newOrder();
        $this->send($row);
        $this->seen = [];
        $this->at(6 * 86400);
        Cache::put(PurchaseEvents::pauseKey(self::PAGE_ID), now()->getTimestamp() + 1800, 3600); // naka-pause pa
        $this->sweep();

        $this->assertSame([['failed', 'too_old', 0], []], [$this->outcome($row), $this->seen]);
    }

    public function test_s_327_2_2_a_page_turned_off_and_on_again_between_two_tries_still_stops_its_waiting_orders(): void
    {
        $this->answers = [self::notLive()];
        $retry = $this->newOrder();
        $noValue = $this->newOrder(['COD' => null]);
        $this->work();
        $this->pause();
        $paused = $this->newOrder();
        $this->send($paused);
        $this->seen = [];
        $this->turn('off');
        $this->sweep(); // bago pa ang susunod na subok ng alinman
        $this->turn('on');
        $this->at(86400);
        $this->sweep();

        $this->assertSame(['skipped:off', 'skipped:off', 'skipped:off'], [$this->state($retry), $this->state($noValue), $this->state($paused)]);
        $this->assertSame([], $this->seen);
    }

    public function test_s_327_5_3_when_the_cache_fails_there_is_no_call_and_the_order_waits(): void
    {
        $row = $this->newOrder();
        app(\App\Services\PageSettings::class)->get(self::PAGE, 'meta', 'purchase_events'); // ang settings ay nasa memo
        $real = Cache::getFacadeRoot();
        $store = \Mockery::mock($real)->makePartial();
        $store->shouldReceive('lock')->andThrow(new \RuntimeException('SENTINEL cache down'));
        Cache::swap($store);
        $this->send($row);
        Cache::swap($real);

        $this->assertSame([], $this->seen);
        $this->assertSame([['waiting', null, 0], 300], [$this->outcome($row), $this->next($row)]);
        $this->at(300);
        $this->sweep();
        $this->assertSame('sent', $this->state($row));
    }

    // ---- S-327.5.4: ang alert ----

    public function test_s_327_5_4_one_alert_per_page_per_manila_day_without_customer_data(): void
    {
        $this->pause();
        $this->assertCount(1, $this->alerts());
        $first = $this->alerts()[0];
        $this->assertEquals(['page' => self::PAGE, 'since' => '2026-10-23 10:20:00',
            'text' => 'Purchase events paused (replies are not affected): Meta refused: the app has no permission for this page. Orders: 3'], $first);

        $this->at(600);
        Cache::forget(PurchaseEvents::pauseKey(self::PAGE_ID)); // isa pang pause sa parehong araw
        $this->pause();
        $this->assertSame([$first['since']], array_column($this->alerts(), 'since'), 'still the first one of the day');
        $this->secondPage();
        $this->allow(self::BASE, '2002');
        $this->answers = [self::meta(190)];
        for ($i = 0; $i < 3; $i++) $this->send($this->newOrder(['PAGE' => 'Page Dos'], '2002'));
        $this->assertCount(1, $this->alerts('Page Dos'), 'each page has its own');

        Carbon::setTestNow(Carbon::parse('2026-10-24 00:00:01', 'Asia/Manila'));
        Cache::forget(PurchaseEvents::pauseKey(self::PAGE_ID));
        $this->assertSame([], $this->alerts(), 'a new day starts without one');
        $this->pause();
        $this->assertSame(['2026-10-24 00:00:01'], array_column($this->alerts(), 'since'));
    }

    public function test_s_327_5_4_temporary_failures_alert_nobody_and_an_alert_failure_changes_nothing(): void
    {
        $this->answers = [0, [500, ''], [429, ''], self::meta(4), [422, '']];
        for ($i = 0; $i < 5; $i++, $this->unhold()) $this->send($this->newOrder());
        $this->assertSame([], $this->alerts());

        $real = Cache::getFacadeRoot();
        $store = \Mockery::mock($real)->makePartial();
        $store->shouldReceive('add')->andReturnUsing(fn ($key, ...$a) => str_starts_with($key, 'purchase-events:alert:') ? throw new \RuntimeException('alert down') : $real->add($key, ...$a));
        Cache::swap($store);
        $this->pause();
        Cache::swap($real);
        $late = $this->newOrder();
        $this->send($late);

        $this->assertSame(3, DB::table(PurchaseEvents::TABLE)->where('state', 'failed:setup')->count());
        $this->assertSame('paused', $this->state($late), 'the pause still starts');
    }

    // ---- S-327.5.5: dalawang tawag lang nang sabay ----

    public function test_s_327_5_5_a_third_job_gets_no_place_and_uses_no_attempt_or_wait(): void
    {
        [$a, $b, $c] = [$this->newOrder(), $this->newOrder(), $this->newOrder()];
        $this->answers = [
            function () use ($b) {
                $this->send($b);

                return [200, self::SENT];
            },
            function () use ($c) {
                $start = microtime(true);
                $this->send($c);
                $this->inside = [$this->outcome($c), $this->next($c), microtime(true) - $start];

                return [200, self::SENT];
            },
            [200, self::SENT],
        ];
        $this->send($a);

        $this->assertSame(['waiting', null, 0], $this->inside[0]);
        $this->assertSame(60, $this->inside[1]);
        $this->assertLessThan(1.0, $this->inside[2], 'it does not wait in the worker');
        $this->assertCount(2, $this->seen);
        $this->at(60);
        $this->sweep();
        $this->assertSame([['sent', null, 1], 3], [$this->outcome($c), count($this->seen)]);
    }

    public function test_s_327_5_5_a_place_is_given_back_and_one_left_by_a_killed_worker_expires(): void
    {
        for ($i = 1; $i <= 2; $i++) $this->assertTrue(Cache::lock(PurchaseEvents::placeKey($i), PurchaseEvents::PLACE_SECONDS)->get());
        $row = $this->newOrder();
        $this->send($row);
        $this->assertSame('waiting', $this->state($row));
        $this->at(PurchaseEvents::PLACE_SECONDS + 1);
        $this->sweep();
        $this->assertSame('sent', $this->state($row));

        $this->answers = [fn () => throw new \RuntimeException('down')];
        for ($i = 0; $i < 4; $i++, $this->unhold()) $this->send($this->newOrder());
        $this->assertCount(5, $this->seen, 'each call gave its place back');
        $this->assertGreaterThan(90, PurchaseEvents::PLACE_SECONDS);
    }

    // ---- S-327.5.6: ang sweep ----

    public function test_s_327_5_6_a_lost_job_is_queued_again_after_30_minutes_and_a_live_one_is_not(): void
    {
        $row = $this->newOrder();
        $this->at(1799);
        app(PurchaseEvents::class)->sweep();
        $this->assertSame(1, $this->pushed());
        $this->at(1800);
        app(PurchaseEvents::class)->sweep();
        app(PurchaseEvents::class)->sweep(); // dalawang sweep: isang job lang
        $this->assertSame(2, $this->pushed());
        $this->work();

        $this->assertSame([['sent', null, 1], 1], [$this->outcome($row), count($this->seen)]);
    }

    public function test_s_327_5_6_at_most_200_orders_are_queued_per_run_and_two_sweeps_never_queue_one_twice(): void
    {
        // 200 kada takbo: 50 ay laging nakalaan sa dagdag na job ng mga nawalan ng job.
        for ($i = 1; $i <= 250; $i++) $this->raw(100000 + $i);
        for ($i = 1; $i <= 50; $i++) $this->raw(200000 + $i, ['state' => 'queued']);
        $this->assertSame(200, app(PurchaseEvents::class)->sweep()['queued']);
        $this->assertSame(100, app(PurchaseEvents::class)->sweep()['queued']);
        $this->assertSame(0, app(PurchaseEvents::class)->sweep()['queued']);
        $this->assertSame(300, $this->pushed());
        $this->assertSame(300, \Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendPurchaseEvent::class)->map->rowId->unique()->count());
    }

    public function test_s_327_5_6_a_released_page_shares_the_200_so_lost_and_waiting_orders_still_go(): void
    {
        for ($i = 1; $i <= 300; $i++) $this->raw(100000 + $i, ['state' => 'paused', 'next_at' => now()->addDays(6)->getTimestamp()]);
        for ($i = 1; $i <= 300; $i++) $this->raw(200000 + $i, ['state' => 'paused', 'page_id' => '2002', 'next_at' => now()->addDays(6)->getTimestamp()]);
        for ($i = 1; $i <= 300; $i++) $this->raw(300000 + $i, ['page_id' => '3003']);

        $this->assertSame(150, app(PurchaseEvents::class)->sweep()['queued']);
        $queued = DB::table(PurchaseEvents::TABLE)->where('state', 'queued')->selectRaw('page_id, COUNT(*) AS n')->groupBy('page_id')->pluck('n', 'page_id')->all();
        $this->assertEquals(['1001' => 50, '2002' => 50, '3003' => 50], $queued);
    }

    public function test_s_327_5_6_every_stale_call_is_unconfirmed_and_never_queued_again(): void
    {
        $this->raw(100001, ['state' => 'sending', 'attempts' => 1]);
        $this->raw(100002, ['state' => 'sending', 'attempts' => 300]);
        $this->raw(100003, ['state' => 'sending', 'attempts' => 1, 'next_at' => now()->getTimestamp() + 1]);
        $this->assertSame(2, app(PurchaseEvents::class)->sweep()['failed']);
        $this->assertSame([['failed:unconfirmed', 'no_result', 1], ['failed:unconfirmed', 'no_result', 300], ['sending', null, 1]],
            [$this->outcome(100001), $this->outcome(100002), $this->outcome(100003)]);
        $this->assertSame(0, $this->pushed());
    }

    public function test_s_327_5_6_the_sweep_never_queues_while_the_site_is_off_and_stops_the_waiting_orders(): void
    {
        for ($i = 1; $i <= 250; $i++) $this->raw(100000 + $i, ['state' => ['waiting', 'paused', 'queued'][$i % 3]]);
        $this->raw(100999, ['state' => 'sent', 'next_at' => null]);
        config(['purchase_events.since' => '']);
        $this->assertSame([0, 200], [($r = app(PurchaseEvents::class)->sweep())['queued'], $r['off']]);
        app(PurchaseEvents::class)->sweep();

        $this->assertSame(250, DB::table(PurchaseEvents::TABLE)->where('state', 'skipped:off')->whereNull('next_at')->count());
        $this->assertSame([0, 'sent'], [$this->pushed(), $this->outcome(100999)[0]]);

        // Ang naputol na tawag ay hindi na rin inuulit habang nakapatay; ang tumatakbo pa ay hindi ginagalaw.
        $this->raw(101001, ['state' => 'sending', 'attempts' => 1]);
        $this->raw(101002, ['state' => 'sending', 'attempts' => 1, 'next_at' => now()->getTimestamp() + 1]);
        app(PurchaseEvents::class)->sweep();
        $this->assertSame(['failed:unconfirmed', 'sending'], [$this->outcome(101001)[0], $this->outcome(101002)[0]]);
    }

    public function test_s_327_5_6_the_sweep_runs_every_minute_and_does_not_overlap(): void
    {
        $this->artisan('purchase-events:sweep')->assertSuccessful();
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'purchase-events:sweep'));

        $this->assertNotNull($event);
        $this->assertSame(['* * * * *', true], [$event->expression, $event->withoutOverlapping]);
    }
}
