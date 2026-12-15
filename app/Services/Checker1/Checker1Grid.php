<?php

namespace App\Services\Checker1;

use App\Models\MacroOutput;
use App\Services\OrderEncode\OrderPages;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 394: the Checker 1 page's query (/encoder/checker_1), moved out of MacroOutputController::index so the web page
 * and the signed page read (Checker1Read) run the same code. Every step is the controller's, in the controller's order:
 * the day's rows of the user's company, then PAGE, then the checker filter; the counts; the status filter; the page list.
 */
final class Checker1Grid
{
    public const TZ = 'Asia/Manila';

    /** The columns the page selects (the web page adds has_pancake). */
    public const COLUMNS = [
        'id', 'FULL NAME', 'PHONE NUMBER', 'ADDRESS',
        'PROVINCE', 'CITY', 'BARANGAY', 'STATUS',
        'PAGE', 'TIMESTAMP', 'all_user_input',
        'HISTORICAL LOGS', 'APP SCRIPT CHECKER',
        'edited_full_name', 'edited_phone_number', 'edited_address',
        'edited_province', 'edited_city', 'edited_barangay',
        'ITEM_NAME', 'COD', 'edited_item_name', 'edited_cod',
        'status_logs', 'ts_date', 'fb_name',
        'SHOP DETAILS',
    ];

    /** The checker filter's choices (the page's Filter select). */
    public const CHECKERS = ['__CHECK__', '__TO_FIX__', '__BLANK__'];

    /** The status chips the page links to. */
    public const STATUS_FILTERS = ['PROCEED', 'CANNOT PROCEED', 'ODZ', 'BLANK', 'INCOMPLETE'];

    private static function wrap(string $col): string
    {
        return DB::getQueryGrammar()->wrap($col);
    }

    /** The rows of $date (Y-m-d) of the current company's pages: ts_date that day, or the legacy TIMESTAMP "d-m-Y". */
    public static function dayQuery(string $date)
    {
        $tz = self::TZ;
        $formattedDMY = Carbon::parse($date, $tz)->format('d-m-Y');

        // Detect ts_date type (date vs datetime/timestamp)
        $tsType = null;
        try {
            $tsType = Schema::getColumnType('macro_output', 'ts_date');
        } catch (\Throwable $e) {
            $tsType = null;
        }

        // ✅ Build base query (NO whereDate() para di mabagal); spec 368b: the user's company's pages
        return OrderPages::scope(MacroOutput::query(), 'PAGE')
            ->where(function ($q) use ($date, $formattedDMY, $tsType, $tz) {

                // A) ✅ Preferred: ts_date not null
                $q->where(function ($qq) use ($date, $tsType, $tz) {
                    $qq->whereNotNull('ts_date');

                    if ($tsType === 'date') {
                        $qq->where('ts_date', '=', $date);
                    } else {
                        $start = Carbon::parse($date, $tz)->startOfDay()->toDateTimeString();
                        $end   = Carbon::parse($date, $tz)->endOfDay()->toDateTimeString();
                        $qq->whereBetween('ts_date', [$start, $end]);
                    }
                });

                // B) ✅ Legacy fallback: ts_date null -> use TIMESTAMP like "%d-m-Y"
                $q->orWhere(function ($qq) use ($formattedDMY) {
                    $qq->whereNull('ts_date')
                        ->whereNotNull('TIMESTAMP')
                        ->where('TIMESTAMP', 'LIKE', "%{$formattedDMY}%");
                });
            });
    }

    /** The Page filter, then the checker filter (APP SCRIPT CHECKER: All / Check / To Fix / Blank). */
    public static function filter($baseQuery, mixed $page, mixed $checker): void
    {
        // ✅ Page filter
        if ($page !== null && $page !== '') {
            $baseQuery->where('PAGE', $page);
        }

        $CHECKER = self::wrap('APP SCRIPT CHECKER');

        if ($checker !== null && $checker !== '') {
            if ($checker === '__CHECK__') {
                $baseQuery->whereRaw("TRIM({$CHECKER}) = ?", ['✅']);

            } elseif ($checker === '__BLANK__') {
                $baseQuery->where(function ($q) use ($CHECKER) {
                    $q->whereNull('APP SCRIPT CHECKER')
                        ->orWhereRaw("TRIM({$CHECKER}) = ''");
                });

            } elseif ($checker === '__TO_FIX__') {
                $baseQuery->whereNotNull('APP SCRIPT CHECKER')
                    ->whereRaw("TRIM({$CHECKER}) <> ''")
                    ->whereRaw("TRIM({$CHECKER}) <> ?", ['✅']);
            }
        }
    }

    /**
     * INCOMPLETE = row has chat (all_user_input), STATUS is blank, AND may blank kahit isa sa FULL NAME / PHONE NUMBER /
     * ADDRESS / PROVINCE / CITY / BARANGAY. Used by AI Checker as its target set.
     */
    public static function incompleteCondition(): string
    {
        $STATUS     = self::wrap('STATUS');
        $FULLNAME   = self::wrap('FULL NAME');
        $PHONE      = self::wrap('PHONE NUMBER');
        $ADDR       = self::wrap('ADDRESS');
        $PROV       = self::wrap('PROVINCE');
        $CITY       = self::wrap('CITY');
        $BRGY       = self::wrap('BARANGAY');
        $ALLINPUT   = self::wrap('all_user_input');

        return "
            {$ALLINPUT} IS NOT NULL
            AND TRIM({$ALLINPUT}) <> ''
            AND ({$STATUS} IS NULL OR TRIM({$STATUS}) = '')
            AND (
                {$FULLNAME} IS NULL OR TRIM({$FULLNAME}) = ''
             OR {$PHONE}    IS NULL OR TRIM({$PHONE})    = ''
             OR {$ADDR}     IS NULL OR TRIM({$ADDR})     = ''
             OR {$PROV}     IS NULL OR TRIM({$PROV})     = ''
             OR {$CITY}     IS NULL OR TRIM({$CITY})     = ''
             OR {$BRGY}     IS NULL OR TRIM({$BRGY})     = ''
            )
        ";
    }

    /** The count chips (same filter as the records): one grouped statement. $limit wraps the SQL (the page read's time limit). */
    public static function counts($baseQuery, ?callable $limit = null): array
    {
        $STATUS = self::wrap('STATUS');
        $incompleteCondition = self::incompleteCondition();

        $q = (clone $baseQuery)->selectRaw("
            COUNT(*) as total,
            SUM(CASE WHEN {$STATUS} = 'PROCEED' THEN 1 ELSE 0 END) as proceed,
            SUM(CASE WHEN {$STATUS} = 'CANNOT PROCEED' THEN 1 ELSE 0 END) as cannot_proceed,
            SUM(CASE WHEN {$STATUS} = 'ODZ' THEN 1 ELSE 0 END) as odz,
            SUM(CASE WHEN {$STATUS} IS NULL OR {$STATUS} = '' THEN 1 ELSE 0 END) as blank,
            SUM(CASE WHEN {$incompleteCondition} THEN 1 ELSE 0 END) as incomplete
        ");
        $c = $limit === null ? $q->first() : ($limit($q)[0] ?? null);

        return [
            'TOTAL'          => (int) ($c->total ?? 0),
            'PROCEED'        => (int) ($c->proceed ?? 0),
            'CANNOT PROCEED' => (int) ($c->cannot_proceed ?? 0),
            'ODZ'            => (int) ($c->odz ?? 0),
            'BLANK'          => (int) ($c->blank ?? 0),
            'INCOMPLETE'     => (int) ($c->incomplete ?? 0),
        ];
    }

    /** The status chip's filter on the records. */
    public static function statusFilter($recordQuery, mixed $statusFilter): void
    {
        if ($statusFilter === null || $statusFilter === '') return;
        if ($statusFilter === 'BLANK') {
            $recordQuery->where(function ($q) {
                $q->whereNull('STATUS')->orWhere('STATUS', '');
            });
        } elseif ($statusFilter === 'INCOMPLETE') {
            // Rows na may chat pero may blank na address/name/phone — AI Checker target
            $recordQuery->whereRaw(self::incompleteCondition());
        } else {
            $recordQuery->where('STATUS', $statusFilter);
        }
    }

    /** The Page dropdown: the page names of the base query, sorted. */
    public static function pagesQuery($baseQuery)
    {
        return (clone $baseQuery)
            ->select('PAGE')
            ->whereNotNull('PAGE')
            ->distinct()
            ->orderBy('PAGE');
    }
}
