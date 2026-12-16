<?php

namespace App\Services\SiteReads\Pages\Reports;

use App\Models\DownloadedMacroOutputLog;
use App\Models\MacroOutput;
use App\Services\SiteReads\Pages\PageReadRefused;
use App\Services\SiteReads\Pages\TeamFilter;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * /encoder/summary's numbers (MacroOutputController@summary), moved here in spec 393 so the page and the bot's page read
 * (OrderSummaryRead) use one query. Per order date and page: the counts by status, the latest download, the waybills
 * matched and scanned; and the totals. The page's own behaviour is pinned by OrderPagesPinTest.
 *
 * The download logs are read for the range's dates only (the page read the whole table and used only those dates).
 */
final class OrderSummaryReport
{
    /**
     * @param  list<string>|null  $teamPages  spec 389 team scope (page read only); null = every page
     * @param  int|null  $cap  the page read's cap on order rows (more: too_large); null = none (the page)
     * @return array{summary: array<string, array<string, array>>, totalCounts: array<string, int>}
     */
    public static function build(Carbon $startDate, Carbon $endDate, ?string $page, ?array $teamPages = null, ?int $cap = null): array
    {
        // Gumawa ng list ng mga araw sa range
        $dateMapDMYtoYMD = []; // '01-07-2025' => '2025-07-01'
        $cursor = $startDate->copy();
        while ($cursor->lte($endDate)) {
            $dateMapDMYtoYMD[$cursor->format('d-m-Y')] = $cursor->format('Y-m-d');
            $cursor->addDay();
        }

        // ✅ Query: MacroOutput rows lang na may PAGE at sakop ng piniling dates. Sa ts_date (may index; pinupunan ng
        // trigger mula sa petsa ng TIMESTAMP), hindi sa TIMESTAMP LIKE "%d-m-Y" na binabasa ang buong table bawat bukas.
        $query = \App\Services\OrderEncode\OrderPages::scope(MacroOutput::query(), 'PAGE') // spec 368b: the user's company's pages
            ->whereNotNull('PAGE')
            ->whereBetween('ts_date', [$startDate->toDateString(), $endDate->toDateString()]);

        // (Optional) filter per PAGE:
        if ($page !== null && $page !== '') {
            $query->where('PAGE', $page);
        }
        TeamFilter::sql($query, 'PAGE', $teamPages);

        // Piliin lang yung kailangan sa summary
        $query->select('TIMESTAMP', 'PAGE', 'STATUS', 'waybill');
        if ($cap !== null) $query->limit($cap + 1);
        $records = $query->toBase()->get();
        if ($cap !== null && $records->count() > $cap) throw new PageReadRefused('too_large');

        $summary = [];
        $totalCounts = [
            'PROCEED'           => 0,
            'CANNOT PROCEED'    => 0,
            'ODZ'               => 0,
            'BLANK'             => 0,
            'TOTAL'             => 0,
            'MATCHED_WAYBILLS'  => 0,
            'SCANNED_WAYBILLS'  => 0,
        ];

        // ✅ I-track lahat ng waybills sa filtered records para i-limit yung from_jnts query
        $allWaybillSet = []; // associative: waybill => true

        foreach ($records as $record) {
            // TIMESTAMP example: "00:03 01-07-2025"
            $parts = explode(' ', (string) $record->TIMESTAMP);
            $dateDMY = $parts[1] ?? null;
            if (!$dateDMY) continue;

            if (!isset($dateMapDMYtoYMD[$dateDMY])) continue;

            $formattedDate = $dateMapDMYtoYMD[$dateDMY]; // 'Y-m-d'
            $status = $record->STATUS ?: 'BLANK';
            $pageName = $record->PAGE;

            if (!isset($summary[$formattedDate])) $summary[$formattedDate] = [];

            if (!isset($summary[$formattedDate][$pageName])) {
                $summary[$formattedDate][$pageName] = [
                    'PROCEED'          => 0,
                    'CANNOT PROCEED'   => 0,
                    'ODZ'              => 0,
                    'BLANK'            => 0,
                    'TOTAL'            => 0,
                    'WAYBILLS'         => [],
                    'downloaded_by'    => null,
                    'downloaded_at'    => null,
                    'SCANNED_WAYBILLS' => 0,
                    'MATCHED_WAYBILLS' => 0,
                ];
            }

            if (!isset($summary[$formattedDate][$pageName][$status])) {
                $summary[$formattedDate][$pageName][$status] = 0;
            }

            $summary[$formattedDate][$pageName][$status]++;
            $summary[$formattedDate][$pageName]['TOTAL']++;

            if (!isset($totalCounts[$status])) $totalCounts[$status] = 0;
            $totalCounts[$status]++;
            $totalCounts['TOTAL']++;

            if (!empty($record->waybill)) {
                $wb = (string) $record->waybill;
                $summary[$formattedDate][$pageName]['WAYBILLS'][] = $wb;
                $allWaybillSet[$wb] = true;
            }
        }

        // Sort page names alphabetically inside each date group
        foreach ($summary as &$pages) {
            ksort($pages);
        }
        unset($pages);

        // ✅ Fetch download logs grouped by date+page (only the range's dates: the only keys looked up below)
        $logs = $summary === [] ? collect() : DownloadedMacroOutputLog::query()
            ->select('timestamp', 'page', 'downloaded_by', 'downloaded_at')
            ->whereIn('timestamp', array_keys($summary))
            ->get()
            ->groupBy(fn ($log) => $log->timestamp . '|' . $log->page);

        // ✅ Limit from_jnts query to waybills lang na nasa summary date range
        $existingWaybillSet = [];

        if (!empty($allWaybillSet)) {
            // Spec 393 review: in chunks of 1,000, under MySQL's 65,535 placeholders per statement and small enough for a
            // range lookup on the waybill index (with 10,000 at once MySQL read the whole index: 0.6 s per chunk on 840,000 rows).
            foreach (array_chunk(array_keys($allWaybillSet), 1000) as $chunk) {
                foreach (DB::table('from_jnts')->whereIn('waybill_number', $chunk)->pluck('waybill_number') as $wb) {
                    $existingWaybillSet[(string) $wb] = true;
                }
            }
        }

        // Attach downloaded_by, downloaded_at, and waybill counts per (date,page)
        foreach ($summary as $date => &$pages) {
            foreach ($pages as $pageName => &$counts) {
                $key = $date . '|' . $pageName;
                $latestLog = $logs->has($key)
                    ? $logs[$key]->sortByDesc('downloaded_at')->first()
                    : null;

                $counts['downloaded_by'] = $latestLog->downloaded_by ?? null;
                $counts['downloaded_at'] = $latestLog->downloaded_at ?? null;

                $waybills = $counts['WAYBILLS'] ?? [];

                $matched = count($waybills);
                $counts['MATCHED_WAYBILLS'] = $matched;
                $totalCounts['MATCHED_WAYBILLS'] += $matched;

                $scanned = 0;
                foreach ($waybills as $wb) {
                    if (isset($existingWaybillSet[$wb])) $scanned++;
                }
                $counts['SCANNED_WAYBILLS'] = $scanned;
                $totalCounts['SCANNED_WAYBILLS'] += $scanned;
            }
            unset($counts);
        }
        unset($pages);

        return ['summary' => $summary, 'totalCounts' => $totalCounts];
    }
}
