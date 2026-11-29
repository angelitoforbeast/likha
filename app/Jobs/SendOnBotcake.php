<?php

namespace App\Jobs;

use App\Jobs\Concerns\RestoresMissingDefaults;
use App\Models\ChatbotReply;
use App\Services\Chatbot\GatewayFailover;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Spec 324: one Botcake attempt of a gateway reply that finally failed (GatewayFailover::attempt). Queued on the chatbot
 * queue, so the gateway-event worker that read the send_status never waits on Botcake. One try per job: a retried job
 * sends nothing twice (the attempt is claimed and its row is checked), and the second attempt is its own delayed job.
 */
class SendOnBotcake implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RestoresMissingDefaults; // a payload older than the class keeps its defaults

    public int $tries = 1;

    /** @param array $failure GatewayFailover::failureOf of the gateway's failure ([] = read from the row) */
    public function __construct(public int $replyId, public int $attempt = 1, public array $failure = [])
    {
        $this->onConnection(config('queue.chatbot_connection'))->onQueue(RunChatbotFlow::QUEUE);
    }

    public function handle(): void
    {
        $reply = ChatbotReply::find($this->replyId);
        if ($reply === null) return;
        app(GatewayFailover::class)->attempt($reply, $this->attempt, $this->failure ?: null);
    }
}
