<?php

namespace Tests\Feature\Jnt\Legacy;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Copy of rtsView, rtsFiltered, cohortProjection and rtsBreakdown of App\Http\Controllers\FromJntController from
 * before spec 357 (commit be241b74, lines 1280-1487). Only the namespace, the class name and this note differ.
 * The spec 357 tests compare the controller with this copy.
 */
class RtsBefore357 extends Controller
{
    public function rtsView(Request $request)
    {
        // Default: 1st of last month → today
        $defaultFrom = Carbon::now('Asia/Manila')->subMonthNoOverflow()->startOfMonth()->toDateString();
        $defaultTo   = Carbon::now('Asia/Manila')->toDateString();

        $from = $request->input('from') ?: $defaultFrom;
        $to   = $request->input('to')   ?: $defaultTo;

        return $this->rtsFiltered(
            $request->merge(['from' => $from, 'to' => $to])
        );
    }

    public function rtsFiltered(Request $request)
{
    $from = $request->input('from');
    $to   = $request->input('to');

    if (!$from || !$to) {
        return view('jnt_rts', [
            'results' => [],
            'from'    => $from,
            'to'      => $to,
        ]);
    }

    // Include whole days
    $fromDt = Carbon::parse($from, 'Asia/Manila')->startOfDay();
    $toDt   = Carbon::parse($to,   'Asia/Manila')->endOfDay();

    // helper for date range display
    $fmtDate = function ($v) {
        try { return Carbon::parse($v, 'Asia/Manila')->format('Y-m-d'); }
        catch (\Throwable $e) { return (string)$v; }
    };

    /**
     * ✅ SQL aggregation:
     * - group by sender + item_name + cod
     * - compute counts per status bucket using SUM(CASE WHEN ...)
     * - compute min/max submission_time for date range string
     *
     * NOTE: This assumes submission_time is DATETIME now (after migration).
     */
    $rows = DB::table('from_jnts')
        ->whereBetween('submission_time', [$fromDt, $toDt])
        ->selectRaw("
            COALESCE(sender,'')      as sender,
            COALESCE(item_name,'')   as item_name,
            COALESCE(cod,'')         as cod,
            COUNT(*)                 as quantity,
            MIN(submission_time)     as min_sub,
            MAX(submission_time)     as max_sub,

            SUM(CASE
                WHEN LOWER(status) LIKE '%return%' OR LOWER(status) LIKE '%rts%' THEN 1
                WHEN TRIM(COALESCE(rts_reason,'')) <> ''
                     AND LOWER(status) NOT LIKE '%delivered%'
                     AND LOWER(status) NOT LIKE '%returned%' THEN 1
                ELSE 0 END
            ) as rts_count,

            SUM(CASE
                WHEN LOWER(status) LIKE '%delivered%'
                THEN 1 ELSE 0 END
            ) as delivered_count,

            SUM(CASE
                WHEN LOWER(status) LIKE '%problem%'
                THEN 1 ELSE 0 END
            ) as problematic_count,

            SUM(CASE
                WHEN LOWER(status) LIKE '%detain%'
                THEN 1 ELSE 0 END
            ) as detained_count
        ")
        ->groupBy('sender', 'item_name', 'cod')
        ->get();

    $results = collect($rows)->map(function ($r) use ($fmtDate) {
        $total = max(1, (int)$r->quantity);

        $rts        = (int)$r->rts_count;
        $delivered  = (int)$r->delivered_count;
        $problematic= (int)$r->problematic_count;
        $detained   = (int)$r->detained_count;

        $rts_percent       = round(($rts / $total) * 100, 2);
        $delivered_percent = round(($delivered / $total) * 100, 2);
        $transit_percent   = round(max(0, 100 - $rts_percent - $delivered_percent), 2);

        $current_base = $rts + $delivered;
        $current_rts  = $current_base > 0 ? round(($rts / $current_base) * 100, 2) : 'N/A';

        $max_base = $rts + $problematic + $detained + $delivered;
        $max_rts  = $max_base > 0 ? round((($rts + $problematic + $detained) / $max_base) * 100, 2) : 'N/A';

        $dateRange = $fmtDate($r->min_sub) . ' to ' . $fmtDate($r->max_sub);

        $transit_count = max(0, (int)$r->quantity - $rts - $delivered);

        return [
            'date_range'        => $dateRange,
            'start'             => $fmtDate($r->min_sub),   // para sa client-side projection cohort
            'sender'            => trim((string)$r->sender),
            'item'              => trim((string)$r->item_name),
            'cod'               => trim((string)$r->cod),
            'quantity'          => (int)$r->quantity,
            'rts_count'         => $rts,
            'delivered_count'   => $delivered,
            'transit_count'     => $transit_count,
            'rts_percent'       => $rts_percent,
            'delivered_percent' => $delivered_percent,
            'transit_percent'   => $transit_percent,
            'current_rts'       => $current_rts,
            'max_rts'           => $max_rts,
        ];
    });

    // ── RTS donut charts: full range + projection (earliest >= 300 shipments cohort) ──
    $full       = $this->rtsBreakdown($fromDt, $toDt);
    $projection = $this->cohortProjection($results);

    // Distinct items para sa searchable dropdown (datalist)
    $itemOptions = DB::table('from_jnts')
        ->whereBetween('submission_time', [$fromDt, $toDt])
        ->whereNotNull('item_name')->where('item_name', '<>', '')
        ->distinct()->orderBy('item_name')->pluck('item_name')->all();

    return view('jnt_rts', [
        'results'     => $results,
        'from'        => $from,
        'to'          => $to,
        'full'        => $full,
        'projection'  => $projection,
        'itemOptions' => $itemOptions,
    ]);
}

/**
 * RTS Projection = breakdown ng PINAKALUMANG >= 300 shipments (partial cohort).
 * Settled na ang mga ito, kaya ang RTS% nila = proyeksiyon kung saan patungo.
 * Kung < 300 ang kabuuan → gamitin lahat (fallback). Base sa GROUPED rows (results).
 */
private function cohortProjection($results): array
{
    $rows = collect($results)->sortBy('start')->values();   // pinakaluma muna

    $pq = 0; $prts = 0; $pdel = 0; $ptr = 0;
    foreach ($rows as $r) {
        $pq   += (int) $r['quantity'];
        $prts += (int) $r['rts_count'];
        $pdel += (int) $r['delivered_count'];
        $ptr  += (int) $r['transit_count'];
        if ($pq >= 300) break;   // umabot na sa >= 300 → hinto
    }

    $base = max(1, $pq);
    return [
        'total'          => $pq,
        'totalRts'       => $prts,
        'totalDelivered' => $pdel,
        'totalTransit'   => $ptr,
        'pctRts'         => round($prts / $base * 100, 1),
        'pctDelivered'   => round($pdel / $base * 100, 1),
        'pctTransit'     => round($ptr  / $base * 100, 1),
    ];
}

/**
 * Aggregate RTS/Delivered/Transit breakdown para sa isang date window.
 * Ginagamit ng dalawang donut (full range + projection).
 * SAME classification sa rtsFiltered table (consistent ang %).
 */
private function rtsBreakdown(Carbon $fromDt, Carbon $toDt): array
{
    $row = DB::table('from_jnts')
        ->whereBetween('submission_time', [$fromDt, $toDt])
        ->selectRaw("
            COUNT(*) as quantity,
            SUM(CASE
                WHEN LOWER(status) LIKE '%return%' OR LOWER(status) LIKE '%rts%' THEN 1
                WHEN TRIM(COALESCE(rts_reason,'')) <> ''
                     AND LOWER(status) NOT LIKE '%delivered%'
                     AND LOWER(status) NOT LIKE '%returned%' THEN 1
                ELSE 0 END
            ) as rts,
            SUM(CASE WHEN LOWER(status) LIKE '%delivered%' THEN 1 ELSE 0 END) as delivered
        ")->first();

    $qty     = (int) ($row->quantity ?? 0);
    $rts     = (int) ($row->rts ?? 0);
    $del     = (int) ($row->delivered ?? 0);
    $transit = max(0, $qty - $rts - $del);
    $base    = max(1, $qty);

    return [
        'total'          => $qty,
        'totalRts'       => $rts,
        'totalDelivered' => $del,
        'totalTransit'   => $transit,
        'pctRts'         => round($rts / $base * 100, 1),
        'pctDelivered'   => round($del / $base * 100, 1),
        'pctTransit'     => round($transit / $base * 100, 1),
    ];
}
}
