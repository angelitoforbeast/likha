<?php

namespace Tests\Feature\CompanyMove;

use App\Support\Company;

/**
 * Spec 372 S-372.B and S-372.E with both servers working: recent (the last N days), history (the rest; resumable,
 * throttled, stoppable), resync (changes since a time), verify.
 */
class PhasesTest extends MoveTestCase
{
    private function likhaData(): void
    {
        $this->user($this->src(), 1, 'owner@likha.test');
        $this->page($this->src(), 'Likha Shop', 'botcake', 'page_id', '111');
        $this->src()->table('chatbot_flows')->insert(['id' => 1, 'name' => 'Main', 'graph' => '{}']);
        $this->src()->table('chatbot_sequences')->insert(['id' => 1, 'name' => 'Follow up']);
        foreach (range(1, 7) as $id) {
            $this->src()->table('macro_output')->insert(['id' => $id, 'PAGE' => 'Likha Shop', 'FULL NAME' => 'Buyer ' . $id,
                'created_at' => now()->subDays($id <= 3 ? 100 : 10)->toDateTimeString(), 'updated_at' => now()->subDays(5)->toDateTimeString()]);
        }
        $this->src()->table('macro_output_telesms')->insert([['macro_output_id' => 2, 'state' => 'sent'], ['macro_output_id' => 5, 'state' => 'sent']]);
        $this->src()->table('chatbot_sequence_subscriptions')->insert([
            ['id' => 1, 'sequence_id' => 1, 'page_id' => '111', 'psid' => 'p1', 'status' => 'done'],
            ['id' => 2, 'sequence_id' => 1, 'page_id' => '111', 'psid' => 'p2', 'status' => 'active'],
        ]);
        $this->src()->table('chatbot_waits')->insert([
            ['id' => 1, 'page_id' => '111', 'psid' => 'p1', 'flow_id' => 1, 'node_id' => 'n1', 'due_at' => now()->subDays(90), 'dispatched_at' => now()->subDays(90)],
            ['id' => 2, 'page_id' => '111', 'psid' => 'p2', 'flow_id' => 1, 'node_id' => 'n2', 'due_at' => now()->addHour(), 'dispatched_at' => null],
        ]);
        $this->src()->table('chatbot_customer_values')->insert([
            ['id' => 1, 'page_id' => '111', 'psid' => 'p1', 'key' => 'name', 'value' => 'Old', 'updated_at' => now()->subDays(200)],
            ['id' => 2, 'page_id' => '111', 'psid' => 'p2', 'key' => 'name', 'value' => 'Ana', 'updated_at' => now()->subDays(3)],
            ['id' => 3, 'page_id' => '111', 'psid' => 'p3', 'key' => 'name', 'value' => 'Before switch', 'updated_at' => now()->subDays(100)],
        ]);
    }

    private function ids(string $table, string $pk = 'id'): array
    {
        return $this->tgt()->table($table)->where($pk, '>', self::OFFSET)->orderBy($pk)->pluck($pk)->map(fn ($v) => (int) $v - self::OFFSET)->all();
    }

    public function test_recent_copies_the_last_days_and_what_open_conversations_need_then_history_the_rest(): void
    {
        $this->likhaData();
        $this->assertSame(0, $this->move(['--phase' => 'setup']));
        $this->assertSame(0, $this->move(['--phase' => 'recent', '--days' => 60]));

        $this->assertSame([4, 5, 6, 7], $this->ids('macro_output'));
        $this->assertSame([5], $this->ids('macro_output_telesms', 'macro_output_id'));
        $this->assertSame([2], $this->ids('chatbot_sequence_subscriptions'));
        $this->assertSame([2], $this->ids('chatbot_waits'));
        $this->assertSame([2], $this->ids('chatbot_customer_values'));
        $this->assertSame(self::OFFSET + 1, (int) $this->tgt()->table('chatbot_waits')->where('id', self::OFFSET + 2)->value('flow_id'));
        // the order ids are reserved before the first order lands: the target's next order is above them
        $this->assertSame(self::OFFSET + 7 + 100, (int) $this->tgt()->table('sqlite_sequence')->where('name', 'macro_output')->value('seq'));

        $this->assertSame(0, $this->move(['--phase' => 'history']));
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], $this->ids('macro_output'));
        $this->assertSame([2, 5], $this->ids('macro_output_telesms', 'macro_output_id'));
        $this->assertSame([1, 2], $this->ids('chatbot_sequence_subscriptions'));
        $this->assertSame([1, 2, 3], $this->ids('chatbot_customer_values'));

        $count = $this->tgt()->table('macro_output')->count() + $this->tgt()->table('chatbot_customer_values')->count();
        $this->assertSame(0, $this->move(['--phase' => 'history']));
        $this->assertSame($count, $this->tgt()->table('macro_output')->count() + $this->tgt()->table('chatbot_customer_values')->count());

        $out = $this->moveOutput(['--verify' => true]);
        $this->assertStringContainsString('Verify: every copied table matches.', $out);
        $this->assertMatchesRegularExpression('/macro_output\s+OK\s+expected 7, found 7, missing 0/', $out);
    }

    public function test_history_is_throttled_stops_on_request_and_resumes_after_the_last_batch(): void
    {
        $this->likhaData();
        $this->assertSame(0, $this->move(['--phase' => 'setup']));
        $stopAfter = 1;
        \App\Support\CompanyMove\Copier::$sleeper = function (float $s) use (&$stopAfter) {
            $this->slept[] = $s;
            if (--$stopAfter === 0) $this->tgt()->table('app_settings')->updateOrInsert(['key' => 'company_move.likha.stop'], ['value' => now()->format('Y-m-d H:i:s.u')]); // 372p: a stop is a time
        };

        $out = $this->moveOutput(['--phase' => 'history', '--target-is-copy' => true, '--max-rows-per-second' => 1, '--table' => ['macro_output']]);

        $this->assertStringContainsString('Stopped on request after the last committed batch', $out);
        $this->assertSame([1, 2, 3], $this->ids('macro_output')); // batch of 3, then the stop
        $this->assertGreaterThan(2.0, $this->slept[0]); // 3 rows at 1 row/s
        $progress = json_decode($this->targetValue('company_move.likha.macro_output'), true);
        $this->assertSame(3, $progress['last']);

        \App\Support\CompanyMove\Copier::$sleeper = fn () => null;
        $this->assertSame(0, $this->move(['--phase' => 'history', '--table' => ['macro_output']]));
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], $this->ids('macro_output'));
    }

    public function test_a_row_the_target_made_after_the_switch_wins_over_the_older_source_row(): void
    {
        $this->likhaData();
        $this->assertSame(0, $this->move(['--phase' => 'setup']));
        $this->assertSame(0, $this->move(['--phase' => 'recent']));
        // the switch: the bot on this server saves p3's name before history brings the old one
        $this->tgt()->table('chatbot_customer_values')->insert(['page_id' => '111', 'psid' => 'p3', 'key' => 'name', 'value' => 'After switch', 'updated_at' => now()]);

        $out = $this->moveOutput(['--phase' => 'history', '--target-is-copy' => true]);

        $this->assertMatchesRegularExpression('/chatbot_customer_values\s+inserted 1, skipped 0, kept 1/', $out);
        $this->assertSame(['After switch'], $this->tgt()->table('chatbot_customer_values')->where('psid', 'p3')->pluck('value')->all());
        $this->assertMatchesRegularExpression('/chatbot_customer_values\s+OK\s+expected 3, found 2, missing 0, extra 0, differ 0, kept 1/', $this->moveOutput(['--verify' => true]));
    }

    public function test_resync_brings_changes_and_deletes_but_keeps_what_the_target_changed_since(): void
    {
        $this->likhaData();
        foreach (['setup', 'recent', 'history'] as $phase) $this->assertSame(0, $this->move(['--phase' => $phase]));
        $since = now()->subMinute()->toDateTimeString();
        $this->src()->table('macro_output')->where('id', 2)->update(['FULL NAME' => 'Changed on source', 'updated_at' => now()]);
        $this->src()->table('macro_output')->where('id', 3)->delete();
        $this->src()->table('macro_output')->where('id', 4)->update(['FULL NAME' => 'Source edit', 'updated_at' => now()]);
        $this->tgt()->table('macro_output')->where('id', self::OFFSET + 4)->update(['FULL NAME' => 'Target edit', 'updated_at' => now()->addSecond()]);
        $this->src()->table('macro_output')->insert(['id' => 8, 'PAGE' => 'Likha Shop', 'created_at' => now(), 'updated_at' => now()]);

        $out = $this->moveOutput(['--phase' => 'resync', '--since' => $since, '--target-is-copy' => true, '--table' => ['macro_output']]);

        $this->assertMatchesRegularExpression('/macro_output\s+inserted 1, updated 1, deleted 1, conflicts 1/', $out);
        $this->assertSame('Changed on source', $this->tgt()->table('macro_output')->where('id', self::OFFSET + 2)->value('FULL NAME'));
        $this->assertSame('Target edit', $this->tgt()->table('macro_output')->where('id', self::OFFSET + 4)->value('FULL NAME'));
        $this->assertSame([1, 2, 4, 5, 6, 7, 8], $this->ids('macro_output'));
        $this->assertStringContainsString('resync needs --since', $this->moveOutput(['--phase' => 'resync', '--target-is-copy' => true]));
    }

    public function test_S_372_F_no_row_of_the_targets_own_company_is_changed(): void
    {
        $this->likhaData();
        $this->tgt()->table('macro_output')->insert(['id' => 2, 'PAGE' => 'Incep Shop', 'FULL NAME' => 'Incepxion buyer']);
        $before = json_encode($this->tgt()->table('macro_output')->where('id', '<', self::OFFSET)->get());
        foreach (['setup', 'recent', 'history'] as $phase) $this->assertSame(0, $this->move(['--phase' => $phase]));
        $this->assertSame(0, $this->move(['--phase' => 'resync', '--since' => now()->subDay()->toDateTimeString()]));

        $this->assertSame($before, json_encode($this->tgt()->table('macro_output')->where('id', '<', self::OFFSET)->get()));
        Company::flush();
        $this->assertSame('incepxion', Company::ofPage('Incep Shop'));
    }
}
