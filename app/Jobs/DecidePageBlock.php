<?php

namespace App\Jobs;

use App\Models\ChatbotReply;
use App\Services\Chatbot\GatewayFailover;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Spec 460: is the page really blocked? Queued GatewayFailover::DOUBT_SECONDS after Botcake refused the copy of a reply that
 * the gateway did not answer (GatewayFailover::decide), on the queue of the Botcake retry (SendOnBotcake). One per page and
 * window. Safe to run twice or late, so it is tried again after an error: a lost decision would leave a blocked page open.
 */
class DecidePageBlock implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $backoff = 5;

    /** @param int $replyId the gateway's row; $label: its failure, for the alert; $error: Botcake's refusal */
    public function __construct(public int $replyId, public string $label, public string $error)
    {
        $this->onConnection(config('queue.chatbot_connection'))->onQueue(RunChatbotFlow::QUEUE);
    }

    public function handle(): void
    {
        $reply = ChatbotReply::find($this->replyId);
        if ($reply !== null) {
            app(GatewayFailover::class)->decide($reply, $this->label, $this->error);
        }
    }
}
