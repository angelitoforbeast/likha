<?php

namespace App\Services\OwnerPrivate;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Spec 334: the time limits of one step of owner-private:fill. No other read uses them.
 * - Each SELECT: the database itself ends it after the limit, so none goes on alone on the server (MySQL's
 *   max_execution_time, MariaDB's max_statement_time, Postgres' statement_timeout). It is a limit of the session that
 *   is put back afterwards. run() must be called inside a transaction: Laravel doesn't repeat a query of a transaction
 *   after a lost connection, so no query can run again on a new session that has no limit.
 * - The whole step: after its time, no more queries start.
 * When the limit can't be set, nothing is read.
 */
class QueryLimit
{
    private const STEP = 'owner-private:fill: the time of the step is up';

    /** When the step must end (microtime), while one is going on. */
    private static ?float $until = null;
    /** The connections that check it. */
    private static ?\WeakMap $checked = null;

    /** Runs $read with at most $ms per query, and no new query after $until. */
    public function run(callable $read, int $ms, float $until): mixed
    {
        self::$checked ??= new \WeakMap();
        $db = DB::connection();
        if (!isset(self::$checked[$db])) {
            self::$checked[$db] = true;
            $db->beforeExecuting(function () {
                if (self::$until !== null && microtime(true) >= self::$until) throw new \RuntimeException(self::STEP);
            });
        }
        $old = $this->set($ms);
        try {
            self::$until = $until;

            return $read();
        } finally {
            self::$until = null;
            $this->putBack($old);
        }
    }

    /** Whether the error is one of these limits. */
    public static function reached(Throwable $e): bool
    {
        $code = $e instanceof \PDOException ? ($e->errorInfo[1] ?? null) : null;
        if (in_array((int) $code, [3024, 1969], true)) return true;   // MySQL's and MariaDB's query timeout
        foreach ([self::STEP, 'maximum statement execution time exceeded', 'max_statement_time exceeded', 'due to statement timeout'] as $text) {
            if (str_contains($e->getMessage(), $text)) return true;
        }

        return false;
    }

    /**
     * How a database limits its queries to $ms: the query that reads the present limit (null = it ends with the
     * transaction by itself), the start of the statement that sets it, and the new value. Null = it has no limit.
     */
    public static function statements(string $driver, int $ms): ?array
    {
        return match ($driver) {
            'mysql'   => ['SELECT @@SESSION.max_execution_time AS v', 'SET SESSION max_execution_time = ', $ms],
            'mariadb' => ['SELECT @@SESSION.max_statement_time AS v', 'SET SESSION max_statement_time = ', $ms / 1000],
            'pgsql'   => [null, 'SET LOCAL statement_timeout = ', $ms],
            default   => null,   // SQLite (tests)
        };
    }

    private static function driver(): string
    {
        $driver = DB::getDriverName();

        return $driver === 'mysql' && DB::connection()->isMaria() ? 'mariadb' : $driver;
    }

    /** Sets the limit and returns the old one. */
    protected function set(int $ms): mixed
    {
        $s = self::statements(self::driver(), $ms);
        if ($s === null) return null;
        [$read, $set, $value] = $s;
        $old = $read === null ? null : DB::selectOne($read)->v;
        DB::statement($set . $value);

        return $old;
    }

    protected function restore(mixed $old): void
    {
        if ($old === null) return;
        [, $set] = self::statements(self::driver(), 0);
        DB::statement($set . (float) $old);
    }

    /** Puts the old limit back. When that fails, the session is closed, so nothing else can get its limit. */
    private function putBack(mixed $old): void
    {
        try {
            $this->restore($old);
        } catch (Throwable) {
            DB::disconnect();
        }
    }
}
