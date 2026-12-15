<?php

namespace App\Services\SiteReads\Pages;

use App\Http\Controllers\CPPController;
use App\Models\User;
use App\Services\MetaAds\CppTimelineData;
use Carbon\Carbon;

/**
 * Spec 396: the Hourly totals view of /ads_manager/cpp/timeline as a page read (key cpp_hourly_totals):
 * CppTimelineData::hourlyTotals, the page's own JSON; the page's own bound (a longer range is clamped to the 31 days
 * ending at `end`, `clamped` true) holds here too.
 */
final class CppHourlyTotalsRead implements PageRead
{
    public function __construct(private readonly CppTimelineData $timeline)
    {
    }

    public function key(): string
    {
        return 'cpp_hourly_totals';
    }

    public function navPath(): string
    {
        return '/ads_manager/cpp';
    }

    public function rules(): array
    {
        return [
            'start' => ['sometimes', 'string', 'date_format:Y-m-d'],
            'end' => ['sometimes', 'string', 'date_format:Y-m-d'],
        ];
    }

    public function read(array $params, User $siteUser): array
    {
        if (!CPPController::timelineRole($siteUser->employeeProfile?->role ?? '')) throw new PageReadRefused('actor');
        $data = $this->timeline->hourlyTotals($params['start'] ?? null, $params['end'] ?? null, Carbon::now('Asia/Manila'));

        return ['rows' => count($data['days']), 'data' => $data];
    }
}
