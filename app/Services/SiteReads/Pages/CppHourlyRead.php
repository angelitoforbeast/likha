<?php

namespace App\Services\SiteReads\Pages;

use App\Http\Controllers\CPPController;
use App\Models\User;
use App\Services\MetaAds\CppTimelineData;
use App\Services\SiteRead\CppRead;
use Carbon\Carbon;

/**
 * Spec 396: the Hourly view of /ads_manager/cpp/timeline as a page read (key cpp_hourly): CppTimelineData::hourly, the
 * page's own JSON, for one date (default today). More than CppRead::MAX_PAGES pages: too_large.
 */
final class CppHourlyRead implements PageRead
{
    use CountsOwnRows;

    /** Spec 398: the 393 controller never cuts a list of this read (it refuses too_large itself). */
    public const ROWS = null;

    public function __construct(private readonly CppTimelineData $timeline)
    {
    }

    public function key(): string
    {
        return 'cpp_hourly';
    }

    public function navPath(): string
    {
        return '/ads_manager/cpp';
    }

    public function rules(): array
    {
        return ['date' => ['sometimes', 'string', 'date_format:Y-m-d']];
    }

    /** Spec 398: in the 393 controller, the data with its own row count (CountsOwnRows). */
    public function read(array $params, User $siteUser): array
    {
        return self::unwrap($this->build($params, $siteUser));
    }

    private function build(array $params, User $siteUser): array
    {
        if (!CPPController::timelineRole($siteUser->employeeProfile?->role ?? '')) throw new PageReadRefused('actor');
        $now = Carbon::now('Asia/Manila');
        // Spec 411 amendment 1: the person's team pages (null: every page).
        $day = $this->timeline->hourly($params['date'] ?? $now->toDateString(), $now, $params['_team_pages'] ?? null);
        if (count($day['pages']) > CppRead::MAX_PAGES) throw new PageReadRefused('too_large');

        return ['rows' => count($day['pages']), 'data' => $day];
    }
}
