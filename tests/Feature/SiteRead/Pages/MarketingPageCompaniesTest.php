<?php

namespace Tests\Feature\SiteRead\Pages;

use App\Support\Company;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Company\S378\SecondCompany;

require_once __DIR__ . '/../../Company/378/SecondCompany.php';

/**
 * Spec 396 S-396.1 "other company's data never returned": the Incepxion server with Likha as its second company (spec
 * 378). Shop A is Likha's, Shop B Incepxion's; person 601 is Likha's CEO, 501 Incepxion's. A read signed for Likha
 * answers Likha's rows only, for a Likha person only; Incepxion's the same the other way.
 */
class MarketingPageCompaniesTest extends MarketingPagesTestCase
{
    use SecondCompany;

    private const LIKHA_CEO = 601;

    private ?string $host = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->onSite('incepxion');
        $this->likhaOnIncepxion();
        DB::table('app_settings')->insert(['key' => 'company.likha.site_read.actors', 'value' => 'forbeast:42', 'created_at' => now(), 'updated_at' => now()]);
        $this->tagPage('Shop A', 'likha');
        $this->tagPage('Shop B', 'incepxion');
        DB::table('users')->insert(['id' => self::LIKHA_CEO, 'name' => 'Likha CEO', 'email' => 'l601@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('employee_profiles')->insert(['user_id' => self::LIKHA_CEO, 'name' => 'Likha CEO', 'role' => 'CEO', 'status' => 'Active']);
        DB::table('app_settings')->insert(['key' => Company::USER_PREFIX . self::LIKHA_CEO, 'value' => 'likha', 'created_at' => now(), 'updated_at' => now()]);
        Company::flush();
    }

    protected function send(string $method, string $uri, array $headers = [], string $content = '', array $server = []): TestResponse
    {
        $request = Request::create(($this->host ?? self::HOSTS[$this->site]) . $uri, $method, [], [], [], $server, $content);
        foreach ($headers as $name => $value) $request->headers->set($name, $value);
        $kernel = $this->app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return TestResponse::fromBaseResponse($response, $request);
    }

    public static function keys(): array
    {
        return [
            'daily output' => ['ads_daily_output', ''],
            'daily output Dec 4' => ['ads_daily_output', 'day=2026-12-04'],
            'hourly Dec 4' => ['cpp_hourly', 'date=2026-12-04'],
            'hourly totals' => ['cpp_hourly_totals', ''],
            'retrieve' => ['retrieve', 'date_from=2026-12-04&date_to=2026-12-05'],
        ];
    }

    #[DataProvider('keys')]
    public function test_S_396_1_each_company_reads_its_own_pages_only(string $key, string $query): void
    {
        $this->host = 'https://likhaaitech.com';
        $likha = $this->pageRead($key, $query, self::LIKHA_CEO, ['secret' => self::$likhaSecret]);
        $likha->assertOk();
        $this->assertSame($key, $likha->json('key')); // spec 398: the 393 envelope has no site field; the host and secret chose Likha
        $this->assertStringNotContainsString('Shop B', $likha->getContent());
        $this->assertStringNotContainsString('Ben Psid', $likha->getContent());
        $this->assertSame('incepxion', Company::current(), 'the company is put back after the read');

        $this->host = null;
        $ixp = $this->pageRead($key, $query, self::CEO);
        $ixp->assertOk();
        $this->assertSame($key, $ixp->json('key'));
        $this->assertStringNotContainsString('Shop A', $ixp->getContent());
        $this->assertStringNotContainsString('Lia Nobody', $ixp->getContent());
    }

    public function test_S_396_1_a_person_of_the_other_company_is_refused(): void
    {
        $this->host = 'https://likhaaitech.com';
        $this->assertError($this->pageRead('retrieve', '', self::CEO, ['secret' => self::$likhaSecret]), 403, 'actor');

        $this->host = null;
        $this->assertError($this->pageRead('retrieve', '', self::LIKHA_CEO), 403, 'actor');
    }

    public function test_S_396_2_the_export_link_keeps_its_company(): void
    {
        $this->host = 'https://likhaaitech.com';
        $url = $this->pageRead('retrieve_export', 'date_from=2026-12-04&date_to=2026-12-05', self::LIKHA_CEO, ['secret' => self::$likhaSecret])->assertOk()->json('data.url'); // spec 398: the 393 envelope

        $this->host = 'https://incepxion.pro';
        $r = $this->send('GET', (string) parse_url($url, PHP_URL_PATH));
        $r->assertOk();
        $this->assertSame(['Cara Today', 'Lia Nobody'], array_column($r->json('rows'), 'full_name'));
    }
}
