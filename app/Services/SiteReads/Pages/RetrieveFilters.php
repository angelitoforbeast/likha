<?php

namespace App\Services\SiteReads\Pages;

use App\Services\Pancake\Retrieve2Report;
use Carbon\Carbon;

/**
 * Spec 396: the filters of /pancake/retrieve2 for its page reads: the page's own parameters, checked strictly (real
 * Y-m-d dates, both or neither; at most 200 characters of text) and the range at most MAX_DAYS days.
 */
final class RetrieveFilters
{
    public const MAX_DAYS = 31;

    public const PRESETS = ['today', 'yesterday', 'last7', 'this_month', 'month'];

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'preset' => ['sometimes', 'string', 'in:' . implode(',', self::PRESETS)],
            'date_from' => ['required_with:date_to', 'string', 'date_format:Y-m-d'],
            'date_to' => ['required_with:date_from', 'string', 'date_format:Y-m-d'],
            'page_contains' => ['sometimes', 'string', 'max:200'],
            'name_contains' => ['sometimes', 'string', 'max:200'],
        ];
    }

    /**
     * The page's range and text filters, as Retrieve2Report settles them.
     *
     * @return array{preset: string, from: string, to: string, page: string, name: string}
     */
    public static function settle(Retrieve2Report $report, array $p): array
    {
        [$preset, $from, $to] = $report->range($p['preset'] ?? '', $p['date_from'] ?? null, $p['date_to'] ?? null);
        $days = (int) abs(Carbon::parse($from)->diffInDays(Carbon::parse($to))) + 1;
        if ($days > self::MAX_DAYS) throw new PageReadRefused('filters');

        return ['preset' => $preset, 'from' => $from, 'to' => $to,
            'page' => trim((string) ($p['page_contains'] ?? '')), 'name' => trim((string) ($p['name_contains'] ?? ''))];
    }
}
