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
        $this->ctx->target()->transaction(function () use ($table, $p, $top) {
            if ($table === 'macro_output') {
                $this->writer->setting('company.' . $this->ctx->co . '.moved.macro_output', json_encode(['offset' => $this->ctx->offset, 'top' => $top]));
                MovedOrders::flush();
            }
            $this->save($table, $p);
        });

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

    /** @return array{inserted: int, skipped: int, kept: int, seconds: float} */
    public function copyRows(string $table, ?int $upTo = null): array
    {
        $t0 = microtime(true);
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
        $batch = max(1, (int) config('company_move.batch', 5000));
        $inserted = $skipped = $kept = 0;
        // the batch is a row limit; after a 3024 it is halved like an id window (Windows)
        $win = new Windows($table, $pk, $batch);
        while (true) {
            $this->checkStop();
            $tb = microtime(true);
            $rows = $win->attempt(
                fn (int $n) => $this->ctx->source()->table($table)->where($pk, '>', $p['last'])->where($pk, '<=', $p['w'])->orderBy($pk)->limit($n)->get(),
                fn (int $n) => "the $n rows after id {$p['last']}");
            if ($rows->isEmpty()) break;
            [$fresh, $skip] = $this->prepare($table, $rows->map(fn ($r) => (array) $r)->all());
            $p['last'] = (int) $rows->last()->{$pk};
            $k = $this->retrying(fn () => $this->ctx->target()->transaction(function () use ($table, $fresh, &$p, $skip, $t0) {
                $k = $this->insertLive($table, $fresh);
                $this->orderRows($table, $fresh);
                $p['rows'] += count($fresh) - $k;
                $p['skipped'] += $skip;
                $p['kept'] = ($p['kept'] ?? 0) + $k;
                $p['secs'] = round(($p['secs'] ?? 0) + microtime(true) - $t0, 3);
                $this->save($table, $p);

                return $k;
            }));
            $t0 = microtime(true);
            $inserted += count($fresh) - $k;
            $skipped += $skip;
            $kept += $k;
            $this->throttle(count($fresh), microtime(true) - $tb);
        }
        if (!$p['done']) {
            $p['done'] = true;
            $this->save($table, $p);
        }

        return ['inserted' => $inserted, 'skipped' => $skipped, 'kept' => $kept, 'seconds' => (float) ($p['secs'] ?? 0)];
    }

    // ---- recent ------------------------------------------------------------------------------------------------------

    /**
     * The recent rows of $table (Phases::RECENT). The reservation is made first; the history watermark is not moved.
     *
     * @param array<string, ?int> $firstIds the first recent id of each table done so far (parents before children)
     * @return array{inserted: int, skipped: int, kept: int, seconds: float, from: ?int}
     */
    public function copyRecent(string $table, string $cutoff, array &$firstIds): array
    {
        $t0 = microtime(true);
        $rule = Phases::RECENT[$table];
        $pk = Catalog::pk($table);
        $src = $this->ctx->source();
        $started = $this->start($table);
        $from = null;
        $none = ['inserted' => 0, 'skipped' => 0, 'kept' => 0, 'seconds' => 0.0, 'from' => null];
        if (isset($rule['since'])) {
            $from = Phases::firstIdSince($src, $table, $rule['since'], $cutoff, $pk);
            $firstIds[$table] = $from;
            if ($from === null) return $none;
        }
        if (isset($rule['parent'])) {
            [$col, $parent] = $rule['parent'];
            if (($firstIds[$parent] ?? null) === null) return $none;
            if ($pk === $col) $from = max((int) $from, (int) $firstIds[$parent]);
        }
        $filter = function ($query) use ($rule, $cutoff, $firstIds) {
            if (isset($rule['parent'])) $query->where($rule['parent'][0], '>=', $firstIds[$rule['parent'][1]]);
            if (isset($rule['scan'])) {
                [$col, $op, $v] = $rule['scan'];
                match ($op) {
                    'null' => $query->whereNull($col),
                    'in' => $query->whereIn($col, $v),
                    default => $query->where($col, $op, $v === 'cutoff' ? $cutoff : $v),
                };
            }
        };
        $lo = $from ?? (int) $src->table($table)->min($pk);
        $hi = (int) $src->table($table)->max($pk);
        $window = isset($rule['scan']) ? 50000 : max(1, (int) config('company_move.batch', 5000));
        $inserted = $skipped = 0;
        if ($hi > 0) {
            $this->reserve($table, $started);
            $read = fn (int $a, int $b) => $src->table($table)->whereBetween($pk, [$a, $b])->where($filter)->orderBy($pk)->get()->map(fn ($r) => (array) $r)->all();
            Windows::walk($table, $pk, $lo, $hi, $window, $read, function (array $rows) use ($table, &$inserted, &$skipped) {
                if ($rows === []) return;
                [$fresh, $skip] = $this->prepare($table, $rows);
                $this->retrying(fn () => $this->ctx->target()->transaction(function () use ($table, $fresh) {
                    $this->writer->insert($table, $fresh);
                    $this->orderRows($table, $fresh);
                }));
                $inserted += count($fresh);
                $skipped += $skip;
            });
        }
        $p = $this->ctx->progress($table);
        $p['recent'] = ['cutoff' => $cutoff, 'from' => $from, 'rows' => $inserted, 'at' => now()->toDateTimeString()];
        $this->save($table, $p);

        return ['inserted' => $inserted, 'skipped' => $skipped, 'kept' => 0, 'seconds' => round(microtime(true) - $t0, 3), 'from' => $from];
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
        $have = $this->ctx->target()->table($table)->whereIn($pk, array_column($mapped, $pk))->pluck($pk)->map(fn ($v) => (int) $v)->flip();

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
     * @return array{inserted: int, updated: int, deleted: int, conflicts: int, kept: int}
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
        [, $size, , $o] = Catalog::get($table);
        $pk = Catalog::pk($table);
        $src = $this->ctx->source();
        $hasUpdated = $this->ctx->hasColumn($table, 'updated_at');
        $full = in_array($size, ['S', 'M'], true) && !$hasUpdated;
        $w = (int) $p['w'];
        $changes = empty($o['insert_only']) && ($hasUpdated || $full);
        // the reads of a window (retried with a smaller window after a 3024); the deletes and updates come after them
        $read = function (int $lo, int $hi) use ($table, $pk, $src, $w, $since, $hasUpdated, $changes) {
            $this->checkStop();
            $hi = min($w, $hi);
            $targetRows = $this->ctx->target()->table($table)->whereBetween($pk, [$lo + $this->ctx->offset, $hi + $this->ctx->offset])
                ->get()->keyBy(fn ($r) => (int) $r->{$pk});
            $sourceIds = $src->table($table)->whereBetween($pk, [$lo, $hi])->pluck($pk)->map(fn ($v) => (int) $v + $this->ctx->offset)->flip();
            $rows = [];
            if ($changes) {
                $q = $src->table($table)->whereBetween($pk, [$lo, $hi]);
                if ($hasUpdated) $q->where('updated_at', '>=', $since);
                $rows = $q->orderBy($pk)->get()->map(fn ($r) => (array) $r)->all();
            }

            return [$targetRows, $sourceIds, $rows];
        };
        Windows::walk($table, $pk, max(0, (int) $p['min']), $w, self::RESYNC_WINDOW, $read, function (array $data) use ($table, $pk, $since, &$out) {
            [$targetRows, $sourceIds, $rows] = $data;
            $gone = [];
            foreach ($targetRows as $id => $t) {
                if ($sourceIds->has($id)) continue;
                if ($this->changedOnTarget($t, $since)) $out['conflicts']++;
                else $gone[] = $id;
            }
            if ($gone !== []) $out['deleted'] += $this->writer->delete($table, $gone);
            if ($rows === []) return;
            foreach ($this->expected($table, $rows) as $r) {
                $t = $targetRows->get((int) $r[$pk]);
                if ($t === null || Compare::rows($this->ctx, $table, $r, (array) $t) === []) continue;
                if ($this->changedOnTarget($t, $since)) {
                    $out['conflicts']++;
                    continue;
                }
                $this->writer->update($table, (int) $r[$pk], $r);
                $out['updated']++;
            }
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

    // ---- live safety -------------------------------------------------------------------------------------------------

    /** Insert; live, a unique hit on a row the target made itself leaves the source row out. @return int rows left out */
    private function insertLive(string $table, array $rows): int
    {
        if ($rows === []) return 0;
        if (!$this->live) {
            $this->writer->insert($table, $rows);

            return 0;
        }
        try {
            $this->ctx->target()->transaction(fn () => $this->writer->insert($table, $rows));

            return 0;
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

        return $kept;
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

    private static function isLockWait(QueryException $e): bool
    {
        return in_array($e->errorInfo[1] ?? null, [1205, 1213], true) || str_contains($e->getMessage(), 'database is locked');
    }

    /** A batch that waits on a lock is tried again after 2, 4, 8, 16 and 32 s; then the run stops (resume later). */
    private function retrying(\Closure $fn): mixed
    {
        for ($try = 0; ; $try++) {
            try {
                return $fn();
            } catch (QueryException $e) {
                if (!self::isLockWait($e)) throw $e;
                if ($try >= $this->lockRetries) throw new RuntimeException('Stopped: the target kept waiting on locks; run the same command again later to resume.', 0, $e);
                $this->sleep(2 ** ($try + 1));
            }
        }
    }

    private function throttle(int $rows, float $took): void
    {
        if ($this->maxRowsPerSecond <= 0 || $rows === 0) return;
        $need = $rows / $this->maxRowsPerSecond;
        if ($need > $took) $this->sleep($need - $took);
    }

    private function sleep(float $seconds): void
    {
        if (self::$sleeper) {
            (self::$sleeper)($seconds);

            return;
        }
        usleep((int) round($seconds * 1e6));
    }

    /** `company:move --stop`: the running copy ends after its current batch. */
    private function checkStop(): void
    {
        $v = $this->ctx->target()->table('app_settings')->where('key', $this->ctx->stopKey())->value('value');
        if ($v === '1') throw new StopRequested('Stopped on request after the last committed batch; run the same command again to resume.');
    }

    private function save(string $table, array $p): void
    {
        $this->writer->setting($this->ctx->progressKey($table), json_encode($p));
        $this->ctx->rememberProgress($table, $p);
    }
}
