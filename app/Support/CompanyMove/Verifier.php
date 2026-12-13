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

    public function __construct(private Context $ctx)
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
            $r = ['expected' => 0, 'found' => 0, 'missing' => 0, 'extra' => 0, 'differ' => 0, 'kept' => 0, 'changed' => 0, 'columns' => [], 'first' => []];
            // the copied scope (Copier::scopeOf): a recent table before its history only its recent rows (and the new ones
            // catchup added), so rows history has not copied yet are not "missing"
            $scope = $copier->scopeOf($table, $p) ?? ['lo' => max(0, (int) $p['min']), 'filter' => null, 'hi' => (int) $p['w'], 'recent' => false];
            $w = $scope['recent'] ? max($scope['hi'], (int) $this->ctx->source()->table($table)->max($pk)) : (int) $p['w'];
            $filter = $scope['filter'];
            $frozen = $this->ctx->frozenAt();
            $targetUpdated = $frozen !== null && $this->ctx->hasColumn($table, 'updated_at');
            $copier->leftOut[$table] = ['skip_on' => 0, 'shared' => 0, 'stress' => 0];
            // the reads of a window (retried with a smaller window after a 3024); the comparison comes after them
            $read = function (int $lo, int $hi) use ($table, $pk, $w, $filter) {
                $hi = min($w, $hi);
                $o = $this->ctx->offset;
                $src = $this->ctx->source()->table($table)->whereBetween($pk, [$lo, $hi])->orderBy($pk)->get()->map(fn ($x) => (array) $x)->all();
                $have = $this->ctx->target()->table($table)->whereBetween($pk, [$lo + $o, $hi + $o])->get()
                    ->keyBy(fn ($x) => (int) $x->{$pk});
                // a recent rule's filter: the rows it picks, and the source rows of the moved rows (picked earlier)
                if ($filter !== null) {
                    $picked = $this->ctx->source()->table($table)->whereBetween($pk, [$lo, $hi])->where($filter)->pluck($pk)->map(fn ($v) => (int) $v)->flip();
                    $src = array_values(array_filter($src, fn ($x) => $picked->has((int) $x[$pk]) || $have->has((int) $x[$pk] + $o)));
                }

                return [$src, $have];
            };
            Windows::walk($table, $pk, $scope['lo'], $w, self::WINDOW, $read, function (array $data) use ($copier, $table, $pk, $frozen, $targetUpdated, &$r) {
                [$src, $have] = $data;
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
            });
            // owner's rulings Q5 and channel names: the source rows the copy leaves out, counted so they are visible
            $r += $copier->leftOut[$table];
            $out[$table] = $r;
        }

        return $out;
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
