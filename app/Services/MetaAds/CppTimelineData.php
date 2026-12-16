<?php

namespace App\Services\MetaAds;

use App\Http\Controllers\CPPController;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 396: the three views of /ads_manager/cpp/timeline (Buckets, Hourly, Hourly totals), moved here unchanged from
 * CPPController::timelineData, timelineHourly and timelineHourlyTotals, so the page's JSON and the signed page reads
 * (cpp_timeline, cpp_hourly, cpp_hourly_totals) are built by one copy of the code. The controller keeps its access
 * check and its reading of the query string; these take the values it settled on.
 */
final class CppTimelineData
{
    /**
     * The bucket grid (rows by bucket, columns by date) for $start..$end (Manila dates, $start <= $end).
     *
     * @param  'upload'|'clock'  $cutoffMode
     * @return array<string, mixed>
     */
    public function grid(string $start, string $end, string $cutoffMode, ?array $team = null): array
    {
        // Spec 411 amendment 1: $team (page names; null = every page) keeps the snapshots, the spend and the ad pages
        // (and so the orders, which count only on pages with spend that day) to a team's pages.
        $narrow = fn ($q, string $column) => \App\Support\OrgChart\TeamScope::narrow($q, $column, $team);
        // ── 1) Existing saved snapshots (have adspent + orders + cpp) ──────
        // Saved snapshots are immutable — their orders count is fixed at
        // click-time, independent of cutoff_mode (per Q4).
        //
        // FILTER: amount_spent > 0 — rows with 0 adspent (organic / non-ad
        // pages) should not dilute the cell totals. Their orders are not
        // attributable to ad spend, so excluding them keeps CPP accurate.
        // Spec 368b: the snapshots, spend and orders of the signed-in company's pages only (368m: its own snapshot rows).
        $rows = \App\Support\PageRows::table('cpp_snapshots')
            ->whereBetween('snapshot_date', [$start, $end])
            ->whereIn('snapshot_bucket', CPPController::BUCKETS)
            ->where('amount_spent', '>', 0)
            ->tap(fn ($q) => $narrow($q, 'page_name'))
            ->selectRaw('
                snapshot_date,
                snapshot_bucket,
                COALESCE(SUM(amount_spent), 0)   AS total_spent,
                COALESCE(SUM(orders),       0)   AS total_orders,
                MAX(snapshot_at)                  AS latest_at
            ')
            ->groupBy('snapshot_date', 'snapshot_bucket')
            ->get();

        // ── 2a) Pull EOD adspent totals per date from ads_manager_reports.
        //       Used to fill 11:59PM cells live (no snapshot needed) since
        //       end-of-day total = final adspent for that date. Strips ₱ /
        //       commas / whitespace before casting — same shape used elsewhere
        //       in this app for amount_spent_php (it's stored as text in some
        //       imports).
        $driver = DB::connection()->getDriverName(); // mysql | pgsql
        $castMoneyAds = $driver === 'pgsql'
            ? "COALESCE(NULLIF(REGEXP_REPLACE(COALESCE((amount_spent_php)::text, ''), '[^0-9\\.\\-]', '', 'g'), '')::numeric, 0)"
            : "CAST(REPLACE(REPLACE(REPLACE(COALESCE(amount_spent_php,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))";

        $eodAdspentRows = $narrow(Company::scope(DB::table('ads_manager_reports'), 'page_name'), 'page_name')
            ->whereBetween(DB::raw('DATE(day)'), [$start, $end])
            ->selectRaw("DATE(day) AS d, SUM($castMoneyAds) AS spent")
            ->groupByRaw('DATE(day)')
            ->get();
        // [date string => float spent]
        $eodAdspentByDate = [];
        foreach ($eodAdspentRows as $r) {
            $eodAdspentByDate[(string) $r->d] = (float) $r->spent;
        }

        // ── 2) Pull ads_manager_reports upload times within range. Used to
        //      compute per (date, bucket) upload-time cutoffs sa 'upload' mode.
        $uploadRows = \App\Support\Company::table('upload_logs') // spec 368c (#7): the company's uploads
            ->where('type', 'ads_manager_reports')
            ->whereBetween(DB::raw('DATE(created_at)'), [$start, $end])
            ->selectRaw("
                DATE(created_at) AS d,
                (HOUR(created_at) * 60 + MINUTE(created_at)) AS mins
            ")
            ->get();

        // uploadCutoffs[date][bucket] = latest minute-of-day of upload within
        // that bucket's window on that date.
        $uploadCutoffs = [];
        foreach ($uploadRows as $u) {
            $m = (int) $u->mins;
            // Use same bucketing as bucketFor() — anything outside 6AM-onwards
            // (i.e., 00:00–05:59) is skipped since no ads upload happens then.
            if      ($m >= 6 * 60    && $m < 12 * 60 + 30) $b = '10AM';
            elseif  ($m >= 12 * 60 + 30 && $m < 17 * 60 + 30) $b = '3PM';
            elseif  ($m >= 17 * 60 + 30 && $m < 24 * 60)      $b = '7PM';
            else continue;

            $d = (string) $u->d;
            if (!isset($uploadCutoffs[$d][$b]) || $uploadCutoffs[$d][$b] < $m) {
                $uploadCutoffs[$d][$b] = $m;
            }
        }

        // ── 2c) Build set of (date, page_key) na may adspent > 0 sa ads_manager_reports.
        //       Used as a strict filter sa Pass-3 orders query — orders from
        //       pages na WALANG adspent that date are excluded from the CPP
        //       denominator. Without this, organic / non-ad pages dilute CPP
        //       (denominator grows pero numerator stays = artificially low CPP).
        $adsPagesRows = $narrow(Company::scope(DB::table('ads_manager_reports'), 'page_name'), 'page_name')
            ->whereBetween(DB::raw('DATE(day)'), [$start, $end])
            ->selectRaw("DATE(day) AS d, LOWER(TRIM(COALESCE(page_name,''))) AS pk, SUM($castMoneyAds) AS spent")
            ->groupByRaw("DATE(day), LOWER(TRIM(COALESCE(page_name,'')))")
            ->havingRaw("SUM($castMoneyAds) > 0")
            ->get();
        // adsPagesByDate[date][page_key] = true (just a presence check)
        $adsPagesByDate = [];
        foreach ($adsPagesRows as $r) {
            $d = (string) $r->d;
            $pk = (string) $r->pk;
            if ($pk === '') continue;
            $adsPagesByDate[$d][$pk] = true;
        }

        // ── 3) Aggregated orders from macro_output per (date, page_key, minute).
        //      Includes the page_name so we can filter out pages without adspent
        //      below. Lets us compute cumulative counts up to ANY cutoff per cell
        //      in PHP — no need for multiple per-cell SQL queries.
        // ($driver already set above for the adspent query.)

        // Detect macro_output page column (varies: PAGE / page / page_name).
        $moPageCol = null;
        foreach (['PAGE', 'page', 'page_name', 'Page', 'Page_Name'] as $cand) {
            if (Schema::hasColumn('macro_output', $cand)) { $moPageCol = $cand; break; }
        }
        $moPageExpr = $moPageCol
            ? ($driver === 'pgsql' ? "LOWER(BTRIM(COALESCE(\"$moPageCol\",'')))" : "LOWER(TRIM(COALESCE(`$moPageCol`,'')))")
            : "''";

        if ($driver === 'mysql') {
            $tsDate = "DATE(STR_TO_DATE(`TIMESTAMP`, '%H:%i %d-%m-%Y'))";
            $tsMins = "(HOUR(STR_TO_DATE(`TIMESTAMP`, '%H:%i %d-%m-%Y')) * 60 + MINUTE(STR_TO_DATE(`TIMESTAMP`, '%H:%i %d-%m-%Y')))";

            // The range on the indexed ts_date (the same date as the TIMESTAMP's); the minute still comes from TIMESTAMP.
            $byTs = Schema::hasColumn('macro_output', 'ts_date');
            $orderRows = \App\Services\OrderEncode\OrderPages::scope(DB::table('macro_output'), $moPageCol ?? 'PAGE')
                ->selectRaw("$tsDate AS ts_date, $moPageExpr AS pk, $tsMins AS ts_min, COUNT(*) AS n")
                ->when($byTs, fn ($q) => $q->whereBetween('ts_date', [$start, $end]), fn ($q) => $q->whereRaw("$tsDate BETWEEN ? AND ?", [$start, $end]))
                ->groupByRaw("$tsDate, $moPageExpr, $tsMins")
                ->get();
        } elseif ($driver === 'pgsql') {
            $tsExpr = "to_timestamp(\"TIMESTAMP\", 'HH24:MI DD-MM-YYYY')";
            $tsDate = "$tsExpr::date";
            $tsMins = "(EXTRACT(HOUR FROM $tsExpr) * 60 + EXTRACT(MINUTE FROM $tsExpr))";

            $byTs = Schema::hasColumn('macro_output', 'ts_date');
            $orderRows = \App\Services\OrderEncode\OrderPages::scope(DB::table('macro_output'), $moPageCol ?? 'PAGE')
                ->selectRaw("$tsDate AS ts_date, $moPageExpr AS pk, $tsMins AS ts_min, COUNT(*) AS n")
                ->when($byTs, fn ($q) => $q->whereBetween('ts_date', [$start, $end]), fn ($q) => $q->whereRaw("$tsDate BETWEEN ? AND ?", [$start, $end]))
                ->groupByRaw("$tsDate, $moPageExpr, $tsMins")
                ->get();
        } else {
            $orderRows = collect();
        }

        // Index by date for fast lookup. PAGE-FILTERED — only orders from pages
        // na may adspent > 0 sa same date count. Sum counts from multiple pages
        // sharing the same ts_min sa one entry.
        $ordersByDate = []; // [date] = [ [ts_min, n], ... ] — multiple entries possible at same ts_min
        foreach ($orderRows as $r) {
            $d  = (string) $r->ts_date;
            $pk = (string) $r->pk;
            // Skip pages na walang adspent sa that date — they shouldn't dilute CPP.
            if ($pk === '' || empty($adsPagesByDate[$d][$pk])) continue;
            $ordersByDate[$d][] = [(int) $r->ts_min, (int) $r->n];
        }

        // ── 4) Per (date, bucket) cutoff resolution + cumulative count ────
        // Clock-time cutoffs (used when mode='clock', or as fallback when
        // mode='upload' but walang upload for that bucket on that date).
        $clockCutoffs = [
            '10AM'    => 10 * 60,
            '3PM'     => 15 * 60,
            '7PM'     => 19 * 60,
            '11:59PM' => 24 * 60, // all minutes = EOD
        ];

        // Compute cumulative orders + cutoff used per (date, bucket).
        // inferredByDate[date][bucket] = ['orders' => N, 'cutoff_min' => X, 'cutoff_source' => 'upload'|'clock']
        $inferredByDate = [];
        foreach ($ordersByDate as $d => $minRows) {
            $inferredByDate[$d] = [];
            foreach (array_keys($clockCutoffs) as $b) {
                // 11:59PM always uses EOD (no cap) regardless of mode.
                if ($b === '11:59PM') {
                    $cutoff = $clockCutoffs['11:59PM'];
                    $src    = 'clock';
                } elseif ($cutoffMode === 'upload') {
                    $cutoff = $uploadCutoffs[$d][$b] ?? null;
                    if ($cutoff === null) {
                        // Fallback to strict clock cutoff.
                        $cutoff = $clockCutoffs[$b];
                        $src    = 'clock_fallback';
                    } else {
                        $src    = 'upload';
                    }
                } else {
                    $cutoff = $clockCutoffs[$b];
                    $src    = 'clock';
                }

                $count = 0;
                foreach ($minRows as [$ts_min, $n]) {
                    if ($ts_min < $cutoff) $count += $n;
                }
                $inferredByDate[$d][$b] = [
                    'orders'        => $count,
                    'cutoff_min'    => $cutoff,
                    'cutoff_source' => $src,
                ];
            }
        }

        // ── 5) Build date list (descending) + cells matrix ────────────────
        $dates = [];
        for ($d = Carbon::parse($end); $d->gte(Carbon::parse($start)); $d->subDay()) {
            $dates[] = $d->format('Y-m-d');
        }

        $buckets = CPPController::BUCKETS;
        $cells = [];
        foreach ($buckets as $b) $cells[$b] = [];

        // ── 5b) HISTORICAL RATIOS — used for projecting TODAY's future buckets.
        // For each PAST date in range, compute ratios (bucket_B / bucket_A).
        // Average across all past dates gives a robust "what % growth from
        // bucket A → bucket B" pattern. Today's actual bucket A count is then
        // multiplied by ratio to estimate future bucket B.
        $today      = Carbon::now('Asia/Manila')->toDateString();
        $nowPhMin   = (int) Carbon::now('Asia/Manila')->format('H') * 60
                    + (int) Carbon::now('Asia/Manila')->format('i');
        $bucketMin  = [
            '10AM'    => 10 * 60,
            '3PM'     => 15 * 60,
            '7PM'     => 19 * 60,
            '11:59PM' => 24 * 60,
        ];
        $bucketIsFuture = [
            '10AM'    => $nowPhMin < $bucketMin['10AM'],
            '3PM'     => $nowPhMin < $bucketMin['3PM'],
            '7PM'     => $nowPhMin < $bucketMin['7PM'],
            '11:59PM' => $nowPhMin < $bucketMin['11:59PM'],
        ];

        // Clock-based cumulative counts per (date, bucket) — used as the basis
        // for ratio computation. Independent of cutoffMode (estimates always
        // use clock semantics for consistent historical comparison).
        $clockCum = [];
        foreach ($ordersByDate as $d => $minRows) {
            foreach ($clockCutoffs as $b => $cutoff) {
                $count = 0;
                foreach ($minRows as [$ts_min, $n]) {
                    if ($ts_min < $cutoff) $count += $n;
                }
                $clockCum[$d][$b] = $count;
            }
        }

        // Collect ratio samples from past dates only.
        $ratioSamples = [
            '3PM_from_10AM'    => [],
            '7PM_from_3PM'     => [],
            '7PM_from_10AM'    => [],
            '11:59PM_from_7PM' => [],
            '11:59PM_from_3PM' => [],
            '11:59PM_from_10AM'=> [],
        ];
        foreach ($clockCum as $d => $bc) {
            if ($d >= $today) continue;
            $c10 = $bc['10AM']    ?? 0;
            $c15 = $bc['3PM']     ?? 0;
            $c19 = $bc['7PM']     ?? 0;
            $cEOD = $bc['11:59PM']?? 0;
            if ($c10 > 0 && $c15 > 0)  $ratioSamples['3PM_from_10AM'][]    = $c15 / $c10;
            if ($c15 > 0 && $c19 > 0)  $ratioSamples['7PM_from_3PM'][]     = $c19 / $c15;
            if ($c10 > 0 && $c19 > 0)  $ratioSamples['7PM_from_10AM'][]    = $c19 / $c10;
            if ($c19 > 0 && $cEOD > 0) $ratioSamples['11:59PM_from_7PM'][] = $cEOD / $c19;
            if ($c15 > 0 && $cEOD > 0) $ratioSamples['11:59PM_from_3PM'][] = $cEOD / $c15;
            if ($c10 > 0 && $cEOD > 0) $ratioSamples['11:59PM_from_10AM'][]= $cEOD / $c10;
        }

        // Average ratios — need at least 3 samples to avoid noisy projections.
        $ratioAvg = [];
        foreach ($ratioSamples as $k => $vals) {
            $ratioAvg[$k] = count($vals) >= 3 ? array_sum($vals) / count($vals) : null;
        }

        // Estimate per future bucket — chain from latest available actual
        // bucket today. Returns [bucket] => ['orders' => N, 'source' => 'from 3PM × 1.45'].
        $todayCum = $clockCum[$today] ?? [];
        $todayEstimates = [];
        foreach (['3PM', '7PM', '11:59PM'] as $b) {
            if (!$bucketIsFuture[$b]) continue;
            // Prefer the LATEST past-and-has-data reference bucket.
            foreach (['7PM', '3PM', '10AM'] as $ref) {
                if ($bucketMin[$ref] >= $bucketMin[$b])         continue; // ref must be earlier
                if ($bucketMin[$ref] > $nowPhMin)               continue; // ref must be past now
                $refCount = $todayCum[$ref] ?? 0;
                if ($refCount <= 0)                              continue;
                $ratio = $ratioAvg["{$b}_from_{$ref}"] ?? null;
                if ($ratio === null)                             continue;
                $todayEstimates[$b] = [
                    'orders' => (int) round($refCount * $ratio),
                    'source' => sprintf('from %s × %.2f', $ref, $ratio),
                ];
                break;
            }
        }

        // Helper: pretty-format minutes-since-midnight to 'h:mm AM/PM' string.
        $fmtMin = function (int $mins): string {
            if ($mins >= 24 * 60) return 'EOD';
            $h = intdiv($mins, 60);
            $m = $mins % 60;
            $ampm = $h >= 12 ? 'PM' : 'AM';
            $h12  = $h % 12 ?: 12;
            return sprintf('%d:%02d %s', $h12, $m, $ampm);
        };

        // Pass 1 — populate from saved snapshots (preferred source). Orders
        // count is fixed at save-time; cutoff_mode doesn't affect saved cells.
        $snapshotSet = [];
        foreach ($rows as $r) {
            $b = (string) $r->snapshot_bucket;
            $d = (string) $r->snapshot_date;
            $snapshotSet["$d|$b"] = true;
            $spent  = (float) $r->total_spent;
            $orders = (int)   $r->total_orders;
            $cpp    = $orders > 0 ? round($spent / $orders, 2) : null;

            // For saved cells, also report the ads upload time within that
            // bucket — useful kung iba sa snapshot_at. Lets the modal show
            // "saved at X · ads data as of Y" if that's desired later.
            $adsAt = isset($uploadCutoffs[$d][$b]) ? $fmtMin($uploadCutoffs[$d][$b]) : null;

            $cells[$b][$d] = [
                'spent'        => $spent,
                'orders'       => $orders,
                'cpp'          => $cpp,
                'saved_at'     => $r->latest_at,
                'ads_at'       => $adsAt,
                'cutoff_at'    => null,  // n/a — orders is fixed at save
                'cutoff_src'   => null,
                'inferred'     => false,
            ];
        }

        // Pass 2 — fill in cells na walang snapshot.
        //
        // TODAY's FUTURE buckets get special handling:
        //   - If we can compute an estimate from earlier-today's actuals × historical ratio
        //     → emit estimate cell (is_estimate=true)
        //   - Otherwise → leave empty (don't show misleading partial inferred)
        //
        // Past dates + non-future today buckets → existing inferred behavior.
        foreach ($dates as $d) {
            foreach ($buckets as $b) {
                if (isset($snapshotSet["$d|$b"])) continue;

                $isTodayFutureBucket = ($d === $today) && $bucketIsFuture[$b];

                if ($isTodayFutureBucket) {
                    $est = $todayEstimates[$b] ?? null;
                    if ($est !== null && $est['orders'] > 0) {
                        $cells[$b][$d] = [
                            'spent'           => null,
                            'orders'          => $est['orders'],
                            'cpp'             => null,
                            'saved_at'        => null,
                            'ads_at'          => null,
                            'cutoff_at'       => null,
                            'cutoff_src'      => 'estimate',
                            'inferred'        => false,
                            'is_estimate'     => true,
                            'estimate_source' => $est['source'],
                        ];
                    }
                    // else: leave empty — no estimate basis, future bucket hidden
                    continue;
                }

                // Past date OR today's already-past bucket → normal inferred fill.
                $info = $inferredByDate[$d][$b] ?? null;
                if (!$info || $info['orders'] === 0) continue;

                // 11:59PM bucket = end-of-day → adspent is FINAL for the day.
                // No snapshot needed: compute live from ads_manager_reports.
                // Only reaches here for past-day cells (today's 11:59PM goes
                // into the $isTodayFutureBucket branch above and is skipped),
                // so "wait until the bucket time has passed" semantic matches
                // the other buckets automatically.
                $liveSpent = null;
                $liveCpp   = null;
                if ($b === '11:59PM') {
                    $spentForDate = $eodAdspentByDate[$d] ?? null;
                    if ($spentForDate !== null) {
                        $liveSpent = $spentForDate;
                        if ($info['orders'] > 0) {
                            $liveCpp = round($spentForDate / $info['orders'], 2);
                        }
                    }
                }

                $cells[$b][$d] = [
                    'spent'       => $liveSpent,
                    'orders'      => $info['orders'],
                    'cpp'         => $liveCpp,
                    'saved_at'    => null,
                    'ads_at'      => null,
                    'cutoff_at'   => $fmtMin($info['cutoff_min']),
                    'cutoff_src'  => $info['cutoff_source'], // 'upload' | 'clock' | 'clock_fallback'
                    'inferred'    => true,
                    'is_estimate' => false,
                ];
            }
        }

        return [
            'start'       => $start,
            'end'         => $end,
            'dates'       => $dates,
            'buckets'     => $buckets,
            'cutoff_mode' => $cutoffMode,
            'cells'       => $cells,
        ];
    }

    /**
     * The Hourly view of one day (spec 288).
     *
     * @return array<string, mixed>
     */
    public function hourly(string $date, Carbon $now, ?array $team = null): array
    {
        $day = (new HourlyTimeline($now, null, $team))->days([$date])[$date];

        return [
            'date'      => $date,
            'hours'     => range(0, 23),
            'last_hour' => $day['last_hour'],
            'stored_at' => $day['stored_at'],
            'pages'     => $day['pages'],
            'total'     => $day['total'],
        ];
    }

    /**
     * The Hourly totals view (spec 291): $start and $end are checked Y-m-d dates or null (the page's defaults).
     *
     * @return array<string, mixed>
     */
    public function hourlyTotals(?string $start, ?string $end, Carbon $now, ?array $team = null): array
    {
        $today = $now->toDateString();
        $parsed = ['start' => $start, 'end' => $end];
        $end   = $parsed['end'] ?? $today;
        $start = $parsed['start'] ?? Carbon::parse($end)->subDays(6)->toDateString();
        if ($start > $end) [$start, $end] = [$end, $start];
        $clamped = (int) abs(Carbon::parse($start)->diffInDays(Carbon::parse($end))) + 1 > CPPController::TOTALS_MAX_DAYS;
        if ($clamped) $start = Carbon::parse($end)->subDays(CPPController::TOTALS_MAX_DAYS - 1)->toDateString();

        $dates = [];
        for ($d = Carbon::parse($end); $d->gte(Carbon::parse($start)); $d->subDay()) $dates[] = $d->format('Y-m-d');
        $days = (new HourlyTimeline($now, null, $team))->days($dates);

        $rows = [];
        $storedAt = null;
        foreach ($days as $d => $day) {
            // asof_hours (spec 297): the column "as of k:00" shows total[k − 1] while k ≤ asof_hours.
            $rows[] = ['date' => $d, 'label' => Carbon::parse($d)->format('M j D'), 'last_hour' => $day['last_hour'], 'asof_hours' => $day['asof_hours'], 'total' => $day['total']];
            if ($day['stored_at'] !== null && ($storedAt === null || $day['stored_at'] > $storedAt)) $storedAt = $day['stored_at'];
        }

        // A blocked or failing hourly sync shows: today's latest stored hour is more than 2 hours old (or nothing is
        // stored today once 02:00 has passed; the :10 runs store every hour that has spend).
        $todayIn = $today >= $start && $today <= $end;
        $todayAt = $todayIn ? ($days[$today]['stored_at'] ?? null) : null;
        $since   = $todayAt !== null ? Carbon::parse($todayAt, 'Asia/Manila') : $now->copy()->startOfDay();
        $stale   = $todayIn && $since->lt($now->copy()->subHours(CPPController::TOTALS_STALE_HOURS));

        return [
            'start'           => $start,
            'end'             => $end,
            'clamped'         => $clamped,
            'max_days'        => CPPController::TOTALS_MAX_DAYS,
            'hours'           => range(0, 23),
            'stored_at'       => $storedAt,
            'today'           => $todayIn ? $today : null,
            'today_stored_at' => $todayAt,
            'stale'           => $stale,
            'days'            => $rows,
        ];
    }
}
