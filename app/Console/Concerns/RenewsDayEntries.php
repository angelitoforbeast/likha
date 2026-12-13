<?php

namespace App\Console\Concerns;

use App\Services\OwnerPrivate\SummaryDays;

/**
 * Spec 368j: company:activate and company:deactivate renew the /owner/private day entries (SummaryDays) on a real change
 * of a company's state, and say whether it worked.
 */
trait RenewsDayEntries
{
    private function renewDayEntries(): void
    {
        if (SummaryDays::renewForCompanies()) {
            $this->line('The /owner/private day entries were renewed (read again on the next open or warm).');
        } else {
            $this->warn('The /owner/private day entries could not be renewed (the cache could not be written). Once the cache works, open the screens with ?refresh=1.');
        }
    }
}
