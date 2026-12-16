<?php

namespace Tests\Feature\Company\S380;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 380, /jnt/hold: the date filters read macro_output.ts_date (indexed, set from TIMESTAMP by the trigger) instead of
 * STR_TO_DATE(TIMESTAMP), so every hold statement is an index range. One company's numbers stay the same.
 */
class HoldSpeedTest extends JntCompanyTestCase
{
    private const URL = '/jnt/hold?q=&date_range=2026-11-30+to+2026-12-01&group=item_name&per_date=1&lookback_days=3&as_of_date=2026-12-03';

    /** An order at "H:i d-m-Y", with ts_date as the trigger writes it (a DATE). */
    private function order(string $page, string $item, string $at, string $waybill): void
    {
        $d = \DateTime::createFromFormat('H:i d-m-Y', $at);
        $this->macro($page, ['ITEM_NAME' => $item, 'TIMESTAMP' => $at, 'ts_date' => $d->format('Y-m-d'), 'waybill' => $waybill]);
    }

    private function seedOrders(): void
    {
        $this->mysqlFunctions();
        $this->pageOf('Shop L', 'likha');
        $this->senderOf('Shop L', 'Sender L');
        $this->order('Shop L', 'Soap', '23:59 29-11-2026', 'H0');   // before the range
        $this->order('Shop L', 'Soap', '00:00 30-11-2026', 'H1');
        $this->order('Shop L', 'Soap', '23:59 01-12-2026', 'H2');
        $this->order('Shop L', '2 x Lotion', '12:00 01-12-2026', 'H3');
        $this->order('Shop L', 'Lotion', '12:00 01-12-2026', 'S1');  // shipped: has a J&T row
        $this->order('Shop L', 'Soap', '00:00 02-12-2026', 'H4');   // after the range, inside "within 3 days"
        // TIMESTAMP text no format reads (production has 37 such rows): the trigger leaves ts_date NULL, and
        // STR_TO_DATE gives NULL as well, so the old and the new filter both leave it out.
        $this->macro('Shop L', ['ITEM_NAME' => 'Soap', 'TIMESTAMP' => '2026-08- 10', 'ts_date' => null, 'waybill' => 'U1']);
        $this->jnt('Sender L', ['waybill_number' => 'S1']);
        $this->signIn('likha');
    }

    public function test_S_380_7_one_company_hold_numbers_are_unchanged(): void
    {
        $this->seedOrders();
        $r = $this->get(self::URL)->assertOk();

        // The values e53f4590 gives for the same rows.
        $this->assertSame(3, $r->viewData('holdsCount'));
        $this->assertSame(['Soap' => 2, '2 x Lotion' => 1, 'Lotion' => 0],
            collect($r->viewData('byItem'))->mapWithKeys(fn ($o) => [$o->item_name => $o->hold_count])->all());
        $this->assertSame(['2026-11-30' => 1, '2026-12-01' => 2], $r->viewData('colTotals'));
        $this->assertSame(3, $r->viewData('grandTotal'));
        $this->assertSame(['2 x Lotion' => 1, 'Lotion' => 1, 'Soap' => 3], $r->viewData('recentMap'));
    }

    public function test_S_380_7_every_hold_statement_reads_the_ts_date_index(): void
    {
        $this->seedOrders();
        // A table shaped like production for the planner: most orders outside the range (sqlite_stat1 via ANALYZE).
        $old = $this->macro('Shop L', ['TIMESTAMP' => '10:00 01-01-2026', 'ts_date' => '2026-01-01', 'waybill' => 'OLD']);
        $row = (array) DB::table('macro_output')->where('id', $old)->first();
        unset($row['id']);
        for ($i = 0; $i < 20; $i++) {
            DB::table('macro_output')->insert(array_map(fn ($n) => array_merge($row, ['ts_date' => '2025-' . sprintf('%02d', 1 + $n % 12) . '-01', 'waybill' => "OLD{$i}-{$n}"]), range(0, 49)));
        }
        DB::statement('ANALYZE');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(self::URL)->assertOk();
        $reads = array_values(array_filter(DB::getQueryLog(), fn ($q) => preg_match('/from "macro_output" as "mo"/', $q['query'])));
        // Spec 408: four (label universe, by item name with the holds count, within N days, per date); the separate count
        // and the by-page read the item view threw away are gone. Spec 409: one pass (label and day, with the holds and the
        // "within N days" counts), plus the "within N days" statement when those days are outside the range.
        $this->assertGreaterThanOrEqual(1, count($reads));
        $this->assertLessThanOrEqual(2, count($reads));
        foreach ($reads as $q) {
            $plan = implode(' | ', array_map(fn ($r) => $r->detail, DB::select('EXPLAIN QUERY PLAN ' . $q['query'], $q['bindings'])));
            $this->assertMatchesRegularExpression('/SEARCH mo USING (?:COVERING )?INDEX \w*ts_date\w*/', $plan, $q['query']);
            $this->assertStringNotContainsString('STR_TO_DATE("TIMESTAMP"', preg_replace('/^select .*? from /', '', $q['query']));
        }
    }
}
