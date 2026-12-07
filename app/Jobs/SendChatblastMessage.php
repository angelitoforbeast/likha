<?php

namespace App\Jobs;

use App\Models\BotcakeMessage;
use App\Services\ChatblastSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Isang mensahe ng /chatblast, sa queue na "chatblast" (o "chatblast-high" para sa Delivering), sa sariling worker (ang
 * default ay hawak ng Botcake sync).
 * Timeout 300 s: isang J&T track para sa delivering (hanggang 10 s), at tatlong hakbang, bawat isa hanggang 4 na subok na 15 s at backoff na hanggang 10 s bawat isa (Retry-After
 * hanggang 10 s sa chatblast), mga 270 s sa pinakamasama. Isang subok lang:
 * ang hindi natapos ay failed (bago ang send_flow) o unknown (pagkatawag nito), at ang pagpapadala ulit ay pinipindot ng
 * tao (hindi awtomatiko, dahil palabas ito); ang unknown ay hindi na ipinapadala ulit.
 * One exception (spec 359): when send_flow answers success:false with pages_utility_messaging, the same run calls
 * send_flow again at once, up to ChatblastSender::utilityTries() calls (default 3). It is safe because success:false is a
 * certain "not sent", so no message can be doubled; the refusal comes and goes per call. A refused call answers quickly;
 * only a call slowed by 429s takes its full time, so the extra calls rarely add to the 270 s above. A run that is still
 * killed after send_flow was called ends as unknown, as before. Every other failure is still sent again by a person.
 */
class SendChatblastMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 300; // isang J&T track (10 s) + ang tatlong hakbang (~270 s): kasya pa rin sa 300
    public int $tries = 1;

    public function __construct(public int $messageId)
    {
        // Sa Horizon (hindi database): ang Delivering ay sa sariling queue (chatblast-high, may sariling worker), kaya hindi
        // naghihintay sa In transit. Sa database ay "chatblast" pa rin ang lahat: doon lang nakikinig ang dating worker group.
        $connection = (string) config('queue.chatblast_connection');
        $high = $connection !== 'database' && BotcakeMessage::whereKey($messageId)->value('kind') === ChatblastSender::HIGH_KIND;
        $this->onConnection($connection)->onQueue($high ? ChatblastSender::HIGH_QUEUE : ChatblastSender::QUEUE);
    }

    public function handle(ChatblastSender $sender): void
    {
        $sender->process($this->messageId);
    }

    public function failed(?Throwable $e): void
    {
        app(ChatblastSender::class)->killed($this->messageId);
    }
}
