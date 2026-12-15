<?php

namespace Tests\Feature\Google391;

use App\Models\User;
use App\Services\GoogleSignIn\GoogleSignIn;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\SiteIdentity\SiteIdentityTestCase;

require_once __DIR__ . '/../SiteIdentity/SiteIdentityTestCase.php';

/**
 * Spec 391 tests: the 379 setup (Incepxion the server's company at https://incepxion.pro, Likha the second company,
 * active, at https://likhaaitech.com; the identity switch on) plus the 391 migration and test-only Google keys. Google is
 * faked: the token endpoint answers an ID token and tokeninfo answers its claims; any other request fails the test.
 */
abstract class Google391TestCase extends SiteIdentityTestCase
{
    protected const CLIENT_ID = 'test-client-391.apps.googleusercontent.com';
    protected const LIKHA = 'https://likhaaitech.com';
    protected const INCEPXION = 'https://incepxion.pro';

    /** What the faked tokeninfo answered last, and the token requests seen. */
    protected array $tokenRequests = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_12_16_391000_add_google_email_columns_to_users.php'], '--force' => true]);
        $this->googleOn(true);
        $this->registerGoogleFake();
    }

    protected function googleOn(bool $on): void
    {
        config(['services.google_signin.client_id' => $on ? self::CLIENT_ID : '', 'services.google_signin.client_secret' => $on ? 'test-secret-391' : '']);
    }

    /** Claims of a good ID token for $sub / $email; $over replaces or (null) removes claims. */
    protected function claims(string $sub, ?string $email, string $nonce, array $over = []): array
    {
        $c = ['iss' => 'https://accounts.google.com', 'aud' => self::CLIENT_ID, 'sub' => $sub, 'email' => $email,
            'email_verified' => 'true', 'exp' => (string) (now()->getTimestamp() + 3600), 'iat' => (string) now()->getTimestamp(), 'nonce' => $nonce];
        foreach ($over as $k => $v) {
            if ($v === null) unset($c[$k]);
            else $c[$k] = $v;
        }

        return $c;
    }

    /** Starts a round trip on $host and returns [state, nonce, the Google URL's query]. */
    protected function startTrip(string $host, string $method = 'GET', string $path = '/auth/google/redirect'): array
    {
        $r = $method === 'GET' ? $this->get($host . $path) : $this->post($host . $path);
        $r->assertRedirect();
        $url = (string) $r->headers->get('Location');
        $this->assertStringStartsWith(GoogleSignIn::AUTHORISE_URL . '?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        return [$q['state'], $q['nonce'], $q];
    }

    /** What the faked Google answers next: the claims, the token endpoint's status and tokeninfo's status. */
    private array $google = ['claims' => [], 'token' => 200, 'info' => 200];

    /** Fakes Google for the next callback (one fake for the whole test reads these answers). */
    protected function fakeGoogle(array $claims, int $tokenStatus = 200, int $infoStatus = 200): void
    {
        $this->tokenRequests = [];
        $this->google = ['claims' => $claims, 'token' => $tokenStatus, 'info' => $infoStatus];
    }

    private function registerGoogleFake(): void
    {
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            ['claims' => $claims, 'token' => $tokenStatus, 'info' => $infoStatus] = $this->google;
            // tokeninfo first: its address starts with the token endpoint's.
            if (str_starts_with($request->url(), GoogleSignIn::TOKENINFO_URL)) return Http::response($claims, $infoStatus);
            if (str_starts_with($request->url(), GoogleSignIn::TOKEN_URL)) {
                $this->tokenRequests[] = $request->data();

                return Http::response($tokenStatus === 200 ? ['id_token' => 'header.' . rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=') . '.sig', 'access_token' => 'x'] : ['error' => 'invalid_grant'], $tokenStatus);
            }

            return Http::response('unexpected', 599);
        });
    }

    /**
     * A whole Google sign-in on $host as the Google account ($sub, $email). $over changes the claims; $o: 'state' (send
     * another state), 'host_back' (come back on another host).
     */
    protected function googleSignIn(string $host, string $sub, ?string $email, array $over = [], array $o = []): TestResponse
    {
        [$state, $nonce] = $this->startTrip($host);
        $this->fakeGoogle($this->claims($sub, $email, $nonce, $over));

        return $this->get(($o['host_back'] ?? $host) . '/auth/google/callback?' . http_build_query(['state' => $o['state'] ?? $state, 'code' => 'code-391']));
    }


    // ---- The org chart through the identity API (as the spec 389 tests build it) ----

    protected function chartVersion(string $co): int
    {
        return (int) \Illuminate\Support\Facades\DB::table('app_settings')->where('key', "company.{$co}.org_chart_version")->value('value');
    }

    protected function chartWrite(User $actor, string $method, string $path, array $body): TestResponse
    {
        return $this->api($method, $path, $body + ['version' => $this->chartVersion(\App\Support\Company::ofUser($actor))], $actor);
    }

    /** A new box (title, parent) holding $person; returns its id. */
    protected function seat(User $ceo, string $title, ?User $person, ?string $parent = null): string
    {
        $this->chartWrite($ceo, 'POST', 'chart/boxes', ['title' => $title, 'parent_id' => $parent, 'add_key' => bin2hex(random_bytes(16))])->assertOk();
        $boxes = json_decode((string) \Illuminate\Support\Facades\DB::table('app_settings')->where('key', 'company.' . \App\Support\Company::ofUser($ceo) . '.org_chart')->value('value'), true)['boxes'];
        $id = end($boxes)['id'];
        if ($person) $this->chartWrite($ceo, 'PATCH', "chart/boxes/{$id}", ['user_id' => $person->id])->assertOk();

        return $id;
    }
    protected function signOut(): void
    {
        Auth::logout();
        Auth::forgetGuards();
        $this->app['session']->driver()->flush();
    }

    protected function row(User|int $u): object
    {
        return \Illuminate\Support\Facades\DB::table('users')->where('id', $u instanceof User ? $u->id : $u)->first();
    }
}
