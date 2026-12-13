<?php

namespace Tests\Feature\CompanyMove;

use App\Support\CompanyMove\Checksums;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Spec 372 (372j): window checksums make the frozen catchup and verify short. Each side's block checksum is compared
 * with the one recorded when the block was last made level (catchup) or found clean (verify); only changed blocks are
 * read row by row.
 */
class WindowChecksumsTest extends MoveTestCase
{
    private const O = self::OFFSET;

    /** @var array<int, string> row reads of macro_output (not the checksum reads) */
    private array $reads = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['company_move.checksum_block' => 2]);
        $this->user($this->src(), 1, 'one@likha.test');
        $this->user($this->src(), 2, 'two@likha.test');
        $this->page($this->src(), 'Likha Shop', 'botcake', 'page_id', '111', ['created_by' => 1]);
        foreach (range(1, 12) as $id) {
            $this->src()->table('macro_output')->insert(['id' => $id, 'PAGE' => 'Likha Shop', 'FULL NAME' => 'Buyer ' . $id,
                'created_at' => now()->subDays(10)->toDateTimeString(), 'updated_at' => now()->subDays(5)->toDateTimeString()]);
        }
        foreach (['setup', 'recent'] as $phase) $this->assertSame(0, $this->run_(['--phase' => $phase])[0]);
    }

    private function run_(array $args): array
    {
        $code = Artisan::call('company:move', ['--from' => 'likha', '--target-is-copy' => true] + $args);

        return [$code, str_replace("\r", '', Artisan::output())];
    }

    private function listen(): void
    {
        $this->reads = [];
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) {
            $sql = strtolower($q->sql);
            foreach (['macro_output'] as $t) {
                if (str_starts_with($sql, "select * from \"$t\" where")) $this->reads[] = $q->connectionName . ' ' . $t . ' ' . implode('..', $q->bindings);
            }
        });
    }

    private function line(string $out, string $table): string
    {
        $this->assertSame(1, preg_match('/^' . $table . '\s+(.*)$/m', $out, $m), $out);

        return $m[1];
    }

    public function test_checksum_equal_no_rows_are_read_by_catchup_or_verify(): void
    {
        // warm: the first catchup and verify read everything and record each block
        [$code, $out] = $this->run_(['--phase' => 'catchup']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('blocks_read 7, blocks_skipped 0', $this->line($out, 'macro_output'));
        $this->assertSame(0, $this->run_(['--verify' => true, '--table' => ['macro_output']])[0]);

        $this->listen();
        [$code, $out] = $this->run_(['--phase' => 'catchup']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('inserted 0, updated 0, deleted 0, kept 0', $this->line($out, 'macro_output'));
        $this->assertStringContainsString('blocks_read 0, blocks_skipped 7', $this->line($out, 'macro_output'));
        $this->assertMatchesRegularExpression('/seconds [0-9.]+/', $this->line($out, 'macro_output'));

        [$code, $out] = $this->run_(['--verify' => true, '--table' => ['macro_output']]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/OK\s+expected 12, found 12, missing 0, extra 0, differ 0, .*blocks read 0, skipped 7, seconds [0-9.]+/', $this->line($out, 'macro_output'));
        $this->assertSame([], $this->reads, 'no row of macro_output is read');

        // --full reads every block again
        [, $out] = $this->run_(['--verify' => true, '--full' => true, '--table' => ['macro_output']]);
        $this->assertStringContainsString('blocks read 7, skipped 0', $this->line($out, 'macro_output'));
    }

    public function test_one_changed_row_only_its_block_is_read_and_fixed(): void
    {
        $this->run_(['--phase' => 'catchup']);
        $this->run_(['--verify' => true, '--table' => ['macro_output']]);
        // a raw UPDATE on the source after the warm catchup (updated_at untouched)
        $this->src()->table('macro_output')->where('id', 9)->update(['waybill' => 'JT9']);

        $this->listen();
        $this->run_(['--freeze-mark' => true]);
        [$code, $out] = $this->run_(['--phase' => 'catchup']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('updated 1', $this->line($out, 'macro_output'));
        $this->assertStringContainsString('blocks_read 1, blocks_skipped 6', $this->line($out, 'macro_output'));
        $this->assertSame(['source macro_output 8..9', 'sqlite macro_output ' . (self::O + 8) . '..' . (self::O + 9)], $this->reads);
        $this->assertSame('JT9', DB::table('macro_output')->where('id', self::O + 9)->value('waybill'));

        // verify reads that block only (catchup changed its target side), and it is clean
        $this->reads = [];
        [$code, $out] = $this->run_(['--verify' => true, '--table' => ['macro_output']]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('blocks read 1, skipped 6', $this->line($out, 'macro_output'));
        $this->assertSame(['source macro_output 8..9', 'sqlite macro_output ' . (self::O + 8) . '..' . (self::O + 9)], $this->reads);
    }

    public function test_a_change_of_a_remapped_column_is_still_caught(): void
    {
        $this->run_(['--phase' => 'catchup']);
        $id = (int) $this->src()->table('page_settings')->where('page_name', 'Likha Shop')->value('id');
        $this->assertSame(self::O + 1, (int) DB::table('page_settings')->where('id', self::O + $id)->value('created_by'));
        // created_by is a user id: + offset on the target, so the two sides never hold the same value
        $this->src()->table('page_settings')->where('id', $id)->update(['created_by' => 2]);

        [$code, $out] = $this->run_(['--phase' => 'catchup']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('updated 1', $this->line($out, 'page_settings'));
        $this->assertSame(self::O + 2, (int) DB::table('page_settings')->where('id', self::O + $id)->value('created_by'));

        // a change on the target side of a remapped column is caught by verify the same way
        $this->run_(['--verify' => true, '--table' => ['page_settings']]);
        DB::table('page_settings')->where('id', self::O + $id)->update(['created_by' => self::O + 1]);
        [$code, $out] = $this->run_(['--verify' => true, '--table' => ['page_settings']]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('differ 1 (created_by)', $this->line($out, 'page_settings'));
    }

    public function test_null_and_empty_string_have_different_checksums(): void
    {
        $sum = fn () => Checksums::sums($this->src(), 'macro_output', 'id', 1, 12)[2];
        $before = $sum();
        $this->src()->table('macro_output')->where('id', 4)->update(['waybill' => '']);
        $empty = $sum();
        $this->src()->table('macro_output')->where('id', 4)->update(['waybill' => null]);
        $this->assertNotSame($before, $empty);
        $this->assertSame($before, $sum());
        // and a value moved from one column to the next is not the same row
        $this->src()->table('macro_output')->where('id', 4)->update(['waybill' => 'x', 'botcake_psid' => null]);
        $a = $sum();
        $this->src()->table('macro_output')->where('id', 4)->update(['waybill' => null, 'botcake_psid' => 'x']);
        $this->assertNotSame($a, $sum());

        // catchup reads the block of a NULL that became ''
        $this->run_(['--phase' => 'catchup']);
        $this->src()->table('macro_output')->where('id', 4)->update(['botcake_psid' => '']);
        [, $out] = $this->run_(['--phase' => 'catchup']);
        $this->assertStringContainsString('blocks_read 1, blocks_skipped 6', $this->line($out, 'macro_output'));
    }

    public function test_the_freeze_set_verifies_who_sees_what_and_the_company_rows(): void
    {
        $this->run_(['--phase' => 'catchup']);
        [$code, $out] = $this->run_(['--verify' => true, '--freeze-set' => true]);
        $this->assertSame(0, $code, $out);
        foreach (['users', 'page_settings', 'macro_output', 'macro_output_pages'] as $t) $this->assertMatchesRegularExpression('/^' . $t . '\s+OK/m', $out);
        $this->assertDoesNotMatchRegularExpression('/^chatbot_waits\s/m', $out);
        $this->assertStringContainsString("company rows: users 2, without likha's row 0", $out);
        $this->assertStringContainsString("company rows: page names 1, not likha's 0", $out);
        $this->assertStringContainsString('app_settings: still to write 0', $out);

        DB::table('app_settings')->where('key', \App\Support\Company::USER_PREFIX . (self::O + 2))->delete();
        [$code, $out] = $this->run_(['--verify' => true, '--freeze-set' => true]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString("company rows: users 2, without likha's row 1", $out);
    }
}
