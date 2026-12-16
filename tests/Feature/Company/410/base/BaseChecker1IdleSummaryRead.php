<?php

namespace Tests\Feature\Company\S410\Base;

// Spec 410 test reference: app/Services/SiteReads/Pages/Checker1/Checker1IdleSummaryRead.php as on d3abd4b1 (the code before 410), class renamed; only for comparing numbers.

use App\Http\Controllers\Encoder\Checker1SettingsController;
use App\Models\User;
use App\Services\Checker1\Checker1IdleSummary;
use App\Services\SiteReads\Pages\PageQuery;
use App\Services\SiteReads\Pages\PageRead;
use App\Services\SiteReads\Pages\PageRefused;
use App\Services\SiteReads\Pages\PageReadLimits;
use App\Services\SiteReads\Pages\SiteUser;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Spec 394 key `checker1-idle-summary`: the Encoder Checker 1 Idle Summary (/encoder/checker_1/idle-summary), through
 * Checker1IdleSummary (the page's own range, spine, parsing and sorting): the timestamps per (user, PH date), the
 * thresholds and the shift window; the screen classifies the gaps as the page does.
 *
 * Bounded, unlike the web page's walk of every row: at most MAX_DAYS days; only orders whose ts_date is from
 * LOOKBACK_DAYS days before the range's start to its end (the ts_date index), read in id pages of CHUNK rows within
 * the read's time limit; past MAX_ROWS rows the answer says `capped`. A status change on an order older than that is
 * not counted (the web page counts it).
 *
 * Spec 409: the default range (the last 7 days, no `start`/`end`) of the whole company (a reader with no team) is built
 * every 10 minutes by `checker1:idle-warm` (warm(): the same rows, the same code, its own time) and served from that
 * copy, with `copy_built_at` (Manila) saying when; on production the live read of it went over 4 s (every order of 38 days
 * whose status_logs holds one of the 7 dates). The idle times come from macro_output.status_logs, which staff_events'
 * checker.status events do not equal (a bulk status change and an import write status_logs, not an event; the log
 * names the person as written then), so the copy is of the same read, not a cheaper one. Any other range or a team's
 * reader reads live, as before (`copy_built_at` null). The read's limit is LIMIT_MS (12 s, spec 409; it was the 4 s default).
 */
final class BaseChecker1IdleSummaryRead implements PageRead, PageReadLimits
{
    public const MAX_DAYS = 31;
    public const LOOKBACK_DAYS = 31;
    public const CHUNK = 2000;
    public const MAX_ROWS = 40000;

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
        $after = 0;
        $seen = 0;
        $capped = false;
        while (true) {
            $left = $limitMs - (int) ((hrtime(true) - $started) / 1e6);
            if ($left < 1) throw new PageRefused('too_slow');
            $rows = PageQuery::get((clone $base)->where('id', '>', $after)->orderBy('id')->limit(self::CHUNK), $left);
            if ($rows === []) break;
            Checker1IdleSummary::collect($rows, $startDate, $endDate, $byUserDate);
            $seen += count($rows);
            $after = (int) end($rows)->id;
            if (count($rows) < self::CHUNK) break;
            if ($seen >= self::MAX_ROWS) {
                $capped = true;
                break;
            }
        }
        [$users, $byUserDate] = Checker1IdleSummary::finish($byUserDate);

        return ['users' => $users, 'by_user_date' => $byUserDate, 'orders_from' => substr($from, 0, 10), 'capped' => $capped, 'seen' => $seen];
    }
}
