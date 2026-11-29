<?php

namespace Tests\Feature\OwnerPrivate;

use App\Services\OwnerPrivate\SummaryDays;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 326, S-326.2.1: the J&T counts of /owner/private join from_jnts to page_sender_mappings through the indexed,
 * pre-normalised from_jnts.sender_norm (LOWER(TRIM(COALESCE(sender,'')))) instead of LOWER(TRIM()) on every row, and
 * count exactly what the old join counted, on senders in mixed case and with spaces (the seeded dataset).
 */
class JntSenderIndexTest extends SummaryDaysTestCase
{
    private const FROM = '2026-09-29';   // the J&T window of an end date of 2026-11-28: end - 60 .. end - 1
    private const TO   = '2026-11-27';

    /** The J&T stats query of the code before spec 326 (OwnerPrivateController::itemSummary, 3e244072), verbatim. */
    private function oldCounts(): array
    {
        $jntCodClean = "CAST(REPLACE(REPLACE(REPLACE(COALESCE(fj.cod,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))";
        $rows = DB::table('from_jnts as fj')
            ->join('page_sender_mappings as psm', function ($join) {
                $join->on(DB::raw("LOWER(TRIM(COALESCE(fj.sender,'')))"), '=', DB::raw("LOWER(TRIM(COALESCE(psm.`SENDER_NAME`,'')))"));
            })
            ->where('fj.submission_time', '>=', self::FROM)
            ->where('fj.submission_time', '<', date('Y-m-d', strtotime(self::TO . ' +1 day')))
            ->whereRaw('DATE(fj.submission_time) BETWEEN ? AND ?', [self::FROM, self::TO])
            ->whereRaw("TRIM(COALESCE(fj.sender,'')) != ''")
            ->whereRaw("TRIM(COALESCE(fj.item_name,'')) != ''")
            ->whereNotNull('fj.status')
            ->whereRaw("TRIM(COALESCE(psm.`PAGE`,'')) != ''")
            ->selectRaw("
                LOWER(TRIM(COALESCE(psm.`PAGE`,'')))    AS page_key,
                LOWER(TRIM(COALESCE(fj.item_name,'')))  AS item_key,
                ROUND($jntCodClean)                     AS cod_val,
                COUNT(*) AS total,
                SUM(CASE
                    WHEN LOWER(fj.status) LIKE '%return%' OR LOWER(fj.status) LIKE '%rts%' THEN 1
                    WHEN TRIM(COALESCE(fj.rts_reason,'')) <> ''
                         AND LOWER(fj.status) NOT LIKE '%delivered%'
                         AND LOWER(fj.status) NOT LIKE '%returned%' THEN 1
                    ELSE 0 END) AS rts_cnt,
                SUM(CASE WHEN LOWER(fj.status) LIKE '%delivered%' THEN 1 ELSE 0 END) AS del_cnt,
                SUM(CASE WHEN LOWER(fj.status) LIKE '%transit%'   THEN 1 ELSE 0 END) AS transit_cnt
            ")
            ->groupByRaw("LOWER(TRIM(COALESCE(psm.`PAGE`,''))) , LOWER(TRIM(COALESCE(fj.item_name,''))), ROUND($jntCodClean)")
            ->get();

        return self::byKey($rows);
    }

    /** Rows summed by page||item||cod (the producer side of itemSummary sums the same way). */
    private static function byKey(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $r = (array) $r;
            $k = $r['page_key'] . '||' . $r['item_key'] . '||' . (int) round((float) $r['cod_val']);
            foreach (['total', 'rts_cnt', 'del_cnt', 'transit_cnt'] as $f) $out[$k][$f] = ($out[$k][$f] ?? 0) + (int) $r[$f];
        }
        ksort($out);

        return $out;
    }

    public function test_S_326_2_1_the_jnt_stats_query_uses_the_sender_index_and_counts_as_the_old_join(): void
    {
        $this->seedDataset();
        $this->assertTrue(Schema::hasColumn('from_jnts', 'sender_norm'), 'the migration adds from_jnts.sender_norm');

        $q = SummaryDays::jntQuery(self::FROM, self::TO);
        $this->assertMatchesRegularExpression('/["`]?fj["`]?\.["`]?sender_norm["`]? = LOWER\(TRIM\(COALESCE\(psm\.`SENDER_NAME`/', $q->toSql(), 'the join is on the stored, normalised sender');
        $this->assertStringNotContainsString("LOWER(TRIM(COALESCE(fj.sender,'')))", $q->toSql());

        $sql = $q->toRawSql();
        if (DB::getDriverName() === 'mysql') {
            $plan = array_map(fn ($r) => (array) $r, DB::select('EXPLAIN ' . $sql));
            $fj = array_values(array_filter($plan, fn ($r) => ($r['table'] ?? '') === 'fj'))[0];
            $this->assertNotSame('ALL', $fj['type'], 'from_jnts is not scanned whole');
            $this->assertNotEmpty($fj['key'], 'from_jnts is read through an index');
        } else {
            $plan = implode("\n", array_map(fn ($r) => (string) ((array) $r)['detail'], DB::select('EXPLAIN QUERY PLAN ' . $sql)));
            $this->assertMatchesRegularExpression('/SEARCH fj USING (COVERING )?INDEX idx_from_jnts_sender_norm_submission/', $plan, $plan);
        }

        // Grouped by day here, summed over the window: the same counts as the old join.
        $new = self::byKey($q->get());
        $this->assertSame($this->oldCounts(), $new);
        $this->assertGreaterThan(5, count($new));
        // The mixed spellings matched: every page with senders has counts.
        foreach (['pahina alpha', 'pahina beta', 'pahina gamma', 'pahina delta'] as $page) {
            $this->assertNotEmpty(array_filter(array_keys($new), fn ($k) => str_starts_with($k, $page . '||')), $page);
        }
    }

    public function test_S_326_2_1_the_migration_keeps_the_column_in_step_with_the_sender(): void
    {
        DB::table('from_jnts')->insert(['waybill_number' => 'W1', 'sender' => '  Alpha SHOP ', 'submission_time' => '2026-11-01 10:00:00']);
        $this->assertSame('alpha shop', DB::table('from_jnts')->where('waybill_number', 'W1')->value('sender_norm'));
        DB::table('from_jnts')->where('waybill_number', 'W1')->update(['sender' => 'BETA']);
        $this->assertSame('beta', DB::table('from_jnts')->where('waybill_number', 'W1')->value('sender_norm'));
        DB::table('from_jnts')->where('waybill_number', 'W1')->update(['sender' => null]);
        $this->assertSame('', DB::table('from_jnts')->where('waybill_number', 'W1')->value('sender_norm'));
    }
}
