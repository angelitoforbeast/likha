<?php

namespace Tests\Feature\Chatblast;

use App\Models\ChatbotReply;
use App\Services\Chatbot\BotcakeOutbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/** Spec 366 S-366.A: the reply row carries its whole life (the seven columns). */
class ReplyLifeColumnsTest extends ChatblastTestCase
{
    use ReplyLifeSetup;

    private const LIFE = ['sender', 'message_ids', 'echoed_at', 'delivered_at', 'seen_at', 'clicked_at', 'error_code'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-09 20:00:00');
        Queue::fake();
    }

    private function migration(): object
    {
        return require base_path(self::LIFE_MIGRATION);
    }

    public function test_S_366_A1_old_rows_read_sender_bot_and_null_new_columns_with_values_unchanged(): void
    {
        $this->migrateReplies(false);
        $old = [
            ['page_id' => 1001, 'psid' => 7001, 'kind' => 'send', 'content' => '[{"type":"text","text":"Salamat po"}]', 'status' => 'sent', 'sent_at' => '2026-12-01 10:00:00', 'via' => 'botcake'],
            ['page_id' => 1002, 'psid' => 7002, 'kind' => 'sheet', 'content' => '{"sheet":"s"}', 'status' => 'failed', 'error' => 'x', 'sent_at' => '2026-12-02 10:00:00', 'via' => null],
        ];
        foreach ($old as $r) DB::table('chatbot_replies')->insert($r);
        $before = DB::table('chatbot_replies')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->migration()->up();

        $after = DB::table('chatbot_replies')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertCount(2, $after);
        foreach ($after as $i => $r) {
            $this->assertSame('bot', $r['sender']);
            foreach (['message_ids', 'echoed_at', 'delivered_at', 'seen_at', 'clicked_at', 'error_code'] as $c) $this->assertNull($r[$c], $c);
            $this->assertSame($before[$i], array_diff_key($r, array_flip(self::LIFE)), 'old values unchanged');
        }
    }

    public function test_S_366_A2_running_again_or_after_a_half_applied_run_adds_no_duplicate_and_does_not_fail(): void
    {
        $this->migrateReplies(false);
        Schema::table('chatbot_replies', fn ($t) => $t->string('sender', 20)->default('bot'));
        Schema::table('chatbot_replies', fn ($t) => $t->timestamp('echoed_at')->nullable());

        $this->migration()->up();
        $this->migration()->up();

        $columns = Schema::getColumnListing('chatbot_replies');
        foreach (self::LIFE as $c) $this->assertSame(1, count(array_keys($columns, $c)), $c);
    }

    public function test_S_366_A3_mysql_adds_the_columns_instantly_with_no_index_and_no_update(): void
    {
        $sql = $this->migration()->mysqlStatement('chatbot_replies', self::LIFE);

        $this->assertStringStartsWith('ALTER TABLE `chatbot_replies` ADD COLUMN `sender` VARCHAR(20) NOT NULL DEFAULT \'bot\'', $sql);
        $this->assertStringEndsWith(', ALGORITHM=INSTANT', $sql);
        $this->assertSame(7, substr_count($sql, 'ADD COLUMN'));
        $this->assertStringNotContainsStringIgnoringCase('INDEX', $sql);
        $this->assertStringNotContainsStringIgnoringCase('UPDATE', $sql);
        $this->assertStringNotContainsStringIgnoringCase('AFTER', $sql);
        // Only the missing ones (a half-applied run).
        $this->assertSame(2, substr_count($this->migration()->mysqlStatement('chatbot_replies', ['seen_at', 'error_code']), 'ADD COLUMN'));
        $source = file_get_contents(base_path(self::LIFE_MIGRATION));
        $this->assertStringNotContainsString('->index(', $source);
        $this->assertStringNotContainsString('->update(', $source);
    }

    public function test_S_366_A4_before_the_migration_sends_and_echoes_work_and_nothing_is_written_to_missing_columns(): void
    {
        $this->migrateReplies(false);
        $this->page('Page Uno', '1001');
        $this->assertFalse(ChatbotReply::hasLife());
        $id = $this->gatewayReply('likha-a4');

        $this->handleEvent(self::sendStatus('likha-a4', ['status' => 'failed', 'sent_count' => 0, 'error_code' => 551, 'error' => 'not available', 'message_ids' => ['m_a4']]));
        $this->handleEvent(\App\Jobs\HandleGatewayEvent::fields(['kind' => 'event', 'event_id' => 5, 'type' => 'message', 'page_id' => '1001', 'psid' => '7001',
            'mid' => 'm_a4', 'timestamp' => now()->getTimestampMs(), 'text' => 'Hello po', 'attachments' => [], 'is_echo' => true, 'app_id' => '1115162827653315']));
        BotcakeOutbox::record(1001, 7001, null, null, 'n1', 'send', [['type' => 'text', 'text' => 'Hi']], 'failed', 'Botcake: (#551) not available', 400, null, null, 'botcake');

        $this->assertSame('failed', $this->row($id)->confirmed_status);
        $this->assertSame(1, DB::table('chatbot_events')->where('type', 'echo')->count(), 'the echo is stored the old way');
        $this->assertSame(2, DB::table('chatbot_replies')->count());
    }

    public function test_S_366_A5_every_send_of_our_app_stores_sender_bot_and_message_ids_are_strings(): void
    {
        $this->migrateReplies();
        $this->page('Page Uno', '1001');
        $content = [['type' => 'text', 'text' => 'Hi']];
        // gateway (both addresses), Botcake, the pool and failover (Botcake via), a sequence step and a sheet row: all through recordRow.
        BotcakeOutbox::record(1001, 7001, 1, 1, 'n1', 'send', $content, 'sent', null, 202, null, null, 'forbeast', 'likha-a5-1', 'forbeast');
        BotcakeOutbox::record(1001, 7001, 1, 1, 'n1', 'send', $content, 'sent', null, 202, null, null, 'incepxionbot', 'likha-a5-2');
        BotcakeOutbox::record(1001, 7001, 1, 1, 'n1', 'send', $content, 'sent', null, 200, null, null, 'botcake');
        BotcakeOutbox::record(1001, 7001, null, 1, 'n1', 'sheet', ['sheet' => 's'], 'sent');
        $manual = ChatbotReply::create(['page_id' => 1001, 'psid' => 7001, 'kind' => 'manual', 'content' => $content, 'status' => 'sent', 'sent_at' => now()]);

        $this->assertSame(['bot'], DB::table('chatbot_replies')->distinct()->pluck('sender')->all());
        $this->assertSame(5, DB::table('chatbot_replies')->count());
        $this->assertSame('bot', $manual->fresh()->sender);

        $id = DB::table('chatbot_replies')->where('client_ref', 'likha-a5-1')->value('id');
        $this->handleEvent(self::sendStatus('likha-a5-1', ['message_ids' => ['m_1', 'm_2']]));
        $this->assertSame('["m_1","m_2"]', str_replace(' ', '', (string) $this->row($id)->message_ids));
        $this->assertSame(['m_1', 'm_2'], ChatbotReply::find($id)->message_ids);
    }
}
