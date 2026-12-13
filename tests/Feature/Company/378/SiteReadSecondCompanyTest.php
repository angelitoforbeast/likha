<?php

namespace Tests\Feature\Company\S378;

use App\Support\Company;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Tests\Feature\SiteRead\SiteReadTestCase;

require_once __DIR__ . '/SecondCompany.php';

/**
 * Spec 378 item 1: Forbeast's signed reads (/api/gateway/site/reads/...) on the Incepxion server with Likha as the second
 * company. The request host picks the company whose secret is checked (else every active company's); the read is that
 * company's: the 368d B7 rules (companyOf) still apply, and a read that resolves to another company is 404 `company`.
 * Shop L (page id 1001) is Likha's, Shop I (2001) Incepxion's.
 */
class SiteReadSecondCompanyTest extends SiteReadTestCase
{
    use SecondCompany;

    /** The host the request is sent to; null = the site's own address (the base case's HOSTS). */
    private ?string $host = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->onSite('incepxion'); // APP_URL https://incepxion.pro; the base case's SECRET / OTHER_SECRET are its env secrets
        $this->likhaOnIncepxion();
        $this->likhaActors('forbeast:42'); // review fix 4: Likha's reads are allowed by its own actors row
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        $this->tagPage('Shop L', 'likha');
        $this->tagPage('Shop I', 'incepxion');
        foreach ([1001 => 'from L', 2001 => 'from I'] as $id => $text) {
            $this->reply(['page_id' => $id, 'content' => json_encode([['type' => 'text', 'text' => $text]])]);
        }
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

    /** [site of the envelope, reply texts] of a successful read. */
    private function answer(TestResponse $r): array
    {
        $r->assertOk();
        $j = json_decode($r->getContent(), true);
        $texts = array_column($j['data']['rows'], 'text');
        sort($texts);

        return [$j['site'], $texts];
    }

    public function test_378_1_likha_reads_on_its_own_address_with_its_own_secret(): void
    {
        $this->host = 'https://likhaaitech.com';

        $this->assertSame(['likha', ['from L']], $this->answer($this->read('replies', 'date=2026-12-05', ['secret' => self::$likhaSecret])));
        $this->assertSame(['likha', ['from L']], $this->answer($this->read('replies', 'company=likha&date=2026-12-05', ['secret' => self::$likhaSecret])));
        $this->actors('forbeast:*');
        $this->likhaActors('forbeast:*');
        $this->assertSame(['likha', ['from L']], $this->answer($this->read('replies', 'date=2026-12-05&pages=1001', ['secret' => self::$likhaSecret])));
        $this->assertSame('incepxion', Company::current(), 'the company is restored after the read');
    }

    public function test_378_1_the_default_company_reads_as_before_on_its_own_address(): void
    {
        $this->assertSame(['incepxion', ['from I']], $this->answer($this->read('replies', 'date=2026-12-05')));
    }

    public function test_378_1_a_host_of_no_company_tries_every_active_company(): void
    {
        $this->host = 'https://47.130.227.170';

        $this->assertSame(['likha', ['from L']], $this->answer($this->read('replies', 'date=2026-12-05', ['secret' => self::$likhaSecret])));
        $this->assertSame(['incepxion', ['from I']], $this->answer($this->read('replies', 'date=2026-12-05')));
    }

    public function test_378_1_one_companys_secret_never_reads_another_companys_data(): void
    {
        // The host names the company: only its own secret is checked.
        $this->host = 'https://incepxion.pro';
        $this->assertError($this->read('replies', 'date=2026-12-05', ['secret' => self::$likhaSecret]), 401, 'refused');
        $this->host = 'https://likhaaitech.com';
        $this->assertError($this->read('replies', 'date=2026-12-05'), 401, 'refused');

        // The right secret naming the other company, by parameter or by Page list (368d B7 still picks, the signer must own it).
        $this->assertError($this->read('replies', 'company=incepxion&date=2026-12-05', ['secret' => self::$likhaSecret]), 404, 'company');
        $this->host = 'https://incepxion.pro';
        $this->assertError($this->read('replies', 'company=likha&date=2026-12-05'), 404, 'company');
        $this->actors('forbeast:*');
        $this->assertError($this->read('replies', 'date=2026-12-05&pages=1001'), 404, 'company');
        $this->host = 'https://47.130.227.170';
        $this->assertError($this->read('replies', 'date=2026-12-05&pages=2001', ['secret' => self::$likhaSecret]), 404, 'company');
    }

    /** Likha's own actors row (company.likha.site_read.actors); null removes it. */
    private function likhaActors(?string $value): void
    {
        \Illuminate\Support\Facades\DB::table('app_settings')->where('key', 'company.likha.site_read.actors')->delete();
        if ($value !== null) \Illuminate\Support\Facades\DB::table('app_settings')->insert(['key' => 'company.likha.site_read.actors', 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Review fix 4: the actor allowlist is the signing company's own row, read after the signature. */
    public function test_378_1_the_actor_allowlist_is_the_signing_companys_own(): void
    {
        $this->host = 'https://47.130.227.170'; // no company by host: the signature names it
        $this->likhaActors('forbeast:43');

        $this->assertSame(['likha', ['from L']], $this->answer($this->read('replies', 'date=2026-12-05', ['secret' => self::$likhaSecret, 'actor' => '43'])));
        $this->assertError($this->read('replies', 'date=2026-12-05', ['secret' => self::$likhaSecret, 'actor' => '42']), 403, 'actor');
        // Incepxion's row (the plain site_read.actors, as today) lists 42 only.
        $this->assertSame(['incepxion', ['from I']], $this->answer($this->read('replies', 'date=2026-12-05', ['actor' => '42'])));
        $this->assertError($this->read('replies', 'date=2026-12-05', ['actor' => '43']), 403, 'actor');

        // Likha without its own row: its reads are off (never Incepxion's list); Incepxion's are not affected.
        $this->likhaActors(null);
        $this->assertError($this->read('replies', 'date=2026-12-05', ['secret' => self::$likhaSecret, 'actor' => '42']), 404, 'not_enabled');
        $this->assertSame(['incepxion', ['from I']], $this->answer($this->read('replies', 'date=2026-12-05', ['actor' => '42'])));
        // Likha's row malformed: its reads only are unavailable.
        $this->likhaActors('forbeast:4x');
        $this->assertError($this->read('replies', 'date=2026-12-05', ['secret' => self::$likhaSecret, 'actor' => '42']), 503, 'unavailable');
        $this->assertSame(['incepxion', ['from I']], $this->answer($this->read('replies', 'date=2026-12-05', ['actor' => '42'])));
    }
}
