<?php

namespace Tests\Feature\Google391;

use App\Listeners\RefuseRememberedLoginUnlessCeo;
use App\Services\GoogleSignIn\GmailRefused;
use App\Services\GoogleSignIn\GoogleSignIn;
use App\Support\Company;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;

require_once __DIR__ . '/Google391TestCase.php';

/** Spec 391 S-391.A.2: who a Google sign-in lets in, on which host, and every refusal. */
class GoogleSignInTest extends Google391TestCase
{
    private const SUB = '110000000000000000391';

    private function refused($r, string $message): void
    {
        $r->assertRedirect('/login');
        $r->assertSessionHasErrors(['email' => $message]);
        $this->assertGuest();
    }

    public function test_A_2_a_linked_subject_signs_in_and_lands_home_as_a_password_sign_in_does(): void
    {
        $m = $this->person('likha', 'Marketing', 'mara@example.test');
        DB::table('users')->where('id', $m->id)->update(['google_subject' => self::SUB, 'google_email' => 'mara.g@gmail.com']);

        $r = $this->googleSignIn(self::LIKHA, self::SUB, 'mara.g@gmail.com');
        $r->assertRedirect('/');
        $this->assertAuthenticatedAs($m);
        $this->assertNull($r->getCookie(Auth::guard()->getRecallerName()), 'no 30-day remember for staff');
        $this->assertNull(session(GoogleSignIn::SESSION_KEY), 'the round trip is used once');
    }

    public function test_A_2_a_ceo_gets_the_same_30_day_remember_as_at_password_login(): void
    {
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        DB::table('users')->where('id', $ceo->id)->update(['google_subject' => self::SUB]);

        $r = $this->googleSignIn(self::LIKHA, self::SUB, 'boss@gmail.com');
        $r->assertRedirect('/');
        $this->assertAuthenticatedAs($ceo);
        $this->assertNotNull($r->getCookie(Auth::guard()->getRecallerName()));
        $this->assertNotNull($r->getCookie(RefuseRememberedLoginUnlessCeo::SINCE_COOKIE));
    }

    public function test_A_2_an_unlinked_account_whose_email_is_the_gmail_links_on_its_first_sign_in(): void
    {
        $m = $this->person('likha', 'Marketing', 'Mara.Likha@Gmail.com');
        Log::spy();

        $this->googleSignIn(self::LIKHA, self::SUB, 'mara.likha@gmail.com')->assertRedirect('/');
        $this->assertAuthenticatedAs($m);
        $row = $this->row($m);
        $this->assertSame(self::SUB, $row->google_subject);
        $this->assertSame('mara.likha@gmail.com', $row->google_email);
        Log::shouldHaveReceived('info')->with('GMAIL_LINK_CHANGE', Mockery::on(fn ($c) => $c['user'] === $m->id && $c['action'] === 'first_sign_in'
            && $c['actor'] === null && $c['old'] === null && $c['new'] === 'linked ma•••@gmail.com' && !str_contains(json_encode($c), 'mara.likha')));

        // The next sign-in goes by the subject, even after the account's email changes.
        $this->signOut();
        DB::table('users')->where('id', $m->id)->update(['email' => 'other@example.test']);
        $this->googleSignIn(self::LIKHA, self::SUB, 'mara.likha@gmail.com')->assertRedirect('/');
        $this->assertAuthenticatedAs($m);
    }

    public function test_A_2_an_unknown_gmail_is_refused_and_no_account_is_made(): void
    {
        $this->person('likha', 'Marketing', 'mara@example.test');
        $users = DB::table('users')->count();

        // Spec 414: not signed in; offered "Create your company" (a request, no account) instead of the refusal.
        $r = $this->googleSignIn(self::LIKHA, self::SUB, 'stranger@gmail.com');
        $r->assertRedirect('/signup/company');
        $this->assertGuest();
        $this->assertSame($users, DB::table('users')->count());
        $this->assertSame(0, DB::table('users')->whereNotNull('google_subject')->count());
    }

    public function test_A_2_an_account_linked_to_another_google_account_does_not_link_by_its_email(): void
    {
        $m = $this->person('likha', 'Marketing', 'mara@gmail.com');
        DB::table('users')->where('id', $m->id)->update(['google_subject' => 'another-subject']);

        $this->refused($this->googleSignIn(self::LIKHA, self::SUB, 'mara@gmail.com'), GmailRefused::NOT_LINKED);
        $this->assertSame('another-subject', $this->row($m)->google_subject);
    }

    public function test_A_2_a_deactivated_account_is_refused_by_subject_and_by_email_and_is_not_linked(): void
    {
        $linked = $this->person('likha', 'Marketing', 'one@example.test', 'Inactive');
        DB::table('users')->where('id', $linked->id)->update(['google_subject' => self::SUB]);
        $this->refused($this->googleSignIn(self::LIKHA, self::SUB, 'one@gmail.com'), GmailRefused::DEACTIVATED);

        $byEmail = $this->person('likha', 'Marketing', 'two@gmail.com', 'Inactive');
        $this->refused($this->googleSignIn(self::LIKHA, 'subject-two', 'two@gmail.com'), GmailRefused::DEACTIVATED);
        $this->assertNull($this->row($byEmail)->google_subject);
    }

    public function test_A_2_another_companys_account_is_refused_on_this_host_and_signs_in_on_its_own(): void
    {
        $inc = $this->person('incepxion', 'Marketing', 'ina@gmail.com');
        $this->refused($this->googleSignIn(self::LIKHA, self::SUB, 'ina@gmail.com'), GmailRefused::NOT_LINKED);
        $this->assertNull($this->row($inc)->google_subject, 'not linked from the other host');

        DB::table('users')->where('id', $inc->id)->update(['google_subject' => self::SUB]);
        $this->refused($this->googleSignIn(self::LIKHA, self::SUB, 'ina@gmail.com'), GmailRefused::NOT_LINKED);

        $this->googleSignIn(self::INCEPXION, self::SUB, 'ina@gmail.com')->assertRedirect('/');
        $this->assertAuthenticatedAs($inc);
    }

    public function test_A_2_both_companies_at_one_address_take_their_people_there(): void
    {
        $this->oneAddress(); // spec 378: Likha's address is the server's own
        $l = $this->person('likha', 'Marketing', 'lia@gmail.com');
        $this->googleSignIn(self::INCEPXION, self::SUB, 'lia@gmail.com')->assertRedirect('/');
        $this->assertAuthenticatedAs($l);
    }

    public function test_A_2_a_company_not_active_on_this_server_is_refused(): void
    {
        $m = $this->person('likha', 'Marketing', 'mara@gmail.com');
        DB::table('app_settings')->where('key', 'company.likha.active')->update(['value' => '0']);
        Company::flush();

        $r = $this->googleSignIn(self::INCEPXION, self::SUB, 'mara@gmail.com');
        $this->refused($r, GmailRefused::NOT_LINKED); // not a company of this host any more (inactive companies are not served)
        $this->assertNull($this->row($m)->google_subject);
    }

    public function test_A_2_a_state_that_does_not_match_is_refused_before_google_is_asked(): void
    {
        $m = $this->person('likha', 'Marketing', 'mara@gmail.com');
        $this->refused($this->googleSignIn(self::LIKHA, self::SUB, 'mara@gmail.com', [], ['state' => str_repeat('a', 40)]), GmailRefused::FAILED);
        $this->assertSame([], $this->tokenRequests);
        $this->assertNull($this->row($m)->google_subject);

        // No round trip at all, a callback on another host, a used state, an old state.
        $this->refused($this->get(self::LIKHA . '/auth/google/callback?state=' . str_repeat('b', 40) . '&code=c'), GmailRefused::FAILED);
        $this->refused($this->googleSignIn(self::LIKHA, self::SUB, 'mara@gmail.com', [], ['host_back' => self::INCEPXION]), GmailRefused::FAILED);
        [$state, $nonce] = $this->startTrip(self::LIKHA);
        $this->fakeGoogle($this->claims(self::SUB, 'mara@gmail.com', $nonce));
        $this->travel(11)->minutes();
        $this->refused($this->get(self::LIKHA . '/auth/google/callback?' . http_build_query(['state' => $state, 'code' => 'c'])), GmailRefused::FAILED);
        $this->assertSame([], $this->tokenRequests);
    }

    public function test_A_2_a_state_works_once(): void
    {
        $m = $this->person('likha', 'Marketing', 'mara@gmail.com');
        [$state, $nonce] = $this->startTrip(self::LIKHA);
        $this->fakeGoogle($this->claims(self::SUB, 'mara@gmail.com', $nonce));
        $url = self::LIKHA . '/auth/google/callback?' . http_build_query(['state' => $state, 'code' => 'c']);
        $this->get($url)->assertRedirect('/');
        $this->signOut();
        $this->refused($this->get($url), GmailRefused::FAILED);
    }

    public function test_A_2_pkce_the_verifier_goes_with_the_code_and_a_refused_exchange_signs_no_one_in(): void
    {
        $this->person('likha', 'Marketing', 'mara@gmail.com');
        [$state, $nonce, $q] = $this->startTrip(self::LIKHA);
        $this->fakeGoogle($this->claims(self::SUB, 'mara@gmail.com', $nonce), tokenStatus: 400); // Google: verifier mismatch
        $this->refused($this->get(self::LIKHA . '/auth/google/callback?' . http_build_query(['state' => $state, 'code' => 'c'])), GmailRefused::FAILED);
        $sent = $this->tokenRequests[0];
        $this->assertSame($q['code_challenge'], GoogleSignIn::challenge($sent['code_verifier']));
        $this->assertSame(self::LIKHA . '/auth/google/callback', $sent['redirect_uri']);
        $this->assertSame('authorization_code', $sent['grant_type']);
    }

    public function test_A_2_a_token_google_does_not_vouch_for_or_not_for_us_is_refused(): void
    {
        $m = $this->person('likha', 'Marketing', 'mara@gmail.com');
        $bad = [
            'other audience' => ['aud' => 'someone-else.apps.googleusercontent.com'],
            'other issuer' => ['iss' => 'https://evil.example'],
            'expired' => ['exp' => (string) (now()->getTimestamp() - 5)],
            'other nonce' => ['nonce' => str_repeat('n', 40)],
            'no subject' => ['sub' => null],
        ];
        foreach ($bad as $why => $over) {
            $this->refused($this->googleSignIn(self::LIKHA, self::SUB, 'mara@gmail.com', $over), GmailRefused::FAILED);
            $this->assertNull($this->row($m)->google_subject, $why);
        }
        $this->refused($this->googleSignIn(self::LIKHA, self::SUB, 'mara@gmail.com', ['email_verified' => 'false']), GmailRefused::UNVERIFIED);
        // tokeninfo says the token is not valid (bad signature).
        [$state, $nonce] = $this->startTrip(self::LIKHA);
        $this->fakeGoogle($this->claims(self::SUB, 'mara@gmail.com', $nonce), infoStatus: 400);
        $this->refused($this->get(self::LIKHA . '/auth/google/callback?' . http_build_query(['state' => $state, 'code' => 'c'])), GmailRefused::FAILED);
        $this->assertNull($this->row($m)->google_subject);
    }

    public function test_A_2_google_cancelled_goes_back_to_login_with_no_loop(): void
    {
        [$state] = $this->startTrip(self::LIKHA);
        $this->refused($this->get(self::LIKHA . '/auth/google/callback?' . http_build_query(['state' => $state, 'error' => 'access_denied'])), GmailRefused::CANCELLED);
    }

    public function test_A_2_after_sign_in_only_a_page_of_this_site_no_address_from_the_request(): void
    {
        $m = $this->person('likha', 'Marketing', 'mara@gmail.com');
        [$state, $nonce] = $this->startTrip(self::LIKHA);
        $this->fakeGoogle($this->claims(self::SUB, 'mara@gmail.com', $nonce));
        $r = $this->get(self::LIKHA . '/auth/google/callback?' . http_build_query(['state' => $state, 'code' => 'c', 'next' => 'https://evil.example/', 'redirect' => '//evil.example']));
        $r->assertRedirect('/');
        $this->assertAuthenticatedAs($m);
    }

    public function test_A_2_the_ip_allow_list_applies_after_a_google_sign_in_as_after_a_password_one(): void
    {
        $m = $this->person('likha', 'Marketing', 'mara@gmail.com');
        $ceo = $this->person('likha', 'CEO', 'boss@gmail.com');
        $this->allowIp('likha', '198.51.100.7');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50']);
        $this->googleSignIn(self::LIKHA, self::SUB, 'mara@gmail.com')->assertRedirect('/');
        $this->assertAuthenticatedAs($m);
        $this->get(self::LIKHA . '/profile')->assertForbidden();

        $this->signOut();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);
        $this->googleSignIn(self::LIKHA, self::SUB, 'mara@gmail.com')->assertRedirect('/');
        $this->get(self::LIKHA . '/profile')->assertOk();

        // The CEO is exempt, as after a password sign-in.
        $this->signOut();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50']);
        $this->googleSignIn(self::LIKHA, 'ceo-subject', 'boss@gmail.com')->assertRedirect('/');
        $this->assertAuthenticatedAs($ceo);
        $this->get(self::LIKHA . '/profile')->assertOk();
    }
}
