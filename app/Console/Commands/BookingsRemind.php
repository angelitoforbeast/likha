<?php

namespace App\Console\Commands;

use App\Services\Bookings\Bookings;
use App\Services\Bookings\Reminders;
use App\Support\Company;
use Illuminate\Console\Command;

/**
 * Spec 412: send the due Messenger reminders of the bookings of every active Appointments company (Reminders). Scheduled
 * every minute (amendment 412-3), one run at a time. Spec 444: first the pending Messenger bookings whose hold has passed
 * are cancelled ("Not confirmed in time", at most Bookings::EXPIRE_BATCH a run; no message), so none of them is reminded.
 */
class BookingsRemind extends Command
{
    protected $signature = 'bookings:remind';

    protected $description = 'Expire unconfirmed pending bookings and send the due Messenger reminders of bookings';

    public function handle(Reminders $reminders, Bookings $bookings): int
    {
        $failed = Company::forEachActive(function (string $co) use ($reminders, $bookings) {
            $expired = $bookings->expirePending($co);
            if ($expired) $this->line($co . ': ' . $expired . ' pending booking' . ($expired === 1 ? '' : 's') . ' not confirmed in time');
            $r = $reminders->run($co);
            if ($r['sent'] || $r['failed'] || $r['skipped']) $this->line($co . ': ' . $r['sent'] . ' sent, ' . $r['failed'] . ' failed' . ($r['skipped'] ? ' (sends are switched off)' : ''));
        });

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }
}
