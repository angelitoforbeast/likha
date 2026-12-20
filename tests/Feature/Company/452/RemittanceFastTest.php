<?php

namespace Tests\Feature\Company\S452;

use App\Http\Controllers\JntRemittanceController;
use App\Support\IndexHint;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Company\S452\Base\BaseJntRemittanceController;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';
require_once __DIR__ . '/base/BaseJntRemittanceController.php';

/**
 * Spec 452: /jnt/remittance reads each company's rows of the range from a company-first index (database/migrations/
 * later/2026_12_21_452000), with the same rows and totals as before (fe4be764's controller, copied in base/).
 * In these tests the server's default company is likha (NULL and '' rows are its own) and incepxion is the other one.
 */
class RemittanceFastTest extends JntCompanyTestCase
{
    private const MIGRATION = '2026_12_21_452000_add_remittance_indexes_to_from_jnts';

    protected function setUp(): void
    {
        parent::setUp();
        IndexHint::flush();
    }

    private function migration(): object
    {
        return require database_path('migrations/later/' . self::MIGRATION . '.php');
    }

    private function fees(string $co, string $from, float $cod, float $vat, float $ship): void
    {
        foreach (['cod_fee_rate' => $cod, 'cod_fee_vat_rate' => $vat, 'shipping_fee_per_order' => $ship] as $key => $value) {
            DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => $from,
                'host_scope' => $co, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function row(?string $host, string $status, ?string $cod, ?string $signed, ?string $submitted, ?float $ship): void
    {
        static $n = 0;
        $n++;
        DB::table('from_jnts')->insert(['waybill_number' => 'R452-' . $n, 'sender' => 'Sender', 'item_name' => 'Item',
            'status' => $status, 'cod' => $cod, 'signingtime' => $signed, 'submission_time' => $submitted,
            'total_shipping_cost' => $ship, 'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Both companies' rows: NULL, '' and the default's own token (all the default company's), the other company's rows
     * in the range, rows on the range edges (00:00:00 of the first day, 00:00:00 of the day after the last), COD with
     * commas, blanks and NULL, shipping fees on and off the day's rate, and a row today.
     */
    private function fixtures(): void
    {
        $this->twoCompanies();
        $this->fees('likha', '2026-01-01', 0.02, 0.12, 36);
        $this->fees('likha', '2026-12-10', 0.025, 0.12, 37);       // mid-range change
        $this->fees('incepxion', '2026-01-01', 0.03, 0.12, 40);
        $this->fees('incepxion', '2026-12-05', 0.03, 0.10, 38);   // mid-range change
        $today = Carbon::now('Asia/Manila')->format('Y-m-d') . ' 09:00:00';
        foreach ([null, '', 'likha', 'incepxion'] as $i => $host) {
            $k = $i + 1;
            $this->row($host, 'Delivered', '1,250.50', '2026-12-01 00:00:00', '2026-11-28 10:00:00', 36);
            $this->row($host, 'delivered', '', '2026-12-09 23:59:59', '2026-12-01 00:00:00', 37);
            $this->row($host, 'Delivered', null, '2026-12-10 08:00:00', '2026-12-10 07:00:00', null);
            $this->row($host, 'Delivered', (string) (100 * $k), '2026-12-20 23:59:59', '2026-12-20 23:59:59', 40);
            $this->row($host, 'Delivered', '9,999', '2026-12-21 00:00:00', '2026-12-21 00:00:00', 36);      // the day after
            $this->row($host, 'Delivered', '7', '2026-11-30 23:59:59', '2026-11-30 23:59:59', 36);          // the day before
            $this->row($host, 'Undelivered', '55', '2026-12-05 10:00:00', '2026-12-05 09:00:00', 38.5);
            $this->row($host, 'Returned', '66', '2026-12-06 10:00:00', '2026-12-04 09:00:00', 36);
            $this->row($host, 'In Transit', '77', null, '2026-12-15 12:00:00', 37 + $k);
            $this->row($host, 'Delivered', '12.5', $today, $today, 36);
        }
    }

    /** @return array{rows: mixed, totals: mixed, rates: mixed, start: mixed, end: mixed} the page's view data */
    private function page(string $query): array
    {
        $view = $this->get('/jnt/remittance?' . $query)->assertOk()->original;

        return array_intersect_key($view->getData(), array_flip(['rows', 'totals', 'rates', 'start', 'end']));
    }

    /** The same request answered by fe4be764's controller. */
    private function base(string $query): array
    {
        parse_str($query, $params);
        $view = app(BaseJntRemittanceController::class)->index(Request::create('/jnt/remittance', 'GET', $params));

        return array_intersect_key($view->getData(), array_flip(['rows', 'totals', 'rates', 'start', 'end']));
    }

    /** @return list<string> the range queries of the page */
    private function queries(): array
    {
        $today = Carbon::now('Asia/Manila')->format('Y-m-d');

        return ['start_date=2026-12-01&end_date=2026-12-20', 'start_date=2026-12-10&end_date=2026-12-10',
            'start_date=2026-12-21&end_date=', 'start_date=2026-10-01&end_date=2026-10-02',
            'start_date=2026-12-15&end_date=' . $today, 'start_date=' . $today, ''];
    }

    // ---- S-452.1 / S-452.2 / S-452.6: the same rows and totals ------------------------------------------------------------

    public function test_S_452_1_each_company_gets_todays_rows_and_totals_with_and_without_the_index(): void
    {
        $this->fixtures();
        foreach (['without the index', 'with the index'] as $pass) {
            if ($pass === 'with the index') $this->migration()->up();
            foreach (['likha', 'incepxion'] as $co) {
                $this->signIn($co);
                foreach ($this->queries() as $q) {
                    $this->assertEquals($this->base($q), $this->page($q), "$co, $pass, ?$q");
                }
            }
        }
    }

    public function test_S_452_1_the_other_company_never_counts_and_null_or_blank_rows_count_for_the_default_only(): void
    {
        $this->fixtures();
        $this->migration()->up();

        $this->signIn('likha');   // default: NULL, '' and 'likha' rows
        $l = $this->page('start_date=2026-12-01&end_date=2026-12-20')['totals'];
        $this->assertSame([12, 3 * 1250.5 + 100 + 200 + 300], [$l['delivered'], $l['cod_sum']]);
        $this->assertSame(3 * 6, $l['picked']);   // per host value: 12-01, 12-04, 12-05, 12-10, 12-15, 12-20

        $this->signIn('incepxion');
        $i = $this->page('start_date=2026-12-01&end_date=2026-12-20')['totals'];
        $this->assertSame([4, 1250.5 + 400, 6], [$i['delivered'], $i['cod_sum'], $i['picked']]);
    }

    public function test_S_452_1_missing_fee_settings_still_stop_with_422(): void
    {
        $this->twoCompanies();
        $this->fees('likha', '2026-12-05', 0.02, 0.12, 36);
        $this->migration()->up();
        $this->signIn('likha');

        $this->get('/jnt/remittance?start_date=2026-12-04&end_date=2026-12-05')->assertStatus(422)
            ->assertSee('Missing fee_settings', false);
        $this->get('/jnt/remittance?start_date=2026-12-05&end_date=2026-12-05')->assertOk();
    }

    public function test_S_452_1_sf_anomalies_use_each_days_own_rate(): void
    {
        $this->fixtures();
        $this->migration()->up();
        $this->signIn('likha');

        $rows = collect($this->page('start_date=2026-12-01&end_date=2026-12-20')['rows'])->keyBy('date');
        // 12-01: rate 36, the fee-37 pickups are anomalies; 12-10: rate 37, the NULL fees (0) are.
        $this->assertSame([['sf_value' => 37.0, 'count' => 3, 'expected' => 36.0]], $rows['2026-12-01']['sf_anomalies']);
        $this->assertSame([['sf_value' => 0.0, 'count' => 3, 'expected' => 37.0]], $rows['2026-12-10']['sf_anomalies']);
    }

    // ---- S-452.1 / S-452.2: each read is a range of the company's index entries -----------------------------------------

    public function test_S_452_2_each_read_is_a_covering_range_of_the_company_index_for_both_companies(): void
    {
        $this->fixtures();
        $this->migration()->up();
        $want = ['signingtime' => JntRemittanceController::SIGNED_INDEX, 'submission_time' => JntRemittanceController::PICKED_INDEX];
        foreach (['likha', 'incepxion'] as $co) {
            $this->signIn($co);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get('/jnt/remittance?start_date=2026-12-01&end_date=2026-12-20')->assertOk();
            $reads = array_values(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'from "from_jnts"')));
            DB::disableQueryLog();
            $this->assertCount(3, $reads, $co);
            foreach ($reads as $q) {
                $index = str_contains($q['query'], 'signingtime') ? $want['signingtime'] : $want['submission_time'];
                $plan = implode(' | ', array_map(fn ($r) => $r->detail, DB::select('EXPLAIN QUERY PLAN ' . $q['query'], $q['bindings'])));
                // Every branch of the company's scope reads the covering index by company and date; no row lookups.
                preg_match_all('/SEARCH from_jnts USING (COVERING )?INDEX (\w+) \(([^)]*)\)/', $plan, $m, PREG_SET_ORDER);
                $this->assertNotEmpty($m, "$co: $plan");
                foreach ($m as [, $covering, $name, $cond]) {
                    $this->assertSame(['COVERING ', $index], [$covering, $name], "$co: $plan");
                    $this->assertMatchesRegularExpression('/^host_scope(=\?| IS NULL)? ?(AND|$)/', $cond . ' ', "$co: $plan");
                    $this->assertStringContainsString('>?', $cond, "$co: the date range is part of the index search: $plan");
                }
            }
        }
    }

    public function test_S_452_6_the_index_is_named_only_on_mysql_when_it_is_there_and_with_two_companies(): void
    {
        $this->fixtures();
        $this->migration()->up();
        $this->signIn('incepxion');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/jnt/remittance?start_date=2026-12-01&end_date=2026-12-20')->assertOk();
        $reads = array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'from "from_jnts"'));
        DB::disableQueryLog();
        // sqlite: no hint (IndexHint answers false off MySQL), so the statement is the one the page sent before.
        foreach ($reads as $q) $this->assertStringNotContainsStringIgnoringCase('index', $q['query']);
        $this->assertFalse(IndexHint::exists('from_jnts', JntRemittanceController::SIGNED_INDEX));
    }

    // ---- the later/ migration -------------------------------------------------------------------------------------------

    public function test_S_452_6_the_migration_is_later_online_rerunnable_and_its_down_drops_both_indexes(): void
    {
        $this->assertArrayNotHasKey(self::MIGRATION, app('migrator')->getMigrationFiles([database_path('migrations')]), 'a plain migrate does not run it');
        $m = $this->migration();
        $has = fn (string $name) => collect(Schema::getIndexes('from_jnts'))->firstWhere('name', $name);
        $this->row(null, 'Delivered', '10', '2026-12-01 10:00:00', '2026-12-01 09:00:00', 36);
        $rows = DB::table('from_jnts')->count();

        $this->assertNull($has(JntRemittanceController::SIGNED_INDEX));
        $m->up();
        $this->assertSame(['host_scope', 'signingtime', 'status', 'cod', 'total_shipping_cost'], $has(JntRemittanceController::SIGNED_INDEX)['columns']);
        $this->assertSame(['host_scope', 'submission_time', 'total_shipping_cost'], $has(JntRemittanceController::PICKED_INDEX)['columns']);
        $this->assertSame($rows, DB::table('from_jnts')->count());
        $m->up(); // rerun: nothing new
        $this->assertCount(2, array_filter(Schema::getIndexes('from_jnts'), fn ($i) => str_starts_with($i['name'], 'idx_from_jnts_remit_')));
        $m->down();
        $this->assertNull($has(JntRemittanceController::SIGNED_INDEX));
        $this->assertNull($has(JntRemittanceController::PICKED_INDEX));
        $m->down(); // nothing to drop
        $m->up();
        $this->assertNotNull($has(JntRemittanceController::PICKED_INDEX));

        foreach (array_keys($m::INDEXES) as $name) {
            $this->assertStringStartsWith('CREATE INDEX `' . $name . '` ON `from_jnts` (`host_scope`, ', $m->createSql($name));
            $this->assertStringEndsWith(') ALGORITHM=INPLACE LOCK=NONE', $m->createSql($name));
        }
        $this->assertStringContainsString('(`host_scope`, `signingtime`, `status`, `cod`, `total_shipping_cost`)', $m->createSql(JntRemittanceController::SIGNED_INDEX));
        $this->assertSame(['idx_from_jnts_remit_signed', 'idx_from_jnts_remit_picked'], [JntRemittanceController::SIGNED_INDEX, JntRemittanceController::PICKED_INDEX]);
    }

    public function test_S_452_6_the_migration_does_nothing_when_the_table_or_a_column_is_missing(): void
    {
        $m = $this->migration();
        Schema::table('from_jnts', fn ($t) => $t->dropColumn('host_scope'));
        $m->up();
        $this->assertNull(collect(Schema::getIndexes('from_jnts'))->firstWhere('name', JntRemittanceController::SIGNED_INDEX));
        Schema::drop('from_jnts');
        $m->up();
        $m->down();
        $this->assertFalse(Schema::hasTable('from_jnts'));
    }

    public function test_S_452_6_the_key_size_check_counts_the_production_types_and_stops_with_the_reason(): void
    {
        $m = $this->migration();
        $col = fn (string $type, ?int $bytes = null, ?int $fsp = 0, ?int $p = null, ?int $s = null) => (object) ['type' => $type, 'bytes' => $bytes, 'fsp' => $fsp, 'precision' => $p, 'scale' => $s];
        $prod = ['host_scope' => $col('varchar', 80), 'signingtime' => $col('datetime'), 'submission_time' => $col('datetime'),
            'status' => $col('varchar', 1020), 'cod' => $col('varchar', 1020), 'total_shipping_cost' => $col('decimal', null, null, 10, 2)];

        $this->assertSame(80 + 5 + 1020 + 1020 + 5, $m::keyBytes(JntRemittanceController::SIGNED_INDEX, $prod));
        $this->assertSame(80 + 5 + 5, $m::keyBytes(JntRemittanceController::PICKED_INDEX, $prod));

        foreach ([
            'over the limit' => [['status' => $col('varchar', 4000)], "would be 5110 bytes, over InnoDB's 3072-byte key limit"],
            'a TEXT column' => [['cod' => $col('text', 65535)], "from_jnts.cod is 'text'"],
            'a missing column' => [['status' => null], 'from_jnts.status is missing'],
        ] as $case => [$change, $reason]) {
            try {
                $m::keyBytes(JntRemittanceController::SIGNED_INDEX, array_replace($prod, $change));
                $this->fail("$case: no stop");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($reason, $e->getMessage(), $case);
                $this->assertStringContainsString('not added', $e->getMessage(), $case);
            }
        }
    }
}
