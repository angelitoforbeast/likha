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
    public function __construct(private Context $ctx)
    {
    }

    /** @return array<string, array{expected: int, found: int, missing: int, extra: int, differ: int, kept: int, columns: array<int, string>, first: array<int, int>}> */
    public function verify(?array $tables = null): array
    {
        $copier = new Copier($this->ctx);
        $out = [];
        foreach ($tables ?? Phases::all() as $table) {
            $pk = Catalog::pk($table);
            if ($pk === null || in_array($table, Specials::OWN, true)) continue;
            $p = $this->ctx->progress($table);
            if ($p === null) continue;
            $r = ['expected' => 0, 'found' => 0, 'missing' => 0, 'extra' => 0, 'differ' => 0, 'kept' => 0, 'columns' => [], 'first' => []];
            $w = (int) $p['w'];
            $chunk = 5000;
            for ($lo = max(0, (int) $p['min']); $lo <= $w; $lo += $chunk) {
                $hi = min($w, $lo + $chunk - 1);
                $src = $this->ctx->source()->table($table)->whereBetween($pk, [$lo, $hi])->orderBy($pk)->get()->map(fn ($x) => (array) $x)->all();
                $want = collect($copier->expected($table, $src))->keyBy(fn ($x) => (int) $x[$pk]);
                $have = $this->ctx->target()->table($table)->whereBetween($pk, [$lo + $this->ctx->offset, $hi + $this->ctx->offset])->get()
                    ->keyBy(fn ($x) => (int) $x->{$pk});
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
            $out[$table] = $r;
        }

        return $out;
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
