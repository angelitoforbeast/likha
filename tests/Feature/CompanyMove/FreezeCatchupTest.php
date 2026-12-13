<?php

namespace Tests\Feature\CompanyMove;

use App\Support\Company;
use App\Support\CompanyMove\Context;
use App\Support\CompanyMove\Copier;
use App\Support\CompanyMove\SharedChannels;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

/**
 * Spec 372, final review (fix first): the switch is a freeze plus a catchup (1), and the review's other items that a
 * SQLite run can show (2-4, 7-12, 15-17). MySQL-only behaviour (6, 13, 14) is in MysqlSessionTest.
 */
class FreezeCatchupTest extends MoveTestCase
{
    private const O = self::OFFSET;

    private function likhaData(): void
    {
        $this->user($this->src(), 1, 'owner@likha.test');
        $this->page($this->src(), 'Likha Shop', 'botcake', 'page_id', '111');
        $this->src()->table('chatbot_flows')->insert(['id' => 1, 'name' => 'Main', 'graph' => '{}']);
        foreach (range(1, 5) as $id) {
            $this->src()->table('macro_output')->insert(['id' => $id, 'PAGE' => 'Likha Shop', 'FULL NAME' => 'Buyer ' . $id,
                'created_at' => now()->subDays($id <= 2 ? 100 : 10)->toDateTimeString(), 'updated_at' => now()->subDays(5)->toDateTimeString()]);
        }
        $this->src()->table('chatbot_waits')->insert([
            ['id' => 1, 'page_id' => '111', 'psid' => 'p1', 'flow_id' => 1, 'node_id' => 'n1', 'due_at' => now()->addHour(), 'dispatched_at' => null],
            ['id' => 2, 'page_id' => '111', 'psid' => 'p2', 'flow_id' => 1, 'node_id' => 'n2', 'due_at' => now()->addHour(), 'dispatched_at' => null],
        ]);
    }

    private function run_(array $args, string $command = 'company:move'): array
    {
        $code = Artisan::call($command, $command === 'company:move' ? ['--from' => 'likha', '--target-is-copy' => true] + $args : $args);

        return [$code, str_replace("\r", '', Artisan::output())];
    }

    private function warm(): void
    {
        foreach (['setup', 'recent'] as $phase) {
            [$code, $out] = $this->run_(['--phase' => $phase]);
            $this->assertSame(0, $code, "$phase: $out");
        }
    }

    // ---- 1: freeze and catchup ---------------------------------------------------------------------------------------

    public function test_1a_catchup_brings_changes_made_after_the_copy_new_rows_and_deletes(): void
    {
        $this->likhaData();
        $this->warm();
        // on the source, after the warm copy: a waybill set by a raw UPDATE (updated_at not touched), a wait dispatched,
        // a wait deleted, a new order, a user renamed
        $this->src()->table('macro_output')->where('id', 4)->update(['waybill' => 'JT123']);
        $this->src()->table('chatbot_waits')->where('id', 1)->update(['dispatched_at' => now()]);
        $this->src()->table('chatbot_waits')->where('id', 2)->delete();
        $this->src()->table('macro_output')->insert(['id' => 6, 'PAGE' => 'Likha Shop', 'FULL NAME' => 'Late buyer', 'created_at' => now(), 'updated_at' => now()]);
        $this->src()->table('users')->where('id', 1)->update(['name' => 'Owner Renamed']);

        [$code, $out] = $this->run_(['--freeze-mark' => true]);
        $this->assertSame(0, $code, $out);
        [$code, $out] = $this->run_(['--phase' => 'catchup']);
        $this->assertSame(0, $code, $out);

        $t = $this->tgt();
        $this->assertSame('JT123', $t->table('macro_output')->where('id', self::O + 4)->value('waybill'));
        $this->assertNotNull($t->table('chatbot_waits')->where('id', self::O + 1)->value('dispatched_at'));
        $this->assertSame(0, $t->table('chatbot_waits')->where('id', self::O + 2)->count());
        $this->assertSame('Late buyer', $t->table('macro_output')->where('id', self::O + 6)->value('FULL NAME'));
        $this->assertSame('likha', $t->table('macro_output_pages')->where('macro_output_id', self::O + 6)->value('host_scope'));
        $this->assertSame('Owner Renamed', $t->table('users')->where('id', self::O + 1)->value('name'));
        // the old orders wait for history
        $this->assertSame(0, $t->table('macro_output')->whereIn('id', [self::O + 1, self::O + 2])->count());

        // 1b: verify of the setup and recent tables holds before history (the older orders are not "missing")
        [$code, $out] = $this->run_(['--verify' => true, '--table' => ['users', 'macro_output', 'chatbot_waits', 'macro_output_pages']]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/^macro_output\s+OK\s+expected 4, found 4, missing 0/m', $out);
    }

    public function test_1c_activate_waits_for_a_full_catchup_after_the_freeze_mark(): void
    {
        $this->likhaData();
        $this->warm();
        [$code, $out] = $this->run_(['company' => 'likha'], 'company:activate');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('the freeze is not marked', $out);

        // a catchup before the freeze does not count, nor one with --table
        [$code] = $this->run_(['--phase' => 'catchup']);
        $this->assertSame(0, $code);
        $this->travel(1)->seconds();
        $this->run_(['--freeze-mark' => true]);
        $this->travel(1)->seconds();
        [$code] = $this->run_(['--phase' => 'catchup', '--table' => ['users']]);
        $this->assertSame(0, $code);
        [$code, $out] = $this->run_(['company' => 'likha'], 'company:activate');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('no full company:move --phase=catchup has finished since the freeze mark', $out);

        [$code, $out] = $this->run_(['--phase' => 'catchup']);
        $this->assertSame(0, $code, $out);
        // 372k: and a clean --verify --freeze-set after that catchup
        [$code, $out] = $this->run_(['company' => 'likha'], 'company:activate');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('no clean company:move --from=likha --verify --freeze-set after the last catchup', $out);
        $this->assertSame(0, $this->run_(['--verify' => true, '--freeze-set' => true])[0]);
        [, $out] = $this->run_(['company' => 'likha'], 'company:activate');
        $this->assertStringNotContainsString('freeze', $out);
        $this->assertStringNotContainsString('catchup', $out);
    }

    public function test_1d_history_leaves_the_setup_tables_to_catchup(): void
    {
        $this->likhaData();
        $this->warm();
        [$code, $out] = $this->run_(['--phase' => 'history']);
        $this->assertSame(0, $code, $out);
        $this->assertDoesNotMatchRegularExpression('/^users\s/m', $out);
        $this->assertMatchesRegularExpression('/^macro_output\s+inserted 2/m', $out);
    }

    // ---- 2: br_credentials -------------------------------------------------------------------------------------------

    public function test_2_a_credential_never_attaches_to_an_agent_the_target_shares(): void
    {
        // owner, 2026-12-14: left out and counted (no longer a blocker); keep_moved still keeps it off the shared agent
        $this->likhaData();
        $shared = $this->src()->table('br_agents')->orderBy('id')->first();
        $this->assertNotNull($shared, 'the template has agents on both sides');
        $this->src()->table('br_credentials')->insert(['id' => 1, 'agent_id' => $shared->id, 'provider' => 'openai', 'secret_encrypted' => $this->sourceEncrypt('sk-1')]);

        [$code, $out] = $this->run_(['--plan' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('note: br_credentials: 1 left out (agent shared with incepxion)', $out);
        [$code, $out] = $this->run_(['--phase' => 'setup']);
        $this->assertSame(0, $code, $out);
        $this->assertSame(0, $this->tgt()->table('br_credentials')->where('id', '>', self::O)->count());
        $this->assertStringContainsString("\nbr_credentials: 1 left out (agent shared with incepxion)\n", str_replace("\r", '', $out));
    }

    // ---- 3: deadlocks ------------------------------------------------------------------------------------------------

    public function test_3_a_deadlock_inside_a_nested_transaction_is_backed_off_and_tried_again(): void
    {
        $tries = 0;
        $result = (new Copier(new Context('likha')))->retrying(function () use (&$tries) {
            if (++$tries < 3) throw new \Illuminate\Database\DeadlockException('Deadlock found when trying to get lock', 40001);

            return 'done';
        });
        $this->assertSame('done', $result);
        $this->assertEquals([2, 4], $this->slept);
    }

    // ---- 4 and 7: resync -----------------------------------------------------------------------------------------------

    public function test_4_7_resync_does_not_compare_tables_without_updated_at_and_reads_only_ids_of_the_rest(): void
    {
        $this->likhaData();
        $this->warm();
        $this->assertSame(0, $this->run_(['--phase' => 'history'])[0]);
        $this->src()->table('chatbot_waits')->where('id', 1)->update(['dispatched_at' => now()]);
        $sql = [];
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) use (&$sql) {
            if ($q->connectionName === $this->tgt()->getName() && str_contains($q->sql, '"botcake_chats"')) $sql[] = $q->sql;
        });

        [$code, $out] = $this->run_(['--phase' => 'resync', '--since' => now()->subHour()->toDateTimeString()]);
        $this->assertSame(0, $code, $out);
        $this->assertNull($this->tgt()->table('chatbot_waits')->where('id', self::O + 1)->value('dispatched_at'), 'not compared on a live target');
        $this->assertMatchesRegularExpression('/Not compared \(no updated_at; new rows and deletes only\): .*chatbot_waits/', $out);
        $this->assertNotSame([], $sql);
        foreach ($sql as $s) $this->assertStringNotContainsString('select * from "botcake_chats"', $s);
    }

    // ---- 8: settings ---------------------------------------------------------------------------------------------------

    public function test_8_another_company_s_keys_are_never_written_and_a_source_only_plain_key_needs_a_marking(): void
    {
        $this->likhaData();
        $this->setting($this->src(), 'company.acme.url', 'https://acme.test');
        $this->setting($this->src(), 'some_new_feature', 'on');

        [$code, $out] = $this->run_(['--plan' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('- app_settings some_new_feature is only in the source: mark it company or target in database/company_move/settings.php', $out);
        $this->assertStringContainsString("note: app_settings company.acme.url is acme's, not likha's: not written", $out);

        $this->src()->table('app_settings')->where('key', 'some_new_feature')->delete();
        $this->warm();
        $this->assertNull($this->targetValue('company.acme.url'));
    }

    // ---- 9: errors -----------------------------------------------------------------------------------------------------

    public function test_9_a_database_error_prints_and_logs_no_sql_values(): void
    {
        $this->likhaData();
        Log::spy();
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) {
            if ($q->connectionName === $this->tgt()->getName() && str_starts_with(strtolower($q->sql), 'insert into "users"')) {
                $pdo = new \PDOException('SQLSTATE[23000]: Integrity constraint violation: 19 boom');
                $pdo->errorInfo = ['23000', 19, 'boom'];
                throw new \Illuminate\Database\QueryException('sqlite', $q->sql, ['secret-binding@likha.test'], $pdo);
            }
        });
        [$code, $out] = $this->run_(['--phase' => 'setup']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('users: Illuminate\Database\QueryException: SQLSTATE 23000, driver code 19 (the query and its values are not shown)', $out);
        $this->assertStringNotContainsString('secret-binding', $out);
        Log::shouldHaveReceived('error')->withArgs(function ($msg, $ctx) {
            return $msg === 'COMPANY_MOVE_FAILED' && $ctx['table'] === 'users' && $ctx['sqlstate'] === '23000' && $ctx['driver_code'] === '19'
                && !isset($ctx['exception']) && !str_contains(json_encode($ctx), 'secret-binding');
        })->once();
    }

    // ---- 10: live target ---------------------------------------------------------------------------------------------

    public function test_10_history_and_catchup_on_the_live_target_need_a_rate_and_use_small_batches(): void
    {
        foreach (['history', 'catchup'] as $phase) {
            $code = Artisan::call('company:move', ['--from' => 'likha', '--confirm-live' => 'whatever', '--phase' => $phase]);
            $this->assertSame(1, $code);
            $this->assertStringContainsString("Refused: --phase=$phase on the live target needs --max-rows-per-second=N", Artisan::output());
        }
        config(['company_move.batch' => 5000]);
        $copier = new Copier(new Context('likha'));
        $this->assertSame(5000, $copier->batch());
        $copier->liveTarget = true;
        $this->assertSame(1000, $copier->batch());
    }

    // ---- 11: user company rows -----------------------------------------------------------------------------------------

    public function test_11_a_user_is_never_on_the_target_without_its_company_row(): void
    {
        $this->likhaData();
        $this->user($this->src(), 2, 'two@likha.test');
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) {
            if ($q->connectionName === $this->tgt()->getName() && str_contains($q->sql, 'insert into "app_settings"')
                && in_array(Company::USER_PREFIX . (self::O + 1), $q->bindings, true)) {
                throw new \RuntimeException('crash right after the first user company row, before the second');
            }
        });
        [$code] = $this->run_(['--phase' => 'setup']);
        $this->assertSame(1, $code);
        $users = $this->tgt()->table('users')->where('id', '>', self::O)->pluck('id')->map(fn ($v) => Company::USER_PREFIX . $v)->all();
        $rows = $this->tgt()->table('app_settings')->where('key', 'like', Company::USER_PREFIX . '%')->pluck('key')->all();
        $this->assertSame([], array_diff($users, $rows), 'every moved user has its company row');
    }

    // ---- 12: one run at a time -------------------------------------------------------------------------------------------

    public function test_12_a_second_run_for_the_same_company_is_refused(): void
    {
        $this->likhaData();
        $other = new Context('likha');
        $this->assertTrue($other->lock());
        try {
            [$code, $out] = $this->run_(['--phase' => 'setup']);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('Refused: another company:move run for likha is running', $out);
        } finally {
            $other->unlock();
        }
        $this->assertSame(0, $this->run_(['--phase' => 'setup'])[0]);
    }

    // ---- 15: --table -----------------------------------------------------------------------------------------------------

    public function test_15_a_child_table_alone_is_refused_until_its_parent_is_copied(): void
    {
        $this->likhaData();
        [$code, $out] = $this->run_(['--phase' => 'recent', '--table' => ['macro_output_telesms']]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Refused: --table without the tables it points at, which are not copied yet: macro_output_telesms needs macro_output', $out);
        [$code, $out] = $this->run_(['--phase' => 'recent', '--table' => ['macro_output', 'macro_output_telesms']]);
        $this->assertSame(0, $code, $out);
    }

    // ---- 16: verify after the switch -------------------------------------------------------------------------------------

    public function test_16_verify_does_not_count_rows_the_target_changed_after_the_freeze(): void
    {
        $this->likhaData();
        $this->warm();
        $this->run_(['--freeze-mark' => true]);
        $this->run_(['--phase' => 'catchup']);
        $this->travel(5)->minutes();
        $this->tgt()->table('macro_output')->where('id', self::O + 4)->update(['waybill' => 'JT-after', 'updated_at' => now()]);

        [$code, $out] = $this->run_(['--verify' => true, '--table' => ['macro_output']]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/^macro_output\s+OK .*differ 0, kept 0, changed on the target after the freeze 1/m', $out);
    }

    // ---- 5: the shared-channel scan ----------------------------------------------------------------------------------------

    public function test_5_the_scan_reads_the_target_capped_and_a_run_after_the_freeze_reuses_its_saved_scan(): void
    {
        $this->likhaData();
        $this->warm();
        $this->run_(['--freeze-mark' => true]);
        $this->assertSame(0, $this->run_(['--phase' => 'catchup'])[0]);
        $saved = $this->targetValue(SharedChannels::cacheKey(new Context('likha')));
        $this->assertNotNull($saved);

        // a resume after the freeze: no new scan (a change on the target side is not read again)
        SharedChannels::flush();
        $ctx = new Context('likha');
        $this->page($this->tgt(), 'Likha Shop', 'botcake', 'page_id', '999');
        $before = $ctx->targetCapped;
        SharedChannels::scan($ctx);
        $this->assertSame($before, $ctx->targetCapped, 'the saved scan is used');

        // with no saved scan: the scan runs, with the target capped
        SharedChannels::forget($ctx);
        SharedChannels::scan($ctx);
        $this->assertSame($before + 1, $ctx->targetCapped);
    }
}
