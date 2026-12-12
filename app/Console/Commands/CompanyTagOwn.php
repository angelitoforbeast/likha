<?php

namespace App\Console\Commands;

use App\Support\Company;
use App\Support\CompanyOwnTags;
use Illuminate\Console\Command;

/**
 * Spec 368d slice A item 3: writes the server's own company row (APP_COMPANY) for every page and user that has none, so
 * nothing of the server's company is left without a company when a second company is activated (company:activate
 * refuses until this is done). Bounded batches, each logged (COMPANY_TAG_OWN). --dry-run lists them and writes nothing.
 *
 * Spec 368e item 1 (E1): also the page names of page settings in every state and of the cancel detector and conversation
 * tracker rows, and a macro_output_pages row (the server's company) for every order of the server's company that has
 * none, ORDER_BATCH per INSERT IGNORE with a short pause between batches (kind=orders in the log). A stopped run resumes
 * when run again (orders with a row are skipped), or from an order id with --from-id. Review 2 of 368e: also every order page
 * name with no company row (channels, retired pages) that no other company's order uses, found on the same order walk.
 */
class CompanyTagOwn extends Command
{
    protected $signature = 'company:tag-own {--dry-run : List the pages and users and count the orders that would be tagged; write nothing}'
        . ' {--from-id=0 : Orders: start after this order id (to resume a stopped run). On large tables run it off-peak: it may read the whole macro_output_pages range up to that id}';

    protected $description = "Tag this server's pages, users and orders that have no company row with the server's own company (run before company:activate, spec 368d, 368e)";

    public function handle(): int
    {
        if ($problem = Company::problem()) {
            $this->error($problem);

            return self::FAILURE;
        }
        Company::flush();
        $dry = (bool) $this->option('dry-run');
        $from = max(0, (int) $this->option('from-id'));
        $co = Company::default();
        $done = CompanyOwnTags::tag($dry, fn (string $line) => $this->line($line), $from);
        if ($done['pages'] === 0 && $done['users'] === 0 && $done['orders'] === 0 && $done['order_pages'] === 0) {
            $this->info("Every page, user and order has a company row; nothing to tag.");

            return self::SUCCESS;
        }
        $this->info(($dry ? 'Dry run: would tag ' : 'Tagged ') . "{$done['pages']} page(s) and {$done['users']} user(s) as {$co}."
            . " Orders: {$done['orders']}." . ($done['order_pages'] > 0 ? " Order page names: {$done['order_pages']}." : '') . ($dry ? ' Run without --dry-run to write them.' : ''));

        return self::SUCCESS;
    }
}
