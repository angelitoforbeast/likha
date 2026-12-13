<?php

namespace Tests\Feature\CompanyMove;

use App\Support\CompanyMove\Freeze;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Tests\TestCase;

/**
 * Spec 372 rehearsal at 9b63b33c (372l S1): Likha's RDS has performance_schema and GTIDs off, so the freeze is enforced
 * (the admin revokes INSERT, UPDATE, DELETE) and the move checks it: SHOW GRANTS of the source user and three probes
 * that change nothing even when allowed, each denied with 1142. Checked on a MySQL connection that answers by query (the
 * suite runs on SQLite, which has no grants).
 */
class FreezeLockTest extends TestCase
{
    /**
     * @param array<int, string> $grants SHOW GRANTS lines
     * @param array<string, int|null> $probes verb => the error code it answers (null: it goes through)
     */
    private function mysql(array $grants, array $probes = ['UPDATE' => 1142, 'INSERT' => 1142, 'DELETE' => 1142], array $select = [], array $lists = []): MySqlConnection
    {
        return new class(new \PDO('sqlite::memory:'), $grants, $probes, $select, $lists) extends MySqlConnection {
            public array $log = [];

            /** @param array<string, array<int, object>> $lists select() answers by query substring (then the grants) */
            public function __construct(\PDO $pdo, public array $grants, public array $probes, public array $answers, public array $lists)
            {
                parent::__construct($pdo, 'likha_db', '', ['driver' => 'mysql', 'name' => 'fake']);
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true)
            {
                $this->log[] = $query;
                foreach ($this->answers as $needle => $a) if (str_contains($query, $needle)) return $a;

                if (str_contains($query, 'CURRENT_ROLE()')) return (object) ['r' => 'NONE'];
                if (str_contains($query, 'event_scheduler')) return (object) ['e' => 'OFF'];

                return str_contains($query, 'DATABASE()') ? (object) ['d' => 'likha_db'] : null;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
            {
                $this->log[] = $query;
                foreach ($this->lists as $needle => $rows) if (str_contains($query, $needle)) return $rows;
                if (!str_starts_with($query, 'SHOW GRANTS')) return [];

                return array_map(fn ($g) => (object) ['Grants for likha_app@%' => $g], $this->grants);
            }

            public function statement($query, $bindings = []): bool
            {
                $this->log[] = $query;
                foreach ($this->probes as $verb => $code) {
                    if (str_starts_with($query, $verb) && $code !== null) {
                        $e = new \PDOException("SQLSTATE[42000]: $code command denied");
                        $e->errorInfo = ['42000', $code, 'x'];
                        throw new QueryException('source', $query, [], $e);
                    }
                }

                return true;
            }
        };
    }

    /** The freeze's grants (372n): REVOKE ALL, then GRANT SELECT, SHOW VIEW. */
    private const RO = ['GRANT USAGE ON *.* TO `likha_app`@`%`', 'GRANT SELECT, SHOW VIEW ON `likha_db`.* TO `likha_app`@`%`'];

    public function test_a_read_only_user_whose_probes_are_denied_passes_and_the_probes_change_nothing(): void
    {
        $db = $this->mysql(self::RO);
        $this->assertNull(Freeze::writeAccess($db));
        $this->assertContains('SHOW GRANTS FOR CURRENT_USER()', $db->log);
        foreach (Freeze::PROBES as $sql) {
            $this->assertContains($sql, $db->log);
            $this->assertStringEndsWith('WHERE 1 = 0', $sql, 'a probe matches no row');
        }
        $this->assertSame(3, count(array_keys($db->log, 'SET TRANSACTION READ WRITE')), 'each probe meets the privilege check, not the READ ONLY session');
    }

    public function test_grants_that_still_write_refuse(): void
    {
        $cases = [
            'the app grant' => [['GRANT SELECT, INSERT, UPDATE, DELETE ON `likha_db`.* TO `likha_app`@`%`'], 'INSERT, UPDATE, DELETE on `likha_db`.*'],
            'ALL on the schema (Likha production)' => [['GRANT ALL PRIVILEGES ON `likha_db`.* TO `likha_app`@`%`'], implode(', ', Freeze::WRITES) . ' on `likha_db`.*'],
            '372n: what ALL leaves after a 9-privilege revoke' => [['GRANT SELECT, REFERENCES, SHOW VIEW, TRIGGER, EVENT, CREATE ROUTINE, ALTER ROUTINE, LOCK TABLES, CREATE TEMPORARY TABLES ON `likha_db`.* TO `likha_app`@`%`'],
                'TRIGGER, EVENT, CREATE ROUTINE, ALTER ROUTINE, LOCK TABLES, CREATE TEMPORARY TABLES on `likha_db`.*'],
            'F4: DDL and EXECUTE' => [['GRANT SELECT, DROP, ALTER, CREATE, INDEX, CREATE VIEW, EXECUTE ON `likha_db`.* TO `likha_app`@`%`'], 'DROP, ALTER, CREATE, INDEX, CREATE VIEW, EXECUTE on `likha_db`.*'],
            'a global grant' => [['GRANT SELECT, INSERT ON *.* TO `likha_app`@`%`'], 'INSERT on *.*'],
            'a wildcard schema' => [['GRANT UPDATE ON `likha%`.* TO `likha_app`@`%`'], 'UPDATE on `likha%`.*'],
            'one table' => [['GRANT DELETE ON `likha_db`.`macro_output` TO `likha_app`@`%`'], 'DELETE on `likha_db`.`macro_output`'],
            'a column' => [['GRANT SELECT, UPDATE (`waybill`, `status`) ON `likha_db`.`macro_output` TO `likha_app`@`%`'], 'UPDATE on `likha_db`.`macro_output`'],
        ];
        foreach ($cases as $name => [$grants, $want]) {
            $this->assertSame([$want], Freeze::grantWrites([...self::RO, ...$grants], 'likha_db'), $name);
            $this->assertStringContainsString($want, (string) Freeze::writeAccess($this->mysql([...self::RO, ...$grants])), $name);
        }
        // another schema, a routine, and a partial revoke of a global grant: not writes on likha_db
        $this->assertSame([], Freeze::grantWrites(['GRANT ALL PRIVILEGES ON `incepxion`.* TO `likha_app`@`%`', 'GRANT EXECUTE ON PROCEDURE `likha_db`.`p` TO `likha_app`@`%`',
            'GRANT INSERT, UPDATE, DELETE ON *.* TO `likha_app`@`%`', 'REVOKE INSERT, UPDATE, DELETE ON `likha_db`.* FROM `likha_app`@`%`',
            'GRANT SELECT ON `likha\_db`.* TO `likha_app`@`%`'], 'likha_db'));
        // an escaped underscore is a literal one; an unescaped one matches any character
        $this->assertSame([], Freeze::grantWrites(['GRANT INSERT ON `likha\_db`.* TO `u`@`%`'], 'likhaXdb'));
        $this->assertSame(['INSERT on `likha_db`.*'], Freeze::grantWrites(['GRANT INSERT ON `likha_db`.* TO `u`@`%`'], 'likhaXdb'));
    }

    public function test_F1_F3_F5_N2_other_sessions_definer_routines_events_unread_grants_and_an_active_role_refuse(): void
    {
        $db = $this->mysql(self::RO, lists: ['PROCESSLIST' => [(object) ['id' => 41, 'host' => '10.0.1.7:50112', 'command' => 'Sleep'], (object) ['id' => 57, 'host' => '10.0.1.8:41200', 'command' => 'Query']]]);
        $this->assertSame('2 other session(s) of this account are open (opened before the REVOKE they keep writing; kill them with mysql.rds_kill): '
            . 'id 41 from 10.0.1.7:50112 (Sleep), id 57 from 10.0.1.8:41200 (Query)', Freeze::writeAccess($db));
        $q = collect($db->log)->first(fn ($l) => str_contains($l, 'PROCESSLIST'));
        $this->assertStringContainsString("WHERE USER = SUBSTRING_INDEX(CURRENT_USER(), '@', 1) AND ID <> CONNECTION_ID()", $q);
        $this->assertStringNotContainsString('INFO', $q, 'never the SQL text of another session');

        $this->assertSame("SQL SECURITY DEFINER routine(s) in the schema (they write with their definer's rights): close_day",
            Freeze::writeAccess($this->mysql(self::RO, lists: ['information_schema.ROUTINES' => [(object) ['n' => 'close_day']]])));
        $this->assertSame('enabled event(s) in the schema (disable them in the freeze step): nightly_rollup',
            Freeze::writeAccess($this->mysql(self::RO, lists: ['information_schema.EVENTS' => [(object) ['n' => 'nightly_rollup']]])));
        // N2: the event scheduler is on (an event in another schema runs as its definer)
        $this->assertSame('the event scheduler is ON (turn event_scheduler OFF in the freeze step)',
            Freeze::writeAccess($this->mysql(self::RO, select: ['event_scheduler' => (object) ['e' => 'ON']])));
        $this->assertNull(Freeze::writeAccess($this->mysql(self::RO, select: ['event_scheduler' => (object) ['e' => 'DISABLED']])));
        $this->assertSame('cannot confirm: a grant line this check does not read: GRANT `writer_role`@`%` TO `likha_app`@`%`',
            Freeze::writeAccess($this->mysql([...self::RO, 'GRANT `writer_role`@`%` TO `likha_app`@`%`'])));
        $this->assertSame('cannot confirm: a role is active (`writer_role`@`%`); its grants are not read here',
            Freeze::writeAccess($this->mysql(self::RO, select: ['CURRENT_ROLE()' => (object) ['r' => '`writer_role`@`%`']])));
    }

    public function test_a_probe_that_goes_through_or_answers_otherwise_refuses(): void
    {
        // a role, or a grant this reading misses: the probe still finds it
        $this->assertSame('a DELETE went through (the probe, which changes no row)',
            Freeze::writeAccess($this->mysql(self::RO, ['UPDATE' => 1142, 'INSERT' => 1142, 'DELETE' => null])));
        // the session's READ ONLY answered, or the server's read_only: not a missing privilege, so no evidence
        $this->assertSame('cannot confirm: the UPDATE probe answered 1792, not 1142 (denied)',
            Freeze::writeAccess($this->mysql(self::RO, ['UPDATE' => 1792, 'INSERT' => 1142, 'DELETE' => 1142])));
        $this->assertSame('cannot confirm: the INSERT probe answered 1290, not 1142 (denied)',
            Freeze::writeAccess($this->mysql(self::RO, ['UPDATE' => 1142, 'INSERT' => 1290, 'DELETE' => 1142])));
    }

    public function test_gtid_is_read_only_when_gtid_mode_is_on_and_is_a_warning(): void
    {
        $this->assertNull(Freeze::gtid($this->mysql(self::RO, select: ['gtid_mode' => (object) ['m' => 'OFF_PERMISSIVE', 'v' => '']])));
        $this->assertSame('aaaa:1-100', Freeze::gtid($this->mysql(self::RO, select: ['gtid_mode' => (object) ['m' => 'ON', 'v' => 'aaaa:1-100']])));
        $db = $this->mysql(self::RO, select: ['GTID_SUBTRACT' => (object) ['d' => 'aaaa:101-104']]);
        $this->assertStringStartsWith('warning: the source server executed transactions since the freeze mark (GTID aaaa:101-104); not refused',
            (string) Freeze::gtidWarning($db, 'aaaa:1-100', 'aaaa:1-104'));
        $this->assertNull(Freeze::gtidWarning($db, null, 'aaaa:1-104'));
    }
}
