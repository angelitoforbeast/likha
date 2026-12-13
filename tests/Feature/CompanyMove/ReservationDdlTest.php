<?php

namespace Tests\Feature\CompanyMove;

use App\Support\CompanyMove\Context;
use App\Support\CompanyMove\Writer;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

/**
 * Spec 372, the rehearsal's setup failure ("There is no active transaction" on permissions): the id reservation is
 * DDL on MySQL (ALTER TABLE ... AUTO_INCREMENT), and MySQL commits the open transaction on DDL, so Laravel's commit
 * then throws. The suite runs on SQLite, where the reservation is a sqlite_sequence write; these tests make SQLite act
 * like MySQL there: a reservation inside a transaction commits it (like the implicit commit) and is recorded.
 */
class ReservationDdlTest extends MoveTestCase
{
    private const O = self::OFFSET;

    /** @var array<int, string> reservations that ran inside a transaction */
    private array $inTransaction = [];

    protected function setUp(): void
    {
        parent::setUp();
        $target = $this->tgt()->getName();
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) use ($target) {
            if ($q->connectionName !== $target || !preg_match('/^\s*(insert|update).*sqlite_sequence/is', $q->sql)) return;
            if ($q->connection->transactionLevel() === 0) return;
            $this->inTransaction[] = $q->sql;
            // MySQL's implicit commit on DDL: the transaction Laravel thinks is open is gone
            if ($q->connection->getPdo()->inTransaction()) $q->connection->getPdo()->commit();
        });
        $this->user($this->src(), 1, 'one@likha.test');
        $this->page($this->src(), 'Likha Shop', 'botcake', 'page_id', '111');
    }

    private function run_(array $args): array
    {
        $code = Artisan::call('company:move', ['--from' => 'likha', '--target-is-copy' => true] + $args);

        return [$code, str_replace("\r", '', Artisan::output())];
    }

    public function test_every_phase_reserves_outside_any_transaction(): void
    {
        foreach (['setup', 'recent', 'history'] as $phase) {
            [$code, $out] = $this->run_(['--phase' => $phase]);
            $this->assertSame(0, $code, "$phase: $out");
        }
        $this->user($this->src(), 2, 'two@likha.test');
        [$code, $out] = $this->run_(['--phase' => 'resync', '--since' => now()->subHour()->toDateTimeString()]);
        $this->assertSame(0, $code, $out);
        $this->assertSame([], $this->inTransaction);
        $this->assertSame(['one@likha.test', 'two@likha.test'], $this->tgt()->table('users')->where('id', '>', self::O)->orderBy('id')->pluck('email')->all());
        // the reservation is there: users' sequence is at its top
        $top = json_decode($this->targetValue('company_move.likha.users'), true)['top'];
        $this->assertSame($top, (int) $this->tgt()->table('sqlite_sequence')->where('name', 'users')->value('seq'));
    }

    public function test_the_reservation_refuses_inside_a_transaction(): void
    {
        $writer = new Writer(new Context('likha'));
        try {
            $this->tgt()->transaction(fn () => $writer->reserve('users', self::O + 100));
            $this->fail('no refusal');
        } catch (\RuntimeException $e) {
            $this->assertSame('Refused: the id reservation of users is DDL (ALTER TABLE) and must not run inside a transaction.', $e->getMessage());
        }
        $this->assertNull($this->tgt()->table('sqlite_sequence')->where('name', 'users')->where('seq', '>', self::O)->value('seq'));
    }

    public function test_an_empty_source_table_gets_no_reservation_until_its_first_row(): void
    {
        $this->src()->table('permissions')->delete();
        $this->tgt()->table('permissions')->delete();
        [$code, $out] = $this->run_(['--phase' => 'setup']);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/^permissions\s+inserted 0, skipped 0, kept 0/m', $out);
        $p = json_decode($this->targetValue('company_move.likha.permissions'), true);
        $this->assertFalse($p['reserved']);
        $this->assertTrue($p['done']);
        $this->assertLessThan(self::O, (int) $this->tgt()->table('sqlite_sequence')->where('name', 'permissions')->value('seq'));

        // its first row: reserved then (outside the transaction), then copied (catchup: history no longer covers setup tables)
        $this->src()->table('permissions')->insert(['id' => 1, 'name' => 'only.likha', 'guard_name' => 'web']);
        [$code, $out] = $this->run_(['--phase' => 'catchup', '--table' => ['permissions']]);
        $this->assertSame(0, $code, $out);
        $p = json_decode($this->targetValue('company_move.likha.permissions'), true);
        $this->assertTrue($p['reserved']);
        $this->assertSame($p['top'], (int) $this->tgt()->table('sqlite_sequence')->where('name', 'permissions')->value('seq'));
        $this->assertSame('only.likha', $this->tgt()->table('permissions')->where('id', self::O + 1)->value('name'));
        $this->assertSame([], $this->inTransaction);
    }

    public function test_a_failure_prints_the_table_class_and_message_and_logs_the_trace(): void
    {
        Log::spy();
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) {
            if (str_contains($q->sql, 'sqlite_sequence') && str_starts_with(strtolower(ltrim($q->sql)), 'insert')) throw new \LogicException('boom on the reservation');
        });
        [$code, $out] = $this->run_(['--phase' => 'setup']);
        $this->assertSame(1, $code);
        $this->assertMatchesRegularExpression('/^\S+: LogicException: boom on the reservation$/m', $out);
        Log::shouldHaveReceived('error')->withArgs(fn ($msg, $ctx) => $msg === 'COMPANY_MOVE_FAILED' && $ctx['phase'] === 'setup'
            && is_string($ctx['table']) && $ctx['exception'] instanceof \LogicException)->once();
    }

    public function test_a_phase_scans_only_the_tables_it_writes_and_a_retry_skips_finished_ones(): void
    {
        // a page id with no botcake/page_id row in a history table: setup does not scan it, history refuses
        $this->src()->table('chatbot_events')->insert(['id' => 1, 'page_id' => 4242, 'psid' => 1, 'type' => 'x', 'created_at' => now()]);
        [$code, $out] = $this->run_(['--phase' => 'setup']);
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('page id 4242', $out);
        [$code, $out] = $this->run_(['--phase' => 'history']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('- page id 4242 is used in chatbot_events.page_id but has no botcake/page_id row in the source', $out);
        $this->src()->table('chatbot_events')->delete();

        // a retry of setup: the finished tables with nothing new are not scanned again
        [$code, $out] = $this->run_(['--phase' => 'setup']);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/Checks: the per-table source scans cover the \d+ table\(s\) this run writes, not the \d+ finished with nothing new\./', $out);
        // a finished table with a new source row is scanned again
        $this->page($this->src(), 'Likha Shop', 'botcake', 'other_key', 'v');
        $finished = fn (string $o) => (int) preg_replace('/.*not the (\d+) finished.*/s', '$1', $o);
        $before = $finished($out);
        [$code, $out] = $this->run_(['--phase' => 'setup']);
        $this->assertSame(0, $code, $out);
        $this->assertSame($before - 1, $finished($out));
    }
}
