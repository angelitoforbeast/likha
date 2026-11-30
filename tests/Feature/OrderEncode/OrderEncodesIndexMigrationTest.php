<?php

namespace Tests\Feature\OrderEncode;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Spec 335, S-335.1: the migration that adds (macro_output_id) and (psid) to order_encodes. The results are
 * checked on SQLite; the MySQL statements on a fake connection that records them and changes its own index list as
 * MySQL would (no statement reaches a database).
 */
class OrderEncodesIndexMigrationTest extends TestCase
{
    private const FILE = '2026_11_30_335000_add_lookup_indexes_to_order_encodes_table.php';
    private const MACRO = 'order_encodes_macro_output_id';
    private const PSID = 'order_encodes_psid';
    private const CREATE_MACRO = 'CREATE INDEX order_encodes_macro_output_id ON order_encodes (macro_output_id) ALGORITHM=INPLACE LOCK=NONE';
    private const CREATE_PSID = 'CREATE INDEX order_encodes_psid ON order_encodes (psid) ALGORITHM=INPLACE LOCK=NONE';
    private const SHORT = 'SET SESSION lock_wait_timeout = 10';
    private const RESTORE = 'SET SESSION lock_wait_timeout = 31536000';

    protected function tearDown(): void
    {
        config(['database.default' => 'sqlite']);
        parent::tearDown();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/' . self::FILE);
    }

    private function createTable(): void
    {
        (require database_path('migrations/2026_11_04_100000_create_order_encodes_table.php'))->up();
    }

    /** @return array<string, string> index name => its columns, in order (the primary key left out) */
    private function indexes(): array
    {
        $out = [];
        foreach (Schema::getIndexes('order_encodes') as $i) if (!$i['primary']) $out[$i['name']] = implode(',', $i['columns']);
        ksort($out);

        return $out;
    }

    // ---- SQLite: what is there after a run -------------------------------------------------------------------------

    public function test_S_335_1_1_up_adds_both_indexes_and_a_second_run_changes_nothing(): void
    {
        $this->createTable();
        $before = $this->indexes();

        $this->migration()->up();

        $after = $this->indexes();
        $this->assertSame([self::MACRO => 'macro_output_id', self::PSID => 'psid'], array_diff_key($after, $before), 'exactly the two new indexes');
        $this->assertSame($before, array_intersect_key($after, $before), 'the old indexes stay');

        $this->migration()->up();
        $this->assertSame($after, $this->indexes());
    }

    public function test_S_335_1_2_an_equal_index_with_another_name_is_not_added_again(): void
    {
        $this->createTable();
        Schema::table('order_encodes', function (Blueprint $t) {
            $t->index('macro_output_id', 'by_hand_macro');
            $t->index('psid', 'by_hand_psid');
        });
        $before = $this->indexes();

        $this->migration()->up();

        $this->assertSame($before, $this->indexes());
    }

    public function test_S_335_1_2_a_run_that_stopped_halfway_adds_only_the_missing_index(): void
    {
        foreach ([[self::MACRO, ['macro_output_id']], [self::PSID, ['psid']]] as [$name, $columns]) {
            Schema::dropIfExists('order_encodes');
            $this->createTable();
            Schema::table('order_encodes', fn (Blueprint $t) => $t->index($columns, $name));

            $this->migration()->up();

            $indexes = $this->indexes();
            $this->assertSame('macro_output_id', $indexes[self::MACRO] ?? null, "with $name there already");
            $this->assertSame('psid', $indexes[self::PSID] ?? null, "with $name there already");
        }
    }

    public function test_S_335_1_2_an_index_that_only_shares_columns_is_not_equal(): void
    {
        $this->createTable();
        Schema::table('order_encodes', function (Blueprint $t) {
            $t->index(['macro_output_id', 'status'], 'longer');
            $t->index(['psid', 'run_id'], 'longer_psid');
            $t->index(['run_id', 'psid'], 'other_order');
        });

        $this->migration()->up();

        $this->assertSame('macro_output_id', $this->indexes()[self::MACRO] ?? null);
        $this->assertSame('psid', $this->indexes()[self::PSID] ?? null);
    }

    public function test_S_335_1_2_without_the_table_up_and_down_do_nothing(): void
    {
        $this->assertFalse(Schema::hasTable('order_encodes'));

        $this->migration()->up();
        $this->migration()->down();

        $this->assertFalse(Schema::hasTable('order_encodes'));
    }

    public function test_S_335_1_3_down_removes_only_the_two_named_indexes_and_can_run_twice(): void
    {
        $this->createTable();
        Schema::table('order_encodes', function (Blueprint $t) {
            $t->index('psid', 'by_hand_psid');
            $t->index(['psid', 'run_id'], 'order_encodes_psid_run_id');
        });
        $before = $this->indexes();
        $this->migration()->up();
        $this->assertArrayHasKey(self::MACRO, $this->indexes());
        $this->assertArrayNotHasKey(self::PSID, $this->indexes(), 'the index made by hand already covers it');

        $this->migration()->down();
        $this->assertSame($before, $this->indexes(), 'the indexes made by hand stay');
        $this->migration()->down();
        $this->assertSame($before, $this->indexes());

        // Both ours: both go.
        Schema::table('order_encodes', fn (Blueprint $t) => $t->dropIndex('by_hand_psid'));
        $this->migration()->up();
        $this->assertArrayHasKey(self::PSID, $this->indexes());
        $this->migration()->down();
        $this->assertSame(array_diff_key($before, ['by_hand_psid' => 1]), $this->indexes());
    }

    // ---- MySQL: the statements, on a fake connection ---------------------------------------------------------------

    /** @param array<string, array<int, string>> $indexes name => columns that the fake table has */
    private function fakeMysql(array $indexes = [], bool $table = true): FakeMysqlIndexes
    {
        $fake = new FakeMysqlIndexes(fn () => throw new \LogicException('the fake connection reached a database'), 'fake', '', ['driver' => 'mysql', 'name' => 'fake_mysql']);
        $fake->indexes = array_map(fn ($columns) => ['columns' => $columns], $indexes);
        $fake->table = $table;
        config(['database.connections.fake_mysql' => ['driver' => 'mysql'], 'database.default' => 'fake_mysql']);
        DB::extend('fake_mysql', fn () => $fake);
        DB::purge('fake_mysql');

        return $fake;
    }

    public function test_S_335_1_4_mysql_builds_each_index_online_in_its_own_statement_with_a_short_lock_wait(): void
    {
        $fake = $this->fakeMysql(['PRIMARY' => ['id'], 'order_encodes_page_created' => ['page', 'created_at']]);

        $this->migration()->up();
        $this->assertSame([self::SHORT, self::CREATE_MACRO, self::CREATE_PSID, self::RESTORE], $fake->statements);
        $this->assertSame(31536000, $fake->wait);

        // A second run finds both and builds nothing.
        $fake->statements = [];
        $this->migration()->up();
        $this->assertSame([self::SHORT, self::RESTORE], $fake->statements);
    }

    public function test_S_335_1_4_mysql_puts_back_the_lock_wait_when_a_build_fails_and_the_next_run_finishes(): void
    {
        foreach ([self::CREATE_MACRO => [self::SHORT, self::CREATE_MACRO, self::RESTORE],
            self::CREATE_PSID => [self::SHORT, self::CREATE_MACRO, self::CREATE_PSID, self::RESTORE]] as $fails => $expected) {
            $fake = $this->fakeMysql(['PRIMARY' => ['id']]);
            $fake->failOn = $fails;

            $error = null;
            try {
                $this->migration()->up();
            } catch (\RuntimeException $e) {
                $error = $e->getMessage();
            }
            $this->assertStringContainsString('Lock wait timeout exceeded', (string) $error, 'the migration fails, so it can be run again');
            $this->assertSame($expected, $fake->statements);
            $this->assertSame(31536000, $fake->wait, 'put back after the failure');

            $fake->failOn = null;
            $this->migration()->up();
            $this->assertSame([['macro_output_id'], ['psid']], [$fake->indexes[self::MACRO]['columns'], $fake->indexes[self::PSID]['columns']]);
            $this->assertSame([self::MACRO, self::PSID], $fake->built, 'each was built once');
            $this->assertSame(31536000, $fake->wait);
        }
    }

    public function test_S_335_1_4_mysql_puts_back_the_lock_wait_the_session_had(): void
    {
        $fake = $this->fakeMysql(['PRIMARY' => ['id']]);
        $fake->wait = 77;

        $this->migration()->up();

        $this->assertSame(77, $fake->wait);
        $this->assertSame('SET SESSION lock_wait_timeout = 77', end($fake->statements));
    }

    public function test_S_335_1_4_mysql_down_puts_back_the_lock_wait_when_a_drop_fails(): void
    {
        $fake = $this->fakeMysql(['PRIMARY' => ['id'], self::MACRO => ['macro_output_id'], self::PSID => ['psid']]);
        $fake->failOn = 'ALTER TABLE order_encodes DROP INDEX order_encodes_psid, ALGORITHM=INPLACE, LOCK=NONE';

        $error = null;
        try {
            $this->migration()->down();
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }
        $this->assertStringContainsString('Lock wait timeout exceeded', (string) $error);
        $this->assertSame(31536000, $fake->wait);

        $fake->failOn = null;
        $this->migration()->down();
        $this->assertSame(['PRIMARY'], array_keys($fake->indexes));
    }

    public function test_S_335_1_2_mysql_compares_the_whole_visible_columns_of_an_index(): void
    {
        // Equal under other names: nothing is built.
        $fake = $this->fakeMysql(['PRIMARY' => ['id'], 'a' => ['macro_output_id'], 'b' => ['psid']]);
        $this->migration()->up();
        $this->assertSame([self::SHORT, self::RESTORE], $fake->statements);

        // Longer, in another order, a prefix of a column, invisible, or an expression: not equal, so both are built.
        $fake = $this->fakeMysql(['PRIMARY' => ['id'], 'longer' => ['macro_output_id', 'status'], 'longer_psid' => ['psid', 'run_id'], 'other_order' => ['run_id', 'psid']]);
        $fake->indexes['prefix'] = ['columns' => ['psid'], 'sub_part' => 4];
        $fake->indexes['hidden'] = ['columns' => ['macro_output_id'], 'visible' => 'NO'];
        $fake->indexes['expression'] = ['columns' => [null]];
        $this->migration()->up();
        $this->assertSame([self::SHORT, self::CREATE_MACRO, self::CREATE_PSID, self::RESTORE], $fake->statements);
    }

    public function test_S_335_1_2_mysql_without_the_table_runs_no_statement(): void
    {
        $fake = $this->fakeMysql([], false);

        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame([], $fake->statements);
    }

    public function test_S_335_1_3_mysql_down_drops_only_the_named_indexes_online(): void
    {
        $fake = $this->fakeMysql(['PRIMARY' => ['id'], 'by_hand_psid' => ['psid'], 'order_encodes_psid_run_id' => ['psid', 'run_id'],
            self::MACRO => ['macro_output_id'], self::PSID => ['psid']]);

        $this->migration()->down();

        $this->assertSame([self::SHORT,
            'ALTER TABLE order_encodes DROP INDEX order_encodes_macro_output_id, ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE order_encodes DROP INDEX order_encodes_psid, ALGORITHM=INPLACE, LOCK=NONE',
            self::RESTORE], $fake->statements);
        $this->assertSame(['PRIMARY', 'by_hand_psid', 'order_encodes_psid_run_id'], array_keys($fake->indexes));

        $fake->statements = [];
        $this->migration()->down();
        $this->assertSame([self::SHORT, self::RESTORE], $fake->statements);
    }
}

/** A MySQL connection with no database: it answers the migration's reads from its own list and records every statement. */
class FakeMysqlIndexes extends MySqlConnection
{
    /** @var array<string, array{columns: array<int, ?string>, sub_part?: int, visible?: string}> */
    public array $indexes = [];
    /** @var array<int, string> */
    public array $statements = [];
    /** @var array<int, string> the indexes that were built, in order */
    public array $built = [];
    public bool $table = true;
    public int $wait = 31536000;
    public ?string $failOn = null;

    public function select($query, $bindings = [], $useReadPdo = true)
    {
        if (str_contains($query, 'information_schema.tables')) return [(object) ['exists' => (int) $this->table]];
        if ($query === 'SELECT @@SESSION.lock_wait_timeout AS v') return [(object) ['v' => $this->wait]];
        if ($query !== 'SHOW INDEX FROM order_encodes') throw new \LogicException('A read the fake does not know: ' . $query);

        $rows = [];
        foreach ($this->indexes as $name => $i) {
            foreach ($i['columns'] as $n => $column) {
                // A prefix length is on the last column of the index here.
                $rows[] = (object) ['Table' => 'order_encodes', 'Key_name' => $name, 'Seq_in_index' => $n + 1, 'Column_name' => $column,
                    'Sub_part' => $n === count($i['columns']) - 1 ? ($i['sub_part'] ?? null) : null, 'Index_type' => 'BTREE', 'Visible' => $i['visible'] ?? 'YES'];
            }
        }

        return $rows;
    }

    public function statement($query, $bindings = [])
    {
        $this->statements[] = $query;
        if ($query === $this->failOn) throw new \RuntimeException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction');
        if (preg_match('/^SET SESSION lock_wait_timeout = (\d+)$/', $query, $m)) {
            $this->wait = (int) $m[1];
        } elseif (preg_match('/^CREATE INDEX (\S+) ON order_encodes \(([^)]+)\) ALGORITHM=INPLACE LOCK=NONE$/', $query, $m)) {
            if ($this->wait > 10) throw new \LogicException('built without the short lock wait');
            $this->indexes[$m[1]] = ['columns' => explode(', ', $m[2])];
            $this->built[] = $m[1];
        } elseif (preg_match('/^ALTER TABLE order_encodes DROP INDEX (\S+), ALGORITHM=INPLACE, LOCK=NONE$/', $query, $m)) {
            if ($this->wait > 10) throw new \LogicException('dropped without the short lock wait');
            unset($this->indexes[$m[1]]);
        } else {
            throw new \LogicException('A statement the fake does not know: ' . $query);
        }

        return true;
    }
}
