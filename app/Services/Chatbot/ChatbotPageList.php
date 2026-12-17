<?php

namespace App\Services\Chatbot;

use App\Services\PageSettings;
use App\Support\Company;
use App\Support\OrgChart\TeamScope;

/**
 * The pages of /chatbot/pages (the list, the editor, the old Table view and every endpoint of these screens): the pages
 * with a Botcake ID and token, and the pages taken from a gateway (a Botcake ID and a gateway token), of the viewer's
 * company (spec 368b). Spec 421: kept to the viewer's team pages while the company's "Page access follows the org chart"
 * switch is on (TeamScope::byChart, as Chatblast reads it); the switch off, every page of the company as before.
 */
class ChatbotPageList
{
    public function __construct(private PageSettings $settings)
    {
    }

    /** @return array<int, string> the pages, by name (case-insensitive) */
    public function pages(): array
    {
        $pages = $this->settings->pagesWith('botcake', ['page_id', 'token']);
        // A page taken from a gateway (Owners) has no Botcake token: a Meta page ID and the gateway's token only.
        $listed = array_map(fn ($p) => $this->settings->pageKey($p), $pages);
        $withId = array_map(fn ($p) => $this->settings->pageKey($p), $this->settings->pagesWith('botcake', ['page_id']));
        foreach (Gateways::ALL as $gw) {
            foreach ($this->settings->pagesWith($gw, ['token']) as $p) {
                $key = $this->settings->pageKey($p);
                if (in_array($key, $withId, true) && !in_array($key, $listed, true)) { $pages[] = $p; $listed[] = $key; }
            }
        }
        usort($pages, 'strcasecmp');
        $own = array_values(array_filter($pages, fn ($p) => Company::ofPage((string) $p) === Company::current()));

        return TeamScope::names(TeamScope::byChart(), $own);
    }

    /** The page's name as listed, or null when it is not on the list (another company's, another team's, unknown). */
    public function listed(string $page): ?string
    {
        $key = $this->settings->pageKey($page);
        foreach ($this->pages() as $p) if ($this->settings->pageKey($p) === $key) return $p;

        return null;
    }

    /** Whether a page name is one of the viewer's (company and, with the switch on, team). */
    public static function visible(string $page): bool
    {
        return TeamScope::has(TeamScope::byChart(), $page);
    }
}
