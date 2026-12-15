<?php

namespace Tests\Feature\SiteReads\Shipping397;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\SiteRead\SiteReadTestCase;

require_once __DIR__ . '/../../SiteRead/SiteReadTestCase.php';

/**
 * Spec 397: signed page reads and exports in the shipping tests, signed with the spec 357 tests' own independent
 * signer (SiteReadTestCase::signature), sent through the HTTP kernel with the raw URI as given. One company (likha) on
 * https://likhaaitech.com; the read API is on for forbeast:42.
 */
trait SignsPageReads
{
    private int $seq = 0;

    protected function readApiOn(): void
    {
        config(['app.url' => 'https://likhaaitech.com', 'services.forbeast_site.key' => 'fbs_test', 'services.forbeast_site.secret' => 'test-root-secret',
            'services.gateway.url' => 'https://gateway.test']);
        DB::table('app_settings')->where('key', 'site_read.actors')->delete();
        DB::table('app_settings')->insert(['key' => 'site_read.actors', 'value' => 'forbeast:42', 'created_at' => now(), 'updated_at' => now()]);
        \App\Support\Company::flush();
    }

    /** A person of the site with a role (and an active or inactive profile); their id. */
    protected function person(string $role, string $status = 'Active'): int
    {
        static $n = 0;
        $n++;
        $user = \App\Models\User::create(['name' => "Reader {$n}", 'email' => "reader{$n}@example.test", 'password' => 'secret-password']);
        $user->employeeProfile()->update(['role' => $role, 'status' => $status]);

        return (int) $user->id;
    }

    /** Shows $path to $role in the site menu (nav-settings), as /owner/nav-settings saves it. */
    protected function menuShows(string $path, string $role): void
    {
        $id = DB::table('nav_links')->where('route_url', $path)->value('id');
        if ($id === null) {
            $id = DB::table('nav_links')->insertGetId(['key' => 't397' . md5($path), 'label' => $path, 'route_url' => $path, 'is_active' => 1, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('nav_link_role_visibility')->updateOrInsert(['nav_link_id' => $id, 'role' => $role], ['is_visible' => 1]);
    }

    protected function pageRead(string $kind, string $key, string $query, array $o = []): TestResponse
    {
        $path = '/api/gateway/site/reads/' . $kind . '/' . $key;
        $ts = (string) now()->getTimestamp();
        $nonce = md5('n' . (++$this->seq) . $this->name());
        $sig = SiteReadTestCase::signature('test-root-secret', $o['signed_path'] ?? $path, $query, $ts, $nonce, '42');
        $request = Request::create('https://likhaaitech.com' . $path . ($query === '' ? '' : '?' . $query), 'GET');
        foreach (['X-Site-Read-Version' => '1', 'X-Site-Read-Timestamp' => $ts, 'X-Site-Read-Nonce' => $nonce, 'X-Site-Read-Actor' => '42',
                  'X-Site-Read-Signature' => 'v1=' . $sig] as $h => $v) {
            $request->headers->set($h, $v);
        }
        // A signed read is a new request with no signed-in user (the tests' actingAs must not leak into it).
        auth()->forgetGuards();
        $kernel = $this->app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return TestResponse::fromBaseResponse($response, $request);
    }

    /** The decoded answer of a page read; the envelope is checked. */
    protected function pageData(TestResponse $r, string $key): array
    {
        $r->assertOk();
        $this->assertSame('application/json', $r->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $j = json_decode($r->getContent(), true);
        $this->assertSame(['key', 'built_at', 'data', 'meta'], array_keys($j));
        $this->assertSame($key, $j['key']);

        return $j;
    }

    protected function assertRefused(TestResponse $r, int $status, string $code): void
    {
        $r->assertStatus($status);
        $this->assertSame(['v' => 1, 'error' => $code], json_decode($r->getContent(), true));
    }
}
