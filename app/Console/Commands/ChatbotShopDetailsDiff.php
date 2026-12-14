<?php

namespace App\Console\Commands;

use App\Models\PageSetting;
use App\Services\Chatbot\PageCompany;
use App\Services\Chatbot\ShopDetails;
use App\Services\ChatbotFields;
use App\Support\Company;
use Illuminate\Console\Command;

/**
 * Minsanan, basa lang: ang mga page na ang lumang tina-type na SHOP DETAILS ay iba sa binubuo na ngayon (ShopDetails),
 * para masuri ng staff ang ITEM NAME IN JNT DASHBOARD, PRICE at QUANTITY nila. Walang binabago.
 */
class ChatbotShopDetailsDiff extends Command
{
    protected $signature = 'chatbot:shop-details-diff';

    protected $description = 'List pages whose old typed SHOP DETAILS differs from the one built from their fields (read-only)';

    public function handle(): int
    {
        $stored = self::allCompaniesShopDetails();
        $rows = [];
        $skipped = [];
        foreach ($stored as $s) {
            // Spec 381 L18: built as the company of the row (its host_scope on a channel both companies keep, else the
            // page's company), with that company's page settings. A page with no company or an inactive one is skipped.
            $host = trim((string) ($s->host_scope ?? ''));
            $co = $host !== '' ? (Company::isActive($host) ? $host : null) : PageCompany::of((string) $s->page_name);
            if ($co === null) { $skipped[] = [$s->page_name, PageCompany::skipReason((string) $s->page_name)]; continue; }
            $old = trim(str_replace("\r\n", "\n", (string) $s->plainValue()));
            $new = PageCompany::run($co, fn () => app(ShopDetails::class)->for((string) $s->page_name));
            if ($old !== $new) $rows[] = [$s->page_name, $old, $new];
        }
        if ($rows) $this->table(['Page', 'Old (typed)', 'New (built)'], $rows);
        foreach ($skipped as [$page, $why]) $this->line("Skipped {$page}: {$why}");
        $this->line(count($rows) . ' of ' . $stored->count() . ' pages differ.');

        return self::SUCCESS;
    }

    /**
     * Global by design (spec 381 L18): the operator's check covers the typed SHOP DETAILS of every company's pages; each
     * row is built as its own company in handle().
     */
    private static function allCompaniesShopDetails(): \Illuminate\Support\Collection
    {
        return PageSetting::where('provider', ChatbotFields::PROVIDER)->where('key', ShopDetails::KEY)->where('active', true)
            ->orderBy('page_name')->get();
    }
}
