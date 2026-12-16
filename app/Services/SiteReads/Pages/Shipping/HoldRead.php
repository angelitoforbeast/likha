<?php

namespace App\Services\SiteReads\Pages\Shipping;

use App\Services\SiteReads\Pages\WholeTimeLimit;
use App\Models\User;
use App\Services\Jnt\HoldReport;
use App\Services\SiteReads\Pages\PageRead;
use App\Services\SiteReads\Pages\PageReadLimits;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Spec 397: /jnt/hold for the bot. Parameters as the page's form (`from`/`to` for its date range, ShippingDates);
 * neither date = the page's default view (its redirect: last month's 1st to today, item name, per date, 3 days, as of
 * today). The data is the page's: list or pivot rows in its order, its totals and the "Within N days" counts.
 */
class HoldRead implements PageRead, PageReadLimits, WholeTimeLimit
{
    public function key(): string
    {
        return 'hold';
    }

    public function navPath(): string
    {
        return '/jnt/hold';
    }

    public function rules(): array
    {
        return ShippingDates::rules() + [
            'q' => ['bail', 'string', 'max:200', 'not_regex:/\p{Cc}/u'],
            'group' => ['bail', 'string', 'in:item_name,item,page'],
            'per_date' => ['bail', 'string', 'in:0,1'],
            'include_blank' => ['bail', 'string', 'in:0,1'],
            'lookback_days' => ['bail', 'string', 'regex:/^[1-9][0-9]{0,2}$/', 'integer', 'between:1,365'],
            'as_of_date' => ['bail', 'string', 'date_format:Y-m-d'],
        ];
    }

    public function maxRows(): int
    {
        return 2000;
    }

    public function limitMs(): int
    {
        return 8000;
    }

    public function read(array $params, User $siteUser): array
    {
        [$from, $to] = ShippingDates::range($params);
        $in = [
            'q' => $params['q'] ?? '',
            'date_range' => $from . ' to ' . $to,
            'group' => $params['group'] ?? 'item_name',
            'per_date' => $params['per_date'] ?? '1',
            'lookback_days' => $params['lookback_days'] ?? '3',
            'as_of_date' => $params['as_of_date'] ?? Carbon::now('Asia/Manila')->toDateString(),
        ];
        if (($params['include_blank'] ?? '0') === '1') $in['include_blank'] = '1';
        $d = app(HoldReport::class)->forTeam($params['_team_pages'] ?? null)->build(Request::create('/jnt/hold', 'GET', $in));

        return self::shape($d, $from, $to);
    }

    /** The page's view data as the bot's table: one row list (list or pivot), dates and totals aligned by position. */
    public static function shape(array $d, string $from, string $to): array
    {
        $recent = $d['recentMap'];
        $dateKeys = array_values($d['dateKeys']);
        if ($d['perDate']) {
            $rows = collect($d['pivotRows'])->map(fn ($r) => [
                'label' => (string) ($r['label'] ?? '—'),
                'total' => (int) ($r['total'] ?? 0),
                'dates' => array_map(fn ($dk) => (int) ($r['dates'][$dk] ?? 0), $dateKeys),
                'recent' => (int) ($recent[$r['label'] ?? '—'] ?? 0),
            ])->values()->all();
        } else {
            $labelOf = fn ($r) => (string) ($d['group'] === 'item' ? ($r->item ?? '—') : ($d['group'] === 'page' ? ($r->page ?? '—') : ($r->item_name ?? '—')));
            $rows = collect($d['byItem'])->map(fn ($r) => [
                'label' => $labelOf($r),
                'count' => (int) ($d['group'] === 'item' ? $r->need_units : $r->hold_count),
                'recent' => (int) ($recent[$d['group'] === 'item' ? ($r->item ?? '') : ($d['group'] === 'page' ? ($r->page ?? '') : ($r->item_name ?? ''))] ?? 0),
            ])->values()->all();
        }

        return [
            'from' => $from,
            'to' => $to,
            'q' => $d['q'],
            'group' => $d['group'],
            'per_date' => (bool) $d['perDate'],
            'include_blank' => (bool) $d['includeBlank'],
            'lookback_days' => (int) $d['lookbackDays'],
            'as_of_date' => $d['asOfDateStr'],
            'holds_count' => (int) $d['holdsCount'],
            // The page's second card: pivot rows per date, else the grouped rows (zero rows too).
            'distinct_count' => $d['perDate'] ? count($rows) : (int) $d['itemsWithHoldsCount'],
            'date_keys' => $dateKeys,
            'day_labels' => array_map(fn ($dk) => (int) ($d['dayLabels'][$dk] ?? 0), $dateKeys),
            'month_groups' => array_values(array_map(fn ($m) => ['label' => (string) $m['label'], 'count' => (int) $m['count']], $d['monthGroups'])),
            'col_totals' => array_map(fn ($dk) => (int) ($d['colTotals'][$dk] ?? 0), $dateKeys),
            'grand_total' => (int) $d['grandTotal'],
            'recent_grand' => (int) $d['recentGrand'],
            'rows' => $rows,
        ];
    }
}
