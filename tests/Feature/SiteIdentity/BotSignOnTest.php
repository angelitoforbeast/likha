<?php

namespace Tests\Feature\SiteIdentity;

use App\Listeners\RefuseRememberedLoginUnlessCeo;
use App\Models\User;
use App\Services\SiteIdentity\BotSignOn;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;

/**
 * Spec 392 S-392.2: the one-time sign-on. POST sign-on (a ticket for a site user), POST sign-on/match (the account the
 * site maps an email to) and the browser's GET /auth/bot-sign-on, which signs the person in as /login does.
 *
 * Production's shape (SiteIdentityTestCase): one app for Incepxion (https://incepxion.pro, the server's company) and
 * Likha (https://likhaaitech.com), both active.
 */
class BotSignOnTest extends SiteIdentityTestCase
{
    private const BAD_TICKET = 'This sign-in link has expired or was already used. Open the page again from incepxionbot.';
    private const PERSON_IP = '198.51.100.23';

    /** @var list<MessageLogged> */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_16_100001_add_last_seen_and_login_to_users.php',
            'database/migrations/2026_10_16_100002_create_staff_events_table.php',
            'database/migrations/2026_10_16_200001_add_source_to_staff_events.php',
        ], '--force' => true]);
        DB::table('app_settings')->insert(['key' => 'bot_sign_on.enabled', 'value' => '1', 'created_at' => now(), 'updated_at' => now()]);
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logs[] = $e;
        });
    }

    private function ticketFor(User $user): string
    {
        $r = $this->api('POST', 'sign-on', null, $user)->assertOk();
        $this->assertSame(['ticket', 'expires_in'], array_keys($r->json()));
        $this->assertSame(60, $r->json('expires_in'));

        return $r->json('ticket');
    }

    /** The person's browser on $host. */
    private function browser(string $query, string $host = 'likhaaitech.com', string $ip = self::PERSON_IP): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->get("https://{$host}/auth/bot-sign-on?{$query}");
    }

    private function loginRows(int $userId): array
    {
        return DB::table('staff_events')->where('user_id', $userId)->where('kind', 'login')->get(['source', 'method'])->map(fn ($r) => (array) $r)->all();
    }

    private function assertRefused(TestResponse $r, string $message): void
    {
        $r->assertRedirect('/login');
        $r->assertSessionHasErrors(['email' => $message]);
        $this->assertGuest();
    }

    // ---- POST sign-on ----

    public function test_S_392_2_a_ticket_is_64_hex_characters_stored_only_as_its_hash_and_never_logged(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $ticket = $this->ticketFor($ceo);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $ticket);
        $this->assertNotSame($ticket, $this->ticketFor($ceo));
        $stored = Cache::get('bot-sign-on:v1:' . hash('sha256', $ticket));
        $this->assertSame(['user' => $ceo->id, 'company' => 'likha'], array_intersect_key($stored, ['user' => 1, 'company' => 1]));
        // Nothing in the cache holds the ticket itself, as a key or a value.
        $storage = (fn () => $this->storage)->call(Cache::getStore());
        $this->assertStringNotContainsString($ticket, json_encode([array_keys($storage), $storage]));
        $issued = array_values(array_filter($this->logs, fn ($l) => $l->message === 'bot sign-on ticket issued'));
        $this->assertSame(['user_id' => $ceo->id, 'company' => 'likha'], $issued[0]->context);
        $this->assertStringNotContainsString($ticket, json_encode(array_map(fn ($l) => [$l->message, $l->context], $this->logs)));
    }

    public function test_S_392_2_a_ticket_only_for_an_account_the_identity_API_serves_and_only_with_the_switch_on(): void
    {
        $inactive = $this->person('likha', 'Marketing', status: 'Inactive');
        $this->assertError($this->api('POST', 'sign-on', null, $inactive), 403, 'forbidden');
        $this->assertError($this->api('POST', 'sign-on', null, 0), 403, 'forbidden');
        $this->assertError($this->api('POST', 'sign-on', null, $this->person('incepxion', 'CEO'), ['co' => 'likha']), 401, 'unauthorized');

        DB::table('app_settings')->where('key', 'bot_sign_on.enabled')->delete();
        $this->assertError($this->api('POST', 'sign-on', null, $this->person('likha', 'CEO')), 404, 'not_found');
    }

    // ---- POST sign-on/match ----

    public function test_S_095_4_match_gives_the_one_account_of_the_signing_company_with_that_email(): void
    {
        $ana = $this->person('likha', 'Marketing', 'ana.cruz@example.test');
        $this->person('incepxion', 'CEO', 'ben@example.test');

        $r = $this->api('POST', 'sign-on/match', ['email' => '  Ana.Cruz@Example.TEST '], 0, ['co' => 'likha'])->assertOk();
        $this->assertSame(['user_id' => $ana->id], $r->json());
        // Another company's person, an unknown email, a deactivated person: no account here.
        $this->assertError($this->api('POST', 'sign-on/match', ['email' => 'ben@example.test'], 0, ['co' => 'likha']), 404, 'no_account');
        $this->assertError($this->api('POST', 'sign-on/match', ['email' => 'nobody@example.test'], 0, ['co' => 'likha']), 404, 'no_account');
        $this->person('likha', 'Marketing', 'gone@example.test', 'Inactive');
        $this->assertError($this->api('POST', 'sign-on/match', ['email' => 'gone@example.test'], 0, ['co' => 'likha']), 404, 'no_account');
        // The same person asked under Incepxion's secret: not Incepxion's account.
        $this->assertError($this->api('POST', 'sign-on/match', ['email' => 'ana.cruz@example.test'], 0, ['co' => 'incepxion']), 404, 'no_account');
    }

    public function test_S_095_4_match_refuses_a_bad_body_an_actor_and_the_switch_off(): void
    {
        $ana = $this->person('likha', 'Marketing', 'ana@example.test');
        $this->assertError($this->api('POST', 'sign-on/match', ['email' => 'not an email'], 0, ['co' => 'likha']), 422, 'invalid');
        $this->assertError($this->api('POST', 'sign-on/match', [], 0, ['co' => 'likha']), 422, 'invalid');
        $this->assertError($this->api('POST', 'sign-on/match', ['email' => 'ana@example.test'], $ana), 403, 'forbidden');
        DB::table('app_settings')->where('key', 'bot_sign_on.enabled')->delete();
        $this->assertError($this->api('POST', 'sign-on/match', ['email' => 'ana@example.test'], 0, ['co' => 'likha']), 404, 'not_found');
    }

    public function test_S_095_4_match_is_limited_per_signing_company(): void
    {
        $this->person('likha', 'Marketing', 'ana@example.test');

        for ($i = 0; $i < BotSignOn::MATCH_PER_MINUTE; $i++) {
            $this->api('POST', 'sign-on/match', ['email' => "n{$i}@example.test"], 0, ['co' => 'likha'])->assertNotFound();
        }

        $this->assertError($this->api('POST', 'sign-on/match', ['email' => 'ana@example.test'], 0, ['co' => 'likha']), 429, 'too_many_attempts');
        // The other company has its own count.
        $this->assertError($this->api('POST', 'sign-on/match', ['email' => 'ana@example.test'], 0, ['co' => 'incepxion']), 404, 'no_account');
    }

    // ---- GET /auth/bot-sign-on ----

    public function test_S_392_2_the_ticket_signs_the_person_in_and_goes_to_the_safe_path(): void
    {
        $mkt = $this->person('likha', 'Marketing');
        $this->allowIp('likha', self::PERSON_IP);
        $ticket = $this->ticketFor($mkt);

        $r = $this->browser('ticket=' . $ticket . '&to=' . urlencode('/ads_manager/cpp?from=2026-12-01'));

        $r->assertRedirect('https://likhaaitech.com/ads_manager/cpp?from=2026-12-01');
        $this->assertAuthenticatedAs($mkt);
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $r->headers->get('Referrer-Policy'));
        // The login log, marked as coming from incepxionbot.
        $this->assertSame([['source' => 'incepxionbot', 'method' => 'GET']], $this->loginRows($mkt->id));
        $this->assertNotNull(DB::table('users')->where('id', $mkt->id)->value('last_login_at'));
        // The session keeps no URL with the ticket.
        $this->assertStringNotContainsString($ticket, (string) session()->previousUrl());
        $this->assertStringNotContainsString($ticket, json_encode(session()->all()));
        $this->assertStringNotContainsString($ticket, json_encode(array_map(fn ($l) => [$l->message, $l->context], $this->logs)));
    }

    public function test_S_392_2_the_session_is_regenerated_and_another_persons_session_is_not_kept(): void
    {
        $other = $this->person('likha', 'Marketing');
        $mkt = $this->person('likha', 'Marketing');
        $this->allowIp('likha', self::PERSON_IP);
        $ticket = $this->ticketFor($mkt);
        $this->actingAs($other);
        $this->withSession(['nav_view_as_role' => 'CEO', 'keep_me' => 'x']);
        $this->startSession();
        $before = session()->getId();

        $this->browser('ticket=' . $ticket . '&to=/')->assertRedirect('https://likhaaitech.com');

        $this->assertAuthenticatedAs($mkt);
        $this->assertNotSame($before, session()->getId());
        $this->assertNull(session('keep_me'));
    }

    public function test_S_392_2_a_remembered_ceo_in_this_browser_is_signed_out_and_their_remember_cookies_are_dropped(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $ceo->setRememberToken('remember-token-of-the-ceo-0123456789abcdef0123456789abcdef0123');
        $ceo->save();
        $mkt = $this->person('likha', 'Marketing');
        $this->allowIp('likha', self::PERSON_IP);
        $ticket = $this->ticketFor($mkt);
        $recaller = Auth::guard()->getRecallerName();
        $this->withCookie($recaller, $ceo->id . '|' . $ceo->getRememberToken() . '|' . $ceo->getAuthPassword());

        $r = $this->browser('ticket=' . $ticket . '&to=/');

        $this->assertAuthenticatedAs($mkt);
        // The site's web middleware reads the remembered CEO on every page (their usual remembered-visit row); this page
        // then ends that sign-in: the browser does not fall back to the CEO later.
        $this->assertSame([], array_filter($this->loginRows($ceo->id), fn ($row) => $row['source'] !== null));
        $forgotten = collect($r->headers->getCookies())->filter(fn ($c) => $c->getExpiresTime() > 0 && $c->getExpiresTime() < time())->map(fn ($c) => $c->getName())->values()->all();
        $this->assertContains($recaller, $forgotten);
        $this->assertContains(RefuseRememberedLoginUnlessCeo::SINCE_COOKIE, $forgotten);
    }

    public function test_S_392_2_a_ceo_gets_the_password_logins_30_day_remember(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $r = $this->browser('ticket=' . $this->ticketFor($ceo) . '&to=/finance', ip: '203.0.113.200');

        $r->assertRedirect('https://likhaaitech.com/finance');
        $this->assertAuthenticatedAs($ceo);
        $names = array_map(fn ($c) => $c->getName(), $r->headers->getCookies());
        $this->assertContains(RefuseRememberedLoginUnlessCeo::SINCE_COOKIE, $names);
        $this->assertContains(Auth::guard()->getRecallerName(), $names);
        $this->assertCount(1, $this->loginRows($ceo->id), 'one login row, as /login writes for a CEO');
    }

    public function test_S_392_2_a_used_ticket_is_refused(): void
    {
        $mkt = $this->person('likha', 'Marketing');
        $this->allowIp('likha', self::PERSON_IP);
        $ticket = $this->ticketFor($mkt);
        $this->browser('ticket=' . $ticket)->assertRedirect('https://likhaaitech.com');
        Auth::logout();
        $this->flushSession();

        $this->assertRefused($this->browser('ticket=' . $ticket), self::BAD_TICKET);
    }

    public function test_S_392_2_an_expired_ticket_61_seconds_is_refused_and_60_passes(): void
    {
        $mkt = $this->person('likha', 'Marketing');
        $this->allowIp('likha', self::PERSON_IP);
        $late = $this->ticketFor($mkt);
        $onTime = $this->ticketFor($mkt);

        $this->travel(60)->seconds();
        $this->browser('ticket=' . $onTime)->assertRedirect('https://likhaaitech.com');
        Auth::logout();
        $this->flushSession();
        $this->travel(1)->seconds();
        $this->assertRefused($this->browser('ticket=' . $late), self::BAD_TICKET);
    }

    public function test_S_392_2_a_wrong_or_missing_ticket_is_refused(): void
    {
        foreach (['', 'ticket=', 'ticket=' . str_repeat('a', 64), 'ticket=' . strtoupper(bin2hex(random_bytes(32))), 'ticket[]=x', 'ticket=' . str_repeat('ab', 40)] as $q) {
            $this->assertRefused($this->browser($q), self::BAD_TICKET);
        }
    }

    public function test_S_392_2_a_ticket_of_one_company_is_refused_on_the_other_companys_host(): void
    {
        $mkt = $this->person('likha', 'Marketing');
        $this->allowIp('likha', self::PERSON_IP);

        $this->assertRefused($this->browser('ticket=' . $this->ticketFor($mkt), 'incepxion.pro'), self::BAD_TICKET);

        // One address for both companies (spec 378): the host names no company, so the ticket's company decides.
        $this->oneAddress();
        $this->browser('ticket=' . $this->ticketFor($mkt), 'incepxion.pro')->assertRedirect('https://incepxion.pro');
        $this->assertAuthenticatedAs($mkt);
    }

    public function test_S_392_2_a_person_moved_to_another_company_after_the_ticket_is_refused(): void
    {
        $mkt = $this->person('likha', 'Marketing');
        $this->allowIp('likha', self::PERSON_IP);
        $ticket = $this->ticketFor($mkt);
        DB::table('app_settings')->where('key', \App\Support\Company::USER_PREFIX . $mkt->id)->update(['value' => 'incepxion']);
        \App\Support\Company::flush();

        $this->assertRefused($this->browser('ticket=' . $ticket), self::BAD_TICKET);
    }

    public function test_S_392_2_a_person_deactivated_after_the_ticket_is_refused(): void
    {
        $mkt = $this->person('likha', 'Marketing');
        $this->allowIp('likha', self::PERSON_IP);
        $ticket = $this->ticketFor($mkt);
        DB::table('employee_profiles')->where('user_id', $mkt->id)->update(['status' => 'Inactive']);

        $this->assertRefused($this->browser('ticket=' . $ticket), 'Invalid credentials.');
        $this->assertSame([], $this->loginRows($mkt->id));
    }

    public function test_S_392_2_a_company_turned_off_on_this_server_is_refused(): void
    {
        $mkt = $this->person('likha', 'Marketing');
        $this->allowIp('likha', self::PERSON_IP);
        $ticket = $this->ticketFor($mkt);
        \App\Support\Company::setActive('likha', false);

        $this->assertRefused($this->browser('ticket=' . $ticket, 'incepxion.pro'), \App\Support\Company::INACTIVE_SIGN_IN);
    }

    public function test_S_392_2_an_ip_not_on_the_allow_list_is_refused_for_a_role_it_applies_to(): void
    {
        $mkt = $this->person('likha', 'Marketing');
        $this->allowIp('likha', '198.51.100.99');
        // Incepxion's list does not count for a Likha person.
        $this->allowIp('incepxion', self::PERSON_IP);

        $this->assertRefused($this->browser('ticket=' . $this->ticketFor($mkt)), 'Access denied. Your IP is not allowed: ' . self::PERSON_IP);
        $this->assertSame([], $this->loginRows($mkt->id));
        // Loopback is refused as the allow-list middleware refuses it.
        $this->assertRefused($this->browser('ticket=' . $this->ticketFor($mkt), ip: '127.0.0.1'), 'Access denied. Your IP is not allowed: 127.0.0.1');
        // The CEO is exempt, as on every page.
        $this->browser('ticket=' . $this->ticketFor($this->person('likha', 'CEO')))->assertRedirect('https://likhaaitech.com');
    }

    public function test_S_392_2_an_unsafe_to_goes_to_the_home_page(): void
    {
        $mkt = $this->person('likha', 'Marketing');
        $this->allowIp('likha', self::PERSON_IP);
        $unsafe = ['//evil.com', 'https://evil.com', 'javascript:alert(1)', '/\\evil.com', "/\tevil", 'evil.com', '', "/x\ny", "/x\0y", str_repeat('/a', 1001)];
        foreach ($unsafe as $to) {
            $r = $this->browser('ticket=' . $this->ticketFor($mkt) . '&to=' . rawurlencode($to));
            $r->assertRedirect('https://likhaaitech.com');
            Auth::logout();
            $this->flushSession();
        }
        $r = $this->browser('ticket=' . $this->ticketFor($mkt) . '&to[]=/x');
        $r->assertRedirect('https://likhaaitech.com');
    }

    public function test_S_392_2_a_page_asked_for_before_does_not_steer_the_bot_sign_on_and_is_dropped(): void
    {
        $mkt = $this->person('likha', 'Marketing');
        $this->allowIp('likha', self::PERSON_IP);
        $ticket = $this->ticketFor($mkt);
        $this->withSession(['url.intended' => 'https://likhaaitech.com/finance']);

        $this->browser('ticket=' . $ticket . '&to=/ads_manager/cpp')->assertRedirect('https://likhaaitech.com/ads_manager/cpp');

        $this->assertAuthenticatedAs($mkt);
        $this->assertNull(session('url.intended'));
    }

    public function test_S_392_2_the_switch_off_is_404_and_signs_no_one_in(): void
    {
        $mkt = $this->person('likha', 'Marketing');
        $this->allowIp('likha', self::PERSON_IP);
        $ticket = $this->ticketFor($mkt);
        DB::table('app_settings')->where('key', 'bot_sign_on.enabled')->delete();

        $this->browser('ticket=' . $ticket)->assertNotFound();
        $this->assertGuest();
    }

    public function test_the_password_login_is_unchanged(): void
    {
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $r = $this->withServerVariables(['REMOTE_ADDR' => self::PERSON_IP])
            ->post('https://likhaaitech.com/login', ['email' => 'boss@example.test', 'password' => self::PASSWORD]);

        $r->assertRedirect('https://likhaaitech.com');
        $this->assertAuthenticatedAs($ceo);
        $this->assertContains(RefuseRememberedLoginUnlessCeo::SINCE_COOKIE, array_map(fn ($c) => $c->getName(), $r->headers->getCookies()));
        $this->assertSame([['source' => null, 'method' => 'POST']], $this->loginRows($ceo->id));
    }
}
