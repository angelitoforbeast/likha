<?php

namespace App\Console\Commands;

use App\Console\Concerns\RenewsDayEntries;
use App\Support\Company;
use App\Support\CompanyOwnTags;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368c D6: writes the company's `company.<slug>.active` row. The change is logged (COMPANY_ACTIVE_SET). The
 * server's own company (APP_COMPANY) is always active and cannot be deactivated.
 *
 * Spec 368d item 3: once a second company is active, a page with no company row belongs to no company (D9). So a company
 * is not activated while any page or user of the server's own company has no company row: the command lists them
 * (CompanyOwnTags::SHOW of each, with the counts) and says to run `company:tag-own` first. Spec 368e item 1: also while
 * any order of the server's company has no macro_output_pages row (the count is shown). Review 2 of 368e: also while an order page
 * name (a channel such as FF, or a retired page) has no company row (the reports that read orders by page name).
 *
 * Spec 368g G3: also while any page name (PAGE) is used by orders of the activating company and by orders of another
 * company (CompanyOwnTags::sharedOrderPages, a bounded walk by order id): the reports count orders by order id, but other
 * tables (ads, Botcake chats, RTS) still key on page name, so the names are listed with the order count per company and
 * the owner decides.
 *
 * Spec 372, owner's ruling (2026-12-13): a channel name of both companies (OrderChannels) whose orders all have their
 * macro_output_pages row is accepted: each order's row decides its company, both companies keep the name. The same for a
 * page name the move assigned to the company (database/company_move/pages.php).
 */
class CompanyActivate extends Command
{
    use RenewsDayEntries;

    protected $signature = 'company:activate {company : The company slug}';

    protected $description = 'Make a company active on this server: its schedule runs, its background work runs and its users can sign in (spec 368c D6). Run company:tag-own first (spec 368d)';

    public function handle(): int
    {
        $co = mb_strtolower(trim((string) $this->argument('company')));
        Company::flush();
        if (Company::valid($co) && $co !== Company::default() && !Company::isActive($co) && ($moved = $this->moveRefusal($co)) !== null) {
            $this->error($moved);

            return self::FAILURE;
        }
        if (Company::valid($co) && $co !== Company::default() && !Company::isActive($co) && ($missing = CompanyOwnTags::missing()) !== null) {
            $this->refuse($co, $missing);

            return self::FAILURE;
        }
        if (Company::valid($co) && $co !== Company::default() && !Company::isActive($co) && ($shared = CompanyOwnTags::sharedOrderPages($co, $channels, $assigned)) !== []) {
            $this->refuseShared($co, $shared);

            return self::FAILURE;
        }
        $was = Company::valid($co) && Company::isActive($co);
        $refused = Company::setActive($co, true);
        if ($refused !== null) {
            $this->error($refused);

            return self::FAILURE;
        }
        if (!$was && Company::isActive($co)) {
            // Spec 368i review (Q6): the /owner/private day entries kept with one company hold every order under the server
            // company's key; with a second company that key is the server company's own view. A new generation for every
            // part, so no entry kept before is served again (each day is read again on its next open or warm).
            $this->renewDayEntries();
        }
        $this->info($co . (Company::isActive($co) ? ' is active' : ' is inactive') . ' on this server. Active: ' . implode(', ', Company::active()) . '.');
        if (!empty($channels)) {
            $this->line('Shared channel names (each order\'s company row decides who sees it): ' . implode(', ', $channels) . '.');
        }
        if (!empty($assigned)) {
            $this->line('Pages assigned to ' . $co . ' by the move (database/company_move/pages.php; the older orders of ' . Company::default() . ' under them keep their company row): ' . implode(', ', $assigned) . '.');
        }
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

    /**
     * Spec 368g G3: the page names both companies' orders use, at most CompanyOwnTags::SHOW, each with its order count per
     * company.
     *
     * @param array<string, array{name: string, counts: array<string, int>}> $shared
     */
    /**
     * Spec 372 review 1c: a company moved here by company:move is activated only after the freeze (company:move
     * --freeze-mark: its old site in maintenance, scheduler, queues and workers stopped) and a full catchup that started
     * after that mark and finished, so no change made on the old site after the copy is lost.
     */
    private function moveRefusal(string $co): ?string
    {
        $prefix = 'company_move.' . $co . '.';
        $keys = DB::table('app_settings')->where('key', 'like', $prefix . '%')->pluck('value', 'key');
        if ($keys->isEmpty()) return null;
        $frozen = $keys[$prefix . 'frozen_at'] ?? null;
        if (!is_string($frozen) || $frozen === '') {
            return "{$co} was not activated: its data was moved here by company:move, and the freeze is not marked. Freeze the old site "
                . "(maintenance, scheduler, queues and workers stopped), run company:move --from={$co} --freeze-mark, then --phase=catchup.";
        }
        $c = json_decode((string) ($keys[$prefix . 'catchup'] ?? ''), true) ?: [];
        if (($c['started_at'] ?? '') < $frozen || empty($c['finished_at'])) {
            return "{$co} was not activated: no full company:move --phase=catchup has finished since the freeze mark ({$frozen}). Run it (and --verify) first.";
        }
        // 372k review C: a clean --verify --freeze-set after the last catchup, and the source still as frozen
        $v = json_decode((string) ($keys[$prefix . 'freeze_verify'] ?? ''), true) ?: [];
        if (empty($v['clean']) || ($v['catchup_finished_at'] ?? null) !== $c['finished_at']) {
            return "{$co} was not activated: no clean company:move --from={$co} --verify --freeze-set after the last catchup ({$c['finished_at']}). Run it first.";
        }
        $check = \App\Support\CompanyMove\Freeze::check(new \App\Support\CompanyMove\Context($co));
        foreach ($check['warnings'] as $w) $this->warn($w);

        return $check['refusal'] === null ? null : "{$co} was not activated: " . $check['refusal'];
    }

    private function refuseShared(string $co, array $shared): void
    {
        $this->error("{$co} was not activated: " . count($shared) . " page name(s) are used by orders of {$co} and of another company."
            . ' Orders are counted per company by order id, but ads, Botcake chats and RTS still key on page name, so these would mix.');
        $this->line('Page names' . (count($shared) > CompanyOwnTags::SHOW ? ' (first ' . CompanyOwnTags::SHOW . ')' : '') . ', orders per company:');
        foreach (array_slice($shared, 0, CompanyOwnTags::SHOW) as $entry) {
            $parts = [];
            foreach ($entry['counts'] as $c => $n) $parts[] = "{$c} {$n}";
            $this->line('  ' . $entry['name'] . ': ' . implode(', ', $parts)
                . (isset($entry['bare']) ? " ({$entry['bare']} order(s) with no company row under a name the move assigned to {$co}: give each its row first)" : ''));
        }
        $this->line('A channel name of both companies (their order channel lists) is accepted once every order of it has its company row (company:tag-own).');
        $this->line("Decide per name (rename one company's orders, or keep the name with one company), then run php artisan company:activate {$co} again.");
    }
}
