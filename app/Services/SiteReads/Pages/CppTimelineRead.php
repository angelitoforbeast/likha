<?php

namespace App\Services\SiteReads\Pages;

use App\Http\Controllers\CPPController;
use App\Models\User;
use App\Services\MetaAds\CppTimelineData;
use App\Services\SiteRead\CppRead;
use Carbon\Carbon;

/**
 * Spec 396: the Buckets view of /ads_manager/cpp/timeline as a page read (key cpp_timeline): CppTimelineData::grid,
 * the page's own JSON, for start..end (default the 7 days ending today, as the page) and the cutoff mode (upload or
 * clock). Bounded like CppRead (spec 388): at most 31 days. The cells are sent as a list of (bucket, date, figures), so
 * an empty bucket is never an ambiguous [] or {}.
 */
final class CppTimelineRead implements PageRead
{
    use CountsOwnRows;

    /** Spec 398: the 393 controller never cuts a list of this read (it refuses too_large itself). */
    public const ROWS = null;

    public function __construct(private readonly CppTimelineData $timeline)
    {
    }

    public function key(): string
    {
        return 'cpp_timeline';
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
            'cutoff_mode' => ['sometimes', 'string', 'in:upload,clock'],
        ];
    }

    /** Spec 398: in the 393 controller, the data with its own row count (CountsOwnRows). */
    public function read(array $params, User $siteUser): array
    {
        return self::unwrap($this->build($params, $siteUser));
    }

    private function build(array $params, User $siteUser): array
    {
        if (!CPPController::timelineRole($siteUser->employeeProfile?->role ?? '')) throw new PageReadRefused('actor');
        [$start, $end] = CppTimelineDates::range($params['start'] ?? null, $params['end'] ?? null, CppRead::MAX_DAYS);
        // Spec 411 amendment 1: the person's team pages (null: every page).
        $grid = $this->timeline->grid($start, $end, ($params['cutoff_mode'] ?? 'upload') === 'clock' ? 'clock' : 'upload', $params['_team_pages'] ?? null);

        $cells = [];
        foreach ($grid['buckets'] as $bucket) {
            foreach ($grid['dates'] as $date) {
                if (isset($grid['cells'][$bucket][$date])) $cells[] = ['bucket' => $bucket, 'date' => $date] + $grid['cells'][$bucket][$date];
            }
        }

        return ['rows' => count($cells), 'data' => ['start' => $grid['start'], 'end' => $grid['end'], 'dates' => $grid['dates'],
            'buckets' => $grid['buckets'], 'cutoff_mode' => $grid['cutoff_mode'], 'cells' => $cells]];
    }
}
