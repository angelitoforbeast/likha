<?php

namespace App\Console\Commands;

use App\Services\OwnerPrivate\SummaryDays;
use App\Support\Company;
use Illuminate\Console\Command;

/**
 * Spec 368c D6: writes the company's `company.<slug>.active` row. The change is logged (COMPANY_ACTIVE_SET). The
 * server's own company (APP_COMPANY) is always active and cannot be deactivated.
 */
class CompanyDeactivate extends Command
{
    protected $signature = 'company:deactivate {company : The company slug}';

    protected $description = 'Make a company inactive on this server: no schedule runs, no background work and no sign-in for its users (spec 368c D6)';

    public function handle(): int
    {
        $co = mb_strtolower(trim((string) $this->argument('company')));
        Company::flush();
        $was = Company::valid($co) && Company::isActive($co);
        $refused = Company::setActive($co, false);
        if ($refused !== null) {
            $this->error($refused);

            return self::FAILURE;
        }
        $this->info($co . (Company::isActive($co) ? ' is active' : ' is inactive') . ' on this server. Active: ' . implode(', ', Company::active()) . '.');
        if ($was && !Company::isActive($co)) {
            // Spec 368j: the /owner/private day entries are kept per company view; after a real change none kept before
            // is served again (as company:activate).
            if (SummaryDays::renewForCompanies()) {
                $this->line('The /owner/private day entries were renewed (read again on the next open or warm).');
            } else {
                $this->warn('The /owner/private day entries could not be renewed (the cache could not be written). Once the cache works, open the screens with ?refresh=1.');
            }
        }
        if (!config('company.rows')) {
            $this->warn('APP_COMPANY_ROWS is off: this server serves only ' . Company::default() . ' until it is turned on.');
        }

        return self::SUCCESS;
    }
}
