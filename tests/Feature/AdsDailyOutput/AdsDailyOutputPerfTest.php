<?php

namespace Tests\Feature\AdsDailyOutput;

use App\Http\Middleware\AllowedIpMiddleware;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Item\ReturnedQueryPerfTest;
use Tests\TestCase;

/**
 * Spec 351 S-351.6: the /ads_manager/daily-output timings on MySQL with made-up data at live-like size: 66 pages,
 * ~600 running ads a day, 60 days of reports (plus 60 older days of other ads), ~200k macro_output rows.
 * NOT part of the normal suite: skipped unless PERF_351=1 and every PERF_DB_* names a throwaway MySQL (same rules as
 * ReturnedQueryPerfTest: no defaults, never the app's own database). It drops and refills its tables there.
 * The file doesn't depend on spec 351's code, so the same file times the base and the head.
 *
 * PERF_351_RUNS: counted runs (default 3) after one uncounted run. PERF_351_KEEP=1 reuses the seeded rows.
 * PERF_351_OUT: a file for the JSON results.
 */
class AdsDailyOutputPerfTest extends TestCase
{
    private const ENV = ['PERF_DB_HOST', 'PERF_DB_PORT', 'PERF_DB_USER', 'PERF_DB_PASSWORD', 'PERF_DB_DATABASE'];

    private const D = '2026-12-01';

    private const ADS = 1500;

    private const MACRO_ROWS = 200000;

    private const CREATED_MIGRATION = 'database/migrations/2026_12_04_352000_add_ad_created_day_to_ad_catalog.php';

    private function usePerfDatabase(): void
    {
        if (getenv('PERF_351') !== '1') {
            $this->markTestSkipped('perf only: set PERF_351=1 and every PERF_DB_*');
        }
        $env = [];
        foreach (self::ENV as $name) {
            $env[$name] = getenv($name);
        }
        $target = ReturnedQueryPerfTest::perfTarget($env, (array) config('database.connections'));
        if (is_string($target)) {
            $this->fail("Refusing the perf run: $target.");
        }
        config(['database.connections.perf' => $target + [
            'driver' => 'mysql', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true, 'engine' => null,
        ]]);
        DB::setDefaultConnection('perf');
        DB::connection('perf')->disableQueryLog();
        $this->withoutMiddleware(AllowedIpMiddleware::class);
        Carbon::setTestNow('2026-12-01 19:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The ad's campaign, ad set and page: ad set = ad % 450, campaign = ad set % 250, page = campaign % 66. */
    private static function parents(string $prefix, int $a): array
    {
        $s = $a % 450;
        $c = $s % 250;
        $p = $c % 66;

        return ['page' => 'Perf Page '.$p, 'campaign_id' => $prefix.'c'.$c, 'campaign_name' => 'Perf Page '.$p.' | SALES VID | 1000 | ITEM'.($c % 5).' | FB',
            'ad_set_id' => $prefix.'s'.$s, 'ad_set_name' => 'Set '.$prefix.$s];
    }

    private function seedVolume(): void
    {
        if (getenv('PERF_351_KEEP') === '1' && Schema::hasTable('macro_output') && DB::table('macro_output')->count() === self::MACRO_ROWS) {
            return;
        }
        foreach (['ads_manager_reports', 'ad_catalog', 'macro_output', 'page_item_settings', 'daily_page_primary_item', 'page_settings', 'users', 'employee_profiles', 'tasks', 'nav_link_role_visibility', 'nav_links', 'migrations'] as $t) {
            DB::statement("DROP TABLE IF EXISTS $t");
        }
        DB::statement('CREATE TABLE users (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255), email VARCHAR(255) UNIQUE,
            email_verified_at TIMESTAMP NULL, password VARCHAR(255), remember_token VARCHAR(100) NULL, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL)');
        DB::statement('CREATE TABLE employee_profiles (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED, name VARCHAR(255) NULL,
            employee_code VARCHAR(255) NULL, role VARCHAR(255) NULL, status VARCHAR(255) NULL, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL)');
        DB::statement('CREATE TABLE tasks (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED, status VARCHAR(255) NULL, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL)');
        // The columns the page reads and the live indexes (2025_11_07_171101, 2026_05_11_120000).
        DB::statement('CREATE TABLE ads_manager_reports (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, day DATE NULL, page_name VARCHAR(255) NOT NULL,
            campaign_name VARCHAR(255) NULL, ad_set_id VARCHAR(255) NULL, ad_set_name VARCHAR(255) NULL, campaign_id VARCHAR(255) NULL, ad_id VARCHAR(255) NOT NULL DEFAULT \'\',
            headline VARCHAR(255) NULL, ad_set_budget DECIMAL(12,2) NULL, ad_set_budget_type VARCHAR(255) NULL, results BIGINT NULL, amount_spent_php DECIMAL(12,2) NULL,
            messaging_conversations_started BIGINT NULL, purchases BIGINT NULL, impressions BIGINT NULL, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL,
            UNIQUE KEY ads_report_day_campaign_adset_ad_unique (day, campaign_id, ad_set_id, ad_id), KEY ads_report_adid_idx (ad_id),
            KEY ads_report_lookup_idx (campaign_id, ad_set_id, day), KEY ads_report_page_day_idx (page_name, day), KEY ads_report_page_idx (page_name))
            ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        DB::statement('CREATE TABLE page_item_settings (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, page_name VARCHAR(255), item_name VARCHAR(255), rts_pct DECIMAL(5,2) NULL,
            promo VARCHAR(255) NOT NULL DEFAULT \'NONE\', effective_date DATE, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL, KEY pis_idx (page_name, item_name, effective_date))');
        // macro_output with the columns the page and the encoders' rows have here, and its live indexes.
        DB::statement('CREATE TABLE macro_output (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, `TIMESTAMP` VARCHAR(255) NULL, `FULL NAME` VARCHAR(255) NULL,
            `PROVINCE` VARCHAR(255) NULL, `ITEM_NAME` VARCHAR(255) NULL, `COD` VARCHAR(255) NULL, `PAGE` VARCHAR(255) NULL, `STATUS` VARCHAR(255) NULL,
            waybill VARCHAR(100) NULL, ts_date DATE NULL, botcake_psid VARCHAR(64) NULL, botcake_ad_id VARCHAR(64) NULL,
            KEY macro_output_ts_date_index (ts_date), KEY macro_output_botcake_ad_id_idx (botcake_ad_id), KEY macro_output_waybill_index (waybill))
            ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_05_22_140000_create_ad_catalog_table.php',
            'database/migrations/2026_04_24_000009_create_daily_page_primary_item_table.php',
            'database/migrations/2026_10_17_100000_create_page_settings_table.php',
            'database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php',
            'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
            'database/migrations/2026_05_18_140000_create_nav_links_and_visibility_tables.php',
            'database/migrations/2026_11_25_100000_add_ads_daily_output_nav_link.php',
        ], '--force' => true]);
        // Spec 352 (when its migration is there): the ads' creation days. Seed with the head; the base reads the same
        // rows (PERF_351_KEEP=1) and ignores the column.
        $made = self::CREATED_MIGRATION;
        if (file_exists(base_path($made))) {
            Artisan::call('migrate', ['--path' => [$made], '--force' => true]);
        }
        $created = Schema::hasColumn('ad_catalog', 'ad_created_day');

        $insert = function (string $table, array &$rows, bool $force = false) {
            if ($rows && ($force || count($rows) >= 1000)) {
                DB::table($table)->insert($rows);
                $rows = [];
            }
        };

        // Reports: 60 days (10-03..12-01) of 1,500 ads, each starting on any of the 60 days with a run of 10..49 days, a budget step every 7 days (on a different day per ad), ~5% paused days, 2 zero days
        // after its run; ~600 run on a day. Plus 60 older days (08-04..10-02) of 1,500 other ads.
        $rows = [];
        $catalog = [];
        foreach (['' => '2026-10-03', 'old' => '2026-08-04'] as $prefix => $start) {
            for ($a = 0; $a < self::ADS; $a++) {
                $p = self::parents($prefix, $a);
                $first = ($a * 7) % 60; // ~25 ads start on each day, D included (New)
                $len = 10 + ($a * 13) % 40;
                $catalog[] = ['ad_id' => $prefix.'ad'.$a, 'first_started' => Carbon::parse($start)->addDays($first)->toDateString(), 'page_name' => $p['page'],
                    'campaign_id' => $p['campaign_id'], 'campaign_name' => $p['campaign_name'], 'ad_set_id' => $p['ad_set_id'], 'ad_set_name' => $p['ad_set_name'],
                    'ad_name' => 'Ad '.$a, 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00']
                    // Spec 352: created 0-3 days before the first report day; 1 in 10 not backfilled (null).
                    + ($created ? ['ad_created_day' => $a % 10 === 0 ? null : Carbon::parse($start)->addDays($first - $a % 4)->toDateString()] : []);
                for ($k = $first; $k < min(60, $first + $len + 2); $k++) {
                    $day = Carbon::parse($start)->addDays($k)->toDateString();
                    $running = $k < $first + $len && (($a * 31 + $k * 17) % 20) !== 0;
                    $rows[] = ['day' => $day, 'page_name' => $p['page'], 'campaign_id' => $p['campaign_id'], 'campaign_name' => $p['campaign_name'],
                        'ad_set_id' => $p['ad_set_id'], 'ad_set_name' => $p['ad_set_name'], 'ad_id' => $prefix.'ad'.$a,
                        'ad_set_budget' => 500 + (($a + intdiv($k + $a % 7, 7)) % 3) * 100, 'ad_set_budget_type' => 'daily', 'results' => 0,
                        'amount_spent_php' => $running ? 80 + ($a * 7 + $k) % 400 : 0, 'messaging_conversations_started' => $running ? ($a + $k) % 30 : 0,
                        'purchases' => $running ? ($a + $k) % 4 : 0, 'impressions' => $running ? 1000 : 0,
                        'created_at' => $day.' 18:46:00', 'updated_at' => $day.' 18:46:00'];
                    $insert('ads_manager_reports', $rows);
                }
                $insert('ad_catalog', $catalog);
            }
        }
        $insert('ads_manager_reports', $rows, true);
        $insert('ad_catalog', $catalog, true);
        // Spec 352: 5 ads a day created but never reported (the sync's created-ads rows), in the same ad sets.
        if ($created) {
            for ($i = 0; $i < 300; $i++) {
                $p = self::parents('', $i * 11);
                $catalog[] = ['ad_id' => 'made'.$i, 'first_started' => null, 'ad_created_day' => Carbon::parse('2026-10-03')->addDays(intdiv($i, 5))->toDateString(),
                    'page_name' => $p['page'], 'campaign_id' => $p['campaign_id'], 'campaign_name' => $p['campaign_name'], 'ad_set_id' => $p['ad_set_id'],
                    'ad_set_name' => $p['ad_set_name'], 'ad_name' => 'Made '.$i, 'account_id' => '111', 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00'];
                $insert('ad_catalog', $catalog);
            }
            $insert('ad_catalog', $catalog, true);
        }

        // macro_output: 200k orders over 120 days (08-04..12-01); from 10-17, 70% carry the ad id of an ad of the period.
        $orders = [];
        $days = 120;
        for ($i = 0; $i < self::MACRO_ROWS; $i++) {
            $k = intdiv($i * $days, self::MACRO_ROWS);
            $day = Carbon::parse('2026-08-04')->addDays($k);
            $ad = null;
            if ($day->toDateString() >= '2026-10-17' && $i % 10 < 7) {
                $ad = 'ad'.(($i * 37) % self::ADS);
            } elseif ($i % 10 === 7) {
                $ad = '';
            }
            $orders[] = ['TIMESTAMP' => '10:15 '.$day->format('d-m-Y'), 'FULL NAME' => 'Customer '.$i, 'PROVINCE' => 'Province '.($i % 80),
                'ITEM_NAME' => '1 x ITEM'.($i % 5), 'COD' => '599', 'PAGE' => 'Perf Page '.($i % 66), 'STATUS' => ['SHIPPED', 'RETURNED', 'HOLD', 'CANCELLED'][$i % 4],
                'waybill' => 'WB'.str_pad((string) $i, 9, '0', STR_PAD_LEFT), 'ts_date' => $day->toDateString(), 'botcake_psid' => null, 'botcake_ad_id' => $ad];
            $insert('macro_output', $orders);
        }
        $insert('macro_output', $orders, true);

        // Items, promos, main items and pictures, as the 266/268 perf test.
        $items = [];
        for ($p = 0; $p < 66; $p++) {
            for ($i = 0; $i < 5; $i++) {
                $items[] = ['page_name' => 'Perf Page '.$p, 'item_name' => '1 x ITEM'.$i, 'promo' => 'PROMO '.$i, 'rts_pct' => 20, 'effective_date' => '2026-09-01'];
            }
            DB::table('page_settings')->insert(['page_name' => 'Perf Page '.$p, 'provider' => 'chatbot', 'key' => 'picture', 'value' => 'https://example.test/i/'.$p.'.jpg',
                'is_secret' => false, 'active' => true, 'created_at' => '2026-09-01 10:00:00', 'updated_at' => '2026-09-01 10:00:00']);
        }
        DB::table('page_item_settings')->insert($items);
        $primary = [];
        for ($k = 0; $k < 30; $k++) {
            for ($p = 0; $p < 66; $p++) {
                $primary[] = ['ts_date' => Carbon::parse('2026-11-02')->addDays($k)->toDateString(), 'page_label' => 'Perf Page '.$p, 'page_key' => 'perf page '.$p,
                    'primary_item' => '1 x ITEM'.($p % 5), 'primary_item_key' => 'item'.($p % 5), 'primary_orders' => 10, 'total_orders_all' => 12];
                $insert('daily_page_primary_item', $primary);
            }
        }
        $insert('daily_page_primary_item', $primary, true);
        DB::statement('ANALYZE TABLE ads_manager_reports, ad_catalog, macro_output');
    }

    public function test_the_page_at_live_like_size(): void
    {
        $this->usePerfDatabase();
        $t = microtime(true);
        $this->seedVolume();
        fwrite(STDERR, sprintf("seeded/checked in %.1f s\n", microtime(true) - $t));

        $user = User::firstOrCreate(['email' => 'perf351@example.test'], ['name' => 'Perf User', 'password' => 'secret-password']);
        DB::table('employee_profiles')->updateOrInsert(['user_id' => $user->id], ['role' => 'CEO']);
        $user = $user->fresh();

        $size = [
            'reports' => DB::table('ads_manager_reports')->count(),
            'running_on_d' => DB::table('ads_manager_reports')->where('day', self::D)->where('amount_spent_php', '>', 0)->count(),
            'pages' => DB::table('ads_manager_reports')->distinct()->count('page_name'),
            'macro_output' => DB::table('macro_output')->count(),
            'orders_with_ad' => DB::table('macro_output')->whereNotNull('botcake_ad_id')->where('botcake_ad_id', '<>', '')->count(),
        ];

        $queries = null;
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) use (&$queries) {
            if ($queries !== null) {
                $queries[] = ['sql' => $q->sql, 'bindings' => $q->bindings, 'ms' => $q->time];
            }
        });

        $runs = max(3, (int) (getenv('PERF_351_RUNS') ?: 3));
        $times = [];
        $db = [];
        $last = [];
        for ($i = 0; $i <= $runs; $i++) {
            $queries = [];
            $start = hrtime(true);
            $response = $this->actingAs($user)->get('/ads_manager/daily-output?day='.self::D);
            $ms = (hrtime(true) - $start) / 1e6;
            $response->assertOk();
            if ($i > 0) { // run 0 is the uncounted warm-up (view compile, first connection)
                $times[] = $ms;
                $db[] = array_sum(array_column($queries, 'ms'));
            }
            $last = $queries;
        }
        $queries = null;

        $lists = $response->viewData('lists');
        $rows = 0;
        foreach ($lists as $pages) {
            foreach ($pages as $campaigns) {
                foreach ($campaigns as $c) {
                    $rows += count($c['rows']);
                }
            }
        }

        // The spec 351 queries (head only): their time and their MySQL plan.
        $new = [];
        foreach ($last as $q) {
            if (str_contains($q['sql'], 'from `macro_output`') || str_contains($q['sql'], 'where `ad_set_id` in (')
                || (str_contains($q['sql'], 'from `ads_manager_reports`') && str_contains($q['sql'], '`ad_id` in ('))) {
                $plan = array_map(fn ($r) => array_intersect_key((array) $r, array_flip(['table', 'type', 'key', 'rows', 'Extra'])), DB::select('EXPLAIN '.$q['sql'], $q['bindings']));
                $new[] = ['sql' => substr(preg_replace('/\(\?(, \?)*\)/', '(?…)', preg_replace('/\s+/', ' ', $q['sql'])), 0, 160), 'ms' => $q['ms'], 'in_list' => count($q['bindings']), 'plan' => $plan];
            }
        }

        $result = [
            'size' => $size, 'tiles' => $response->viewData('tiles'), 'list_rows' => $rows,
            'runs' => $runs, 'page_ms' => $times, 'page_avg' => array_sum($times) / count($times), 'page_max' => max($times),
            'db_ms' => $db, 'db_avg' => array_sum($db) / count($db), 'db_max' => max($db),
            'queries' => count($last), 'new_queries' => $new,
        ];
        fwrite(STDERR, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        if ($out = getenv('PERF_351_OUT')) {
            file_put_contents($out, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        }
        $this->assertGreaterThan(400, $size['running_on_d']);
    }
}
