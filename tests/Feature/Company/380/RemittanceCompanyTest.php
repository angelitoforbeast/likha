<?php

namespace Tests\Feature\Company\S380;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 380 A1: /jnt/remittance sums only the viewer's company's from_jnts rows (host_scope; NULL = the server's default
 * company), and its date filters are index ranges (col >= start AND col < end + 1 day), not DATE(col).
 */
class RemittanceCompanyTest extends JntCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['likha', 'incepxion'] as $co) {
            foreach (['cod_fee_rate' => 0.02, 'cod_fee_vat_rate' => 0.12, 'shipping_fee_per_order' => 36] as $key => $value) {
                DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2026-01-01',
                    'host_scope' => $co, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    /** @return array<string, mixed> the totals the page shows */
    private function totals(string $from, string $to): array
    {
        $r = $this->get('/jnt/remittance?start_date=' . $from . '&end_date=' . $to)->assertOk();

        return $r->viewData('totals');
    }

    private function delivered(string $sender, string $cod, string $at, float $ship, array $attrs = []): void
    {
        $this->jnt($sender, array_merge(['status' => 'Delivered', 'cod' => $cod, 'signingtime' => $at,
            'submission_time' => $at, 'total_shipping_cost' => $ship], $attrs));
    }

    public function test_S_380_1_each_company_sees_only_its_own_remittance_totals(): void
    {
        $this->twoCompanies();
        $this->delivered('Sender L', '100', '2026-12-01 10:00:00', 36);
        $this->delivered('Sender I', '250', '2026-12-01 11:00:00', 40);   // also an SF anomaly for incepxion (40 ≠ 36)
        $this->jnt('Sender I', ['status' => 'In Transit', 'submission_time' => '2026-12-01 12:00:00', 'total_shipping_cost' => 36]);

        $this->signIn('likha');
        $l = $this->totals('2026-12-01', '2026-12-01');
        $this->assertSame([1, 100.0, 1, 36.0, 0], [$l['delivered'], $l['cod_sum'], $l['picked'], $l['ship_cost'], $l['sf_anomaly_count']]);

        $this->signIn('incepxion');
        $i = $this->totals('2026-12-01', '2026-12-01');
        $this->assertSame([1, 250.0, 2, 76.0, 1], [$i['delivered'], $i['cod_sum'], $i['picked'], $i['ship_cost'], $i['sf_anomaly_count']]);
    }

    public function test_S_380_2_one_company_totals_are_unchanged(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->senderOf('Shop L', 'Sender L');
        $this->delivered('Sender L', '1,200', '2026-12-01 10:00:00', 36);
        $this->delivered('Sender L', '', '2026-12-02 09:00:00', 37);
        $this->jnt('Sender L', ['status' => 'Returned', 'submission_time' => '2026-12-02 08:00:00', 'total_shipping_cost' => 36]);
        $this->signIn('likha');

        $t = $this->totals('2026-12-01', '2026-12-02');
        // The values e53f4590 gives for the same rows: 2 delivered, COD 1,200 + 0, 3 pickups, SF 36 + 37 + 36, one anomaly.
        $this->assertSame([2, 1200.0, 3, 109.0, 1], [$t['delivered'], $t['cod_sum'], $t['picked'], $t['ship_cost'], $t['sf_anomaly_count']]);
        $this->assertSame(1064.12, round($t['remittance'], 2));
    }

    public function test_S_380_3_rows_without_a_company_count_as_the_default_company(): void
    {
        $this->twoCompanies();
        $this->delivered('Sender L', '100', '2026-12-01 10:00:00', 36, ['host_scope' => null]);
        $this->delivered('Unmapped sender', '70', '2026-12-01 10:00:00', 36, ['host_scope' => null]);
        $this->delivered('Sender I', '250', '2026-12-01 10:00:00', 36);

        $this->signIn('likha');
        $this->assertSame(170.0, $this->totals('2026-12-01', '2026-12-01')['cod_sum']);
        $this->signIn('incepxion');
        $this->assertSame(250.0, $this->totals('2026-12-01', '2026-12-01')['cod_sum']);
    }

    public function test_S_380_4_month_and_day_boundaries_give_the_same_rows_as_the_date_filter(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->senderOf('Shop L', 'Sender L');
        foreach (['2026-11-29 23:59:59' => '1', '2026-11-30 00:00:00' => '10', '2026-12-01 23:59:59' => '100', '2026-12-02 00:00:00' => '1000'] as $at => $cod) {
            $this->delivered('Sender L', $cod, $at, 36);
        }
        $this->signIn('likha');

        $t = $this->totals('2026-11-30', '2026-12-01');
        $this->assertSame([2, 110.0, 2], [$t['delivered'], $t['cod_sum'], $t['picked']]);
        $rows = $this->get('/jnt/remittance?start_date=2026-11-30&end_date=2026-12-01')->viewData('rows');
        $this->assertSame(['2026-11-30', '2026-12-01'], array_column($rows, 'date'));
    }

    public function test_S_380_6_each_remittance_query_reads_an_index_range(): void
    {
        // The production from_jnts indexes on the two date columns (the sqlite build skips the MySQL-only migration).
        DB::statement('CREATE INDEX IF NOT EXISTS idx_from_jnts_signing_status ON from_jnts (signingtime, status)');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_from_jnts_submission_time ON from_jnts (submission_time)');
        $this->twoCompanies();
        $this->delivered('Sender L', '100', '2026-12-01 10:00:00', 36);
        $this->signIn('incepxion');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->totals('2026-12-01', '2026-12-01');
        $reads = array_values(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'from "from_jnts"')));
        $this->assertCount(3, $reads);
        foreach ($reads as $q) {
            $plan = implode(' | ', array_map(fn ($r) => $r->detail, DB::select('EXPLAIN QUERY PLAN ' . $q['query'], $q['bindings'])));
            $this->assertMatchesRegularExpression('/SEARCH from_jnts USING (?:COVERING )?INDEX idx_from_jnts_/', $plan, $q['query']);
            $this->assertStringContainsString('host_scope', $q['query']);
        }
    }
}
