<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;
use App\Services\SiteReads\Pages\Reports\MacroOrdersReport;
use Carbon\Carbon;

/**
 * Spec 393: /macro/orders for the bot (key macro-orders): orders per item per order date. The page's filters: from and
 * to (both or neither; neither = the 7 days before today; reversed swapped), `q` (item or page contains) and `by` (name,
 * name_full, alias, alias_base). The read allows at most MAX_DAYS and reads by the indexed ts_date range. Rows by total,
 * high to low, then label; each row's `counts` follow `dates`; then the column totals and the grand total and average.
 */
final class MacroOrdersRead implements PageRead, PageReadLimits
{
    /** 31: at live volume 31 days is about 2.6 to 3.2 s of SQL (spec 393 result); the 4 s budget stops a slower day. */
    public const MAX_DAYS = 31;
    public const MAX_GROUPS = 200000;

    public function key(): string
    {
        return 'macro-orders';
    }

    public function navPath(): string
    {
        return '/macro/orders';
    }

    public function rules(): array
    {
        return [
            'from' => ['required_with:to', 'date_format:Y-m-d'],
            'to' => ['required_with:from', 'date_format:Y-m-d'],
            'q' => ['sometimes', 'string', 'max:200'],
            'by' => ['sometimes', 'in:name,name_full,alias,alias_base'],
        ];
    }

    public function maxRows(): int
    {
        return 2000;
    }

    public function limitMs(): int
    {
        return 4000;
    }

    public function read(array $params, User $siteUser): array
    {
        $tz = 'Asia/Manila';
        $from = $params['from'] ?? Carbon::now($tz)->subDays(7)->toDateString();
        $to = $params['to'] ?? Carbon::now($tz)->subDay()->toDateString();
        if ($from > $to) [$from, $to] = [$to, $from];
        if ((int) round(Carbon::parse($from)->diffInDays(Carbon::parse($to))) + 1 > self::MAX_DAYS) throw new PageReadRefused('filters');
        $q = trim((string) ($params['q'] ?? ''));
        $by = $params['by'] ?? 'name';

        $r = MacroOrdersReport::build($from, $to, $q, $by, true, $params['_team_pages'] ?? null, self::MAX_GROUPS);
        $dates = array_values($r['dateKeys']);

        return [
            'from' => $from,
            'to' => $to,
            'q' => $q,
            'by' => $by,
            'days' => (int) $r['numDays'],
            'dates' => $dates,
            'months' => array_values(array_map(fn ($m) => ['label' => (string) $m['label'], 'count' => (int) $m['count']], $r['monthGroups'])),
            'rows' => $r['pivotRows']->map(fn ($row) => [
                'label' => (string) $row['label'],
                'total' => (int) $row['total'],
                'avg' => (float) $row['avg'],
                'active_days' => (int) $row['active_days'],
                'counts' => array_map(fn ($d) => (int) ($row['dates'][$d] ?? 0), $dates),
            ])->values()->all(),
            'col_totals' => array_map(fn ($d) => (int) ($r['colTotals'][$d] ?? 0), $dates),
            'grand_total' => (int) $r['grandTotal'],
            'grand_avg' => (float) $r['grandAvg'],
        ];
    }
}
