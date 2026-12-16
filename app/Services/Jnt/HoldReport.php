<?php

namespace App\Services\Jnt;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Spec 397: the /jnt/hold page's data, moved here unchanged from JntHoldController::index so the page and the bot's
 * signed read (key `hold`) compute it with the same statements. The page keeps its redirect to the default filters.
 */
class HoldReport
{
    private const MO_TABLE       = 'macro_output';
    private const FJ_TABLE       = 'from_jnts';
    private const MO_ITEM_COL    = 'ITEM_NAME';      // uppercase, quoted per-engine
    private const MO_WAYBILL_COL = 'waybill';
    private const FJ_WAYBILL_COL = 'waybill_number';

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

    /** @return array<string, mixed> the view data of jnt.hold */
    public function build(Request $request): array
    {
        $q            = trim((string) $request->input('q', ''));
        $includeBlank = (bool) $request->boolean('include_blank', false);
        $perDate      = (bool) $request->boolean('per_date', false);
        $driver       = DB::getDriverName();                 // 'mysql' or 'pgsql'
        $likeOp       = $driver === 'pgsql' ? 'ILIKE' : 'LIKE';

        // View toggle
        $group = $request->input('group');
        if (!in_array($group, ['item_name', 'item', 'page'], true)) {
            $group = 'item_name';
        }

        // Date filters (main)
        $dateRange = trim((string) $request->input('date_range', ''));
        $uiDate    = $request->input('date');
        $rangeSta  = $request->input('start');
        $rangeEnd  = $request->input('end');
        $startAt = $endAt = null;

        if ($dateRange !== '') {
            $parts    = preg_split('/\s+(?:to|-)\s+/i', $dateRange);
            $startStr = $parts[0] ?? null;
            $endStr   = $parts[1] ?? $parts[0] ?? null;

            if ($startStr) $startAt = Carbon::createFromFormat('Y-m-d', $startStr)->startOfDay()->format('Y-m-d H:i:s');
            if ($endStr)   $endAt   = Carbon::createFromFormat('Y-m-d', $endStr)->endOfDay()->format('Y-m-d H:i:s');

            $rangeSta = $parts[0] ?? null;
            $rangeEnd = $parts[1] ?? $parts[0] ?? null;
        } elseif ($rangeSta && $rangeEnd) {
            $startAt = Carbon::parse($rangeSta)->startOfDay()->format('Y-m-d H:i:s');
            $endAt   = Carbon::parse($rangeEnd)->endOfDay()->format('Y-m-d H:i:s');
        } elseif ($uiDate) {
            $startAt  = Carbon::parse($uiDate)->startOfDay()->format('Y-m-d H:i:s');
            $endAt    = Carbon::parse($uiDate)->endOfDay()->format('Y-m-d H:i:s');
            $rangeSta = $uiDate;
            $rangeEnd = $uiDate;
        }

        // "Within N days (as-of)" filter
        $lookbackDays = (int) $request->input('lookback_days', 3);
        if ($lookbackDays < 1) $lookbackDays = 1;
        $asOfInput    = trim((string) $request->input('as_of_date', ''));
        $asOfDate     = $asOfInput !== '' ? Carbon::createFromFormat('Y-m-d', $asOfInput) : Carbon::today();
        $withinStart  = $asOfDate->copy()->subDays($lookbackDays)->startOfDay(); // as-of - N days
        $withinEnd    = $asOfDate->copy()->subDay()->endOfDay();                // as-of - 1 day
        $asOfDateStr  = $asOfDate->toDateString();

        $mo = self::MO_TABLE . ' as mo';

        // Quoted refs for PG/MySQL
        $moItemRef    = $driver === 'pgsql' ? 'mo."' . self::MO_ITEM_COL . '"' : 'mo.`' . self::MO_ITEM_COL . '`';
        $moWaybillRef = $driver === 'pgsql' ? 'mo."' . self::MO_WAYBILL_COL . '"' : 'mo.`' . self::MO_WAYBILL_COL . '`';
        $moPageRef    = $driver === 'pgsql' ? 'mo."PAGE"' : 'mo.`PAGE`';
        $moTsCol      = $driver === 'pgsql' ? 'mo."TIMESTAMP"' : 'mo.`TIMESTAMP`';

        // Parse TIMESTAMP like "21:44 09-06-2025" (the per-date grouping only)
        $dateExpr = $driver === 'pgsql'
            ? "to_timestamp($moTsCol, 'HH24:MI DD-MM-YYYY')::date"
            : "DATE(STR_TO_DATE($moTsCol, '%H:%i %d-%m-%Y'))";

        // Spec 380: filter on mo.ts_date (indexed; the trigger sets it from the date part of TIMESTAMP) as a day range
        // [first day, last day + 1), not on STR_TO_DATE(TIMESTAMP), which read every order. Every range here is whole days.
        $tsRange = fn ($q, string $from, string $to) => $q
            ->where('mo.ts_date', '>=', Carbon::parse($from)->toDateString())
            ->where('mo.ts_date', '<', Carbon::parse($to)->addDay()->toDateString());

        // Spec 408: every statement reads the company's orders through OrderPages::rollup. Spec 409: rollup is one statement
        // (OrderPages::scopeJoin: each order once, its company by its macro_output_pages row joined by primary key, or the
        // page-name rule when it has none). One company: the statement as before (scope()).
        // Spec 410: on MySQL, from the covering index once it is built (HoldCoverIndex; no order row is read).
        $orders = fn () => \App\Services\SiteReads\Pages\TeamFilter::sql(HoldCoverIndex::force(DB::table($mo)), 'mo.PAGE', $this->teamPages);
        $roll = fn ($q, callable $inner) => \App\Services\OrderEncode\OrderPages::rollup($q, 'mo.PAGE', $inner, fn ($o) => $o);
        $search = function ($b) use ($q, $likeOp, $moItemRef, $moWaybillRef, $moPageRef) {
            if ($q !== '') {
                $b->where(function ($w) use ($q, $likeOp, $moItemRef, $moWaybillRef, $moPageRef) {
                    $w->whereRaw("$moItemRef $likeOp ?", ["%{$q}%"])
                      ->orWhereRaw("$moWaybillRef $likeOp ?", ["%{$q}%"])
                      ->orWhereRaw("$moPageRef $likeOp ?", ["%{$q}%"]);
                });
            }

            return $b;
        };

        // -----------------------------------------------
        // Spec 409: ONE pass for steps 1-4 (and the per-date pivot of step 6), where 408 sent four statements over the
        // same orders (the label universe, the holds by label, the "within N days" counts, the holds by label and day).
        // The orders of the range (and the search) are grouped by the view's label (page, or item name) and, per date, by
        // day; each group carries:
        //   - its orders (the label universe of before: every label with an order in the range, holds or not);
        //   - hold_count / waybills: the hold rows of before (no from_jnts row by waybill; a non-blank waybill unless
        //     include_blank) as a CASE, so COUNT(*) and COUNT(mo.waybill) of before are SUMs of it here. The LEFT JOIN to
        //     from_jnts was there before; a hold row has no from_jnts row, so it is counted once;
        //   - recent_c: the "within N days" orders (no waybill rule), when those days are inside the range (the default
        //     view: as of today, the last 3 days); COUNT(DISTINCT order id), so a waybill with two from_jnts rows still
        //     counts its order once. Else that step is its own statement, as before.
        // The groups by label (and the holds count) are the sums of the label's day groups: the day groups of one label
        // are added up under the key the database groups that label by (OrderPages::groupKey). The per-date pivot uses
        // the day groups with holds, as the statement by label and day did.
        // -----------------------------------------------
        // Spec 410: the J&T test is a semi-join per order (EXISTS on the waybill index), no longer a LEFT JOIN of from_jnts:
        // the join gave an order one row per J&T row of its waybill, so the "within N days" count needed COUNT(DISTINCT
        // order id), which made MySQL sort every order of the range before grouping (production: ~550 K orders for the
        // default 46 days). Each order is now one row, so that count is a plain SUM and MySQL groups through a temporary
        // table. The same orders are holds: the LEFT JOIN's "no J&T row" is NOT EXISTS of the same match (fj.waybill_number
        // = mo.waybill), and the J&T test is made once per order: a hold with a waybill (`waybills`) is
        //   CASE WHEN <no waybill by the blank rule> THEN 0 WHEN EXISTS (J&T row) THEN 0 ELSE 1 END
        // and with include_blank the holds add the orders with no waybill at all (NULL never matches a J&T row, so the
        // LEFT JOIN made each of them a hold too). Without include_blank every hold has a waybill: holds = waybills.
        // The groups are ordered by the grouping (ORDER BY), the order the sort-based grouping of before gave them.
        // With spec 410's covering index (later/ migration idx_macro_output_hold_cover) the orders of the range come from
        // the index alone, with no lookup of the order rows; without it, through the ts_date index as before.
        $labelCol = $group === 'page' ? $moPageRef : $moItemRef;
        $fjExists = 'EXISTS (SELECT 1 FROM ' . self::FJ_TABLE . ' fj WHERE fj.' . self::FJ_WAYBILL_COL . ' = ' . $moWaybillRef . ')';
        $noWaybill = $includeBlank ? "$moWaybillRef IS NULL" : "NULLIF(TRIM($moWaybillRef), '') IS NULL";
        $waybillHold = "CASE WHEN $noWaybill THEN 0 WHEN $fjExists THEN 0 ELSE 1 END";
        $recentFrom = $withinStart->toDateString();
        $recentTo = $withinEnd->toDateString();
        $recentInside = !($startAt && $endAt)
            || ($recentFrom >= Carbon::parse($startAt)->toDateString() && $recentTo <= Carbon::parse($endAt)->toDateString());

        $main = $orders();
        if ($startAt && $endAt) $tsRange($main, $startAt, $endAt);
        $search($main);
        $passRows = $roll($main, function ($p) use ($labelCol, $perDate, $dateExpr, $waybillHold, $includeBlank, $moWaybillRef, $recentInside, $recentFrom, $recentTo) {
            $p->selectRaw("$labelCol as label" . ($perDate ? ", $dateExpr as d" : '')
                . ", SUM($waybillHold) as waybills"
                . ($includeBlank ? ", SUM(CASE WHEN $moWaybillRef IS NULL THEN 1 ELSE 0 END) as no_waybill" : '')
                . ($recentInside ? ', SUM(CASE WHEN mo.ts_date >= ? AND mo.ts_date < ? THEN 1 ELSE 0 END) as recent_c' : ''),
                $recentInside ? [$recentFrom, Carbon::parse($recentTo)->addDay()->toDateString()] : []);

            $keys = $labelCol . ($perDate ? ", $dateExpr" : '');

            return $p->groupByRaw($keys)->orderByRaw($keys);
        })->get()->each(function ($r) use ($includeBlank) {
            $r->hold_count = (int) $r->waybills + ($includeBlank ? (int) $r->no_waybill : 0);
        });

        $byLabel = []; // the database's group key => {label, hold, waybills, recent}
        foreach ($passRows as $r) {
            $label = $r->label === null ? null : (string) $r->label;
            $k = \App\Services\OrderEncode\OrderPages::groupKey($label);
            $byLabel[$k] ??= ['label' => $label, 'hold' => 0, 'waybills' => 0, 'recent' => 0];
            $byLabel[$k]['hold'] += (int) $r->hold_count;
            $byLabel[$k]['waybills'] += (int) $r->waybills;
            if ($recentInside) $byLabel[$k]['recent'] += (int) $r->recent_c;
        }

        // -----------------------------------------------
        // 2) LABEL UNIVERSE (para isama pati zero-hold rows)
        // -----------------------------------------------
        $universe = collect(); // labels (page | item_name | item base)
        $labels = collect(array_column($byLabel, 'label'))->map(fn ($v) => (string) $v);
        if ($group === 'page') {
            $universe = $labels->filter(fn($v) => $v !== '')->unique()->sort()->values();
        } else {
            $rawNames = $labels;

            if ($group === 'item_name') {
                $universe = $rawNames->filter(fn($v) => $v !== '')->unique()->sort()->values();
            } else { // 'item' (units) → strip quantity prefix to base item
                $baseSet = [];
                foreach ($rawNames as $name) {
                    $name = trim($name);
                    if ($name === '') { $baseName = '—'; }
                    elseif (preg_match('/^\s*(\d+)\s*[x×]\s*(.+)$/iu', $name, $m)) { $baseName = trim($m[2]); }
                    else { $baseName = $name; }
                    $baseSet[$baseName] = true;
                }
                $universe = collect(array_keys($baseSet))->sort()->values();
            }
        }

        // -----------------------------------------------
        // 3) HOLD aggregations (existing)
        // -----------------------------------------------
        // Spec 408: only the grouping the view uses (by page for the page view, else by item name), with COUNT(mo.waybill)
        // for the holds count. Spec 409: the labels with holds of the pass above.
        $holdGroups = collect(array_values(array_filter($byLabel, fn ($g) => $g['hold'] > 0)))
            ->map(fn ($g) => (object) [$group === 'page' ? 'page' : 'item_name' => $g['label'], 'hold_count' => $g['hold'], 'waybills' => $g['waybills']]);
        $byItemName = $group === 'page' ? collect() : $holdGroups;
        $byPage = $group === 'page' ? $holdGroups : collect();
        $holdsCount = (int) $holdGroups->sum(fn ($r) => (int) $r->waybills);

        // Maps for quick lookup
        $holdMapByItemName = [];
        foreach ($byItemName as $r) $holdMapByItemName[(string)($r->item_name ?? '')] = (int)$r->hold_count;

        $holdMapByPage = [];
        foreach ($byPage as $r) $holdMapByPage[(string)($r->page ?? '')] = (int)$r->hold_count;

        // Prepare $byItem aligned with universe (include zeros) — unsorted here
        if ($group === 'item') {
            // Convert item_name-based counts to base item (units)
            $unitsMap = [];
            foreach ($byItemName as $r) {
                $name  = trim((string)($r->item_name ?? ''));
                $count = (int)$r->hold_count;
                if ($name === '') { $baseName = '—'; $qty = 1; }
                elseif (preg_match('/^\s*(\d+)\s*[x×]\s*(.+)$/iu', $name, $m)) { $qty = max(1, (int)$m[1]); $baseName = trim($m[2]); }
                else { $qty = 1; $baseName = $name; }
                $unitsMap[$baseName] = ($unitsMap[$baseName] ?? 0) + ($count * $qty);
            }

            $byItem = $universe->map(function ($label) use ($unitsMap) {
                return (object)[
                    'item'       => $label,
                    'need_units' => (int)($unitsMap[$label] ?? 0),
                ];
            })->values();
        } elseif ($group === 'page') {
            $byItem = $universe->map(function ($label) use ($holdMapByPage) {
                return (object)[
                    'page'       => $label,
                    'hold_count' => (int)($holdMapByPage[$label] ?? 0),
                ];
            })->values();
        } else { // item_name
            $byItem = $universe->map(function ($label) use ($holdMapByItemName) {
                return (object)[
                    'item_name'  => $label,
                    'hold_count' => (int)($holdMapByItemName[$label] ?? 0),
                ];
            })->values();
        }

        // -----------------------------------------------
        // 4) "Within N days" (actual counts, no waybill logic)
        // -----------------------------------------------
        $recentMap   = [];  // label => count (or units for 'item')
        $recentGrand = 0;

        if ($recentInside) {
            // Spec 409: the pass above counted them (the labels with orders in those days).
            $rows = collect(array_values(array_filter($byLabel, fn ($g) => $g['recent'] > 0)))
                ->map(fn ($g) => (object) [$group === 'item' ? 'item_name' : 'label' => $g['label'], 'c' => $g['recent']]);
        } else {
            $recentBase = $search($tsRange($orders(), $recentFrom, $recentTo));
            $rows = $roll($recentBase, fn ($p) => $p->selectRaw("$labelCol as " . ($group === 'item' ? 'item_name' : 'label') . ', COUNT(*) as c')->groupByRaw($labelCol))->get();
        }

        if ($group === 'page' || $group === 'item_name') {
            foreach ($rows as $r) {
                $recentMap[(string)($r->label ?? '')] = (int)$r->c;
            }
        } else { // 'item' (units)
            $agg = [];
            foreach ($rows as $r) {
                $name = trim((string)($r->item_name ?? ''));
                $cnt  = (int)$r->c;
                if ($name === '') { $baseName = '—'; $qty = 1; }
                elseif (preg_match('/^\s*(\d+)\s*[x×]\s*(.+)$/iu', $name, $m)) { $qty = max(1, (int)$m[1]); $baseName = trim($m[2]); }
                else { $qty = 1; $baseName = $name; }
                $agg[$baseName] = ($agg[$baseName] ?? 0) + ($cnt * $qty);
            }
            $recentMap = $agg;
        }
        $recentGrand = array_sum($recentMap);

        // -----------------------------------------------
        // 5) SORT non-per-date view using:
        //    (Total + WithinNd) desc, then Label asc
        // -----------------------------------------------
        if ($group === 'item') {
            $arr = $byItem->all();
            usort($arr, function($a, $b) use ($recentMap) {
                $sa = (int)$a->need_units + (int)($recentMap[$a->item] ?? 0);
                $sb = (int)$b->need_units + (int)($recentMap[$b->item] ?? 0);
                if ($sa !== $sb) return $sb <=> $sa;      // sum desc
                return strcmp($a->item, $b->item);        // tie: label asc
            });
            $byItem = collect($arr);
        } elseif ($group === 'page') {
            $arr = $byItem->all();
            usort($arr, function($a, $b) use ($recentMap) {
                $sa = (int)$a->hold_count + (int)($recentMap[$a->page] ?? 0);
                $sb = (int)$b->hold_count + (int)($recentMap[$b->page] ?? 0);
                if ($sa !== $sb) return $sb <=> $sa;      // sum desc
                return strcmp($a->page, $b->page);        // tie: label asc
            });
            $byItem = collect($arr);
        } else { // item_name
            $arr = $byItem->all();
            usort($arr, function($a, $b) use ($recentMap) {
                $sa = (int)$a->hold_count + (int)($recentMap[$a->item_name] ?? 0);
                $sb = (int)$b->hold_count + (int)($recentMap[$b->item_name] ?? 0);
                if ($sa !== $sb) return $sb <=> $sa;          // sum desc
                return strcmp($a->item_name, $b->item_name);  // tie: label asc
            });
            $byItem = collect($arr);
        }

        $itemsWithHoldsCount = $byItem->count(); // includes zero rows

        // -----------------------------------------------
        // 6) PER-DATE PIVOT (expand with universe, include zeros)
        //    + sort with same sum rule
        // -----------------------------------------------
        $pivotRows   = collect();
        $dateKeys    = [];
        $colTotals   = [];
        $grandTotal  = 0;
        $monthGroups = [];
        $dayLabels   = [];

        if ($perDate) {
            if ($startAt && $endAt) {
                $cur = Carbon::parse($startAt)->startOfDay();
                $end = Carbon::parse($endAt)->endOfDay();
                while ($cur->lte($end)) { $dateKeys[] = $cur->toDateString(); $cur->addDay(); }
            }

            // Spec 409: the (label, day) groups with holds of the one pass above (the statement by label and day of before).
            $dayRows = fn (string $as) => $passRows->filter(fn ($r) => (int) $r->hold_count > 0)
                ->map(fn ($r) => (object) [$as => $r->label, 'd' => $r->d, 'c' => (int) $r->hold_count])->values();
            if ($group === 'page') {
                $rows = $dayRows('label');
                if (!$dateKeys) {
                    $dateKeys = $rows->pluck('d')->map(fn($d)=>Carbon::parse($d)->toDateString())->unique()->sort()->values()->all();
                }
                $matrix = [];
                foreach ($rows as $r) {
                    $label = (string)($r->label ?? '—');
                    $dkey  = Carbon::parse($r->d)->toDateString();
                    $c     = (int)$r->c;
                    $matrix[$label]['label'] = $label;
                    $matrix[$label]['dates'][$dkey] = ($matrix[$label]['dates'][$dkey] ?? 0) + $c;
                }
                // ensure zeros for universe labels
                foreach ($universe as $label) {
                    if (!isset($matrix[$label])) $matrix[$label] = ['label' => $label, 'dates' => []];
                }
                $pivot = [];
                foreach ($matrix as $item) {
                    $total = 0; $row = ['label' => $item['label'], 'dates' => []];
                    foreach ($dateKeys as $dk) {
                        $v = (int)($item['dates'][$dk] ?? 0);
                        $row['dates'][$dk] = $v; $total += $v; $colTotals[$dk] = ($colTotals[$dk] ?? 0) + $v;
                    }
                    $row['total'] = $total; $grandTotal += $total; $pivot[] = $row;
                }
                // apply sum sort
                usort($pivot, function($a, $b) use ($recentMap) {
                    $sa = (int)$a['total'] + (int)($recentMap[$a['label']] ?? 0);
                    $sb = (int)$b['total'] + (int)($recentMap[$b['label']] ?? 0);
                    if ($sa !== $sb) return $sb <=> $sa;      // sum desc
                    return strcmp($a['label'], $b['label']);  // tie: label asc
                });
                $pivotRows = collect($pivot);
            } else {
                $rows = $dayRows('item_name');

                if (!$dateKeys) {
                    $dateKeys = $rows->pluck('d')->map(fn($d)=>Carbon::parse($d)->toDateString())->unique()->sort()->values()->all();
                }

                if ($group === 'item_name') {
                    $matrix = [];
                    foreach ($rows as $r) {
                        $label = (string)($r->item_name ?? '—');
                        $dkey  = Carbon::parse($r->d)->toDateString(); $c = (int)$r->c;
                        $matrix[$label]['label'] = $label;
                        $matrix[$label]['dates'][$dkey] = ($matrix[$label]['dates'][$dkey] ?? 0) + $c;
                    }
                    foreach ($universe as $label) {
                        if (!isset($matrix[$label])) $matrix[$label] = ['label'=>$label,'dates'=>[]];
                    }

                    $pivot = [];
                    foreach ($matrix as $item) {
                        $total = 0; $row = ['label' => $item['label'], 'dates' => []];
                        foreach ($dateKeys as $dk) {
                            $v = (int)($item['dates'][$dk] ?? 0);
                            $row['dates'][$dk] = $v; $total += $v; $colTotals[$dk] = ($colTotals[$dk] ?? 0) + $v;
                        }
                        $row['total'] = $total; $grandTotal += $total; $pivot[] = $row;
                    }
                    usort($pivot, function($a, $b) use ($recentMap) {
                        $sa = (int)$a['total'] + (int)($recentMap[$a['label']] ?? 0);
                        $sb = (int)$b['total'] + (int)($recentMap[$b['label']] ?? 0);
                        if ($sa !== $sb) return $sb <=> $sa;
                        return strcmp($a['label'], $b['label']);
                    });
                    $pivotRows = collect($pivot);
                } else { // group === 'item' (units)
                    $matrix = [];
                    foreach ($rows as $r) {
                        $name = trim((string)($r->item_name ?? ''));
                        $dkey = Carbon::parse($r->d)->toDateString();
                        $cnt  = (int)$r->c;
                        if ($name === '') { $baseName = '—'; $qty = 1; }
                        elseif (preg_match('/^\s*(\d+)\s*[x×]\s*(.+)$/iu', $name, $m)) { $qty = max(1,(int)$m[1]); $baseName = trim($m[2]); }
                        else { $qty = 1; $baseName = $name; }
                        $units = $cnt * $qty;
                        $matrix[$baseName]['label'] = $baseName;
                        $matrix[$baseName]['dates'][$dkey] = ($matrix[$baseName]['dates'][$dkey] ?? 0) + $units;
                    }
                    foreach ($universe as $label) {
                        if (!isset($matrix[$label])) $matrix[$label] = ['label'=>$label,'dates'=>[]];
                    }

                    $pivot = [];
                    foreach ($matrix as $item) {
                        $total = 0; $row = ['label' => $item['label'], 'dates' => []];
                        foreach ($dateKeys as $dk) {
                            $v = (int)($item['dates'][$dk] ?? 0);
                            $row['dates'][$dk] = $v; $total += $v; $colTotals[$dk] = ($colTotals[$dk] ?? 0) + $v;
                        }
                        $row['total'] = $total; $grandTotal += $total; $pivot[] = $row;
                    }
                    usort($pivot, function($a, $b) use ($recentMap) {
                        $sa = (int)$a['total'] + (int)($recentMap[$a['label']] ?? 0);
                        $sb = (int)$b['total'] + (int)($recentMap[$b['label']] ?? 0);
                        if ($sa !== $sb) return $sb <=> $sa;
                        return strcmp($a['label'], $b['label']);
                    });
                    $pivotRows = collect($pivot);
                }
            }

            // Header helpers
            foreach ($dateKeys as $dk) {
                $c = Carbon::parse($dk);
                $mKey = $c->format('Y-m');
                $monthGroups[$mKey] = $monthGroups[$mKey] ?? ['label' => $c->format('F Y'), 'count' => 0];
                $monthGroups[$mKey]['count']++;
                $dayLabels[$dk] = (int)$c->format('j');
            }
        }

        return compact(
            'byItem', 'holdsCount', 'q', 'includeBlank',
            'uiDate', 'rangeSta', 'rangeEnd', 'dateRange', 'group',
            'itemsWithHoldsCount', 'perDate', 'pivotRows', 'dateKeys',
            'colTotals', 'grandTotal', 'monthGroups', 'dayLabels',
            // NEW:
            'lookbackDays', 'asOfDateStr', 'recentMap', 'recentGrand'
        );
    }
}
