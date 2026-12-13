<?php

namespace Tests\Feature\CompanyMove;

use App\Support\CompanyMove\Context;
use App\Support\CompanyMove\Reservation;
use App\Support\CompanyMove\Writer;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Tests\TestCase;

/**
 * Spec 372 final review 6, 13, 14: MySQL-only session behaviour, checked on a recording MySQL connection (the suite runs
 * on SQLite, which has none of these statements).
 */
class MysqlSessionTest extends TestCase
{
    /** A MySQL connection that records its statements; $fail: statement => the errors to throw first (driver codes). */
    private function fake(array $fail = []): MySqlConnection
    {
        $pdo = new RecordingPdo();

        return new class($pdo, $fail) extends MySqlConnection {
            public array $log = [];

            /** @var array<int, object> selectOne answers, in order (then v = 7) */
            public array $answers = [];

            public function __construct(\PDO $pdo, public array $fail)
            {
                parent::__construct($pdo, 'db', '', ['driver' => 'mysql', 'name' => 'fake']);
            }

            public function statement($query, $bindings = []): bool
            {
                $this->log[] = $query;
                foreach ($this->fail as $prefix => $codes) {
                    if (str_starts_with($query, $prefix) && $codes !== []) {
                        $code = array_shift($this->fail[$prefix]);
                        $e = new \PDOException('SQLSTATE[HY000]: General error: ' . $code);
                        $e->errorInfo = ['HY000', $code, 'x'];
                        throw new QueryException('fake', $query, [], $e);
                    }
                }

                return true;
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true)
            {
                $this->log[] = $query;

                return $this->answers !== [] ? array_shift($this->answers) : (object) ['v' => 7];
            }
        };
    }

    public function test_6_the_reservation_is_in_place_without_a_lock_with_a_short_lock_wait_and_tried_again(): void
    {
        $slept = [];
        Writer::$sleeper = function ($s) use (&$slept) {
            $slept[] = $s;
        };
        try {
            $db = $this->fake(['ALTER TABLE' => array_fill(0, 7, 1205)]);
            Writer::reserveMysql($db, 'users', 1000000100);
            $alters = array_values(array_filter($db->log, fn ($q) => str_starts_with($q, 'ALTER TABLE')));
            $this->assertSame(array_fill(0, 8, 'ALTER TABLE `users` AUTO_INCREMENT = 1000000101, ALGORITHM=INPLACE, LOCK=NONE'), $alters);
            // 372k: 1 s lock wait, 8 tries, half a second apart
            $this->assertSame(array_fill(0, 7, 500), $slept);
            // each try: the short wait before the ALTER, the session's own value after it
            $this->assertSame(['SELECT @@SESSION.lock_wait_timeout AS v', 'SET SESSION lock_wait_timeout = 1', $alters[0], 'SET SESSION lock_wait_timeout = 7'],
                array_slice($db->log, 0, 4));

            $db = $this->fake(['ALTER TABLE' => array_fill(0, 8, 1205)]);
            try {
                Writer::reserveMysql($db, 'users', 1000000100);
                $this->fail('no stop');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Stopped: the id reservation of users kept waiting on the table lock (8 tries)', $e->getMessage());
            }
        } finally {
            Writer::$sleeper = null;
        }
    }

    public function test_the_run_lock_is_checked_per_batch_and_taken_again_after_a_reconnect(): void
    {
        config(['company.default' => 'incepxion']);
        $ctx = new Context('likha');
        (fn () => $this->locked = true)->call($ctx);
        $db = $this->fake();
        $db->answers = [(object) ['o' => 41, 'c' => 41]];
        $ctx->keepLock($db);
        $this->assertSame(['SELECT IS_USED_LOCK(?) AS o, CONNECTION_ID() AS c'], $db->log);

        // a reconnect: the new session does not hold it, nobody does: taken again
        $db = $this->fake();
        $db->answers = [(object) ['o' => null, 'c' => 52], (object) ['v' => 1]];
        $ctx->keepLock($db);
        $this->assertSame('SELECT GET_LOCK(?, 0) AS v', $db->log[1]);

        // another session holds it: the run stops
        $db = $this->fake();
        $db->answers = [(object) ['o' => 60, 'c' => 52]];
        $this->expectExceptionMessage('Stopped: the run lock company_move.likha was lost (target reconnect) and another session holds it.');
        $ctx->keepLock($db);
    }

    public function test_13_the_retry_after_a_lost_connection_gets_the_settings_too(): void
    {
        $db = $this->fake();
        // Laravel's retry path: reconnect() (the reconnector), then the query again without beforeExecuting
        $db->setReconnector(fn ($c) => $c->setPdo(new RecordingPdo()));
        Context::hookSource($db);
        Context::prepareSource($db);
        $db->reconnect();
        $this->assertSame(['SET SESSION TRANSACTION READ ONLY', 'SET SESSION max_execution_time = ' . (int) config('company_move.source_read_ms', 15000)],
            $db->getPdo()->log, 'the new session is set up by the reconnect itself');
    }

    public function test_14_the_auto_increment_is_read_with_the_stats_cache_off(): void
    {
        $db = $this->fake();
        $this->assertSame(6, Reservation::sequence($db, 'users'));
        $this->assertSame('SET SESSION information_schema_stats_expiry = 0', $db->log[0]);
        $this->assertStringStartsWith('SELECT AUTO_INCREMENT AS v FROM information_schema.TABLES', $db->log[1]);
    }

    public function test_13_a_new_source_session_after_a_reconnect_gets_the_read_only_settings_again(): void
    {
        $db = $this->fake();
        $before = Context::$sourceSessions;
        Context::prepareSource($db);
        Context::prepareSource($db);
        $this->assertSame($before + 1, Context::$sourceSessions);
        $this->assertSame(['SET SESSION TRANSACTION READ ONLY', 'SET SESSION max_execution_time = ' . (int) config('company_move.source_read_ms', 15000)],
            $db->getPdo()->log);

        // Laravel's reconnect puts a new PDO on the same connection
        $db->setPdo(new RecordingPdo());
        Context::prepareSource($db);
        $this->assertSame($before + 2, Context::$sourceSessions);
        $this->assertSame('SET SESSION TRANSACTION READ ONLY', $db->getPdo()->log[0]);
    }
}

/** A PDO that records exec() instead of running it. */
class RecordingPdo extends \PDO
{
    public array $log = [];

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
    }

    public function exec(string $statement): int|false
    {
        $this->log[] = $statement;

        return 0;
    }
}
