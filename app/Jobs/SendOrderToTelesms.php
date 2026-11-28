<?php

namespace App\Jobs;

use App\Jobs\Concerns\RestoresMissingDefaults;
use App\Services\OrderEncode\TelesmsOrders;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Spec 314: ang padala ng isang bagong order (macro_output row) sa TeleSMS, hiwalay sa paggawa ng order (hindi ito hinihintay).
 * Ang hindi pagdating (408/429/5xx/timeout) ay inuulit nang may pagitan hanggang $until (6 oras mula sa pagkagawa ng row).
 * Ang $until ay nasa payload mismo, kaya ang worker na nag-restart sa gitna ng backoff ay parehong oras pa rin ang binabasa:
 * lampas na = failed() = gave_up, hindi bagong 6 oras.
 */
class SendOrderToTelesms implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RestoresMissingDefaults;

    public int $timeout = 30;

    /**
     * $backstop (spec 319): ang job na ito ay ang backstop ng waiting na order: ipinapadala na ito kapag wala pang ibang nag-release
     * (TelesmsOrders::release), kung hindi ay walang ginagawa.
     */
    public function __construct(public int $rowId, public int $until, public bool $probe = false, public bool $backstop = false)
    {
        $this->onConnection('database')->onQueue((string) config('telesms.order_feed.queue', 'default'));
    }

    /** Segundo bago ang bawat ulit; ang huli (30 minuto) ay inuulit hanggang sa retryUntil. @return array<int, int> */
    public function backoff(): array
    {
        return [30, 60, 120, 300, 600, 900, 1800];
    }

    public function retryUntil(): \DateTimeInterface
    {
        return Carbon::createFromTimestamp($this->until);
    }

    public function handle(TelesmsOrders $orders): void
    {
        if ($this->backstop) {
            $orders->release($this->rowId); // ang padala mismo ay sariling job: ang ulit nito ay laging padala, hindi backstop

            return;
        }
        $r = $orders->send($this->rowId, $this->probe);
        if ($r['result'] !== 'retry') return;

        // release, hindi throw: ang pagkawala ng TeleSMS ay hindi error ng app (walang stack trace kada subok).
        $delays = $this->backoff();
        $this->release($delays[min(max(1, $this->attempts()) - 1, count($delays) - 1)]);
    }

    /** Lampas na sa $until (o hindi inaasahang error sa huling subok): gave_up, makikita at maipapadala ulit sa listahan. */
    public function failed(?Throwable $e = null): void
    {
        // Ang backstop ay walang padala: ang queued na order ay hawak ng sariling job nito, na siyang magbibigay ng gave_up.
        if ($this->backstop) return;
        app(TelesmsOrders::class)->gaveUp($this->rowId);
    }
}
