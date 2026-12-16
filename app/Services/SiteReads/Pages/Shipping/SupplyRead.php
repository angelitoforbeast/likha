<?php

namespace App\Services\SiteReads\Pages\Shipping;

use App\Services\SiteReads\Pages\WholeTimeLimit;
use App\Models\User;
use App\Services\Jnt\SupplyReport;
use App\Services\SiteReads\Pages\PageRead;
use App\Services\SiteReads\Pages\PageReadLimits;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Spec 397: /jnt/supply for the bot, view only. The parameters are the page's form (debug_item is not one). The data is
 * the page's items (its server order: recommended high to low, then item), its cards, its class rules and Days Last
 * Order colours, and the saved table layout (sort, column order and visibility) the page opens with. Nothing here
 * writes: the page's editors stay on the site.
 */
class SupplyRead implements PageRead, PageReadLimits, WholeTimeLimit
{
    private const NUM = ['bail', 'string', 'regex:/^[0-9]{1,4}(\.[0-9]{1,4})?$/'];

    public function key(): string
    {
        return 'supply';
    }

    public function navPath(): string
    {
        return '/jnt/supply';
    }

    public function rules(): array
    {
        $int = fn (int $min, int $max) => ['bail', 'string', 'regex:/^[0-9]{1,4}$/', 'integer', "between:{$min},{$max}"];

        return [
            'q' => ['bail', 'string', 'max:200', 'not_regex:/\p{Cc}/u'],
            'velocity_days' => $int(1, 365),
            'running_threshold' => self::NUM,
            'default_lead_time' => $int(1, 365),
            'default_safety_days' => $int(0, 365),
            'as_of_date' => ['bail', 'string', 'date_format:Y-m-d'],
            'recent_days' => $int(1, 180),
            'new_item_days' => $int(1, 3650),
            'long_running_days' => $int(1, 3650),
            'scale_threshold' => self::NUM,
            'decline_threshold' => self::NUM,
            'lifecycle_filter' => ['bail', 'string', 'in:new,scaling,consistent,active,declining,phasing_out,dormant'],
            'class_filter' => ['bail', 'string', 'regex:/^[A-Za-z0-9_-]{1,20}$/'],
            'profit_filter' => ['bail', 'string', 'in:green,yellow,orange,red,missing'],
        ];
    }

    public function maxRows(): int
    {
        return 1500;
    }

    public function limitMs(): int
    {
        return 15000;
    }

    public function read(array $params, User $siteUser): array
    {
        $in = array_intersect_key($params, $this->rules());
        $report = app(SupplyReport::class)->forTeam($params['_team_pages'] ?? null);
        try {
            $d = $report->build(Request::create('/jnt/supply', 'GET', $in), $siteUser);
        } catch (HttpExceptionInterface $e) {
            // The page's 422 when a fee setting is missing: its message, no table.
            if ($e->getStatusCode() !== 422) throw $e;

            return ['notice' => $e->getMessage(), 'rows' => [], 'today' => Carbon::now('Asia/Manila')->toDateString(), 'can_edit' => false];
        }

        return [
            'notice' => null,
            'filters' => [
                'q' => $d['q'], 'velocity_days' => $d['velocityDays'], 'running_threshold' => $d['runningThreshold'],
                'default_lead_time' => $d['defaultLeadTime'], 'default_safety_days' => $d['defaultSafetyDays'], 'as_of_date' => (string) $d['asOfDate'],
                'recent_days' => $d['recentDays'], 'new_item_days' => $d['newItemDays'], 'long_running_days' => $d['longRunningDays'],
                'scale_threshold' => $d['scaleThreshold'], 'decline_threshold' => $d['declineThreshold'],
                'lifecycle_filter' => (string) $d['lifecycleFilter'], 'class_filter' => (string) $d['classFilter'], 'profit_filter' => (string) $d['profitFilter'],
            ],
            'items_with_holds' => (int) $d['itemsWithHolds'],
            'total_hold_units' => (int) $d['totalHoldUnits'],
            'total_recommended' => (int) $d['totalRecommended'],
            'class_rules' => collect($d['classRules'])->map(fn ($r) => ['class_key' => (string) $r->class_key, 'label' => (string) $r->label,
                'badge' => (string) $r->badge_tailwind])->values()->all(),
            'dlo_color_rules' => array_values($d['dloColorRules']),
            'table_state' => self::tableState(),
            // Days Last Order counts from today in Manila, not from the as-of date (the page's own rule).
            'today' => Carbon::now('Asia/Manila')->toDateString(),
            'can_edit' => false,
            'is_ceo' => (bool) $d['isCeo'],
            // Spec 408: when the copy of the closed days' first and last order dates was built (Manila, Y-m-d H:i; the
            // days since are read live), as the page shows it.
            'item_dates_built_at' => $d['itemDatesBuiltAt'],
            'rows' => array_map([self::class, 'row'], array_values($d['items'])),
        ];
    }

    /**
     * One item as the page's twelve columns show it (their tooltips' extras and the page's CSS class names left out: the
     * bot colours by the values). About half of the page's row, so the 1 MiB answer holds the row cap.
     */
    public static function row(array $r): array
    {
        return [
            'item' => $r['item'], 'hold_units' => $r['hold_units'], 'vel_per_day' => $r['vel_per_day'], 'strength_label' => $r['strength_label'],
            'item_class' => $r['item_class'], 'item_class_label' => $r['item_class_label'], 'item_class_auto' => $r['item_class_auto'],
            'item_class_badge' => $r['item_class_badge'],
            'lifecycle' => $r['lifecycle'], 'lifecycle_label' => $r['lifecycle_label'], 'lifecycle_auto' => $r['lifecycle_auto'],
            'is_running' => $r['is_running'], 'is_running_auto' => $r['is_running_auto'],
            'rts_pct' => $r['rts_pct'], 'rts_count' => count($r['rts_details'] ?? []),
            'profit_pct' => $r['profit_pct'], 'profit_bucket' => $r['profit_bucket'], 'profit_has_cogs' => $r['profit_has_cogs'],
            'profit_has_rts' => $r['profit_has_rts'], 'profit_mismatch_ct' => $r['profit_mismatch_ct'],
            'cogs_variants' => array_map(fn ($v) => ['item_raw' => $v['item_raw'], 'unit_cost' => $v['unit_cost'], 'source' => $v['source']], array_values($r['cogs_variants'] ?? [])),
            'cogs_missing_any' => (bool) ($r['cogs_missing_any'] ?? false),
            'last_order_date' => $r['last_order_date'],
        ];
    }

    /**
     * The page's saved layout (ui_supply_table_state, shared by everyone of the company): the sort, the column order and
     * which columns show. Only those parts, checked; anything else in the saved state is left out.
     *
     * @return array{order: list<array{0: int, 1: string}>, col_reorder: list<int>|null, visible: list<bool>|null}|null
     */
    public static function tableState(): ?array
    {
        $raw = DB::table('app_settings')->where('key', \App\Support\CompanySetting::readKey('ui_supply_table_state'))->value('value');
        $s = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($s)) return null;
        $cols = 12;
        $order = [];
        foreach ((array) ($s['order'] ?? []) as $o) {
            if (is_array($o) && is_int($o[0] ?? null) && $o[0] >= 0 && $o[0] < $cols && in_array($o[1] ?? null, ['asc', 'desc'], true)) $order[] = [$o[0], $o[1]];
        }
        $reorder = $s['ColReorder'] ?? null;
        $reorder = is_array($reorder) && count($reorder) === $cols && array_is_list($reorder) && collect($reorder)->every(fn ($i) => is_int($i))
            && collect($reorder)->sort()->values()->all() === range(0, $cols - 1) ? $reorder : null;
        $visible = null;
        if (is_array($s['columns'] ?? null) && count($s['columns']) === $cols) {
            $visible = array_map(fn ($c) => !is_array($c) || ($c['visible'] ?? true) !== false, array_values($s['columns']));
        }

        return ['order' => $order, 'col_reorder' => $reorder, 'visible' => $visible];
    }
}
