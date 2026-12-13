<?php

namespace App\Console\Commands;

use App\Services\OrderEncode\TelesmsOrders;
use Illuminate\Console\Command;

/**
 * Spec 320: ang order na skipped:invalid_phone noong insert pero valid na ang phone ngayon (napunan o naayos pagkatapos ng
 * insert) ay ibinabalik sa normal na padala, kapag bago pa ang order at naka-on ang page. Dry run maliban sa --apply. Mga
 * bilang lang ang inilalabas (walang pangalan, phone o ref), at walang ibang estado ang ginagalaw.
 */
class TelesmsOrdersRecheckSkipped extends Command
{
    use \App\Console\Concerns\RunsForCompany; // spec 368c: --company; (#14) re-checks that company's skipped orders only

    protected $signature = 'telesms:orders-recheck-skipped {--hours=24 : Only orders whose row was made within this many hours} {--apply : Re-queue them (without it, a dry run)}';
    protected $description = 'Re-queue skipped:invalid_phone TeleSMS order sends whose phone is valid now and whose order is still fresh (spec 320); dry run unless --apply';

    public function handle(TelesmsOrders $orders): int
    {
        $hours = (int) $this->option('hours');
        if ($hours < 1) {
            $this->error('--hours takes a whole number of hours, 1 or more.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        if ($apply && !TelesmsOrders::configured()) {
            $this->error('The TeleSMS URL or order feed key is not set: nothing re-queued.');

            return self::FAILURE;
        }

        $r = $orders->recheckSkipped($hours, $apply);
        if (!$apply) $this->line('Dry run (add --apply to re-queue).');
        $this->line('found ' . $r['found'] . ', valid now ' . $r['valid'] . ', re-queued ' . $r['requeued'] . ', still invalid ' . $r['invalid'] . ', not fresh or page off ' . $r['stale']);

        return self::SUCCESS;
    }
}
