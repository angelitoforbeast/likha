<?php

namespace Tests\Feature\CompanyMove;

use App\Support\CompanyMove\Context;
use App\Support\CompanyMove\Copier;
use App\Support\CompanyMove\StopRequested;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Spec 372p: the history phase made fast. The existence check is a primary-key range (not an IN list of every batch id),
 * each batch's read, prepare, insert and sleep are timed, and history runs as parallel workers, one process per table
 * (a lock per table, a stop flag that is a time).
 */
class HistorySpeedTest extends MoveTestCase
{
    private function data(int $replies = 7, int $events = 7): void
    {
        $this->user($this->src(), 1, 'owner@likha.test');
        $this->page($this->src(), 'Likha Shop', 'botcake', 'page_id', '111');
        $this->src()->table('chatbot_flows')->insert(['id' => 1, 'name' => 'Main', 'graph' => '{}']);
        foreach (range(1, $replies) as $id) {
            $this->src()->table('chatbot_replies')->insert(['id' => $id, 'page_id' => 111, 'psid' => 9000 + $id, 'flow_id' => 1, 'node_id' => 'n' . $id,
                'status' => 'sent', 'sent_at' => now()->subDays(100)->toDateTimeString()]);
        }
        foreach (range(1, $events) as $id) {
            $this->src()->table('chatbot_events')->insert(['id' => $id, 'page_id' => 111, 'psid' => 9000 + $id, 'flow_id' => 1, 'type' => 'reply',
                'created_at' => now()->subDays(100)->toDateTimeString()]);
        }
    }

    private function warm(): void
    {
        foreach (['setup', 'recent'] as $phase) {
            [$code, $out] = $this->run_(['--phase' => $phase]);
            $this->assertSame(0, $code, "$phase: $out");
        }
    }

    private function run_(array $args): array
    {
        $code = Artisan::call('company:move', ['--from' => 'likha', '--target-is-copy' => true] + $args);

        return [$code, str_replace("\r", '', Artisan::output())];
    }

    private function ids(string $table): array
    {
        return $this->tgt()->table($table)->where('id', '>', self::OFFSET)->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v - self::OFFSET)->all();
    }

    // ---- 1: the existence check is a primary-key range -------------------------------------------------------------------

    public function test_the_existence_check_on_the_target_is_a_range_with_at_most_two_bindings(): void
    {
        $this->data();
        $this->warm();
        $checks = [];
        DB::connection('sqlite')->listen(function ($q) use (&$checks) {
            if (preg_match('/^select "id" from "chatbot_replies" where "id" (between|in)/i', $q->sql)) $checks[] = $q;
        });

        [$code, $out] = $this->run_(['--phase' => 'history', '--table' => ['chatbot_replies']]);

        $this->assertSame(0, $code, $out);
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], $this->ids('chatbot_replies'));
        $this->assertCount(3, $checks, implode("\n", array_map(fn ($q) => $q->sql . ' ' . json_encode($q->bindings), $checks))); // 7 rows, batches of 3
        foreach ($checks as $q) {
            $this->assertLessThanOrEqual(2, count($q->bindings), $q->sql);
            $this->assertStringContainsString('between', strtolower($q->sql));
        }
        $this->assertSame([self::OFFSET + 1, self::OFFSET + 3], array_map('intval', $checks[0]->bindings));
    }

    public function test_a_resumed_run_with_moved_ids_already_inside_the_batch_span_inserts_only_the_missing_rows(): void
    {
        $this->data(9);
        $this->warm();
        $this->assertSame(0, $this->run_(['--phase' => 'history', '--table' => ['chatbot_replies']])[0]);
        // a run that resumes from before rows it already wrote (a reset range): 2, 5 and 8 are gone, the rest are there
        $this->tgt()->table('chatbot_replies')->whereIn('id', [self::OFFSET + 2, self::OFFSET + 5, self::OFFSET + 8])->delete();
        $key = 'company_move.likha.chatbot_replies';
        $p = json_decode($this->targetValue($key), true);
        $p['last'] = 0;
        $p['done'] = false;
        $this->setting($this->tgt(), $key, json_encode($p));

        [$code, $out] = $this->run_(['--phase' => 'history', '--table' => ['chatbot_replies']]);

        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/chatbot_replies\s+inserted 3, skipped 0, kept 0/', $out);
        $this->assertSame(range(1, 9), $this->ids('chatbot_replies'));
        $this->assertSame(9002, (int) $this->tgt()->table('chatbot_replies')->where('id', self::OFFSET + 2)->value('psid'));
    }

    public function test_a_recent_scan_table_with_gaps_in_its_ids_still_adds_only_the_missing_rows(): void
    {
        $this->data();
        $recent = now()->subDays(3)->toDateTimeString();
        $old = now()->subDays(200)->toDateTimeString();
        foreach ([1 => $recent, 5 => $old, 9 => $recent, 40 => $recent, 41 => $old] as $id => $at) {
            $this->src()->table('chatbot_customer_values')->insert(['id' => $id, 'page_id' => 111, 'psid' => 100 + $id, 'key' => 'name', 'value' => "v$id", 'updated_at' => $at]);
        }
        $this->warm();
        $this->assertSame([1, 9, 40], $this->ids('chatbot_customer_values'));

        // new recent rows between and above the copied ones, and an old one changed to recent
        foreach ([7 => $recent, 90 => $recent] as $id => $at) {
            $this->src()->table('chatbot_customer_values')->insert(['id' => $id, 'page_id' => 111, 'psid' => 100 + $id, 'key' => 'name', 'value' => "v$id", 'updated_at' => $at]);
        }
        $this->src()->table('chatbot_customer_values')->where('id', 41)->update(['updated_at' => $recent]);
        [$code, $out] = $this->run_(['--phase' => 'recent']);

        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/chatbot_customer_values\s+inserted 3,/', $out);
        $this->assertSame([1, 7, 9, 40, 41, 90], $this->ids('chatbot_customer_values'));
    }

    public function test_a_history_batch_of_2500_orders_sends_no_read_with_more_than_1000_ids(): void
    {
        $this->data(1, 1);
        config(['company_move.batch' => 2500]);
        $old = now()->subDays(100)->toDateTimeString();
        foreach (array_chunk(range(1, 2500), 250) as $chunk) {
            $this->src()->table('macro_output')->insert(array_map(fn ($id) => ['id' => $id, 'PAGE' => 'Likha Shop', 'FULL NAME' => 'Buyer ' . $id,
                'created_at' => $old, 'updated_at' => $old], $chunk));
        }
        $this->warm();
        $widest = [];
        foreach (['sqlite', 'source'] as $c) {
            DB::connection($c)->listen(function ($q) use (&$widest, $c) {
                if (preg_match('/^\s*insert/i', $q->sql)) return;
                if (count($q->bindings) > ($widest[$c][0] ?? 0)) $widest[$c] = [count($q->bindings), $q->sql];
            });
        }

        [$code, $out] = $this->run_(['--phase' => 'history', '--table' => ['macro_output']]);

        $this->assertSame(0, $code, $out);
        $this->assertSame(2500, $this->tgt()->table('macro_output')->where('id', '>', self::OFFSET)->count());
        $this->assertSame(2500, $this->tgt()->table('macro_output_pages')->where('macro_output_id', '>', self::OFFSET)->where('host_scope', 'likha')->count());
        foreach ($widest as $c => [$n, $sql]) $this->assertLessThanOrEqual(1000, $n, "$c: " . substr($sql, 0, 120));
    }

    // ---- 2: timing per batch -------------------------------------------------------------------------------------------

    public function test_each_batch_is_timed_verbose_per_batch_and_per_table_always_without_values(): void
    {
        $this->data();
        $this->warm();

        [$code, $out] = $this->run_(['--phase' => 'history', '--table' => ['chatbot_replies'], '--max-rows-per-second' => 1]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/chatbot_replies\s+inserted 7, skipped 0, kept 0, seconds [\d.]+, table_secs [\d.]+, read_s [\d.]+, prepare_s [\d.]+, insert_s [\d.]+, sleep_s [\d.]+/', $out);
        $this->assertStringNotContainsString('batch ', $out, 'per-batch lines only with -v');
        $this->assertMatchesRegularExpression('/sleep_s (6\.\d|7(\.0)?)\b/', $out); // 7 rows at 1 row/s, what the throttle asked for

        $this->tgt()->table('chatbot_events')->where('id', '>', self::OFFSET)->delete();
        [$code, $out] = $this->run_(['--phase' => 'history', '--table' => ['chatbot_events'], '-v' => true]);
        $this->assertSame(0, $code, $out);
        preg_match_all('/^\s+chatbot_events batch \d+: rows 3, written 3, read [\d.]+ s, prepare [\d.]+ s, insert [\d.]+ s, sleep [\d.]+ s$/m', $out, $m);
        $this->assertCount(2, $m[0], $out);
        $this->assertMatchesRegularExpression('/chatbot_events batch 3: rows 1, written 1,/', $out);
        foreach (['9001', '9007', 'select', 'insert into', 'reply'] as $value) $this->assertStringNotContainsString($value, strtolower(implode("\n", $m[0])));
    }

    // ---- 3: parallel history workers, one process per table ------------------------------------------------------------

    public function test_two_table_workers_on_different_tables_both_get_their_locks_and_the_same_table_twice_is_refused(): void
    {
        $a = new Context('likha');
        $b = new Context('likha');
        $c = new Context('likha');
        try {
            $this->assertTrue($a->lock(['chatbot_events']));
            $this->assertTrue($b->lock(['chatbot_replies']));
            $this->assertFalse($c->lock(['chatbot_replies']));
            $this->assertSame('company_move.likha.t.chatbot_replies', $c->busyLock);
            $this->assertFalse($c->lock([]), 'the company lock while a table lock is held');
            $this->assertContains($c->busyLock, ['company_move.likha.t.chatbot_events', 'company_move.likha.t.chatbot_replies']);
            $this->assertFalse($c->lock(['chatbot_waits', 'chatbot_events']));
        } finally {
            $a->unlock();
            $b->unlock();
            $c->unlock();
        }
        // everything released, the refused attempts too: the company lock is free again, and then refuses a worker
        $this->assertTrue($c->lock([]));
        try {
            $this->assertFalse($a->lock(['chatbot_waits']));
            $this->assertSame('company_move.likha', $a->busyLock);
        } finally {
            $c->unlock();
        }
        $this->assertTrue($a->lock(['chatbot_waits']));
        $a->unlock();
    }

    public function test_a_table_worker_runs_beside_another_and_every_other_run_is_refused_while_a_table_lock_is_held(): void
    {
        $this->data();
        $this->warm();
        $worker = new Context('likha');
        $this->assertTrue($worker->lock(['chatbot_events']));
        try {
            [$code, $out] = $this->run_(['--phase' => 'history', '--table' => ['chatbot_replies']]);
            $this->assertSame(0, $code, $out);
            $this->assertSame(range(1, 7), $this->ids('chatbot_replies'));

            [$code, $out] = $this->run_(['--phase' => 'history', '--table' => ['chatbot_events']]);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('Refused: another company:move run for likha is running (lock company_move.likha.t.chatbot_events on the target)', $out);

            foreach ([['--phase' => 'history'], ['--phase' => 'catchup'], ['--verify' => true], ['--phase' => 'resync', '--since' => '2026-01-01 00:00:00']] as $args) {
                [$code, $out] = $this->run_($args);
                $this->assertSame(1, $code, json_encode($args));
                $this->assertStringContainsString('Refused: another company:move run for likha is running (lock company_move.likha.t.chatbot_events on the target)', $out, json_encode($args));
            }
            $this->assertSame([], $this->ids('chatbot_events'));
        } finally {
            $worker->unlock();
        }
        $company = new Context('likha');
        $this->assertTrue($company->lock());
        try {
            [$code, $out] = $this->run_(['--phase' => 'history', '--table' => ['chatbot_events']]);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('(lock company_move.likha on the target)', $out);
        } finally {
            $company->unlock();
        }
    }

    public function test_stop_stops_both_workers_and_a_worker_started_after_it_is_not_stopped(): void
    {
        $this->data();
        $this->warm();
        $a = new Context('likha');
        $b = new Context('likha');
        $this->assertTrue($a->lock(['chatbot_events']));
        $this->assertTrue($b->lock(['chatbot_replies']));
        try {
            usleep(2000);
            [$code, $out] = $this->run_(['--stop' => true]);
            $this->assertSame(0, $code, $out);
            foreach ([[$a, 'chatbot_events'], [$b, 'chatbot_replies']] as [$ctx, $table]) {
                try {
                    (new Copier($ctx))->live(true)->copy($table);
                    $this->fail("$table: not stopped");
                } catch (StopRequested $e) {
                    $this->assertStringContainsString('Stopped on request', $e->getMessage());
                }
            }
        } finally {
            $a->unlock();
            $b->unlock();
        }
        $this->assertSame([], $this->ids('chatbot_events'));
        $this->assertSame([], $this->ids('chatbot_replies'));

        // started after the stop: runs to the end, and its start does not clear the stop for the runs before it
        usleep(2000);
        [$code, $out] = $this->run_(['--phase' => 'history', '--table' => ['chatbot_events']]);
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('Stopped on request', $out);
        $this->assertSame(range(1, 7), $this->ids('chatbot_events'));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/', (string) $this->targetValue('company_move.likha.stop'));
        $this->expectException(StopRequested::class);
        (new Copier($b))->live(true)->copy('chatbot_replies');
    }

    public function test_progress_and_verify_are_clean_after_two_interleaved_workers_finish(): void
    {
        $this->data(8, 10);
        $this->warm();
        $other = new Context('likha');
        $this->assertTrue($other->lock(['chatbot_replies']));
        $ran = 0;
        // worker B's batches run between worker A's batches (A pauses after each batch: the throttle)
        Copier::$sleeper = function () use ($other, &$ran) {
            if ($ran++ > 0) return;
            (new Copier($other))->live(true)->copy('chatbot_replies');
        };
        try {
            [$code, $out] = $this->run_(['--phase' => 'history', '--table' => ['chatbot_events'], '--max-rows-per-second' => 1]);
        } finally {
            $other->unlock();
            Copier::$sleeper = fn () => null;
        }
        $this->assertSame(0, $code, $out);
        $this->assertSame(range(1, 10), $this->ids('chatbot_events'));
        $this->assertSame(range(1, 8), $this->ids('chatbot_replies'));
        foreach (['chatbot_events' => 10, 'chatbot_replies' => 8] as $table => $rows) {
            $p = json_decode($this->targetValue("company_move.likha.$table"), true);
            $this->assertTrue($p['done'], $table);
            $this->assertSame($rows, $p["rows"], $table . json_encode($p));
            $this->assertSame($rows, $p['last'], $table);
        }

        [$code, $out] = $this->run_(['--phase' => 'history']);
        $this->assertSame(0, $code, $out);
        [$code, $out] = $this->run_(['--verify' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/chatbot_events\s+OK\s+expected 10, found 10, missing 0, extra 0, differ 0/', $out);
        $this->assertMatchesRegularExpression('/chatbot_replies\s+OK\s+expected 8, found 8, missing 0, extra 0, differ 0/', $out);
    }

    public function test_the_progress_row_of_a_first_touch_is_written_through_the_lock_wait_retry(): void
    {
        $this->data();
        $this->warm();
        $waits = 0;
        // the first write of chatbot_replies' progress row meets a lock wait twice (1205), then goes through
        DB::connection('sqlite')->beforeExecuting(function (string $sql, array $bindings) use (&$waits) {
            if ($waits < 2 && str_starts_with($sql, 'insert into "app_settings"') && ($bindings[0] ?? null) === 'company_move.likha.chatbot_replies') {
                $waits++;
                $e = new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
                $e->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
                throw new \Illuminate\Database\QueryException('sqlite', $sql, [], $e);
            }
        });

        [$code, $out] = $this->run_(['--phase' => 'history', '--table' => ['chatbot_replies']]);

        $this->assertSame(0, $code, $out);
        $this->assertSame(2, $waits);
        $this->assertSame([2.0, 4.0], array_map('floatval', $this->slept));
        $this->assertSame(range(1, 7), $this->ids('chatbot_replies'));
        $this->assertTrue(json_decode($this->targetValue('company_move.likha.chatbot_replies'), true)['done']);
    }

    // ---- review fixes (C1, C2, C3) -------------------------------------------------------------------------------------

    public function test_C1_a_batch_whose_session_lost_the_run_lock_mid_batch_does_not_commit(): void
    {
        $this->data();
        $this->warm();
        $ctx = new Context('likha');
        $this->assertTrue($ctx->lock(['chatbot_replies']));
        $name = $ctx->lockName('chatbot_replies');
        $locks = fn (?int $holder) => (function () use ($name, $holder) {
            if ($holder === null) unset(self::$localLocks[$name]);
            else self::$localLocks[$name] = $holder;
        })->bindTo(null, Context::class)();
        $stolen = false;
        // the batch's existence check (a read outside the transaction) runs on a new session; meanwhile another run holds the lock
        DB::connection('sqlite')->listen(function ($q) use (&$stolen, $locks) {
            if (!$stolen && preg_match('/^select "id" from "chatbot_replies" where "id" between/', $q->sql)) {
                $stolen = true;
                $locks(PHP_INT_MAX);
            }
        });
        try {
            (new Copier($ctx))->live(true)->copy('chatbot_replies');
            $this->fail('the batch went on without the lock');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Stopped: the run lock company_move.likha.t.chatbot_replies was lost', $e->getMessage());
        } finally {
            $locks(null);
            $ctx->unlock();
        }
        $this->assertTrue($stolen);
        $this->assertSame([], $this->ids('chatbot_replies'));
        $this->assertSame(0, json_decode($this->targetValue('company_move.likha.chatbot_replies'), true)['last']);

        // lost but free (only the session changed): taken again inside the transaction, and the batch commits
        $this->assertTrue($ctx->lock(['chatbot_replies']));
        $freed = false;
        DB::connection('sqlite')->listen(function ($q) use (&$freed, $locks) {
            if (!$freed && preg_match('/^select "id" from "chatbot_replies" where "id" between/', $q->sql)) {
                $freed = true;
                $locks(null);
            }
        });
        try {
            (new Copier($ctx))->live(true)->copy('chatbot_replies');
        } finally {
            $ctx->unlock();
        }
        $this->assertSame(range(1, 7), $this->ids('chatbot_replies'));
    }

    public function test_C2_a_stop_time_in_the_future_is_ignored_with_a_warning_and_a_later_stop_still_stops(): void
    {
        $this->data();
        $this->warm();
        $future = now()->addHour()->format('Y-m-d H:i:s.u');
        $this->setting($this->tgt(), 'company_move.likha.stop', $future);

        [$code, $out] = $this->run_(['--phase' => 'history', '--table' => ['chatbot_replies']]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("The stop time $future is in the future", $out);
        $this->assertStringNotContainsString('Stopped on request', $out);
        $this->assertSame(range(1, 7), $this->ids('chatbot_replies'));

        // a run that ignores it still obeys a --stop written after its start
        $ctx = new Context('likha');
        $this->assertSame($future, $ctx->ignoreFutureStop($future));
        $this->assertFalse($ctx->stopRequested($future));
        usleep(2000);
        $this->assertTrue($ctx->stopRequested(now()->format('Y-m-d H:i:s.u')));
        $this->assertNull((new Context('likha'))->ignoreFutureStop(now()->subMinute()->format('Y-m-d H:i:s.u')));
    }

    public function test_C3_seconds_is_this_runs_time_and_table_secs_the_tables_total(): void
    {
        $this->data();
        $this->warm();
        $this->assertSame(0, $this->run_(['--phase' => 'history', '--table' => ['chatbot_replies']])[0]);
        $this->tgt()->table('chatbot_replies')->where('id', self::OFFSET + 7)->delete();
        $key = 'company_move.likha.chatbot_replies';
        $p = json_decode($this->targetValue($key), true);
        $p = ['last' => 6, 'done' => false, 'secs' => 500.0] + $p;
        $this->setting($this->tgt(), $key, json_encode($p));

        [$code, $out] = $this->run_(['--phase' => 'history', '--table' => ['chatbot_replies']]);

        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/chatbot_replies\s+inserted 1, skipped 0, kept 0, seconds (\d+(\.\d+)?), table_secs 50\d(\.\d+)?,/', $out);
        preg_match('/chatbot_replies\s+inserted 1, skipped 0, kept 0, seconds ([\d.]+)/', $out, $m);
        $this->assertLessThan(100, (float) $m[1]);
    }
}
