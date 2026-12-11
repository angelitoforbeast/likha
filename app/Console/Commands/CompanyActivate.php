<?php

namespace App\Console\Commands;

use App\Support\Company;
use Illuminate\Console\Command;

/**
 * Spec 368c D6: writes the company's `company.<slug>.active` row. The change is logged (COMPANY_ACTIVE_SET). The
 * server's own company (APP_COMPANY) is always active and cannot be deactivated.
 */
class CompanyActivate extends Command
{
    protected $signature = 'company:activate {company : The company slug}';

    protected $description = 'Make a company active on this server: its schedule runs, its background work runs and its users can sign in (spec 368c D6)';

    public function handle(): int
    {
        $co = mb_strtolower(trim((string) $this->argument('company')));
        Company::flush();
        $refused = Company::setActive($co, true);
        if ($refused !== null) {
            $this->error($refused);

            return self::FAILURE;
        }
        $this->info($co . (Company::isActive($co) ? ' is active' : ' is inactive') . ' on this server. Active: ' . implode(', ', Company::active()) . '.');
        if (!config('company.rows')) {
            $this->warn('APP_COMPANY_ROWS is off: this server serves only ' . Company::default() . ' until it is turned on.');
        }

        return self::SUCCESS;
    }
}
