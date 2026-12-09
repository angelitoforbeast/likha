<?php

namespace Tests\Feature\Chatblast;

use App\Jobs\HandleGatewayEvent;
use App\Services\BotcakeChatGuard;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Spec 366: the chatbot tables up to the life columns, and the gateway event seam. */
trait ReplyLifeSetup
{
    protected const LIFE_MIGRATION = 'database/migrations/2026_12_09_366000_add_life_to_chatbot_replies.php';

    /** The chatbot tables as they are live; $life adds the spec 366 columns. */
    protected function migrateReplies(bool $life = true): void
    {
        Artisan::call('migrate', ['--path' => array_merge([
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_22_100000_widen_source_on_botcake_psids.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_inbox_indexes.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_28_100000_create_chatbot_ai_requests_table.php',
            'database/migrations/2026_10_29_100000_create_botcake_send_requests_table.php',
            'database/migrations/2026_10_30_098000_add_raw_to_chatbot_replies.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
            'database/migrations/2026_11_06_100000_add_chat_index_to_chatbot_replies.php',
            'database/migrations/2026_11_08_100000_create_chatbot_comment_events_table.php',
            'database/migrations/2026_11_09_100000_add_via_to_chatbot_replies.php',
            'database/migrations/2026_11_11_100000_add_real_send_to_chatbot_replies.php',
            'database/migrations/2026_11_13_100000_widen_via_on_chatbot_replies.php',
            'database/migrations/2026_11_17_100000_add_route_to_chatbot_replies.php',
        ], $life ? [self::LIFE_MIGRATION] : [])]);
    }

    protected function handleEvent(array $fields): void
    {
        (new HandleGatewayEvent($fields))->handle(app(PageSettings::class), app(BotcakeChatGuard::class));
    }

    protected function counted(string $what): int
    {
        return (int) Cache::get('gateway-events:' . now('Asia/Manila')->toDateString() . ':' . $what, 0);
    }

    protected function row(int $id): object
    {
        return DB::table('chatbot_replies')->where('id', $id)->first();
    }

    /** A gateway reply (accepted, waiting for its send_status). */
    protected function gatewayReply(string $ref, array $more = []): int
    {
        return DB::table('chatbot_replies')->insertGetId($more + ['page_id' => 1001, 'psid' => 7001, 'node_id' => 'n2', 'kind' => 'send', 'status' => 'sent',
            'http' => 202, 'sent_at' => now()->toDateTimeString(), 'via' => 'forbeast', 'client_ref' => $ref, 'content' => json_encode([['type' => 'text', 'text' => 'Hello po']])]);
    }

    /** A send_status as the controller passes it (HandleGatewayEvent::fields). */
    protected static function sendStatus(string $ref, array $send = []): array
    {
        return HandleGatewayEvent::fields(['kind' => 'event', 'event_id' => crc32($ref), 'type' => 'send_status', 'page_id' => '1001', 'psid' => '7001',
            'send' => $send + ['public_id' => 'snd_' . $ref, 'client_ref' => $ref, 'status' => 'sent', 'accepted_at' => now()->subSeconds(2)->toIso8601String(),
                'sent_at' => now()->toIso8601String(), 'message_count' => 1, 'sent_count' => 1, 'error_code' => null, 'error_subcode' => null, 'error' => null]]);
    }
}
