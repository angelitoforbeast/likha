<?php

namespace App\Support\CompanyMove;

/**
 * Spec 372 S-372.E: every copied table compared with the source, in id chunks: the rows the source says the target
 * must hold (remapped the same way the copy does) against the moved rows on the target. Reports per table the rows
 * missing, extra and different (with the columns), and the rows left out because a row the target made itself holds
 * their unique key (live phases). Reads only.
 */
class Verifier
{
    /** The id window the comparisons start with (Windows makes it smaller after a 3024). */
    private const WINDOW = 5000;

    /** --full: every block read and compared, the records of earlier verifies not used (they are written again). */
    public function __construct(private Context $ctx, public bool $full = false)
    {
    }

    /** @return array<string, array{expected: int, found: int, missing: int, extra: int, differ: int, kept: int, columns: array<int, string>, first: array<int, int>}> */
    public function verify(?array $tables = null): array
    {
        $copier = new Copier($this->ctx);
        $out = [];
        foreach ($tables ?? Phases::all() as $table) {
            if ($table === OrderRows::TABLE) {
                if (($r = $this->orderRows()) !== null) $out[$table] = $r;
                continue;
            }
            $pk = Catalog::pk($table);
            if ($pk === null || in_array($table, Specials::OWN, true)) continue;
            $p = $this->ctx->progress($table);
            if ($p === null) continue;
            $t0 = microtime(true);
            $r = ['expected' => 0, 'found' => 0, 'missing' => 0, 'extra' => 0, 'differ' => 0, 'kept' => 0, 'changed' => 0, 'columns' => [], 'first' => []];
            // the copied scope (Copier::scopeOf): a recent table before its history only its recent rows (and the new ones
            // catchup added), so rows history has not copied yet are not "missing"
            $scope = $copier->scopeOf($table, $p) ?? ['lo' => max(0, (int) $p['min']), 'filter' => null, 'hi' => (int) $p['w'], 'recent' => false];
            $w = $scope['recent'] ? max($scope['hi'], (int) $this->ctx->source()->table($table)->max($pk)) : (int) $p['w'];
            $filter = $scope['filter'];
            $frozen = $this->ctx->frozenAt();
            $targetUpdated = $frozen !== null && $this->ctx->hasColumn($table, 'updated_at');
            $copier->leftOut[$table] = ['skip_on' => 0, 'shared' => 0, 'stress' => 0];
            $o = $this->ctx->offset;
            // 372j: a block an earlier verify found clean, whose source and target checksums are still the ones it read
            // then, is counted from that record and not read (Checksums); --full reads every block
            $sums = Checksums::eligible($table);
            $record = $sums && !$this->full ? Checksums::load($this->ctx, 'verify', $table) : [];
            if ($sums) $r += ['blocks_read' => 0, 'blocks_skipped' => 0];
            // the reads of a window (retried with a smaller window after a 3024); the comparison comes after them
            $read = function (int $lo, int $hi) use ($table, $pk, $w, $filter, $o, $sums, &$record) {
                $hi = min($w, $hi);
                $todo = null;
                $ranges = [[$lo, $hi]];
                if ($sums) {
                    $ss = Checksums::sums($this->ctx->source(), $table, $pk, $lo, $hi);
                    $ts = Checksums::sums($this->ctx->target(), $table, $pk, $lo, $hi, $o);
                    $todo = [];
                    foreach (Checksums::blocks($lo, $hi) as $k => $bounds) {
                        $sv = $ss[$k] ?? '0';
                        $tv = $ts[$k] ?? '0';
                        if (!Checksums::holds($record[$k] ?? null, $bounds, $sv, $tv)) $todo[$k] = [$bounds, $sv, $tv];
                    }
                    $ranges = Copier::ranges(array_column($todo, 0));
                }
                $src = [];
                $have = collect();
                foreach ($ranges as [$x, $y]) {
                    array_push($src, ...$this->ctx->source()->table($table)->whereBetween($pk, [$x, $y])->orderBy($pk)->get()->map(fn ($v) => (array) $v)->all());
                    $have = $have->union($this->ctx->target()->table($table)->whereBetween($pk, [$x + $o, $y + $o])->get()->keyBy(fn ($v) => (int) $v->{$pk}));
                    // a recent rule's filter: the rows it picks, and the source rows of the moved rows (picked earlier)
                    if ($filter !== null) {
                        $picked = $this->ctx->source()->table($table)->whereBetween($pk, [$x, $y])->where($filter)->pluck($pk)->map(fn ($v) => (int) $v)->flip();
                        $src = array_values(array_filter($src, fn ($v) => (int) $v[$pk] < $x || (int) $v[$pk] > $y || $picked->has((int) $v[$pk]) || $have->has((int) $v[$pk] + $o)));
                    }
                }

                return [$src, $have, $todo, $lo, $hi];
            };
            $windows = 0;
            $use = function (array $data) use ($copier, $table, $pk, $o, $frozen, $targetUpdated, &$r, &$record, &$windows) {
                [$src, $have, $todo, $lo, $hi] = $data;
                if ($todo === null) {
                    $this->compare($copier, $table, $pk, $src, $have, $frozen, $targetUpdated, $r);

                    return;
                }
                $n = Checksums::block();
                foreach (Checksums::blocks($lo, $hi) as $k => $bounds) {
                    if (!isset($todo[$k])) {
                        // counted from the record: expected, found, kept, left out (skip_on, shared, stress)
                        $rec = $record[$k];
                        $r['expected'] += (int) $rec[4];
                        $r['found'] += (int) $rec[5];
                        $r['kept'] += (int) $rec[6];
                        foreach (['skip_on' => 7, 'shared' => 8, 'stress' => 9] as $why => $i) $copier->leftOut[$table][$why] += (int) $rec[$i];
                        $r['blocks_skipped']++;
                        continue;
                    }
                    $r['blocks_read']++;
                    $bs = array_values(array_filter($src, fn ($v) => intdiv((int) $v[$pk], $n) === $k));
                    $bh = $have->filter(fn ($v, $id) => intdiv((int) $id - $o, $n) === $k);
                    $one = ['expected' => 0, 'found' => 0, 'missing' => 0, 'extra' => 0, 'differ' => 0, 'kept' => 0, 'changed' => 0, 'columns' => [], 'first' => []];
                    $left = $copier->leftOut[$table];
                    $this->compare($copier, $table, $pk, $bs, $bh, $frozen, $targetUpdated, $one);
                    foreach (['expected', 'found', 'missing', 'extra', 'differ', 'kept', 'changed'] as $c) $r[$c] += $one[$c];
                    $r['columns'] = array_values(array_unique([...$r['columns'], ...$one['columns']]));
                    foreach ($one['first'] as $id) if (count($r['first']) < 5) $r['first'][] = $id;
                    unset($record[$k]);
                    if ($one['missing'] === 0 && $one['extra'] === 0 && $one['differ'] === 0 && $one['changed'] === 0) {
                        $d = fn ($why) => $copier->leftOut[$table][$why] - $left[$why];
                        $record[$k] = [$bounds[0], $bounds[1], $todo[$k][1], $todo[$k][2], $one['expected'], $one['found'], $one['kept'], $d('skip_on'), $d('shared'), $d('stress')];
                    }
                }
                if ($todo !== [] && ++$windows % 20 === 0) Checksums::save($this->ctx, 'verify', $table, $record);
            };
            $this->ctx->cappedTarget(fn () => Windows::walk($table, $pk, $scope['lo'], $w, self::WINDOW, $read, $use, Checksums::block(), Checksums::block()));
            if ($sums) Checksums::save($this->ctx, 'verify', $table, $record);
            // owner's rulings Q5 and channel names: the source rows the copy leaves out, counted so they are visible
            $r += $copier->leftOut[$table];
            $r['seconds'] = round(microtime(true) - $t0, 1);
            $out[$table] = $r;
        }

        return $out;
    }

    /**
     * 372j, --verify --freeze-set: the company rows that decide who sees what. Every moved user has its company row;
     * every page name of the source has the moved company's row (a shared channel name none: each order's row decides);
     * every name assigned to the moved company is its own, and none of the target's orders under it lacks a row;
     * app_settings holds what setup writes. Reads only.
     *
     * @return array{lines: array<int, string>, bad: int}
     */
    public function companyRows(): array
    {
        $co = $this->ctx->co;
        $db = $this->ctx->target();
        $lines = [];
        $bad = 0;
        $t0 = microtime(true);
        [$lo, $hi] = $this->ctx->range('users');
        $users = $db->table('users')->whereBetween('id', [$lo, $hi])->pluck('id')->map(fn ($v) => \App\Support\Company::USER_PREFIX . (int) $v)->all();
        $rows = [];
        foreach (array_chunk($users, 500) as $chunk) {
            foreach ($db->table('app_settings')->whereIn('key', $chunk)->pluck('value', 'key') as $k => $v) $rows[$k] = $v;
        }
        $missing = count(array_filter($users, fn ($k) => ($rows[$k] ?? null) !== $co));
        $bad += $missing > 0 ? 1 : 0;
        $lines[] = sprintf('company rows: users %d, without %s\'s row %d', count($users), $co, $missing);

        \App\Support\Company::flush();
        $assigned = AssignedPages::of($co);
        $pages = $wrong = $shared = 0;
        $first = [];
        foreach (Specials::pageNames($this->ctx->source(), $this->ctx) as $page) {
            if (isset($assigned[\App\Support\Company::pageKey($page)])) continue;
            if (SharedChannels::has($this->ctx, $page)) {
                $shared++;
                continue;
            }
            $pages++;
            if (\App\Support\Company::tagOf($page) !== $co) {
                $wrong++;
                if (count($first) < 5) $first[] = $page;
            }
        }
        $bad += $wrong > 0 ? 1 : 0;
        $lines[] = sprintf('company rows: page names %d, not %s\'s %d%s; shared channel names %d', $pages, $co, $wrong,
            $first === [] ? '' : ' (' . implode(', ', $first) . ')', $shared);

        $notOwn = $bare = 0;
        foreach ($assigned as $page) {
            if (\App\Support\Company::tagOf($page) !== $co) $notOwn++;
            $bare += count(AssignedPages::targetOrders($this->ctx, $page)['none']);
        }
        $bad += $notOwn + $bare > 0 ? 1 : 0;
        $lines[] = sprintf('company rows: assigned names %d, not %s\'s %d; target orders under them without a company row %d', count($assigned), $co, $notOwn, $bare);

        $s = (new Specials($this->ctx, new Copier($this->ctx)))->settingsPending();
        $bad += $s['pending'] !== [] || $s['blockers'] !== [] ? 1 : 0;
        $lines[] = sprintf('app_settings: still to write %d%s, blockers %d', count($s['pending']),
            $s['pending'] === [] ? '' : ' (' . implode(', ', array_slice($s['pending'], 0, 5)) . ')', count($s['blockers']));
        $lines[] = sprintf('company rows: seconds %.1f', microtime(true) - $t0);

        return ['lines' => $lines, 'bad' => $bad];
    }

    /** The comparison of source rows with the target rows of the same ids, added to $r. */
    private function compare(Copier $copier, string $table, string $pk, array $src, $have, ?string $frozen, bool $targetUpdated, array &$r): void
    {
        $want = collect($copier->expected($table, $src))->keyBy(fn ($x) => (int) $x[$pk]);
        $r['expected'] += $want->count();
        $r['found'] += $have->count();
        foreach ($want as $id => $row) {
            $t = $have->get($id);
            if ($t === null) {
                if ($this->heldByTarget($copier, $table, $row)) $r['kept']++;
                else {
                    $r['missing']++;
                    if (count($r['first']) < 5) $r['first'][] = $id;
                }
                continue;
            }
            // a moved row the target changed after the freeze (the company works here now): not compared
            if ($targetUpdated && ($t->updated_at ?? null) !== null && (string) $t->updated_at > $frozen) {
                $r['changed']++;
                continue;
            }
            $cols = Compare::rows($this->ctx, $table, $row, (array) $t);
            if ($cols !== []) {
                $r['differ']++;
                $r['columns'] = array_values(array_unique([...$r['columns'], ...$cols]));
                if (count($r['first']) < 5) $r['first'][] = $id;
            }
        }
        foreach ($have as $id => $t) {
            if (!$want->has($id)) $r['extra']++;
        }
    }

    /**
     * macro_output_pages (spec 368c-5): every moved order on the target has its row, with the moved company. Missing: moved
     * orders with no row; differ: rows with another company; extra: rows in the moved range with no order. Reads the
     * target only, in id chunks.
     */
    private function orderRows(): ?array
    {
        $p = $this->ctx->progress('macro_output');
        if ($p === null) return null;
        $r = ['expected' => 0, 'found' => 0, 'missing' => 0, 'extra' => 0, 'differ' => 0, 'kept' => 0, 'changed' => 0, 'columns' => [], 'first' => []];
        $db = $this->ctx->target();
        [$lo, $hi] = $this->ctx->range('macro_output');
        $read = function (int $a, int $b) use ($db, $hi) {
            $b = min($hi, $b);
            $orders = $db->table('macro_output')->whereBetween('id', [$a, $b])->pluck('id')->map(fn ($v) => (int) $v)->flip();
            $rows = $db->table(OrderRows::TABLE)->whereBetween('macro_output_id', [$a, $b])->get(['macro_output_id', 'host_scope'])
                ->keyBy(fn ($x) => (int) $x->macro_output_id);

            return [$orders, $rows];
        };
        Windows::walk(OrderRows::TABLE, 'macro_output_id', $lo, $hi, self::WINDOW, $read, function (array $data) use (&$r) {
            [$orders, $rows] = $data;
            $r['expected'] += $orders->count();
            $r['found'] += $rows->count();
            foreach ($orders as $id => $_) {
                $row = $rows->get($id);
                if ($row === null) {
                    $r['missing']++;
                } elseif ($row->host_scope !== $this->ctx->co) {
                    $r['differ']++;
                    $r['columns'] = ['host_scope'];
                } else {
                    continue;
                }
                if (count($r['first']) < 5) $r['first'][] = $id;
            }
            foreach ($rows as $id => $_) {
                if (!$orders->has($id)) $r['extra']++;
            }
        });

        return $r;
    }

    private function heldByTarget(Copier $copier, string $table, array $row): bool
    {
        $holder = (fn () => $this->uniqueHolder($table, $row))->call($copier);

        return $holder !== null && !$this->ctx->inRange($table, $holder);
    }

    public static function clean(array $r): bool
    {
        return $r['missing'] === 0 && $r['extra'] === 0 && $r['differ'] === 0;
    }
}
