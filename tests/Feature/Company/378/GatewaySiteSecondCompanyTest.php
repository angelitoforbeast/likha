<?php

namespace Tests\Feature\Company\S378;

use App\Services\Chatbot\PageTransfers;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/SecondCompany.php';

/**
 * Spec 378 item 1: Forbeast's signed page calls (/api/gateway/site/pages/{id}/...) on a server with two companies. The
 * request host picks the company whose site secret is checked (else every active company's), the call runs as the
 * company that signed, and one company's secret never reaches another company's page. Shop L (1001) is Likha's, Shop I
 * (2001) Incepxion's. PageTransfers is a spy that records the company each call ran as.
 */
class GatewaySiteSecondCompanyTest extends ChatblastTestCase
{
    use SecondCompany;

    private const INCEPXION_SECRET = 'incepxion-env-site-secret-378-test';

    /** @var array<int, string> the company each activate() ran as */
    private array $ranAs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        config(['services.gateway.url' => 'https://forbeast.example.test/api', 'services.forbeast_site.key' => 'fbs_incepxion',
            'services.forbeast_site.secret' => self::INCEPXION_SECRET, 'services.incepxionbot.url' => 'https://incepxionbot.example.test/api']);
        $this->likhaOnIncepxion();
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        $this->tagPage('Shop L', 'likha');
        $this->tagPage('Shop I', 'incepxion');
        $ranAs = &$this->ranAs;
        $this->mock(PageTransfers::class, function ($m) use (&$ranAs) {
            $m->shouldReceive('activate')->andReturnUsing(function () use (&$ranAs) {
                $ranAs[] = Company::current();

                return ['http' => 200, 'body' => ['ok' => true]];
            });
        });
    }

    private function activate(string $host, string $pageId, string $secret)
    {
        $raw = json_encode(['ok' => true]);
        $ts = time();

        return $this->call('POST', 'https://' . $host . '/api/gateway/site/pages/' . $pageId . '/activate', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_GATEWAY_TIMESTAMP' => (string) $ts, 'HTTP_X_GATEWAY_TRANSFER' => '77',
            'HTTP_X_GATEWAY_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $ts . '.' . $raw, $secret),
        ], $raw);
    }

    public function test_378_1_likhas_own_secret_on_likhas_address_runs_as_likha(): void
    {
        $this->activate('likhaaitech.com', '1001', self::$likhaSecret)->assertOk();
        $this->activate('www.likhaaitech.com', '1001', self::$likhaIxbSecret)->assertOk(); // the incepxionbot gateway, www. host

        $this->assertSame(['likha', 'likha'], $this->ranAs);
        $this->assertSame('incepxion', Company::current(), 'the company is restored after the call');
    }

    public function test_378_1_the_default_company_on_its_own_address_runs_as_before(): void
    {
        $this->activate('incepxion.pro', '2001', self::INCEPXION_SECRET)->assertOk();

        $this->assertSame(['incepxion'], $this->ranAs);
    }

    public function test_378_1_a_host_of_no_company_tries_every_active_company(): void
    {
        $this->activate('47.130.227.170', '1001', self::$likhaSecret)->assertOk();
        $this->activate('47.130.227.170', '2001', self::INCEPXION_SECRET)->assertOk();

        $this->assertSame(['likha', 'incepxion'], $this->ranAs);
    }

    public function test_378_1_one_companys_secret_never_reaches_another_company(): void
    {
        // The host names the company: only its own secret is checked.
        $this->activate('incepxion.pro', '1001', self::$likhaSecret)->assertStatus(401)->assertJson(['error' => 'bad_signature']);
        $this->activate('likhaaitech.com', '2001', self::INCEPXION_SECRET)->assertStatus(401)->assertJson(['error' => 'bad_signature']);
        // The right host and secret, another company's page.
        $this->activate('likhaaitech.com', '2001', self::$likhaSecret)->assertStatus(404)->assertJson(['error' => 'unknown_page']);
        $this->activate('incepxion.pro', '1001', self::INCEPXION_SECRET)->assertStatus(404)->assertJson(['error' => 'unknown_page']);
        // No host: the matching company, still only its own pages.
        $this->activate('47.130.227.170', '2001', self::$likhaSecret)->assertStatus(404)->assertJson(['error' => 'unknown_page']);
        // A page of no company (D9) belongs to neither.
        $this->page('Shop X', '3001');
        $this->activate('likhaaitech.com', '3001', self::$likhaSecret)->assertStatus(404)->assertJson(['error' => 'unknown_page']);

        $this->assertSame([], $this->ranAs);
    }

    public function test_378_1_a_secret_two_companies_share_is_refused_without_a_host(): void
    {
        $this->credentialOf('likha', 'services.forbeast_site.secret', self::INCEPXION_SECRET);

        $this->activate('47.130.227.170', '1001', self::INCEPXION_SECRET)->assertStatus(401);
        $this->activate('likhaaitech.com', '1001', self::INCEPXION_SECRET)->assertOk(); // the host still decides

        $this->assertSame(['likha'], $this->ranAs);
    }

    private function credentialOf(string $co, string $key, string $value): void
    {
        \Illuminate\Support\Facades\DB::table('app_settings')->updateOrInsert(['key' => \App\Support\CompanyConfig::rowKey($key, $co)],
            ['value' => \Illuminate\Support\Facades\Crypt::encryptString($value)]);
        Company::flush();
    }
}
