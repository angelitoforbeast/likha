<?php

namespace Tests\Feature\CompanyMove;

use App\Support\CompanyMove\Context;
use App\Support\CompanyMove\Reservation;
use App\Support\CompanyMove\Writer;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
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

            /** @var array<int, array> the bindings of each statement() */
            public array $bound = [];

            public function statement($query, $bindings = []): bool
            {
                $this->log[] = $query;
                $this->bound[] = $bindings;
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
        (function () {
            $this->locked = true;
            $this->lockNames = ['company_move.likha'];
            $this->otherLocks = ['company_move.likha.t.chatbot_events', 'company_move.likha.t.chatbot_replies'];
        })->call($ctx);
        $db = $this->fake();
        $db->answers = [(object) ['o' => 41, 'c' => 41]];
        $ctx->keepLock($db);
        $this->assertSame(['SELECT IS_USED_LOCK(?) AS o, CONNECTION_ID() AS c'], $db->log);

        // a reconnect: the new session does not hold it, nobody does: taken again, then the table locks checked (372p)
        $db = $this->fake();
        $db->answers = [(object) ['o' => null, 'c' => 52], (object) ['v' => 1], (object) ['v' => '']];
        $ctx->keepLock($db);
        $this->assertSame('SELECT GET_LOCK(?, 0) AS v', $db->log[1]);
        $this->assertSame("SELECT CONCAT_WS(',', IF(IS_FREE_LOCK(?) = 1, NULL, ?), IF(IS_FREE_LOCK(?) = 1, NULL, ?)) AS v", $db->log[2]);

        // taken again, but a history worker took its table lock in the gap: the run stops
        $db = $this->fake();
        $db->answers = [(object) ['o' => null, 'c' => 52], (object) ['v' => 1], (object) ['v' => 'company_move.likha.t.chatbot_replies']];
        try {
            $ctx->keepLock($db);
            $this->fail('not stopped');
        } catch (\RuntimeException $e) {
            $this->assertSame('Stopped: the run lock was lost (target reconnect) and another company:move run took company_move.likha.t.chatbot_replies meanwhile.', $e->getMessage());
        }

        // another session holds it: the run stops
        $db = $this->fake();
        $db->answers = [(object) ['o' => 60, 'c' => 52]];
        $this->expectExceptionMessage('Stopped: the run lock company_move.likha was lost (target reconnect) and another session holds it.');
        $ctx->keepLock($db);
    }

    public function test_372p_a_history_worker_takes_its_table_locks_then_checks_the_company_lock_and_checks_every_lock_per_batch(): void
    {
        config(['company.default' => 'incepxion']);
        $ctx = new Context('likha');
        $db = $this->fake();
        $db->answers = [(object) ['v' => 1], (object) ['v' => 1], (object) ['v' => '']];
        DB::shouldReceive('connection')->andReturn($db);
        $this->assertTrue($ctx->lock(['chatbot_replies', 'chatbot_events']));
        $this->assertSame(['SELECT GET_LOCK(?, 0) AS v', 'SELECT GET_LOCK(?, 0) AS v', "SELECT CONCAT_WS(',', IF(IS_FREE_LOCK(?) = 1, NULL, ?)) AS v"], $db->log);

        // per batch: both table locks are checked
        $db->log = [];
        $db->answers = [(object) ['o' => 7, 'c' => 7], (object) ['o' => 7, 'c' => 7]];
        $ctx->keepLock($db);
        $this->assertSame(['SELECT IS_USED_LOCK(?) AS o, CONNECTION_ID() AS c', 'SELECT IS_USED_LOCK(?) AS o, CONNECTION_ID() AS c'], $db->log);

        // the company lock in use: refused, and both table locks released again
        $other = new Context('likha');
        $db->log = [];
        $db->answers = [(object) ['v' => 1], (object) ['v' => 1], (object) ['v' => 'company_move.likha']];
        $this->assertFalse($other->lock(['chatbot_replies', 'chatbot_events']));
        $this->assertSame('company_move.likha', $other->busyLock);
        $this->assertSame(['SELECT RELEASE_LOCK(?) AS v', 'SELECT RELEASE_LOCK(?) AS v'], array_slice($db->log, 3));
    }

    public function test_372p_the_company_lock_checks_every_table_lock_in_one_query(): void
    {
        config(['company.default' => 'incepxion']);
        $ctx = new Context('likha');
        $db = $this->fake();
        $db->answers = [(object) ['v' => 1], (object) ['v' => '']];
        DB::shouldReceive('connection')->andReturn($db);
        $this->assertTrue($ctx->lock());
        $this->assertCount(2, $db->log);
        $this->assertSame(count(\App\Support\CompanyMove\Catalog::tables()), substr_count($db->log[1], 'IS_FREE_LOCK(?)'));
        $this->assertSame('company_move.likha.t.chatbot_events', $ctx->lockName('chatbot_events'));
        $this->assertLessThanOrEqual(64, strlen($ctx->lockName(str_repeat('x', 60))));
    }
    public function test_372q_the_move_target_session_allows_zero_dates_keeps_strict_and_gets_it_again_after_a_reconnect(): void
    {
        config(['company.default' => 'incepxion']);
        $strict = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';
        $db = $this->fake();
        $db->answers = [(object) ['m' => $strict]];
        DB::shouldReceive('connection')->andReturn($db);
        $ctx = new Context('likha');

        // not a writing phase: the session is left as it is
        $ctx->target();
        $this->assertSame([], $db->log);

        $ctx->allowZeroDates();
        $this->assertSame(['SELECT @@SESSION.sql_mode AS m', 'SET SESSION sql_mode = ?'], $db->log);
        $this->assertSame([['ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION']], $db->bound);
        $this->assertStringNotContainsString('GLOBAL', implode(' ', $db->log));

        // the same session: once only
        $ctx->target();
        $this->assertCount(2, $db->log);

        // a new session (a reconnect, here Laravel's reconnector): set again on it
        $db->setReconnector(fn ($c) => $c->setPdo(new RecordingPdo()));
        Context::hookTarget($db);
        $db->log = $db->bound = [];
        $db->answers = [(object) ['m' => 'STRICT_ALL_TABLES,NO_ZERO_DATE']];
        $db->reconnect();
        $this->assertSame(['SELECT @@SESSION.sql_mode AS m', 'SET SESSION sql_mode = ?'], $db->log);
        $this->assertSame([['STRICT_ALL_TABLES']], $db->bound);

        // a session whose mode has neither: nothing set
        $db->setPdo(new RecordingPdo());
        $db->log = $db->bound = [];
        $db->answers = [(object) ['m' => 'STRICT_TRANS_TABLES']];
        $ctx->target();
        $this->assertSame(['SELECT @@SESSION.sql_mode AS m'], $db->log);
    }
    public function test_372q_a_disconnected_connection_without_a_pdo_is_left_for_its_reconnect(): void
    {
        $db = $this->fake();
        $db->setPdo(null);
        Context::prepareSource($db);
        Context::prepareTarget($db);
        $this->assertSame([], $db->log);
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
