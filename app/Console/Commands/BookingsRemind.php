<?php

namespace App\Console\Commands;

use App\Services\Bookings\Reminders;
use App\Support\Company;
use Illuminate\Console\Command;

/**
 * Spec 412: send the due Messenger reminders of the bookings of every active Appointments company (Reminders). Scheduled
 * every minute (amendment 412-3), one run at a time.
 */
class BookingsRemind extends Command
{
    protected $signature = 'bookings:remind';

    protected $description = 'Send the due Messenger reminders of bookings';

    public function handle(Reminders $reminders): int
    {
        $failed = Company::forEachActive(function (string $co) use ($reminders) {
            $r = $reminders->run($co);
            if ($r['sent'] || $r['failed'] || $r['skipped']) $this->line($co . ': ' . $r['sent'] . ' sent, ' . $r['failed'] . ' failed' . ($r['skipped'] ? ' (sends are switched off)' : ''));
        });

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }
}
