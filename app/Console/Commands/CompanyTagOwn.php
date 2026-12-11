<?php

namespace App\Console\Commands;

use App\Support\Company;
use App\Support\CompanyOwnTags;
use Illuminate\Console\Command;

/**
 * Spec 368d slice A item 3: writes the server's own company row (APP_COMPANY) for every page and user that has none, so
 * nothing of the server's company is left without a company when a second company is activated (company:activate
 * refuses until this is done). Bounded batches, each logged (COMPANY_TAG_OWN). --dry-run lists them and writes nothing.
 */
class CompanyTagOwn extends Command
{
    protected $signature = 'company:tag-own {--dry-run : List the pages and users that would be tagged; write nothing}';

    protected $description = "Tag this server's pages and users that have no company row with the server's own company (run before company:activate, spec 368d)";

    public function handle(): int
    {
        if ($problem = Company::problem()) {
            $this->error($problem);

            return self::FAILURE;
        }
        Company::flush();
        $dry = (bool) $this->option('dry-run');
        $co = Company::default();
        $done = CompanyOwnTags::tag($dry, fn (string $line) => $this->line($line));
        if ($done['pages'] === 0 && $done['users'] === 0) {
            $this->info("Every page and user has a company row; nothing to tag.");

            return self::SUCCESS;
        }
        $this->info(($dry ? 'Dry run: would tag ' : 'Tagged ') . "{$done['pages']} page(s) and {$done['users']} user(s) as {$co}."
            . ($dry ? ' Run without --dry-run to write them.' : ''));

        return self::SUCCESS;
    }
}
