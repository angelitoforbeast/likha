<?php

namespace App\Console\Commands;

use App\Support\Company;
use App\Support\CompanyOwnTags;
use Illuminate\Console\Command;

/**
 * Spec 368c D6: writes the company's `company.<slug>.active` row. The change is logged (COMPANY_ACTIVE_SET). The
 * server's own company (APP_COMPANY) is always active and cannot be deactivated.
 *
 * Spec 368d item 3: once a second company is active, a page with no company row belongs to no company (D9). So a company
 * is not activated while any page or user of the server's own company has no company row: the command lists them
 * (CompanyOwnTags::SHOW of each, with the counts) and says to run `company:tag-own` first. Spec 368e item 1: also while
 * any order of the server's company has no macro_output_pages row (the count is shown). Review 2 of 368e: also while an order page
 * name (a channel such as FF, or a retired page) has no company row (the reports that read orders by page name).
 */
class CompanyActivate extends Command
{
    protected $signature = 'company:activate {company : The company slug}';

    protected $description = 'Make a company active on this server: its schedule runs, its background work runs and its users can sign in (spec 368c D6). Run company:tag-own first (spec 368d)';

    public function handle(): int
    {
        $co = mb_strtolower(trim((string) $this->argument('company')));
        Company::flush();
        if (Company::valid($co) && $co !== Company::default() && !Company::isActive($co) && ($missing = CompanyOwnTags::missing()) !== null) {
            $this->refuse($co, $missing);

            return self::FAILURE;
        }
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

    /** @param array{pages: list<string>, users: array<int, string>, page_count: int, user_count: int, order_count: int, order_pages: list<string>, order_page_count: int} $missing */
    private function refuse(string $co, array $missing): void
    {
        $own = Company::default();
        $this->error("{$co} was not activated: {$missing['page_count']} page(s) and {$missing['user_count']} user(s) of {$own} have no company row."
            . ($missing['order_count'] > 0 ? " {$missing['order_count']} order(s) of {$own} have no company row (macro_output_pages)." : '')
            . ($missing['order_page_count'] > 0 ? " {$missing['order_page_count']} order page name(s) of {$own} have no company row." : '')
            . " With a second company active they would belong to no company.");
        if ($missing['pages'] !== []) {
            $this->line('Pages' . ($missing['page_count'] > count($missing['pages']) ? ' (first ' . count($missing['pages']) . ')' : '') . ':');
            foreach ($missing['pages'] as $page) $this->line('  ' . $page);
        }
        if ($missing['users'] !== []) {
            $this->line('Users' . ($missing['user_count'] > count($missing['users']) ? ' (first ' . count($missing['users']) . ')' : '') . ':');
            foreach ($missing['users'] as $id => $email) $this->line("  #{$id} {$email}");
        }
        if ($missing['order_pages'] !== []) {
            $this->line('Order page names' . ($missing['order_page_count'] > count($missing['order_pages']) ? ' (first ' . count($missing['order_pages']) . ')' : '') . ':');
            foreach ($missing['order_pages'] as $page) $this->line('  ' . $page);
        }
        $this->line("Run php artisan company:tag-own first (--dry-run lists them without writing), then php artisan company:activate {$co} again.");
    }
}
