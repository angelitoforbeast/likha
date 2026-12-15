<?php

namespace App\Services\SiteReads\Pages;

use App\Services\SiteRead\ReplyRows;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Spec 393: one time budget for all the statements of a page read (CppRead style). While a read runs, every statement on
 * the default connection first gets the time left as its own limit (MySQL max_execution_time, MariaDB
 * max_statement_time, PostgreSQL statement_timeout; SQLite has none, so only the check below), and a statement with no
 * time left is never sent: too_slow. A statement stopped by the database for its time is too_slow too. The session's
 * own limit is put back after the read. Outside a read the hook does nothing.
 */
final class ReadBudget
{
    private static ?float $deadline = null;
    /** @var \WeakMap<Connection, true>|null the connections that have the hook */
    private static ?\WeakMap $hooked = null;

    /**
     * @template T
     * @param Closure(): T $read
     * @return T
     * @throws PageReadRefused
     */
    public static function run(int $ms, Closure $read): mixed
    {
        $connection = DB::connection();
        self::hook($connection);
        $driver = $connection->getDriverName();
        // A driver with a limit whose value can't be read gets 0 (no limit, the default) back after the read.
        $before = self::current($connection, $driver) ?? (in_array($driver, ['mysql', 'mariadb', 'pgsql'], true) ? 0 : null);
        self::$deadline = microtime(true) + $ms / 1000;
        try {
            return $read();
        } catch (QueryException $e) {
            if (in_array((int) ($e->errorInfo[1] ?? 0), ReplyRows::TIMEOUT_CODES, true) || ($e->errorInfo[0] ?? null) === '57014') {
                throw new PageReadRefused('too_slow');
            }
            throw $e;
        } finally {
            self::$deadline = null;
            if ($before !== null) self::set($connection, $driver, $before);
        }
    }

    /** The ms left, or null outside a read. */
    public static function left(): ?int
    {
        return self::$deadline === null ? null : (int) floor((self::$deadline - microtime(true)) * 1000);
    }

    private static function hook(Connection $connection): void
    {
        self::$hooked ??= new \WeakMap();
        if (isset(self::$hooked[$connection])) return;
        self::$hooked[$connection] = true;
        $connection->beforeExecuting(function ($query, $bindings, Connection $c) {
            $left = self::left();
            if ($left === null) return;
            if ($left < 1) throw new PageReadRefused('too_slow');
            self::set($c, $c->getDriverName(), $left);
        });
    }

    /** The session's limit before the read (null: a driver with none, nothing to put back). */
    private static function current(Connection $c, string $driver): ?int
    {
        try {
            return match ($driver) {
                'mysql' => self::isMaria($c) ? (int) round(((float) $c->getPdo()->query('SELECT @@SESSION.max_statement_time')->fetchColumn()) * 1000)
                    : (int) $c->getPdo()->query('SELECT @@SESSION.max_execution_time')->fetchColumn(),
                'mariadb' => (int) round(((float) $c->getPdo()->query('SELECT @@SESSION.max_statement_time')->fetchColumn()) * 1000),
                'pgsql' => 0,
                default => null,
            };
        } catch (\Throwable) {
            return null;
        }
    }

    /** Straight on the PDO, so the hook doesn't see it. */
    private static function set(Connection $c, string $driver, int $ms): void
    {
        $ms = max(0, $ms);
        match ($driver) {
            'mysql' => self::isMaria($c) ? $c->getPdo()->exec('SET SESSION max_statement_time = ' . sprintf('%.3F', $ms / 1000))
                : $c->getPdo()->exec('SET SESSION max_execution_time = ' . $ms),
            'mariadb' => $c->getPdo()->exec('SET SESSION max_statement_time = ' . sprintf('%.3F', $ms / 1000)),
            'pgsql' => $c->getPdo()->exec('SET statement_timeout = ' . $ms),
            default => null,
        };
    }

    private static ?bool $maria = null;

    private static function isMaria(Connection $c): bool
    {
        return self::$maria ??= str_contains(strtolower((string) $c->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION)), 'mariadb');
    }
}
