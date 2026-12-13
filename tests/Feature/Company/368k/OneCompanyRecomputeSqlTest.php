<?php

namespace Tests\Feature\Company\S368k;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Models\PageSetting;
use App\Services\DailyPrimaryItemService;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368k: the resolver was taken out of DailyPrimaryItemService. With one company on the server its recompute sends the
 * statements (SQL and bindings) it sent before, writes the same cache keys and the same rows (ties, the previous day's
 * pick inside and outside the run, mode COD, second item; the ties go against the higher price, so only the previous day
 * decides them). The fixture was recorded on 1cf3aba9 (S368K_RECORD_FIXTURE=1),
 * with the company rows switch off and on, time frozen.
 */
class OneCompanyRecomputeSqlTest extends SliceCTestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/one-company-recompute.json';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_368k_one_company_recompute_sends_the_base_sql_and_writes_the_base_rows(): void
    {
        $out = [];
        foreach ([false, true] as $rows) {
            Carbon::setTestNow(Carbon::parse('2026-12-04 12:00:00', 'Asia/Manila'));
            config(['company.default' => 'likha', 'company.rows' => $rows]);
            if ($rows) {
                foreach (['Shop L', 'TELE 1'] as $page) {
                    PageSetting::create(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'likha', 'active' => true]);
                }
            }
            Company::flush();
            Cache::flush();
            $this->assertTrue(Company::single());
            $out[$rows ? 'rows' : 'no_rows'] = $this->measured();
        }

        if (getenv('S368K_RECORD_FIXTURE') === '1') {
            @mkdir(dirname(self::FIXTURE));
            file_put_contents(self::FIXTURE, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $this->markTestSkipped('fixture recorded');
        }
        // Compared as JSON (the fixture keeps 90.0 as 90).
        $this->assertSame(json_decode((string) file_get_contents(self::FIXTURE), true), json_decode(json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), true));
    }

    private function measured(): array
    {
        foreach (['macro_output', 'daily_page_primary_item'] as $t) DB::table($t)->delete();
        // Dec 1: TELE 1 has a tie (A at 100, B at 120) that only the stored Nov 30 pick (Item A, the lower price) decides;
        // Dec 2: the same tie, decided by the run's Dec 1 pick (without the previous day, B's higher price would win both);
        // Dec 3: a clear lead with two prices and a second item. Shop L: one item a day.
        $orders = [
            ['2026-12-01', 'TELE 1', 'Item A', '100'], ['2026-12-01', 'TELE 1', 'Item B', '120'],
            ['2026-12-02', 'TELE 1', 'Item A', '100'], ['2026-12-02', 'TELE 1', 'Item B', '120'],
            ['2026-12-03', 'TELE 1', 'Item A', '100'], ['2026-12-03', 'TELE 1', 'Item A', '110'], ['2026-12-03', 'TELE 1', 'Item A', '110'],
            ['2026-12-03', 'TELE 1', 'Item B', '120'],
            ['2026-12-01', 'Shop L', 'Item L', '90'], ['2026-12-02', 'Shop L', 'Item L', '90'], ['2026-12-03', 'Shop L', 'Item L', '95'],
        ];
        foreach ($orders as $i => [$d, $page, $item, $cod]) {
            $this->macro($page, ['ITEM_NAME' => $item, 'ts_date' => $d, 'COD' => $cod, 'waybill' => 'W' . $i, 'fb_name' => 'Buyer ' . $i]);
        }
        DB::table('daily_page_primary_item')->insert(['ts_date' => '2026-11-30', 'page_label' => 'TELE 1', 'page_key' => 'tele 1',
            'primary_item' => 'Item A', 'primary_item_key' => 'itema', 'primary_orders' => 1, 'total_orders_all' => 1,
            'primary_mode_cod' => 100, 'is_tie' => false, 'computed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        Company::flush();
        Company::single();

        $steps = [
            'range' => fn () => (new DailyPrimaryItemService())->recomputeRange('2026-12-01', '2026-12-03'),
            'dates' => fn () => (new DailyPrimaryItemService())->recomputeDates(['2026-12-02', '2026-12-03']),
            'items' => fn () => (new DailyPrimaryItemService())->recomputeForItemNames(['Item A'], 7),
        ];
        $out = [];
        foreach ($steps as $name => $step) {
            $before = $this->cacheKeys();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $result = null;
            try {
                $result = $step();
            } finally {
                DB::disableQueryLog();
            }
            $log = array_values(array_filter(DB::getQueryLog(), fn ($l) => !preg_match('/pragma_table_xinfo|sqlite_master/', $l['query'])));
            $out[$name] = [
                'sql' => array_map(fn ($l) => [$l['query'], array_map(fn ($b) => is_object($b) ? (string) $b : (is_bool($b) ? (int) $b : $b), $l['bindings'])], $log),
                'cache' => array_values(array_diff($this->cacheKeys(), $before)),
                'result' => $result,
                'table' => DB::table('daily_page_primary_item')->orderBy('ts_date')->orderBy('page_key')
                    ->get(['ts_date', 'page_label', 'page_key', 'primary_item', 'primary_item_key', 'primary_orders', 'total_orders_all',
                        'primary_mode_cod', 'second_item', 'second_orders', 'is_tie'])
                    ->map(fn ($r) => array_map(fn ($v) => is_numeric($v) ? (float) $v : $v, (array) $r))->all(),
            ];
        }

        return $out;
    }

    /** @return list<string> the keys in the array cache now */
    private function cacheKeys(): array
    {
        $store = Cache::store()->getStore();
        $keys = array_keys((new \ReflectionProperty($store, 'storage'))->getValue($store));
        $keys = array_values(array_filter($keys, fn ($k) => !preg_match('/^(laravel_cache_)?(illuminate:|.*throttle)/', $k)));
        sort($keys);

        return $keys;
    }
}
