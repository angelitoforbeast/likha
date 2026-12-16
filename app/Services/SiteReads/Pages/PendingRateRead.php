<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;
use App\Services\SiteReads\Pages\Reports\PendingRateReport;
use Carbon\Carbon;

/**
 * Spec 393: /encoder/pending-rate for the bot (key pending-rate). The page's filters: start and end date, each defaulting
 * to the last 7 days with today, reversed dates swapped as the page does. The page has no longest range; the read allows
 * MAX_DAYS. Rows per order date, oldest first, and the page's TOTAL line with its two rates (percent, unrounded).
 */
final class PendingRateRead implements PageRead, PageReadLimits
{
    /** 31: at live volume (about 13,000 orders a day) 31 days is about 1.8 s on the ts_date index (spec 393 result). */
    public const MAX_DAYS = 31;

    public function key(): string
    {
        return 'pending-rate';
    }

    public function navPath(): string
    {
        return '/encoder/pending-rate';
    }

    public function rules(): array
    {
        return [
            'start_date' => ['sometimes', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'date_format:Y-m-d'],
        ];
    }

    public function maxRows(): int
    {
        return self::MAX_DAYS;
    }

    public function limitMs(): int
    {
        return 4000;
    }

    public function read(array $params, User $siteUser): array
    {
        // The page's defaults: the 7 days ending today, in the app's time zone.
        $tz = config('app.timezone', 'Asia/Manila');
        $end = Carbon::today($tz);
        $startObj = Carbon::parse($params['start_date'] ?? $end->copy()->subDays(6)->toDateString(), $tz)->startOfDay();
        $endObj = Carbon::parse($params['end_date'] ?? $end->toDateString(), $tz)->startOfDay();
        if ($startObj->gt($endObj)) [$startObj, $endObj] = [$endObj, $startObj];
        if ((int) round($startObj->diffInDays($endObj)) + 1 > self::MAX_DAYS) throw new PageReadRefused('filters');

        $rows = [];
        $sum = ['proceed' => 0, 'cannot_proceed' => 0, 'odz' => 0, 'blank' => 0, 'total' => 0];
        foreach (PendingRateReport::rows($startObj->toDateString(), $endObj->toDateString(), $params['_team_pages'] ?? null, true) as $r) {
            $rows[] = ['date' => substr((string) $r->ts_date, 0, 10), 'proceed' => $r->proceed, 'cannot_proceed' => $r->cannot_proceed, 'odz' => $r->odz,
                'blank' => $r->blank, 'total' => $r->total, 'pending_rate' => (float) $r->pending_rate, 'total_pending_rate' => (float) $r->total_pending_rate];
            foreach ($sum as $k => $v) $sum[$k] = $v + $r->{$k};
        }
        // The page's TOTAL line (its tfoot).
        $sum['pending_rate'] = $sum['total'] > 0 ? ($sum['cannot_proceed'] / $sum['total']) * 100 : 0.0;
        $sum['total_pending_rate'] = $sum['total'] > 0 ? (($sum['cannot_proceed'] + $sum['odz']) / $sum['total']) * 100 : 0.0;

        return ['start_date' => $startObj->toDateString(), 'end_date' => $endObj->toDateString(), 'rows' => $rows, 'total' => $sum];
    }
}
