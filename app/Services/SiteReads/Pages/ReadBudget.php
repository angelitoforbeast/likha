<?php

namespace App\Services\SiteReads\Pages;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * One time budget for a page read: every statement of the read (the page's own builders, unchanged) gets the time left
 * as its MySQL limit (SET SESSION max_execution_time, SELECTs only), no statement starts once it is spent, and the read
 * is refused too_slow if its PHP ran past it. Outside run() the hook does nothing.
 */
final class ReadBudget
{
    /** MySQL 3024 (max_execution_time), 1317 (interrupted), MariaDB 1969. */
    public const TIMEOUT_CODES = [3024, 1317, 1969];

    private static ?float $deadline = null;

    private static ?\WeakMap $hooked = null;

    /** @var array<int, Connection> connections whose session limit was set */
    private static array $limited = [];

    /**
     * @template T
     * @param  callable(): T  $work
     * @return T
     */
    public static function run(int $ms, callable $work): mixed
    {
        self::hook(DB::connection());
        $before = self::$deadline;
        self::$deadline = hrtime(true) / 1e6 + $ms;
        try {
            $out = $work();
            if (self::left() < 0) throw new PageReadRefused('too_slow');

            return $out;
        } catch (QueryException $e) {
            if (in_array((int) ($e->errorInfo[1] ?? 0), self::TIMEOUT_CODES, true)) throw new PageReadRefused('too_slow');
            throw $e;
        } finally {
            self::$deadline = $before;
            if ($before === null) self::reset();
        }
    }

    /** Milliseconds left in the running budget (PHP_INT_MAX outside a read). */
    public static function left(): int
    {
        return self::$deadline === null ? PHP_INT_MAX : (int) floor(self::$deadline - hrtime(true) / 1e6);
    }

    private static function hook(Connection $connection): void
    {
        self::$hooked ??= new \WeakMap();
        if (isset(self::$hooked[$connection])) return;
        self::$hooked[$connection] = true;
        $connection->beforeExecuting(function (string $sql, array $bindings, Connection $conn) {
            if (self::$deadline === null) return;
            $left = self::left();
            if ($left < 1) throw new PageReadRefused('too_slow');
            if (in_array($conn->getDriverName(), ['mysql', 'mariadb'], true)) {
                // Straight on the PDO: no event, no hook, no recursion.
                $conn->getPdo()->exec('SET SESSION max_execution_time = ' . $left);
                self::$limited[spl_object_id($conn)] = $conn;
            }
        });
    }

    private static function reset(): void
    {
        foreach (self::$limited as $conn) {
            try {
                $conn->getPdo()->exec('SET SESSION max_execution_time = DEFAULT');
            } catch (\Throwable) {
            }
        }
        self::$limited = [];
    }
}
