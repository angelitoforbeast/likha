<?php

namespace Tests\Feature\OwnerPrivate;

use App\Services\OwnerPrivate\SummaryDays;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Spec 326, S-326.1: /owner/private/item-summary keeps the heavy reads per day (orders, ad spend, J&T counts,
 * projected RTS), so a range is assembled from cached days plus today, and a change recomputes only its days. The
 * numbers are compared with the payloads of the code before 326 on the same data (fixtures/326, see
 * SummaryDaysTestCase).
 */
class SummaryDaysTest extends SummaryDaysTestCase
{
    /** The heavy tables of the endpoint. */
    private const HEAVY = ['macro_output', 'from_jnts', 'ads_manager_reports'];

    /** Runs $fn and returns the queries on the heavy tables: [[table, sql, bindings], ...]. */
    private function heavyQueries(callable $fn): array
    {
        $seen = [];
        DB::listen(function ($q) use (&$seen) {
            foreach (self::HEAVY as $t) {
                if (preg_match('/["`\s]' . $t . '["`\s]/', ' ' . $q->sql . ' ')) $seen[] = [$t, $q->sql, $q->bindings];
            }
        });
        $fn();
        $out = $seen;
        $seen = [];   // the listener stays for the app; later queries are not this call's

        return $out;
    }

    /** Every date string among a query's bindings. */
    private static function boundDates(array $queries): array
    {
        $out = [];
        foreach ($queries as [, , $b]) {
            foreach ($b as $v) if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}/', $v)) $out[substr($v, 0, 10)] = true;
        }
        ksort($out);

        return array_keys($out);
    }

    /** The queries read $day only: their dates are $day and at most the day after (the exclusive end of a day range). */
    private function assertReadsOnly(string $day, array $queries, string $msg = ''): void
    {
        $this->assertNotEmpty($queries, $msg);
        $next = Carbon::parse($day)->addDay()->toDateString();
        $dates = self::boundDates($queries);
        $this->assertContains($day, $dates, $msg);
        $this->assertSame([], array_values(array_diff($dates, [$day, $next])), $msg);
    }

    /** The warm, with the page's default range asked for (spec 332: it reads only ranges a page asked for). */
    private function warm(): void
    {
        SummaryDays::want(SummaryDays::label(self::START, self::END, null), SummaryDays::need(self::START, self::END));
        $this->artisan('owner-private:warm')->assertSuccessful();
    }

    public function test_S_326_1_1_a_30_day_range_with_every_past_day_cached_answers_from_cache_and_equals_the_old_full_compute(): void
    {
        $this->seedDataset();
        $this->warm();

        foreach (['ceo-30', 'marketing-30', 'ceo-7', 'ceo-1'] as $name) {
            [$role, $query] = self::views()[$name];
            $res = null;
            $heavy = $this->heavyQueries(function () use (&$res, $role, $query) {
                $res = $this->summary($role, $query + ['async' => 1]);
            });
            $res->assertOk();
            $this->assertSame([], $heavy, "$name: no macro_output / from_jnts / ads_manager_reports query on the request");
            $this->assertSame('hit', $res->json('_cache'), $name);
            $this->assertEquals(self::fixture($name), self::normal($res->json()), "$name equals the old full compute");
        }
    }

    public function test_S_326_1_1_a_cold_range_computes_the_same_numbers_as_the_old_full_compute(): void
    {
        $this->seedDataset();

        foreach (self::views() as $name => [$role, $query]) {
            $this->assertEquals(self::fixture($name), self::normal($this->summary($role, $query)->assertOk()->json()), $name);
        }
    }

    public function test_S_326_1_2_an_import_that_touches_nov_28_recomputes_only_nov_28(): void
    {
        $this->seedDataset();
        $this->warm();
        [$role, $query] = self::views()['ceo-30'];

        $this->changeNov28Orders();
        SummaryDays::ordersChanged([self::END]);   // what the macro and Likha imports do with their touched dates

        // The open shows the saved numbers (spec 334), and the warm reads what changed.
        $this->assertSame([], $this->heavyQueries(fn () => $this->summary($role, $query + ['async' => 1])->assertOk()));
        $heavy = $this->heavyQueries(fn () => $this->warm());
        $res = $this->summary($role, $query + ['async' => 1])->assertOk();
        $this->assertNotEmpty($heavy);
        // The orders and the projection of Nov 28 (macro_output, joined to from_jnts for its status); no ad spend,
        // no J&T counts (page_sender_mappings), no other day.
        $this->assertNotContains('ads_manager_reports', array_column($heavy, 0));
        foreach ($heavy as [, $sql]) $this->assertStringContainsString('macro_output', $sql);
        foreach ($heavy as [, $sql]) $this->assertStringNotContainsString('page_sender_mappings', $sql);
        $this->assertReadsOnly(self::END, $heavy, 'only Nov 28');
        $this->assertEquals(self::fixture('ceo-30-nov28-import'), self::normal($res->json()));

        // The next open reads nothing again.
        $this->assertSame([], $this->heavyQueries(fn () => $this->summary($role, $query + ['async' => 1])->assertOk()));
    }

    public function test_S_326_1_2_every_writer_of_orders_or_ad_spend_names_the_days_it_changed(): void
    {
        $calls = [
            'app/Jobs/ImportMacroFromGoogleSheet.php'      => 'SummaryDays::ordersChanged(array_keys($touchedDates))',
            'app/Jobs/ImportLikhaFromGoogleSheet.php'      => 'SummaryDays::ordersChanged(array_keys($this->touchedDates))',
            'app/Http/Controllers/MacroOutputController.php' => 'SummaryDays::ordersChanged($dates)',
            'app/Services/OrderEncode/LiveOrder.php'       => 'SummaryDays::ordersChanged(',
            'app/Jobs/ProcessAdsManagerReportsUpload.php'  => 'SummaryDays::adsChanged(',
            'app/Services/MetaAds/Sync.php'                => 'SummaryDays::adsChanged($days)',
        ];
        foreach ($calls as $file => $needle) {
            $this->assertStringContainsString($needle, file_get_contents(base_path($file)), $file);
        }
    }

    public function test_S_326_1_2_a_change_nobody_announced_is_read_again_by_the_background_recheck(): void
    {
        $this->seedDataset();
        $this->warm();
        [$role, $query] = self::views()['ceo-30'];

        // A writer that does not touch (e.g. the encoder): the cached day stays as it was ...
        $this->changeNov28Orders();
        $this->assertEquals(self::fixture('ceo-30'), self::normal($this->summary($role, $query + ['async' => 1])->assertOk()->json()));

        // ... until the warm re-reads the recent days older than fresh_minutes.
        Carbon::setTestNow(Carbon::now()->addMinutes((int) config('owner_private.fresh_minutes') + 1));
        $this->warm();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'Asia/Manila'));
        $this->assertEquals(self::fixture('ceo-30-nov28-import'), self::normal($this->summary($role, $query + ['async' => 1])->assertOk()->json()));
    }

    public function test_S_326_1_3_a_cogs_save_recomputes_no_day_and_equals_the_full_compute(): void
    {
        $this->seedDataset();
        $this->warm();
        $this->saveCogs();

        foreach (['ceo-30' => 'ceo-30-cogs-save', 'marketing-30' => 'marketing-30-cogs-save'] as $view => $fixture) {
            [$role, $query] = self::views()[$view];
            $res = null;
            $heavy = $this->heavyQueries(function () use (&$res, $role, $query) {
                $res = $this->summary($role, $query + ['async' => 1]);
            });
            $this->assertSame([], $heavy, 'a COGS value is not a cached input: no day is read again');
            $this->assertEquals(self::fixture($fixture), self::normal($res->assertOk()->json()), $view);
        }
    }

    public function test_S_326_1_3_an_rts_save_recomputes_no_day_and_equals_the_full_compute(): void
    {
        $this->seedDataset();
        $this->warm();
        $this->saveRts();
        [$role, $query] = self::views()['ceo-30'];

        $res = null;
        $heavy = $this->heavyQueries(function () use (&$res, $role, $query) {
            $res = $this->summary($role, $query + ['async' => 1]);
        });
        $this->assertSame([], $heavy, 'an RTS value is not a cached input: no day is read again');
        $this->assertEquals(self::fixture('ceo-30-rts-save'), self::normal($res->assertOk()->json()));
    }

    public function test_S_326_1_4_today_is_recomputed_after_at_most_the_today_ttl_and_matches_the_full_compute(): void
    {
        $this->seedDataset();
        $this->warm();
        [$role, $query] = self::views()['ceo-30-today'];

        $res = null;
        $heavy = $this->heavyQueries(function () use (&$res, $role, $query) {
            $res = $this->summary($role, $query + ['async' => 1]);
        });
        $this->assertEquals(self::fixture('ceo-30-today'), self::normal($res->assertOk()->json()));
        if ($heavy) $this->assertReadsOnly(self::TODAY, $heavy, 'only today may be read on the request');

        // Two more orders today, nobody touches: after the today TTL an open asks for today (it shows the saved
        // numbers first, spec 334), and the warm reads it again.
        $this->addTodayOrders();
        $this->assertLessThanOrEqual(180, (int) config('owner_private.today_seconds'));
        Carbon::setTestNow(Carbon::now()->addMinutes(3));
        $this->assertSame([], $this->heavyQueries(fn () => $this->summary($role, $query + ['async' => 1])->assertOk()));
        $heavy = $this->heavyQueries(fn () => $this->artisan('owner-private:warm')->assertSuccessful());
        $this->assertReadsOnly(self::TODAY, $heavy, 'today is read again after the TTL');
        $res = $this->summary($role, $query + ['async' => 1]);
        $this->assertEquals(self::fixture('ceo-30-today-later'), self::normal($res->assertOk()->json()));
    }
}
