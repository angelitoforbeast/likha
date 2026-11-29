<?php

namespace App\Jobs;

use App\Services\Chatbot\MissedReplies;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Spec 325: one minute of a Missed replies send (MissedReplies::tick), on the chatbot queue with the runs it starts. Each
 * tick dispatches the next one; a tick that throws stops the job with the reason instead of leaving it "running".
 */
class RunMissedReplies implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 280; // under the chatbot workers' 300 s; a tick runs for MissedReplies::TICK_BUDGET seconds at most
    public int $tries = 1;

    public function __construct(public string $jobId)
    {
        $this->onConnection(config('queue.chatbot_connection'))->onQueue(RunChatbotFlow::QUEUE);
    }

    public function handle(MissedReplies $missed): void
    {
        $missed->tick($this->jobId);
    }

    public function failed(Throwable $e): void
    {
        MissedReplies::failed($this->jobId, $e);
    }
}
