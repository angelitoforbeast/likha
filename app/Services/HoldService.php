<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use App\Models\ItemHoldSnapshot;

/**
 * HoldService — single source para sa HOLD computation (mula sa /jnt/hold).
 *
 * HOLD = macro_output rows na may waybill PERO wala sa from_jnts (= pending/
 * held, hindi pa na-process ng J&T). `group=item` → units per base item
 * (count × qty na naka-prefix na "N x"). Current-state ito (depende sa current
 * laman ng from_jnts), kaya kino-snapshot araw-araw para may history.
 */
class HoldService
{
    private const MO_ITEM_COL    = 'ITEM_NAME';
    private const MO_WAYBILL_COL = 'waybill';
    private const FJ_WAYBILL_COL = 'waybill_number';

    /**
     * Held UNITS per base item para sa orders na ang macro_output TIMESTAMP ay
     * nasa loob ng [$start, $end]. Returns [ item_key => ['name'=>, 'units'=>] ].
     */
    public function unitsByBaseItem(Carbon $start, Carbon $end): array
    {
        $moItemRef = self::itemRef();

        // Spec 404: the company's orders as OrderPages::rollup (its parts added up), not scope()'s per-order OR of
        // subqueries. The day range is on mo.ts_date (indexed; the trigger sets it from the date part of TIMESTAMP) as
        // [first day, last day + 1), as /jnt/hold since spec 380, not on STR_TO_DATE(TIMESTAMP), which read every order.
        $rows = \App\Services\OrderEncode\OrderPages::rollup(DB::table('macro_output as mo'), 'mo.PAGE', // spec 368: the company's orders
            fn ($q) => $q
                ->leftJoin('from_jnts as fj', 'fj.' . self::FJ_WAYBILL_COL, '=', 'mo.' . self::MO_WAYBILL_COL)
                ->whereNull('fj.' . self::FJ_WAYBILL_COL)                              // not yet in J&T = HELD
                ->whereRaw("NULLIF(TRIM(mo." . self::MO_WAYBILL_COL . "), '') IS NOT NULL") // has waybill
                ->where('mo.ts_date', '>=', $start->copy()->startOfDay()->toDateString())
                ->where('mo.ts_date', '<', $end->copy()->startOfDay()->addDay()->toDateString())
                ->selectRaw("$moItemRef as item_name, COUNT(*) as hold_count")
                ->groupByRaw($moItemRef),
            fn ($o) => $o->select('item_name')->selectRaw('SUM(hold_count) as hold_count')->groupBy('item_name'))
            ->get();

        return $this->groupUnitsByBaseItem($rows);
    }

    /** mo.ITEM_NAME quoted for the driver. */
    private static function itemRef(): string
    {
        return DB::getDriverName() === 'pgsql' ? 'mo."' . self::MO_ITEM_COL . '"' : 'mo.`' . self::MO_ITEM_COL . '`';
    }

    /**
     * Spec 404: LIVE HOLD counts (liveHoldQuery's orders) grouped by $groups (SQL expression => column name), as rows
     * {..names, hold_count}. The company's orders are OrderPages::rollup's parts, each counted and added up, so MySQL
     * plans each with joins instead of scope()'s two subqueries per order. $filter($q) adds a caller's filter to every
     * part (the /item search). One company: one statement, the SQL as before.
     *
     * @param array<string, string> $groups
     */
    public function liveHoldCounts(?string $startDate, ?string $endDate, array $groups, ?callable $filter = null): \Illuminate\Support\Collection
    {
        $names = array_values($groups);
        $select = implode(', ', array_map(fn ($expr, $as) => "$expr as $as", array_keys($groups), $names));

        return \App\Services\OrderEncode\OrderPages::rollup(DB::table('macro_output as mo'), 'mo.PAGE', // spec 368: the company's orders
            function ($q) use ($startDate, $endDate, $filter, $groups, $select) {
                $this->holdFilters($q, $startDate, $endDate);
                if ($filter) $filter($q);

                return $q->selectRaw("$select, COUNT(*) as hold_count")->groupByRaw(implode(', ', array_keys($groups)));
            },
            fn ($o) => $o->select($names)->selectRaw('SUM(hold_count) as hold_count')->groupBy($names))
            ->get();
    }

    /** Spec 404: liveHoldCounts() by item: rows {item_name, hold_count}. */
    public function liveHoldByItem(?string $startDate, ?string $endDate): \Illuminate\Support\Collection
    {
        return $this->liveHoldCounts($startDate, $endDate, [self::itemRef() => 'item_name']);
    }

    /**
     * macro_output STATUS na "hindi na itutuloy" (normalized: lower, walang space/underscore).
     * Galing sa macro_output dropdown: CANNOT PROCEED at ODZ. Inaprubahan ng reviewer.
     */
    public const CANCELLED_STATUSES = ['cannotproceed', 'odz'];

    /**
     * LIVE HOLD base query (para sa /item/data at /item/worklist): macro_output rows na
     * may waybill, WALA pa sa from_jnts, HINDI cancelled (CANCELLED_STATUSES), at — kung
     * may range — ts_date (indexed, sine-set ng DB trigger) nasa [$startDate, $endDate] ('Y-m-d').
     * Portable SQL lang (TRIM/LOWER/REPLACE) → mysql, pgsql at sqlite.
     * Hindi ito ginagamit ng snapshot (unitsByBaseItem) — hiwalay ang history na yon.
     */
    public function liveHoldQuery(?string $startDate, ?string $endDate): Builder
    {
        return $this->holdFilters(\App\Services\OrderEncode\OrderPages::scope(DB::table('macro_output as mo'), 'mo.PAGE'), $startDate, $endDate); // spec 368: the company's pages
    }

    /** The LIVE HOLD filters of liveHoldQuery() on $q (macro_output as mo, already kept to the company). */
    private function holdFilters(Builder $q, ?string $startDate, ?string $endDate): Builder
    {
        $driver    = DB::getDriverName();
        $statusCol = $driver === 'pgsql' ? 'mo."STATUS"' : 'mo.`STATUS`';
        $marks     = implode(',', array_fill(0, count(self::CANCELLED_STATUSES), '?'));

        $q->leftJoin('from_jnts as fj', 'fj.' . self::FJ_WAYBILL_COL, '=', 'mo.' . self::MO_WAYBILL_COL)
            ->whereNull('fj.' . self::FJ_WAYBILL_COL)                              // not yet in J&T = HELD
            ->whereRaw("NULLIF(TRIM(mo." . self::MO_WAYBILL_COL . "), '') IS NOT NULL") // has waybill
            ->whereRaw(
                "($statusCol IS NULL OR LOWER(REPLACE(REPLACE(TRIM($statusCol), ' ', ''), '_', '')) NOT IN ($marks))",
                self::CANCELLED_STATUSES
            );

        if ($startDate && $endDate) {
            $q->whereBetween('mo.ts_date', [$startDate, $endDate]);
        }
        return $q;
    }

    /**
     * Rows na {item_name, hold_count} → [ item_key => ['name'=>, 'units'=>, 'variants'=>[raw name => units]] ].
     * Strip ng "N x" prefix → base item; units = count × N.
     */
    public function groupUnitsByBaseItem(iterable $rows): array
    {
        $map = []; // item_key => ['name'=>baseName, 'units'=>int, 'variants'=>[]]
        foreach ($rows as $r) {
            $name  = trim((string) ($r->item_name ?? ''));
            $count = (int) $r->hold_count;
            if ($name === '') continue;

            // Strip "N x" / "N ×" qty prefix → base item + qty.
            if (preg_match('/^\s*(\d+)\s*[x×]\s*(.+)$/iu', $name, $m)) {
                $qty      = max(1, (int) $m[1]);
                $baseName = trim($m[2]);
            } else {
                $qty      = 1;
                $baseName = $name;
            }
            if ($baseName === '') continue;

            $key = $this->itemKey($baseName);
            if (!isset($map[$key])) $map[$key] = ['name' => $baseName, 'units' => 0, 'variants' => []];
            $map[$key]['units'] += $count * $qty;
            $map[$key]['variants'][$name] = ($map[$key]['variants'][$name] ?? 0) + $count * $qty;
        }
        return $map;
    }

    /**
     * Compute + persist a snapshot para sa $snapshotDate (Y-m-d). Window =
     * [$snapshotDate - $windowDays, $snapshotDate]. Overwrites kung naka-snapshot
     * na ang petsang yon (idempotent re-run). Returns ['items'=>n, 'units'=>sum].
     */
    public function snapshot(string $snapshotDate, int $windowDays = 60): array
    {
        $end   = Carbon::parse($snapshotDate, 'Asia/Manila');
        $start = $end->copy()->subDays(max(1, $windowDays));
        $map   = $this->unitsByBaseItem($start, $end);

        $now = now();
        $totalUnits = 0;
        foreach ($map as $key => $info) {
            $totalUnits += (int) $info['units'];
            ItemHoldSnapshot::query()->updateOrCreate(
                ['item_key' => $key, 'snapshot_date' => $end->toDateString()],
                ['item_name' => $info['name'], 'hold_units' => (int) $info['units'], 'captured_at' => $now]
            );
        }

        return ['items' => count($map), 'units' => $totalUnits, 'date' => $end->toDateString()];
    }

    /**
     * Wrapper sa snapshot() na NAGLO-LOG ng bawat takbo sa hold_snapshot_logs
     * (para may history kung tumakbo ba ang cron / manual at kung kailan tumigil).
     * Sini-save ang success O error; ang error ay ire-rethrow pagkatapos i-log.
     *
     * $source = 'cron' (scheduled command) | 'manual' (UI button / CLI).
     */
    public function snapshotWithLog(string $snapshotDate, int $windowDays, string $source): array
    {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $snapshotDate)
            ? $snapshotDate
            : Carbon::now('Asia/Manila')->subDay()->toDateString();
        if ($windowDays < 1) $windowDays = 60;

        $t0 = microtime(true);
        try {
            $res = $this->snapshot($date, $windowDays);
            $this->writeLog([
                'snapshot_date' => $res['date'],
                'window'        => $windowDays,
                'source'        => $source,
                'status'        => 'success',
                'items'         => (int) $res['items'],
                'units'         => (int) $res['units'],
                'duration_ms'   => (int) round((microtime(true) - $t0) * 1000),
                'message'       => "{$res['items']} item(s), {$res['units']} held units (window {$windowDays}d).",
            ]);
            return $res;
        } catch (\Throwable $e) {
            $this->writeLog([
                'snapshot_date' => $date,
                'window'        => $windowDays,
                'source'        => $source,
                'status'        => 'error',
                'items'         => 0,
                'units'         => 0,
                'duration_ms'   => (int) round((microtime(true) - $t0) * 1000),
                'message'       => mb_substr($e->getMessage(), 0, 1000),
            ]);
            throw $e;
        }
    }

    /** Insert ng isang run-log row — best-effort (di nito sisirain ang snapshot). */
    private function writeLog(array $data): void
    {
        try {
            \App\Support\Company::table('hold_snapshot_logs')->insert(array_merge($data, \App\Support\Company::hostColumns(), [
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        } catch (\Throwable $e) {
            // Wala pa siguro ang hold_snapshot_logs table (di pa na-migrate) —
            // huwag ipa-fail ang snapshot dahil lang dito.
        }
    }

    /** Held units map for a snapshot_date (item_key => hold_units). */
    public function snapshotMap(string $snapshotDate): array
    {
        return ItemHoldSnapshot::query()
            ->where('snapshot_date', $snapshotDate)
            ->pluck('hold_units', 'item_key')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /** Normalize a base item label → key (lower + collapse spaces). */
    public function itemKey(string $baseName): string
    {
        $s = mb_strtolower(trim($baseName));
        return preg_replace('/\s+/u', ' ', $s) ?? $s;
    }
}
