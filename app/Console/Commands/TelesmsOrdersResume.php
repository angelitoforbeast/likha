<?php

namespace App\Console\Commands;

use App\Services\OrderEncode\TelesmsOrders;
use Illuminate\Console\Command;

/**
 * Spec 314: ang bantay ng mga padala sa TeleSMS na naka-pause (tinanggihan ang key, 401/403). Ang naka-pause na lampas na
 * sa oras ng retry (6 oras mula sa pagkagawa ng row) ay gave_up; kapag lipas na ang pause, ang pinakaluma ay ipinapadala
 * bilang probe, at kapag tinanggap ay ipinapadala ang lahat ng iba. Walang ginagawa kapag walang naka-pause.
 */
class TelesmsOrdersResume extends Command
{
    // Spec 368c-5 (question 2): run once per active company (--company), each probing its own paused sends with its own key.
    use \App\Console\Concerns\RunsForCompany;

    protected $signature = 'telesms:orders-resume';
    protected $description = 'Probe TeleSMS when order sends are paused (401/403), resume them when the key works again, and give up paused sends past the retry window (spec 314)';

    public function handle(TelesmsOrders $orders): int
    {
        $r = $orders->probe();
        if ($r['probes'] > 0 || $r['gave_up'] > 0 || $r['released'] > 0) $this->info($r['probes'] . ' probe(s) sent, ' . $r['gave_up'] . ' paused send(s) gave up, ' . $r['released'] . ' waiting order(s) past the backstop sent.');

        return self::SUCCESS;
    }
}
