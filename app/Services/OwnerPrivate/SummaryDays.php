<?php

namespace App\Services\OwnerPrivate;

use App\Services\DailyPrimaryItemService;
use App\Services\ItemAliasResolver;
use App\Services\Jnt\JntRows;
use App\Services\OrderEncode\OrderPages;
use App\Services\RtsProjection;
use App\Support\Company;
use App\Support\CompanyView;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Spec 326: the heavy reads of /owner/private/item-summary, kept per day, so a range is assembled from the days it
 * already has plus today, and a change recomputes only the days it touched.
 *
 * Four parts, each the same query as before with one day (or a run of days) as its range:
 * - orders:     macro_output per (day, page, item): live orders, proceed, max and min COD (also gives the pages seen);
 * - ads:        ads_manager_reports spend per (day, page);
 * - jnt:        from_jnts × page_sender_mappings counts per (submission day, page, item, COD);
 * - projection: RtsProjection's per-order counts per order day.
 * What the page computes from them (anchor item, streak, as-of RTS/COGS/fees, windows) still runs on every request on
 * the small tables, so the numbers are the ones a full compute gives on the same inputs.
 *
 * A day's entry is valid while its token is the current one: a writer's touch() gives the day a new token (only that
 * day is read again), touchAll() a new generation for every day of a part, and a change of the sender mappings
 * changes the J&T token by itself. Today and later are kept at most `today_seconds`. A past day within `recheck_days`
 * of today is served from its entry; when an open finds it older than `fresh_minutes`, it is read again in the
 * background (owner-private:warm), which covers the writers that do not touch (the J&T status tracker, the encoders).
 * Older days are kept until touched. With no page open nothing is read (spec 332).
 *
 * Spec 368b: the parts read the current company's pages, so a day's entry, the wanted ranges and the range lock are
 * per company (the server's own company keeps today's keys). The tokens stay shared: a writer's touch renews the day
 * for every company, which only reads it again.
 *
 * Spec 368i (I1, I2): the parts are read for a view (CompanyView): one company (its orders by order id, its ad rows by
 * their company, its J&T pages); spec 368k: every view is one company, the owner's too. The entries, wanted ranges and
 * locks are per view (CompanyView::cacheSuffix); a null view is the current company, as before. The warm takes the
 * ranges of every view. With one company on the server the view is that company: the SQL and keys are today's.
 *
 * Spec 368k: the part 'roster' is a view's own primary item per (day, page), as daily_page_primary_item has it, resolved
 * from the view's own orders (by order id) with DailyPrimaryItemService's resolver. Only read with two or more companies
 * (need(..., roster: true)); its entries follow the orders part's tokens (the day and the day before), so an order
 * change renews it, and the stored table's recompute renews its days (touch).
 */
class SummaryDays
{
    public const PARTS = ['orders', 'ads', 'jnt', 'projection', 'roster'];

    private const TZ = 'Asia/Manila';
    // Bumped when what a part stores changes shape, so old entries are never read as new ones.
    private const VERSION = 'v1';
    private const WANTED = 'owner_private:days:wanted';
    /** Spec 368j: set while the entries are kept for two or more companies (renewForCompanies()). */
    private const MANY = 'owner_private:days:many';
    /** Spec 368j: held by the one load that renews for a change in the number of companies (followCompanies()). */
    private const RENEWING = 'owner_private:days:renewing';
    private const RENEWING_SECONDS = 60;
    /** Spec 368k review: days read before a roster run when the day before it has no current entry. */
    private const ROSTER_LOOKBACK = 7;
    // A failure of these leaves their columns empty instead of failing the page, as before spec 326.
    private const BEST_EFFORT = ['jnt', 'projection'];

    private array $memo = [];

    /** @param string|null $view a company, or null for the current company */
    public function __construct(private ?string $view = null)
    {
    }

    // ── Writers ──────────────────────────────────────────────────────────

    /** macro_output rows of these days changed (import, edit, live order). */
    public static function ordersChanged(iterable $dates): void
    {
        self::touch(['orders', 'projection'], $dates);
    }

    /** ads_manager_reports rows of these days changed (upload, Meta sync). */
    public static function adsChanged(iterable $dates): void
    {
        self::touch(['ads'], $dates);
    }

    /** These parts of these days are read again on the next open. Never fails the writer. */
    public static function touch(array $parts, iterable $dates): void
    {
        $days = self::cleanDays($dates);
        if (!$days) return;
        try {
            $put = [];
            foreach (array_intersect($parts, self::PARTS) as $p) {
                foreach ($days as $d) $put[self::tokKey($p, $d)] = self::newToken();
            }
            if ($put) Cache::putMany($put);
        } catch (\Throwable $e) {
            Log::warning('owner_private days touch failed: ' . $e->getMessage());
        }
    }

    /** Every day of these parts is read again on the next open. Spec 368j: false when the cache could not be written. */
    public static function touchAll(array $parts): bool
    {
        try {
            foreach (array_intersect($parts, self::PARTS) as $p) Cache::forever(self::genKey($p), self::newToken());

            return true;
        } catch (\Throwable $e) {
            Log::warning('owner_private days touchAll failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Spec 368j: every day entry is read again (a new generation for every part), and the mark of how many companies the
     * entries are kept for (MANY: set with two or more companies, absent with one) is brought up to date. For a company
     * activated or deactivated, and when the server moves from one company to more or back (followCompanies()). False
     * when the cache could not be written.
     *
     * The mark is written first: when it cannot be written nothing is renewed (followCompanies() asks again, at most once
     * per RENEWING_SECONDS), and once it is written a failed renewal is not retried on every load (logged; the commands
     * print a warning).
     */
    public static function renewForCompanies(): bool
    {
        try {
            if (Company::single()) Cache::forget(self::MANY);
            else Cache::forever(self::MANY, 1);
        } catch (\Throwable $e) {
            Log::warning('owner_private days renewal mark failed: ' . $e->getMessage());

            return false;
        }

        // Spec 368k review: the roster is kept only with two or more companies; back to one, its key is not written.
        return self::touchAll(Company::single() ? array_values(array_diff(self::PARTS, ['roster'])) : self::PARTS);
    }

    /**
     * Spec 368j: the entries kept with one company hold every order under the server company's key, which with two or more
     * companies is the server company's own view (and back). So when the server moved from one company to more, or back,
     * since they were kept (an activation, a deactivation, APP_COMPANY_ROWS turned on or off), every entry is renewed
     * before one is read. One company with no mark: nothing is written (the keys of before).
     */
    private static function followCompanies(): void
    {
        try {
            $many = !Company::single();
            if ($many === (bool) Cache::get(self::MANY)) return;
            // One load renews (loads at the same time after a deploy, a cache flush or an eviction of the mark do not each
            // renew): the others go on with the generation they read.
            if (!Cache::add(self::RENEWING, 1, self::RENEWING_SECONDS)) return;
        } catch (\Throwable $e) {
            Log::warning('owner_private days companies check failed: ' . $e->getMessage());

            return;
        }
        // Done: the next change of the number of companies renews at once. Failed: the hold stays for
        // RENEWING_SECONDS, so a cache that cannot be written is not asked again on every load.
        if (self::renewForCompanies()) {
            try {
                Cache::forget(self::RENEWING);
            } catch (\Throwable) {
            }
        }
    }

    // ── What a range needs ───────────────────────────────────────────────

    /**
     * The days of each part item-summary reads for a range, as in itemSummary: orders and ads over the load range
     * (extended to the partial date), the projection over start..end, the J&T counts over end-60..end-1. Spec 368k: with
     * $roster (two or more companies) the view's own roster over the load range too.
     *
     * @return array<string, list<string>>
     */
    public static function need(string $startDate, string $endDate, ?string $partialDate = null, bool $roster = false): array
    {
        $loadStart = ($partialDate !== null && $partialDate < $startDate) ? $partialDate : $startDate;
        $loadEnd   = ($partialDate !== null && $partialDate > $endDate) ? $partialDate : $endDate;

        return [
            'orders'     => self::span($loadStart, $loadEnd),
            'ads'        => self::span($loadStart, $loadEnd),
            'jnt'        => self::span(date('Y-m-d', strtotime($endDate . ' -60 days')), date('Y-m-d', strtotime($endDate . ' -1 day'))),
            'projection' => self::span($startDate, $endDate),
        ] + ($roster ? ['roster' => self::span($loadStart, $loadEnd)] : []);
    }

    // ── Reading ──────────────────────────────────────────────────────────

    /**
     * The parts a range needs. Today and later are computed when their entry is older than today_seconds; past days
     * that are missing are computed while $budget seconds last (null = all of them, as a plain request did before
     * 326), and with $refreshStale also the stale ones. Returns:
     * - parts:   part => day => rows, for every day that is ready;
     * - missing: part => days still missing (only when the budget ran out);
     * - stale:   part => days served from an entry older than fresh_minutes (to be read again in the background);
     * - cold:    whether a past day had no valid entry when the call began, even if it was read (or failed) here;
     * - ready / total: counts of part-days; computed: part-days read from the database on this call.
     */
    public function load(array $need, ?float $budget, bool $refreshStale = false): array
    {
        $started = microtime(true);
        $now = Carbon::now(self::TZ);
        $today = $now->toDateString();
        $recheckFrom = $now->copy()->subDays((int) config('owner_private.recheck_days', 60))->toDateString();
        $freshFor = 60 * (int) config('owner_private.fresh_minutes', 15);
        $todayFor = (int) config('owner_private.today_seconds', 120);

        $tokens = $this->tokens($need);
        $keys = [];
        foreach ($need as $p => $days) foreach ($days as $d) $keys[] = self::entryKey($p, $d, $this->view);
        $entries = $keys ? Cache::many($keys) : [];

        $parts = array_fill_keys(array_keys($need), []);
        $todo = [];       // part => [day, ...] to compute now (today and later)
        $missing = [];    // part => [day, ...] past days without a valid entry
        $stale = [];
        $total = 0;
        foreach ($need as $p => $days) {
            foreach ($days as $d) {
                $total++;
                $e = $entries[self::entryKey($p, $d, $this->view)] ?? null;
                $valid = is_array($e) && ($e['t'] ?? null) === $tokens[$p][$d];
                $age = $valid ? $now->timestamp - (int) $e['at'] : null;
                if ($d >= $today) {
                    if ($valid && $age <= $todayFor) $parts[$p][$d] = $e['rows'];
                    else $todo[$p][] = $d;
                    continue;
                }
                if (!$valid) {
                    $missing[$p][] = $d;
                    continue;
                }
                $parts[$p][$d] = $e['rows'];
                if ($d >= $recheckFrom && $age > $freshFor) $stale[$p][] = $d;
            }
        }

        $cold = (bool) $missing;
        $computed = 0;
        // Today is always current: one bounded day per part, never left to the background.
        foreach ($todo as $p => $days) {
            $computed += $this->computeInto($parts, $p, $days, $tokens[$p], 7);
        }
        // Then the missing past days, cheap parts first, in runs of days, while the budget lasts.
        $runDays = $budget === null ? 31 : 7;
        foreach ([$missing, $refreshStale ? $stale : []] as $round => $list) {
            foreach (self::PARTS as $p) {
                // The projection walks every order of a day in PHP: one day at a time under a budget, so the check
                // between runs keeps the request near its budget.
                $size = ($budget !== null && $p === 'projection') ? 1 : $runDays;
                foreach (self::runs($list[$p] ?? [], $size) as $run) {
                    if ($budget !== null && microtime(true) - $started >= $budget) break 3;
                    $computed += $this->computeInto($parts, $p, $run, $tokens[$p], $size);
                    if ($round === 0) $missing[$p] = array_values(array_diff($missing[$p], $run));
                    else $stale[$p] = array_values(array_diff($stale[$p], $run));
                }
            }
        }
        $missing = array_filter($missing);

        $left = array_sum(array_map('count', $missing));

        return [
            'parts'    => $parts,
            'missing'  => $missing,
            'stale'    => array_filter($stale),
            'cold'     => $cold,
            'ready'    => $total - $left,
            'total'    => $total,
            'computed' => $computed,
        ];
    }

    /** Computes $days of a part into $parts and the cache; returns how many part-days it read. */
    private function computeInto(array &$parts, string $part, array $days, array $tokens, int $runDays): int
    {
        $n = 0;
        foreach (self::runs($days, $runDays) as $run) {
            try {
                $rows = $this->compute($part, $run);
            } catch (\Throwable $e) {
                if (!in_array($part, self::BEST_EFFORT, true)) throw $e;
                // As before: the J&T and projection columns are left empty for this answer; nothing is kept.
                Log::warning("owner_private {$part} days failed: " . $e->getMessage());
                foreach ($run as $d) $parts[$part][$d] = [];
                continue;
            }
            $at = Carbon::now(self::TZ)->timestamp;
            $put = [];
            foreach ($run as $d) {
                $parts[$part][$d] = $rows[$d] ?? [];
                if ($rows === null) continue;   // no tables: nothing was read and nothing is kept
                $put[self::entryKey($part, $d, $this->view)] = ['t' => $tokens[$d], 'at' => $at, 'rows' => $parts[$part][$d]];
                $n++;
            }
            if ($put) Cache::putMany($put);
        }

        return $n;
    }

    /**
     * The rows of a part for a run of consecutive days, by day. Null = the part's tables are not there (the columns
     * stay empty and nothing is kept, as before spec 326).
     */
    private function compute(string $part, array $run): ?array
    {
        $from = $run[0];
        $to = $run[count($run) - 1];

        return match ($part) {
            'orders'     => $this->orders($from, $to),
            'ads'        => $this->ads($from, $to),
            'jnt'        => $this->hasTables(['from_jnts', 'page_sender_mappings']) ? $this->jnt($from, $to) : null,
            'projection' => $this->hasTables(['from_jnts', 'macro_output']) ? $this->projection($run) : null,
            'roster'     => $this->roster($run),
        };
    }

    // ── The parts (the queries of itemSummary before spec 326, per day) ──

    /** Spec 368k review: roster row objects built in this process (the per-request cost test reads it). */
    public static int $rosterRowsBuilt = 0;

    /** Spec 368k: one roster part row of $day as daily_page_primary_item's row (an object with its column names). */
    public static function rosterRow(string $day, array $row): object
    {
        self::$rosterRowsBuilt++;
        [$label, $pk, $item, $itemKey, $orders, $all, $cod, $second, $secondOrders, $tie] = $row;

        return (object) ['ts_date' => $day, 'page_label' => $label, 'page_key' => $pk, 'primary_item' => $item,
            'primary_item_key' => $itemKey, 'primary_orders' => $orders, 'total_orders_all' => $all, 'primary_mode_cod' => $cod,
            'second_item' => $second, 'second_orders' => $secondOrders, 'is_tie' => $tie];
    }

    /**
     * Spec 368k: the view's own roster of a run of days: its orders (OrderPages::scope, by order id) read as the stored
     * table's recompute reads (DailyPrimaryItemService::sliceRows) and resolved by its resolver. The tie rule's previous
     * day is the view's own pick: inside the run the pick made here, for the day before the run its kept entry when its
     * token is current, else the picks of the ROSTER_LOOKBACK days before the run, resolved here. Each row: [page_label, page_key, primary_item, primary_item_key, primary_orders,
     * total_orders_all, primary_mode_cod, second_item, second_orders, is_tie] (rosterRows() names them).
     */
    private function roster(array $run): array
    {
        $view = $this->view();
        $before = self::dayBefore($run[0]);
        // The day before the run: its kept entry when it is current (its token), else the days before the run are read
        // too, back to ROSTER_LOOKBACK days, and resolved oldest first (a day without a tie needs no earlier pick).
        $kept = null;
        $entry = Cache::get(self::entryKey('roster', $before, $this->view));
        if (is_array($entry) && is_array($entry['rows'] ?? null) && ($entry['t'] ?? null) === $this->tokens(['roster' => [$before]])['roster'][$before]) {
            $kept = [];
            foreach ($entry['rows'] as $r) $kept[(string) $r[1]] = (string) $r[3];
        }
        $from = $kept !== null ? $run[0] : date('Y-m-d', strtotime($run[0] . ' -' . self::ROSTER_LOOKBACK . ' days'));
        $rows = DailyPrimaryItemService::sliceRows(['range' => [$from, $run[count($run) - 1]]],
            fn ($query, string $pageColumn) => OrderPages::scope($query, $pageColumn, $view));
        $slice = DailyPrimaryItemService::slices($rows, new ItemAliasResolver());
        $resolved = DailyPrimaryItemService::resolveSlices($slice, fn (string $prevD, string $pk, array $picked) => $picked[$prevD][$pk]
            ?? ($prevD === $before ? ($kept[$pk] ?? null) : null));

        $out = array_fill_keys($run, []);
        foreach ($resolved['rows'] as $r) {
            $d = substr((string) $r['ts_date'], 0, 10);
            if (!isset($out[$d])) continue;
            $out[$d][] = [(string) $r['page_label'], (string) $r['page_key'], (string) $r['primary_item'], (string) $r['primary_item_key'],
                (int) $r['primary_orders'], (int) $r['total_orders_all'], $r['primary_mode_cod'], $r['second_item'],
                $r['second_orders'] !== null ? (int) $r['second_orders'] : null, (bool) $r['is_tie']];
        }

        return $out;
    }

    /**
     * Spec 368k: the roster part's rows of some days (day => rows) as daily_page_primary_item's rows (objects with its
     * column names), ordered by page_label then ts_date, as the screens read the table.
     */
    public static function rosterRows(array $byDay): \Illuminate\Support\Collection
    {
        $out = [];
        foreach ($byDay as $d => $rows) {
            foreach ($rows as $row) $out[] = self::rosterRow((string) $d, $row);
        }
        usort($out, fn ($a, $b) => [$a->page_label, $a->ts_date] <=> [$b->page_label, $b->ts_date]);

        return collect($out);
    }

    /** macro_output by (day, page, item) — itemSummary's statRows. Each row: [page_key, item_raw, orders_live, proceed_orders, max_cod, min_cod]. */
    private function orders(string $from, string $to): array
    {
        $driver = DB::getDriverName();
        $trimFn = $driver === 'pgsql' ? 'BTRIM' : 'TRIM';
        $quote  = fn (string $col) => $driver === 'pgsql' ? '"' . $col . '"' : '`' . $col . '`';
        $pickCol = function (array $candidates) {
            foreach ($candidates as $c) if (Schema::hasColumn('macro_output', $c)) return $c;

            return null;
        };

        $pageCol   = $pickCol(['PAGE', 'page', 'page_name', 'Page']) ?? 'PAGE';
        $itemCol   = $pickCol(['ITEM_NAME', 'item_name', 'ITEM', 'item']) ?? 'ITEM_NAME';
        $statusCol = $pickCol(['STATUS', 'status', 'Status']) ?? 'STATUS';
        $codCol    = $pickCol(['COD', 'cod', 'Cod']) ?? 'COD';
        $hasTsDate = Schema::hasColumn('macro_output', 'ts_date');

        $moStatus   = 'mo.' . $quote($statusCol);
        $statusNorm = "LOWER(REPLACE(REPLACE($trimFn($moStatus),' ',''),'_',''))";
        $pageTrim   = "$trimFn(COALESCE(mo." . $quote($pageCol) . ",''))";
        $pageKey    = "LOWER($pageTrim)";
        $itemTrim   = "$trimFn(COALESCE(mo." . $quote($itemCol) . ",''))";
        $codClean   = self::castMoney('mo.' . $quote($codCol));

        if ($hasTsDate) {
            $dateExpr = 'DATE(mo.ts_date)';
        } else {
            $tsCol = $pickCol(['TIMESTAMP', 'timestamp']) ?? 'created_at';
            $tsRef = 'mo.' . $quote($tsCol);
            $dateExpr = $driver === 'mysql'
                ? "COALESCE(DATE(STR_TO_DATE($tsRef,'%H:%i %d-%m-%Y')),DATE(STR_TO_DATE($tsRef,'%H:%i %m-%d-%Y')),DATE(mo.`created_at`))"
                : "DATE(COALESCE(TO_TIMESTAMP(NULLIF($tsRef,''),'HH24:MI DD-MM-YYYY'),TO_TIMESTAMP(NULLIF($tsRef,''),'HH24:MI MM-DD-YYYY'),mo.\"created_at\"))";
        }

        $rows = CompanyView::orders(DB::table('macro_output as mo'), 'mo.' . $pageCol, $this->view()) // spec 368b, 368i: the view's orders
            ->where(fn ($q) => $hasTsDate
                ? self::whereDayIn($q, 'mo.ts_date', $dateExpr, $from, $to)
                : $q->whereRaw("$dateExpr BETWEEN ? AND ?", [$from, $to]))
            ->whereRaw("$pageTrim != ''")
            ->selectRaw("
                $dateExpr AS d,
                $pageKey AS page_key,
                $itemTrim AS item_raw,
                COUNT(*) AS orders_live,
                SUM(CASE WHEN $statusNorm = 'proceed' THEN 1 ELSE 0 END) AS proceed_orders,
                MAX($codClean) AS max_cod,
                MIN(CASE WHEN $codClean > 0 THEN $codClean ELSE NULL END) AS min_cod
            ")
            ->groupByRaw("$dateExpr, $pageKey, $itemTrim")
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $out[substr((string) $r->d, 0, 10)][] = [$r->page_key, $r->item_raw, $r->orders_live, $r->proceed_orders, $r->max_cod, $r->min_cod];
        }

        return $out;
    }

    /** ads_manager_reports spend by (day, page) — itemSummary's adsRows. Each day: page_key => adspent. */
    private function ads(string $from, string $to): array
    {
        $trimFn = DB::getDriverName() === 'pgsql' ? 'BTRIM' : 'TRIM';
        $castSpend = self::castMoney('amount_spent_php');
        // Spec 368i (I2): the view's ad rows by their company (host_scope); one company on the server: Company::scope as
        // before (no clause).
        $ads = DB::table('ads_manager_reports');
        $rows = (Company::single() ? Company::scope($ads, 'page_name', $this->view()) : CompanyView::ads($ads, $this->view()))
            ->where(fn ($q) => self::whereDayIn($q, 'day', 'DATE(day)', $from, $to))
            ->selectRaw("
                DATE(day) AS d,
                LOWER($trimFn(COALESCE(page_name,''))) AS page_key,
                SUM($castSpend) AS adspent
            ")
            ->groupByRaw("DATE(day), LOWER($trimFn(COALESCE(page_name,'')))")
            ->get();

        $out = [];
        foreach ($rows as $r) $out[substr((string) $r->d, 0, 10)][(string) $r->page_key] = $r->adspent;

        return $out;
    }

    /**
     * The J&T stats query of itemSummary with the submission day added to its groups, so a window is the sum of its
     * days. It starts from the dates (spec 332): from_jnts alone is read over the submission_time range (indexed) and
     * grouped by day, normalised sender, item and COD, and only those groups are joined to the sender mappings. A
     * group is repeated by every mapping row of its sender, duplicates included, as each parcel was, so the counts are
     * the ones of the plain join. The sender is from_jnts.sender_norm when the column is there, else the same value
     * LOWER(TRIM(COALESCE(sender,''))). submission_time is a datetime, so the range needs no DATE() check.
     */
    public static function jntQuery(string $from, string $to, ?string $view = null): Builder
    {
        $view ??= Company::current();
        $sender = Schema::hasColumn('from_jnts', 'sender_norm') ? 'fj.sender_norm' : "LOWER(TRIM(COALESCE(fj.sender,'')))";
        $jntCodClean = "CAST(REPLACE(REPLACE(REPLACE(COALESCE(fj.cod,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))";

        // Spec 381 L4: the view's company's parcels only (host_scope, a residual filter on the submission_time range); one
        // company on the server: no clause.
        $parcels = JntRows::scope(DB::table('from_jnts as fj'), 'fj', $view)
            ->where('fj.submission_time', '>=', $from)
            ->where('fj.submission_time', '<', date('Y-m-d', strtotime($to . ' +1 day')))
            ->whereRaw("TRIM(COALESCE(fj.sender,'')) != ''")
            ->whereRaw("TRIM(COALESCE(fj.item_name,'')) != ''")
            ->whereNotNull('fj.status')
            ->selectRaw("
                DATE(fj.submission_time)                AS d,
                $sender                                 AS sender_key,
                LOWER(TRIM(COALESCE(fj.item_name,'')))  AS item_key,
                ROUND($jntCodClean)                     AS cod_val,
                COUNT(*) AS total,
                SUM(CASE
                    WHEN LOWER(fj.status) LIKE '%return%' OR LOWER(fj.status) LIKE '%rts%' THEN 1
                    WHEN TRIM(COALESCE(fj.rts_reason,'')) <> ''
                         AND LOWER(fj.status) NOT LIKE '%delivered%'
                         AND LOWER(fj.status) NOT LIKE '%returned%' THEN 1
                    ELSE 0 END) AS rts_cnt,
                SUM(CASE WHEN LOWER(fj.status) LIKE '%delivered%' THEN 1 ELSE 0 END) AS del_cnt,
                SUM(CASE WHEN LOWER(fj.status) LIKE '%transit%'   THEN 1 ELSE 0 END) AS transit_cnt
            ")
            ->groupByRaw("DATE(fj.submission_time), $sender, LOWER(TRIM(COALESCE(fj.item_name,''))), ROUND($jntCodClean)");

        // Spec 368b: the counts go to the company's pages only (a sender maps to pages; pages have a company).
        $base = DB::query()->fromSub($parcels, 'j');

        return Company::scope($base, 'psm.PAGE', $view)
            ->join('page_sender_mappings as psm', 'j.sender_key', '=', DB::raw("LOWER(TRIM(COALESCE(psm.`SENDER_NAME`,'')))"))
            ->whereRaw("TRIM(COALESCE(psm.`PAGE`,'')) != ''")
            ->selectRaw("
                j.d                                     AS d,
                LOWER(TRIM(COALESCE(psm.`PAGE`,'')))    AS page_key,
                j.item_key                              AS item_key,
                j.cod_val                               AS cod_val,
                SUM(j.total)       AS total,
                SUM(j.rts_cnt)     AS rts_cnt,
                SUM(j.del_cnt)     AS del_cnt,
                SUM(j.transit_cnt) AS transit_cnt
            ")
            ->groupByRaw("j.d, LOWER(TRIM(COALESCE(psm.`PAGE`,''))), j.item_key, j.cod_val");
    }

    /** Each day: [page_key, item_key, cod_val, total, rts_cnt, del_cnt, transit_cnt]. */
    private function jnt(string $from, string $to): array
    {
        $out = [];
        foreach (self::jntQuery($from, $to, $this->view())->get() as $r) {
            $out[substr((string) $r->d, 0, 10)][] = [$r->page_key, $r->item_key, $r->cod_val, $r->total, $r->rts_cnt, $r->del_cnt, $r->transit_cnt];
        }

        return $out;
    }

    /** RtsProjection's counts per order day (RtsProjection::dayPart). */
    private function projection(array $run): array
    {
        $p = new RtsProjection();
        $out = [];
        foreach ($run as $d) $out[$d] = $p->dayPart($d, $this->view());

        return $out;
    }

    // ── Background ───────────────────────────────────────────────────────

    /** A page opened this range and found a missing or old day: the warm takes it (per view, as the entries). */
    public static function want(string $label, array $need, ?string $view = null): void
    {
        try {
            $w = self::wanted($view);
            $w[$label] = ['need' => $need, 'at' => Carbon::now(self::TZ)->timestamp];
            Cache::forever(self::WANTED . self::suffix($view), $w);
        } catch (\Throwable $e) {
            Log::warning('owner_private days want failed: ' . $e->getMessage());
        }
    }

    /** The ranges asked for in the last wanted_minutes, newest first: label => ['need' => ..., 'at' => ...]. */
    public static function wanted(?string $view = null): array
    {
        $w = Cache::get(self::WANTED . self::suffix($view), []);
        if (!is_array($w)) return [];
        $since = Carbon::now(self::TZ)->timestamp - 60 * (int) config('owner_private.wanted_minutes', 10);
        $w = array_filter($w, fn ($e) => is_array($e) && ($e['at'] ?? 0) >= $since);
        uasort($w, fn ($a, $b) => $b['at'] <=> $a['at']);

        return $w;
    }

    /**
     * The scheduled warm: only the ranges a page asked for (wanted()), one range at a time under a lock per range (a
     * range a request is computing is skipped, and the next run takes it), missing days first then stale ones.
     *
     * @return array<string, array{computed:int, missing:int}|string>
     */
    public function warm(float $seconds): array
    {
        $deadline = microtime(true) + $seconds;
        $out = [];
        foreach (self::views() as $view) {
            // Spec 368i: a company's ranges are read as that company (its settings), the owner's (ALL) as the server's.
            $days = $view === $this->view ? $this : new self($view);
            $run = function () use ($days, $view, $deadline, &$out) {
                foreach (self::wanted($view) as $label => $entry) {
                    $left = $deadline - microtime(true);
                    if ($left <= 0) return false;
                    $name = $label . ($view === null ? '' : self::suffix($view));
                    $lock = self::lock($label, $view);
                    if (!$lock->get()) {
                        $out[$name] = 'busy';
                        continue;
                    }
                    try {
                        $r = $days->load((array) $entry['need'], $left, true);
                        $out[$name] = ['computed' => $r['computed'], 'missing' => $r['total'] - $r['ready']];
                    } finally {
                        $lock->release();
                    }
                }

                return true;
            };
            // Spec 368i review (m1): one view's failure is logged and the next views still run, in the same order. One
            // company on the server: it fails the run as before.
            try {
                $go = $view === null ? $run() : Company::runAs($view, $run);
            } catch (\Throwable $e) {
                if ($view === null) throw $e;
                Log::warning('owner-private:warm view ' . $view . ' failed: ' . mb_substr($e->getMessage(), 0, 300));
                $out['view ' . $view] = 'failed: ' . mb_substr($e->getMessage(), 0, 120);
                continue;
            }
            if ($go === false) break;
        }

        return $out;
    }

    /**
     * Spec 368i: the views whose ranges the warm takes. One company on the server: the current company only (null, as
     * before: one wanted list, today's key). More: every active company (spec 368k: no all-companies view).
     *
     * @return list<string|null>
     */
    public static function views(): array
    {
        return Company::single() ? [null] : Company::active();
    }

    /** Whether any view has a range wanted (the warm's "nothing to do" check). */
    public static function anyWanted(): bool
    {
        foreach (self::views() as $view) {
            if (self::wanted($view)) return true;
        }

        return false;
    }

    /** One computation per range at a time (the request's inline part and the warm), per view. */
    public static function lock(string $label, ?string $view = null): \Illuminate\Contracts\Cache\Lock
    {
        return Cache::lock('owner_private:days:lock:' . md5($label) . self::suffix($view), 900);
    }

    public static function label(string $start, string $end, ?string $partial): string
    {
        return $start . '|' . $end . ($partial !== null ? '|' . $partial : '');
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** The current token of every part-day of $need: generation, the day's own token, and the mappings for J&T. */
    private function tokens(array $need): array
    {
        self::followCompanies();
        $keys = [];
        foreach ($need as $p => $days) {
            $keys[] = self::genKey($p);
            foreach ($days as $d) $keys[] = self::tokKey($p, $d);
            // Spec 368k: the roster is resolved from the orders of the day and the day before (the tie rule's pick).
            if ($p === 'roster') {
                $keys[] = self::genKey('orders');
                foreach ($days as $d) array_push($keys, self::tokKey('orders', $d), self::tokKey('orders', self::dayBefore($d)));
            }
        }
        $got = $keys ? Cache::many($keys) : [];
        $out = [];
        foreach ($need as $p => $days) {
            $base = self::VERSION . '.' . ($got[self::genKey($p)] ?? '0') . ($p === 'jnt' ? '.' . $this->mappingsPrint() : '');
            if ($p === 'roster') $base .= '.' . ($got[self::genKey('orders')] ?? '0');
            foreach ($days as $d) {
                $out[$p][$d] = $base . '.' . ($got[self::tokKey($p, $d)] ?? '0') . ($p === 'roster'
                    ? '.' . ($got[self::tokKey('orders', $d)] ?? '0') . '.' . ($got[self::tokKey('orders', self::dayBefore($d))] ?? '0')
                    : '');
            }
        }

        return $out;
    }

    /**
     * A fingerprint of page_sender_mappings (small): a changed mapping changes what every J&T day counts. Spec 381 L35:
     * the mappings of the view's pages only, the ones jntQuery joins (another company's mapping is neither read nor
     * renews these days). One company: every mapping, no clause.
     */
    private function mappingsPrint(): string
    {
        if (isset($this->memo['psm'])) return $this->memo['psm'];
        try {
            $rows = Company::scope(DB::table('page_sender_mappings'), 'PAGE', $this->view())->orderBy('id')->get(['id', 'PAGE', 'SENDER_NAME'])
                ->map(fn ($r) => $r->id . "\x1f" . $r->PAGE . "\x1f" . $r->SENDER_NAME)->all();
            $print = substr(md5(implode("\x1e", $rows)), 0, 12);
        } catch (\Throwable $e) {
            $print = 'none';
        }

        return $this->memo['psm'] = $print;
    }

    private function hasTables(array $tables): bool
    {
        foreach ($tables as $t) {
            $this->memo['t'][$t] ??= Schema::hasTable($t);
            if (!$this->memo['t'][$t]) return false;
        }

        return true;
    }

    /**
     * Spec 261: "$exactExpr BETWEEN $from AND $to" with a range on $col in front, so the column's index is used. The
     * same filter as OwnerPrivateController::whereDayIn (same rows).
     */
    private static function whereDayIn($q, string $col, string $exactExpr, string $from, string $to)
    {
        return $q->where($col, '>=', $from)
            ->where($col, '<', date('Y-m-d', strtotime($to . ' +1 day')))
            ->whereRaw("$exactExpr BETWEEN ? AND ?", [$from, $to]);
    }

    /** itemSummary's money cast: strips ₱, commas and spaces. */
    private static function castMoney(string $expr): string
    {
        return DB::getDriverName() === 'pgsql'
            ? "COALESCE(NULLIF(REGEXP_REPLACE(COALESCE(($expr)::text, ''), '[^0-9\\.\\-]', '', 'g'), '')::numeric, 0)"
            : "CAST(REPLACE(REPLACE(REPLACE(COALESCE($expr,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))";
    }

    /** Every day from $from to $to (inclusive). */
    public static function span(string $from, string $to): array
    {
        $out = [];
        for ($t = strtotime($from), $end = strtotime($to); $t <= $end; $t += 86400) $out[] = date('Y-m-d', $t);

        return $out;
    }

    /** Consecutive days grouped into runs of at most $max days (one query per run). */
    private static function runs(array $days, int $max): array
    {
        sort($days);
        $runs = [];
        $cur = [];
        foreach ($days as $d) {
            $prev = $cur ? $cur[count($cur) - 1] : null;
            if ($cur && (count($cur) >= $max || date('Y-m-d', strtotime($prev . ' +1 day')) !== $d)) {
                $runs[] = $cur;
                $cur = [];
            }
            $cur[] = $d;
        }
        if ($cur) $runs[] = $cur;

        return $runs;
    }

    private static function cleanDays(iterable $dates): array
    {
        $out = [];
        foreach ($dates as $d) {
            $d = substr(trim((string) $d), 0, 10);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) $out[$d] = true;
        }

        return array_keys($out);
    }

    private static function dayBefore(string $day): string
    {
        return date('Y-m-d', strtotime($day . ' -1 day'));
    }

    private static function newToken(): string
    {
        return Str::random(10);
    }

    private static function entryKey(string $part, string $day, ?string $view = null): string
    {
        return 'owner_private:day:' . self::VERSION . self::suffix($view) . ':' . $part . ':' . $day;
    }

    /** The cache key part of a view (null: the current company, Company::cacheSuffix() as before). */
    private static function suffix(?string $view): string
    {
        return CompanyView::cacheSuffix($view ?? Company::current());
    }

    /** The view the parts are read for: the one given, else the current company. */
    private function view(): string
    {
        return $this->view ?? Company::current();
    }

    private static function tokKey(string $part, string $day): string
    {
        return 'owner_private:daytok:' . $part . ':' . $day;
    }

    private static function genKey(string $part): string
    {
        return 'owner_private:daygen:' . $part;
    }
}
