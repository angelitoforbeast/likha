<?php

namespace App\Jobs;

use App\Models\OrderEncode;
use App\Services\OrderEncode\EncodeScaling;
use App\Services\OrderEncode\Runner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Ang encode at check ng isang order ng chatbot (spec 130), sa sariling queue na `encode` (database, o Redis: EncodeScaling). Hindi
 * hinihintay ng flow. Shadow: order_encodes lang ang sinusulat; live: pati ang macro_output row. Ang pagkabigo ng GPT ay
 * itinatala sa mga hakbang gaya ng script (hindi inuulit nang walang hanggan); ang hindi inaasahang error ay 2 subok.
 */
class EncodeOrder implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'encode';

    public int $timeout = 600;
    public int $tries = 2;

    /** $live: ang order ng customer na naghihintay (live na order, Encode order step): sa express lane (encode-live). */
    public function __construct(public int $orderEncodeId, bool $live = false)
    {
        $this->onConnection(EncodeScaling::connection('database'))->onQueue((string) config('order_encode.queues.' . ($live ? 'encode_live' : 'encode'), self::QUEUE));
    }

    public function backoff(): int
    {
        return 60;
    }

    public function handle(Runner $runner): void
    {
        // Isang takbo kada order: ang job na naihatid nang dalawang beses ay walang ginagawa habang tumatakbo ang una (ang una ang
        // may sariling ulit at failed). Ang lock ay mas mahaba sa job at mas maikli sa retry_after, kaya ang job na bumalik
        // pagkatapos mapatay ang worker ay tumatakbo.
        Cache::lock('order-encode:job:' . $this->orderEncodeId, Runner::CUSTOMER_LOCK_SECONDS)->get(function () use ($runner) {
            $o = OrderEncode::find($this->orderEncodeId);
            if ($o) $runner->run($o);
        });
    }

    /** Pagkatapos ng huling subok: failed; ang live na order ay isinusulat sa sheet (Runner::fail). */
    public function failed(Throwable $e): void
    {
        $o = OrderEncode::find($this->orderEncodeId);
        if ($o && $o->status !== 'done') app(Runner::class)->fail($o, $e->getMessage());
    }
}
