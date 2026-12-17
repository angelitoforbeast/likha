<?php

namespace App\Console\Commands;

use App\Services\Telesms\WaybillFeed;
use Illuminate\Console\Command;

/**
 * Spec 422: sends the company's new and changed J&T waybills (from_jnts) to its TeleSMS, up to 20 batches of 500 a run.
 * Nothing happens while the company's switch is off (the default) or it has no TeleSMS URL or key. Scheduled every 5
 * minutes without overlap, once per active company (--company), in its own process: no queue job, so the order feed's
 * queue is never shared.
 */
class TelesmsSendWaybills extends Command
{
    use \App\Console\Concerns\RunsForCompany;

    protected $signature = 'telesms:send-waybills';
    protected $description = 'Send the new and changed J&T waybills (from_jnts) to the company\'s TeleSMS when its switch is on (spec 422)';

    public function handle(WaybillFeed $feed): int
    {
        $r = $feed->run();
        if ($r['batches'] > 0 || !in_array($r['result'], ['off', 'not_configured', 'done'], true)) {
            $this->line(sprintf('%s: %d batch(es), %d row(s) sent, %d rejected%s', $r['result'], $r['batches'], $r['rows'], $r['rejected'],
                isset($r['reason']) ? ' - ' . $r['reason'] : ''));
        }

        // A refused or failed send is recorded on the page and tried again at the next run; it is not a failure of the run.
        return self::SUCCESS;
    }
}
