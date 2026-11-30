<?php

namespace Tests\Feature\OrderEncode;

use App\Models\BotcakeChat;
use App\Models\MacroOutput;
use App\Services\OrderEncode\PurchaseEvents;
use App\Services\OrderEncode\PurchaseEventsTable;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 327, amendment 4: ang hold ng address (A), ang created_at sa iisang session (B), ang eksaktong 404 (C), ang turno ng subok
 * (1), ang preload ng mga pangalan (2), ang ulit ng insert (3), ang nahuling sent (4) at ang mga bantay ng test (T).
 */
class PurchaseEventsAmendment4Test extends PurchaseEventsTestCase
{
    private const OTHER = 'https://second.example.test/api';

    private static function refusal(int $http, string $code): array
    {
        return [$http, ['error' => ['code' => $code, 'message' => 'SENTINEL']]];
    }

    private function now(): int
    {
        return now()->getTimestamp();
    }

    private function table()
    {
        return DB::table(PurchaseEvents::TABLE);
    }

    /** Ang hold ng address, o null. */
    private function hold(string $base = self::BASE): ?array
    {
        return Cache::get(PurchaseEvents::holdKey($base));
    }

    /** Isa pang page sa parehong address. */
    private function pageDos(): void
    {
        $this->secondPage();
        $this->allow(self::BASE, '2002');
    }

    private function dos(array $over = []): MacroOutput
    {
        return $this->newOrder($over + ['PAGE' => 'Page Dos'], '2002');
    }

    /** Isang page sa ibang address (route). */
    private function pageTres(): void
    {
        config(['services.gateway.urls' => 'second=' . self::OTHER]);
        $this->setting('botcake', 'page_id', '3003', false, 'Page Tres');
        $this->setting('forbeast', 'token', 'fbp_third', true, 'Page Tres');
        $this->setting('chatbot', 'gateway_app', 'second', false, 'Page Tres');
        $this->turn('on', 'Page Tres');
        $this->allow(self::OTHER, '3003');
    }

    /** Mga page na naka-set up at naka-pause, may $each na order. */
    private function pausedPages(int $from, int $n, int $each, int $until, ?string $route = null): void
    {
        $settings = $events = $orders = [];
        $at = now()->format('Y-m-d H:i:s');
        for ($p = $from; $p < $from + $n; $p++) {
            $base = ['page_name' => 'Page ' . $p, 'is_secret' => false, 'active' => true, 'created_at' => $at, 'updated_at' => $at];
            $rows = [['botcake', 'page_id', (string) (5000 + $p)], ['forbeast', 'token', 'fbp_' . $p], ['meta', 'purchase_events', 'on']];
            if ($route !== null) $rows[] = ['chatbot', 'gateway_app', $route];
            foreach ($rows as [$provider, $key, $value]) $settings[] = $base + ['provider' => $provider, 'key' => $key, 'value' => $value];
            $this->allow($route === null ? self::BASE : self::OTHER, (string) (5000 + $p));
            for ($i = 0; $i < $each; $i++) {
                $id = 100000 + $p * 10 + $i;
                $orders[] = ['id' => $id, 'PAGE' => 'Page ' . $p, 'botcake_psid' => (string) $id, 'COD' => '998', 'created_at' => $at, 'updated_at' => $at];
                $events[] = ['macro_output_id' => $id, 'page_id' => (string) (5000 + $p), 'page_name' => 'Page ' . $p, 'value' => '998.00', 'event_time' => $this->now(),
                    'state' => 'paused', 'next_at' => $this->now() + 6 * 86400, 'attempts' => 0, 'created_at' => $at, 'updated_at' => $at];
            }
            Cache::put(PurchaseEvents::pauseKey((string) (5000 + $p)), $until, 604800);
        }
        foreach ([['page_settings', $settings], ['macro_output', $orders], [PurchaseEvents::TABLE, $events]] as [$table, $rows]) {
            foreach (array_chunk($rows, 100) as $c) foreach (collect($c)->groupBy(fn ($r) => implode(',', array_keys($r))) as $g) DB::table($table)->insert($g->all());
        }
    }

    // ---- A: ang hold ng address ----

    /** @return array<string, array{0: mixed}> */
    public static function holding(): array
    {
        return [
            'no answer' => [0], 'any exception' => [fn () => throw new \RuntimeException('x')], '429' => [[429, '']], '500' => [[500, '']], '503' => [[503, '<html>']],
            '502 html' => [[502, '<html>']], '502 without a Meta code' => [self::meta(null)], 'redirect' => [[302, '', ['Location' => 'https://evil.example.test']]],
            'invalid 200' => [[200, '{"status":']], '202' => [[202, self::SENT]], 'too large' => [[200, str_repeat('a', 70000)]],
            'html 404' => [[404, '<html>']], 'html 403' => [[403, '<html>']], 'html 401' => [[401, '<html>']], '400' => [[400, '']], '408' => [[408, '']],
        ];
    }

    #[DataProvider('holding')]
    public function test_s_327_a4_a_an_unclear_result_holds_the_address_for_60_seconds_and_other_orders_use_nothing(mixed $answer): void
    {
        $this->pageDos();
        $this->answers = [$answer, [200, self::SENT]];
        $first = $this->newOrder();
        $next = [$this->newOrder(), $this->dos()];
        $this->work();

        $this->assertStringStartsWith('failed:', $this->event($first)->state);
        foreach ($next as $r) $this->assertSame(['waiting', null, 0], $this->outcome($r));
        $this->assertSame([1, 60], [count($this->seen), $this->next($next[0])]);
        $this->at(59);
        $this->sweep();
        $this->assertCount(1, $this->seen);
        foreach ([60, 120, 180] as $at) {
            $this->at($at);
            $this->sweep();
        }
        $this->assertSame([['sent', null, 1], ['sent', null, 1], null], [$this->outcome($next[0]), $this->outcome($next[1]), $this->hold()]);
        $this->assertStringStartsWith('failed:', $this->event($first)->state, 'its own call was unclear: never again');
        $this->assertCount(3, $this->seen);
    }

    /** @return array<string, array{0: mixed}> */
    public static function clearAnswers(): array
    {
        return [
            'sent' => [[200, self::SENT]], 'a coded refusal' => [self::refusal(404, 'page_not_found')], 'a coded 422' => [self::refusal(422, 'page_not_connected')],
            '422 validation' => [[422, ['message' => 'x', 'errors' => []]]], '502 with a Meta setup code' => [self::meta(200)], '502 with another Meta code' => [self::meta(100)],
            '502 with a rate limit' => [self::meta(4)], 'in_progress (one order only)' => [self::refusal(409, 'in_progress')], 'no such route' => [self::notLive()],
        ];
    }

    #[DataProvider('clearAnswers')]
    public function test_s_327_a4_a_a_clear_answer_never_starts_a_hold(mixed $answer): void
    {
        $this->pageDos();
        $this->answers = [$answer, [200, self::SENT]];
        $this->newOrder();
        $next = $this->dos();
        $this->work();

        $this->assertSame([['sent', null, 1], 2, null], [$this->outcome($next), count($this->seen), $this->hold()]);
    }

    public function test_s_327_a4_a_a_20_minute_outage_uses_six_of_fifty_orders_and_the_rest_are_sent_once(): void
    {
        $this->answers = [[503, '']];
        $rows = [];
        for ($i = 0; $i < 50; $i++) $rows[] = $this->newOrder();
        $this->work();
        $times = [0];
        for ($t = 20; $t < 1200; $t += 20) {
            $this->at($t);
            $before = count($this->seen);
            $this->sweep();
            if (count($this->seen) > $before) $times[] = $t;
            $this->assertLessThanOrEqual(1, count($this->seen) - $before);
        }
        $this->assertCount(6, $this->seen);
        foreach ([60, 120, 300, 300, 300] as $i => $gap) $this->assertGreaterThanOrEqual($gap, $times[$i + 1] - $times[$i], 'try ' . ($i + 1));
        $this->assertSame(44, $this->table()->where('state', 'waiting')->where('attempts', 0)->count());
        $this->assertNull(Cache::get(PurchaseEvents::pauseKey(self::PAGE_ID)));
        $this->assertNull(Cache::get('purchase-events:fails:' . self::PAGE_ID), 'separate from the page pause and its count');
        $this->assertSame([], PurchaseEvents::alerts());

        $this->answers = [[200, self::SENT]];
        for ($t = 1200; $t < 2400; $t += 60) {
            $this->at($t);
            $this->sweep();
        }
        $this->assertSame([44, 6, 50, null], [$this->table()->where('state', 'sent')->count(), $this->table()->where('state', 'failed:unconfirmed')->count(), count($this->seen), $this->hold()]);
    }

    public function test_s_327_a4_a_after_the_hold_only_one_order_tries_even_while_its_call_is_running(): void
    {
        $this->pageDos();
        $this->answers = [[500, '']];
        $this->send($this->newOrder());
        $this->at(60);
        [$a, $b, $c] = [$this->newOrder(), $this->dos(), $this->newOrder()];
        $this->answers = [function () use ($b, $c) {
            $this->send($b);
            $this->at(110); // kahit tumatagal ang tawag
            $this->send($c);

            return [200, self::SENT];
        }];
        $this->send($a);

        $this->assertSame([['sent', null, 1], ['waiting', null, 0], ['waiting', null, 0], null], [$this->outcome($a), $this->outcome($b), $this->outcome($c), $this->hold()]);
    }

    /** @return array<string, array{0: mixed}> */
    public static function late(): array
    {
        return ['a proven answer' => [[200, self::SENT]], 'a coded refusal' => [self::refusal(404, 'page_not_found')], 'an unclear answer' => [[500, '']]];
    }

    #[DataProvider('late')]
    public function test_s_327_a4_a_an_answer_to_a_call_from_before_the_hold_neither_ends_nor_lengthens_it(mixed $answer): void
    {
        $this->pageDos();
        $before = null;
        [$a, $b] = [$this->newOrder(), $this->dos()];
        $this->answers = [function () use ($b, $answer, &$before) {
            $this->send($b);
            $before = $this->hold();
            $this->at(30);

            return $answer;
        }, [500, '']];
        $this->send($a);

        $this->assertNotNull($before);
        $this->assertSame($before, $this->hold());
    }

    public function test_s_327_a4_a_a_late_answer_of_an_older_trial_does_not_change_the_hold_of_a_newer_one(): void
    {
        $this->answers = [[500, '']];
        $this->send($this->newOrder());
        $this->at(60);
        [$a, $b] = [$this->newOrder(), $this->newOrder()];
        $newer = null;
        $this->answers = [function () use ($b, &$newer) {
            $this->at(60 + 120); // natigil ang unang subok: isa na lang ulit ang sumusubok
            $this->answers = [[500, '']];
            $this->send($b);
            $newer = $this->hold();

            return [200, self::SENT];
        }];
        $this->send($a);

        $this->assertSame(['sent', 'failed:unconfirmed'], [$this->event($a)->state, $this->event($b)->state]);
        $this->assertSame([$newer, 180 + 120], [$this->hold(), $newer['until'] - strtotime('2026-10-23T10:20:00+08:00')]);
    }

    public function test_s_327_a4_a_a_killed_or_stale_call_starts_no_hold_and_a_killed_trial_is_followed_by_one_more(): void
    {
        $row = $this->newOrder();
        $this->table()->update(['state' => 'sending', 'attempts' => 1, 'next_at' => $this->now() + 600]);
        $this->at(600);
        $this->sweep();
        $this->assertSame(['failed:unconfirmed', null], [$this->event($row)->state, $this->hold()]);

        $this->answers = [[500, '']];
        $this->send($this->newOrder());
        $this->at(660);
        $killed = $this->newOrder();
        $inside = null;
        $hold = null;
        $this->answers = [function () use ($killed, &$inside, &$hold) {
            $inside = (array) $this->event($killed);
            $hold = $this->hold();

            return [200, self::SENT];
        }, [200, self::SENT]];
        $this->send($killed);
        $this->table()->where('macro_output_id', $killed->id)->update($inside); // napatay ang subok habang tumatawag
        Cache::put(PurchaseEvents::holdKey(self::BASE), $hold, 604800);
        $next = $this->newOrder();
        $this->send($next);
        $this->assertSame(['waiting', null, 0], $this->outcome($next), 'the killed trial still has its 2 minutes');
        $this->at(780);
        $this->sweep();
        $this->assertSame([['sent', null, 1], null], [$this->outcome($next), $this->hold()]);
    }

    public function test_s_327_a4_a_no_cache_means_no_call_and_an_emptied_cache_allows_one_unclear_call_per_worker(): void
    {
        $row = $this->newOrder();
        $real = Cache::getFacadeRoot();
        $store = \Mockery::mock($real)->makePartial();
        $store->shouldReceive('get')->andReturnUsing(fn ($key, ...$a) => is_string($key) && str_starts_with($key, 'purchase-events:hold') ? throw new \RuntimeException('cache down') : $real->get($key, ...$a));
        Cache::swap($store);
        $this->send($row);
        Cache::swap($real);
        $this->assertSame([['waiting', null, 0], 300, []], [$this->outcome($row), $this->next($row), $this->seen]);

        $this->answers = [[500, '']];
        for ($i = 0; $i < 5; $i++) $this->send($this->newOrder());
        $this->assertCount(1, $this->seen);
        Cache::flush();
        for ($i = 0; $i < 5; $i++) $this->send($this->newOrder());
        $this->assertCount(2, $this->seen, 'one more, then the hold is back (jobs run one at a time here)');
    }

    public function test_s_327_a4_a_another_address_keeps_working_behind_a_large_blocked_backlog(): void
    {
        $this->pageTres();
        $this->answers = [fn (Request $r) => str_starts_with($r->url(), self::OTHER) ? [200, self::SENT] : [500, '']];
        for ($i = 0; $i < 400; $i++) $this->newOrder();
        $this->work();
        for ($m = 1; $m < 10; $m++) {
            $this->at($m * 60);
            $this->sweep();
        }
        $this->at(600);
        $fresh = $this->newOrder(['PAGE' => 'Page Tres'], '3003');
        $later = $this->newOrder(['PAGE' => 'Page Tres', 'COD' => null], '3003');
        MacroOutput::whereKey($later->id)->update(['COD' => '499']);
        $jobs = $this->pushed();
        for ($m = 10; $m <= 12; $m++) {
            $this->at($m * 60);
            $this->sweep();
        }

        $this->assertSame(['sent', 'sent'], [$this->event($fresh)->state, $this->event($later)->state]);
        $this->assertLessThanOrEqual(3 * 31 + 3, $this->pushed() - $jobs, 'a blocked backlog wakes at most 30 orders a minute');
        $this->assertNotNull($this->hold());
        $this->assertNull($this->hold(self::OTHER));
    }

    public function test_s_327_a4_a_a_blocked_order_waits_up_to_6_days_without_a_call(): void
    {
        $this->answers = [[500, '']];
        $this->send($this->newOrder());
        $row = $this->newOrder();
        $this->at(6 * 86400);
        Cache::put(PurchaseEvents::holdKey(self::BASE), ['id' => 'x', 'step' => 2, 'until' => $this->now() + 300], 604800);
        $this->send($row);
        $this->assertSame(['waiting', null, 0], $this->outcome($row));
        $this->assertSame(6 * 86400, $this->next($row), 'never planned after the limit');
        $this->at(6 * 86400 + 1);
        $this->sweep();
        $this->assertSame([['failed', 'too_old', 0], 1], [$this->outcome($row), count($this->seen)]);
    }

    /** @return array<string, array{0: int}> */
    public static function both(): array
    {
        return ['50 and 50 pages' => [50], '150 and 150 pages' => [150]];
    }

    #[DataProvider('both')]
    public function test_s_327_a4_a_page_trials_and_address_trials_together_never_wait_forever_or_call_too_often(int $n): void
    {
        config(['services.gateway.urls' => 'second=' . self::OTHER]);
        $this->pausedPages(1, $n, 2, $this->now() - 1); // ang address na pumapalya
        $this->pausedPages(1001, $n, 2, $this->now() - 1, 'second'); // ang maayos na address: bawat page ay tinatanggihan pa
        $recovered = false;
        $this->answers = [function (Request $r) use (&$recovered) {
            if (str_starts_with($r->url(), self::OTHER)) return self::refusal(404, 'page_not_found');

            return $recovered ? [200, self::SENT] : [500, ''];
        }];
        $bad = $good = [];
        $stop = 3 * max(30, $n) + 30;
        for ($m = 0; $m < $stop; $m++) {
            $this->at($m * 60);
            app(PurchaseEvents::class)->sweep();
            $before = count($this->seen);
            $this->work(2); // dalawang tawag na tig-60 segundo
            $this->assertLessThanOrEqual(2, count($this->seen) - $before);
            foreach (array_slice($this->seen, $before) as $r) {
                if (str_starts_with($r->url(), self::OTHER)) $good[$r->url()][] = $m;
                else $bad[] = $m;
            }
        }
        $gaps = [];
        foreach ($good as $t) for ($i = 1; $i < count($t); $i++) $gaps[] = $t[$i] - $t[$i - 1];
        $badGaps = array_map(fn ($i) => $bad[$i] - $bad[$i - 1], range(1, count($bad) - 1));
        $this->assertCount($n, $good, 'every page of the healthy address had its turn');
        $this->assertGreaterThanOrEqual(30, min($gaps));
        $this->assertLessThanOrEqual(max(30, $n) + 30, max($gaps));
        $this->assertGreaterThanOrEqual(5, min(array_slice($badGaps, 2)), 'the failed address: one call per 5 minutes after the first ones');

        $recovered = true;
        for ($done = $stop; $done < $stop + 600 && $this->table()->where('macro_output_id', '<', 110000)->whereIn('state', ['paused', 'waiting', 'queued'])->exists(); $done++) {
            $this->at($done * 60);
            app(PurchaseEvents::class)->sweep();
            $this->work(2);
        }
        $this->assertSame(0, $this->table()->where('macro_output_id', '<', 110000)->whereNotIn('state', ['sent', 'failed:unconfirmed'])->count(), 'nothing waits forever');
        if (getenv('PURCHASE_EVENTS_REPORT')) {
            fwrite(STDERR, sprintf("\n%d + %d pages, 60 s calls, 2 places: healthy address's pages: first turn by minute %d, gaps %d to %d min; failed address: %d calls in %d min, longest gap %d min, all its orders finished %d min after it recovered\n",
                $n, $n, max(array_map(fn ($t) => $t[0], $good)), min($gaps), max($gaps), count($bad), $stop, max($badGaps), $done - $stop));
        }
    }

    public function test_s_327_a4_a_the_panel_shows_how_many_addresses_are_held_and_the_next_try_without_an_address_or_key(): void
    {
        $this->answers = [[500, '']];
        $this->send($this->newOrder());
        $r = $this->actingAs($this->user())->get('/order-encode/purchase-events')->assertOk();
        $this->assertSame(['addresses' => 1, 'next' => '10:21'], $r->viewData('panel')['holds']);
        $r->assertSee('Gateway addresses on hold:')->assertSee('10:21')->assertDontSee('gw.example.test')->assertDontSee(self::KEY);

        Cache::flush();
        $this->get('/order-encode/purchase-events')->assertOk()->assertDontSee('Gateway addresses on hold:');
    }

    public function test_s_327_a4_a_a_page_trial_blocked_by_its_address_keeps_its_30_minutes_and_one_call_is_both_trials(): void
    {
        $this->pausedPages(1, 1, 1, $this->now() - 1);
        $pause = Cache::get(PurchaseEvents::pauseKey('5001'));
        Cache::put(PurchaseEvents::holdKey(self::BASE), ['id' => 'x', 'step' => 0, 'until' => $this->now() + 60], 604800);
        $this->sweep();
        $this->assertSame([['paused', null, 0], null, $pause, []], [$this->outcome(100010), $this->event(100010)->trial_at, Cache::get(PurchaseEvents::pauseKey('5001')), $this->seen]);
        $this->at(59);
        $jobs = $this->pushed();
        $this->sweep();
        $this->assertSame($jobs, $this->pushed(), 'not chosen while its address is on hold');

        $this->at(60);
        $inside = null;
        $this->answers = [function () use (&$inside) {
            $inside = [Cache::get(PurchaseEvents::pauseKey('5001')), $this->hold()['until']];

            return [200, self::SENT];
        }];
        $this->sweep();
        $this->assertSame([[$this->now() + 1800, $this->now() + 120], 1], [$inside, count($this->seen)]);
        $this->assertSame(['sent', null, null], [$this->event(100010)->state, Cache::get(PurchaseEvents::pauseKey('5001')), $this->hold()]);
    }

    public function test_s_327_a4_a_a_hold_that_starts_while_a_job_gets_its_place_stops_it_before_sending(): void
    {
        $row = $this->newOrder();
        $done = false;
        Event::listen(RetrievingKey::class, function (RetrievingKey $e) use (&$done) {
            if ($done || $e->key !== PurchaseEvents::TURN_KEY) return;
            $done = true;
            Cache::put(PurchaseEvents::holdKey(self::BASE), ['id' => 'x', 'step' => 0, 'until' => $this->now() + 60], 604800);
        });
        $this->send($row);

        $this->assertSame([true, ['waiting', null, 0], []], [$done, $this->outcome($row), $this->seen]);
        $this->assertTrue(Cache::lock(PurchaseEvents::placeKey(1), 5)->get(), 'it gave its place back');
    }

    public function test_s_327_a4_a_a_clear_but_unproven_answer_of_the_one_try_keeps_the_hold_at_the_same_length(): void
    {
        foreach ([self::notLive(), self::refusal(409, 'in_progress'), [422, ['message' => 'x']]] as $answer) {
            Cache::flush();
            Cache::put(PurchaseEvents::holdKey(self::BASE), ['id' => 'x', 'step' => 1, 'until' => $this->now()], 604800);
            $this->answers = [$answer];
            $this->send($this->newOrder());
            $this->assertSame([1, $this->now() + 120], [$this->hold()['step'], $this->hold()['until']]);
            $this->assertNotSame('x', $this->hold()['id']);
        }
    }

    public function test_s_327_a4_a_a_busy_state_lock_makes_no_call_loses_no_hold_or_pause_and_clears_nothing(): void
    {
        $late = $this->newOrder();
        Cache::put(PurchaseEvents::holdKey(self::BASE), ['id' => 'x', 'step' => 0, 'until' => $this->now() - 1], 604800);
        $row = $this->newOrder();
        Sleep::fake(syncWithCarbon: true); // ang hintay ng lock ay nagpapagalaw ng oras ng test
        Cache::lock('purchase-events:state', 999999)->get();
        $this->send($row);
        $this->assertSame([['waiting', null, 0], []], [$this->outcome($row), $this->seen], 'the one try needs the lock');

        $this->unhold();
        $this->answers = [[500, '']];
        $this->send($this->newOrder());
        $this->assertSame(0, $this->hold()['step'] ?? null, 'the hold still starts');

        $this->unhold();
        $this->answers = [self::meta(200)];
        for ($i = 0; $i < 3; $i++) $this->send($this->newOrder());
        $this->assertNotNull(Cache::get(PurchaseEvents::pauseKey(self::PAGE_ID)), 'the pause still starts');

        Cache::forget(PurchaseEvents::pauseKey(self::PAGE_ID));
        $this->answers = [[200, self::SENT]];
        $this->send($late);
        $this->assertSame(['sent', 3], [$this->event($late)->state, (int) Cache::get('purchase-events:fails:' . self::PAGE_ID)], 'nothing is cleared');
    }

    public function test_s_327_a4_3_a_second_insert_of_the_same_order_changes_nothing_and_queues_no_job(): void
    {
        $row = $this->newOrder();
        $before = (array) $this->event($row);
        $this->at(5);
        PurchaseEvents::created($row, self::PAGE_ID);

        $this->assertSame([1, 1, $before], [$this->pushed(), $this->table()->count(), (array) $this->event($row)]);
    }

    public function test_s_327_a4_3_a_deadlock_inside_a_transaction_is_never_tried_again(): void
    {
        Sleep::fake();
        $this->failInserts([1213]);
        DB::beginTransaction();
        try {
            (new \ReflectionMethod(PurchaseEvents::class, 'insert'))->invoke(null, ['macro_output_id' => 1, 'page_id' => '1001', 'page_name' => 'x', 'event_time' => 1, 'state' => 'queued']);
            $this->fail('the deadlock must be thrown');
        } catch (QueryException) {
            $this->assertSame(1, $this->fails);
        } finally {
            DB::rollBack();
        }
    }

    public function test_s_327_a4_a_a_held_order_is_stopped_before_it_takes_a_place_and_waits_for_the_hold(): void
    {
        for ($i = 1; $i <= 2; $i++) Cache::lock(PurchaseEvents::placeKey($i), 600)->get();
        Cache::put(PurchaseEvents::holdKey(self::BASE), ['id' => 'x', 'step' => 2, 'until' => $this->now() + 300], 604800);
        $row = $this->newOrder();
        $this->send($row);

        $this->assertSame([['waiting', null, 0], 300], [$this->outcome($row), $this->next($row)], 'the hold, not the 60 s of a busy place');
    }

    public function test_s_327_a4_a_a_page_trial_blocked_after_it_got_a_place_keeps_its_30_minutes(): void
    {
        $this->pausedPages(1, 1, 1, $this->now() - 1);
        $pause = Cache::get(PurchaseEvents::pauseKey('5001'));
        app(PurchaseEvents::class)->sweep();
        $done = false;
        Event::listen(RetrievingKey::class, function (RetrievingKey $e) use (&$done) {
            if ($done || $e->key !== PurchaseEvents::TURN_KEY) return;
            $done = true;
            Cache::put(PurchaseEvents::holdKey(self::BASE), ['id' => 'x', 'step' => 0, 'until' => $this->now() + 60], 604800);
        });
        $this->send(100010);

        $this->assertSame([true, ['paused', null, 0], $pause, []], [$done, $this->outcome(100010), Cache::get(PurchaseEvents::pauseKey('5001')), $this->seen]);
    }

    public function test_s_327_a4_1_a_healthy_order_with_no_place_never_takes_the_turn_of_a_trial(): void
    {
        for ($i = 1; $i <= 2; $i++) Cache::lock(PurchaseEvents::placeKey($i), 600)->get();
        $row = $this->newOrder();
        $this->send($row);

        $this->assertSame([['waiting', null, 0], null], [$this->outcome($row), Cache::get(PurchaseEvents::TURN_KEY)]);
    }

    // ---- B: ang created_at ----

    public function test_s_327_a4_b_a_changed_session_time_zone_moves_both_times_and_the_order_is_still_sent(): void
    {
        $row = $this->newOrder();
        $event = $row->created_at->getTimestamp();
        $this->assertSame($row->getRawOriginal('created_at'), $this->event($row)->created_at, 'the order row\'s own time');
        // Gaya ng ibang time zone ng session: parehong column ang nag-iiba ng basa, at parehong oras pa rin.
        foreach (['macro_output' => 'id', PurchaseEvents::TABLE => 'macro_output_id'] as $table => $key) DB::table($table)->where($key, $row->id)->update(['created_at' => '2026-10-23 02:20:00']);
        $this->work();

        $this->assertSame(['sent', $event], [$this->event($row)->state, $this->seen[0]['event_time']]);
    }

    public function test_s_327_a4_b_a_reused_changed_or_missing_order_row_is_still_final_and_read_in_one_query(): void
    {
        [$a, $b, $c, $d] = [$this->newOrder(), $this->newOrder(), $this->newOrder(), $this->newOrder()];
        DB::table('macro_output')->where('id', $a->id)->update(['created_at' => '2026-10-23 10:20:01']);
        DB::table('macro_output')->where('id', $b->id)->update(['created_at' => null]);
        DB::table('macro_output')->where('id', $c->id)->delete();
        $this->table()->where('macro_output_id', $d->id)->update(['created_at' => null]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->work();
        DB::disableQueryLog();

        $this->assertSame([['failed', 'order_changed', 0], ['failed', 'order_changed', 0], ['failed', 'order_gone', 0], ['failed', 'order_changed', 0]],
            [$this->outcome($a), $this->outcome($b), $this->outcome($c), $this->outcome($d)]);
        $reads = array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_contains($q, 'macro_output"') && str_starts_with($q, 'select'));
        foreach ($reads as $q) if (str_contains($q, 'botcake_psid')) $this->assertStringContainsString('"macro_output"."created_at" = "' . PurchaseEvents::TABLE . '"."created_at"', $q);
        $this->assertSame([], $this->seen);
    }

    public function test_s_327_a4_b_a_different_type_of_the_order_column_keeps_the_feature_off_and_orders_work(): void
    {
        $this->assertTrue(PurchaseEventsTable::complete());
        $this->assertSame([], PurchaseEventsTable::orderColumnProblems(['type' => 'timestamp'], ['type' => 'timestamp'], 'mysql'));
        foreach ([['datetime', 'timestamp'], ['timestamp(6)', 'timestamp'], ['timestamp', 'timestamp(3)'], ['datetime', 'datetime']] as [$order, $own]) {
            $this->assertNotSame([], PurchaseEventsTable::orderColumnProblems(['type' => $order], ['type' => $own], 'mysql'), "$order and $own");
        }
        $this->assertNotSame([], PurchaseEventsTable::orderColumnProblems(null, ['type' => 'timestamp'], 'mysql'));

        Schema::table('macro_output', fn (Blueprint $t) => $t->dropColumn('created_at'));
        Schema::table('macro_output', fn (Blueprint $t) => $t->string('created_at')->nullable());
        Cache::flush();
        $this->assertFalse(PurchaseEvents::ready());
        $this->newOrder();
        $this->assertSame([1, 0], [MacroOutput::count(), $this->pushed()]);
        (require base_path(self::MIGRATION))->up(); // hindi pinipigilan ang deploy, at hindi ginagalaw ang macro_output
        $this->assertFalse(PurchaseEvents::ready());
    }

    // ---- C: ang eksaktong 404 ----

    public function test_s_327_a4_c_the_exact_missing_route_answer_is_what_laravel_gives_with_debug_off(): void
    {
        config(['app.debug' => false]);
        $url = '/api/v1/pages/1001/purchase-events';
        $r = $this->call('POST', $url, [], [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], '{}');
        $this->assertSame([404, self::noRoute(self::POST_URL)[1]], [$r->getStatusCode(), $r->getContent()]);
        config(['app.debug' => true]);
        $this->assertNotSame(self::noRoute(self::POST_URL)[1], $this->postJson($url)->getContent());
    }

    /** @return array<string, array{0: mixed}> */
    public static function other404(): array
    {
        $exact = self::noRoute(self::POST_URL)[1];

        return [
            'html' => ['<html>'], 'empty' => [''], 'one line' => [(string) json_encode(json_decode($exact, true))], 'a new line after it' => [$exact . "\n"],
            'a space before it' => [' ' . $exact], 'a BOM' => ["\xEF\xBB\xBF" . $exact], 'one more key' => [str_replace("\n}", ",\n    \"x\": 1\n}", $exact)],
            'another page' => [str_replace('1001', '1002', $exact)], 'another path' => [str_replace('api/v1', 'v1', $exact)], 'a slash before the path' => [str_replace('route api', 'route /api', $exact)],
            'escaped slashes' => [str_replace('/', '\\/', $exact)], 'debug on' => [str_replace("\n}", ",\n    \"exception\": \"x\"\n}", $exact)], 'abort(404)' => ["{\n    \"message\": \"\"\n}"],
            'not found' => ["{\n    \"message\": \"Not found.\"\n}"], 'a list' => ['[' . $exact . ']'], 'another code' => [['error' => ['code' => 'unauthorized']]], 'too large' => [$exact . str_repeat(' ', 70000)],
        ];
    }

    #[DataProvider('other404')]
    public function test_s_327_a4_c_every_other_uncoded_404_is_final_and_unconfirmed(mixed $body): void
    {
        $this->answers = [[404, $body], [200, self::SENT]];
        $row = $this->newOrder();
        $this->work();
        $this->assertSame('failed:unconfirmed', $this->event($row)->state);
        foreach ([60, 1800, 3600, 86400] as $at) {
            $this->at($at);
            $this->sweep();
            $this->send($row);
        }
        $this->assertCount(1, $this->seen);
    }

    public function test_s_327_a4_c_the_exact_one_is_held_at_the_same_address_only(): void
    {
        $this->answers = [self::notLive(), self::notLive(), [200, self::SENT]];
        [$a, $b] = [$this->newOrder(), $this->newOrder()];
        $this->send($a);
        $this->send($b);
        $this->assertSame([['waiting', 'no_route', 1], ['waiting', 'no_route', 1], null], [$this->outcome($a), $this->outcome($b), $this->hold()]);
        $this->at(1800);
        app(PurchaseEvents::class)->sweep();
        $this->send($a);
        $this->assertSame('sent', $this->event($a)->state);
        $this->allow(self::OTHER);
        config(['services.gateway.url' => self::OTHER]);
        $this->send($b);
        $this->assertSame(['failed', 'target_changed', 1], $this->outcome($b));
    }

    public function test_s_327_a4_c_other_404s_count_toward_the_page_pause_but_never_clear_one_or_prove_the_gateway_is_healthy(): void
    {
        $this->answers = [[404, '<html>']];
        foreach ([0, 60, 180] as $at) {
            $this->at($at);
            $this->send($this->newOrder());
        }
        $this->assertCount(3, $this->seen);
        $this->assertNotNull(Cache::get(PurchaseEvents::pauseKey(self::PAGE_ID)));
        $this->assertSame(2, $this->hold()['step']);
        BotcakeChat::forgetPageMap();
        $this->assertCount(1, PurchaseEvents::alerts());

        $waiting = $this->newOrder();
        $this->send($waiting);
        $this->assertSame('paused', $this->event($waiting)->state);
        $this->at(180 + 1800);
        $this->sweep();
        $this->assertSame(['failed:unconfirmed', 4], [$this->event($waiting)->state, count($this->seen)]);
        $this->assertGreaterThan($this->now(), Cache::get(PurchaseEvents::pauseKey(self::PAGE_ID)));
        $this->assertNotNull($this->hold());
    }

    // ---- 1: ang turno ng subok ----

    /** @return array<string, array{0: int, 1: bool}> */
    public static function busy(): array
    {
        return ['2 workers' => [2, false], '3 workers' => [3, false], '3 workers, a lock left by a killed one' => [3, true]];
    }

    #[DataProvider('busy')]
    public function test_s_327_a4_1_trials_get_places_while_healthy_orders_never_stop_coming(int $workers, bool $killed): void
    {
        $this->pausedPages(1, 12, 1, $this->now() - 1);
        $answers = fn (Request $r) => str_contains($r->url(), '/pages/1001/') ? [200, self::SENT] : self::refusal(404, 'page_not_found');
        $turns = $healthy = [];
        if ($killed) Cache::lock(PurchaseEvents::placeKey(2), PurchaseEvents::PLACE_SECONDS)->get();
        for ($m = 0; $m < 60 && count($turns) < 12; $m++) {
            $this->at($m * 60);
            app(PurchaseEvents::class)->sweep();
            [$one, $two] = [$this->newOrder(), $this->newOrder()];
            $level = 0;
            $seen = count($this->seen);
            // Ang unang worker ay laging may maayos na order; habang tumatawag ito, ang ikalawa ay isa pang maayos na order; ang
            // ikatlo (kung mayroon) ay ang mga subok. Ang tawag ay tumatagal hanggang matapos ang mga nasa loob nito.
            $this->answers = [function (Request $r) use (&$level, $two, $workers, $answers) {
                if (++$level === 1) {
                    if ($workers === 3) $this->send($two);
                    $this->trials();
                } elseif ($level === 2 && $workers === 3 && str_ends_with((string) $r['order_ref'], '-' . $two->id)) {
                    $this->trials();
                }

                return $answers($r);
            }];
            $this->send($one);
            foreach (array_slice($this->seen, $seen) as $r) {
                if (str_contains($r->url(), '/pages/1001/')) $healthy[$m] = true;
                else $turns[$r->url()] ??= $m;
            }
        }

        $this->assertCount(12, $turns, 'every trial ran');
        $this->assertLessThanOrEqual(30, max($turns));
        $this->assertCount($m, $healthy, 'healthy orders moved every minute');
        if (getenv('PURCHASE_EVENTS_REPORT')) fwrite(STDERR, sprintf("\n%d workers%s, constant healthy orders: 12 trials ran by minute %d\n", $workers, $killed ? ' and a lock left by a killed one' : '', max($turns)));
    }

    /** Pinapatakbo ang mga naka-queue na subok ng page (ang ikatlong worker). */
    private function trials(): void
    {
        foreach ($this->table()->where('state', 'queued')->whereNotNull('trial_at')->orderBy('trial_at')->orderBy('page_id')->pluck('macro_output_id') as $id) $this->send((int) $id);
    }

    public function test_s_327_a4_1_the_same_trial_keeps_its_turn_and_a_turn_never_lasts_forever(): void
    {
        $this->pausedPages(1, 1, 1, $this->now() - 1);
        app(PurchaseEvents::class)->sweep();
        $locks = [];
        for ($i = 1; $i <= 2; $i++) ($locks[$i] = Cache::lock(PurchaseEvents::placeKey($i), 600))->get();
        $this->send(100010);
        $this->assertSame([['waiting', null, 0], 100010], [$this->outcome(100010), (int) Cache::get(PurchaseEvents::TURN_KEY)]);

        $locks[2]->release(); // may bakanteng puwesto: para ito sa subok, hindi sa maayos na order
        $healthy = $this->newOrder();
        $this->send($healthy);
        $this->assertSame([['waiting', null, 0], []], [$this->outcome($healthy), $this->seen]);
        $this->at(60);
        app(PurchaseEvents::class)->sweep();
        $this->send(100010);
        $this->assertSame([1, null], [count($this->seen), Cache::get(PurchaseEvents::TURN_KEY)]);

        // Nawala ang may turno: ang sweep ang nag-aalis nito, o nag-e-expire ito.
        Cache::put(PurchaseEvents::TURN_KEY, 999999, PurchaseEvents::TURN_SECONDS);
        app(PurchaseEvents::class)->sweep();
        $this->assertNull(Cache::get(PurchaseEvents::TURN_KEY));
        Cache::put(PurchaseEvents::TURN_KEY, 999999, PurchaseEvents::TURN_SECONDS);
        $this->at(60 + PurchaseEvents::TURN_SECONDS + 1);
        $this->assertNull(Cache::get(PurchaseEvents::TURN_KEY));
    }

    // ---- 2: ang mga pangalan ----

    public function test_s_327_a4_2_1000_names_are_checked_in_batches_with_a_warm_and_an_empty_cache(): void
    {
        $at = now()->format('Y-m-d H:i:s');
        $settings = $events = [];
        for ($i = 1; $i <= 1000; $i++) {
            $settings[] = ['page_name' => 'Name ' . $i, 'provider' => 'meta', 'key' => 'purchase_events', 'value' => 'on', 'is_secret' => false, 'active' => true, 'created_at' => $at, 'updated_at' => $at];
            $events[] = ['macro_output_id' => 500000 + $i, 'page_id' => '1001', 'page_name' => 'Name ' . $i, 'value' => '1.00', 'event_time' => $this->now(), 'state' => 'waiting', 'next_at' => $this->now() + 9999];
        }
        foreach (array_chunk($settings, 100) as $c) DB::table('page_settings')->insert($c);
        foreach (array_chunk($events, 100) as $c) $this->table()->insert($c);
        PurchaseEvents::ready();
        $cache = $queries = 0;
        Event::listen([RetrievingKey::class, RetrievingManyKeys::class], function () use (&$cache) {
            $cache++;
        });
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $out = [];
        foreach (['empty', 'warm'] as $kind) {
            if ($kind === 'warm') foreach (array_slice($settings, 0) as $s) app(\App\Services\PageSettings::class)->get($s['page_name'], 'meta', 'purchase_events');
            app()->forgetInstance(\App\Services\PageSettings::class);
            if ($kind === 'empty') {
                Cache::flush();
                PurchaseEvents::ready();
            }
            [$c, $q] = [$cache, $queries];
            $this->assertSame(0, (new PurchaseEvents(new \App\Services\PageSettings))->sweep()['off']);
            $out[$kind] = [$cache - $c, $queries - $q];
        }
        if (getenv('PURCHASE_EVENTS_REPORT')) fwrite(STDERR, "\n1,000 names, [cache reads, queries]: " . json_encode($out) . "\n");
        foreach ($out as $kind => [$c, $q]) {
            $this->assertLessThanOrEqual(15, $c, $kind . ': cache reads');
            $this->assertLessThanOrEqual(30, $q, $kind . ': queries');
        }
        $this->assertSame(1000, $this->table()->where('state', 'waiting')->count());
    }

    public function test_s_327_a4_2_a_sweep_stops_at_its_own_time_limit_which_is_under_its_lock(): void
    {
        for ($i = 0; $i < 5; $i++) $this->newOrder(['COD' => null]);
        MacroOutput::query()->update(['COD' => '499']);
        $this->at(60);
        $this->assertSame(0, app(PurchaseEvents::class)->sweep(0)['queued']);
        $this->assertSame(5, app(PurchaseEvents::class)->sweep()['queued']);
        $this->assertLessThan(300, PurchaseEvents::SWEEP_SECONDS);
    }

    // ---- 3: ang ulit ng insert ----

    private int $fails = 0;

    /** Ang susunod na mga insert ng event ay pumapalya ($codes: ang error ng MySQL bawat isa). Bumibilang ng lahat ng subok. */
    private function failInserts(array $codes): void
    {
        $this->fails = 0;
        DB::beforeExecuting(function (string $sql) use (&$codes) {
            if (!str_starts_with($sql, 'insert') || !str_contains($sql, PurchaseEvents::TABLE)) return;
            $this->fails++;
            $code = array_shift($codes);
            if ($code === null) return;
            $pdo = new \PDOException('SENTINEL ' . $code);
            $pdo->errorInfo = [$code === 1213 ? '40001' : 'HY000', $code, 'x'];
            throw new QueryException('mysql', $sql, [], $pdo);
        });
    }

    public function test_s_327_a4_3_a_real_lock_timeout_of_one_second_is_tried_again_and_the_whole_wait_has_a_limit(): void
    {
        Sleep::fake();
        Exceptions::fake();
        $this->fails = 0;
        DB::beforeExecuting(function (string $sql) {
            if (!str_starts_with($sql, 'insert') || !str_contains($sql, PurchaseEvents::TABLE)) return;
            $this->fails++;
            usleep(1010000); // ang pinakamaikling lock wait ng MySQL
            $pdo = new \PDOException('lock');
            $pdo->errorInfo = ['HY000', 1205, 'x'];
            throw new QueryException('mysql', $sql, [], $pdo);
        });
        $start = hrtime(true);
        $row = $this->newOrder();

        $this->assertSame([3, null, 0, 1], [$this->fails, $this->event($row), $this->pushed(), MacroOutput::count()]);
        $this->assertLessThan(5.0, (hrtime(true) - $start) / 1e9, 'less than the 5 s the Update upload waits for the lock of the customer');
    }

    /** @return array<string, array{0: array<int, int>, 1: int, 2: bool}> */
    public static function inserts(): array
    {
        return [
            'no error' => [[], 1, true], 'one deadlock' => [[1213], 2, true], 'two deadlocks' => [[1213, 1213], 3, true], 'three deadlocks' => [[1213, 1213, 1213], 3, false],
            'a lock timeout, then it works' => [[1205], 2, true], 'a deadlock and a lock timeout' => [[1213, 1205], 3, true],
            'another error is not tried again' => [[1146], 1, false], 'a lost connection is not tried again' => [[2006], 1, false], 'a deadlock, then another error' => [[1213, 1062], 2, false],
        ];
    }

    #[DataProvider('inserts')]
    public function test_s_327_a4_3_only_a_deadlock_or_lock_timeout_of_the_insert_is_tried_again_up_to_3_times(array $codes, int $tries, bool $made): void
    {
        Sleep::fake();
        Exceptions::fake();
        $this->failInserts($codes);
        $row = $this->newOrder();

        $this->assertSame([$tries, $made, $made ? 1 : 0, 1], [$this->fails, $this->event($row) !== null, $this->pushed(), MacroOutput::count()]);
        $total = 0;
        Sleep::assertSlept(function (\Carbon\CarbonInterval $d) use (&$total) {
            $total += $d->totalMilliseconds;

            return true;
        }, max(0, min($tries - 1, 2)));
        $this->assertLessThanOrEqual(150, $total, 'the sleeps');
        $this->assertLessThanOrEqual(2500, PurchaseEvents::INSERT_LIMIT_MS);
        if (!$made) Exceptions::assertReported(fn (\RuntimeException $e) => !str_contains($e->getMessage(), 'SENTINEL'));
    }

    public function test_s_327_a4_3_a_slow_lock_timeout_is_not_tried_again_and_the_order_is_already_committed(): void
    {
        Sleep::fake();
        $codes = [1205, 1205];
        $this->fails = 0;
        DB::beforeExecuting(function (string $sql) use (&$codes) {
            if (!str_starts_with($sql, 'insert') || !str_contains($sql, PurchaseEvents::TABLE) || !$codes) return;
            $this->fails++;
            $this->assertSame([0, 1], [DB::transactionLevel(), MacroOutput::count()], 'after the commit of the order');
            array_shift($codes);
            usleep(PurchaseEvents::INSERT_LIMIT_MS * 1000 + 20000); // gaya ng innodb_lock_wait_timeout
            $pdo = new \PDOException('lock');
            $pdo->errorInfo = ['HY000', 1205, 'x'];
            throw new QueryException('mysql', $sql, [], $pdo);
        });
        $row = DB::transaction(fn () => $this->newOrder());

        $this->assertSame([1, null, 1], [$this->fails, $this->event($row), MacroOutput::count()]);
    }

    // ---- 4: ang nahuling sent ----

    public function test_s_327_a4_4_a_late_sent_of_an_unconfirmed_order_clears_no_pause_or_hold(): void
    {
        $row = $this->newOrder();
        $kept = null;
        $this->answers = [function () use (&$kept) {
            $this->at(600);
            app(PurchaseEvents::class)->sweep();
            Cache::put(PurchaseEvents::pauseKey(self::PAGE_ID), $this->now() + 1800, 604800);
            Cache::put('purchase-events:fails:' . self::PAGE_ID, 3, 604800);
            Cache::put(PurchaseEvents::holdKey(self::BASE), ['id' => 'x', 'step' => 0, 'until' => $this->now() + 60], 604800);
            $kept = [Cache::get(PurchaseEvents::pauseKey(self::PAGE_ID)), 3, $this->hold()];

            return [200, self::SENT];
        }];
        $this->send($row);

        $this->assertSame('sent', $this->event($row)->state);
        $this->assertSame($kept, [Cache::get(PurchaseEvents::pauseKey(self::PAGE_ID)), Cache::get('purchase-events:fails:' . self::PAGE_ID), $this->hold()]);
    }

    public function test_s_327_a4_4_a_sent_that_started_before_the_pause_does_not_clear_it_in_either_order(): void
    {
        // Nagsimula bago ang pause, dumating pagkatapos: nananatili ang pause.
        $a = $this->newOrder();
        $this->answers = [function () {
            $this->answers = [self::meta(200)];
            for ($i = 0; $i < 3; $i++) $this->send($this->newOrder());
            $this->assertNotNull(Cache::get(PurchaseEvents::pauseKey(self::PAGE_ID)));

            return [200, self::SENT];
        }];
        $this->send($a);
        $this->assertSame('sent', $this->event($a)->state);
        $this->assertNotNull(Cache::get(PurchaseEvents::pauseKey(self::PAGE_ID)));
        $this->assertSame(3, (int) Cache::get('purchase-events:fails:' . self::PAGE_ID));

        // Ang subok ng page mismo ang nag-aalis ng pause nito, maliban kung may mas bagong pause habang tumatawag.
        foreach ([true, false] as $newer) {
            Cache::put(PurchaseEvents::pauseKey(self::PAGE_ID), $this->now() + 1800, 604800);
            $row = $this->newOrder();
            $this->send($row);
            $this->at($this->next($row) === 0 ? 0 : (int) (now()->getTimestamp() - strtotime('2026-10-23T10:20:00+08:00')) + 1800);
            $this->answers = [function () use ($newer) {
                if ($newer) Cache::put(PurchaseEvents::pauseKey(self::PAGE_ID), $this->now() + 1801, 604800);

                return [200, self::SENT];
            }];
            $this->sweep();
            $this->assertSame('sent', $this->event($row)->state);
            $this->assertSame($newer, Cache::get(PurchaseEvents::pauseKey(self::PAGE_ID)) !== null);
            Cache::forget(PurchaseEvents::pauseKey(self::PAGE_ID));
        }
    }

    // ---- T: ang mga bantay ----

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> shop, price, COD, halaga */
    public static function prices(): array
    {
        return [
            'PRICE: ₱1.299' => ["PAGE: Page Uno\nPRICE: ₱1.299", '', '1.29', '1.29'], 'PRICE: ₱499-599' => ["PAGE: Page Uno\nPRICE: ₱499-599", '', '499', '499.00'],
            'PRICE: ₱499 x2' => ["PAGE: Page Uno\nPRICE: ₱499 x2", '', '499', '499.00'], 'PRICE: ₱1,29' => ["PAGE: Page Uno\nPRICE: ₱1,29", '', '129', '129.00'],
            'price field 499,599' => ['PAGE: Page Uno', '499,599', '499599', '499599.00'],
        ];
    }

    #[DataProvider('prices')]
    public function test_s_327_a4_t_the_reviewers_source_prices_through_insert_raw_as_today(string $shop, string $price, string $cod, string $value): void
    {
        $this->go($this->uploadGraph(['shop' => $shop, 'price' => $price]), runId: 'r1');

        $this->assertSame([$cod, $value], [MacroOutput::sole()->COD, $this->event(MacroOutput::sole())->value]);
    }

    /** @return array<string, array{0: \Closure}> */
    public static function guarded(): array
    {
        $post = fn (string $url, array $body) => Http::withToken('x')->post($url, $body);

        return [
            'the same order again' => [fn ($b) => $post(self::POST_URL, $b)],
            'the other site in the reference' => [fn ($b) => $post(self::POST_URL, ['order_ref' => str_replace('likha', 'incepxion', $b['order_ref'])] + $b)],
            'the reference of another order' => [fn ($b) => $post(self::POST_URL, ['order_ref' => 'likha-order-' . ((int) substr($b['order_ref'], 12) + 1)] + $b)],
            'no real reference' => [fn ($b) => $post(self::POST_URL, ['order_ref' => 'x'] + $b)],
            'another allowed address' => [fn ($b) => $post(self::OTHER . '/v1/pages/1001/purchase-events', $b)],
            'an address that is not allowed' => [fn ($b) => $post('https://evil.example.test/api/v1/pages/1001/purchase-events', $b)],
        ];
    }

    #[DataProvider('guarded')]
    public function test_s_327_a4_t_the_shared_check_catches_a_second_call_however_it_is_disguised(\Closure $again): void
    {
        $this->allow(self::OTHER);
        foreach ([[404, self::noRoute(self::POST_URL)[1] . str_repeat(' ', 70000)], 0, self::notLive()] as $i => $answer) {
            $row = $this->newOrder();
            $this->newOrder();
            $this->answers = [$answer, [200, self::SENT]];
            Cache::flush();
            $this->send($row);
            $body = $this->seen[count($this->seen) - 1]->data();
            $this->assertSame([], $this->strays);
            try {
                $again($body);
            } catch (\Throwable) {
                // gaya ng app na sumasalo ng error
            }
            $this->assertNotSame([], $this->strays, 'answer ' . $i);
            $this->strays = [];
        }
    }

    public function test_s_327_a4_t_the_calls_are_pinned_to_http_1_1_a_new_connection_and_no_resend(): void
    {
        // Inaalis ng Guzzle ang version sa mga option: ang request mismo ang tinitingnan. Ang default ng buong app ay 2.0 rito, kaya 1.1 lang kung itinakda ito ng feature.
        Http::globalOptions(['version' => '2.0', '_curl_retries' => 0, 'expect' => true]);
        $this->newOrder();
        $this->work();
        $o = $this->options;
        $this->assertSame('1.1', $this->seen[0]->toPsrRequest()->getProtocolVersion());
        $this->assertSame([2, false, false], [$o['_curl_retries'] ?? null, $o['expect'] ?? null, $o['allow_redirects'] ?? null]);
        $this->assertSame([true, true], [$o['curl'][CURLOPT_FRESH_CONNECT] ?? null, $o['curl'][CURLOPT_FORBID_REUSE] ?? null]);
    }

    /** Tseke ng source lang ng mga file ng feature: hindi nito napapatunayan ang ibang file, package, o dynamic na tawag. */
    public function test_s_327_a4_t_the_features_files_make_one_call_and_use_no_other_http_client(): void
    {
        $files = ['app/Services/OrderEncode/PurchaseEvents.php', 'app/Services/OrderEncode/PurchaseEventsTable.php', 'app/Jobs/SendPurchaseEvent.php', 'app/Console/Commands/PurchaseEventsSweep.php',
            'app/Http/Controllers/OrderEncodePurchaseEventsController.php', 'config/purchase_events.php', 'resources/views/order-encode/purchase-events.blade.php', self::MIGRATION];
        $calls = 0;
        foreach ($files as $f) {
            $code = '';
            foreach (token_get_all((string) file_get_contents(base_path($f))) as $t) if (!is_array($t) || !in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) $code .= is_array($t) ? $t[1] : $t;
            $this->assertDoesNotMatchRegularExpression('/GuzzleHttp|\bnew\s+\\\\?\w*Client\b|curl_(init|exec|multi)|fsockopen|stream_socket_client|stream_context_create|fopen\(|file_get_contents\(|shell_exec|proc_open|\bexec\(|Symfony\\\\Component\\\\HttpClient/', $code, $f);
            $calls += substr_count($code, 'Http::');
        }
        $this->assertSame(1, $calls);
    }
}
