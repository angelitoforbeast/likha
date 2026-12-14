<?php

namespace Tests\Feature\Company\S381;

use App\Models\PageSetting;
use App\Services\ChatblastSetupCheck;
use App\Support\Company;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L10: the red setup banner of the Chatbot and Chatblast screens (ChatblastSetupCheck::banner / pages) lists only
 * the viewer's company's pages, and each company has its own cache of it.
 */
class L10SetupBannerTest extends JntCompanyTestCase
{
    private function failing(string $page): void
    {
        PageSetting::create(['page_name' => $page, 'provider' => 'botcake', 'key' => ChatblastSetupCheck::CHECK_KEY,
            'value' => json_encode(['ok' => false, 'x' => ['no flow']]), 'active' => true]);
    }

    public function test_S_381_1_L10_setup_banner_lists_only_the_viewers_pages(): void
    {
        $this->twoCompanies();
        $this->failing('Shop L');
        $this->failing('Shop I');
        Cache::flush();

        $check = app(ChatblastSetupCheck::class);
        $this->assertSame(['Shop L'], array_column(Company::as('likha', fn () => $check->pages()), 'page'));
        $this->assertSame(['Shop I'], array_column(Company::as('incepxion', fn () => $check->pages()), 'page'));
        $this->assertSame(['Shop I'], array_column(Company::as('incepxion', fn () => $check->banner())['pages'], 'page'));
        $this->assertSame(['Shop L'], array_column(Company::as('likha', fn () => $check->banner())['pages'], 'page'));
    }

    public function test_S_381_3_L10_one_company_banner_is_unchanged(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->failing('Shop L');
        $this->failing('Shop X');
        Cache::flush();

        $this->assertSame(['Shop L', 'Shop X'], array_column(Company::as('likha', fn () => app(ChatblastSetupCheck::class)->pages()), 'page'));
    }
}
