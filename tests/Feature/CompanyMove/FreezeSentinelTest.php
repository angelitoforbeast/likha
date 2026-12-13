<?php

namespace Tests\Feature\CompanyMove;

use App\Support\CompanyMove\Checksums;
use App\Support\CompanyMove\Context;
use App\Support\CompanyMove\Freeze;
use App\Support\CompanyMove\Windows;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 372 re-review at 69b6e1ac (372k): no catchup after activation (A), no live history before the freeze (B), the
 * freeze sentinel (C), the MD5 row hash (D), windows that can shrink to one block (E), and the checksum fingerprint.
 */
class FreezeSentinelTest extends MoveTestCase
{
    private const O = self::OFFSET;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user($this->src(), 1, 'one@likha.test');
        $this->src()->table('users')->where('id', 1)->update(['updated_at' => now()->subDay()]);
        $this->page($this->src(), 'Likha Shop', 'botcake', 'page_id', '111');
        foreach (range(1, 12) as $id) {
            $this->src()->table('macro_output')->insert(['id' => $id, 'PAGE' => 'Likha Shop', 'FULL NAME' => 'Buyer ' . $id,
                'created_at' => now()->subDays(10)->toDateTimeString(), 'updated_at' => now()->subDays(5)->toDateTimeString()]);
        }
        foreach (['setup', 'recent'] as $phase) $this->assertSame(0, $this->run_(['--phase' => $phase])[0]);
    }

    private function run_(array $args, string $command = 'company:move'): array
    {
        $code = Artisan::call($command, $command === 'company:move' ? ['--from' => 'likha', '--target-is-copy' => true] + $args : $args);

        return [$code, str_replace("\r", '', Artisan::output())];
    }

    public function test_A_catchup_refuses_once_the_company_is_active(): void
    {
        $this->freezeAndCatchUp();
        [$code, $out] = $this->run_(['company' => 'likha'], 'company:activate');
        $this->assertSame(0, $code, $out);
        $this->src()->table('macro_output')->where('id', 5)->update(['waybill' => 'OLD']);
        DB::table('macro_output')->where('id', self::O + 5)->update(['waybill' => 'NEW ON THE TARGET']);

        [$code, $out] = $this->run_(['--phase' => 'catchup']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Refused: likha is active on this server; catchup runs only between the freeze and company:activate', $out);
        $this->assertSame('NEW ON THE TARGET', DB::table('macro_output')->where('id', self::O + 5)->value('waybill'));
    }

    public function test_B_history_on_the_live_target_waits_for_the_freeze_mark(): void
    {
        $code = Artisan::call('company:move', ['--from' => 'likha', '--confirm-live' => 'x', '--max-rows-per-second' => 100, '--phase' => 'history']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Refused: --phase=history on the live target runs after the freeze', Artisan::output());
        // a copy target is not live: history may run before the freeze (the rehearsal)
        $this->assertSame(0, $this->run_(['--phase' => 'history'])[0]);
    }

    public function test_C_a_write_on_the_source_after_the_freeze_mark_stops_catchup_and_activation(): void
    {
        $this->assertSame(0, $this->run_(['--freeze-mark' => true])[0]);
        $sentinel = json_decode((string) DB::table('app_settings')->where('key', Freeze::key(new Context('likha')))->value('value'), true);
        $this->assertSame('12', $sentinel['tables']['macro_output'][0]);
        $this->assertNotNull($sentinel['tables']['users'][1], 'users has updated_at and is small: its max is read');

        // a worker still running on the old site writes a row and touches a user
        $this->src()->table('macro_output')->insert(['id' => 13, 'PAGE' => 'Likha Shop', 'created_at' => now(), 'updated_at' => now()]);
        $this->src()->table('users')->where('id', 1)->update(['updated_at' => now()->addMinute()]);

        [$code, $out] = $this->run_(['--phase' => 'catchup']);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Stopped: the freeze of likha leaked, the source changed after the freeze mark: ', $out);
        $this->assertStringContainsString('macro_output: max id 12, now 13', $out);
        $this->assertStringContainsString('users: max updated_at', $out);
        $catchup = json_decode((string) DB::table('app_settings')->where('key', 'company_move.likha.catchup')->value('value'), true);
        $this->assertNull($catchup['finished_at'], 'this catchup does not count');

        // marked again after the writer is stopped: catchup, verify and activation go through
        $this->travel(1)->seconds();
        $this->freezeAndCatchUp();
        [$code, $out] = $this->run_(['company' => 'likha'], 'company:activate');
        $this->assertSame(0, $code, $out);
    }

    public function test_C_activation_reads_the_sentinel_again(): void
    {
        $this->freezeAndCatchUp();
        $this->src()->table('macro_output')->where('id', 12)->delete();
        $this->src()->table('macro_output')->insert(['id' => 14, 'PAGE' => 'Likha Shop', 'created_at' => now(), 'updated_at' => now()]);
        [$code, $out] = $this->run_(['company' => 'likha'], 'company:activate');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('likha was not activated: the freeze of likha leaked', $out);
        $this->assertStringContainsString('macro_output: max id 12, now 14', $out);
    }

    public function test_C_a_moved_gtid_set_is_a_leak_and_a_read_past_the_cap_is_no_evidence(): void
    {
        $before = ['gtid' => 'uuid:1-100', 'tables' => ['users' => ['5', '2026-12-14 10:00:00'], 'macro_output' => ['timeout', null]]];
        $this->assertSame([], Freeze::leaks($before, $before));
        $this->assertSame(['the source server wrote since the freeze mark (gtid_executed moved)'],
            Freeze::leaks($before, ['gtid' => 'uuid:1-101'] + $before));
        $this->assertSame([], Freeze::leaks($before, ['tables' => ['users' => ['5', '2026-12-14 10:00:00'], 'macro_output' => ['99', null]]] + $before));
    }

    public function test_D_values_cannot_run_into_the_next_column_and_equal_bit_changes_do_not_cancel(): void
    {
        Schema::connection('source')->create('hash_probe', function ($t) {
            $t->id();
            $t->string('a')->nullable();
            $t->string('b')->nullable();
        });
        $db = $this->src();
        $sum = fn () => Checksums::sums($db, 'hash_probe', 'id', 1, 2)[0] ?? '';

        $db->table('hash_probe')->insert(['id' => 1, 'a' => 'a|vb', 'b' => null]);
        $x = $sum();
        $db->table('hash_probe')->where('id', 1)->update(['a' => 'a', 'b' => 'b|N']);
        $this->assertNotSame($x, $sum(), 'a|vb + NULL is not a + b|N');

        // two rows of the same length with the same bits flipped: a linear row hash (CRC32) XORs to the same value
        $db->table('hash_probe')->where('id', 1)->update(['a' => 'aa', 'b' => 'x']);
        $db->table('hash_probe')->insert(['id' => 2, 'a' => 'ab', 'b' => 'x']);
        [, $xor] = explode(':', $sum());
        $db->table('hash_probe')->update(['a' => DB::raw("'c' || substr(a, 2)")]);
        [, $xor2] = explode(':', $sum());
        $this->assertNotSame($xor, $xor2);
        $this->assertStringContainsString('MD5(CONCAT(IF(`a` IS NULL, \'N\', CONCAT(LENGTH(CAST(`a` AS BINARY)), \':\', CAST(`a` AS BINARY)))',
            Checksums::sql(true, 'hash_probe', 'id', ['a', 'b'], 0));
        $this->assertStringContainsString('BIT_XOR(CAST(CONV(SUBSTR(h, 1, 16), 16, 10) AS UNSIGNED)) AS x, SUM(CAST(CONV(SUBSTR(h, 17, 16), 16, 10) AS UNSIGNED)) AS s',
            Checksums::sql(true, 'hash_probe', 'id', ['a', 'b'], 0));
    }

    public function test_E_a_3024_in_catchup_halves_the_window_down_to_one_block(): void
    {
        config(['company_move.checksum_block' => 2]);
        $this->assertSame(0, $this->run_(['--phase' => 'catchup'])[0]);
        $this->src()->table('macro_output')->where('id', 9)->update(['waybill' => 'JT9']);
        // the source answers 3024 to any checksum read over more than 4 ids (a slow disk in the freeze)
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) {
            if ($q->connectionName === 'source' && str_contains($q->sql, ' AS blk') && ($q->bindings[1] - $q->bindings[0]) > 3) {
                $pdo = new \PDOException('SQLSTATE[HY000]: General error: 3024 Query execution was interrupted, maximum statement execution time exceeded');
                $pdo->errorInfo = ['HY000', 3024, 'maximum statement execution time exceeded'];
                throw new QueryException('source', $q->sql, $q->bindings, $pdo);
            }
        });
        [$code, $out] = $this->run_(['--phase' => 'catchup']);
        $this->assertSame(0, $code, $out);
        $this->assertSame('JT9', DB::table('macro_output')->where('id', self::O + 9)->value('waybill'));

        // the walk itself: a 5,000 window halves in whole blocks to 1,000, not stopping at 5,000
        $sizes = [];
        Windows::walk('t', 'id', 1, 3000, 5000, function (int $a, int $b) use (&$sizes) {
            if ($b - $a + 1 > 1000) {
                $pdo = new \PDOException('maximum statement execution time exceeded');
                $pdo->errorInfo = ['HY000', 3024, 'x'];
                throw new QueryException('source', 'select', [], $pdo);
            }
            $sizes[] = $b - $a + 1;

            return null;
        }, null, 1000, 1000);
        $this->assertSame([1000, 1000, 1000], $sizes);
    }

    public function test_the_checksum_records_are_dropped_when_a_column_or_the_catalog_changes(): void
    {
        $ctx = new Context('likha');
        $fp = Checksums::fingerprint($ctx, 'macro_output');
        $this->assertSame($fp, Checksums::fingerprint($ctx, 'macro_output'));
        $this->assertNotSame('', Checksums::commit(), 'the git commit is part of it');
        Schema::table('macro_output', fn ($t) => $t->string('probe_col')->nullable());
        Checksums::load($ctx, 'catchup', 'macro_output'); // a table's start reads its columns again
        $this->assertNotSame($fp, Checksums::fingerprint($ctx, 'macro_output'));
    }
}
