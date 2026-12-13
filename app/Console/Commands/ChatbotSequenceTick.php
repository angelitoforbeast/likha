<?php

namespace App\Console\Commands;

use App\Console\CompanyOption;
use App\Services\Chatbot\ChatbotSequences;
use App\Support\Company;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Ang mga sequence ng chatbot (kada minuto, via scheduler): ibinabalik ang mga naka-pause dahil Off ang page na On na
 * ulit, saka isang job kada customer na due na sa queue na "chatbot".
 *
 * Spec 368c (#15): --company=<slug> runs the tick and its upkeep (resumePaused, settleInFlight) for that company's pages
 * only, as that company. Without it (the schedule) one tick serves every page of every company, as before: each step job
 * is queued as its page's company.
 */
class ChatbotSequenceTick extends Command
{
    protected $signature   = 'chatbot:sequence-tick {--company= : Only this company\'s pages (default: every page, as the schedule runs it)}';
    protected $description = 'Queue the due chatbot sequence steps, one job per subscribed customer';

    public function handle(ChatbotSequences $sequences): int
    {
        if (!Schema::hasTable('chatbot_sequence_subscriptions')) return self::SUCCESS;
        $co = CompanyOption::of($this);
        if ($co === false) return self::FAILURE;
        $queued = $co === null ? $sequences->tick() : Company::as($co, fn () => $sequences->tick($co));
        if ($queued) $this->info("chatbot sequences: {$queued} queued");

        return self::SUCCESS;
    }
}
