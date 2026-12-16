<?php

namespace App\Services\Jnt;

use App\Models\Cogs;
use App\Models\FeeSetting;
use App\Models\ItemClassRule;
use App\Models\ItemClassThreshold;
use App\Models\PageItemSetting;
use App\Models\SupplyExcludedPage;
use App\Models\SupplyItemSetting;
use App\Models\SupplySetting;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 397: the /jnt/supply page's data, moved here unchanged from JntSupplyController::index (and its helpers) so the
 * page and the bot's signed read (key `supply`, view only) compute it with the same statements. $viewer is the person
 * the page is for: the signed-in user on the page, the signed site user on the read.
 */
class SupplyReport
{
    /**
     * Spec 368h: the current company's orders (macro_output) by order id (OrderPages; one company: no clause, the SQL as
     * before), for the hold, velocity, lifecycle, class and proceed counts. $pageColumn: the PAGE column as the query
     * names it.
     */
    /**
     * Spec 397 (389 team scope): the page names a bot reader's team may see, or null for every page (the site page itself
     * never sets it). Set by the signed page read from its `_team_pages`.
     *
     * @var list<string>|null
     */
    private ?array $teamPages = null;

    /** @param list<string>|null $pages */
    public function forTeam(?array $pages): static
    {
        $this->teamPages = $pages;

        return $this;
    }

    /**
     * Spec 408: a grouped statement over the current company's orders in $query (macro_output, with the caller's filters),
     * through OrderPages::rollup (spec 404): each part has its company test at the top level (a join to macro_output_pages,
     * or an anti-join and the page-name rule) instead of OrderPages::scope()'s two subqueries per order inside an OR (the
     * orders() helper of before); $outer adds the parts' groups up by the same columns. One company: one part, the
     * statement as before. The bot reader's team filter (389) is on $query, in every part.
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function grouped($query, string $pageColumn, callable $inner, callable $outer)
    {
        $query = \App\Services\SiteReads\Pages\TeamFilter::sql($query, $pageColumn, $this->teamPages);

        return \App\Services\OrderEncode\OrderPages::rollup($query, $pageColumn, $inner, $outer)->get();
    }

    /** Spec 408: grouped() for `<item> as item_name, COUNT(*) as <count>` per item, added up per item_name. */
    private function countByItem($query, string $pageColumn, string $itemCol, string $count)
    {
        return $this->grouped($query, $pageColumn,
            fn ($p) => $p->selectRaw("$itemCol as item_name, COUNT(*) as $count")->groupByRaw($itemCol),
            fn ($o) => $o->select('item_name')->selectRaw("SUM($count) as $count")->groupBy('item_name'));
    }

    /**
     * Ads per (day, page_key) — mirrors /owner/private: DATE(day) so DATETIME columns don't fragment groups by
     * timestamp, and the money cast strips ₱ / , / spaces from amount_spent_php before SUM. Spec 380 (A2): the current
     * company's ad rows only (host_scope; NULL = the server's default company), as its orders (grouped()).
     *
     * @return array<string, array<string, float>> day => page key => spend
     */
    private function adSpend(string $from, string $to): array
    {
        $driver = DB::getDriverName();
        $trimFn = $driver === 'pgsql' ? 'BTRIM' : 'TRIM';
        $castMoneyAds = $driver === 'pgsql'
            ? "COALESCE(NULLIF(REGEXP_REPLACE(COALESCE((amount_spent_php)::text, ''), '[^0-9\\.\\-]', '', 'g'), '')::numeric, 0)"
            : "CAST(REPLACE(REPLACE(REPLACE(COALESCE(amount_spent_php,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))";
        $adsPageKeyExpr = "LOWER($trimFn(COALESCE(page_name,'')))";
        $adsRows = \App\Support\CompanyView::ads(DB::table('ads_manager_reports'), \App\Support\Company::current())
            // Spec 408: the days as a range on `day` (a DATE; the first column of the table's unique index), not
            // DATE(day) BETWEEN, which read every ad row of the company. DATE() stays in SELECT / GROUP BY.
            ->where('day', '>=', $from)
            ->where('day', '<', Carbon::parse($to)->addDay()->toDateString())
            ->selectRaw("
                DATE(day) AS d,
                $adsPageKeyExpr AS pg,
                SUM($castMoneyAds) AS spent
            ")
            ->groupByRaw("DATE(day), $adsPageKeyExpr")
            ->get();

        $adsMap = [];
        foreach ($adsRows as $r) {
            $adsMap[(string) $r->d][(string) $r->pg] = (float) $r->spent;
        }

        return $adsMap;
    }

    // -----------------------------------------------------------------------
    // Helper: strip quantity prefix from item name
    // "2x SHOE CLEANER" → [2, "SHOE CLEANER"]
    // "SEAT COVER"      → [1, "SEAT COVER"]
    // -----------------------------------------------------------------------
    private function parseItem(string $name): array
    {
        $name = trim($name);
        if ($name === '') return [1, '—'];
        if (preg_match('/^\s*(\d+)\s*[x×]\s*(.+)$/iu', $name, $m)) {
            return [(int)$m[1], trim($m[2])];
        }
        return [1, $name];
    }

    // -----------------------------------------------------------------------
    // Velocity strength label + CSS class
    // -----------------------------------------------------------------------
    private function strengthClass(float $v): array
    {
        if ($v >= 10) return ['Hot',      'bg-red-500 text-white'];
        if ($v >= 3)  return ['Strong',   'bg-orange-400 text-white'];
        if ($v >= 1)  return ['Active',   'bg-yellow-300 text-gray-800'];
        if ($v > 0)   return ['Light',    'bg-green-200 text-gray-800'];
        return             ['Inactive', 'bg-gray-200 text-gray-500'];
    }

    // -----------------------------------------------------------------------
    // Lifecycle classification
    // Priority: New > Phasing Out > Scaling > Declining > Consistent > Active > Dormant
    // -----------------------------------------------------------------------
    private function classifyLifecycle(
        float  $recentVel,
        float  $prevVel,
        int    $daysRunning,
        bool   $hasOldOrders,
        int    $newItemDays,
        int    $longRunningDays,
        float  $scaleThreshold,
        float  $declineThreshold
    ): string {
        return \App\Support\ItemLifecycle::classify(
            $recentVel, $prevVel, $daysRunning, $hasOldOrders,
            $newItemDays, $longRunningDays, $scaleThreshold, $declineThreshold
        );
    }

    // -----------------------------------------------------------------------
    // Lifecycle badge label + Tailwind classes
    // -----------------------------------------------------------------------
    private function lifecycleBadge(string $class): array
    {
        return \App\Support\ItemLifecycle::badge($class);
    }

    // -----------------------------------------------------------------------
    // Item class classification — DB-driven via item_class_rules table.
    // Rules are evaluated in sort_order; first match wins.
    //
    // Supported rule_type values:
    //   - 'age_lt'        → age < age_threshold   (new-item guard)
    //   - 'velocity_tier' → age ≥ window AND window_avg ≥ min_velocity
    //                       AND alive_avg ≥ alive_min
    //   - 'catch_all'     → always matches (place last)
    // -----------------------------------------------------------------------
    private function classifyItemClass(
        iterable $rules,
        int $daysRunning,
        callable $windowSum
    ): string {
        $fallback = 'X';

        foreach ($rules as $rule) {
            $type = $rule->rule_type;

            if ($type === ItemClassRule::TYPE_AGE_LT) {
                $t = (int) ($rule->age_threshold ?? 0);
                if ($t > 0 && $daysRunning < $t) {
                    return $rule->class_key;
                }
                continue;
            }

            if ($type === ItemClassRule::TYPE_VELOCITY_TIER) {
                $win       = (int)   ($rule->window_days  ?? 0);
                $minVel    = (float) ($rule->min_velocity ?? 0);
                $aliveWin  = (int)   ($rule->alive_window ?? $win);
                $aliveMin  = (float) ($rule->alive_min    ?? 0);
                if ($win <= 0) continue;

                if ($daysRunning < $win) continue;

                $windowAvg = $windowSum($win) / $win;
                if ($windowAvg < $minVel) continue;

                if ($aliveWin > 0 && $aliveMin > 0) {
                    $aliveAvg = $windowSum($aliveWin) / $aliveWin;
                    if ($aliveAvg < $aliveMin) continue;
                }
                return $rule->class_key;
            }

            if ($type === ItemClassRule::TYPE_CATCH_ALL) {
                $fallback = $rule->class_key;
                // don't return yet — a later rule could still match; but by
                // sort_order, catch_all should be last. Safe to return.
                return $rule->class_key;
            }
        }

        return $fallback;
    }

    // -----------------------------------------------------------------------
    // GET /jnt/supply
    // -----------------------------------------------------------------------
    public function build(Request $request, mixed $viewer): array
    {
        $today     = Carbon::now('Asia/Manila')->toDateString();
        // Default as-of date is yesterday (so full-day data is stable).
        $yesterday = Carbon::now('Asia/Manila')->subDay()->toDateString();
        $driver   = DB::getDriverName();
        $likeOp   = $driver === 'pgsql' ? 'ILIKE' : 'LIKE';
        $moItem   = $driver === 'pgsql' ? 'mo."ITEM_NAME"' : 'mo.`ITEM_NAME`';
        $moWaybill= $driver === 'pgsql' ? 'mo."waybill"'   : 'mo.`waybill`';

        // -- Filter params --------------------------------------------------
        $q                 = trim((string) $request->input('q', ''));
        $velocityDays      = max(1, (int) $request->input('velocity_days', 30));
        $runningThreshold  = max(0.0, (float) $request->input('running_threshold', 1.0));
        $defaultLeadTime   = max(1, (int) $request->input('default_lead_time', 7));
        $defaultSafetyDays = max(0, (int) $request->input('default_safety_days', 3));
        $asOfDate          = $request->input('as_of_date', $yesterday);
        // Spec 409: the as-of day as the database reads it in a date comparison (the pass's windows are cut in PHP).
        $asOfNorm          = Carbon::parse($asOfDate)->toDateString();
        // Debug instrumentation: ?debug_item=<base> dumps per-(page,date) slices for that item
        // as JSON so we can compare column-by-column with /owner/private. Off by default.
        $debugItem = strtolower(trim((string) $request->input('debug_item', '')));

        // Lifecycle params
        $recentDays        = max(1, (int) $request->input('recent_days', 14));
        $newItemDays       = max(1, (int) $request->input('new_item_days', 30));
        $longRunningDays   = max(1, (int) $request->input('long_running_days', 90));
        $scaleThreshold    = max(1.0, (float) $request->input('scale_threshold', 1.5));
        $declineThreshold  = min(1.0, max(0.0, (float) $request->input('decline_threshold', 0.5)));
        $lifecycleFilter   = $request->input('lifecycle_filter', '');

        // Class params
        $classFilter = $request->input('class_filter', '');

        // Profit filter (color bucket: green|yellow|orange|red|missing|'')
        $profitFilter = $request->input('profit_filter', '');


        $velocityFrom = Carbon::parse($asOfDate, 'Asia/Manila')
            ->subDays($velocityDays - 1)
            ->toDateString();

        // Lifecycle windows
        $recentFrom = Carbon::parse($asOfDate, 'Asia/Manila')
            ->subDays($recentDays - 1)
            ->toDateString();
        $prevTo     = Carbon::parse($asOfDate, 'Asia/Manila')
            ->subDays($recentDays)
            ->toDateString();
        $prevFrom   = Carbon::parse($asOfDate, 'Asia/Manila')
            ->subDays($recentDays * 2 - 1)
            ->toDateString();

        $itemCol = $driver === 'pgsql' ? '"ITEM_NAME"' : '`ITEM_NAME`';

        // -- Load class rules (DB-driven CRUD) ------------------------------
        $classRules = ItemClassRule::ordered()->get();

        // Badge map: class_key => ['label', 'badge_tailwind']
        $classBadgeMap = [];
        foreach ($classRules as $r) {
            $classBadgeMap[$r->class_key] = [
                'label'  => $r->label,
                'badge'  => $r->badge_tailwind,
            ];
        }

        // Available palette for badge color dropdown
        $classPalette = ItemClassRule::palette();

        // -- Load supply_settings (CEO-editable KV, lifecycle defaults) -----
        $supplyKv = SupplySetting::asMap();
        $supplySettingsAll = SupplySetting::orderBy('group')->orderBy('sort_order')->get();

        // -- 1. Hold counts -------------------------------------------------
        // Scope: last month (1st) onwards, by ts_date.
        // e.g. if today = Apr 24, filter ts_date >= Mar 1.
        $holdFromDate = Carbon::parse($asOfDate, 'Asia/Manila')
            ->startOfMonth()
            ->subMonth()
            ->toDateString();

        $holdBase = DB::table('macro_output as mo') // spec 408: the company per part (countByItem)
            ->leftJoin('from_jnts as fj', 'fj.waybill_number', '=', 'mo.waybill')
            ->whereNull('fj.waybill_number')
            ->whereRaw("NULLIF(TRIM($moWaybill), '') IS NOT NULL")
            ->where('mo.ts_date', '>=', $holdFromDate)
            // Spec 409: an upper bound too, the newest ts_date of the table (a subquery MySQL reads once from the end of the
            // ts_date index while planning: "Select tables optimized away"), so the range is closed; it keeps every order the
            // open range kept (none has a later ts_date).
            ->whereRaw('mo.ts_date <= (SELECT MAX(ts_date) FROM macro_output)');

        if ($q !== '') {
            $holdBase->where(function ($w) use ($q, $likeOp, $moItem, $moWaybill) {
                $w->whereRaw("$moItem $likeOp ?", ["%{$q}%"])
                  ->orWhereRaw("$moWaybill $likeOp ?", ["%{$q}%"]);
            });
        }

        $holdRows = $this->countByItem($holdBase, 'mo.PAGE', $moItem, 'hold_count');

        $holdUnitsMap = [];
        foreach ($holdRows as $r) {
            [$qty, $base] = $this->parseItem((string)($r->item_name ?? ''));
            $holdUnitsMap[$base] = ($holdUnitsMap[$base] ?? 0) + $qty * (int)$r->hold_count;
        }

        // -- Spec 409: ONE pass for the order counts by day --------------------
        // Velocity (2), the recent and previous windows (6, 7), the class window (7b) and the proceed counts (7c) were five
        // statements over the same orders, each its own read of the company's orders in its window. Here one statement
        // reads the widest of those windows once, grouped by (ts_date, page key, item name), with each group's orders, its
        // proceed orders, and (with a search) its orders whose item name matches the search as the velocity's LIKE did
        // (the database compares). Each count of before is the sum of the groups of its window (velocity, recent, previous,
        // class by item name, or by item name and day; proceed by day, page key and trimmed item name): every order is in
        // one group. Item names are added up under the key the database groups them by (OrderPages::groupKey).
        $maxClassWindow = 1;
        foreach ($classRules as $r) {
            if ($r->rule_type === ItemClassRule::TYPE_VELOCITY_TIER) {
                $maxClassWindow = max($maxClassWindow, (int)($r->window_days ?? 0), (int)($r->alive_window ?? 0));
            }
        }
        $classFromDate  = Carbon::parse($asOfDate, 'Asia/Manila')
            ->subDays($maxClassWindow - 1)
            ->toDateString();
        $maxProfitWindow = $maxClassWindow;
        foreach ($classRules as $r) {
            $maxProfitWindow = max($maxProfitWindow, (int) ($r->window_days ?? 0));
        }
        $maxProfitWindow = max(1, $maxProfitWindow);
        $profitFrom = Carbon::parse($asOfDate, 'Asia/Manila')
            ->subDays($maxProfitWindow - 1)
            ->toDateString();

        $statusExpr = $driver === 'pgsql' ? 'mo."STATUS"' : 'mo.`STATUS`';
        $pageExpr   = $driver === 'pgsql' ? 'mo."PAGE"' : 'mo.`PAGE`';
        $trimSql    = $driver === 'pgsql' ? 'BTRIM' : 'TRIM';
        $passKey    = "LOWER($trimSql(COALESCE($pageExpr,'')))";
        $statusNorm = 'LOWER(REPLACE(REPLACE(' . $trimSql . '(' . $statusExpr . "),' ',''),'_',''))";
        $passFrom   = min($velocityFrom, $recentFrom, $prevFrom, $classFromDate, $profitFrom);
        $passRows = $this->grouped(DB::table('macro_output as mo')->whereBetween('mo.ts_date', [$passFrom, $asOfDate]), 'mo.PAGE',
            fn ($p) => $p->selectRaw("mo.ts_date as ts, DATE(mo.ts_date) as d, $passKey as page_key, $moItem as item_name, COUNT(*) as cnt,
                SUM(CASE WHEN $statusNorm = 'proceed' THEN 1 ELSE 0 END) as proceed_orders"
                . ($q !== '' ? ", SUM(CASE WHEN $moItem $likeOp ? THEN 1 ELSE 0 END) as q_cnt" : ''), $q !== '' ? ['%' . $q . '%'] : [])
                ->groupByRaw("mo.ts_date, $passKey, $moItem"),
            fn ($o) => $o);

        // The item-name groups of a window: [{item_name, n}] with n > 0, as GROUP BY item name over that window gave them.
        $byItemIn = function (string $from, string $to, string $count) use ($passRows) {
            $out = [];
            foreach ($passRows as $pg) {
                $ts = (string) $pg->ts;
                if ($ts < $from || $ts > $to) continue;
                $name = $pg->item_name === null ? null : (string) $pg->item_name;
                $k = \App\Services\OrderEncode\OrderPages::groupKey($name);
                $out[$k] ??= (object) ['item_name' => $name, $count => 0];
                $out[$k]->{$count} += (int) ($count === 'order_count' && property_exists($pg, 'q_cnt') ? $pg->q_cnt : $pg->cnt);
            }

            return array_values(array_filter($out, fn ($g) => $g->{$count} > 0));
        };

        // -- 2. Velocity ----------------------------------------------------
        // Spec 409: from the pass (with a search: its matching orders, as the velocity's LIKE of before).
        $velRows = $byItemIn($velocityFrom, $asOfNorm, 'order_count');

        $velUnitsMap = [];
        foreach ($velRows as $r) {
            [$qty, $base] = $this->parseItem((string)($r->item_name ?? ''));
            $velUnitsMap[$base] = ($velUnitsMap[$base] ?? 0) + $qty * (int)$r->order_count;
        }

        // -- 3. RTS% --------------------------------------------------------
        // Spec 368l (i): the current company's settings only (here and below).
        $rtsRows = PageItemSetting::table()
            ->selectRaw('item_name, MAX(rts_pct) as max_rts')
            ->groupBy('item_name')
            ->get();

        $rtsMap = [];
        foreach ($rtsRows as $r) {
            [, $base] = $this->parseItem((string)($r->item_name ?? ''));
            $rtsMap[$base] = max($rtsMap[$base] ?? 0, (float)($r->max_rts ?? 0));
        }

        // -- 3b. RTS% DETAIL for transparency (shown in RTS% column tooltip).
        // Per (base_item, page_name, qty-variant) → list of rts values so user
        // can see how many distinct values exist (the displayed RTS is the MAX).
        $rtsDetailRows = PageItemSetting::table()
            ->whereNotNull('rts_pct')
            ->get(['page_name', 'item_name', 'rts_pct']);
        $rtsDetailMap = []; // base => [ ['page'=>..., 'variant'=>..., 'rts'=>...], ... ]
        foreach ($rtsDetailRows as $r) {
            [, $base] = $this->parseItem((string)($r->item_name ?? ''));
            if ($base === '') continue;
            $rtsDetailMap[$base][] = [
                'page'    => (string)$r->page_name,
                'variant' => (string)$r->item_name,
                'rts'     => (float)$r->rts_pct,
            ];
        }

        // -- 3c. LAST ORDER DATE per base item (uses macro_output).
        //        Grouped by the same item_name column used for velocity, then
        //        parseItem-reduced to base so qty-variants collapse together.
        // Spec 408: the last and the first order date come from itemDates() (one read; the closed days from the copy the
        // supply:warm job keeps, the days since from the orders now).
        $itemDates = $this->itemDates();
        $itemDatesBuiltAt = $itemDates['built_at'];
        $lastDateRows = $itemDates['rows'];
        $lastDateMap = [];
        foreach ($lastDateRows as $r) {
            [, $base] = $this->parseItem((string)($r->item_name ?? ''));
            if ($base === '') continue;
            $existing = $lastDateMap[$base] ?? null;
            if ($existing === null || $r->last_date > $existing) {
                $lastDateMap[$base] = (string)$r->last_date;
            }
        }

        // -- 4. Supply settings ---------------------------------------------
        $supplySettings = SupplyItemSetting::all()->keyBy('item_name');

        // -- 5. First order date (for lifecycle) ----------------------------
        $firstDateRows = $itemDates['rows']; // spec 408: see 3c

        $firstDateMap = [];
        foreach ($firstDateRows as $r) {
            [, $base] = $this->parseItem((string)($r->item_name ?? ''));
            $existing = $firstDateMap[$base] ?? null;
            if ($existing === null || $r->first_date < $existing) {
                $firstDateMap[$base] = $r->first_date;
            }
        }

        // -- 6. Recent window velocity --------------------------------------
        $recentVelRows = $byItemIn($recentFrom, $asOfNorm, 'cnt'); // spec 409: from the pass

        $recentUnitsMap = [];
        foreach ($recentVelRows as $r) {
            [$qty, $base] = $this->parseItem((string)($r->item_name ?? ''));
            $recentUnitsMap[$base] = ($recentUnitsMap[$base] ?? 0) + $qty * (int)$r->cnt;
        }

        // -- 7. Previous window velocity ------------------------------------
        $prevVelRows = $byItemIn($prevFrom, $prevTo, 'cnt'); // spec 409: from the pass

        $prevUnitsMap = [];
        foreach ($prevVelRows as $r) {
            [$qty, $base] = $this->parseItem((string)($r->item_name ?? ''));
            $prevUnitsMap[$base] = ($prevUnitsMap[$base] ?? 0) + $qty * (int)$r->cnt;
        }

        // -- 7b. Class-window aggregates: per-item-per-date orders within
        //       the largest window required by any active rule. Sub-windows
        //       computed in PHP via $windowSum closure.
        // Spec 409: the window ($classFromDate, $maxClassWindow) is set above the pass; the (item name, day) groups are the
        // pass's, added up per item name key and day.
        $classRows = [];
        foreach ($passRows as $pg) {
            $ts = (string) $pg->ts;
            if ($ts < $classFromDate || $ts > $asOfNorm) continue;
            $name = $pg->item_name === null ? null : (string) $pg->item_name;
            $k = \App\Services\OrderEncode\OrderPages::groupKey($name) . "\0" . $ts;
            $classRows[$k] ??= (object) ['item_name' => $name, 'ts_date' => $pg->ts, 'cnt' => 0];
            $classRows[$k]->cnt += (int) $pg->cnt;
        }

        // daily[base][yyyy-mm-dd] = units that day
        $daily = [];
        foreach ($classRows as $r) {
            [$qty, $base] = $this->parseItem((string)($r->item_name ?? ''));
            $d = (string) $r->ts_date;
            $daily[$base][$d] = ($daily[$base][$d] ?? 0) + $qty * (int)$r->cnt;
        }

        // Helper: sum of units in window ending at $asOfDate covering $days calendar days
        $windowSum = function (string $base, int $days) use ($daily, $asOfDate) {
            if ($days <= 0) return 0;
            $sum = 0;
            $end = Carbon::parse($asOfDate, 'Asia/Manila');
            for ($i = 0; $i < $days; $i++) {
                $d = $end->copy()->subDays($i)->toDateString();
                $sum += $daily[$base][$d] ?? 0;
            }
            return $sum;
        };

        // -- 7c. PROFIT% compute data -------------------------------------
        // Window = max class.window_days (includes Y/X defaults from migration). Spec 409: $profitFrom is set above the pass.

        // Excluded pages (affects profit% only)
        $excludedSet = array_flip(SupplyExcludedPage::excludedSet());

        // Normalize an item label the SAME way daily_page_primary_item.primary_item_key does:
        // LOWER + strip spaces/dashes/underscores.
        $normItem = fn(string $s) => strtolower(preg_replace('/[\s\-_]+/u', '', $s));

        // === PRIMARY ITEMS (materialized): read cached (date, page, primary_item, mode_cod)
        // Absence of row for a (date, page_key) = tied/unresolved → automatically excluded.
        // Spec 368l (ii): with two or more companies the slices of the viewer's own roster (its orders by order id); one
        // company: the stored table, as before.
        // Spec 397: OwnRoster::forViewer() for $viewer (the page's signed-in user, or the bot's signed site user).
        $ownRoster = \App\Support\Company::single() ? null : \App\Services\OwnerPrivate\OwnRoster::of(\App\Support\CompanyView::of($viewer));
        $primaryRowsProfit = $ownRoster !== null ? $ownRoster->rows($profitFrom, $asOfDate) : DB::table('daily_page_primary_item')
            ->whereBetween('ts_date', [$profitFrom, $asOfDate])
            ->get([
                'ts_date', 'page_key', 'primary_item', 'primary_orders', 'primary_mode_cod',
            ]);

        // $primaryByBase[base_key_normalized][date][page_key] = ['orders', 'mode_cod']
        // $primaryPageSet[date][page_key] = true  (used later to attribute ads only when
        //   this base is THE primary on that slice — same semantics as before)
        $primaryByBase = [];
        $primaryPageSet = [];
        foreach ($primaryRowsProfit as $r) {
            $pgKey = (string) $r->page_key;
            if ($pgKey === '' || isset($excludedSet[$pgKey])) continue;
            // Spec 397: a bot reader's team keeps its own pages' slices, as its orders (grouped()); their ad spend is
            // attributed through these slices only, so the profit is the team's pages' own.
            if ($this->teamPages !== null && !\App\Services\SiteReads\Pages\TeamFilter::keeps($this->teamPages, $pgKey)) continue;

            $d = (string) $r->ts_date;
            // primary_item still carries qty prefix ("2 x FLASHLIGHT") → strip via parseItem
            [, $base] = $this->parseItem((string) $r->primary_item);
            if ($base === '' || $base === '—') continue;

            $baseKey = $normItem($base);
            $primaryByBase[$baseKey][$d][$pgKey] = [
                'orders'   => (int) $r->primary_orders,
                'mode_cod' => $r->primary_mode_cod !== null ? (float) $r->primary_mode_cod : 0.0,
                // Full qty-preserving name (e.g. "1 x MINI FLASHLIGHT") — needed so
                // page_item_settings lookup matches /owner/private's exact-qty key.
                'item_raw' => (string) $r->primary_item,
            ];
            $primaryPageSet[$d][$pgKey] = true;
        }

        // === PROCEED ORDERS (from macro_output) — mirrors /owner/private ===
        // Build $proceedMap[item_key][date][page_key] = proceed_orders
        // where proceed_orders = COUNT(rows with status='proceed') grouped by
        // (DATE(ts_date), page_key, item_norm). Normalization must match $normItem
        // (lower + strip spaces/dashes/underscores).
        // Spec 409: the pass's groups of the profit window ($profitFrom .. as of), each with its day (DATE(ts_date)), page
        // key (LOWER(TRIM(PAGE))), item name, orders and proceed orders: the statement of before grouped by the trimmed item
        // name (TRIM(COALESCE(ITEM_NAME,''))) and kept non-blank pages only; here the item name is trimmed in PHP (SQL TRIM:
        // spaces only) and a blank page key is skipped below, as it was. Every count is added up per key below, as before.
        $proceedRows = [];
        foreach ($passRows as $pg) {
            $ts = (string) $pg->ts;
            if ($ts < $profitFrom || $ts > $asOfNorm) continue;
            $proceedRows[] = (object) ['d' => $pg->d, 'page_key' => $pg->page_key, 'item_raw' => trim((string) ($pg->item_name ?? ''), ' '),
                'orders_live' => (int) $pg->cnt, 'proceed_orders' => (int) $pg->proceed_orders];
        }

        // $proceedMap[base_key][date][page_key] = proceed_orders (summed across qty variants)
        // $ordersLiveMap: same shape — lahat ng rows (any status), binilang sa parehong query
        // at parehong key ng proceed, kaya proceed ≤ orders lagi. Ang naka-store na
        // primary_orders ay snapshot lang ng huling recompute (pwedeng luma na).
        $proceedMap = [];
        $ordersLiveMap = [];
        foreach ($proceedRows as $pr) {
            $raw = (string) $pr->item_raw;
            $pk  = (string) $pr->page_key;
            $dd  = (string) $pr->d;
            if ($raw === '' || $pk === '') continue;
            [, $baseName] = $this->parseItem($raw);              // strip "2 x " etc.
            if ($baseName === '' || $baseName === '—') continue;
            $ik = $normItem($baseName);                           // same normalizer as upstream
            $proceedMap[$ik][$dd][$pk] = ($proceedMap[$ik][$dd][$pk] ?? 0) + (int) $pr->proceed_orders;
            $ordersLiveMap[$ik][$dd][$pk] = ($ordersLiveMap[$ik][$dd][$pk] ?? 0) + (int) $pr->orders_live;
        }

        $adsMap = $this->adSpend($profitFrom, $asOfDate);

        // COGS as-of asOfDate — keyed by QTY-EXACT item name (mirrors /owner/private).
        //
        // Why qty-exact: the cogs table stores one row per SKU variant (e.g.
        // "1 x ANTI - PULGAS" = ₱17 and "2 x ANTI - PULGAS" = ₱34 are separate entries
        // because the 2x bundle has 2× the material). Previously this code stripped
        // the qty prefix and keyed by base name, causing the first-seen variant
        // (alphabetical) to silently win — e.g. a legacy "1 x" row at ₱17 would mask
        // the current "2 x" row at ₱34, halving cogs on every 2x slice. That bug
        // inflated PROJ PROFIT% across every item with a qty prefix.
        //
        // Two indexes built:
        //   $cogsMapExact[lower("2 x anti - pulgas")] = 34   — authoritative, used first
        //   $cogsMapBase [lower("anti - pulgas")]      = 17  — fallback only (first-seen
        //                                                     by date DESC so latest wins)
        $cogsRows = \App\Support\Company::table('cogs')
            ->where('date', '<=', $asOfDate)
            ->orderBy('item_name')
            ->orderByDesc('date')
            ->get(['item_name', 'date', 'unit_cost']);
        $cogsMapExact = [];   // exact_key => ['unit_cost', 'item_name']
        $cogsMapBase  = [];   // base_key  => ['unit_cost', 'item_name']
        foreach ($cogsRows as $r) {
            $rawName = (string) ($r->item_name ?? '');
            if ($rawName === '') continue;
            $exactKey = mb_strtolower(trim($rawName));
            if (!isset($cogsMapExact[$exactKey])) {
                $cogsMapExact[$exactKey] = [
                    'unit_cost' => (float) $r->unit_cost,
                    'item_name' => $rawName,
                ];
            }
            [, $base] = $this->parseItem($rawName);
            $baseKey = mb_strtolower(trim((string) $base));
            if ($baseKey !== '' && !isset($cogsMapBase[$baseKey])) {
                $cogsMapBase[$baseKey] = [
                    'unit_cost' => (float) $r->unit_cost,
                    'item_name' => $rawName,
                ];
            }
        }

        // PageItemSetting overrides: latest effective_date ≤ asOfDate per (page, item).
        // Only rts_pct is per-page — unit cost is now sourced globally from `cogs`
        // (see migration 2026_04_24_000010). Key by QTY-EXACT item name so different
        // qty variants don't cross-contaminate (e.g. Luna's "1 x" vs "2 x" settings).
        $pisRows = PageItemSetting::own()->where('effective_date', '<=', $asOfDate)
            ->orderBy('page_name')
            ->orderBy('item_name')
            ->orderByDesc('effective_date')
            ->get(['page_name', 'item_name', 'rts_pct']);
        $pisMap = [];
        foreach ($pisRows as $r) {
            $pgKey   = mb_strtolower(trim((string) $r->page_name));
            $ikExact = mb_strtolower(trim((string) ($r->item_name ?? '')));
            if ($ikExact === '') continue;
            if (!isset($pisMap[$pgKey][$ikExact])) {
                $pisMap[$pgKey][$ikExact] = [
                    'rts_pct' => $r->rts_pct !== null ? (float) $r->rts_pct : null,
                ];
            }
        }

        // Fee settings — no fallback, must be configured at /jnt/fee-settings
        $host = \App\Support\Company::host();
        $COD_FEE_RATE         = FeeSetting::getRate('cod_fee_rate',           $host, $asOfDate);
        $COD_FEE_VAT_RATE     = FeeSetting::getRate('cod_fee_vat_rate',       $host, $asOfDate);
        $SHIPPING_PER_SHIPPED = FeeSetting::getRate('shipping_fee_per_order', $host, $asOfDate);
        if ($COD_FEE_RATE === null || $COD_FEE_VAT_RATE === null || $SHIPPING_PER_SHIPPED === null) {
            $missing = array_filter([
                $COD_FEE_RATE         === null ? 'cod_fee_rate'           : null,
                $COD_FEE_VAT_RATE     === null ? 'cod_fee_vat_rate'       : null,
                $SHIPPING_PER_SHIPPED === null ? 'shipping_fee_per_order' : null,
            ]);
            abort(422, "Missing fee_settings for {$asOfDate} (host: {$host}): " . implode(', ', $missing) . ". Configure at /jnt/fee-settings.");
        }

        // Build a lookup of class_key → window_days (from loaded rules)
        $classWindowMap = [];
        foreach ($classRules as $r) {
            $classWindowMap[$r->class_key] = (int) ($r->window_days ?? 30);
            if ($classWindowMap[$r->class_key] <= 0) $classWindowMap[$r->class_key] = 30;
        }

        // -- 8. Merge all items ---------------------------------------------
        $allBases = array_unique(array_merge(
            array_keys($holdUnitsMap),
            array_keys($velUnitsMap)
        ));

        if ($q !== '') {
            $allBases = array_filter($allBases, fn($b) => stripos($b, $q) !== false);
        }

        $asOfCarbon      = Carbon::parse($asOfDate, 'Asia/Manila');
        $velocityFromCar = Carbon::parse($velocityFrom, 'Asia/Manila');

        $items = [];
        foreach ($allBases as $base) {
            if ($base === '—') continue;

            $holdUnits     = $holdUnitsMap[$base] ?? 0;
            $totalVelUnits = $velUnitsMap[$base] ?? 0;

            // Velocity denominator = days the item actually existed within the window
            // (raw, no minimum — true velocity for new items)
            $firstDateForVel = $firstDateMap[$base] ?? null;
            if ($firstDateForVel !== null) {
                $firstCar = Carbon::parse($firstDateForVel, 'Asia/Manila');
                // Effective window start = later of (first_order_date, velocity_from)
                $effectiveStart = $firstCar->gt($velocityFromCar) ? $firstCar : $velocityFromCar;
                $effectiveDays  = max(1, (int)$effectiveStart->diffInDays($asOfCarbon) + 1);
                $effectiveDays  = min($velocityDays, $effectiveDays);
            } else {
                $effectiveDays = $velocityDays;
            }
            $velPerDay = $effectiveDays > 0 ? round($totalVelUnits / $effectiveDays, 2) : 0.0;

            $rtsPct       = $rtsMap[$base] ?? 0.0;
            $deliveryRate = max(0.01, 1 - $rtsPct / 100);

            /** @var SupplyItemSetting|null $setting */
            $setting = $supplySettings->get($base);

            $leadTime   = $setting?->lead_time_days ?? $defaultLeadTime;
            $safetyDays = $setting?->safety_days    ?? $defaultSafetyDays;

            if ($setting && $setting->is_running !== null) {
                $isRunning = (bool)$setting->is_running;
            } else {
                $isRunning = $velPerDay >= $runningThreshold;
            }

            $holdsGross = $holdUnits > 0 ? (int)ceil($holdUnits / $deliveryRate) : 0;

            if ($isRunning && $velPerDay > 0) {
                $leadDemand  = (int)ceil($velPerDay * $leadTime   / $deliveryRate);
                $safetyStock = (int)ceil($velPerDay * $safetyDays / $deliveryRate);
                $recommended = $holdsGross + $leadDemand + $safetyStock;
            } else {
                $recommended = $holdsGross;
            }

            [$strengthLabel, $strengthClass] = $this->strengthClass($velPerDay);

            // -- Lifecycle --------------------------------------------------
            $firstDate   = $firstDateMap[$base] ?? null;
            $daysRunning = $firstDate
                ? (int) Carbon::parse($firstDate, 'Asia/Manila')->diffInDays($asOfCarbon)
                : 9999;

            $recentVel = $recentDays > 0
                ? round(($recentUnitsMap[$base] ?? 0) / $recentDays, 4)
                : 0.0;
            $prevVel = $recentDays > 0
                ? round(($prevUnitsMap[$base] ?? 0) / $recentDays, 4)
                : 0.0;
            $hasOldOrders = ($firstDate !== null);

            $lifecycleOverride = $setting?->lifecycle_override ?? null;
            if ($lifecycleOverride) {
                $lifecycle     = $lifecycleOverride;
                $lifecycleAuto = false;
            } else {
                $lifecycle = $this->classifyLifecycle(
                    $recentVel, $prevVel, $daysRunning, $hasOldOrders,
                    $newItemDays, $longRunningDays, $scaleThreshold, $declineThreshold
                );
                $lifecycleAuto = true;
            }

            [$lifecycleLabel, $lifecycleBadgeClass] = $this->lifecycleBadge($lifecycle);

            // -- Item Class (DB-driven via ItemClassRule) -------------------
            // Per-base window-sum closure (binds the item name)
            $sumFor = fn(int $days) => $windowSum($base, $days);

            $classOverride = $setting?->class_override ?? null;
            if ($classOverride && isset($classBadgeMap[$classOverride])) {
                $itemClass     = $classOverride;
                $itemClassAuto = false;
            } else {
                $itemClass     = $this->classifyItemClass($classRules, $daysRunning, $sumFor);
                $itemClassAuto = true;
            }

            $itemClassLabel = $classBadgeMap[$itemClass]['label'] ?? ($itemClass . ' · Unknown');
            $itemClassBadge = $classBadgeMap[$itemClass]['badge'] ?? 'bg-gray-200 text-gray-500';

            // Per-rule diagnostic averages (for hover tooltip)
            $ruleDiagnostics = [];
            foreach ($classRules as $r) {
                if ($r->rule_type !== ItemClassRule::TYPE_VELOCITY_TIER) continue;
                $win   = (int)($r->window_days  ?? 0);
                $aliveW= (int)($r->alive_window ?? 0);
                $ruleDiagnostics[$r->class_key] = [
                    'win_avg'   => $win > 0      ? round($windowSum($base, $win)    / $win,    2) : 0,
                    'alive_avg' => $aliveW > 0   ? round($windowSum($base, $aliveW) / $aliveW, 2) : 0,
                ];
            }

            // -- Projected Profit% -----------------------------------------
            // Sources slices EXCLUSIVELY from daily_page_primary_item.
            // Tied / unresolved slices are already absent from that table → no manual skip needed here.
            $profitWindowDays = $classWindowMap[$itemClass] ?? 30;
            $profitStartDate  = $asOfCarbon->copy()->subDays($profitWindowDays - 1)->toDateString();

            $sumGross      = 0.0;
            $sumNet        = 0.0;
            $mismatchCount = 0;   // cogs override vs base cogs mismatch slices
            $hasAnyCogs    = false;
            $usedAnyRts    = ($rtsPct > 0);

            // Per-row cogs transparency: track every qty-variant name + cogs actually
            // used during the slice loop, so the view can render new "ITEM NAME(S)"
            // and "COGS USED" columns for audit.
            //   $variantCogs[lower(item_raw)] = ['item_name', 'unit_cost', 'source' (exact|base|missing)]
            $variantCogs     = [];
            $missingCogsAny  = false;

            $baseKey  = $normItem($base);
            $perDate  = $primaryByBase[$baseKey] ?? [];

            // Capture per-slice diagnostics only when the request targets this item.
            $isDebugThis = ($debugItem !== '' && strtolower($base) === $debugItem);
            $debugSlices = [];

            // Ground truth: /owner/private → profit% = projected_profit / Σ(SRP × primary_orders)
            // Numerator uses PROCEED orders (delivered-only revenue + delivered-only COGS/COD fee,
            // but shipping is charged on all proceed attempts). Denominator uses all primary orders.
            foreach ($perDate as $d => $pagesForDate) {
                if ($d < $profitStartDate || $d > $asOfDate) continue;
                foreach ($pagesForDate as $pgKey => $slice) {
                    $orders  = (int) ($ordersLiveMap[$baseKey][$d][$pgKey] ?? $slice['orders']);
                    if ($orders <= 0) continue;
                    $modeCod = (float) $slice['mode_cod'];

                    // proceed_orders from macro_output (status='proceed'); 0 when unresolved.
                    $proceed = (int) ($proceedMap[$baseKey][$d][$pgKey] ?? 0);

                    // QTY-EXACT key for RTS + COGS lookup (mirrors /owner/private).
                    $itemRaw      = (string) ($slice['item_raw'] ?? '');
                    $primaryExact = mb_strtolower(trim($itemRaw));

                    // COGS — qty-exact lookup first, fallback to base. See the
                    // $cogsMapExact/$cogsMapBase build above for rationale. This
                    // mirrors /owner/private which never strips the qty prefix.
                    $cogsHit = $cogsMapExact[$primaryExact]
                        ?? $cogsMapBase[mb_strtolower(trim($base))]
                        ?? null;
                    $unitCost    = $cogsHit['unit_cost'] ?? 0.0;
                    $cogsSource  = $cogsHit
                        ? (isset($cogsMapExact[$primaryExact]) ? 'exact' : 'base')
                        : 'missing';
                    if ($unitCost > 0) $hasAnyCogs = true;
                    if ($cogsSource === 'missing') $missingCogsAny = true;

                    // Track per-variant cogs used (for the new transparency columns).
                    if ($primaryExact !== '' && !isset($variantCogs[$primaryExact])) {
                        $variantCogs[$primaryExact] = [
                            'item_name' => $cogsHit['item_name'] ?? $itemRaw,
                            'item_raw'  => $itemRaw,
                            'unit_cost' => $unitCost,
                            'source'    => $cogsSource,
                        ];
                    }

                    // RTS — per-page override (qty-exact), fallback to item-wide rate.
                    $sliceRts      = $pisMap[$pgKey][$primaryExact]['rts_pct'] ?? $rtsPct;
                    $deliverFactor = max(0.0, 1.0 - $sliceRts / 100.0);

                    $ads       = (float) ($adsMap[$d][$pgKey] ?? 0);
                    $codFeeDay = $modeCod * $COD_FEE_RATE * (1 + $COD_FEE_VAT_RATE);

                    // Denominator: Σ(SRP × primary_orders) — matches /owner/private
                    $sumGross += $modeCod * $orders;

                    // Numerator: proceed-based, delivered-only — matches /owner/private
                    $revenue  = $proceed * $modeCod * $deliverFactor;
                    $shipping = $proceed * $SHIPPING_PER_SHIPPED;
                    $cogs     = $proceed * $deliverFactor * $unitCost;
                    $codFee   = $proceed * $deliverFactor * $codFeeDay;
                    $netCon   = $revenue - $shipping - $cogs - $ads - $codFee;

                    $sumNet += $netCon;

                    if ($isDebugThis) {
                        $debugSlices[] = [
                            'date'          => $d,
                            'page_key'      => $pgKey,
                            'item_raw'      => (string)($slice['item_raw'] ?? ''),
                            'orders'        => $orders,
                            'mode_cod'      => round($modeCod, 2),
                            'proceed'       => $proceed,
                            'rts_pct'       => round($sliceRts, 2),
                            'rts_source'    => isset($pisMap[$pgKey][$primaryExact]['rts_pct']) ? 'pis_override' : 'fallback_max',
                            'unit_cost'     => round($unitCost, 2),
                            'cogs_source'   => $cogsSource,
                            'ads'           => round($ads, 2),
                            'cod_fee_day'   => round($codFeeDay, 4),
                            'deliver_fct'   => round($deliverFactor, 4),
                            'gross_contrib' => round($modeCod * $orders, 2),
                            'revenue'       => round($revenue, 2),
                            'shipping'      => round($shipping, 2),
                            'cogs_cost'     => round($cogs, 2),
                            'cod_fee_cost'  => round($codFee, 2),
                            'net_contrib'   => round($netCon, 2),
                        ];
                    }
                }
            }

            if ($isDebugThis) {
                // Short-circuit: render JSON dump so it's easy to compare against /owner/private.
                return ['debug' => [
                    'item'               => $base,
                    'item_class'         => $itemClass,
                    'profit_window_days' => $profitWindowDays,
                    'profit_start_date'  => $profitStartDate,
                    'as_of_date'         => $asOfDate,
                    'fallback_rts_pct'   => $rtsPct,
                    'total_orders'       => array_sum(array_column($debugSlices, 'orders')),
                    'total_proceed'      => array_sum(array_column($debugSlices, 'proceed')),
                    'total_ads'          => array_sum(array_column($debugSlices, 'ads')),
                    'sum_gross'          => round($sumGross, 2),
                    'sum_net'            => round($sumNet, 2),
                    'profit_pct'         => $sumGross > 0 ? round(($sumNet / $sumGross) * 100, 2) : null,
                    'slice_count'        => count($debugSlices),
                    'slices'             => $debugSlices,
                ]];
            }

            // User rule: if ANY required input is missing (no COGS for item OR no
            // RTS% for item), don't compute profit% at all — show as No data.
            // Per-slice missing cogs (cogs_source === 'missing') also counts as
            // "no COGS for this item", since a slice with ₱0 cost silently inflates
            // profit. If even one slice had missing cogs, we null the whole row.
            $profitPct     = null;
            $profitBucket  = 'missing';
            if ($sumGross > 0 && $hasAnyCogs && $usedAnyRts && !$missingCogsAny) {
                $profitPct = round(($sumNet / $sumGross) * 100, 2);
                if ($profitPct >= 15)       $profitBucket = 'green';
                elseif ($profitPct >= 5)    $profitBucket = 'yellow';
                elseif ($profitPct >= 0)    $profitBucket = 'orange';
                else                        $profitBucket = 'red';
            }

            $items[] = [
                'item'                => $base,
                'hold_units'          => $holdUnits,
                'vel_per_day'         => $velPerDay,
                'strength_label'      => $strengthLabel,
                'strength_class'      => $strengthClass,
                'is_running'          => $isRunning,
                'is_running_auto'     => ($setting?->is_running === null),
                'rts_pct'             => round($rtsPct, 1),
                // Transparency: all distinct (page, qty-variant, rts%) rows that
                // feed this item. Displayed RTS is the MAX of these; the tooltip
                // shows the full list so the user can see if multiple exist.
                'rts_details'         => (function() use ($rtsDetailMap, $base) {
                    $rows = $rtsDetailMap[$base] ?? [];
                    // De-dupe by (page|variant|rts) and sort for stable display.
                    $seen = [];
                    $out  = [];
                    foreach ($rows as $r) {
                        $k = strtolower($r['page']) . '|' . strtolower($r['variant']) . '|' . $r['rts'];
                        if (isset($seen[$k])) continue;
                        $seen[$k] = true;
                        $out[] = $r;
                    }
                    usort($out, function($a, $b) {
                        return $b['rts'] <=> $a['rts']
                            ?: strcmp($a['page'], $b['page'])
                            ?: strcmp($a['variant'], $b['variant']);
                    });
                    return $out;
                })(),
                // Last date this base item appeared in macro_output (any status).
                'last_order_date'     => $lastDateMap[$base] ?? null,
                'delivery_rate'       => round($deliveryRate * 100, 1),
                'lead_time_days'      => $leadTime,
                'safety_days'         => $safetyDays,
                'holds_gross'         => $holdsGross,
                'recommended'         => $recommended,
                'notes'               => $setting?->notes ?? '',
                'lifecycle'           => $lifecycle,
                'lifecycle_auto'      => $lifecycleAuto,
                'lifecycle_label'     => $lifecycleLabel,
                'lifecycle_badge'     => $lifecycleBadgeClass,
                'days_running'        => $daysRunning,
                'recent_vel'          => round($recentVel, 2),
                'prev_vel'            => round($prevVel, 2),
                'item_class'          => $itemClass,
                'item_class_auto'     => $itemClassAuto,
                'item_class_label'    => $itemClassLabel,
                'item_class_badge'    => $itemClassBadge,
                'rule_diagnostics'    => $ruleDiagnostics,
                // Projected profit%
                'profit_pct'          => $profitPct,
                'profit_bucket'       => $profitBucket,
                'profit_window_days'  => $profitWindowDays,
                'profit_sum_gross'    => round($sumGross, 2),
                'profit_sum_net'      => round($sumNet, 2),
                'profit_skipped_days' => 0, // Ties now excluded at materialization; always 0 here.
                'profit_mismatch_ct'  => $mismatchCount,
                'profit_has_cogs'     => $hasAnyCogs,
                'profit_has_rts'      => $usedAnyRts,
                // Per-row transparency: which qty-exact variants fed into the profit
                // compute and the cogs each one resolved to. Sorted ascending so the
                // most common "1 x" appears before "2 x" etc.
                'cogs_variants'       => (function() use ($variantCogs) {
                    $out = array_values($variantCogs);
                    usort($out, fn($a, $b) => strcmp($a['item_raw'], $b['item_raw']));
                    return $out;
                })(),
                'cogs_missing_any'    => $missingCogsAny,
            ];
        }

        // Apply filters
        if ($lifecycleFilter !== '') {
            $items = array_values(array_filter($items, fn($i) => $i['lifecycle'] === $lifecycleFilter));
        }
        if ($classFilter !== '') {
            $items = array_values(array_filter($items, fn($i) => $i['item_class'] === $classFilter));
        }
        if ($profitFilter !== '') {
            $items = array_values(array_filter($items, fn($i) => $i['profit_bucket'] === $profitFilter));
        }

        // Sort by recommended DESC, then item ASC
        usort($items, fn($a, $b) =>
            $b['recommended'] <=> $a['recommended'] ?: strcmp($a['item'], $b['item'])
        );

        $totalHoldUnits   = array_sum(array_column($items, 'hold_units'));
        $totalRecommended = array_sum(array_column($items, 'recommended'));
        $itemsWithHolds   = count(array_filter($items, fn($i) => $i['hold_units'] > 0));

        // CEO check for threshold editor
        $isCeo = \App\Support\AccountRoles::isCeoOrOwner($viewer?->employeeProfile?->role);

        // Days-Last-Order color rules (CEO-editable in /jnt/supply/config).
        $dloColorRules = $this->loadColorRules();

        return compact(
            'items',
            'totalHoldUnits',
            'totalRecommended',
            'itemsWithHolds',
            'q',
            'velocityDays',
            'runningThreshold',
            'defaultLeadTime',
            'defaultSafetyDays',
            'asOfDate',
            'recentDays',
            'newItemDays',
            'longRunningDays',
            'scaleThreshold',
            'declineThreshold',
            'lifecycleFilter',
            'classFilter',
            'profitFilter',
            'classRules',
            'classBadgeMap',
            'classPalette',
            'isCeo',
            'supplySettingsAll',
            'dloColorRules',
            'itemDatesBuiltAt',
        );
    }

    /** Spec 408: the cache key of the closed days' item dates of the current company. */
    public static function itemDatesKey(): string
    {
        return 'jnt_supply:item_dates:v1:' . \App\Support\Company::host();
    }

    /** Spec 408: how long the copy is kept (supply:warm rebuilds it every 2 hours). */
    public const ITEM_DATES_TTL = 2 * 86400;

    /**
     * Spec 408: each item name's first and last order date (MIN and MAX of ts_date) over the current company's orders (the
     * bot reader's team's pages only, when set), as the page's two old full reads (GROUP BY ITEM_NAME over every order)
     * gave them, in one read of the recent days:
     * - the closed days (ts_date before the copy's cutoff, yesterday when it was built) come from a copy the supply:warm job
     *   keeps (closedItemDates()), one row per item name and page;
     * - the orders since the cutoff, and those without a ts_date, are read now (rollup, the ts_date index).
     * An order is in exactly one of the two, so the least and greatest dates are those of one read of every order. What the
     * copy does not follow until its next build (at most about 2 hours): an older order deleted, or its item, page or date
     * changed. `built_at` is when the copy was built (shown on the page).
     * Item names are joined as MySQL's GROUP BY does with the tables' case-insensitive collation: case and trailing
     * spaces ignored (other drivers: as written).
     *
     * @return array{rows: list<object{item_name: ?string, first_date: ?string, last_date: ?string}>, built_at: ?string}
     */
    public function itemDates(): array
    {
        $closed = $this->closedItemDates();
        $teamPages = $this->teamPages;
        $itemCol = DB::getDriverName() === 'pgsql' ? '"ITEM_NAME"' : '`ITEM_NAME`';
        $live = $this->grouped(DB::table('macro_output')->where(fn ($w) => $w->where('ts_date', '>=', $closed['cutoff'])->orWhereNull('ts_date')), 'PAGE',
            fn ($p) => $p->selectRaw("$itemCol as item_name, MIN(ts_date) as first_date, MAX(ts_date) as last_date")->groupByRaw($itemCol),
            fn ($o) => $o->select('item_name')->selectRaw('MIN(first_date) as first_date, MAX(last_date) as last_date')->groupBy('item_name'));

        $fold = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
            ? fn (?string $s) => $s === null ? "\0" : mb_strtolower(rtrim($s, ' '), 'UTF-8')
            : fn (?string $s) => $s === null ? "\0" : "=$s";
        $out = [];
        $add = function (?string $name, ?string $first, ?string $last) use (&$out, $fold) {
            $k = $fold($name);
            $out[$k] ??= (object) ['item_name' => $name, 'first_date' => null, 'last_date' => null];
            if ($first !== null && ($out[$k]->first_date === null || $first < $out[$k]->first_date)) $out[$k]->first_date = $first;
            if ($last !== null && ($out[$k]->last_date === null || $last > $out[$k]->last_date)) $out[$k]->last_date = $last;
        };
        foreach ($closed['rows'] as [$name, $page, $first, $last]) {
            if ($teamPages !== null && !\App\Services\SiteReads\Pages\TeamFilter::keeps($teamPages, $page)) continue;
            $add($name, $first, $last);
        }
        foreach ($live as $r) {
            $add($r->item_name === null ? null : (string) $r->item_name, $r->first_date === null ? null : (string) $r->first_date,
                $r->last_date === null ? null : (string) $r->last_date);
        }

        return ['rows' => array_values($out), 'built_at' => $closed['built_at']];
    }

    /** Spec 409: the lock every build of the copy takes, of every company on the server (one build at a time). */
    public const ITEM_DATES_BUILD_LOCK = 'jnt_supply:item_dates:build';

    /** Spec 409: how long a page waits for a build that runs (its copy), and the warm job for another company's build. */
    public const ITEM_DATES_WAIT = 90;
    public const ITEM_DATES_WARM_WAIT = 600;

    /**
     * Spec 408: the copy of the closed days' item dates of the current company: [item name, page, first, last] per item and
     * page, of the orders with ts_date before `cutoff`. From the cache; when there is none, it is read (the company's
     * orders, rollup) and kept ITEM_DATES_TTL.
     * Spec 409: one build at a time on the server: a build takes the company's lock and the server-wide build lock
     * (ITEM_DATES_BUILD_LOCK, every company's builds, the warm job's and the pages'). A page that finds its company's copy
     * being built, or another company's build running, waits for it (up to ITEM_DATES_WAIT s, reading the copy as soon as
     * it is there) instead of reading every order beside it: 408's page read without keeping after 20 s, which with the
     * two warm entries made three builds at once on production (12:22-12:25Z). Only past that wait (a build stuck for
     * 90 s) does a page read without keeping, as 408 did.
     *
     * @return array{cutoff: string, built_at: string, rows: list<array{0: ?string, 1: ?string, 2: ?string, 3: ?string}>}
     */
    private function closedItemDates(): array
    {
        $key = self::itemDatesKey();
        if (is_array($hit = Cache::get($key))) return $hit;
        $deadline = microtime(true) + self::ITEM_DATES_WAIT;
        $built = $this->buildLocked($deadline, true);
        if ($built === null) return $this->readClosedItemDates(); // waited ITEM_DATES_WAIT s: a build is stuck

        return $built;
    }

    /**
     * Spec 409: builds and keeps the copy under the company's lock and the server-wide build lock, waiting for the build
     * lock until $deadline (another company's build). $page: a page's call (the company's build running elsewhere: wait for
     * its copy and return it; a copy there once the locks are held: return it, no build); the warm job's (the company's build
     * running elsewhere: null at once, `busy`). Null: no copy by $deadline.
     */
    private function buildLocked(float $deadline, bool $page): ?array
    {
        $key = self::itemDatesKey();
        $own = Cache::lock($key . ':lock', 1800); // spec 409: the wait for the build lock (up to 600 s) and the build
        while (!$own->get()) {
            if (!$page) return null;
            if (is_array($hit = Cache::get($key))) return $hit;
            if (microtime(true) >= $deadline) return null;
            usleep(200000);
        }
        try {
            $all = Cache::lock(self::ITEM_DATES_BUILD_LOCK, 900);
            while (!$all->get()) {
                if ($page && is_array($hit = Cache::get($key))) return $hit;
                if (microtime(true) >= $deadline) return null;
                usleep(200000);
            }
            try {
                if ($page && is_array($hit = Cache::get($key))) return $hit;
                $value = $this->readClosedItemDates();
                Cache::put($key, $value, self::ITEM_DATES_TTL);

                return $value;
            } finally {
                $all->release();
            }
        } finally {
            $own->release();
        }
    }

    /**
     * Spec 408 (supply:warm): builds the copy of closedItemDates() again for the current company and keeps it, whether or
     * not one is there. When a build of this company is running already (its lock is taken), nothing is read: `busy`. When
     * the read fails, the copy there stays.
     * Spec 409: a build of another company (the server-wide build lock) is waited for, up to ITEM_DATES_WARM_WAIT s, so
     * the schedule's entries of each company (the same minute) build one after another, never at once; still held after
     * that: `busy`. $waitSeconds: that wait (null: ITEM_DATES_WARM_WAIT).
     *
     * @return array{ok: bool, busy: bool, rows: int, cutoff: ?string, ms: int, error: ?string}
     */
    public function warmItemDates(?float $waitSeconds = null): array
    {
        $t = microtime(true);
        $ms = fn () => (int) round((microtime(true) - $t) * 1000);
        try {
            $value = $this->buildLocked(microtime(true) + ($waitSeconds ?? self::ITEM_DATES_WARM_WAIT), false);
            if ($value === null) return ['ok' => true, 'busy' => true, 'rows' => 0, 'cutoff' => null, 'ms' => $ms(), 'error' => null];

            return ['ok' => true, 'busy' => false, 'rows' => count($value['rows']), 'cutoff' => $value['cutoff'], 'ms' => $ms(), 'error' => null];
        } catch (\Throwable $e) {
            report($e);

            return ['ok' => false, 'busy' => false, 'rows' => 0, 'cutoff' => null, 'ms' => $ms(), 'error' => class_basename($e)];
        }
    }

    /** Spec 408: the read behind closedItemDates() (the whole company: no team filter; a team's rows are kept in PHP). */
    private function readClosedItemDates(): array
    {
        $cutoff = Carbon::now('Asia/Manila')->subDay()->toDateString();
        $builtAt = Carbon::now('Asia/Manila')->format('Y-m-d H:i');
        $q = DB::getDriverName() === 'pgsql' ? fn (string $c) => '"' . $c . '"' : fn (string $c) => '`' . $c . '`';
        [$item, $page] = [$q('ITEM_NAME'), $q('PAGE')];
        $rows = \App\Services\OrderEncode\OrderPages::rollup(DB::table('macro_output')->where('ts_date', '<', $cutoff), 'PAGE',
            fn ($p) => $p->selectRaw("$item as item_name, $page as page, MIN(ts_date) as first_date, MAX(ts_date) as last_date")->groupByRaw("$item, $page"),
            fn ($o) => $o->select('item_name', 'page')->selectRaw('MIN(first_date) as first_date, MAX(last_date) as last_date')->groupBy('item_name', 'page'))
            ->get();
        $s = fn ($v) => $v === null ? null : (string) $v;

        return ['cutoff' => $cutoff, 'built_at' => $builtAt,
            'rows' => $rows->map(fn ($r) => [$s($r->item_name), $s($r->page), $s($r->first_date), $s($r->last_date)])->all()];
    }

    /**
     * Load Days-Last-Order color rules. Defaults if nothing saved.
     */
    public function loadColorRules(): array
    {
        $row = DB::table('app_settings')->where('key', \App\Support\CompanySetting::readKey('supply_dlo_color_rules'))->first(['value']);
        if ($row && $row->value) {
            $decoded = json_decode($row->value, true);
            if (is_array($decoded)) return $decoded;
        }
        // Sensible defaults if nothing configured yet — background-friendly
        // (light enough na readable yung text, gsheet-style).
        return [
            ['op' => '>=', 'value' => 30, 'color' => '#fecaca', 'label' => 'Cold (≥30d)',   'bold' => true],
            ['op' => '>=', 'value' => 7,  'color' => '#fed7aa', 'label' => 'Slowing (≥7d)', 'bold' => false],
            ['op' => '>=', 'value' => 2,  'color' => '#fef3c7', 'label' => 'Normal (≥2d)',  'bold' => false],
            ['op' => '<',  'value' => 2,  'color' => '#bbf7d0', 'label' => 'Fresh (<2d)',   'bold' => true],
        ];
    }
}
