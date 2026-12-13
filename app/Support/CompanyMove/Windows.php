<?php

namespace App\Support\CompanyMove;

use Closure;
use Illuminate\Database\QueryException;
use RuntimeException;
use Throwable;

/**
 * Spec 372, read windows: every read of the move that walks a table in id windows (or batches) goes through here.
 * A read that runs past the source's statement cap (MySQL 3024, max_execution_time; the cap itself never changes) is
 * read again from the same id with half the window, down to FLOOR ids; below that the move stops and names the table,
 * the column and the range. After GROW_AFTER reads in a row that finish, the window doubles again, never above the
 * window it started with. Any other error is not retried.
 *
 * Progress: with a reporter set (company:move --plan), each walk prints one line when it ends, and a "still reading"
 * line every BEAT seconds while a long one runs.
 */
final class Windows
{
    public const FLOOR = 5000;

    public const GROW_AFTER = 3;

    public const BEAT = 60;

    /** Gets one progress line (no trailing newline); null = quiet. Set by company:move --plan. */
    public static ?Closure $reporter = null;

    private int $start;

    private int $floor;

    private int $size;

    private int $smallest;

    private int $streak = 0;

    private int $reads = 0;

    /** The window of the last read that finished. */
    private int $used = 0;

    private float $t0;

    private float $beatAt;

    /** Halving keeps the window a multiple of this (catchup and verify: one checksum block). */
    private int $step;

    public function __construct(private string $table, private string $col, int $start, ?int $floor = null, int $step = 1)
    {
        $this->start = max(1, $start);
        $this->floor = min($floor ?? self::FLOOR, $this->start);
        $this->step = max(1, $step);
        $this->size = $this->smallest = $this->start;
        $this->t0 = $this->beatAt = microtime(true);
    }

    /**
     * Walk the ids $lo..$hi in windows: $read($a, $b) is the read (run again with a smaller window after a 3024; it must
     * only read), $use($result, $a, $b) handles what it read (not retried). $floor: the smallest window (default FLOOR);
     * $step: halving keeps the window a multiple of it (372k: catchup and verify halve down to one checksum block, so a
     * 3024 in the freeze makes the windows smaller instead of stopping the run).
     */
    public static function walk(string $table, string $col, int $lo, int $hi, int $start, Closure $read, ?Closure $use = null, ?int $floor = null, int $step = 1): void
    {
        $w = new self($table, $col, $start, $floor, $step);
        for ($a = $lo; $a <= $hi;) {
            $data = $w->attempt(fn (int $n) => $read($a, $a + $n - 1), fn (int $n) => "ids $a.." . ($a + $n - 1));
            $b = $a + $w->used - 1;
            if ($use !== null) $use($data, $a, $b);
            $a = $b + 1;
            if ($a <= $hi) $w->beat("at id $a of $hi");
        }
        $w->report("ids $lo..$hi");
    }

    /**
     * One read with the current window ($read gets the window size), made smaller after a 3024 and tried again.
     * $range($n) describes what a read of window $n covers, for the stop message.
     */
    public function attempt(Closure $read, Closure $range): mixed
    {
        while (true) {
            try {
                $out = $read($this->size);
            } catch (QueryException $e) {
                if (!self::isTimeout($e)) throw $e;
                if ($this->size <= $this->floor) {
                    throw new RuntimeException(sprintf('Stopped: %s.%s: the read of %s ran past the source read cap of %d ms (MySQL 3024) '
                        . 'even at the smallest window of %s; the cap stays. Run it again (a warmer disk reads faster).',
                        $this->table, $this->col, $range($this->size), (int) config('company_move.source_read_ms', 15000), number_format($this->floor)), 0, $e);
                }
                $this->size = max($this->floor, intdiv(intdiv($this->size, 2), $this->step) * $this->step);
                $this->smallest = min($this->smallest, $this->size);
                $this->streak = 0;
                continue;
            }
            $this->used = $this->size;
            $this->reads++;
            if (++$this->streak >= self::GROW_AFTER && $this->size < $this->start) {
                $this->size = min($this->start, $this->size * 2);
                $this->streak = 0;
            }

            return $out;
        }
    }

    /** MySQL 3024: the statement ran past max_execution_time. */
    public static function isTimeout(Throwable $e): bool
    {
        return $e instanceof QueryException
            && ((int) ($e->errorInfo[1] ?? 0) === 3024 || str_contains($e->getMessage(), 'maximum statement execution time exceeded'));
    }

    private function beat(string $where): void
    {
        if (self::$reporter === null || microtime(true) - $this->beatAt < self::BEAT) return;
        $this->beatAt = microtime(true);
        (self::$reporter)(sprintf('%s.%s: still reading, %s, window now %s, %.1f s', $this->table, $this->col, $where, number_format($this->size),
            microtime(true) - $this->t0));
    }

    private function report(string $what): void
    {
        if (self::$reporter === null) return;
        (self::$reporter)(sprintf('%s.%s: %s in %d reads, window now %s (start %s, smallest %s), %.1f s', $this->table, $this->col, $what, $this->reads,
            number_format($this->size), number_format($this->start), number_format($this->smallest), microtime(true) - $this->t0));
    }
}
