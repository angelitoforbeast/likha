<?php

namespace App\Support\CompanyMove;

use App\Support\Company;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * Spec 372 S-372.B: copies a table in id batches. The progress (app_settings `company_move.<co>.<table>`) is written in
 * the same transaction as each batch, so a stopped run continues after the last committed batch, and a second run adds
 * nothing (rows whose moved id exists are left alone). No INSERT IGNORE.
 *
 * Live (history, resync: both servers working): a row that hits a unique key held by a row the target made itself
 * (outside the moved range, e.g. a botfield the bot saved after the switch) is left out and counted as "kept"; the
 * target's newer row wins. A hit on a moved row stops the table. Throttle, lock-wait backoff and a stop flag keep the
 * run safe for hours.
 *
 * 372v: the source is live; a row it deletes and inserts again gets a new id with the same unique key. The moved row of
 * the old id (its source row gone) is stale: before a batch is written it is deleted in the batch's transaction and
 * counted as "replaced" (recent, catchup and every other insert path).
 */
class Copier
{
    /** The id window resync() starts with (Windows makes it smaller after a 3024). */
    private const RESYNC_WINDOW = 10000;

    /** Set by tests: the pause between batches and after a lock wait. */
    public static ?\Closure $sleeper = null;

    private Mapper $mapper;

    private Writer $writer;

    private bool $live = false;

    private int $maxRowsPerSecond = 0;

    private int $lockRetries = 5;

    /** @var array<string, int> */
    public array $kept = [];

    public function __construct(private Context $ctx)
    {
        $this->mapper = new Mapper($ctx);
        $this->writer = new Writer($ctx);
    }

    public function writer(): Writer
    {
        return $this->writer;
    }

    /** History and resync: both servers are working (collisions with the target's own new rows are kept, see above). */
    public function live(bool $live = true, int $maxRowsPerSecond = 0): static
    {
        $this->live = $live;
        $this->maxRowsPerSecond = max(0, $maxRowsPerSecond);

        return $this;
    }

    /** --confirm-live (the live target): batches of at most LIVE_BATCH rows, so each transaction holds its locks briefly. */
    public bool $liveTarget = false;

    public const LIVE_BATCH = 1000;

    /**
     * 372p: the most ids in one IN list. MySQL gives up its range optimizer on a long list (warning 3170,
     * range_optimizer_max_mem_size: 5,000 ids did, 2,500 did not) and scans a whole index instead.
     */
    public const IN_CHUNK = 1000;

    public function batch(): int
    {
        $b = max(1, (int) config('company_move.batch', 5000));

        return $this->liveTarget ? min($b, self::LIVE_BATCH) : $b;
    }

    // ---- setup and history -------------------------------------------------------------------------------------------

    /** @return array{inserted: int, skipped: int, kept: int, seconds: float} */
    public function copy(string $table): array
    {
        if (Catalog::strategy($table) === 'skip' || $table === OrderRows::TABLE) return ['inserted' => 0, 'skipped' => 0, 'kept' => 0, 'seconds' => 0.0];
        $specials = new Specials($this->ctx, $this);
        if (in_array($table, Specials::OWN, true)) return $specials->run($table, $this->live);
        $now = (int) $this->ctx->source()->table($table)->max(Catalog::pk($table));
        $stats = $this->copyRows($table, $now);
        $specials->after($table);

        return $stats;
    }

    /**
     * The first touch of a table: its watermark, its reserved top and the reservation on the target.
     *
     * The reservation (ALTER TABLE ... AUTO_INCREMENT on MySQL) is DDL: MySQL commits the open transaction on it, so it
     * runs on its own, before the transaction that saves the progress. A run stopped between the two finds no progress
     * and does both again (the same or a higher top; the moved range is checked empty first), so the progress never says
     * reserved when the target was not. A table with no source rows gets no reservation until its first row (reserve()).
     */
    public function start(string $table): array
    {
        $p = $this->ctx->progress($table);
        if ($p !== null) return $p;
        $pk = Catalog::pk($table);
        $src = $this->ctx->source();
        $w = (int) $src->table($table)->max($pk);
        $min = (int) $src->table($table)->min($pk);
        $top = Reservation::top($this->ctx, $table);
        $used = $this->ctx->target()->table($table)->whereBetween($pk, [$this->ctx->offset + 1, $top])->count();
        if ($used > 0) throw new RuntimeException("Refused: $table already has $used rows with ids in the moved range (" . ($this->ctx->offset + 1) . "..$top).");
        $reserve = $pk === 'id' && $w > 0;
        $p = ['w' => $w, 'min' => $min, 'last' => $min > 0 ? $min - 1 : 0, 'top' => $top, 'rows' => 0, 'skipped' => 0, 'kept' => 0,
            'started_at' => now()->toDateTimeString(), 'secs' => 0.0, 'done' => false, 'reserved' => $pk !== 'id' || $reserve];
        if ($reserve) $this->writer->reserve($table, $top); // DDL: outside any transaction (Writer::reserve refuses inside one)
        // 372p: a lock wait on the first progress row (two history workers write app_settings side by side) backs off and
        // tries again like a batch
        $this->retrying(fn () => $this->ctx->target()->transaction(function () use ($table, $p, $top) {
            if ($table === 'macro_output') {
                $this->writer->setting('company.' . $this->ctx->co . '.moved.macro_output', json_encode(['offset' => $this->ctx->offset, 'top' => $top]));
                MovedOrders::flush();
            }
            $this->save($table, $p);
        }));

        return $p;
    }

    /**
     * The reservation of a table that had no source rows at its start, made before its first row is written (outside any
     * transaction, like start()). Progress saved before this change has no 'reserved': it was reserved in start().
     */
    private function reserve(string $table, array &$p): void
    {
        if ($p['reserved'] ?? true) return;
        $this->writer->reserve($table, (int) $p['top']);
        $p['reserved'] = true;
        $this->save($table, $p);
    }

    /** @return array{inserted: int, skipped: int, kept: int, seconds: float, replaced: int} */
    public function copyRows(string $table, ?int $upTo = null): array
    {
        $t0 = $runStart = microtime(true);
        $p = $this->start($table);
        if ($upTo !== null && $upTo > $p['w']) {
            if ($this->ctx->offset + $upTo > $p['top']) {
                throw new RuntimeException("Refused: $table source id $upTo is above the reserved range (top " . $p['top'] . '); run --plan and raise the margin.');
            }
            $p['w'] = $upTo;
            $p['done'] = false;
        }
        if ($p['w'] > $p['last']) $this->reserve($table, $p);
        $pk = Catalog::pk($table);
        $batch = $this->batch();
        $inserted = $skipped = $kept = $replaced = 0;
        // the batch is a row limit; after a 3024 it is halved like an id window (Windows)
        $win = new Windows($table, $pk, $batch);
        // 372p: where a batch's time goes (seconds): the source read, prepare (map and the existence check on the target),
        // the insert transaction, and the throttle's pause. Totals per table in the result; one line per batch with -v.
        $timing = ['read_s' => 0.0, 'prepare_s' => 0.0, 'insert_s' => 0.0, 'sleep_s' => 0.0];
        $batchNo = 0;
        while (true) {
            $this->checkStop();
            $tb = microtime(true);
            $rows = $win->attempt(
                fn (int $n) => $this->ctx->source()->table($table)->where($pk, '>', $p['last'])->where($pk, '<=', $p['w'])->orderBy($pk)->limit($n)->get(),
                fn (int $n) => "the $n rows after id {$p['last']}");
            $tRead = microtime(true);
            if ($rows->isEmpty()) break;
            [$fresh, $skip] = $this->prepare($table, $rows->map(fn ($r) => (array) $r)->all());
            $tPrepare = microtime(true);
            $p['last'] = (int) $rows->last()->{$pk};
            // 372p: the batch's progress is built on a copy and taken over only after the commit (the arrow function took $p
            // by value, so rows, skipped, kept and secs were saved per batch, not summed: the run's rows per second were
            // wrong); a retried batch starts again from the committed progress
            [$k, $p, $r] = $this->retrying(fn () => $this->ctx->target()->transaction(function () use ($table, $fresh, $p, $skip, $t0) {
                // 372p review C1: the session that commits must hold the run's lock. A silent reconnect (Laravel retries a
                // lost connection on a read outside a transaction, e.g. prepare's existence check) gives a new session
                // without it: taken again here when free, else the batch rolls back and the run stops
                $this->ctx->keepLock();
                [$k, $r] = $this->insertLive($table, $fresh);
                $this->orderRows($table, $fresh);
                $this->userRows($table, $fresh);
                $p['rows'] += count($fresh) - $k;
                $p['skipped'] += $skip;
                $p['kept'] = ($p['kept'] ?? 0) + $k;
                $p['secs'] = round(($p['secs'] ?? 0) + microtime(true) - $t0, 3);
                $this->save($table, $p);

                return [$k, $p, $r];
            }));
            $t0 = microtime(true);
            $inserted += count($fresh) - $k;
            $skipped += $skip;
            $kept += $k;
            $replaced += $r;
            $slept = $this->throttle(count($fresh), microtime(true) - $tb);
            $batchTimes = ['read_s' => $tRead - $tb, 'prepare_s' => $tPrepare - $tRead, 'insert_s' => $t0 - $tPrepare, 'sleep_s' => $slept];
            foreach ($batchTimes as $key => $v) $timing[$key] += $v;
            $batchNo++;
            // counts and seconds only: never a value, an id or SQL
            if ($this->reporter !== null) {
                ($this->reporter)(sprintf('  %s batch %d: rows %d, written %d, read %.3f s, prepare %.3f s, insert %.3f s, sleep %.3f s',
                    $table, $batchNo, $rows->count(), count($fresh) - $k, ...array_values($batchTimes)));
            }
        }
        if (!$p['done']) {
            $p['done'] = true;
            $this->save($table, $p);
        }

        // 372p review C3: seconds is this run's time, like inserted and the timings; table_secs is the table's total over
        // every run (the progress row's secs)
        return ['inserted' => $inserted, 'skipped' => $skipped, 'kept' => $kept, 'seconds' => round(microtime(true) - $runStart, 3),
            'table_secs' => (float) ($p['secs'] ?? 0)] + array_map(fn ($v) => round($v, 3), $timing) + ['replaced' => $replaced];
    }

    /** 372p: set by the command with -v: one line per copyRows batch (table, counts and seconds only). */
    public ?\Closure $reporter = null;

    // ---- recent ------------------------------------------------------------------------------------------------------

    /**
     * The recent rows of $table (Phases::RECENT). The reservation is made first; the history watermark is not moved.
     *
     * 372v: a unique key held by a row the target made itself leaves the source row out (kept, as history does); a stale
     * moved row (its source row deleted, the key inserted again under a new id) is replaced.
     *
     * @param array<string, ?int> $firstIds the first recent id of each table done so far (parents before children)
     * @return array{inserted: int, skipped: int, kept: int, replaced: int, seconds: float, from: ?int}
     */
    public function copyRecent(string $table, string $cutoff, array &$firstIds): array
    {
        $t0 = microtime(true);
        $rule = Phases::RECENT[$table];
        $pk = Catalog::pk($table);
        $src = $this->ctx->source();
        $started = $this->start($table);
        $hi = (int) $src->table($table)->max($pk);
        $from = null;
        $none = false;
        if (isset($rule['since'])) {
            $from = Phases::firstIdSince($src, $table, $rule['since'], $cutoff, $pk);
            $firstIds[$table] = $from;
            if ($from === null) $none = true;
        }
        if (isset($rule['parent'])) {
            [$col, $parent] = $rule['parent'];
            // a parent copied in an earlier run (--table): its first recent id from its progress
            if (!array_key_exists($parent, $firstIds)) $firstIds[$parent] = $this->ctx->progress($parent)['recent']['from'] ?? null;
            if (($firstIds[$parent] ?? null) === null) $none = true;
            elseif ($pk === $col) $from = max((int) $from, (int) $firstIds[$parent]);
        }
        $inserted = $skipped = $kept = $replaced = 0;
        if (!$none) {
            $filter = $this->recentFilter($rule, $cutoff, $firstIds);
            $lo = $from ?? (int) $src->table($table)->min($pk);
            $window = isset($rule['scan']) ? 50000 : $this->batch();
            if ($hi > 0) {
                $this->reserve($table, $started);
                $read = fn (int $a, int $b) => $src->table($table)->whereBetween($pk, [$a, $b])->where($filter)->orderBy($pk)->get()->map(fn ($r) => (array) $r)->all();
                Windows::walk($table, $pk, $lo, $hi, $window, $read, function (array $rows) use ($table, &$inserted, &$skipped, &$kept, &$replaced) {
                    if ($rows === []) return;
                    [$fresh, $skip] = $this->prepare($table, $rows);
                    [$k, $r] = $this->retrying(fn () => $this->ctx->target()->transaction(function () use ($table, $fresh) {
                        $kr = $this->insertLive($table, $fresh, true);
                        $this->orderRows($table, $fresh);

                        return $kr;
                    }));
                    $inserted += count($fresh) - $k;
                    $skipped += $skip;
                    $kept += $k;
                    $replaced += $r;
                });
            }
        }
        // recorded also when no row was recent: catchup and verify read the table's recent scope from here (hi: the
        // source's last id when recent ran; rows above it are new)
        $p = $this->ctx->progress($table);
        $p['recent'] = ['cutoff' => $cutoff, 'from' => $none ? null : $from, 'hi' => $hi, 'rows' => $inserted, 'at' => now()->toDateTimeString()];
        $this->save($table, $p);

        return ['inserted' => $inserted, 'skipped' => $skipped, 'kept' => $kept, 'replaced' => $replaced, 'seconds' => round(microtime(true) - $t0, 3), 'from' => $none ? null : $from];
    }

    /** The rows a recent rule picks beyond the id range (parent ids, scan conditions). */
    private function recentFilter(array $rule, string $cutoff, array $firstIds): \Closure
    {
        return function ($query) use ($rule, $cutoff, $firstIds) {
            if (isset($rule['parent'])) $query->where($rule['parent'][0], '>=', (int) $firstIds[$rule['parent'][1]]);
            if (isset($rule['scan'])) {
                [$col, $op, $v] = $rule['scan'];
                match ($op) {
                    'null' => $query->whereNull($col),
                    'in' => $query->whereIn($col, $v),
                    default => $query->where($col, $op, $v === 'cutoff' ? $cutoff : $v),
                };
            }
        };
    }

    /**
     * Where a table's copied rows are (catchup, verify). A table copied whole (setup, or its history done): from its
     * first id to its watermark. A recent table before its history: from its first recent id (since and parent rules;
     * only rows above `hi` when none was recent), with its rule's filter (parent ids, scan conditions).
     *
     * Null: a recent table whose recent run left no record (before this change, when no row was recent).
     *
     * @return array{lo: int, filter: ?\Closure, hi: int, recent: bool}|null
     */
    public function scopeOf(string $table, array $p): ?array
    {
        if (isset(Phases::RECENT[$table]) && empty($p['done']) && !isset($p['recent'])) return null;
        if (!isset(Phases::RECENT[$table]) || !empty($p['done'])) {
            return ['lo' => max(0, (int) $p['min']), 'filter' => null, 'hi' => (int) $p['w'], 'recent' => false];
        }
        $rule = Phases::RECENT[$table];
        $pk = Catalog::pk($table);
        $hi = (int) ($p['recent']['hi'] ?? $p['w']);
        $from = $p['recent']['from'] ?? null;
        $firstIds = [];
        $ranged = isset($rule['since']);
        if (isset($rule['parent'])) {
            [$col, $parent] = $rule['parent'];
            $pp = $this->ctx->progress($parent);
            // a parent with no recent row: its rows above its own `hi` are the new ones
            $firstIds[$parent] = $pp['recent']['from'] ?? (isset($pp['recent']) ? (int) ($pp['recent']['hi'] ?? $pp['w']) + 1 : PHP_INT_MAX);
            if ($pk === $col) $ranged = true;
            if ($pk === $col && $from === null && !isset($rule['since'])) $from = $firstIds[$parent];
        }
        $lo = $ranged ? (int) ($from ?? $hi + 1) : max(0, (int) $p['min']);
        $filter = isset($rule['parent']) || isset($rule['scan']) ? $this->recentFilter($rule, (string) $p['recent']['cutoff'], $firstIds) : null;

        return ['lo' => $lo, 'filter' => $filter, 'hi' => $hi, 'recent' => true];
    }

    // ---- catchup -----------------------------------------------------------------------------------------------------

    /** The id window catchup() starts with (Windows makes it smaller after a 3024). */
    private const CATCHUP_WINDOW = 5000;

    /**
     * Spec 372 review 1: after the freeze (the source company's site in maintenance, its scheduler, queues and workers
     * stopped), every setup and recent table is brought level with the source: its copied scope (scopeOf) is compared
     * row by row in id windows (both sides, whole rows: updated_at is not kept by every write, e.g. raw UPDATEs of
     * macro_output), and moved rows that differ are updated, missing ones inserted (a recent table: those its rule picks,
     * and every new row it picks) and ones the source no longer has deleted. insert_only tables get their new rows only.
     * Run warm too (before the freeze) to see the time; only a run after the freeze mark lets company:activate go on.
     *
     * @return array{inserted: int, updated: int, deleted: int, kept: int, replaced: int, seconds: float}
     */
    public function catchup(string $table): array
    {
        $t0 = microtime(true);
        $out = ['inserted' => 0, 'updated' => 0, 'deleted' => 0, 'kept' => 0, 'replaced' => 0, 'seconds' => 0.0];
        if (Catalog::strategy($table) === 'skip' || $table === OrderRows::TABLE) return $out;
        $specials = new Specials($this->ctx, $this);
        if (in_array($table, Specials::OWN, true)) {
            $out['inserted'] = $specials->run($table, false)['inserted'];
            $out['seconds'] = round(microtime(true) - $t0, 3);

            return $out;
        }
        $p = $this->ctx->progress($table);
        if ($p === null) throw new RuntimeException("Refused: $table was never copied; run --phase=setup and --phase=recent first.");
        // 372k review A: never after activation (the company's rows on the target are its own by then)
        if (\App\Support\Company::isActive($this->ctx->co)) throw new RuntimeException("Refused: {$this->ctx->co} is active; catchup runs only before company:activate.");
        $pk = Catalog::pk($table);
        $insertOnly = !empty(Catalog::get($table)[3]['insert_only']);
        $scope = $this->scopeOf($table, $p);
        if ($scope === null) throw new RuntimeException("Refused: $table has no recent run recorded; run --phase=recent again (it adds only missing rows).");
        $src = $this->ctx->source();
        $max = (int) $src->table($table)->max($pk);
        if (!$scope['recent']) {
            // a whole table's new rows: the copy's own path (watermark, reservation, progress per batch)
            $s = $this->copyRows($table, $max);
            $out['inserted'] += $s['inserted'];
            $out['kept'] += $s['kept'];
            $out['replaced'] += $s['replaced'];
            $walkHi = $scope['hi'];
        } else {
            if ($this->ctx->offset + $max > (int) $p['top']) {
                throw new RuntimeException("Refused: $table source id $max is above the reserved range (top " . $p['top'] . '); run --plan and raise the margin.');
            }
            if ($max > 0) $this->reserve($table, $p);
            $walkHi = max($max, $scope['hi']); // rows deleted at the top of the source are still on the target
        }
        $lo = $insertOnly ? max($scope['lo'], $scope['hi'] + 1) : $scope['lo'];
        if (!($insertOnly && !$scope['recent']) && $walkHi >= $lo && $walkHi > 0) {
            $filter = $scope['filter'];
            $o = $this->ctx->offset;
            $tgt = $this->ctx->target();
            // 372j: blocks whose source and target checksums are the ones recorded when catchup last left them level are
            // not read (Checksums); the rest are read and compared row by row
            $sums = Checksums::eligible($table);
            $record = $sums ? Checksums::load($this->ctx, 'catchup', $table) : [];
            if ($sums) $out += ['blocks_read' => 0, 'blocks_skipped' => 0];
            $read = function (int $a, int $b) use ($table, $pk, $src, $tgt, $filter, $o, $walkHi, $sums, &$record) {
                $this->checkStop();
                $b = min($b, $walkHi); // a window may reach past the end: above it are the target's own rows (ids past the reserved top)
                $todo = null;
                $ranges = [[$a, $b]];
                if ($sums) {
                    $ss = Checksums::sums($src, $table, $pk, $a, $b);
                    $ts = Checksums::sums($tgt, $table, $pk, $a, $b, $o);
                    $todo = [];
                    foreach (Checksums::blocks($a, $b) as $k => $bounds) {
                        $sv = $ss[$k] ?? '0';
                        if (!Checksums::holds($record[$k] ?? null, $bounds, $sv, $ts[$k] ?? '0')) $todo[$k] = [$bounds, $sv];
                    }
                    $ranges = self::ranges(array_column($todo, 0));
                }
                $rows = [];
                $have = collect();
                $picked = $filter === null ? null : collect();
                foreach ($ranges as [$x, $y]) {
                    array_push($rows, ...$src->table($table)->whereBetween($pk, [$x, $y])->orderBy($pk)->get()->map(fn ($r) => (array) $r)->all());
                    $have = $have->union($tgt->table($table)->whereBetween($pk, [$x + $o, $y + $o])->get()->keyBy(fn ($r) => (int) $r->{$pk}));
                    if ($filter !== null) $picked = $picked->union($src->table($table)->whereBetween($pk, [$x, $y])->where($filter)->pluck($pk)->map(fn ($v) => (int) $v + $o)->flip());
                }

                return [$rows, $have, $picked, $todo, $a, $b];
            };
            $windows = 0;
            $level = function (array $data) use ($table, $pk, $insertOnly, $o, $tgt, &$out, &$record, &$windows) {
                $tb = microtime(true);
                [$rows, $have, $picked, $todo, $a, $b] = $data;
                $sourceIds = array_flip(array_map(fn ($r) => (int) $r[$pk] + $o, $rows));
                $written = 0;
                if (!$insertOnly) {
                    $gone = array_values(array_filter($have->keys()->all(), fn ($id) => !isset($sourceIds[$id])));
                    if ($gone !== []) {
                        $n = $this->writer->delete($table, $gone);
                        $out['deleted'] += $n;
                        $written += $n;
                    }
                }
                $fresh = [];
                foreach ($rows === [] ? [] : $this->expected($table, $rows) as $r) {
                    $id = (int) $r[$pk];
                    $t = $have->get($id);
                    if ($t !== null) {
                        if ($insertOnly || Compare::rows($this->ctx, $table, $r, (array) $t) === []) continue;
                        $this->retrying(fn () => $this->writer->update($table, $id, $r));
                        $out['updated']++;
                        $written++;
                    } elseif ($picked === null || $picked->has($id)) {
                        $fresh[] = $r;
                    }
                }
                if ($fresh !== []) {
                    [$k, $r] = $this->retrying(fn () => $this->ctx->target()->transaction(function () use ($table, $fresh) {
                        $kr = $this->insertLive($table, $fresh);
                        $this->orderRows($table, $fresh);
                        $this->userRows($table, $fresh);

                        return $kr;
                    }));
                    $out['inserted'] += count($fresh) - $k;
                    $out['kept'] += $k;
                    $out['replaced'] += $r;
                    $written += $r;
                    $written += count($fresh);
                }
                if ($todo !== null) {
                    // the blocks just made level: their source checksum read before the rows (a change since makes the next
                    // run read them again), their target checksum read now, after the writes
                    $ts = $todo === [] ? [] : Checksums::sums($tgt, $table, $pk, $a, $b, $o);
                    foreach ($todo as $k => [$bounds, $sv]) $record[$k] = [$bounds[0], $bounds[1], $sv, $ts[$k] ?? '0'];
                    $out['blocks_read'] += count($todo);
                    $out['blocks_skipped'] += count(Checksums::blocks($a, $b)) - count($todo);
                    if ($todo !== [] && ++$windows % 20 === 0) Checksums::save($this->ctx, 'catchup', $table, $record);
                }
                $this->throttle($written, microtime(true) - $tb);
            };
            // 372l: a 3024 in the write step (its target reads: keys, the checksum after the writes) reads the window again,
            // halved; leveling is idempotent from a fresh read, so what was already written is found level
            $this->ctx->cappedTarget(fn () => Windows::walk($table, $pk, $lo, $walkHi, self::CATCHUP_WINDOW, $read, $level,
                Checksums::block(), Checksums::block(), true));
            if ($sums) Checksums::save($this->ctx, 'catchup', $table, $record);
        }
        $specials->after($table);
        $p = $this->ctx->progress($table);
        $p['caught_up_at'] = now()->toDateTimeString();
        $this->save($table, $p);
        $out['seconds'] = round(microtime(true) - $t0, 3);

        return $out;
    }

    /**
     * Block bounds [first, last] (ascending) merged into ranges where they touch.
     *
     * @param array<int, array{0: int, 1: int}> $bounds
     * @return array<int, array{0: int, 1: int}>
     */
    public static function ranges(array $bounds): array
    {
        $out = [];
        foreach ($bounds as [$x, $y]) {
            $last = count($out) - 1;
            if ($last >= 0 && $out[$last][1] + 1 >= $x) $out[$last][1] = max($out[$last][1], $y);
            else $out[] = [$x, $y];
        }

        return $out;
    }

    // ---- shared ------------------------------------------------------------------------------------------------------

    /**
     * Mapped rows that are not on the target yet, and the number left out (another company's row, a shared row the
     * target already has, a skip_on value the target already holds).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public function prepare(string $table, array $rows): array
    {
        $mapped = $this->expected($table, $rows);
        $skipped = count($rows) - count($mapped);
        if ($mapped === []) return [[], $skipped];
        $pk = Catalog::pk($table);
        // 372p: the moved ids of the batch as one primary-key range, not an IN list of every id: MySQL gives up its range
        // optimizer on a list of 5,000 ids (warning 3170, range_optimizer_max_mem_size) and scans a whole index instead
        // (1 to 10 s per batch on chatbot_replies). Ids inside the span that are not in the batch do no harm: only has() is
        // used. The moved range holds moved rows only, so the span reads at most the source rows of the same span.
        $ids = array_map(fn ($r) => (int) $r[$pk], $mapped);
        $have = $this->ctx->target()->table($table)->whereBetween($pk, [min($ids), max($ids)])->pluck($pk)->map(fn ($v) => (int) $v)->flip();

        return [array_values(array_filter($mapped, fn ($r) => !$have->has((int) $r[$pk]))), $skipped];
    }

    /**
     * The rows the target must hold for these source rows (verify uses the same answer).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public function expected(string $table, array $rows): array
    {
        $mapped = [];
        foreach ($rows as $r) {
            $m = $this->mapper->map($table, $r);
            if ($m !== null) $mapped[] = $m;
        }
        $o = Catalog::get($table)[3];
        // Owner's ruling (2026-12-13): the rows of the botcake:stress-page test pages are never moved
        foreach ($o['page_ids'] ?? [] as $col) {
            $before = count($mapped);
            $mapped = array_values(array_filter($mapped, fn ($r) => !Specials::isStressPageId($r[$col] ?? null)));
            $this->count($table, 'stress', $before - count($mapped));
        }
        // Owner's ruling (2026-12-13): a shared channel name's page-level rows stay the target's (SharedChannels)
        if (!empty($o['shared_pages']) && $mapped !== [] && ($channels = SharedChannels::names($this->ctx)) !== []) {
            foreach ($o['shared_pages'] as $col) {
                $before = count($mapped);
                $mapped = array_values(array_filter($mapped, fn ($r) => !isset($channels[Company::pageKey((string) ($r[$col] ?? ''))])));
                $this->count($table, 'shared', $before - count($mapped));
            }
        }
        foreach ($o['skip_on'] ?? [] as $col) {
            $values = array_values(array_unique(array_filter(array_column($mapped, $col), fn ($v) => $v !== null && $v !== '')));
            if ($values === []) continue;
            $taken = [];
            foreach (array_chunk($values, 500) as $chunk) {
                foreach ($this->ctx->own($table)->whereIn($col, $chunk)->pluck($col) as $v) $taken[mb_strtolower((string) $v)] = true;
            }
            $before = count($mapped);
            $mapped = array_values(array_filter($mapped, fn ($r) => !isset($taken[mb_strtolower((string) ($r[$col] ?? ''))])));
            $this->count($table, 'skip_on', $before - count($mapped));
        }

        return $mapped;
    }

    /**
     * Rows expected() left out since the last reset, per table: skip_on (the target holds the value), shared (a shared
     * channel name) and stress (a stress-test page id). --verify reports them.
     *
     * @var array<string, array{skip_on: int, shared: int, stress: int}>
     */
    public array $leftOut = [];

    private function count(string $table, string $why, int $n): void
    {
        $this->leftOut[$table] ??= ['skip_on' => 0, 'shared' => 0, 'stress' => 0];
        $this->leftOut[$table][$why] += $n;
    }

    // ---- resync ------------------------------------------------------------------------------------------------------

    /**
     * Rows changed or deleted on the source since $since, and new rows. A moved row the target changed after $since
     * too is not overwritten or deleted (the target's version wins; counted as a conflict).
     *
     * A table without updated_at is not compared (no_updated_at: listed by the command): only its new rows and deletes.
     *
     * @return array{inserted: int, updated: int, deleted: int, conflicts: int, kept: int, no_updated_at?: bool}
     */
    public function resync(string $table, string $since): array
    {
        $out = ['inserted' => 0, 'updated' => 0, 'deleted' => 0, 'conflicts' => 0, 'kept' => 0];
        if (Catalog::strategy($table) === 'skip' || $table === OrderRows::TABLE) return $out;
        $specials = new Specials($this->ctx, $this);
        if (in_array($table, Specials::OWN, true)) {
            $out['inserted'] = $specials->run($table, true)['inserted'];

            return $out;
        }
        $p = $this->ctx->progress($table);
        if ($p === null) throw new RuntimeException("Refused: $table was never copied; run --phase=history first.");
        [, , , $o] = Catalog::get($table);
        $pk = Catalog::pk($table);
        $src = $this->ctx->source();
        $hasUpdated = $this->ctx->hasColumn($table, 'updated_at');
        $w = (int) $p['w'];
        // a changed row is found by its updated_at only: a table without it is not compared on a live target (a full-row
        // read of both sides per window would be the whole table each time); it gets its new rows and deletes, and is listed
        $changes = empty($o['insert_only']) && $hasUpdated;
        if (empty($o['insert_only']) && !$hasUpdated) $out['no_updated_at'] = true;
        $targetUpdated = $this->ctx->hasColumn($table, 'updated_at');
        // the reads of a window (retried with a smaller window after a 3024): ids (and updated_at) only, whole rows only
        // for the source rows changed since $since and their target rows; the deletes and updates come after them
        $read = function (int $lo, int $hi) use ($table, $pk, $src, $w, $since, $changes, $targetUpdated) {
            $this->checkStop();
            $hi = min($w, $hi);
            $o = $this->ctx->offset;
            $meta = $this->ctx->target()->table($table)->whereBetween($pk, [$lo + $o, $hi + $o])
                ->get($targetUpdated ? [$pk, 'updated_at'] : [$pk])->keyBy(fn ($r) => (int) $r->{$pk});
            $sourceIds = $src->table($table)->whereBetween($pk, [$lo, $hi])->pluck($pk)->map(fn ($v) => (int) $v + $o)->flip();
            $rows = [];
            $full = collect();
            if ($changes) {
                $rows = $src->table($table)->whereBetween($pk, [$lo, $hi])->where('updated_at', '>=', $since)->orderBy($pk)->get()->map(fn ($r) => (array) $r)->all();
                $ids = array_values(array_filter(array_map(fn ($r) => (int) $r[$pk] + $o, $rows), fn ($id) => $meta->has($id)));
                foreach (array_chunk($ids, 500) as $chunk) {
                    $full = $full->union($this->ctx->target()->table($table)->whereIn($pk, $chunk)->get()->keyBy(fn ($r) => (int) $r->{$pk}));
                }
            }

            return [$meta, $sourceIds, $rows, $full];
        };
        Windows::walk($table, $pk, max(0, (int) $p['min']), $w, self::RESYNC_WINDOW, $read, function (array $data) use ($table, $pk, $since, &$out) {
            $t0 = microtime(true);
            [$meta, $sourceIds, $rows, $full] = $data;
            $gone = [];
            foreach ($meta as $id => $t) {
                if ($sourceIds->has($id)) continue;
                if ($this->changedOnTarget($t, $since)) $out['conflicts']++;
                else $gone[] = $id;
            }
            $written = 0;
            if ($gone !== []) $written += $n = $this->writer->delete($table, $gone);
            if ($gone !== []) $out['deleted'] += $n;
            foreach ($rows === [] ? [] : $this->expected($table, $rows) as $r) {
                $t = $full->get((int) $r[$pk]);
                if ($t === null || Compare::rows($this->ctx, $table, $r, (array) $t) === []) continue;
                if ($this->changedOnTarget($t, $since)) {
                    $out['conflicts']++;
                    continue;
                }
                $this->writer->update($table, (int) $r[$pk], $r);
                $out['updated']++;
                $written++;
            }
            $this->throttle($written, microtime(true) - $t0);
        });
        $now = (int) $src->table($table)->max($pk);
        $s = $this->copyRows($table, $now);
        $out['inserted'] = $s['inserted'];
        $out['kept'] = $s['kept'];
        $specials->after($table);

        return $out;
    }

    private function changedOnTarget(object $t, string $since): bool
    {
        $at = $t->updated_at ?? null;

        return $at !== null && (string) $at > $since;
    }

    /**
     * Spec 368c-5: the macro_output_pages row of every moved order, in the batch's transaction (OrderRows). Only orders
     * that are on the target now (a live batch may have left a row out) and have no row yet.
     *
     * @param array<int, array<string, mixed>> $rows the batch as written (moved ids)
     */
    private function orderRows(string $table, array $rows): void
    {
        if ($table !== 'macro_output' || $rows === []) return;
        $this->orderRowMaker ??= new OrderRows($this->ctx);
        $this->writer->orderPages($this->orderRowMaker->for($rows));
    }

    private ?OrderRows $orderRowMaker = null;

    /**
     * The company row (company.user.<id>) of every moved user in the batch's transaction, so a user is never on the
     * target without it (Specials::userCompanies still sweeps after the table).
     *
     * @param array<int, array<string, mixed>> $rows the batch as written (moved ids)
     */
    private function userRows(string $table, array $rows): void
    {
        if ($table !== 'users' || $rows === []) return;
        // 372p: IN lists of at most 1,000 ids
        foreach (array_chunk(array_column($rows, 'id'), self::IN_CHUNK) as $chunk) {
            foreach ($this->ctx->target()->table('users')->whereIn('id', $chunk)->pluck('id') as $id) $this->writer->setting(Company::USER_PREFIX . (int) $id, $this->ctx->co);
        }
    }

    // ---- live safety -------------------------------------------------------------------------------------------------

    /**
     * Insert; live (or $keep: recent), a unique hit on a row the target made itself leaves the source row out. Stale moved
     * rows that hold a unique key of the batch are deleted first (replaceStale), in the caller's transaction.
     *
     * @return array{0: int, 1: int} rows left out (kept), stale moved rows deleted (replaced)
     */
    private function insertLive(string $table, array $rows, bool $keep = false): array
    {
        if ($rows === []) return [0, 0];
        $replaced = $this->replaceStale($table, $rows);
        if (!$this->live && !$keep) {
            $this->writer->insert($table, $rows);

            return [0, $replaced];
        }
        try {
            $this->ctx->target()->transaction(fn () => $this->writer->insert($table, $rows));

            return [0, $replaced];
        } catch (QueryException $e) {
            if (!self::isUnique($e)) throw $e;
        }
        $kept = 0;
        foreach ($rows as $r) {
            try {
                $this->ctx->target()->transaction(fn () => $this->writer->insert($table, [$r]));
            } catch (QueryException $e) {
                if (!self::isUnique($e)) throw $e;
                $holder = $this->uniqueHolder($table, $r);
                if ($holder === null || $this->ctx->inRange($table, $holder)) {
                    throw new RuntimeException("Stopped: $table moved id " . $r[Catalog::pk($table)] . ' hits a unique key held by moved row ' . var_export($holder, true) . '.');
                }
                $kept++;
                $this->kept[$table] = ($this->kept[$table] ?? 0) + 1;
            }
        }

        return [$kept, $replaced];
    }

    /**
     * 372v: the moved rows that hold a unique key of $rows (the batch, moved ids) while their source row is gone: the
     * source deleted the row and inserted the key again under a new id (CustomerFields::clear, then an upsert). They are
     * deleted in the caller's transaction so the batch can be written. A moved holder whose source row still exists
     * stops the table (the source cannot hold one key twice); a holder the target made itself is left to insertLive.
     *
     * Bounded: holders are looked up by the batch's own key tuples, at most IN_CHUNK values per query, never by a scan.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return int stale moved rows deleted
     */
    private function replaceStale(string $table, array $rows): int
    {
        $pk = Catalog::pk($table);
        // a shared table's moved id is not source id + offset (Maps)
        if ($rows === [] || $pk === null || Catalog::mapped($table)) return 0;
        $indexes = $this->uniqueIndexes($table);
        if ($indexes === []) return 0;
        $tgt = $this->ctx->target();
        $incoming = array_flip(array_map(fn ($r) => (int) $r[$pk], $rows));
        [$lo, $hi] = $this->ctx->range($table);
        $moved = [];
        foreach ($indexes as $cols) {
            $tuples = [];
            foreach ($rows as $r) {
                $t = [];
                foreach ($cols as $c) {
                    $v = $c === 'host_key' ? (string) ($r['host_scope'] ?? '') : ($r[$c] ?? null);
                    if ($v === null) continue 2; // NULLs never collide
                    $t[$c] = $v;
                }
                $tuples[] = $t;
            }
            foreach (array_chunk($tuples, max(1, intdiv(self::IN_CHUNK, count($cols)))) as $chunk) {
                $q = $tgt->table($table);
                if (count($cols) === 1 && $cols[0] !== 'host_key') {
                    $q->whereIn($cols[0], array_column($chunk, $cols[0]));
                } else {
                    $q->where(function ($any) use ($chunk) {
                        foreach ($chunk as $t) {
                            $any->orWhere(function ($all) use ($t) {
                                foreach ($t as $c => $v) {
                                    if ($c === 'host_key') $all->whereRaw("coalesce(host_scope, '') = ?", [$v]);
                                    else $all->where($c, $v);
                                }
                            });
                        }
                    });
                }
                foreach ($q->pluck($pk) as $id) {
                    $id = (int) $id;
                    if ($id >= $lo && $id <= $hi && !isset($incoming[$id])) $moved[$id] = true;
                }
            }
        }
        if ($moved === []) return 0;
        $o = $this->ctx->offset;
        $ids = array_keys($moved);
        $alive = [];
        foreach (array_chunk($ids, self::IN_CHUNK) as $chunk) {
            foreach ($this->ctx->source()->table($table)->whereIn($pk, array_map(fn ($id) => $id - $o, $chunk))->pluck($pk) as $v) $alive[(int) $v + $o] = true;
        }
        if ($alive !== []) {
            $first = min(array_keys($alive));
            throw new RuntimeException("Stopped: $table: " . count($alive) . ' moved rows hold a unique key of rows being copied while their source rows still exist (first: moved id '
                . $first . ', source id ' . ($first - $o) . '). The source cannot hold one key twice; nothing of this batch was written.');
        }

        return $this->writer->delete($table, $ids);
    }

    /** @var array<string, array<int, array<int, string>>> */
    private array $uniqueIndexes = [];

    /** The columns of each unique key of $table on the target, but the primary key. @return array<int, array<int, string>> */
    private function uniqueIndexes(string $table): array
    {
        if (isset($this->uniqueIndexes[$table])) return $this->uniqueIndexes[$table];
        $pk = Catalog::pk($table) ?? 'id';
        $out = [];
        foreach ($this->ctx->target()->getSchemaBuilder()->getIndexes($table) as $ix) {
            if (empty($ix['unique']) || !empty($ix['primary']) || $ix['columns'] === [$pk]) continue;
            $out[] = array_values($ix['columns']);
        }

        return $this->uniqueIndexes[$table] = $out;
    }

    /** The id of the target row that holds one of the row's unique keys, or null. */
    private function uniqueHolder(string $table, array $row): ?int
    {
        $pk = Catalog::pk($table) ?? 'id';
        foreach ($this->ctx->target()->getSchemaBuilder()->getIndexes($table) as $ix) {
            if (empty($ix['unique']) || !empty($ix['primary'])) continue;
            $q = $this->ctx->target()->table($table);
            foreach ($ix['columns'] as $c) {
                if ($c === 'host_key') {
                    $q->whereRaw("coalesce(host_scope, '') = ?", [(string) ($row['host_scope'] ?? '')]);
                    continue;
                }
                $v = $row[$c] ?? null;
                if ($v === null) continue 2; // NULLs never collide
                $q->where($c, $v);
            }
            $id = $q->value($pk);
            if ($id !== null) return (int) $id;
        }

        return null;
    }

    public static function isUnique(QueryException $e): bool
    {
        $m = $e->getMessage();

        return str_contains($m, 'UNIQUE constraint failed') || str_contains($m, 'Duplicate entry') || ($e->errorInfo[1] ?? null) === 1062;
    }

    private static function isLockWait(\PDOException|QueryException $e): bool
    {
        if ($e instanceof \Illuminate\Database\DeadlockException) return true;

        return in_array($e->errorInfo[1] ?? null, [1205, 1213], true) || str_contains($e->getMessage(), 'database is locked');
    }

    /**
     * A batch that waits on a lock is tried again after 2, 4, 8, 16 and 32 s; then the run stops (resume later). A
     * deadlock or lock wait inside a nested transaction reaches here as Laravel's DeadlockException (not a
     * QueryException): backed off the same way.
     */
    public function retrying(\Closure $fn): mixed
    {
        for ($try = 0; ; $try++) {
            try {
                return $fn();
            } catch (QueryException|\Illuminate\Database\DeadlockException $e) {
                if (!self::isLockWait($e)) throw $e;
                if ($try >= $this->lockRetries) throw new RuntimeException('Stopped: the target kept waiting on locks; run the same command again later to resume.', 0, $e);
                $this->sleep(2 ** ($try + 1));
            }
        }
    }

    /** @return float the pause asked for (seconds) */
    private function throttle(int $rows, float $took): float
    {
        if ($this->maxRowsPerSecond <= 0 || $rows === 0) return 0.0;
        $need = $rows / $this->maxRowsPerSecond;
        if ($need <= $took) return 0.0;
        $this->sleep($need - $took);

        return $need - $took;
    }

    private function sleep(float $seconds): void
    {
        if (self::$sleeper) {
            (self::$sleeper)($seconds);

            return;
        }
        usleep((int) round($seconds * 1e6));
    }

    /** `company:move --stop`: every run started before the stop ends after its current batch (372p: the stop is a time). */
    private function checkStop(): void
    {
        $this->ctx->keepLock();
        $v = $this->ctx->target()->table('app_settings')->where('key', $this->ctx->stopKey())->value('value');
        if ($this->ctx->stopRequested($v)) throw new StopRequested('Stopped on request after the last committed batch; run the same command again to resume.');
    }

    private function save(string $table, array $p): void
    {
        $this->writer->setting($this->ctx->progressKey($table), json_encode($p));
        $this->ctx->rememberProgress($table, $p);
    }
}
