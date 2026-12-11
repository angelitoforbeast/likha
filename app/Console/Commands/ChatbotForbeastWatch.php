<?php

namespace App\Console\Commands;

use App\Models\PageSetting;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\Chatbot\ForbeastPageSetup;
use App\Services\Chatbot\ForbeastSendHealth;
use App\Services\Chatbot\ForbeastWatch;
use App\Services\Chatbot\Gateways;
use App\Services\Chatbot\PageCompany;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use Illuminate\Console\Command;
use Throwable;

/**
 * Kada minuto: ang bawat page na nasa Forbeast ay sinusuri (health check at ang mga chat ng Botcake laban sa Forbeast); ang
 * pumapalya ay kusang inililipat sa Botcake (ForbeastWatch), at ang inilipat nito ay ibinabalik kapag maayos na. Binubura rin ang luma nang standby. Walang GATEWAY_URL: walang
 * sinusuri. Dalawang gateway: ang aktibong gateway ng page ang sinusuri at naglilipat (sa kabilang gateway muna, saka sa
 * Botcake); ang kabila ay sinusukat lang. Walang naka-set up na gateway (GATEWAY_URL, INCEPXIONBOT_URL): walang sinusuri.
 */
class ChatbotForbeastWatch extends Command
{
    protected $signature = 'chatbot:forbeast-watch';

    protected $description = 'Check every Forbeast page and switch the failing ones to Botcake';

    public function handle(ForbeastWatch $watch, PageSettings $settings): int
    {
        // Ang luma nang standby ay binubura kahit walang page sa Forbeast (ang natira pagkatapos ng lipat).
        try {
            $watch->prune();
        } catch (Throwable $e) {
            report($e);
        }
        if (!ChatbotProvider::gatewayReady()) return self::SUCCESS;

        $pages = PageSetting::where('provider', ChatbotFields::PROVIDER)->where('key', 'provider')->where('active', true)->orderBy('id')->get()
            ->filter(fn ($s) => $s->plainValue() === ChatbotProvider::GATEWAY)->pluck('page_name')->unique(fn ($p) => $settings->pageKey((string) $p));
        // Spec 368e E2.1: each page runs as its company (PageCompany::each / run); a page with no company (D9) or of an
        // inactive company (D6) is skipped, counted and printed. One company: every page, as the server's own, no switch.
        foreach ($this->runnable($pages) as $page => $co) {
            try {
                PageCompany::run($co, function () use ($watch, $settings, $page) {
                    $watch->health($page);
                    // Ang kabilang gateway (naka-set up, may token ang page doon): sinusukat lang, para alam kung handa itong lipatan.
                    $active = Gateways::active($page);
                    foreach (Gateways::setUpList() as $g) {
                        if ($g !== $active && app(ForbeastPageSetup::class)->on($g)->token($page) !== '') $watch->health($page, $g);
                    }
                    $pageId = trim((string) $settings->get($page, 'botcake', 'page_id'));
                    if ($pageId !== '') $watch->inbound($page, $pageId);
                    // Pagkalipat sa kabilang gateway: ang pumalyang sagot na naitala pagkatapos ng lipat ay sinasagot nang isang beses.
                    $watch->rerunAfterSwitch($page);
                });
            } catch (Throwable $e) {
                report($e); // isang page lang ang apektado
            }
        }
        // Ang hold ng gateway na tumagal nang walang sagot: ang mga page na umabot sa bilang ay inililipat na. Pagkatapos ng
        // mga health check, para ang sagot ng health ngayong minuto ang mauna (bumalik ang daan, walang lipat).
        try {
            $watch->settleHolds();
        } catch (Throwable $e) {
            report($e);
        }
        // Ang mga page na pumapalya ang sagot sa hindi kilalang error ng Meta: lipat pagkatapos ng hold, maliban kung sabay-sabay.
        try {
            $watch->settleUnknown();
        } catch (Throwable $e) {
            report($e);
        }
        // Ang page na inilipat ng bantay sa Botcake (inbound o padala): ibinabalik sa Forbeast kapag matagal nang maayos ang health.
        $back = PageSetting::where('provider', ChatbotFields::PROVIDER)->where('key', ForbeastWatch::KEY)->where('active', true)->orderBy('id')->get()
            // Pati ang held at hindi makalipat: ang page sa kabilang gateway ay may lipat pa ring babalikan sa ilalim nito.
            ->filter(fn ($s) => ForbeastWatch::returnable($s) || ForbeastWatch::alarm($s)
                || in_array(json_decode((string) $s->plainValue(), true)['result'] ?? null, [ForbeastWatch::HELD, ForbeastWatch::CANNOT], true))->pluck('page_name')->unique(fn ($p) => $settings->pageKey((string) $p));
        foreach ($this->runnable($back) as $page => $co) {
            try {
                PageCompany::run($co, fn () => $watch->switchBack($page));
            } catch (Throwable $e) {
                report($e);
            }
        }
        // Ang send health ng Forbeast (panel at send lag alarm): huli, para hindi nito maantala ang mga check sa itaas.
        try {
            app(ForbeastSendHealth::class)->fetch();
        } catch (Throwable $e) {
            report($e);
        }
        // Ang parehong alarm mula sa pending na sagot sa Likha (kahit hindi sumasagot ang health ng Forbeast).
        try {
            app(ForbeastSendHealth::class)->pendingCheck();
        } catch (Throwable $e) {
            report($e);
        }

        return self::SUCCESS;
    }

    /**
     * Spec 368e E2.1: the pages of $pages the watch works on, each with the company it runs as (PageCompany::each: a page
     * with no company or of an inactive company is left out and counted). A skipped page is printed.
     *
     * @param iterable<mixed> $pages
     * @return array<string, string> page => company
     */
    private function runnable(iterable $pages): array
    {
        $names = [];
        foreach ($pages as $p) $names[] = (string) $p;
        $run = PageCompany::each($names);
        foreach ($names as $p) {
            if (!isset($run[$p])) $this->line("Skipped {$p}: " . PageCompany::skipReason($p));
        }

        return $run;
    }
}
