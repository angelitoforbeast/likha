<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Support\Company;
use Illuminate\Console\Command;

/**
 * Spec 372: a moved company starts inactive on this server (company.<slug>.active = 0: no schedule entries, no bot,
 * no logins). This turns it on after the switch (or off again with --off). Restart the scheduler and the workers
 * afterwards so the schedule list is read again.
 */
class CompanyActivate extends Command
{
    protected $signature = 'company:activate {slug : The company} {--off : Make it inactive again}';

    protected $description = 'Turn a company on (or off) on this server (spec 372)';

    public function handle(): int
    {
        Company::flush();
        $co = (string) $this->argument('slug');
        if (!Company::valid($co)) {
            $this->error("Unknown company $co.");

            return self::FAILURE;
        }
        if (Company::isDefault($co)) {
            $this->error("$co is this server's own company; it is always active.");

            return self::FAILURE;
        }
        AppSetting::set('company.' . $co . '.active', $this->option('off') ? '0' : '1');
        Company::flush();
        $this->info(Company::name($co) . ' is now ' . (Company::active($co) ? 'active' : 'inactive') . ' on this server. Restart the scheduler and workers.');

        return self::SUCCESS;
    }
}
