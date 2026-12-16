<?php

namespace Tests\Feature\Company\S409\Base;

// Spec 409 test reference: app/Services/Jnt/RtsReport.php as on 2f116172 (the code before 409), class renamed; only for comparing numbers.

use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 397: the /jnt_rts table, moved here unchanged from FromJntController::rtsFiltered so the page and the bot's
 * signed read (key `rts`) compute it with the same statements. The page keeps its own date checks and view.
 */
class BaseRtsReport
{
    /**
     * The longest range /jnt_rts reads at once, in days with both ends counted. A whole year on the second site is
     * millions of rows, and one request must never hold a PHP worker for minutes (spec 357).
     */
    public const MAX_DAYS = 93;

    /**
     * Spec 397 (389 team scope): the page names a bot reader's team may see, or null for every page (the site page itself
     * never sets it). Set by the signed page read from its `_team_pages`.
     *
     * @var list<string>|null
     */
    private ?array $teamPages = null;

    /** @param list<string>|null $pages */
    public function forTeam(?array $pages): static
    {
        $this->teamPages = $pages;

        return $this;
    }

    /**
     * The page's data for a range of real dates: results, full, projection, itemOptions; or, over MAX_DAYS, no results
     * and the page's rangeNotice.
     *
     * @return array<string, mixed>
     */
    public function build(string $from, string $to): array
    {
    // Include whole days
    $fromDt = Carbon::parse($from, 'Asia/Manila')->startOfDay();
    $toDt   = Carbon::parse($to,   'Asia/Manila')->endOfDay();

    $days = (int) $fromDt->copy()->startOfDay()->diff($toDt->copy()->startOfDay())->format('%r%a') + 1;
    if ($days > self::MAX_DAYS) {
        return [
            'results' => [],
            'rangeNotice' => "That range is $days days. Pick at most " . self::MAX_DAYS . ' days (about 3 months).',
        ];
    }

    $buckets = $this->rtsBucketSums();
    $cover   = Schema::hasIndex('from_jnts', 'idx_from_jnts_rts_cover');
    $co      = Company::current();
    $range   = fn () => $this->rtsRange($fromDt, $toDt, $cover, $co);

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
    $rows = $range()
        ->selectRaw("
            COALESCE(sender,'')      as sender,
            COALESCE(item_name,'')   as item_name,
            COALESCE(cod,'')         as cod,
            COUNT(*)                 as quantity,
            MIN(submission_time)     as min_sub,
            MAX(submission_time)     as max_sub,

            {$buckets['rts']} as rts_count,

            {$buckets['delivered']} as delivered_count,

            {$buckets['problematic']} as problematic_count,

            {$buckets['detained']} as detained_count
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
    $full       = $this->rtsBreakdown($range(), $buckets);
    $projection = $this->cohortProjection($results);

    // Distinct items para sa searchable dropdown (datalist)
    $itemOptions = $range()
        ->whereNotNull('item_name')->where('item_name', '<>', '')
        ->distinct()->orderBy('item_name')->pluck('item_name')->all();


    return [
        'results'     => $results,
        'full'        => $full,
        'projection'  => $projection,
        'itemOptions' => $itemOptions,
    ];
}
/**
 * The SUM per status bucket of /jnt_rts. With from_jnts.rts_flags (spec 357's migration) each bucket is one bit of
 * that column, which holds these same CASEs: it sits in idx_from_jnts_rts_cover with the date, sender, item and COD,
 * so the range is read from the index alone instead of looking up status and rts_reason in every row. Without the
 * column (a deploy before the migration has run) the CASEs are computed here, as before.
 *
 * @return array{rts: string, delivered: string, problematic: string, detained: string}
 */
private function rtsBucketSums(): array
{
    if (Schema::hasColumn('from_jnts', 'rts_flags')) {
        return [
            'rts'         => 'SUM(rts_flags & 1)',
            'delivered'   => 'SUM((rts_flags >> 1) & 1)',
            'problematic' => 'SUM((rts_flags >> 2) & 1)',
            'detained'    => 'SUM((rts_flags >> 3) & 1)',
        ];
    }

    return [
        'rts' => "SUM(CASE
                WHEN LOWER(status) LIKE '%return%' OR LOWER(status) LIKE '%rts%' THEN 1
                WHEN TRIM(COALESCE(rts_reason,'')) <> ''
                     AND LOWER(status) NOT LIKE '%delivered%'
                     AND LOWER(status) NOT LIKE '%returned%' THEN 1
                ELSE 0 END
            )",
        'delivered' => "SUM(CASE
                WHEN LOWER(status) LIKE '%delivered%'
                THEN 1 ELSE 0 END
            )",
        'problematic' => "SUM(CASE
                WHEN LOWER(status) LIKE '%problem%'
                THEN 1 ELSE 0 END
            )",
        'detained' => "SUM(CASE
                WHEN LOWER(status) LIKE '%detain%'
                THEN 1 ELSE 0 END
            )",
    ];
}

/**
 * The rows of from_jnts in a /jnt_rts range. With idx_from_jnts_rts_cover the read is forced through it: MySQL's
 * row estimates for submission_time ranges are far off (about 990,000 for a month of 510,000 on a seeded copy), and
 * with them it either scans the whole index or takes idx_from_jnts_submission_time and looks up every row, the
 * slowness this index is there to remove. Its first column is submission_time, so the range is still a range scan.
 */
private function rtsRange(Carbon $fromDt, Carbon $toDt, bool $cover, string $co): \Illuminate\Database\Query\Builder
{
    // Spec 368c amendment 1: only $co's rows (host_scope); with one company no clause is added. With two companies the
    // cover index still bounds the range, and each row of it is looked up for its host_scope.
    $q = \App\Services\Jnt\JntRows::scope(DB::table('from_jnts')
        ->when($cover, fn ($q) => $q->forceIndex('idx_from_jnts_rts_cover'))
        ->whereBetween('submission_time', [$fromDt, $toDt]), '', $co);
    if ($this->teamPages === null) return $q;

    // Spec 397: a bot reader's team (389) keeps the senders mapped to its pages, compared as the company scope does.
    $senders = [];
    if (\Illuminate\Support\Facades\Schema::hasTable('page_sender_mappings')) {
        foreach (Company::scope(DB::table('page_sender_mappings'), 'PAGE', $co)->get(['PAGE', 'SENDER_NAME']) as $m) {
            if (\App\Services\SiteReads\Pages\TeamFilter::keeps($this->teamPages, $m->PAGE)) $senders[] = Company::sqlKey($m->SENDER_NAME);
        }
    }
    $senders = array_values(array_unique(array_filter($senders, fn ($s) => $s !== '')));
    if ($senders === []) return $q->whereRaw('1 = 0');
    $trim = DB::getDriverName() === 'pgsql' ? 'BTRIM' : 'TRIM';

    return $q->whereIn(DB::raw("LOWER($trim(COALESCE(sender,'')))"), $senders);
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
private function rtsBreakdown(\Illuminate\Database\Query\Builder $rows, array $buckets): array
{
    $row = $rows
        ->selectRaw("
            COUNT(*) as quantity,
            {$buckets['rts']} as rts,
            {$buckets['delivered']} as delivered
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
