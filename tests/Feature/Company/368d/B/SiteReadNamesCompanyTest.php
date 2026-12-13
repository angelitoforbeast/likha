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
 *
 * Spec 378: a read is the company whose secret signed it. Incepxion has its own site secret here, and its reads are sent
 * to its own address (incepxion.pro) signed with it; the server's (likha's) secret can no longer name incepxion.
 */
class SiteReadNamesCompanyTest extends SiteReadTestCase
{
    /** Spec 378: incepxion's own site secret (test-only). */
    private const IX_SECRET = 'incepxion-own-site-secret-b7-test';

    /** Spec 378: the host the request is sent to; null = the site's own address. */
    private ?string $host = null;

    protected function send(string $method, string $uri, array $headers = [], string $content = '', array $server = []): TestResponse
    {
        $request = \Illuminate\Http\Request::create(($this->host ?? self::HOSTS[$this->site]) . $uri, $method, [], [], [], $server, $content);
        foreach ($headers as $name => $value) $request->headers->set($name, $value);
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return TestResponse::fromBaseResponse($response, $request);
    }

    /** Spec 378: a read of incepxion, sent to its address and signed with its own secret. */
    private function readIncepxion(string $route, string $query): TestResponse
    {
        $this->host = self::HOSTS['incepxion'];
        try {
            return $this->read($route, $query, ['secret' => self::IX_SECRET]);
        } finally {
            $this->host = null;
        }
    }

    private function seedReplies(): void
    {
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        $this->page('Shop X', '3001');
        foreach ([1001 => 'from L', 2001 => 'from I', 3001 => 'from X'] as $id => $text) {
            $this->reply(['page_id' => $id, 'content' => json_encode([['type' => 'text', 'text' => $text]])]);
        }
    }

    /** Spec 378 review fix 4: incepxion's own actors row (company.incepxion.site_read.actors). */
    private function ixActors(string $value): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => 'company.incepxion.site_read.actors'], ['value' => $value]);
    }

    private function twoCompanies(): void
    {
        config(['company.default' => 'likha', 'company.rows' => true]);
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_12_10_368000_seed_company_rows.php']]);
        Company::flush();
        ActiveCompanies::activate('incepxion');
        foreach (['services.forbeast_site.key' => 'fbs_ix', 'services.forbeast_site.secret' => self::IX_SECRET] as $key => $value) {
            DB::table('app_settings')->updateOrInsert(['key' => \App\Support\CompanyConfig::rowKey($key, 'incepxion')],
                ['value' => \Illuminate\Support\Facades\Crypt::encryptString($value)]);
        }
        $this->ixActors('forbeast:42'); // spec 378 review fix 4: incepxion's reads are allowed by its own actors row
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

        $this->assertSame(['incepxion', ['from I']], $this->answer($this->readIncepxion('replies', 'company=incepxion&date=2026-12-05')));
        $this->assertError($this->read('replies', 'company=incepxion&date=2026-12-05'), 404, 'company'); // spec 378: likha's secret
        $this->assertSame(['likha', ['from L']], $this->answer($this->read('replies', 'company=likha&date=2026-12-05')));
        $this->assertSame(['likha', ['from L']], $this->answer($this->read('replies', 'date=2026-12-05')), 'no name: the site\'s company');
        $this->assertSame('likha', Company::current(), 'the company is restored after the read');

        $this->assertError($this->read('replies', 'company=nobody&date=2026-12-05'), 404, 'company');
        $this->assertSame('incepxion', json_decode($this->readIncepxion('nav', 'company=incepxion')->assertOk()->getContent(), true)['site'], 'the reads never see the parameter');
    }

    public function test_368d_b7_a_page_list_names_the_company_of_its_pages(): void
    {
        $this->seedReplies();
        $this->twoCompanies();
        $this->actors('forbeast:*');
        $this->ixActors('forbeast:*');

        $this->assertSame(['incepxion', ['from I']], $this->answer($this->readIncepxion('replies', 'date=2026-12-05&pages=2001')));
        $this->assertError($this->read('replies', 'date=2026-12-05&pages=2001'), 404, 'company'); // spec 378: likha's secret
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
