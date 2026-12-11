<?php

namespace Tests\Feature\Company\S368d\B;

use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Company\ActiveCompanies;
use Tests\Feature\SiteRead\SiteReadTestCase;

/**
 * Spec 368d slice B, item 7 (#26): a signed read names its company, by the signed `company` parameter or by its Page
 * list, else it is the site's company (SiteIdentity). It runs as that company when it is active on this site, else 404
 * `company`. The server is likha (APP_URL and APP_COMPANY); Shop L (page id 1001) is likha, Shop I (2001) incepxion,
 * Shop X (3001) has no company.
 */
class SiteReadNamesCompanyTest extends SiteReadTestCase
{
    private function seedReplies(): void
    {
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        $this->page('Shop X', '3001');
        foreach ([1001 => 'from L', 2001 => 'from I', 3001 => 'from X'] as $id => $text) {
            $this->reply(['page_id' => $id, 'content' => json_encode([['type' => 'text', 'text' => $text]])]);
        }
    }

    private function twoCompanies(): void
    {
        config(['company.default' => 'likha', 'company.rows' => true]);
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_12_10_368000_seed_company_rows.php']]);
        Company::flush();
        ActiveCompanies::activate('incepxion');
        foreach (['Shop L' => 'likha', 'Shop I' => 'incepxion'] as $page => $co) {
            DB::table('page_settings')->insert(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => $co,
                'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        Company::flush();
        \App\Models\BotcakeChat::forgetPageMap();
    }

    /** [site of the envelope, sorted reply texts] of a successful read. */
    private function answer(TestResponse $r): array
    {
        $r->assertOk();
        $j = json_decode($r->getContent(), true);
        $texts = array_column($j['data']['rows'], 'text');
        sort($texts);

        return [$j['site'], $texts];
    }

    public function test_368d_b7_the_company_parameter_names_the_company_the_read_runs_as(): void
    {
        $this->seedReplies();
        $this->twoCompanies();

        $this->assertSame(['incepxion', ['from I']], $this->answer($this->read('replies', 'company=incepxion&date=2026-12-05')));
        $this->assertSame(['likha', ['from L']], $this->answer($this->read('replies', 'company=likha&date=2026-12-05')));
        $this->assertSame(['likha', ['from L']], $this->answer($this->read('replies', 'date=2026-12-05')), 'no name: the site\'s company');
        $this->assertSame('likha', Company::current(), 'the company is restored after the read');

        $this->assertError($this->read('replies', 'company=nobody&date=2026-12-05'), 404, 'company');
        $this->assertSame('incepxion', json_decode($this->read('nav', 'company=incepxion')->assertOk()->getContent(), true)['site'], 'the reads never see the parameter');
    }

    public function test_368d_b7_a_page_list_names_the_company_of_its_pages(): void
    {
        $this->seedReplies();
        $this->twoCompanies();
        $this->actors('forbeast:*');

        $this->assertSame(['incepxion', ['from I']], $this->answer($this->read('replies', 'date=2026-12-05&pages=2001')));
        $this->assertSame(['likha', ['from L']], $this->answer($this->read('replies', 'date=2026-12-05&pages=1001')));
        $this->assertError($this->read('replies', 'date=2026-12-05&pages=1001%2C2001'), 404, 'company'); // two companies
        $this->assertError($this->read('replies', 'date=2026-12-05&pages=3001'), 404, 'company'); // no company (D9)
    }

    public function test_368d_b7_an_inactive_company_is_404(): void
    {
        $this->seedReplies();
        $this->twoCompanies();
        DB::table('app_settings')->updateOrInsert(['key' => Company::activeKey('incepxion')], ['value' => '0']);
        Company::flush();

        $this->assertError($this->read('replies', 'company=incepxion&date=2026-12-05'), 404, 'company');
        $this->actors('forbeast:*');
        $this->assertError($this->read('replies', 'date=2026-12-05&pages=2001'), 404, 'company');
    }

    public function test_368d_b7_one_company_reads_as_today_and_the_parameter_only_names_this_company(): void
    {
        $this->seedReplies();
        $this->assertTrue(Company::single());
        $this->assertSame(['likha', ['from I', 'from L', 'from X']], $this->answer($this->read('replies', 'date=2026-12-05')));
        $this->assertSame(['likha', ['from I', 'from L', 'from X']], $this->answer($this->read('replies', 'company=likha&date=2026-12-05')));
        $this->assertError($this->read('replies', 'company=incepxion&date=2026-12-05'), 404, 'company');
    }
}
