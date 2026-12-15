<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;
use App\Services\AdsManager\DailyOutputReport;
use Carbon\Carbon;

/**
 * Spec 396: /ads_manager/daily-output as a page read (key ads_daily_output). The page's own report (DailyOutputReport),
 * for the day asked (default today, never after today), in the page's order: the tiles, the 14 days, and each list as
 * page → campaign → ad set rows. Lists are JSON lists, not objects keyed by name, so a reader keeps their order. The ad
 * ids the page uses for its Video button are not sent. More than MAX_ROWS ad set rows: too_large (never part of a list).
 */
final class AdsDailyOutputRead implements PageRead
{
    use CountsOwnRows;

    /** Spec 398: the 393 controller never cuts a list of this read (it refuses too_large itself). */
    public const ROWS = null;

    public const MAX_ROWS = 2000;

    public function __construct(private readonly DailyOutputReport $report)
    {
    }

    public function key(): string
    {
        return 'ads_daily_output';
    }

    public function navPath(): string
    {
        return DailyOutputReport::NAV_URL;
    }

    public function rules(): array
    {
        return ['day' => ['sometimes', 'string', 'date_format:Y-m-d', 'before_or_equal:' . now('Asia/Manila')->toDateString()]];
    }

    /** Spec 398: in the 393 controller, the data with its own row count (CountsOwnRows). */
    public function read(array $params, User $siteUser): array
    {
        return self::unwrap($this->build($params, $siteUser));
    }

    private function build(array $params, User $siteUser): array
    {
        $day = isset($params['day']) ? Carbon::createFromFormat('!Y-m-d', $params['day']) : null;
        $r = $this->report->as($siteUser)->report($day);

        $rows = 0;
        $lists = [];
        foreach (DailyOutputReport::KINDS as $kind => $label) {
            $pages = [];
            foreach ($r['lists'][$kind] as $page => $campaigns) {
                $cs = [];
                foreach ($campaigns as $campaign => $c) {
                    $sets = [];
                    foreach ($c['rows'] as $row) {
                        $rows++;
                        $sets[] = [
                            'ad_set' => (string) $row['ad_set'], 'ad_set_id' => (string) $row['ad_set_id'], 'ads' => (int) $row['ads'],
                            'prev_budget' => $row['prev_budget'], 'budget' => $row['budget'],
                            'prev_spend' => (float) $row['prev_spend'], 'spend' => (float) $row['spend'],
                            'day' => $row['day'] ?? null, 'life' => $row['life'] ?? null,
                        ];
                    }
                    $cs[] = ['campaign' => (string) $campaign, 'item' => $c['item'], 'item_from' => $c['item_from'], 'item_day' => $c['item_day'],
                        'item_target' => $c['item_target'], 'promo' => $c['promo'], 'picture' => $c['picture'], 'rows' => $sets];
                }
                $pages[] = ['page' => (string) $page, 'campaigns' => $cs];
            }
            $lists[] = ['kind' => $kind, 'label' => $label, 'pages' => $pages];
        }
        if ($rows > self::MAX_ROWS) throw new PageReadRefused('too_large');

        return ['rows' => $rows, 'data' => [
            'day' => $r['day'], 'prev_day' => $r['prevDay'], 'next_day' => $r['nextDay'], 'is_today' => $r['isToday'],
            'synced_at' => $r['syncedAt'], 'life_end' => $r['lifeEnd'], 'tiles' => $r['tiles'], 'mini' => $r['mini'], 'lists' => $lists,
        ]];
    }
}
