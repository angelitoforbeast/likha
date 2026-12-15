<?php

namespace Tests\Feature\SiteRead\Pages;

require_once __DIR__ . '/../../Company/368b/B/SliceBTestCase.php';
require_once __DIR__ . '/OrderPagesData.php';

use App\Models\User;
use App\Support\Company;
use App\Support\CompanyConfig;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Company\Slice368bB\SliceBTestCase;
use Tests\Feature\SiteRead\SiteReadTestCase;

/**
 * Spec 393: base of the page read tests. The SliceB database (every migration on sqlite, two companies: likha, the server's
 * default, with Shop L and Shop M; incepxion with Shop I) and the order pages' made-up rows (OrderPagesData). The read API
 * is on for forbeast:42 for both companies, each with its own secret. Requests are signed with SiteReadTestCase's own
 * signer (written apart from the app's). The clock is 2026-12-12 10:00 Manila.
 */
abstract class PageReadTestCase extends SliceBTestCase
{
    use OrderPagesData;

    protected const SECRET = 'test-root-secret';
    protected const INCEPXION_SECRET = 'incepxion-own-site-secret-393-test';
    protected const HOSTS = ['likha' => 'https://likhaaitech.com', 'incepxion' => 'https://incepxion.pro'];

    protected User $ceo;
    private int $nonceSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-12 10:00:00', 'Asia/Manila'));
        config([
            'app.url' => self::HOSTS['likha'],
            'services.gateway.url' => 'https://gateway.test', 'services.forbeast_site.key' => 'fbs_test', 'services.forbeast_site.secret' => self::SECRET,
            'services.incepxionbot.url' => 'https://incepxionbot.test', 'services.incepxionbot.site_key' => '', 'services.incepxionbot.site_secret' => '',
        ]);
        $this->orderPagesData();
        foreach (['site_read.actors' => 'forbeast:42', 'company.incepxion.site_read.actors' => 'forbeast:42'] as $key => $value) {
            DB::table('app_settings')->updateOrInsert(['key' => $key], ['value' => $value]);
        }
        foreach (['company.likha.url' => self::HOSTS['likha'], 'company.incepxion.url' => self::HOSTS['incepxion']] as $key => $value) {
            DB::table('app_settings')->updateOrInsert(['key' => $key], ['value' => $value]);
        }
        foreach (['services.forbeast_site.key' => 'fbs_incepxion', 'services.forbeast_site.secret' => self::INCEPXION_SECRET] as $key => $value) {
            DB::table('app_settings')->updateOrInsert(['key' => CompanyConfig::rowKey($key, 'incepxion')],
                ['value' => CompanyConfig::secret($key) ? Crypt::encryptString($value) : $value]);
        }
        Company::flush();
        $this->ceo = $this->userOf('likha');
    }

    protected function nonce(): string
    {
        return md5('nonce-' . (++$this->nonceSeq) . '-' . $this->name());
    }

    /**
     * A signed page read. $o: site (likha|incepxion), secret, actor, path (signed), uri_path (sent), method (sent),
     * ip, user (site_user; false = none).
     */
    protected function pageRead(string $key, string $query = '', array $o = []): TestResponse
    {
        $site = $o['site'] ?? 'likha';
        if (!array_key_exists('user', $o)) $o['user'] = $this->ceo->id;
        if ($o['user'] !== false) $query = ltrim($query . '&site_user=' . $o['user'], '&');
        $path = $o['path'] ?? '/api/gateway/site/reads/page/' . $key;
        $ts = (string) now()->getTimestamp();
        $nonce = $this->nonce();
        $actor = (string) ($o['actor'] ?? '42');
        $secret = $o['secret'] ?? ($site === 'likha' ? self::SECRET : self::INCEPXION_SECRET);
        $sig = SiteReadTestCase::signature($secret, $path, $query, $ts, $nonce, $actor);
        $uri = ($o['uri_path'] ?? '/api/gateway/site/reads/page/' . $key) . ($query === '' ? '' : '?' . $query);
        $request = Request::create(self::HOSTS[$site] . $uri, $o['method'] ?? 'GET', [], [], [], ['REMOTE_ADDR' => $o['ip'] ?? '10.0.0.1']);
        foreach (['X-Site-Read-Version' => '1', 'X-Site-Read-Timestamp' => $ts, 'X-Site-Read-Nonce' => $nonce, 'X-Site-Read-Actor' => $actor,
            'X-Site-Read-Signature' => 'v1=' . $sig] as $name => $value) {
            $request->headers->set($name, $value);
        }
        $kernel = $this->app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        Company::flush();

        return TestResponse::fromBaseResponse($response, $request);
    }

    /** The decoded answer of a read that succeeded: {key, built_at, data, meta}. */
    protected function okPage(TestResponse $r, string $key): array
    {
        $r->assertOk();
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $this->assertStringStartsWith('application/json', (string) $r->headers->get('Content-Type'));
        $j = json_decode($r->getContent(), true);
        $this->assertSame(['key', 'built_at', 'data', 'meta'], array_keys($j), $r->getContent());
        $this->assertSame($key, $j['key']);
        $this->assertSame('2026-12-12T10:00:00+08:00', $j['built_at']);
        $this->assertSame(['rows', 'capped'], array_keys($j['meta']));

        return $j;
    }

    protected function assertPageError(TestResponse $r, int $status, string $code): void
    {
        $r->assertStatus($status);
        $this->assertSame(['v' => 1, 'error' => $code], json_decode($r->getContent(), true), $r->getContent());
    }
}
