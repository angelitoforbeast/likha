<?php

namespace Tests\Feature\Google391;

use App\Services\GoogleSignIn\GoogleSignIn;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/Google391TestCase.php';

/** Spec 391 S-391.A.1: the button and the routes follow the two keys, on both hosts. */
class GoogleButtonTest extends Google391TestCase
{
    public static function hosts(): array
    {
        return ['incepxion.pro' => [self::INCEPXION], 'likhaaitech.com' => [self::LIKHA]];
    }

    #[DataProvider('hosts')]
    public function test_A_1_not_configured_no_button_and_every_google_route_is_404(string $host): void
    {
        foreach ([['', ''], [self::CLIENT_ID, ''], ['', 'secret']] as [$id, $secret]) {
            config(['services.google_signin.client_id' => $id, 'services.google_signin.client_secret' => $secret]);
            $html = $this->get($host . '/login')->assertOk()->getContent();
            $this->assertStringNotContainsString('Sign in with Google', $html);
            $this->assertStringNotContainsString('/auth/google', $html);
            $this->get($host . '/auth/google/redirect')->assertNotFound();
            $this->get($host . '/auth/google/callback?state=x&code=y')->assertNotFound();
            $this->post($host . '/auth/google/link')->assertNotFound();
            $this->post($host . '/auth/google/unlink')->assertNotFound();
        }
        // The password form is unchanged.
        $this->assertStringContainsString('name="password"', $html);
    }

    #[DataProvider('hosts')]
    public function test_A_1_configured_the_button_is_shown_and_starts_a_round_trip_for_this_host(string $host): void
    {
        $html = $this->get($host . '/login')->assertOk()->getContent();
        $this->assertStringContainsString('Sign in with Google', $html);
        $this->assertStringContainsString($host . '/auth/google/redirect', $html);

        [$state, $nonce, $q] = $this->startTrip($host);
        $this->assertSame(self::CLIENT_ID, $q['client_id']);
        $this->assertSame($host . '/auth/google/callback', $q['redirect_uri']);
        $this->assertSame('code', $q['response_type']);
        $this->assertSame('openid email', $q['scope']);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame(40, strlen($state));
        $this->assertSame(40, strlen($nonce));
        $stored = session(GoogleSignIn::SESSION_KEY);
        $this->assertSame(GoogleSignIn::challenge($stored['verifier']), $q['code_challenge']);
        $this->assertArrayNotHasKey('client_secret', $q);
    }

    public function test_A_1_a_host_that_is_not_one_of_the_apps_gets_no_round_trip(): void
    {
        $this->get('https://evil.example/auth/google/redirect')->assertNotFound();
        $this->assertNull(session(GoogleSignIn::SESSION_KEY));
    }
}
