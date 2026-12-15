<?php

namespace App\Services\SiteReads\Pages\Checker1;

use App\Http\Controllers\Encoder\Checker1SettingsController;
use App\Models\User;
use App\Services\Checker1\Checker1IdleSummary;
use App\Services\SiteReads\Pages\PageQuery;
use App\Services\SiteReads\Pages\PageRead;
use App\Services\SiteReads\Pages\PageRefused;
use App\Services\SiteReads\Pages\SiteUser;
use App\Support\Company;
use Carbon\Carbon;

/**
 * Spec 394 key `checker1-idle-summary`: the Encoder Checker 1 Idle Summary (/encoder/checker_1/idle-summary), through
 * Checker1IdleSummary (the page's own range, spine, parsing and sorting): the timestamps per (user, PH date), the
 * thresholds and the shift window; the screen classifies the gaps as the page does.
 *
 * Bounded, unlike the web page's walk of every row: at most MAX_DAYS days; only orders whose ts_date is from
 * LOOKBACK_DAYS days before the range's start to its end (the ts_date index), read in id pages of CHUNK rows within
 * the read's time limit; past MAX_ROWS rows the answer says `capped`. A status change on an order older than that is
 * not counted (the web page counts it).
 */
final class Checker1IdleSummaryRead implements PageRead
{
    public const MAX_DAYS = 31;
    public const LOOKBACK_DAYS = 31;
    public const CHUNK = 2000;
    public const MAX_ROWS = 40000;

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

    /** Spec 398: as the person, in the spec 393 controller (refusals as PageReadRefused). */
    public function read(array $params, User $siteUser): array
    {
        return SiteUser::readAs($siteUser, fn () => $this->build($params, $siteUser));
    }

    private function build(array $params, User $siteUser): array
    {
        $tz = Checker1IdleSummary::TZ;
        [$startDate, $endDate] = Checker1IdleSummary::range($params['start'] ?? null, $params['end'] ?? null);
        $dates = Checker1IdleSummary::dates($startDate, $endDate);
        if (count($dates) > self::MAX_DAYS) throw new PageRefused('filters');

        $from = $startDate->copy()->subDays(self::LOOKBACK_DAYS)->startOfDay()->toDateTimeString();
        $to = $endDate->copy()->endOfDay()->toDateTimeString();
        $base = Checker1IdleSummary::rowsQuery($dates)->whereBetween('ts_date', [$from, $to]);
        SiteUser::narrow($base, 'PAGE', SiteUser::teamPages($siteUser, Company::current()));

        $byUserDate = [];
        $started = hrtime(true);
        $after = 0;
        $seen = 0;
        $capped = false;
        while (true) {
            $left = PageQuery::LIMIT_MS - (int) ((hrtime(true) - $started) / 1e6);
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

        return [
            'start' => $startDate->format('Y-m-d'),
            'end' => $endDate->format('Y-m-d'),
            'dates' => $dates,
            'pretty_dates' => array_map(fn ($d) => Carbon::parse($d, $tz)->format('M j'), $dates),
            'users' => array_map('strval', $users),
            // An object even when empty, keyed by user then date (JSON keeps numeric-looking names as keys).
            'by_user_date' => (object) $byUserDate,
            'thresholds' => Checker1SettingsController::loadThresholds(),
            'shift' => Checker1SettingsController::loadShift(),
            'orders_from' => substr($from, 0, 10),
            'capped' => $capped,
        ];
    }
}
