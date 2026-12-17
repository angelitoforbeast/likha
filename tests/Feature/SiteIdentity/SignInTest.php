<?php

namespace Tests\Feature\SiteIdentity;

use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

/**
 * Spec 379 S-379.A: the bot's sign-in check (POST sign-in, actor 0).
 */
class SignInTest extends SiteIdentityTestCase
{
    public function test_A_1_an_active_likha_marketing_user_signs_in_and_gets_only_the_safe_fields(): void
    {
        $u = $this->person('likha', 'Marketing Staff 1', 'mara@example.test');
        $this->allowIp('likha', '203.0.113.7');

        $r = $this->signIn('mara@example.test')->assertOk();
        $j = $r->json();
        $this->assertSame(['user'], array_keys($j));
        $this->assertUserShape($j['user']);
        $this->assertSame($u->id, $j['user']['id']);
        $this->assertSame('likha', $j['user']['company']);
        $this->assertSame('Marketing Staff 1', $j['user']['role']);
        $this->assertTrue($j['user']['active']);
        $this->assertFalse($j['user']['google_linked']);
        $this->assertSame('2026-12-15T10:00:00+08:00', $j['user']['updated_at']);
    }

    public function test_A_1_either_companys_signature_signs_a_person_in_and_the_answer_is_their_own_company(): void
    {
        $this->person('likha', 'CEO', 'boss@example.test');
        foreach (['incepxion', 'likha'] as $signer) {
            $this->assertSame('likha', $this->signIn('boss@example.test', o: ['co' => $signer])->assertOk()->json('user.company'));
        }
    }

    public function test_A_2_a_wrong_password_and_an_unknown_email_get_the_same_answer_and_both_run_a_hash_check(): void
    {
        $this->person('likha', 'CEO', 'boss@example.test');
        $checks = 0;
        $hasher = \Mockery::mock(app('hash'))->makePartial();
        $hasher->shouldReceive('check')->andReturnUsing(function (...$a) use (&$checks) {
            $checks++;

            return password_verify($a[0], $a[1]);
        });
        $this->app->instance('hash', $hasher);
        \Illuminate\Support\Facades\Hash::swap($hasher);

        $wrong = $this->signIn('boss@example.test', 'wrong-pass');
        $unknown = $this->signIn('nobody@example.test', 'wrong-pass');
        $this->assertError($wrong, 401, 'invalid_credentials');
        $this->assertError($unknown, 401, 'invalid_credentials');
        $this->assertSame($wrong->getContent(), $unknown->getContent());
        $this->assertSame(2, $checks, 'one hash check each, the unknown email too');
    }

    public function test_A_3_a_person_of_a_company_inactive_on_this_server_is_refused_with_no_login_or_session(): void
    {
        $u = $this->person('likha', 'CEO', 'boss@example.test');
        Event::fake([\Illuminate\Auth\Events\Login::class]);
        \Tests\Feature\Company\ActiveCompanies::onlyDefault();

        $j = $this->assertError($this->signIn('boss@example.test', o: ['co' => 'incepxion']), 403, 'company_inactive');
        $this->assertSame(Company::INACTIVE_SIGN_IN, $j['message']);
        Event::assertNotDispatched(\Illuminate\Auth\Events\Login::class);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $u->id)->count());
    }

    public function test_A_4_a_deactivated_person_gets_invalid_credentials(): void
    {
        $this->person('likha', 'CEO', 'gone@example.test', 'Inactive');
        $this->assertError($this->signIn('gone@example.test'), 401, 'invalid_credentials');
    }

    public function test_A_5_no_answer_error_or_log_line_holds_a_password_its_copy_its_hash_or_the_remember_token(): void
    {
        $u = $this->person('likha', 'Marketing Staff 1', 'mara@example.test');
        DB::table('users')->where('id', $u->id)->update(['password_plain' => \Illuminate\Support\Facades\Crypt::encryptString(self::PASSWORD), 'remember_token' => 'rt-379-secret-token']);
        $this->allowIp('likha', '203.0.113.7');
        $logged = [];
        Log::listen(function ($m) use (&$logged) {
            $logged[] = $m->message . ' ' . json_encode($m->context);
        });

        $bodies = [
            $this->signIn('mara@example.test')->getContent(),
            $this->signIn('mara@example.test', 'wrong-pass')->getContent(),
            $this->signIn('mara@example.test', self::PASSWORD, '198.51.100.1')->getContent(),
            $this->signIn('mara@example.test', o: ['signature' => 'v1=' . str_repeat('0', 64)])->getContent(),
            $this->api('POST', 'sign-in', '{"email":', 0)->getContent(),
        ];
        $hash = DB::table('users')->where('id', $u->id)->value('password');
        $plain = DB::table('users')->where('id', $u->id)->value('password_plain');
        foreach ([...$bodies, ...$logged] as $text) {
            foreach (['password', 'password_plain', 'remember_token', self::PASSWORD, 'wrong-pass', $hash, $plain, 'rt-379-secret-token'] as $needle) {
                $this->assertStringNotContainsString($needle, $text);
            }
        }
        $this->assertNotEmpty($logged);
    }

    public function test_A_6_a_bad_signature_a_missing_header_or_an_old_timestamp_is_401_before_any_credential_check(): void
    {
        $this->person('likha', 'CEO', 'boss@example.test');
        $checked = false;
        \Illuminate\Support\Facades\Hash::shouldReceive('check')->andReturnUsing(function () use (&$checked) {
            $checked = true;

            return false;
        });
        $cases = [
            'bad signature' => ['signature' => 'v1=' . str_repeat('a', 64)],
            'missing nonce' => ['drop' => ['X-Site-Read-Nonce']],
            'missing signature' => ['drop' => ['X-Site-Read-Signature']],
            '61 s old' => ['ts' => now()->getTimestamp() - 61],
            '61 s ahead' => ['ts' => now()->getTimestamp() + 61],
            'other secret' => ['secret' => 'not-a-secret'],
        ];
        $answers = [];
        foreach ($cases as $why => $o) {
            $r = $this->signIn('boss@example.test', o: $o);
            $this->assertError($r, 401, 'unauthorized');
            $answers[$why] = $r->getContent();
        }
        $this->assertCount(1, array_unique($answers), 'every 401 is the same answer');
        $this->assertFalse($checked, 'no credential was checked');
        // 60 s is still inside the window.
        \Illuminate\Support\Facades\Hash::clearResolvedInstances();
    }

    public function test_A_7_a_replayed_call_is_refused(): void
    {
        $this->person('likha', 'CEO', 'boss@example.test');
        $o = ['nonce' => str_repeat('ab', 16)];
        $this->signIn('boss@example.test', o: $o)->assertOk();
        $this->assertError($this->signIn('boss@example.test', o: $o), 401, 'unauthorized');
    }

    public function test_A_8_ten_failures_for_an_email_lock_it_for_15_minutes_even_for_the_right_password(): void
    {
        $this->person('likha', 'CEO', 'boss@example.test');
        for ($i = 0; $i < 10; $i++) $this->assertError($this->signIn('boss@example.test', 'wrong-pass'), 401, 'invalid_credentials');
        $this->assertError($this->signIn('boss@example.test'), 429, 'too_many_attempts');
        $this->travel(14)->minutes();
        $this->assertError($this->signIn('BOSS@example.test '), 429, 'too_many_attempts');
        $this->travel(2)->minutes();
        $this->signIn('boss@example.test')->assertOk();
    }

    public function test_A_8_thirty_failures_from_one_client_ip_lock_that_ip(): void
    {
        $this->person('likha', 'CEO', 'boss@example.test');
        for ($i = 0; $i < 30; $i++) $this->signIn("nobody{$i}@example.test", 'x', '198.51.100.20');
        $this->assertError($this->signIn('boss@example.test', self::PASSWORD, '198.51.100.20'), 429, 'too_many_attempts');
        $this->signIn('boss@example.test', self::PASSWORD, '198.51.100.21')->assertOk();
    }

    public function test_A_9_email_case_and_trailing_spaces_match_and_an_enye_round_trips(): void
    {
        $this->person('likha', 'CEO', 'Nina.Pena@example.test', name: 'Niña Peña');
        $j = $this->signIn('  nina.PENA@example.test  ')->assertOk()->json('user');
        $this->assertSame('Niña Peña', $j['name']);
        $this->assertStringContainsString('Niña Peña', $this->signIn('nina.pena@example.test')->getContent(), 'sent unescaped, byte for byte');
    }

    public function test_A_10_a_person_with_no_company_row_is_the_default_company(): void
    {
        $u = \App\Models\User::create(['name' => 'Old', 'email' => 'old@example.test', 'password' => self::PASSWORD]);
        DB::table('employee_profiles')->where('user_id', $u->id)->update(['role' => 'CEO']);
        Company::flush();
        $this->assertSame(Company::ofUser($u->id), $this->signIn('old@example.test')->assertOk()->json('user.company'));
        $this->assertSame('incepxion', Company::ofUser($u->id));
    }

    public function test_A_11_a_non_ceo_from_an_ip_not_allowed_for_their_company_is_refused_and_a_ceo_is_exempt(): void
    {
        $this->person('likha', 'Marketing Staff 1', 'mara@example.test');
        $this->person('likha', 'CEO', 'boss@example.test');
        $this->allowIp('likha', '203.0.113.7');
        $this->allowIp('incepxion', '203.0.113.99');

        $this->signIn('mara@example.test', ip: '203.0.113.7')->assertOk();
        $j = $this->assertError($this->signIn('mara@example.test', ip: '203.0.113.99'), 403, 'ip_not_allowed');
        $this->assertSame('Access denied. Your IP is not allowed: 203.0.113.99', $j['message']);
        $this->signIn('boss@example.test', ip: '198.51.100.250')->assertOk();
    }

    public function test_sign_in_needs_actor_0(): void
    {
        $u = $this->person('likha', 'CEO', 'boss@example.test');
        $r = $this->api('POST', 'sign-in', ['email' => 'boss@example.test', 'password' => self::PASSWORD, 'client_ip' => '203.0.113.7'], $u);
        $this->assertError($r, 403, 'forbidden');
    }
}
