<?php

namespace App\Jobs;

use App\Services\Meta\MetaInbound;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Spec 454: one entry of a signed Meta webhook delivery (MetaWebhookController), handled on the reply path's queue
 * (chatbot-high, as HandleGatewayEvent). MetaInbound turns it into the site's flat gateway events and runs each through
 * HandleGatewayEvent in the order Meta sent them.
 */
class ProcessMetaWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @param array<mixed> $payload {object: page, entry: [one entry]} */
    public function __construct(public array $payload)
    {
        $this->onConnection(config('queue.chatbot_connection'))->onQueue(RunChatbotFlow::HIGH_QUEUE);
    }

    public function backoff(): array
    {
        return [5, 30];
    }

    public function handle(MetaInbound $inbound): void
    {
        $inbound->handle($this->payload);
    }
}
