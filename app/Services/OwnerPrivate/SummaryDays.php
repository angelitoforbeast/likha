<?php

namespace App\Services\OwnerPrivate;

use App\Models\AppSetting;
use App\Services\RtsProjection;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\Lock;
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
 * The saved numbers of a day show at once, also when they are old or the day was changed; they are only called up to
 * date while two things hold (spec 334). Else the answer says "updating", and the background reads the day again.
 * - Their proof is the current one: the random marks of the day (a writer's touch() replaces it) and of its whole part
 *   (touchAll()), a value in app_settings for a mark that could not be saved, and for J&T the fingerprint of the sender
 *   mappings. A missing mark proves nothing, so a lost cache can only cause another read. Each read takes its marks
 *   right before its data, so a mark set during the read leaves the day marked.
 * - They are not too old: `today_seconds` for today and later, `fresh_minutes` for a past day within `recheck_days` of
 *   today, which covers the writers that do not touch (the J&T status tracker, the encoders); older days have no limit.
 *
 * Only a day that never had numbers is read for a request that waits. Changed and old days are read in the background
 * (owner-private:warm) after an open asked for its range. With no page open nothing is read (spec 332).
 *
 * Results stay in order by a ticket that each read takes right before its data. Under a lock, a result is saved only
 * over one with a lower ticket, and never over a current one when its own proof is not current. Each saved day is in
 * the cache and in a file (DayFiles), which is used when the cache does not have it.
 */
class SummaryDays
{
    public const PARTS = ['orders', 'ads', 'jnt', 'projection'];

    private const TZ = 'Asia/Manila';
    // Bumped when what a part stores changes shape, so old entries are never read as new ones.
    private const VERSION = 'v2';
    private const WANTED = 'owner_private:days:wanted';
    private const TICKET = 'owner_private:days:ticket';
    /** Below every ticket that starts from the clock (microseconds): the counter was lost and the store began at 1. */
    private const FIRST_TICKET = 1_600_000_000_000_000;
    private const READING = 'owner_private:days:reading';
    /** A read that has been going on for this long (seconds) is taken as dead, as its lock is. */
    private const READING_SECONDS = 900;
    private const SAVE = 'owner_private:days:save:';
    private const SAVE_SECONDS = 60;
    /** In app_settings, as it must outlive the cache: part of every proof, and replaced when a mark can't be saved. */
    private const EPOCH = 'owner_private_days_epoch';
    /** Seconds (one year). Anything that runs out earlier or later only causes another read. */
    private const KEEP = 31_536_000;
    // A failure of these leaves their columns empty instead of failing the page, as before spec 326.
    private const BEST_EFFORT = ['jnt', 'projection'];

    private array $memo = [];
    private ?DayFiles $files = null;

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

    /** These parts of these days are changed: they are read again after the next open. Never fails the writer. */
    public static function touch(array $parts, iterable $dates): void
    {
        $days = self::cleanDays($dates);
        $put = [];
        foreach (array_intersect($parts, self::PARTS) as $p) {
            foreach ($days as $d) $put[self::tokKey($p, $d)] = self::newToken();
        }
        self::mark($put);
    }

    /** Every day of these parts is changed. */
    public static function touchAll(array $parts): void
    {
        $put = [];
        foreach (array_intersect($parts, self::PARTS) as $p) $put[self::genKey($p)] = self::newToken();
        self::mark($put);
    }

    /**
     * Saves marks. If the cache refuses them, the old marks may still be there and would call old numbers current, so
     * a new value in app_settings then makes every saved day be read again.
     */
    private static function mark(array $marks): void
    {
        if (!$marks) return;
        try {
            if (Cache::putMany($marks, self::KEEP)) return;
            $why = 'the cache refused them';
        } catch (\Throwable $e) {
            $why = $e->getMessage();
        }
        try {
            AppSetting::set(self::EPOCH, self::newToken());
            Log::warning('owner_private days marks not saved, so every saved day will be read again: ' . $why);
        } catch (\Throwable $e) {
            Log::error('owner_private days marks not saved (' . implode(', ', array_keys($marks)) . '): ' . $why . '; ' . $e->getMessage());
        }
    }

    // ── What a range needs ───────────────────────────────────────────────

    /**
     * The days of each part item-summary reads for a range, as in itemSummary: orders and ads over the load range
     * (extended to the partial date), the projection over start..end, the J&T counts over end-60..end-1.
     *
     * @return array<string, list<string>>
     */
    public static function need(string $startDate, string $endDate, ?string $partialDate = null): array
    {
        $loadStart = ($partialDate !== null && $partialDate < $startDate) ? $partialDate : $startDate;
        $loadEnd   = ($partialDate !== null && $partialDate > $endDate) ? $partialDate : $endDate;

        return [
            'orders'     => self::span($loadStart, $loadEnd),
            'ads'        => self::span($loadStart, $loadEnd),
            'jnt'        => self::span(date('Y-m-d', strtotime($endDate . ' -60 days')), date('Y-m-d', strtotime($endDate . ' -1 day'))),
            'projection' => self::span($startDate, $endDate),
        ];
    }

    /** The range /owner/private opens with: the 30 days to yesterday. [start, end] */
    public static function defaultRange(): array
    {
        $end = Carbon::now(self::TZ)->subDay();

        return [$end->copy()->subDays(29)->toDateString(), $end->toDateString()];
    }

    // ── Reading ──────────────────────────────────────────────────────────

    /**
     * The parts a range needs, from what is saved. With a budget (seconds; null = no limit, 0 = read nothing), the days
     * that never had numbers are read while it lasts, today first. With $update, the changed and old days are too,
     * today last, so that it is still fresh at the end. The budget is checked between runs of days. Returns:
     * - parts:    part => day => rows, for every day that has numbers. When a J&T or projection read failed and a day
     *             of that part never had numbers, all its days are empty: some of them would look like a total;
     * - missing:  part => days without numbers (the numbers can't be shown yet);
     * - stale:    part => days whose numbers are changed or too old (to be read in the background);
     * - cold:     whether a day was missing when the call began, even if it was read (or failed) here;
     * - failed:   whether a part is empty because its read failed;
     * - ready / total: counts of part-days with numbers; computed: part-days read from the database on this call;
     * - as_of:    the oldest time of the stale days; newest: the newest time of all days (timestamps or null);
     * - seen:     the highest ticket known: a read that starts later has a higher one;
     * - tickets:  of each stale day, its ticket and the ticket of its last failed read (see waiting()).
     */
    public function load(array $need, ?float $budget, bool $update = false): array
    {
        $started = microtime(true);
        $marks = $this->marks($need);
        $entries = $this->saved($need);
        $s = self::judge($need, $entries, $marks);
        $cold = (bool) $s['missing'];
        $computed = 0;
        $failed = [];

        if (($budget === null || $budget > 0) && ($cold || ($update && $s['stale']))) {
            $today = Carbon::now(self::TZ)->toDateString();
            $past = fn (array $list) => array_map(fn ($days) => array_values(array_filter($days, fn ($d) => $d < $today)), $list);
            $late = fn (array $list) => array_map(fn ($days) => array_values(array_filter($days, fn ($d) => $d >= $today)), $list);
            $rounds = [$late($s['missing']), $past($s['missing'])];
            if ($update) array_push($rounds, $past($s['stale']), $late($s['stale']));
            $reading = self::startReading();
            try {
                foreach ($rounds as $list) {
                    // Cheap parts first. A part that failed here isn't tried again for its other days.
                    foreach (self::PARTS as $p) {
                        // The projection walks every order of a day in PHP: one day at a time under a budget, so the
                        // check between runs keeps the request near its budget.
                        $size = $budget === null ? 31 : ($p === 'projection' ? 1 : 7);
                        foreach (self::runs($list[$p] ?? [], $size) as $run) {
                            if (isset($failed[$p])) continue 2;
                            if ($budget !== null && microtime(true) - $started >= $budget) break 3;
                            $n = $this->read($p, $run, $entries);
                            if ($n === null) $failed[$p] = true;
                            $computed += (int) $n;
                        }
                    }
                }
            } finally {
                self::endReading($reading);
            }
            // A mark set during the reads counts.
            $marks = $this->marks($need);
            $s = self::judge($need, $entries, $marks);
        }

        // A failed read with no saved numbers to fall back on: its columns are empty on this answer.
        $empty = array_intersect_key($failed, $s['missing']);
        $s['missing'] = array_diff_key($s['missing'], $empty);
        $parts = [];
        foreach ($need as $p => $days) {
            $parts[$p] = [];
            foreach ($days as $d) {
                if (isset($empty[$p])) $parts[$p][$d] = [];
                elseif (isset($entries[$p][$d])) $parts[$p][$d] = $entries[$p][$d]['rows'];
            }
        }
        $total = array_sum(array_map('count', $need));

        return [
            'parts'    => $parts,
            'cold'     => $cold,
            'failed'   => (bool) $empty,
            'ready'    => $total - array_sum(array_map('count', $s['missing'])),
            'total'    => $total,
            'computed' => $computed,
        ] + $s;
    }

    /** What the page is told: how new the numbers are (times as Y-m-d H:i, Manila), and the ticket to ask again with. */
    public static function status(array $loaded): array
    {
        $time = fn (?int $at) => $at === null ? null : Carbon::createFromTimestamp($at, self::TZ)->format('Y-m-d H:i');
        $state = $loaded['failed'] ? 'failed' : ($loaded['stale'] ? 'updating' : 'fresh');

        return [
            'state'      => $state,
            'as_of'      => $state === 'fresh' ? null : $time($loaded['as_of'] ?? $loaded['newest']),
            'updated_at' => $time($loaded['newest']),
            'since'      => (string) $loaded['seen'],   // text: JavaScript has no exact numbers of this size
            'ready'      => $loaded['ready'] - count($loaded['tickets']),
            'total'      => $loaded['total'],
        ];
    }

    /**
     * Whether an update that began at the ticket $since is still going on: how many days that need it have not been
     * read since (days = 0: the new numbers are complete, even if a day was marked again in the meantime), and whether
     * the read of one of them failed since.
     *
     * @return array{days: int, failed: bool}
     */
    public static function waiting(array $loaded, int $since): array
    {
        $left = array_filter($loaded['tickets'], fn ($t) => $t[0] <= $since);

        return ['days' => count($left), 'failed' => (bool) array_filter($left, fn ($t) => $t[1] > $since)];
    }

    /** Which days have no numbers, which need a new read, and what is known of the times and the tickets. */
    private static function judge(array $need, array $entries, array $marks): array
    {
        $now = Carbon::now(self::TZ);
        $today = $now->toDateString();
        $recheckFrom = $now->copy()->subDays((int) config('owner_private.recheck_days', 60))->toDateString();
        $freshFor = 60 * (int) config('owner_private.fresh_minutes', 15);
        $todayFor = (int) config('owner_private.today_seconds', 120);

        $s = ['missing' => [], 'stale' => [], 'as_of' => null, 'newest' => null, 'seen' => $marks['ticket'], 'tickets' => []];
        foreach ($need as $p => $days) {
            foreach ($days as $d) {
                $e = $entries[$p][$d] ?? null;
                $failedAt = $marks['failed'][$p][$d] ?? 0;
                $s['seen'] = max($s['seen'], $failedAt, $e['n'] ?? 0);
                if ($e === null) {
                    $s['missing'][$p][] = $d;
                    continue;
                }
                if ($e['at'] === null) continue;   // the part's tables are not there: empty, nothing to read
                $limit = $d >= $today ? $todayFor : ($d >= $recheckFrom ? $freshFor : null);
                $age = $now->timestamp - $e['at'];
                $s['newest'] = max($s['newest'] ?? 0, $e['at']);
                if (self::proves($e, $marks['proof'][$p][$d]) && ($limit === null || ($age <= $limit && $age >= -300))) continue;
                $s['stale'][$p][] = $d;
                $s['tickets'][] = [$e['n'], $failedAt];
                $s['as_of'] = min($s['as_of'] ?? PHP_INT_MAX, $e['at']);
            }
        }

        return $s;
    }

    /** Whether an entry was read under the current proof. No proof (null) proves nothing. */
    private static function proves(array $entry, ?string $proof): bool
    {
        return $proof !== null && $entry['t'] === $proof;
    }

    /** The saved entry of each day, from the cache, else from its file (with $newest, the newer one of the two), or null. */
    private function saved(array $need, bool $newest = false): array
    {
        $keys = [];
        foreach ($need as $p => $days) foreach ($days as $d) $keys[] = self::entryKey($p, $d);
        $got = $keys ? Cache::many($keys) : [];
        $out = [];
        foreach ($need as $p => $days) {
            foreach ($days as $d) {
                $e = $got[self::entryKey($p, $d)] ?? null;
                $ok = is_array($e) && ($e['v'] ?? null) === self::VERSION && is_int($e['n'] ?? null) && is_int($e['at'] ?? null)
                    && is_array($e['rows'] ?? null) && array_key_exists('t', $e);
                if (!$ok) $e = null;
                if ($e === null || $newest) {
                    $f = $this->files()->get(self::VERSION, $p, $d);
                    if ($f !== null && ($e === null || $f['n'] > $e['n'])) $e = $f;
                }
                $out[$p][$d] = $e;
            }
        }

        return $out;
    }

    /**
     * Reads a run of days of a part, saves them and puts them into $entries; a day with a newer saved result gets that
     * one. Returns how many it read, or null when a J&T or projection read failed: nothing is saved and $entries stays
     * as it is. The failure of another part is thrown. Both leave their ticket on their days.
     */
    private function read(string $part, array $run, array &$entries): ?int
    {
        // The order matters: first the marks, then the ticket, then the data (see the class comment).
        $proof = $this->marksForRead($part, $run);
        $ticket = $this->ticket(max(array_map(fn ($d) => $entries[$part][$d]['n'] ?? 0, $run)));
        $at = Carbon::now(self::TZ)->timestamp;
        try {
            $rows = $this->compute($part, $run);
        } catch (\Throwable $e) {
            try {
                Cache::putMany(array_fill_keys(array_map(fn ($d) => self::failKey($part, $d), $run), $ticket), 3600);
            } catch (\Throwable) {
                // Without it the page waits until it sees no progress.
            }
            if (!in_array($part, self::BEST_EFFORT, true)) throw $e;
            Log::warning("owner_private {$part} days failed: " . $e->getMessage());

            return null;
        }
        if ($rows === null) {
            foreach ($run as $d) $entries[$part][$d] = ['t' => null, 'n' => 0, 'at' => null, 'rows' => []];   // nothing was read, nothing is kept

            return 0;
        }
        $new = [];
        foreach ($run as $d) $new[$d] = ['v' => self::VERSION, 't' => $proof[$d], 'n' => $ticket, 'at' => $at, 'rows' => $rows[$d] ?? []];
        foreach ($this->save($part, $new) as $d => $e) $entries[$part][$d] = $e;

        return count($run);
    }

    /**
     * Saves the results of a run, never over a newer one, and returns the entry that counts for each day. The file
     * comes first: when the cache is lost later, the file is not behind it. Without the lock (or when it was held so
     * long that it may have ended) nothing is saved. A result that isn't saved has no proof, so the answer it is in
     * says "updating" and the day is read again.
     */
    private function save(string $part, array $new): array
    {
        $lock = Cache::lock(self::SAVE . $part, self::SAVE_SECONDS);
        if (!self::waitFor($lock, (float) config('owner_private.save_wait', 10))) {
            Log::warning("owner_private {$part} days not saved: another save takes too long");

            return array_map(fn ($e) => ['t' => null] + $e, $new);
        }
        $locked = microtime(true);
        try {
            $need = [$part => array_keys($new)];
            $proof = $this->marks($need)['proof'][$part];
            $saved = $this->saved($need, true)[$part];
            $out = $new;
            $write = [];
            foreach ($new as $d => $e) {
                $old = $saved[$d];
                if ($old !== null && ($old['n'] >= $e['n'] || (self::proves($old, $proof[$d]) && !self::proves($e, $proof[$d])))) {
                    $out[$d] = $old;
                } else {
                    $write[$d] = $e;
                }
            }
            $put = [];
            foreach ($write as $d => $e) {
                if (microtime(true) - $locked > self::SAVE_SECONDS / 3) break;
                $this->files()->put(self::VERSION, $part, $d, $e);
                $put[self::entryKey($part, $d)] = $e;
            }
            $ok = $put && microtime(true) - $locked <= self::SAVE_SECONDS / 2 && Cache::putMany($put, self::KEEP);
            if ($write && (!$ok || count($put) < count($write))) {
                Log::warning("owner_private {$part} days not all saved: " . ($ok ? 'the save takes too long' : 'it took too long or the cache refused them'));
                foreach ($write as $d => $e) {
                    if (!$ok || !isset($put[self::entryKey($part, $d)])) $out[$d] = ['t' => null] + $e;
                }
            }

            return $out;
        } finally {
            $lock->release();
        }
    }

    /**
     * The ticket of a read that starts now: higher than every ticket given before and than $above (the saved ones of
     * its days). The counter starts from the clock, so it goes on above its old values when the cache loses it.
     */
    private function ticket(int $above): int
    {
        $clock = (int) (microtime(true) * 1_000_000);
        Cache::add(self::TICKET, $clock, self::KEEP);
        $n = (int) Cache::increment(self::TICKET);
        $least = max($above + 1, self::FIRST_TICKET);
        if ($n < $least) $n = (int) Cache::increment(self::TICKET, max($least, $clock) - $n);

        return max($n, $least);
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
        };
    }

    // ── The parts (the queries of itemSummary before spec 326, per day) ──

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

        $rows = DB::table('macro_output as mo')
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
        $rows = DB::table('ads_manager_reports')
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
    public static function jntQuery(string $from, string $to): Builder
    {
        $sender = Schema::hasColumn('from_jnts', 'sender_norm') ? 'fj.sender_norm' : "LOWER(TRIM(COALESCE(fj.sender,'')))";
        $jntCodClean = "CAST(REPLACE(REPLACE(REPLACE(COALESCE(fj.cod,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))";

        $parcels = DB::table('from_jnts as fj')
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

        return DB::query()->fromSub($parcels, 'j')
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
        foreach (self::jntQuery($from, $to)->get() as $r) {
            $out[substr((string) $r->d, 0, 10)][] = [$r->page_key, $r->item_key, $r->cod_val, $r->total, $r->rts_cnt, $r->del_cnt, $r->transit_cnt];
        }

        return $out;
    }

    /** RtsProjection's counts per order day (RtsProjection::dayPart). */
    private function projection(array $run): array
    {
        $p = new RtsProjection();
        $out = [];
        foreach ($run as $d) $out[$d] = $p->dayPart($d);

        return $out;
    }

    // ── Background ───────────────────────────────────────────────────────

    /** A page opened this range and found a day that is missing, changed or old: the warm takes it. */
    public static function want(string $label, array $need): void
    {
        try {
            $w = self::wanted();
            $w[$label] = ['need' => $need, 'at' => Carbon::now(self::TZ)->timestamp];
            Cache::forever(self::WANTED, $w);
        } catch (\Throwable $e) {
            Log::warning('owner_private days want failed: ' . $e->getMessage());
        }
    }

    /** The ranges asked for in the last wanted_minutes, newest first: label => ['need' => ..., 'at' => ...]. */
    public static function wanted(): array
    {
        $w = Cache::get(self::WANTED, []);
        if (!is_array($w)) return [];
        $since = Carbon::now(self::TZ)->timestamp - 60 * (int) config('owner_private.wanted_minutes', 10);
        $w = array_filter($w, fn ($e) => is_array($e) && ($e['at'] ?? 0) >= $since);
        uasort($w, fn ($a, $b) => $b['at'] <=> $a['at']);

        return $w;
    }

    /**
     * The scheduled warm: only the ranges a page asked for (wanted()), one range at a time under a lock per range (a
     * range a request is computing is skipped, and the next run takes it), missing days first then changed and old ones.
     *
     * @return array<string, array{computed:int, missing:int}|string>
     */
    public function warm(float $seconds): array
    {
        $deadline = microtime(true) + $seconds;
        $out = [];
        foreach (self::wanted() as $label => $entry) {
            $left = $deadline - microtime(true);
            if ($left <= 0) break;
            $lock = self::lock($label);
            if (!$lock->get()) {
                $out[$label] = 'busy';
                continue;
            }
            try {
                $r = $this->load((array) $entry['need'], $left, true);
                $out[$label] = ['computed' => $r['computed'], 'missing' => $r['total'] - $r['ready']];
            } finally {
                $lock->release();
            }
        }
        if ($out) $this->pruneFiles();

        return $out;
    }

    /** Removes the files no range can use, at most once a day. */
    public function pruneFiles(): void
    {
        if (Cache::add('owner_private:days:pruned', 1, 86400)) $this->files()->prune(self::VERSION, self::PARTS);
    }

    /**
     * One small step of owner-private:fill: the first days of $need without numbers (days that have some, even old or
     * changed ones, are left to an open page), at most fill_days of one part, the projection one day. It reads only
     * while no other heavy read is going on. Returns how many days it read, how many are left, and why it can't go
     * on (null = it can).
     *
     * @return array{read: int, left: ?int, stop: ?string}
     */
    public function fillStep(string $label, array $need): array
    {
        $lock = self::lock($label);
        if (!$lock->get()) return ['read' => 0, 'left' => null, 'stop' => 'a page is reading this range'];
        try {
            $entries = $this->saved($need);
            $missing = self::judge($need, $entries, ['ticket' => 0, 'failed' => [], 'proof' => array_map(fn ($days) => array_fill_keys($days, null), $need)])['missing'];
            $left = array_sum(array_map('count', $missing));
            foreach (self::PARTS as $p) {
                if (empty($missing[$p])) continue;
                $run = self::runs($missing[$p], $p === 'projection' ? 1 : max(1, (int) config('owner_private.fill_days', 3)))[0];
                $reading = self::startReading(true);
                if ($reading === null) return ['read' => 0, 'left' => $left, 'stop' => 'another read is going on'];
                try {
                    $n = $this->read($p, $run, $entries);
                } finally {
                    self::endReading($reading);
                }
                if ($n === null) return ['read' => 0, 'left' => $left, 'stop' => "failed: the $p read"];
                // Days that were read but not saved would be read again by every next step.
                if ($n > 0 && in_array(null, $this->saved([$p => $run])[$p], true)) {
                    return ['read' => $n, 'left' => $left, 'stop' => "failed: the $p days could not be saved"];
                }
                if ($n > 0) return ['read' => $n, 'left' => $left - $n, 'stop' => null];
                $left -= count($missing[$p]);   // the part's tables are not there
            }

            return ['read' => 0, 'left' => $left, 'stop' => null];
        } finally {
            $lock->release();
        }
    }

    /**
     * Adds a heavy read to the list of those going on, so that the fill can keep away. With $alone, only when there
     * is no other. Returns its id, or null when it must not start. A list that can't be kept never stops a page.
     */
    private static function startReading(bool $alone = false): ?string
    {
        $id = self::newToken();
        try {
            $lock = Cache::lock(self::READING . ':lock', 10);
            $mine = self::waitFor($lock, 2);
            if (!$mine && $alone) return null;
            try {
                $list = self::readings();
                if ($alone && $list) return null;
                Cache::put(self::READING, $list + [$id => Carbon::now(self::TZ)->timestamp], self::READING_SECONDS);
            } finally {
                if ($mine) $lock->release();
            }
        } catch (\Throwable $e) {
            Log::warning('owner_private days reading list failed: ' . $e->getMessage());
            if ($alone) return null;
        }

        return $id;
    }

    private static function endReading(?string $id): void
    {
        try {
            $lock = Cache::lock(self::READING . ':lock', 10);
            $mine = self::waitFor($lock, 2);
            try {
                $list = self::readings();
                unset($list[$id]);
                Cache::put(self::READING, $list, self::READING_SECONDS);
            } finally {
                if ($mine) $lock->release();
            }
        } catch (\Throwable $e) {
            Log::warning('owner_private days reading list failed: ' . $e->getMessage());
        }
    }

    /** The heavy reads going on: id => when it started. */
    private static function readings(): array
    {
        $since = Carbon::now(self::TZ)->timestamp - self::READING_SECONDS;

        return array_filter((array) Cache::get(self::READING, []), fn ($at) => is_int($at) && $at >= $since);
    }

    /** Takes the lock, waiting for it at most $seconds of real time. */
    private static function waitFor(Lock $lock, float $seconds): bool
    {
        $until = microtime(true) + $seconds;
        while (!$lock->get()) {
            if (microtime(true) >= $until) return false;
            usleep(100_000);
        }

        return true;
    }

    /** One computation per range at a time (the request's inline part and the warm). */
    public static function lock(string $label): Lock
    {
        return Cache::lock('owner_private:days:lock:' . md5($label), 900);
    }

    public static function label(string $start, string $end, ?string $partial): string
    {
        return $start . '|' . $end . ($partial !== null ? '|' . $partial : '');
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /**
     * Of every part-day of $need, in one cache call: its current proof (null = nothing can prove it) and the ticket of
     * its last failed read; and the ticket counter.
     *
     * @return array{proof: array, failed: array, ticket: int}
     */
    private function marks(array $need): array
    {
        $keys = [self::TICKET];
        foreach ($need as $p => $days) {
            $keys[] = self::genKey($p);
            foreach ($days as $d) array_push($keys, self::tokKey($p, $d), self::failKey($p, $d));
        }
        $got = Cache::many($keys);
        $epoch = self::epoch();
        $out = ['proof' => [], 'failed' => [], 'ticket' => (int) ($got[self::TICKET] ?? 0)];
        foreach ($need as $p => $days) {
            $base = [$got[self::genKey($p)] ?? null, $epoch, $p === 'jnt' ? self::mappingsPrint() : ''];
            foreach ($days as $d) {
                $all = [...$base, $got[self::tokKey($p, $d)] ?? null];
                $out['proof'][$p][$d] = in_array(null, $all, true) ? null : implode('.', $all);
                $out['failed'][$p][$d] = (int) ($got[self::failKey($p, $d)] ?? 0);
            }
        }

        return $out;
    }

    /** The proofs to read these days under. Missing marks are made first; add() never replaces a writer's mark. */
    private function marksForRead(string $part, array $run): array
    {
        $keys = array_merge([self::genKey($part)], array_map(fn ($d) => self::tokKey($part, $d), $run));
        $got = Cache::many($keys);
        foreach ($keys as $k) {
            if (($got[$k] ?? null) === null) Cache::add($k, self::newToken(), self::KEEP);
        }

        return $this->marks([$part => $run])['proof'][$part];
    }

    /** The value that mark() replaces when the cache refuses a mark (one light lookup); null when it can't be read. */
    private static function epoch(): ?string
    {
        try {
            return (string) (DB::table('app_settings')->where('key', self::EPOCH)->value('value') ?? '0');
        } catch (\Throwable) {
            try {
                return Schema::hasTable('app_settings') ? null : '0';
            } catch (\Throwable) {
                return null;
            }
        }
    }

    /**
     * A fingerprint of page_sender_mappings (small): a changed mapping changes what every J&T day counts. Null when it
     * can't be read. It is never kept between reads, so each one is compared with the mappings it started from.
     */
    private static function mappingsPrint(): ?string
    {
        try {
            $rows = DB::table('page_sender_mappings')->orderBy('id')->get(['id', 'PAGE', 'SENDER_NAME'])
                ->map(fn ($r) => $r->id . "\x1f" . $r->PAGE . "\x1f" . $r->SENDER_NAME)->all();

            return substr(md5(implode("\x1e", $rows)), 0, 12);
        } catch (\Throwable) {
            return null;
        }
    }

    private function files(): DayFiles
    {
        return $this->files ??= app(DayFiles::class);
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

    private static function newToken(): string
    {
        return Str::random(16);
    }

    private static function entryKey(string $part, string $day): string
    {
        return 'owner_private:day:' . self::VERSION . ':' . $part . ':' . $day;
    }

    private static function tokKey(string $part, string $day): string
    {
        return 'owner_private:daytok:' . $part . ':' . $day;
    }

    private static function failKey(string $part, string $day): string
    {
        return 'owner_private:dayfail:' . $part . ':' . $day;
    }

    private static function genKey(string $part): string
    {
        return 'owner_private:daygen:' . $part;
    }
}
