<?php

namespace App\Services\SiteReads\Pages\MarketingSummary;

use App\Models\User;
use App\Services\OwnerPrivate\OwnerPrivateRead;
use App\Services\SiteReads\Pages\AsSiteUser;
use App\Services\SiteReads\Pages\PageRead;
use App\Services\SiteReads\Pages\PageReadLimits;
use App\Services\SiteReads\Pages\PageReadRefused;
use App\Support\Company;
use Closure;
use Illuminate\Http\Request;

/**
 * Spec 395: the Marketing Summary keys (/owner/private, the menu's "Marketing Summary"). Each runs the page's own code
 * (OwnerPrivateRead, the same methods the web pages call) as the site user on the page's own path and query, so its
 * role check, company view, caches and numbers are the page's. What a key adds is only: its parameter rules, a longest
 * range, and the 389 team scope on the rows (a page the person's teams don't hold is left out).
 */
abstract class MarketingSummaryRead implements PageRead, PageReadLimits
{
    public const NAV_PATH = '/owner/private';
    /** The longest date range a key reads, in days (the page itself has none; the API bounds the live database). */
    public const MAX_DAYS = 92;
    /** Spec 398: the key's time limit and row cap (each key sets its own; the 393 controller reads them as PageReadLimits). */
    public const LIMIT_MS = 4000;
    public const MAX_LIMIT_MS = 15000;
    public const ROW_CAP = 2000;

    /** @var (Closure(): float)|null milliseconds since an arbitrary start; tests replace the clock */
    public static ?Closure $clock = null;

    public function navPath(): string
    {
        return self::NAV_PATH;
    }

    public function maxRows(): int
    {
        return static::ROW_CAP;
    }

    public function limitMs(): int
    {
        return min(self::MAX_LIMIT_MS, max(1, static::LIMIT_MS));
    }

    /**
     * Spec 398: a key's read inside the 393 controller. The team pages arrive as names (393) and are matched here as page
     * keys (as 395 built them); a read that took longer than the key's limit in all is refused `too_slow`, never sent
     * (MySQL's limit doesn't stop a CREATE TEMPORARY TABLE ... AS SELECT, which the Daily Summary's page builds).
     */
    protected function timed(array $params, Closure $work): array
    {
        if (isset($params['_team_pages']) && is_array($params['_team_pages'])) {
            $params['_team_pages'] = array_values(array_unique(array_map(fn ($n) => Company::pageKey((string) $n), $params['_team_pages'])));
        } else {
            $params['_team_pages'] = null;
        }
        $now = self::$clock ?? fn (): float => hrtime(true) / 1e6;
        $started = $now();
        $data = $work($params);
        if ($now() - $started > $this->limitMs()) throw new PageReadRefused('too_slow');

        return $data;
    }

    /** start_date and end_date, both required, start <= end. */
    protected static function rangeRules(): array
    {
        return [
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ];
    }

    /** Refuses (`filters`) a range longer than MAX_DAYS. */
    protected static function checkRange(array $params): void
    {
        $days = (int) ((strtotime($params['end_date'] . ' 12:00:00 UTC') - strtotime($params['start_date'] . ' 12:00:00 UTC')) / 86400) + 1;
        if ($days < 1 || $days > static::MAX_DAYS) throw new PageReadRefused('filters');
    }

    /**
     * Runs $read on OwnerPrivateRead as $user, on the page's $path with $query.
     *
     * @param  Closure(OwnerPrivateRead, Request): mixed  $read
     */
    protected static function asPage(User $user, string $path, array $query, Closure $read): mixed
    {
        return AsSiteUser::run($user, $path, $query, fn (Request $r) => $read(app(OwnerPrivateRead::class), $r));
    }

    /** Whether the page (a name or key) is in the person's team pages (null: every page). */
    protected static function inTeam(?array $team, mixed $page): bool
    {
        return $team === null || in_array(Company::pageKey((string) $page), $team, true);
    }

    /** $rows without the pages outside the team ($field: the row's page name or key). */
    protected static function teamRows(?array $team, array $rows, string $field): array
    {
        if ($team === null) return $rows;

        return array_values(array_filter($rows, fn ($r) => is_array($r) && self::inTeam($team, $r[$field] ?? '')));
    }
}
