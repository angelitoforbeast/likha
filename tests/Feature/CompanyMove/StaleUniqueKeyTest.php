<?php

namespace Tests\Feature\CompanyMove;

use Illuminate\Support\Facades\Artisan;

/**
 * Spec 372v: the source is live. CustomerFields::clear (and forgetUnsent, CustomerReach, PageTransfers) delete a
 * chatbot_customer_values row and a later upsert inserts the same (page_id, psid, key) under a new id. The moved row of
 * the old id is stale: recent and catchup replace it instead of stopping on the unique key.
 */
class StaleUniqueKeyTest extends MoveTestCase
{
    private const O = self::OFFSET;

    private function likhaData(): void
    {
        $this->user($this->src(), 1, 'owner@likha.test');
        $this->page($this->src(), 'Likha Shop', 'botcake', 'page_id', '111');
        $this->src()->table('chatbot_customer_values')->insert([
            ['id' => 1, 'page_id' => '111', 'psid' => '501', 'key' => 'name', 'value' => 'Old', 'updated_at' => now()->subDays(3)],
            ['id' => 2, 'page_id' => '111', 'psid' => '502', 'key' => 'name', 'value' => 'Ana', 'updated_at' => now()->subDays(3)],
        ]);
    }

    private function run_(array $args): array
    {
        $code = Artisan::call('company:move', ['--from' => 'likha', '--target-is-copy' => true] + $args);

        return [$code, str_replace("\r", '', Artisan::output())];
    }

    private function phase(string $phase, array $more = []): string
    {
        [$code, $out] = $this->run_(['--phase' => $phase] + $more);
        $this->assertSame(0, $code, "$phase: $out");

        return $out;
    }

    /** CustomerFields::clear then an upsert: the same key, a new id. */
    private function reinsertOnSource(int $old, int $new, string $value): void
    {
        $row = (array) $this->src()->table('chatbot_customer_values')->where('id', $old)->first();
        $this->src()->table('chatbot_customer_values')->where('id', $old)->delete();
        $this->src()->table('chatbot_customer_values')->insert(['id' => $new, 'value' => $value, 'updated_at' => now()] + $row);
    }

    private function moved(): array
    {
        return $this->tgt()->table('chatbot_customer_values')->where('id', '>', self::O)->orderBy('id')->pluck('value', 'id')->all();
    }

    public function test_1_a_rerun_of_recent_replaces_the_stale_moved_row_of_a_re_inserted_key(): void
    {
        $this->likhaData();
        $this->phase('setup');
        $this->phase('recent', ['--table' => ['chatbot_customer_values']]);
        $this->assertSame([self::O + 1 => 'Old', self::O + 2 => 'Ana'], $this->moved());

        $this->reinsertOnSource(1, 3, 'New');
        $out = $this->phase('recent', ['--table' => ['chatbot_customer_values']]);

        $this->assertMatchesRegularExpression('/^chatbot_customer_values\s+inserted 1, skipped 0, kept 0, replaced 1, seconds /m', $out);
        $this->assertSame([self::O + 2 => 'Ana', self::O + 3 => 'New'], $this->moved());
        $this->assertSame(['New'], $this->tgt()->table('chatbot_customer_values')->where('psid', '501')->pluck('value')->all());
        // a third run changes nothing
        $out = $this->phase('recent', ['--table' => ['chatbot_customer_values']]);
        $this->assertMatchesRegularExpression('/^chatbot_customer_values\s+inserted 0, skipped 0, kept 0, replaced 0,/m', $out);
    }

    public function test_2_catchup_replaces_the_stale_moved_row_through_insert_live(): void
    {
        $this->likhaData();
        foreach (['setup', 'recent', 'history'] as $phase) $this->phase($phase);
        // history done: catchup copies the table's new rows first (copyRows, insertLive), then levels the rest
        $this->reinsertOnSource(1, 3, 'New');

        $out = $this->phase('catchup', ['--table' => ['chatbot_customer_values']]);

        $this->assertMatchesRegularExpression('/^chatbot_customer_values\s+inserted 1, updated 0, deleted 0, kept 0, replaced 1, seconds /m', $out);
        $this->assertSame([self::O + 2 => 'Ana', self::O + 3 => 'New'], $this->moved());
        $this->assertMatchesRegularExpression('/chatbot_customer_values\s+OK\s+expected 2, found 2, missing 0, extra 0, differ 0, kept 0/',
            $this->run_(['--verify' => true, '--table' => ['chatbot_customer_values']])[1]);
    }

    public function test_3_recent_keeps_a_row_the_target_made_itself_and_leaves_the_source_row_out(): void
    {
        $this->likhaData();
        $this->phase('setup');
        // the target's own row (outside the moved range) holds p2's key
        $this->tgt()->table('chatbot_customer_values')->insert(['id' => 5, 'page_id' => '111', 'psid' => '502', 'key' => 'name', 'value' => 'Target made', 'updated_at' => now()]);

        $out = $this->phase('recent', ['--table' => ['chatbot_customer_values']]);

        $this->assertMatchesRegularExpression('/^chatbot_customer_values\s+inserted 1, skipped 0, kept 1, replaced 0, seconds /m', $out);
        $this->assertSame([self::O + 1 => 'Old'], $this->moved());
        $this->assertSame(['Target made'], $this->tgt()->table('chatbot_customer_values')->where('psid', '502')->pluck('value')->all());
    }

    public function test_4_a_moved_holder_whose_source_row_still_exists_is_refused(): void
    {
        $this->likhaData();
        $this->phase('setup');
        $this->phase('recent', ['--table' => ['chatbot_customer_values']]);
        // the source's row 1 now holds another key, and a new row 3 holds row 1's old key: the moved row 1 still has it
        $this->src()->table('chatbot_customer_values')->where('id', 1)->update(['key' => 'nickname', 'updated_at' => now()]);
        $this->src()->table('chatbot_customer_values')->insert(['id' => 3, 'page_id' => '111', 'psid' => '501', 'key' => 'name', 'value' => 'New', 'updated_at' => now()]);

        [$code, $out] = $this->run_(['--phase' => 'recent', '--table' => ['chatbot_customer_values']]);

        $this->assertNotSame(0, $code, $out);
        $this->assertStringContainsString('Stopped: chatbot_customer_values: 1 moved rows hold a unique key of rows being copied while their source rows still exist (first: moved id '
            . (self::O + 1) . ', source id 1)', $out);
        $this->assertSame([self::O + 1 => 'Old', self::O + 2 => 'Ana'], $this->moved());
    }
}
