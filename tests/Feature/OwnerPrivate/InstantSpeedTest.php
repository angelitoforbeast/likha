<?php

namespace Tests\Feature\OwnerPrivate;

use App\Services\DailyPrimaryItemService;
use App\Services\ItemAliasResolver;
use App\Services\OwnerPrivate\DayFiles;
use App\Services\OwnerPrivate\SummaryDays;
use Illuminate\Cache\Events\CacheEvent;
use Illuminate\Cache\Events\ForgettingKey;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Cache\Events\WritingManyKeys;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Spec 334, S-334.6: an open with every day saved is fast, makes no heavy query, and uses a fixed number of cache
 * calls and file reads, however many rows the days have. With OWNER_PRIVATE_334_SPEED=full it runs on more data than
 * spec 326 was measured on (60 pages, 491,000 orders, 368,000 parcels, 3,960 ad spend rows; some minutes) and prints
 * the times; otherwise on a small share of the same data.
 */
class InstantSpeedTest extends SavedDaysTestCase
{
    private const RUNS = 20;

    private function full(): bool
    {
        return getenv('OWNER_PRIVATE_334_SPEED') === 'full';
    }

    /** $pages pages × 66 days × $perDay orders, about 3 of 4 with a parcel (in batches). */
    private function seedBig(int $pages, int $perDay): void
    {
        Schema::table('macro_output', function ($t) {
            $t->index('ts_date');
            $t->index('waybill');
        });
        Schema::table('from_jnts', function ($t) {
            $t->index('waybill_number');
            $t->index('submission_time');
        });
        $days = self::days();
        $insert = function (string $table, array &$rows, int $size) {
            foreach (array_chunk($rows, $size) as $chunk) DB::table($table)->insert($chunk);
            $rows = [];
        };
        $seq = 0;
        for ($p = 0; $p < $pages; $p++) {
            $name = sprintf('Pahina %03d', $p);
            DB::table('page_sender_mappings')->insert(['PAGE' => $name, 'SENDER_NAME' => "Sender $p"]);
            $orders = $parcels = $ads = $primary = [];
            DB::beginTransaction();
            foreach ($days as $i => $day) {
                $item = '1 x Item ' . ($p % 20);
                for ($o = 0; $o < $perDay; $o++) {
                    $seq++;
                    $it = $o % 10 < 8 ? $item : '2 x Item ' . ($o % 7);
                    $shipped = $o % 4 !== 0;
                    $orders[] = ['PAGE' => $name, 'ITEM_NAME' => $it, 'STATUS' => $shipped ? 'Proceed' : 'Pending', 'COD' => (string) (399 + 100 * ($o % 5)), 'waybill' => $shipped ? "W$seq" : null, 'ts_date' => $day];
                    if ($shipped) {
                        $parcels[] = ['waybill_number' => "W$seq", 'sender' => "Sender $p", 'item_name' => $it, 'cod' => (string) (399 + 100 * ($o % 5)),
                            'status' => ['Delivered', 'Returned', 'In Transit', 'Delivered'][$seq % 4], 'submission_time' => date('Y-m-d', strtotime("$day +1 day")) . ' 09:00:00'];
                    }
                }
                $ads[] = ['day' => $day, 'page_name' => $name, 'amount_spent_php' => (string) (1000 + $i)];
                $primary[] = ['ts_date' => $day, 'page_label' => $name, 'page_key' => strtolower($name), 'primary_item' => $item,
                    'primary_item_key' => ItemAliasResolver::normalize($item), 'primary_orders' => $perDay, 'total_orders_all' => $perDay, 'primary_mode_cod' => 599];
                if (count($orders) >= 4000) {
                    $insert('macro_output', $orders, 900);
                    $insert('from_jnts', $parcels, 900);
                }
            }
            $insert('macro_output', $orders, 900);
            $insert('from_jnts', $parcels, 900);
            $insert('ads_manager_reports', $ads, 500);
            $insert('daily_page_primary_item', $primary, 500);
            DB::commit();
        }
        DB::table('fee_settings')->insert([
            'setting_key' => 'shipping_fee_per_order', 'setting_value' => 35, 'effective_date' => '2026-01-01',
            'host_scope' => 'likha', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_S_334_6_1_an_open_with_every_day_saved_takes_under_two_seconds_and_reads_nothing_heavy(): void
    {
        ini_set('memory_limit', '4G');
        Storage::fake('local');
        // The cache packs and unpacks every value, as the real stores do (their network time isn't part of this).
        config(['owner_private.files' => true, 'cache.stores.array.serialize' => true]);
        Cache::forgetDriver('array');
        $this->seedBig(60, $this->full() ? 124 : 4);
        $query = self::views()['ceo-30'][1];
        $t = microtime(true);
        config(['owner_private.inline_seconds' => 3600]);   // all of it in one request
        $this->summary('CEO', $query)->assertOk();
        $cold = microtime(true) - $t;
        config(['owner_private.inline_seconds' => 5]);
        $full = self::normal($this->summary('CEO', $query)->assertOk()->json());
        $this->assertCount(60, $full['rows']);

        $report = [sprintf('rows: macro_output %d, from_jnts %d, ads %d; first compute %.2f s', DB::table('macro_output')->count(), DB::table('from_jnts')->count(), DB::table('ads_manager_reports')->count(), $cold)];
        $files = Storage::disk('local')->files('owner-private-days');
        $report[] = sprintf('files: %d, %.1f KB in all; per part: %s', count($files), array_sum(array_map(fn ($f) => Storage::disk('local')->size($f), $files)) / 1024, implode(', ', array_map(
            fn ($p) => $p . ' ' . round(array_sum(array_map(fn ($f) => str_contains($f, "-$p-") ? Storage::disk('local')->size($f) : 0, $files)) / 1024) . ' KB', SummaryDays::PARTS)));

        $measure = function (string $what, ?callable $before, string $state) use ($query, $full, &$report) {
            $times = [];
            for ($i = 0; $i < self::RUNS; $i++) {
                if ($before) $before();
                $res = null;
                $t = microtime(true);
                $heavy = $this->heavy(function () use (&$res, $query) { $res = $this->open($query); });
                $times[] = microtime(true) - $t;
                $this->assertSame([], $heavy, $what);
                $this->assertSame($state, $res->assertOk()->json('update.state'), $what);
                if ($i === 0) $this->assertEquals($full, self::normal($res->json()), $what);
            }
            $this->assertLessThan(2.0, max($times), $what);
            $over = fn (int $s) => count(array_filter($times, fn ($t) => $t > $s));
            $report[] = sprintf('%s: average %.3f s, max %.3f s, %d runs; over 10 s: %d, over 30 s: %d, over 60 s: %d',
                $what, array_sum($times) / count($times), max($times), count($times), $over(10), $over(30), $over(60));
        };
        $measure('saved and fresh, from the cache', null, 'fresh');
        SummaryDays::touchAll(SummaryDays::PARTS);
        $measure('saved and changed, from the cache', null, 'updating');
        $measure('with the cache emptied, from the files', fn () => Cache::flush(), 'updating');

        // The opens that wait, as /owner/private, /item and /item/photo ask: a request reads for inline_seconds (5) at
        // most, plus the run of days it has begun, and the page asks again after 3 s. Here the page is on its own; the
        // background warm, which starts every minute, only makes it faster.
        $wait = function (string $what, array $query, callable $before) use (&$report) {
            $opens = $times = [];
            for ($i = 0; $i < ($this->full() ? 5 : 1); $i++) {
                config(['owner_private.inline_seconds' => 3600]);
                $before();
                config(['owner_private.inline_seconds' => 5]);
                $since = null;
                $mine = [];
                do {
                    $t = microtime(true);
                    $res = $this->open($query + ($since !== null ? ['asked' => $since] : []));
                    $mine[] = microtime(true) - $t;
                    $since ??= $res->json('update.since');
                    if ($res->getStatusCode() === 202) $this->assertNull($res->json('rows'), $what);
                } while ($res->getStatusCode() === 202 && count($mine) < 200);
                $this->assertSame('fresh', $res->assertOk()->json('update.state'), $what);
                $this->assertEquals($this->fullCompute($query), self::normal($res->json()), $what);
                $opens[] = array_sum($mine) + 3 * (count($mine) - 1);
                array_push($times, ...$mine);
            }
            $say = function (array $list) {
                $over = fn (int $s) => count(array_filter($list, fn ($t) => $t > $s));

                return sprintf('average %.1f s, max %.1f s; over 10 s: %d, over 30 s: %d, over 60 s: %d', array_sum($list) / count($list), max($list), $over(10), $over(30), $over(60));
            };
            $report[] = sprintf('%s: numbers after (with the pauses) %s (%d opens); one request: %s (%d requests)', $what, $say($opens), count($opens), $say($times), count($times));
        };
        config(['owner_private.files' => false]);
        $wait('the first open of 30 days, with nothing saved', $query, fn () => Cache::flush());
        // The longest default range of /item: the first day of last month to today.
        $wait('the first open of 62 days, with nothing saved', ['start_date' => '2026-09-29', 'end_date' => self::TODAY], fn () => Cache::flush());
        $names = ['1 x Item 0', '1 x Item 1', '1 x Item 2'];
        $wait('after an alias change, with a new last day', ['start_date' => self::START, 'end_date' => self::TODAY], function () use ($query, $names) {
            Cache::flush();
            DB::table('item_type_mappings')->delete();
            app(DailyPrimaryItemService::class)->recomputeForItemNames($names);
            $this->open($query)->assertOk();
            DB::table('item_type_mappings')->insert(array_map(fn ($n) => ['item_name' => $n, 'item_type' => 'Family', 'created_at' => now(), 'updated_at' => now()], $names));
            app(DailyPrimaryItemService::class)->recomputeForItemNames($names);
        });

        if ($this->full()) fwrite(STDERR, "\n" . implode("\n", $report) . "\n");
    }

    /** The cache calls and the file reads of $fn. Keys that aren't of spec 334 (e.g. other caches of the page) are left out. */
    private function calls(callable $fn): array
    {
        $calls = ['many' => 0, 'get' => 0, 'write' => 0];
        $on = true;
        $count = function (string $kind) use (&$calls, &$on) {
            return function (CacheEvent $e) use ($kind, &$calls, &$on) {
                $key = property_exists($e, 'keys') ? (string) ($e->keys[0] ?? '') : (string) $e->key;
                if ($on && str_starts_with($key, 'owner_private:day')) $calls[$kind]++;
            };
        };
        Event::listen(RetrievingManyKeys::class, $count('many'));
        Event::listen(RetrievingKey::class, $count('get'));
        foreach ([WritingKey::class, WritingManyKeys::class, ForgettingKey::class] as $class) Event::listen($class, $count('write'));
        $reads = DayFiles::$reads;
        $fn();
        $on = false;

        return $calls + ['files' => DayFiles::$reads - $reads];
    }

    public function test_S_334_6_2_an_open_uses_a_fixed_number_of_cache_calls_and_file_reads(): void
    {
        Storage::fake('local');
        config(['owner_private.files' => true]);
        config(['owner_private.inline_seconds' => 600]);
        $query = self::views()['ceo-30'][1];
        $seen = [];
        $this->seedBig(3, 2);
        foreach ([3, 40] as $pages) {
            if ($pages === 40) {
                for ($p = 3; $p < 40; $p++) {
                    foreach (self::days() as $day) {
                        DB::table('macro_output')->insert(['PAGE' => "Extra $p", 'ITEM_NAME' => "1 x Item $p", 'STATUS' => 'Proceed', 'COD' => '599', 'waybill' => "X$p$day", 'ts_date' => $day]);
                    }
                }
                SummaryDays::touchAll(SummaryDays::PARTS);
                SummaryDays::want(self::DEFAULT_LABEL, SummaryDays::need(self::START, self::END));
                $this->warm();
                Cache::forget('owner_private:days:wanted');
            } else {
                $this->summary('CEO', $query)->assertOk();
            }
            Cache::forget('owner_private:days:wanted');
            $open = fn () => $this->open($query)->assertOk();
            $s = ['fresh' => $this->calls($open)];
            SummaryDays::touchAll(SummaryDays::PARTS);
            $s['changed'] = $this->calls($open);
            Cache::flush();
            $s['files'] = $this->calls($open);
            $seen[$pages] = $s;
            SummaryDays::want(self::DEFAULT_LABEL, SummaryDays::need(self::START, self::END));
            $this->warm();
        }

        $this->assertSame($seen[3], $seen[40], 'the same for 3 and for 40 pages');
        // The marks and the entries are one call each. An open that asks reads and writes the list of ranges. For a
        // day that isn't up to date, the first line of its file is read too: the file may be newer (S-334.2.4).
        $this->assertSame(['many' => 2, 'get' => 0, 'write' => 0, 'files' => 0], $seen[3]['fresh']);
        $this->assertSame(['many' => 2, 'get' => 1, 'write' => 1, 'files' => 151], $seen[3]['changed']);
        $this->assertSame(['many' => 2, 'get' => 1, 'write' => 1, 'files' => 151], $seen[3]['files']);
    }
}
