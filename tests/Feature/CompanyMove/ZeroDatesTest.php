<?php

namespace Tests\Feature\CompanyMove;

use App\Support\CompanyMove\ZeroDates;
use Illuminate\Support\Facades\Artisan;

/**
 * Spec 372q: zero dates ('0000-00-00 00:00:00') move exactly (the owner's rule: data moves as it is, never NULL): the copy
 * keeps them, verify is clean on them, catchup finds them level and writes nothing, and --zero-dates counts them per
 * column before the move. The MySQL session part (sql_mode without NO_ZERO_DATE) is in MysqlSessionTest.
 */
class ZeroDatesTest extends MoveTestCase
{
    private const ZERO = '0000-00-00 00:00:00';

    private function data(): void
    {
        $this->user($this->src(), 1, 'owner@likha.test', ['email_verified_at' => self::ZERO]);
        $this->page($this->src(), 'Likha Shop', 'botcake', 'page_id', '111');
        // a history host table (the rehearsal's failure: 493 of 5,231 rows with a zero updated_at)
        $this->src()->table('ad_campaign_creatives')->insert([
            ['id' => 1, 'campaign_id' => 'c1', 'page_name' => 'Likha Shop', 'created_at' => '2025-07-01 10:00:00', 'updated_at' => '2025-07-02 10:00:00'],
            ['id' => 2, 'campaign_id' => 'c2', 'page_name' => 'Likha Shop', 'created_at' => self::ZERO, 'updated_at' => self::ZERO],
            ['id' => 3, 'campaign_id' => 'c3', 'page_name' => 'Likha Shop', 'created_at' => '2025-07-03 10:00:00', 'updated_at' => self::ZERO],
        ]);
        // a recent order (catchup compares it) whose updated_at is zero
        foreach (range(1, 4) as $id) {
            $this->src()->table('macro_output')->insert(['id' => $id, 'PAGE' => 'Likha Shop', 'FULL NAME' => 'Buyer ' . $id,
                'created_at' => now()->subDays(10)->toDateTimeString(), 'updated_at' => $id === 2 ? self::ZERO : now()->subDays(5)->toDateTimeString()]);
        }
    }

    private function run_(array $args): array
    {
        $code = Artisan::call('company:move', ['--from' => 'likha', '--target-is-copy' => true] + $args);

        return [$code, str_replace("\r", '', Artisan::output())];
    }

    private function ok(array $args): string
    {
        [$code, $out] = $this->run_($args);
        $this->assertSame(0, $code, json_encode($args) . "\n" . $out);

        return $out;
    }

    public function test_zero_dates_copy_exactly_verify_clean_and_catchup_does_not_loop_on_them(): void
    {
        $this->data();
        $this->ok(['--phase' => 'setup']);
        $this->ok(['--phase' => 'recent']);
        $this->assertSame(self::ZERO, $this->tgt()->table('macro_output')->where('id', self::OFFSET + 2)->value('updated_at'));

        // a warm catchup finds the zero row level: nothing updated
        $out = $this->ok(['--phase' => 'catchup']);
        $this->assertMatchesRegularExpression('/macro_output\s+inserted 0, updated 0, deleted 0/', $out);

        $this->freezeAndCatchUp();
        foreach ([1, 2] as $round) {
            $out = $this->ok(['--phase' => 'catchup']);
            $this->assertMatchesRegularExpression('/macro_output\s+inserted 0, updated 0, deleted 0/', $out, "catchup $round");
        }

        $this->ok(['--phase' => 'history', '--table' => ['ad_campaign_creatives']]);
        $rows = $this->tgt()->table('ad_campaign_creatives')->where('id', '>', self::OFFSET)->orderBy('id')->get(['id', 'created_at', 'updated_at']);
        $this->assertSame([
            [self::OFFSET + 1, '2025-07-01 10:00:00', '2025-07-02 10:00:00'],
            [self::OFFSET + 2, self::ZERO, self::ZERO],
            [self::OFFSET + 3, '2025-07-03 10:00:00', self::ZERO],
        ], $rows->map(fn ($r) => [(int) $r->id, $r->created_at, $r->updated_at])->all());

        $out = $this->ok(['--verify' => true, '--table' => ['ad_campaign_creatives', 'macro_output']]);
        $this->assertMatchesRegularExpression('/ad_campaign_creatives\s+OK\s+expected 3, found 3, missing 0, extra 0, differ 0, kept 0(?!, changed)/', $out);
        $this->assertMatchesRegularExpression('/macro_output\s+OK\s+expected 4, found 4, missing 0, extra 0, differ 0, kept 0(?!, changed)/', $out);
        // a second verify reads the recorded blocks again as clean
        $out = $this->ok(['--verify' => true, '--table' => ['ad_campaign_creatives', 'macro_output'], '--full' => true]);
        $this->assertStringContainsString('Verify: every copied table matches.', $out);
    }

    public function test_zero_dates_check_counts_per_column_read_only_and_reports_a_count_past_the_cap(): void
    {
        $this->data();
        $before = $this->tgt()->table('app_settings')->count();

        [$code, $out] = $this->run_(['--zero-dates' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('ad_campaign_creatives.created_at: 1 zero date(s) (copied as they are)', $out);
        $this->assertStringContainsString('ad_campaign_creatives.updated_at: 2 zero date(s) (copied as they are)', $out);
        $this->assertStringContainsString('macro_output.updated_at: 1 zero date(s)', $out); // history covers the recent tables below their recent start
        $this->assertStringContainsString('users.email_verified_at: 1 zero date(s)', $out); // every moved table, setup ones too
        $this->assertSame($before, $this->tgt()->table('app_settings')->count(), 'writes nothing');

        // a table above the row estimate limit is not scanned
        ZeroDates::$large = 2;
        try {
            [$code, $out] = $this->run_(['--zero-dates' => true, '--table' => ['ad_campaign_creatives', 'users']]);
        } finally {
            ZeroDates::$large = 2000000;
        }
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('ad_campaign_creatives.updated_at: not counted (large: about 3 rows)', $out);
        $this->assertStringContainsString('users.email_verified_at: 1 zero date(s)', $out);
        // a count that runs past the source read cap (3024) is skipped and said
        ZeroDates::$counter = function ($db, string $table, string $col) {
            if ($table === 'ad_campaign_creatives' && $col === 'updated_at') {
                $e = new \PDOException('SQLSTATE[HY000]: General error: 3024 Query execution was interrupted, maximum statement execution time exceeded');
                $e->errorInfo = ['HY000', 3024, 'maximum statement execution time exceeded'];
                throw new \Illuminate\Database\QueryException('source', 'select count(*)', [], $e);
            }

            return 0;
        };
        try {
            [$code, $out] = $this->run_(['--zero-dates' => true, '--table' => ['ad_campaign_creatives']]);
        } finally {
            ZeroDates::$counter = null;
        }
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('ad_campaign_creatives.updated_at: not counted (the count ran past the source read cap', $out);
        $this->assertStringContainsString('Zero dates: 0 in 0 column(s); 1 date column(s) checked, 1 not counted.', $out);
    }
}
