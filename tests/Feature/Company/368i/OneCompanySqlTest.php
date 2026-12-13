<?php

namespace Tests\Feature\Company\S368i;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Models\PageSetting;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368i: with one company on the server every screen 368i changed sends the statements (SQL and bindings) it sent
 * before and writes the same cache keys. The fixture was recorded on f71686dc (live 368h, before 368i;
 * S368I_RECORD_FIXTURE=1), with the company rows switch off and on, time frozen. Steps: /owner/private (page list),
 * data (all pages and one page), the Delivered / RTS% expand, item-summary (waiting and async), the owner-private:warm
 * run, daily data, page range breakdown, breakdown matrix, /summary/overall. The screens that stop on sqlite (MySQL
 * temporary tables) are compared up to where they stop, which is the same place on both.
 */
class OneCompanySqlTest extends SliceCTestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/one-company-sql.json';
    /** The day the fixture was recorded (Manila): the "today" of /owner/private with no dates. */
    private const FIXTURE_DAY = '2026-12-13';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_368i_one_company_every_changed_screen_sends_the_base_sql_and_cache_keys(): void
    {
        $this->mysqlFunctions();
        // As the fixture's process: /summary/overall's column names not yet known (kept per process, then cached).
        (new \ReflectionProperty(\App\Http\Controllers\SummaryOverallController::class, 'columnsByDriver'))->setValue(null, []);
        $out = [];
        foreach ([false, true] as $rows) {
            Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'Asia/Manila'));
            config(['company.default' => 'likha', 'company.rows' => $rows]);
            if ($rows) {
                foreach (['Shop L', 'TELE 1'] as $page) {
                    PageSetting::create(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'likha', 'active' => true]);
                }
            }
            Company::flush();
            Cache::flush();
            $this->assertTrue(Company::single());
            $out[$rows ? 'rows' : 'no_rows'] = $this->measured($rows ? 'r' : 'n');
        }

        if (getenv('S368I_RECORD_FIXTURE') === '1') {
            @mkdir(dirname(self::FIXTURE));
            file_put_contents(self::FIXTURE, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $this->markTestSkipped('fixture recorded');
        }
        $this->assertSame(json_decode((string) file_get_contents(self::FIXTURE), true), $out);
    }

    /** @return array<string, array{sql: array<int, array{0: string, 1: array}>, cache: list<string>}> */
    private function measured(string $run): array
    {
        foreach (['macro_output', 'from_jnts', 'fee_settings', 'ads_manager_reports', 'page_sender_mappings'] as $t) DB::table($t)->delete();
        foreach (['L' => 'Shop L', 'T' => 'TELE 1', 'T2' => 'TELE 1', 'U' => 'Shop L'] as $x => $page) {
            $this->macro($page, ['ITEM_NAME' => 'Item ' . $x, 'ts_date' => '2026-12-01', 'waybill' => 'W' . $x, 'fb_name' => 'Buyer ' . $x,
                'COD' => '100', 'botcake_ad_id' => $x === 'L' ? '120250000000000009' : null]);
            DB::table('from_jnts')->insert(['waybill_number' => 'W' . $x, 'sender' => 'Sender L', 'item_name' => 'Item ' . $x,
                'status' => $x === 'U' ? 'Delivered' : 'Delivering', 'cod' => '100', 'submission_time' => '2026-11-30 12:00:00',
                'receiver' => 'Buyer', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('page_sender_mappings')->insert(['PAGE' => 'Shop L', 'SENDER_NAME' => 'Sender L', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
            DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01',
                'host_scope' => 'likha', 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (['Shop L' => 50, 'TELE 1' => 20] as $page => $spend) {
            DB::table('ads_manager_reports')->insert(['day' => '2026-12-01', 'page_name' => $page, 'amount_spent_php' => $spend,
                'ad_id' => $page === 'Shop L' ? '120250000000000009' : '120250000000000010', 'ad_set_id' => '22', 'campaign_id' => '33', 'campaign_name' => 'C']);
        }
        // A CEO of the server's company with a fixed email (the email is a binding).
        $user = \App\Models\User::create(['name' => 'One CEO ' . $run, 'email' => 'one.i.' . $run . '@example.test', 'password' => 'secret-password']);
        $user->employeeProfile()->update(['role' => 'CEO']);
        $this->actingAs($user->fresh());
        Company::flush();
        Cache::flush();
        // The company rows and page map are read once per process (memo, then cache) by whichever helper asks first; a
        // request has read them before any of these places runs. Read them here, outside the steps (as 368h's test).
        Company::single();
        // The /owner/private cache version is time() when unset: fixed here, so the keys that carry it compare.
        Cache::forever('owner_private:cache_version', '1700000000');
        // The async item-summary computes nothing inline: its range is left to the warm, so the warm's reads are measured.
        config(['owner_private.inline_seconds' => 0]);

        $day =['start_date' => '2026-12-01', 'end_date' => '2026-12-01'];
        $steps = [
            'owner_index' => fn () => $this->get('/owner/private'),
            'owner_data' => fn () => $this->getJson('/owner/private/data?' . http_build_query($day + ['page_name' => 'all', 'refresh' => 1])),
            'owner_data_page' => fn () => $this->getJson('/owner/private/data?' . http_build_query($day + ['page_name' => 'Shop L', 'refresh' => 1])),
            'owner_ad_delivery' => fn () => $this->postJson('/owner/private/ad-delivery', $day + ['pages' => ['Shop L', 'TELE 1']]),
            'owner_item_summary' => fn () => $this->getJson('/owner/private/item-summary?' . http_build_query($day)),
            'owner_item_summary_async' => fn () => $this->getJson('/owner/private/item-summary?' . http_build_query(['start_date' => '2026-11-29', 'end_date' => '2026-11-30', 'async' => 1])),
            'owner_warm' => fn () => Artisan::call('owner-private:warm'),
            'owner_daily' => fn () => $this->getJson('/owner/private/daily/data?' . http_build_query($day)),
            'owner_range' => fn () => $this->getJson('/owner/private/page-range-breakdown?' . http_build_query($day + ['page_key' => 'shop l'])),
            'owner_breakdown' => fn () => $this->get('/owner/private/breakdown?' . http_build_query($day)),
            'summary_overall' => fn () => $this->getJson('/summary/overall/data?' . http_build_query($day + ['page_name' => 'all'])),
        ];
        $out = [];
        foreach ($steps as $name => $step) {
            $before = $this->cacheKeys();
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $step();
            } catch (\Throwable) {
            } finally {
                DB::disableQueryLog();
            }
            // Schema reads (hasColumn, hasTable) are left out: some classes keep them per process, so they depend on the tests run
            // before this one, not on the code.
            $log = array_values(array_filter(DB::getQueryLog(), fn ($l) => !preg_match('/pragma_table_xinfo|sqlite_master/', $l['query'])));
            // /owner/private with no dates rates its fees as of today, read with PHP's own clock (new \DateTime('now')),
            // which Carbon::setTestNow can't pin. Its fee_settings date is pinned here to the fixture's day (2026-12-13,
            // Manila), so the test passes on any day; app code is unchanged.
            if ($name === 'owner_index') {
                $today = (new \DateTime('now', new \DateTimeZone('Asia/Manila')))->format('Y-m-d');
                foreach ($log as $i => $l) {
                    if (str_contains($l['query'], '"fee_settings"')) $log[$i]['bindings'] = array_map(fn ($b) => $b === $today ? self::FIXTURE_DAY : $b, $l['bindings']);
                }
            }
            $out[$name] = [
                'sql' => array_map(fn ($l) => [$l['query'], array_map(fn ($b) => is_object($b) ? (string) $b : $b, $l['bindings'])], $log),
                'cache' => array_values(array_diff($this->cacheKeys(), $before)),
            ];
        }

        return $out;
    }

    /** @return list<string> the keys in the array cache now (the values hold random tokens and times: not compared) */
    private function cacheKeys(): array
    {
        $store = Cache::store()->getStore();
        $keys = array_keys((new \ReflectionProperty($store, 'storage'))->getValue($store));
        // Framework keys (locks, throttles) are not the screens'.
        $keys = array_values(array_filter($keys, fn ($k) => !preg_match('/^(laravel_cache_)?(illuminate:|.*throttle)/', $k)));
        sort($keys);

        return $keys;
    }
}
