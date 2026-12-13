<?php

namespace Tests\Feature\Company\S368c\S2;

use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SiteRead\SiteReadTestCase;

/**
 * Spec 368c slice 2, #26: a signed site read (no user) runs as the site's company (SiteIdentity: the company whose url row
 * has the host of APP_URL), so ReplyRows keeps to that company's pages. Shop L (page id 1001) is likha, Shop I (2001) is
 * incepxion; the server's APP_COMPANY stays likha, as in the other site read tests.
 */
class SiteReadCompanyTest extends SiteReadTestCase
{
    private function twoCompanies(): void
    {
        config(['company.default' => 'likha', 'company.rows' => true]);
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_12_10_368000_seed_company_rows.php']]);
        Company::flush();
        \Tests\Feature\Company\ActiveCompanies::activate('incepxion'); // spec 368d B7: a read runs only as an active company
        foreach (['Shop L' => 'likha', 'Shop I' => 'incepxion'] as $page => $co) {
            DB::table('page_settings')->insert(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => $co,
                'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        Company::flush();
    }

    private function texts(): array
    {
        return array_column($this->okData($this->read('replies', 'date=2026-12-05'))['rows'], 'text');
    }

    private function seedReplies(): void
    {
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        $this->reply(['page_id' => 1001, 'content' => json_encode([['type' => 'text', 'text' => 'from L']])]);
        $this->reply(['page_id' => 2001, 'content' => json_encode([['type' => 'text', 'text' => 'from I']])]);
    }

    public function test_368c_26_a_signed_read_reads_the_site_s_company_pages(): void
    {
        $this->seedReplies();
        $this->twoCompanies();

        $this->onSite('likha');
        $this->assertSame(['from L'], $this->texts());

        $this->onSite('incepxion');
        $this->assertSame(['from I'], $this->texts());
        $this->assertSame('likha', Company::current(), 'the company is restored after the read');
    }

    public function test_368c_26_one_company_reads_as_today(): void
    {
        $this->seedReplies();
        foreach (['likha', 'incepxion'] as $site) {
            $this->onSite($site);
            DB::enableQueryLog();
            DB::flushQueryLog();
            $texts = $this->texts();
            sort($texts);
            $this->assertSame(['from I', 'from L'], $texts, $site);
            $reads = array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_contains($q, 'chatbot_replies'));
            $this->assertNotEmpty($reads);
            foreach ($reads as $q) $this->assertDoesNotMatchRegularExpression('/"page_id" (not )?in |1 = 0/', $q, $site);
        }
    }
}
