<?php

namespace App\Services\SiteReads\Pages\Shipping;

use App\Services\SiteReads\Pages\PageReadRefused;
use Carbon\Carbon;

/**
 * Spec 397: the date range of the Hold reads. Both dates or neither; neither is the Hold page's own default (the 1st of
 * last month to today, Manila). from ≤ to and at most MAX_DAYS days: the pages have no limit (no range reads every hold
 * order), the read does.
 */
final class ShippingDates
{
    public const MAX_DAYS = 93;

    /** @return array{0: string, 1: string} */
    public static function range(array $params): array
    {
        $has = isset($params['from']) || isset($params['to']);
        if ($has && (!isset($params['from']) || !isset($params['to']))) throw new PageReadRefused('filters');
        if (!$has) {
            return [Carbon::now('Asia/Manila')->startOfMonth()->subMonth()->toDateString(), Carbon::now('Asia/Manila')->toDateString()];
        }
        [$from, $to] = [$params['from'], $params['to']];
        if ($from > $to) throw new PageReadRefused('filters');
        $days = (int) Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1;
        if ($days > self::MAX_DAYS) throw new PageReadRefused('filters');

        return [$from, $to];
    }

    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        return ['from' => ['bail', 'string', 'date_format:Y-m-d'], 'to' => ['bail', 'string', 'date_format:Y-m-d']];
    }
}
