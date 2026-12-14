<?php

namespace Tests\Feature\Company\S381;

use App\Models\PageSetting;
use App\Services\Chatbot\FacebookName;
use App\Support\Company;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L37: the Facebook page names overview (/chatbot/pages, Connections, the problems banner) lists only the viewer's
 * pages. The server-wide duplicate check stays: a page sharing its page ID with another company's page says "another
 * company's page", never that page's name or its Facebook name.
 */
class L37FacebookNameSameIdTest extends JntCompanyTestCase
{
    private function setting(string $page, string $provider, string $key, string $value): void
    {
        PageSetting::create(['page_name' => $page, 'provider' => $provider, 'key' => $key, 'value' => $value, 'active' => true]);
    }

    private function overview(string $co): array
    {
        \App\Models\BotcakeChat::forgetPageMap();
        Company::flush();

        return Company::as($co, fn () => app(FacebookName::class)->overview());
    }

    public function test_S_381_1_L37_the_overview_lists_own_pages_and_hides_the_other_companys_same_id_page(): void
    {
        $this->twoCompanies();
        $this->setting('Shop L', 'botcake', 'page_id', '555');
        $this->setting('Shop I', 'botcake', 'page_id', '555');
        $this->setting('Shop I2', 'botcake', 'page_id', '777');
        $this->setting('Shop I', FacebookName::PROVIDER, 'name', 'Incepxion FB Name');
        $this->setting('Shop I', FacebookName::PROVIDER, 'name_checked', '2026-12-01 10:00:00 · forbeast · 555');

        $l = $this->overview('likha');
        $this->assertSame(['shop l'], array_keys($l));
        $this->assertSame(["another company's page"], $l['shop l']['same_id']);
        $this->assertNull($l['shop l']['match']);
        $this->assertStringNotContainsString('Shop I', json_encode($l));
        $this->assertStringNotContainsString('Incepxion FB Name', json_encode($l));

        $i = $this->overview('incepxion');
        $this->assertSame(['shop i', 'shop i2'], array_keys($i));
        $this->assertSame(["another company's page"], $i['shop i']['same_id']);
        $this->assertSame([], $i['shop i2']['same_id']);
        $this->assertSame('Incepxion FB Name', $i['shop i']['name']);
        $this->assertStringNotContainsString('Shop L', json_encode($i));
    }

    public function test_S_381_3_L37_one_company_names_its_own_same_id_pages_as_before(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->setting('Shop L', 'botcake', 'page_id', '555');
        $this->setting('Shop L2', 'botcake', 'page_id', '555');

        $l = $this->overview('likha');
        $this->assertSame(['shop l', 'shop l2'], array_keys($l));
        $this->assertSame(['Shop L2'], $l['shop l']['same_id']);
        $this->assertSame(['Shop L'], $l['shop l2']['same_id']);
    }
}
