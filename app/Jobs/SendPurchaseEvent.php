<?php

namespace App\Jobs;

use App\Jobs\Concerns\RestoresMissingDefaults;
use App\Services\OrderEncode\PurchaseEvents;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Spec 327: isang subok ng Purchase event ng isang order. Ang id lang ng order ang laman. Ang bawat hintay (ulit, pause, walang
 * puwesto) ay nasa row ng estado, at ang purchase-events:sweep ang gumagawa ng bagong job: walang release at walang naghihintay
 * sa worker. Ang $timeout ay mas mahaba sa 60 s na tawag at mas maikli sa retry_after (1900 s).
 */
class SendPurchaseEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RestoresMissingDefaults;

    public int $timeout = 90;
    /**
     * Ang job na naiwan ng napatay na worker ay pinapatakbo ulit ng queue, pero hindi ito tumatawag ulit: naka-save na ang
     * "sending" bago ang tawag, at ang queued lang ang tinatawagan (amendment 3).
     */
    public int $tries = 3;

    public function __construct(public int $rowId)
    {
        $this->onConnection('database')->onQueue((string) config('purchase_events.queue', 'default'));
    }

    public function handle(PurchaseEvents $events): void
    {
        $events->run($this->rowId);
    }
}
