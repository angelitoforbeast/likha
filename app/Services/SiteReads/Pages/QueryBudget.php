<?php

namespace App\Services\SiteReads\Pages;

use App\Services\SiteRead\ReplyRows;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use WeakMap;

/**
 * One time budget for every statement a page read runs (the CppRead style: the statements share the budget, each gets
 * the time left as its own limit). Before each statement on the default connection: no time left → too_slow; on MySQL
 * the session's max_execution_time (SELECTs), on MariaDB max_statement_time, is set to the time left, straight on the
 * PDO so it is not itself a statement of the budget. A statement stopped by its limit is too_slow too. The session
 * limit is put back to 0 (none) afterwards, so the connection's next user is not limited.
 */
final class QueryBudget
{
    public const DEFAULT_MS = 4000;

    private static ?float $deadline = null;

    private static bool $limited = false;

    /** @var WeakMap<Connection, true>|null */
    private static ?WeakMap $hooked = null;

    /**
     * @template T
     * @param  Closure(): T  $fn
     * @return T
     * @throws PageReadRefused
     */
    public static function run(int $ms, Closure $fn): mixed
    {
        $conn = DB::connection();
        self::$hooked ??= new WeakMap();
        if (!isset(self::$hooked[$conn])) {
            $conn->beforeExecuting(fn ($query, $bindings, $c) => self::before($c));
            self::$hooked[$conn] = true;
        }

        $outer = self::$deadline;
        self::$deadline = hrtime(true) / 1e6 + $ms;
        try {
            return $fn();
        } catch (QueryException $e) {
            if (in_array((int) ($e->errorInfo[1] ?? 0), ReplyRows::TIMEOUT_CODES, true)) throw new PageReadRefused('too_slow');
            throw $e;
        } finally {
            self::$deadline = $outer;
            if (self::$limited && $outer === null) {
                self::$limited = false;
                try {
                    self::limit($conn, 0);
                } catch (\Throwable) {
                }
            }
        }
    }

    /** The time left of the running budget, in ms (null: none running). */
    public static function left(): ?int
    {
        return self::$deadline === null ? null : (int) floor(self::$deadline - hrtime(true) / 1e6);
    }

    private static function before(Connection $conn): void
    {
        $left = self::left();
        if ($left === null) return;
        if ($left < 1) throw new PageReadRefused('too_slow');
        if (self::limit($conn, $left)) self::$limited = true;
    }

    /** The session limit on MySQL or MariaDB ($ms 0: none); false on other drivers. */
    private static function limit(Connection $conn, int $ms): bool
    {
        $driver = $conn->getDriverName();
        if ($driver !== 'mysql' && $driver !== 'mariadb') return false;
        $pdo = $conn->getPdo();
        if ($driver === 'mariadb' || self::isMaria($pdo)) {
            $pdo->exec('SET SESSION max_statement_time = ' . number_format($ms / 1000, 3, '.', ''));
        } else {
            $pdo->exec('SET SESSION max_execution_time = ' . $ms);
        }

        return true;
    }

    private static function isMaria(\PDO $pdo): bool
    {
        return str_contains(strtolower((string) $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION)), 'mariadb');
    }
}
