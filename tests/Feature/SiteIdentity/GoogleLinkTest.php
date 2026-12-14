<?php

namespace Tests\Feature\SiteIdentity;

use Illuminate\Support\Facades\DB;

/**
 * Spec 379 S-379.E: a person's Gmail linked to their site account, and the bot's Google sign-in.
 */
class GoogleLinkTest extends SiteIdentityTestCase
{
    private const SUBJECT = '109876543210987654321';

    public function test_E_1_a_person_links_their_own_google_account(): void
    {
        $u = $this->person('likha', 'Marketing');
        $j = $this->api('POST', "users/{$u->id}/google", ['google_subject' => self::SUBJECT, 'google_email' => 'mara@gmail.com'], $u)->assertOk()->json('user');
        $this->assertTrue($j['google_linked']);
        $this->assertSame(self::SUBJECT, DB::table('users')->where('id', $u->id)->value('google_subject'));
        $this->assertArrayNotHasKey('google_subject', $j);
    }

    public function test_E_1_no_one_links_a_google_account_to_someone_else(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $u = $this->person('likha', 'Marketing');
        $this->assertError($this->api('POST', "users/{$u->id}/google", ['google_subject' => self::SUBJECT], $ceo), 403, 'forbidden');
        $this->assertNull(DB::table('users')->where('id', $u->id)->value('google_subject'));
    }

    public function test_E_2_a_subject_linked_to_another_person_is_refused(): void
    {
        $a = $this->person('likha', 'Marketing');
        $b = $this->person('incepxion', 'Marketing');
        $this->api('POST', "users/{$a->id}/google", ['google_subject' => self::SUBJECT], $a)->assertOk();
        $this->assertError($this->api('POST', "users/{$b->id}/google", ['google_subject' => self::SUBJECT], $b), 409, 'google_taken');
        // The same person again is fine.
        $this->api('POST', "users/{$a->id}/google", ['google_subject' => self::SUBJECT], $a)->assertOk();
    }

    public function test_E_3_google_sign_in_gives_the_linked_person_with_the_same_checks(): void
    {
        $u = $this->person('likha', 'Marketing', 'm@example.test');
        DB::table('users')->where('id', $u->id)->update(['google_subject' => self::SUBJECT]);
        $this->allowIp('likha', '203.0.113.7');
        $signIn = fn (string $ip = '203.0.113.7') => $this->api('POST', 'sign-in-google', ['google_subject' => self::SUBJECT, 'client_ip' => $ip], 0);

        $j = $signIn()->assertOk()->json('user');
        $this->assertSame([$u->id, 'likha'], [$j['id'], $j['company']]);
        $this->assertError($signIn('198.51.100.9'), 403, 'ip_not_allowed'); // A.11
        DB::table('employee_profiles')->where('user_id', $u->id)->update(['status' => 'Inactive']);
        $this->assertError($signIn(), 401, 'invalid_credentials'); // A.4
        DB::table('employee_profiles')->where('user_id', $u->id)->update(['status' => 'Active']);
        \Tests\Feature\Company\ActiveCompanies::onlyDefault();
        $this->assertError($this->api('POST', 'sign-in-google', ['google_subject' => self::SUBJECT, 'client_ip' => '203.0.113.7'], 0, ['co' => 'incepxion']), 403, 'company_inactive'); // A.3
    }

    public function test_E_4_an_unknown_subject_is_not_linked_with_no_email_fallback(): void
    {
        $this->person('likha', 'CEO', '109876543210987654321@gmail.com');
        $this->assertError($this->api('POST', 'sign-in-google', ['google_subject' => self::SUBJECT, 'client_ip' => '203.0.113.7'], 0), 401, 'not_linked');
    }

    public function test_E_5_the_person_or_their_companys_ceo_or_admin_unlinks_it(): void
    {
        $u = $this->person('likha', 'Marketing');
        $ceo = $this->person('likha', 'CEO');
        $admin = $this->person('likha', 'Admin');
        $oic = $this->person('likha', 'Marketing - OIC');
        $link = fn () => DB::table('users')->where('id', $u->id)->update(['google_subject' => self::SUBJECT]);

        foreach ([$u, $ceo, $admin] as $actor) {
            $link();
            $this->assertFalse($this->api('DELETE', "users/{$u->id}/google", null, $actor)->assertOk()->json('user.google_linked'));
            $this->assertNull(DB::table('users')->where('id', $u->id)->value('google_subject'));
        }
        $link();
        $this->assertError($this->api('DELETE', "users/{$u->id}/google", null, $oic), 403, 'forbidden');
        $this->assertSame(self::SUBJECT, DB::table('users')->where('id', $u->id)->value('google_subject'));
    }
}
