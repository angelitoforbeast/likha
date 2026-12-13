<?php

namespace App\Jobs;

use App\Jobs\Concerns\RestoresMissingDefaults;
use App\Services\Chatbot\PageCompany;
use App\Services\Chatbot\PromoAi;
use App\Services\Chatbot\PromoStages;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Spec 377: the "Promo (AI)" analysis (PromoAi) of one page or of every chatbot page (queue "default"): the daily run, the
 * CEO's Re-analyse and the save sweep. Each page runs as its own company (PageCompany); $company limits the pages to one
 * company (Re-analyse all). Never inside a page view.
 */
class RunPromoAnalysis implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, RestoresMissingDefaults;

    public int $timeout = 1800;
    public int $tries = 1;
    public int $uniqueFor = 1800;
    private const BUDGET_SECONDS = 1300; // the rest is the next run's (same text = no AI call, so the next run goes on from there)

    /** @param string $mode PromoAi::run(): changed | daily | force */
    public function __construct(public ?string $page = null, public string $mode = 'daily', public ?string $company = null)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return ($this->page === null ? '*' : mb_strtolower($this->page)) . '|' . $this->mode . '|' . ($this->company ?? '');
    }

    /** @return array<string, int> what happened => pages */
    public function handle(PageSettings $settings): array
    {
        $started = microtime(true);
        $pages = $this->page !== null ? [$this->page] : self::pages($settings, $this->mode === 'daily');
        if ($this->company !== null) $pages = array_values(array_filter($pages, fn ($p) => Company::ofPage((string) $p) === $this->company));
        $count = [];
        $byCompany = [];
        foreach (PageCompany::each($pages) as $page => $co) $byCompany[$co][] = (string) $page;
        foreach ($byCompany as $co => $list) {
            PageCompany::run($co, function () use ($list, $settings, $started, &$count) {
                $ai = app(PromoAi::class);
                $ads = app(PromoStages::class)->activeAds($list); // one read of the ads for the company's pages
                foreach ($list as $page) {
                    if (microtime(true) - $started > self::BUDGET_SECONDS) break;
                    try {
                        $what = $ai->run($page, $this->mode, $ads[$settings->pageKey($page)] ?? []);
                    } catch (Throwable $e) {
                        report($e);
                        $what = 'error';
                    }
                    $count[$what] = ($count[$what] ?? 0) + 1;
                }
            });
        }

        return $count;
    }

    /**
     * The pages of the chatbot list (a Botcake ID and token, or a Botcake ID and a gateway token, as /chatbot/pages lists
     * them); $activeOnly: the bot is On.
     * @return array<int, string>
     */
    public static function pages(PageSettings $settings, bool $activeOnly = true): array
    {
        $pages = $settings->pagesWith('botcake', ['page_id', 'token']);
        $listed = array_map(fn ($p) => $settings->pageKey($p), $pages);
        $withId = array_map(fn ($p) => $settings->pageKey($p), $settings->pagesWith('botcake', ['page_id']));
        foreach (\App\Services\Chatbot\Gateways::ALL as $gw) {
            foreach ($settings->pagesWith($gw, ['token']) as $p) {
                $key = $settings->pageKey($p);
                if (in_array($key, $withId, true) && !in_array($key, $listed, true)) { $pages[] = $p; $listed[] = $key; }
            }
        }
        usort($pages, 'strcasecmp');
        if ($activeOnly) $pages = array_values(array_filter($pages, fn ($p) => $settings->get($p, 'chatbot', 'active') !== '0'));

        return $pages;
    }
}
