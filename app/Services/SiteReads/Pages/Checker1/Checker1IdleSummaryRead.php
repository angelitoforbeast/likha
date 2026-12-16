<?php

namespace App\Services\SiteReads\Pages\Checker1;

use App\Http\Controllers\Encoder\Checker1SettingsController;
use App\Models\User;
use App\Services\Checker1\Checker1IdleSummary;
use App\Services\OrderEncode\OrderPages;
use App\Services\SiteReads\Pages\PageQuery;
use App\Services\SiteReads\Pages\PageRead;
use App\Services\SiteReads\Pages\PageRefused;
use App\Services\SiteReads\Pages\PageReadLimits;
use App\Services\SiteReads\Pages\SiteUser;
use App\Support\Company;
use App\Support\IndexHint;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Spec 394 key `checker1-idle-summary`: the Encoder Checker 1 Idle Summary (/encoder/checker_1/idle-summary), through
 * Checker1IdleSummary (the page's own range, spine, parsing and sorting): the timestamps per (user, PH date), the
 * thresholds and the shift window; the screen classifies the gaps as the page does.
 *
 * Bounded, unlike the web page's walk of every row: at most MAX_DAYS days; only orders whose ts_date is from
 * LOOKBACK_DAYS days before the range's start to its end, in id order within the read's time limit; past MAX_ROWS rows
 * the answer says `capped`. A status change on an order older than that is not counted (the web page counts it).
 * Spec 410: the window's order ids come from the (ts_date, PAGE) index first, then the rows by id, ID_CHUNK at a time
 * (spec 394 read id pages of CHUNK rows from the table's first order on; MAX_ROWS is still a whole number of them).
 *
 * Spec 409: the default range (the last 7 days, no `start`/`end`) of the whole company (a reader with no team) is built
 * every 10 minutes by `checker1:idle-warm` (warm(): the same rows, the same code, its own time) and served from that
 * copy, with `copy_built_at` (Manila) saying when; on production the live read of it went over 4 s (every order of 38 days
 * whose status_logs holds one of the 7 dates). The idle times come from macro_output.status_logs, which staff_events'
 * checker.status events do not equal (a bulk status change and an import write status_logs, not an event; the log
 * names the person as written then), so the copy is of the same read, not a cheaper one. Any other range or a team's
 * reader reads live, as before (`copy_built_at` null). The read's limit is LIMIT_MS (12 s, spec 409; it was the 4 s default).
 */
final class Checker1IdleSummaryRead implements PageRead, PageReadLimits
{
    public const MAX_DAYS = 31;
    public const LOOKBACK_DAYS = 31;
    /** Spec 394's page of rows (before 410); the cap stays a whole number of them, as it was. */
    public const CHUNK = 2000;
    public const MAX_ROWS = 40000;

    /** Spec 410: order ids per statement of the rows (primary-key lookups). */
    public const ID_CHUNK = 5000;

    /** Spec 410: the index the window's order ids are read from (migration 2025_12_19_211727). */
    public const WINDOW_INDEX = 'macro_output_ts_date_page_idx';

    /** Spec 409: the read's time limit (all its statements), in ms. */
    public const LIMIT_MS = 12000;

    /** Spec 409: the warm job's time for the same read, in ms (it runs in the background). */
    public const WARM_LIMIT_MS = 120000;

    /** Spec 409: how long a copy is served: two missed warm runs and the page reads live again. */
    public const WARM_TTL = 1800;

    public function key(): string
    {
        return 'checker1-idle-summary';
    }

    public function navPath(): string
    {
        return '/encoder/checker_1/idle-summary';
    }

    public function rules(): array
    {
        return [
            'start' => ['required_with:end', 'date_format:Y-m-d'],
            'end' => ['required_with:start', 'date_format:Y-m-d'],
        ];
    }

    public function maxRows(): int
    {
        return 2000; // the default of every read (SitePageReadController)
    }

    public function limitMs(): int
    {
        return self::LIMIT_MS;
    }

    /** Spec 398: as the person, in the spec 393 controller (refusals as PageReadRefused). */
    public function read(array $params, User $siteUser): array
    {
        return SiteUser::readAs($siteUser, fn () => $this->build($params, $siteUser));
    }

    /** Spec 409: the copy's cache key for the current company. */
    public static function warmKey(): string
    {
        return 'checker1_idle_summary:default:v1:' . Company::current();
    }

    /**
     * Spec 409 (checker1:idle-warm): builds the default range's answer of the whole current company and keeps it
     * WARM_TTL. One build at a time per company (a lock); a build running already: `busy`. A failed or too slow build
     * keeps the copy there.
     *
     * @return array{ok: bool, busy: bool, rows: int, ms: int, error: ?string}
     */
    public static function warm(): array
    {
        $t = hrtime(true);
        $ms = fn () => (int) ((hrtime(true) - $t) / 1e6);
        $lock = Cache::lock(self::warmKey() . ':lock', 600);
        if (!$lock->get()) return ['ok' => true, 'busy' => true, 'rows' => 0, 'ms' => $ms(), 'error' => null];
        try {
            [$startDate, $endDate] = Checker1IdleSummary::range(null, null);
            $data = self::collectRange($startDate, $endDate, null, self::WARM_LIMIT_MS);
            Cache::put(self::warmKey(), [
                'start' => $startDate->format('Y-m-d'),
                'end' => $endDate->format('Y-m-d'),
                'built_at' => Carbon::now(Checker1IdleSummary::TZ)->format('Y-m-d H:i:s'),
                'data' => $data,
            ], self::WARM_TTL);

            return ['ok' => true, 'busy' => false, 'rows' => $data['seen'], 'ms' => $ms(), 'error' => null];
        } catch (\Throwable $e) {
            report($e);

            return ['ok' => false, 'busy' => false, 'rows' => 0, 'ms' => $ms(), 'error' => class_basename($e)];
        } finally {
            $lock->release();
        }
    }

    private function build(array $params, User $siteUser): array
    {
        $team = SiteUser::teamPages($siteUser, Company::current());
        [$startDate, $endDate] = Checker1IdleSummary::range($params['start'] ?? null, $params['end'] ?? null);
        $builtAt = null;
        $hit = !isset($params['start']) && !isset($params['end']) && $team === null ? Cache::get(self::warmKey()) : null;
        if (is_array($hit) && ($hit['start'] ?? null) === $startDate->format('Y-m-d') && ($hit['end'] ?? null) === $endDate->format('Y-m-d')) {
            $data = $hit['data'];
            $builtAt = (string) $hit['built_at'];
        } else {
            $data = self::collectRange($startDate, $endDate, $team, self::LIMIT_MS);
        }
        $tz = Checker1IdleSummary::TZ;
        $dates = Checker1IdleSummary::dates($startDate, $endDate);

        return [
            'start' => $startDate->format('Y-m-d'),
            'end' => $endDate->format('Y-m-d'),
            'dates' => $dates,
            'pretty_dates' => array_map(fn ($d) => Carbon::parse($d, $tz)->format('M j'), $dates),
            'users' => array_map('strval', $data['users']),
            // An object even when empty, keyed by user then date (JSON keeps numeric-looking names as keys).
            'by_user_date' => (object) $data['by_user_date'],
            'thresholds' => Checker1SettingsController::loadThresholds(),
            'shift' => Checker1SettingsController::loadShift(),
            'orders_from' => $data['orders_from'],
            'capped' => $data['capped'],
            'copy_built_at' => $builtAt,
        ];
    }

    /**
     * The rows' timestamps of a range (the read of spec 394, moved here unchanged): users, by_user_date, orders_from,
     * capped, seen (rows read). Over $limitMs: PageRefused('too_slow').
     *
     * @param list<string>|null $team
     * @return array{users: list<string>, by_user_date: array, orders_from: string, capped: bool, seen: int}
     */
    private static function collectRange(Carbon $startDate, Carbon $endDate, ?array $team, int $limitMs): array
    {
        $dates = Checker1IdleSummary::dates($startDate, $endDate);
        if (count($dates) > self::MAX_DAYS) throw new PageRefused('filters');

        $from = $startDate->copy()->subDays(self::LOOKBACK_DAYS)->startOfDay()->toDateTimeString();
        $to = $endDate->copy()->endOfDay()->toDateTimeString();
        $base = Checker1IdleSummary::rowsQuery($dates)->whereBetween('ts_date', [$from, $to]);
        SiteUser::narrow($base, 'PAGE', $team);

        $byUserDate = [];
        $started = hrtime(true);
        $left = function () use ($started, $limitMs): int {
            $left = $limitMs - (int) ((hrtime(true) - $started) / 1e6);
            if ($left < 1) throw new PageRefused('too_slow');

            return $left;
        };
        $seen = 0;
        $capped = false;
        // Spec 410: the rows are those of before (the same statement, `$base`), in id order, the first MAX_ROWS of them
        // and `capped` when there are that many (before: id pages of CHUNK rows, capped after the page that reached
        // MAX_ROWS; MAX_ROWS is a whole number of pages, so the same rows and the same flag). Before, each page was
        // `id > last ORDER BY id LIMIT CHUNK`, which MySQL ran along the primary key from the table's first order: the
        // first page read every older order (production: the whole table, 46 s for the warm build, the live read over
        // its 12 s). Now:
        // 1. candidateIds(): the ids of the company's orders of the ts_date window (and the team's pages) from the
        //    (ts_date, PAGE) index alone, with the company test of `$base` (OrderPages::scope) and the same team filter,
        //    so every row `$base` gives is among them; sorted;
        // 2. `$base` for ID_CHUNK of those ids at a time (primary-key lookups of the window's orders only), in id order.
        $ids = self::candidateIds($from, $to, $team, $left());
        foreach (array_chunk($ids, self::ID_CHUNK) as $chunk) {
            $rows = PageQuery::get((clone $base)->whereIntegerInRaw('id', $chunk)->orderBy('id'), $left());
            if ($rows === []) continue;
            if ($seen + count($rows) >= self::MAX_ROWS) {
                $rows = array_slice($rows, 0, self::MAX_ROWS - $seen);
                $capped = true;
            }
            Checker1IdleSummary::collect($rows, $startDate, $endDate, $byUserDate);
            $seen += count($rows);
            if ($capped) break;
        }
        [$users, $byUserDate] = Checker1IdleSummary::finish($byUserDate);

        return ['users' => $users, 'by_user_date' => $byUserDate, 'orders_from' => substr($from, 0, 10), 'capped' => $capped, 'seen' => $seen];
    }

    /**
     * Spec 410: the ids, ascending, of the current company's orders whose ts_date is in [$from, $to] (and on the team's
     * pages), from macro_output's (ts_date, PAGE) index (it holds the id too) with the company test of rowsQuery()
     * (OrderPages::scope: macro_output_pages by primary key, else the page name) and SiteUser::narrow: no order row is
     * read. On MySQL the statement names that index when it is there (MySQL would otherwise read the ts_date index and
     * each order's row for its PAGE).
     *
     * @param list<string>|null $team
     * @return list<int>
     */
    private static function candidateIds(string $from, string $to, ?array $team, int $limitMs): array
    {
        $q = OrderPages::scope(IndexHint::force(DB::table('macro_output'), 'macro_output', self::WINDOW_INDEX), 'PAGE')
            ->select('id')->whereBetween('ts_date', [$from, $to]);
        SiteUser::narrow($q, 'PAGE', $team);
        $ids = PageQuery::ids($q, $limitMs);
        sort($ids, SORT_NUMERIC);

        return $ids;
    }
}
