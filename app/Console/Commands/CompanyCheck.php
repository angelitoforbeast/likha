<?php

namespace App\Console\Commands;

use App\Support\Company;
use Illuminate\Console\Command;

/**
 * Spec 368 (amendment 368-1): the health check of APP_COMPANY. Fails (exit 1) when it is empty or not a company of the
 * list (app_settings company.<slug>.name), instead of the server quietly running as another company. Read-only; run it
 * after every deploy.
 */
class CompanyCheck extends Command
{
    protected $signature = 'company:check';

    protected $description = 'Check that APP_COMPANY is a company of the company list (spec 368)';

    public function handle(): int
    {
        Company::flush();
        $problem = Company::problem();
        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }
        $co = Company::default();
        $this->info('APP_COMPANY ' . $co . ' (' . Company::name($co) . '). Companies: ' . implode(', ', array_keys(Company::companies())) . '.');
        $this->line('Active on this server: ' . implode(', ', Company::active()) . '.'); // spec 368c D6

        return self::SUCCESS;
    }
}
