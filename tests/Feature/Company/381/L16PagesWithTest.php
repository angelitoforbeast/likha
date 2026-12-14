<?php

namespace Tests\Feature\Company\S381;

use App\Services\BotcakeCustomerSync;
use App\Services\Chatbot\AdGroups;
use App\Services\PageSettings;
use App\Support\Company;

require_once __DIR__ . '/AChatbotCase.php';

/**
 * Spec 381 L16: PageSettings::pagesWith keeps the pages of one company (default: the current one); the server-wide
 * callers use allCompaniesPagesWith. The chatbot page list, the customer sync's pages, the promo run of one company and
 * the CPP ad-based pages are the viewer's (or the run's) only.
 */
class L16PagesWithTest extends AChatbotCase
{
    private function pages(bool $two = true): void
    {
        $this->chatbotPages($two);
        $this->setting('Shop L', 'botcake', 'token', 'tok-l');
        $this->setting('Shop L', AdGroups::PROVIDER, AdGroups::MODE_KEY, AdGroups::MODE_AD);
        if ($two) {
            $this->setting('Shop I', 'botcake', 'token', 'tok-i');
            $this->setting('Shop I', AdGroups::PROVIDER, AdGroups::MODE_KEY, AdGroups::MODE_AD);
        }
    }

    private static function invokeOn(object $o, string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod($o, $method);

        return $m->invoke($o, ...$args);
    }

    public function test_S_381_1_L16_page_lists_keep_one_company(): void
    {
        $this->pages();
        $s = app(PageSettings::class);

        $this->assertSame(['Shop L'], Company::as('likha', fn () => $s->pagesWith('botcake', ['page_id', 'token'])));
        $this->assertSame(['Shop I'], Company::as('likha', fn () => $s->pagesWith('botcake', ['page_id', 'token'], 'incepxion')));
        $this->assertSame(['Shop I', 'Shop L'], Company::as('likha', fn () => $s->allCompaniesPagesWith('botcake', ['page_id', 'token'])));

        // Callers: the /chatbot/pages list, the customer sync's pages, the CPP ad-based pages, the promo run of a company.
        $this->assertSame(['Shop L'], Company::as('likha', fn () => self::invokeOn(app(\App\Http\Controllers\ChatbotController::class), 'pages')));
        $this->assertSame(['Shop I'], Company::as('incepxion', fn () => app(BotcakeCustomerSync::class)->pages()));
        $this->assertSame(['Shop L'], array_values(Company::as('likha', fn () => self::invokeOn(app(\App\Http\Controllers\CPPController::class), 'adBasedPages', fn ($p) => mb_strtolower($p)))));
        $this->assertSame(['Shop I'], \App\Jobs\RunPromoAnalysis::pages($s, false, 'incepxion'));
        $this->assertSame(['Shop I', 'Shop L'], \App\Jobs\RunPromoAnalysis::pages($s, false));
    }

    public function test_S_381_3_L16_one_company_unchanged(): void
    {
        $this->pages(false);
        $s = app(PageSettings::class);
        $this->assertSame(['Shop L'], Company::as('likha', fn () => $s->pagesWith('botcake', ['page_id', 'token'])));
        $this->assertSame(['Shop L'], Company::as('likha', fn () => self::invokeOn(app(\App\Http\Controllers\ChatbotController::class), 'pages')));
    }
}
