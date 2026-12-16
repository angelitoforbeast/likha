<?php

namespace App\Console\Commands;

use App\Models\BotcakeChat;
use Illuminate\Console\Command;

/**
 * Binubura ang botcake_chats na mas luma sa 90 araw (isang beses kada araw, Manila) at ang chatbot_events na mas luma sa
 * 30 araw. Spec 401: kada oras via scheduler, sa background; ang chatbot_events ay hanggang --budget segundo lang kada
 * takbo (default chatbot.events_prune.budget_seconds), at ang susunod na takbo ang nagtutuloy. Hindi na ito tinatawag ng
 * chatblast:auto.
 */
class PruneBotcakeChats extends Command
{
    protected $signature   = 'botcake:prune-chats {--budget= : Seconds the chatbot_events clean-up may run (default chatbot.events_prune.budget_seconds)}';
    protected $description = 'Delete botcake_chats older than 90 days (once a day) and chatbot_events older than 30 days (within a time budget)';

    public function handle(): int
    {
        $deleted = BotcakeChat::pruneDaily();
        $this->info($deleted === null ? 'botcake_chats: nabura na ngayong araw.' : "botcake_chats: {$deleted} row(s) na mas luma sa 90 araw ang binura.");
        $budget = $this->option('budget');
        $events = \App\Services\Chatbot\ChatbotEvents::prune(is_numeric($budget) ? (int) $budget : null);
        $this->info("chatbot_events: {$events} row(s) na mas luma sa 30 araw ang binura.");

        return self::SUCCESS;
    }
}
