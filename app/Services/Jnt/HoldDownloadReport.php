<?php

namespace App\Services\Jnt;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 397: the /jnt/hold/download list and its CSV export, moved here unchanged from JntHoldDownloadController so the
 * page and the bot's signed read (key `hold-download`, and its export) compute them with the same statements.
 */
class HoldDownloadReport
{
    private const MO_TABLE       = 'macro_output';
    private const FJ_TABLE       = 'from_jnts';
    private const MO_WAYBILL_COL = 'waybill';
    private const FJ_WAYBILL_COL = 'waybill_number';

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
     * Build the base HOLD query: macro_output rows that have a waybill
     * but no matching record in from_jnts.
     * Always filtered to STATUS = 'PROCEED' only.
     */
    private function holdBaseQuery(string $driver, string $co)
    {
        $mo = self::MO_TABLE . ' as mo';
        $fj = self::FJ_TABLE . ' as fj';

        // Spec 368b: only the orders of $co's pages (one company: no clause). Spec 409: with more than one company through
        // OrderPages::scopeJoin (macro_output_pages joined by primary key, the company test at the top level), not scope()'s
        // two subqueries per order inside an OR (production: MySQL then took the STATUS index over ts_date). One company:
        // scope(), the SQL as before.
        return \App\Services\SiteReads\Pages\TeamFilter::sql(\App\Services\OrderEncode\OrderPages::scopeJoin(DB::table($mo), 'mo.PAGE', $co), 'mo.PAGE', $this->teamPages)
            ->leftJoin($fj, 'fj.' . self::FJ_WAYBILL_COL, '=', 'mo.' . self::MO_WAYBILL_COL)
            ->whereNull('fj.' . self::FJ_WAYBILL_COL)
            ->whereRaw("NULLIF(TRIM(mo." . self::MO_WAYBILL_COL . "), '') IS NOT NULL")
            ->where('mo.STATUS', 'PROCEED');
    }

    /**
     * Apply common filters (date range via ts_date, page, search) to the query.
     */
    private function applyFilters($query, Request $request, string $driver): array
    {
        $likeOp = $driver === 'pgsql' ? 'ILIKE' : 'LIKE';

        // Quoted column refs
        $moItemRef    = $driver === 'pgsql' ? 'mo."ITEM_NAME"' : 'mo.`ITEM_NAME`';
        $moWaybillRef = $driver === 'pgsql' ? 'mo."waybill"' : 'mo.`waybill`';
        $moPageRef    = $driver === 'pgsql' ? 'mo."PAGE"' : 'mo.`PAGE`';
        $moFullRef    = $driver === 'pgsql' ? 'mo."FULL NAME"' : 'mo.`FULL NAME`';

        // --- Date range filter using ts_date ---
        $rangeSta = null;
        $rangeEnd = null;

        $dateRange = trim((string) $request->input('date_range', ''));
        if ($dateRange !== '') {
            $parts = preg_split('/\s+to\s+/i', $dateRange);
            $rangeSta = trim($parts[0] ?? '');
            $rangeEnd = trim($parts[1] ?? $parts[0] ?? '');
        }

        // Also accept start/end params directly
        if (!$rangeSta) $rangeSta = $request->input('start');
        if (!$rangeEnd) $rangeEnd = $request->input('end');

        if ($rangeSta && $rangeEnd) {
            // Detect ts_date column type
            $tsType = null;
            try {
                $tsType = Schema::getColumnType('macro_output', 'ts_date');
            } catch (\Throwable $e) {
                $tsType = null;
            }

            if ($tsType === 'date') {
                $query->whereNotNull('mo.ts_date')
                      ->whereBetween('mo.ts_date', [$rangeSta, $rangeEnd]);
            } else {
                $startDt = Carbon::parse($rangeSta)->startOfDay()->toDateTimeString();
                $endDt   = Carbon::parse($rangeEnd)->endOfDay()->toDateTimeString();
                $query->whereNotNull('mo.ts_date')
                      ->whereBetween('mo.ts_date', [$startDt, $endDt]);
            }
        }

        // Page filter
        $page = trim((string) $request->input('PAGE', ''));
        if ($page !== '') {
            $query->where('mo.PAGE', $page);
        }

        // Search
        $q = trim((string) $request->input('q', ''));
        if ($q !== '') {
            $query->where(function ($w) use ($q, $likeOp, $moItemRef, $moWaybillRef, $moPageRef, $moFullRef) {
                $w->whereRaw("$moItemRef $likeOp ?", ["%{$q}%"])
                  ->orWhereRaw("$moWaybillRef $likeOp ?", ["%{$q}%"])
                  ->orWhereRaw("$moPageRef $likeOp ?", ["%{$q}%"])
                  ->orWhereRaw("$moFullRef $likeOp ?", ["%{$q}%"]);
            });
        }

        return [$rangeSta, $rangeEnd, $q, $page];
    }

    /**
     * Apply only date and search filters (no page filter).
     * Used to build the pages dropdown so all pages remain visible.
     */
    private function applyDateAndSearchOnly($query, Request $request, string $driver): void
    {
        $likeOp = $driver === 'pgsql' ? 'ILIKE' : 'LIKE';
        $moItemRef    = $driver === 'pgsql' ? 'mo."ITEM_NAME"' : 'mo.`ITEM_NAME`';
        $moWaybillRef = $driver === 'pgsql' ? 'mo."waybill"' : 'mo.`waybill`';
        $moPageRef    = $driver === 'pgsql' ? 'mo."PAGE"' : 'mo.`PAGE`';
        $moFullRef    = $driver === 'pgsql' ? 'mo."FULL NAME"' : 'mo.`FULL NAME`';

        // Date range
        $rangeSta = null;
        $rangeEnd = null;
        $dateRange = trim((string) $request->input('date_range', ''));
        if ($dateRange !== '') {
            $parts = preg_split('/\s+to\s+/i', $dateRange);
            $rangeSta = trim($parts[0] ?? '');
            $rangeEnd = trim($parts[1] ?? $parts[0] ?? '');
        }
        if (!$rangeSta) $rangeSta = $request->input('start');
        if (!$rangeEnd) $rangeEnd = $request->input('end');

        if ($rangeSta && $rangeEnd) {
            $tsType = null;
            try { $tsType = Schema::getColumnType('macro_output', 'ts_date'); } catch (\Throwable $e) {}
            if ($tsType === 'date') {
                $query->whereNotNull('mo.ts_date')->whereBetween('mo.ts_date', [$rangeSta, $rangeEnd]);
            } else {
                $startDt = Carbon::parse($rangeSta)->startOfDay()->toDateTimeString();
                $endDt   = Carbon::parse($rangeEnd)->endOfDay()->toDateTimeString();
                $query->whereNotNull('mo.ts_date')->whereBetween('mo.ts_date', [$startDt, $endDt]);
            }
        }

        // Search only (no page filter)
        $q = trim((string) $request->input('q', ''));
        if ($q !== '') {
            $query->where(function ($w) use ($q, $likeOp, $moItemRef, $moWaybillRef, $moPageRef, $moFullRef) {
                $w->whereRaw("$moItemRef $likeOp ?", ["%{$q}%"])
                  ->orWhereRaw("$moWaybillRef $likeOp ?", ["%{$q}%"])
                  ->orWhereRaw("$moPageRef $likeOp ?", ["%{$q}%"])
                  ->orWhereRaw("$moFullRef $likeOp ?", ["%{$q}%"]);
            });
        }
    }


    /**
     * The hold orders list page's data (view jnt.hold-download). $pageNo: the list page; null = the request's `page`, as
     * the paginator reads it.
     *
     * @return array<string, mixed>
     */
    public function page(Request $request, ?int $pageNo = null): array
    {
        $driver = DB::getDriverName();
        $query  = $this->holdBaseQuery($driver, \App\Support\Company::current());

        [$rangeSta, $rangeEnd, $q, $page] = $this->applyFilters($query, $request, $driver);

        // Spec 409: the total and the pages dropdown from ONE statement grouped by page (date and search filters only, as
        // the dropdown always was, so every page stays in it), where 397 sent a count, a DISTINCT of the pages and the
        // paginator's own count. Per page: its hold orders (c); whether the page is listed (not NULL, not '': the dropdown's
        // filter, compared by the database); with a page filter, its orders on that page (on_page: `mo.PAGE = ?`, the list's
        // own filter, compared by the database). The total: SUM(on_page) with a page filter, else SUM(c), the count of before.
        $pageRef = $driver === 'pgsql' ? 'mo."PAGE"' : 'mo.`PAGE`';
        $pagesQuery = $this->holdBaseQuery($driver, \App\Support\Company::current());
        $this->applyDateAndSearchOnly($pagesQuery, $request, $driver);
        // With a date range, on MySQL the ts_date index (spec 393's TsDateIndex): the statement reads every hold order of the
        // range, and MySQL's own choice was the STATUS index (STATUS = 'PROCEED' is most of the table; local MySQL 8.4,
        // 3.4 M orders: 3.1 s on STATUS, see the 409 result). The list below keeps its plan (its newest 100 by id).
        if ($rangeSta && $rangeEnd) \App\Services\SiteReads\Pages\Reports\TsDateIndex::force($pagesQuery);
        $groups = $pagesQuery
            ->selectRaw("$pageRef as page, COUNT(*) as c, MAX(CASE WHEN $pageRef != '' THEN 1 ELSE 0 END) as listed"
                . ($page !== '' ? ", SUM(CASE WHEN $pageRef = ? THEN 1 ELSE 0 END) as on_page" : ''), $page !== '' ? [$page] : [])
            ->groupBy('mo.PAGE')
            ->orderBy('mo.PAGE')
            ->get();
        $totalHolds = (int) $groups->sum(fn ($g) => (int) ($page !== '' ? $g->on_page : $g->c));
        $pages = $groups->filter(fn ($g) => (int) $g->listed === 1)->pluck('page')->values();

        // Select columns for display
        $moFullRef  = $driver === 'pgsql' ? 'mo."FULL NAME"' : 'mo.`FULL NAME`';
        $moPhoneRef = $driver === 'pgsql' ? 'mo."PHONE NUMBER"' : 'mo.`PHONE NUMBER`';

        $records = $query->select([
                'mo.id',
                DB::raw("$moFullRef as full_name"),
                DB::raw("$moPhoneRef as phone_number"),
                'mo.ADDRESS as address',
                'mo.PROVINCE as province',
                'mo.CITY as city',
                'mo.BARANGAY as barangay',
                'mo.STATUS as status',
                'mo.PAGE as page',
                'mo.TIMESTAMP as timestamp',
                'mo.ts_date',
                'mo.ITEM_NAME as item_name',
                'mo.COD as cod',
                'mo.waybill as waybill',
            ])
            ->orderByDesc('mo.id')
            // Spec 409: the total above is the paginator's count (the same filters), so it does not count again.
            ->paginate(100, ['*'], 'page', $pageNo, $totalHolds)
            ->withQueryString();

        return compact(
            'records', 'pages', 'totalHolds',
            'rangeSta', 'rangeEnd', 'q', 'page'
        );
    }


    /**
     * The hold orders export: the file name and the CSV, or null when nothing matches. $cap (the bot's read): at most
     * that many rows, else PageReadRefused too_large; null = the page, no limit.
     *
     * @return array{filename: string, content: string}|null
     */
    public function csv(Request $request, ?int $cap = null): ?array
    {
        $driver = DB::getDriverName();
        $query  = $this->holdBaseQuery($driver, \App\Support\Company::current());

        [$rangeSta, $rangeEnd, $q, $page] = $this->applyFilters($query, $request, $driver);

        $moFullRef  = $driver === 'pgsql' ? 'mo."FULL NAME"' : 'mo.`FULL NAME`';
        $moPhoneRef = $driver === 'pgsql' ? 'mo."PHONE NUMBER"' : 'mo.`PHONE NUMBER`';

        $records = $query->select([
                DB::raw("$moFullRef as full_name"),
                DB::raw("$moPhoneRef as phone_number"),
                'mo.ADDRESS as address',
                'mo.PROVINCE as province',
                'mo.CITY as city',
                'mo.BARANGAY as barangay',
                'mo.ITEM_NAME as item_name',
                'mo.COD as cod',
                'mo.waybill as waybill',
                'mo.fb_name as fb_name',
            ])
            ->orderByDesc('mo.id')
            ->when($cap !== null, fn ($b) => $b->limit($cap + 1))
            ->get();

        if ($records->isEmpty()) {
            return null;
        }
        if ($cap !== null && $records->count() > $cap) {
            throw new \App\Services\SiteReads\Pages\PageReadRefused('too_large');
        }

        // Build CSV with same template as encoder/checker_1
        $handle = fopen('php://temp', 'w+');

        // Load template header rows
        $templatePath = resource_path('templates/exptemplete.xls');
        if (file_exists($templatePath)) {
            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($templatePath);
            $sheet = $spreadsheet->getActiveSheet();
            $templateData = $sheet->rangeToArray('A1:N8', null, true, true, false);
            foreach ($templateData as $row) {
                fputcsv($handle, $row);
            }
        } else {
            fputcsv($handle, [
                'FULL NAME', 'PHONE NUMBER', 'ADDRESS', 'PROVINCE', 'CITY', 'BARANGAY',
                'SERVICE', 'ITEM NAME', 'WEIGHT', 'CATEGORY', 'VALUE', 'COD', 'REMARKS', 'FB NAME'
            ]);
        }

        $UP = function ($v) {
            $s = is_null($v) ? '' : (string) $v;
            $s = trim($s);
            return $s === '' ? '' : mb_strtoupper($s, 'UTF-8');
        };

        foreach ($records as $row) {
            $fullName = $UP($row->full_name ?? '');
            $address  = $UP($row->address ?? '');
            $prov     = $UP($row->province ?? '');
            $city     = $UP($row->city ?? '');
            $brgy     = $UP($row->barangay ?? '');
            $fbName   = $UP($row->fb_name ?? '');
            $phone    = trim((string) ($row->phone_number ?? ''));
            $cod      = trim((string) ($row->cod ?? ''));
            $colH     = $UP($row->item_name ?? '');
            $colJ     = $colH ? strtok($colH, ' ') : '';

            fputcsv($handle, [
                $fullName,   // A
                $phone,      // B
                $address,    // C
                $prov,       // D
                $city,       // E
                $brgy,       // F
                'EZ',        // G
                $colH,       // H
                '0.5',       // I
                $colJ,       // J
                '549',       // K
                $cod,        // L
                $colH,       // M
                $fbName,     // N
            ]);
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        $datePart = $rangeSta ?? now()->format('Y-m-d');
        $timePart = now()->format('H-i-s');
        $pagePart = $page !== '' ? preg_replace('/[^a-zA-Z0-9_]/', '_', $page) : 'AllPages';
        $filename = "HOLD_{$pagePart}_{$datePart}_{$timePart}.csv";

        return ['filename' => $filename, 'content' => $content];
    }
}
