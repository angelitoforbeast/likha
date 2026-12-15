<?php

namespace App\Services\SiteReads\Pages;

use Carbon\Carbon;

/** Spec 396: the timeline reads' range, as the page settles it, then bounded. */
final class CppTimelineDates
{
    /**
     * The page's defaults (the 7 days ending today, Manila), its swap of a reversed range, then at most $maxDays days
     * (more: 422 filters, never a silently shorter range).
     *
     * @return array{0: string, 1: string}
     */
    public static function range(?string $start, ?string $end, int $maxDays): array
    {
        $end ??= Carbon::now('Asia/Manila')->toDateString();
        $start ??= Carbon::parse($end)->subDays(6)->toDateString();
        if ($start > $end) [$start, $end] = [$end, $start];
        if ((int) Carbon::parse($start)->diffInDays(Carbon::parse($end)) + 1 > $maxDays) throw new PageReadRefused('filters');

        return [$start, $end];
    }
}
