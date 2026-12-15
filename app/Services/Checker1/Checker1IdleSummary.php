<?php

namespace App\Services\Checker1;

use App\Services\OrderEncode\OrderPages;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

/**
 * Spec 394: the Checker 1 Idle Summary's data (/encoder/checker_1/idle-summary), moved out of
 * Checker1IdleSummaryController so the web page and the signed page read build it with the same code: the range
 * (default the last 7 days, PH), the date spine, the rows whose status_logs may hold a date of the range, and the
 * timestamps per (user, PH date), sorted and deduped. The page classifies the gaps in the browser.
 */
final class Checker1IdleSummary
{
    public const TZ = 'Asia/Manila';

    /** @return array{0: Carbon, 1: Carbon} the range's first and last moment, the page's rules (swapped when reversed) */
    public static function range(?string $start, ?string $end): array
    {
        $tz = self::TZ;
        if ($start && $end) {
            $startDate = Carbon::parse($start, $tz)->startOfDay();
            $endDate   = Carbon::parse($end,   $tz)->endOfDay();
        } else {
            $today = Carbon::now($tz);
            $startDate = $today->copy()->subDays(6)->startOfDay();
            $endDate   = $today->copy()->endOfDay();
        }
        if ($startDate->gt($endDate)) {
            [$startDate, $endDate] = [$endDate->copy()->startOfDay(), $startDate->copy()->endOfDay()];
        }

        return [$startDate, $endDate];
    }

    /** @return list<string> Y-m-d of every day of the range (ascending) */
    public static function dates(Carbon $startDate, Carbon $endDate): array
    {
        $dates = [];
        $period = CarbonPeriod::create($startDate->copy()->startOfDay(), '1 day', $endDate->copy()->startOfDay());
        foreach ($period as $d) $dates[] = $d->format('Y-m-d');

        return $dates;
    }

    /** The rows (id, status_logs) of the current company whose status_logs likely contain a date of $dates. */
    public static function rowsQuery(array $dates)
    {
        // Pre-filter: only rows whose status_logs likely contain a date in range.
        // LIKE filter avoids parsing every row in the table; still parse to be safe.
        $dateLikePatterns = array_map(fn($d) => "%{$d}%", $dates);

        return OrderPages::scope(DB::table('macro_output'), 'PAGE') // spec 368b: the user's company's pages
            ->select(['id', 'status_logs'])
            ->whereNotNull('status_logs')
            ->whereRaw("COALESCE(status_logs, '') <> ''")
            ->where(function ($q) use ($dateLikePatterns) {
                foreach ($dateLikePatterns as $pat) {
                    $q->orWhere('status_logs', 'LIKE', $pat);
                }
            });
    }

    /** Adds the status-log timestamps of $rows inside the range to $byUserDate [user => [Y-m-d => [unix_ts, ...]]]. */
    public static function collect(iterable $rows, Carbon $startDate, Carbon $endDate, array &$byUserDate): void
    {
        $tz = self::TZ;
        foreach ($rows as $r) {
            $entries = self::parseStatusLogs((string)$r->status_logs);
            foreach ($entries as $e) {
                $ts = self::safeCarbon($e['ts'], $tz);
                if (!$ts) continue;
                if (!$ts->betweenIncluded($startDate, $endDate)) continue;
                $user = $e['user'];
                $dateKey = $ts->format('Y-m-d');
                $byUserDate[$user][$dateKey][] = $ts->getTimestamp();
            }
        }
    }

    /** @return array{0: list<string>, 1: array} the users (natural order) and $byUserDate with each list sorted, deduped */
    public static function finish(array $byUserDate): array
    {
        // Sort timestamps per (user, date) ASC for deterministic gap calculation.
        // Also dedupe identical timestamps (rare — same second double-clicks).
        foreach ($byUserDate as $user => &$days) {
            foreach ($days as $d => &$tsList) {
                $tsList = array_values(array_unique($tsList));
                sort($tsList);
            }
            unset($tsList);
        }
        unset($days);

        // Sort users naturally for the matrix display.
        $users = array_keys($byUserDate);
        sort($users, SORT_NATURAL | SORT_FLAG_CASE);

        return [$users, $byUserDate];
    }

    /**
     * Parse status_logs into [['ts' => string, 'user' => string], ...].
     * Supports BOTH:
     *   - New pipe format:  YYYY-MM-DD HH:MM:SS|user|VALUE
     *   - Legacy bracket:   [YYYY-MM-DD HH:MM:SS] user changed STATUS: ...
     */
    public static function parseStatusLogs(string $logs): array
    {
        if ($logs === '') return [];
        $logs = str_replace("\r\n", "\n", $logs);
        $lines = array_filter(array_map('trim', explode("\n", $logs)), fn($l) => $l !== '');
        if (empty($lines)) return [];

        $pipe   = '/^(?<ts>\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2})\|(?<user>[^|]+)\|/u';
        $legacy = '/^\[(?<ts>\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2})\]\s+(?<user>.*?)\s+changed\s+STATUS\b/i';

        $out = [];
        foreach ($lines as $line) {
            if (preg_match($pipe, $line, $m)) {
                $ts = trim($m['ts'] ?? '');
                $user = trim($m['user'] ?? '');
            } elseif (preg_match($legacy, $line, $m)) {
                $ts = trim($m['ts'] ?? '');
                $user = trim($m['user'] ?? '');
            } else {
                continue;
            }
            if ($ts === '' || $user === '') continue;
            $out[] = ['ts' => $ts, 'user' => $user];
        }
        return $out;
    }

    private static function safeCarbon(string $ts, string $tz): ?Carbon
    {
        try { return Carbon::parse($ts, $tz); }
        catch (\Throwable $e) { return null; }
    }
}
