<?php

namespace Tests\Feature\Signup425;

use App\Services\CompanySignup\SignupRequests;
use App\Services\GoogleSignIn\GmailLinks;
use App\Support\Company;
use App\Support\CompanyConfig;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/Signup425TestCase.php';

/** Spec 425: the signer exception, sign-in of an approved company's Owner, sign-up refusals and Cancel request. */
class CompanySignIn425Test extends Signup425TestCase
{
    // ---- An approved company's Owner signs in and works as themselves ----

    public function test_the_owner_of_an_approved_company_signs_in_with_google_and_works_in_their_company(): void
    {
        [$slug, $owner] = $this->newCompany();

        $in = $this->googleApi(self::NEW_SUB);
        $in->assertOk();
        $this->assertSame([$owner->id, $slug, 'Owner', true], [$in->json('user.id'), $in->json('user.company'), $in->json('user.role'), $in->json('user.active')]);

        // Signed with Incepxion's secret (the server's company), as the bot signs: the guard lets it act as the Owner.
        $users = $this->api('GET', 'users', null, $owner, ['co' => 'incepxion']);
        $users->assertOk();
        $this->assertSame([$owner->id], array_column($users->json('users'), 'id'));
        $this->assertSame([$slug], array_values(array_unique(array_column($users->json('users'), 'company'))));

        // The Owner adds a person: made in the new company only.
        $made = $this->api('POST', 'users', ['name' => 'Glow Staff', 'email' => 'glow.staff@example.test', 'role' => 'Marketing Staff 1',
            'password' => 'pass-425-glow', 'idempotency_key' => 'glow-staff-0001'], $owner, ['co' => 'incepxion']);
        $made->assertOk();
        $this->assertSame($slug, $made->json('user.company'));
        $this->assertSame($slug, Company::ofUser((int) $made->json('user.id')));
        $chart = $this->api('GET', 'chart', null, $owner, ['co' => 'incepxion']);
        $chart->assertOk();
    }

    public function test_the_sign_in_answer_of_a_new_company_carries_its_name_and_likha_s_and_incepxion_s_do_not(): void
    {
        $this->newCompany(name: 'Glow Salon PH');

        $in = $this->googleApi(self::NEW_SUB);
        $in->assertOk();
        $this->assertSame('Glow Salon PH', $in->json('company_name'));

        $this->person('likha', 'CEO', 'ceo.likha@example.test');
        $this->person('incepxion', 'CEO', 'ceo.incep@example.test');
        $this->assertSame(['user'], array_keys($this->signIn('ceo.likha@example.test')->assertOk()->json()));
        $this->assertSame(['user'], array_keys($this->signIn('ceo.incep@example.test')->assertOk()->json()));
    }

    public function test_the_chart_log_actor_is_never_carried_to_the_next_call(): void
    {
        [, $owner] = $this->newCompany();
        \App\Support\OrgChart\ChartLog::actAs(999999);

        $this->api('GET', 'chart', null, $owner, ['co' => 'incepxion'])->assertOk();

        $this->assertNull(\App\Support\OrgChart\ChartLog::actor());
    }

    // ---- (b) Likha and Incepxion unchanged ----

    public function test_likha_and_incepxion_calls_keep_their_own_secret_and_never_cross(): void
    {
        $this->newCompany();
        $likha = $this->person('likha', 'CEO', 'ceo.likha@example.test');
        $incep = $this->person('incepxion', 'CEO', 'ceo.incep@example.test');

        $this->api('GET', 'users', null, $likha)->assertOk();
        $this->api('GET', 'users', null, $incep)->assertOk();
        // Neither secret acts for the other company's person, new company or not.
        $this->assertError($this->api('GET', 'users', null, $likha, ['co' => 'incepxion']), 401, 'unauthorized');
        $this->assertError($this->api('GET', 'users', null, $incep, ['co' => 'likha']), 401, 'unauthorized');
        // Sign-in of both as before.
        $this->signIn('ceo.likha@example.test')->assertOk()->assertJsonPath('user.company', 'likha');
        $this->signIn('ceo.incep@example.test')->assertOk()->assertJsonPath('user.company', 'incepxion');
    }

    public function test_likha_s_secret_never_acts_for_a_new_company(): void
    {
        [, $owner] = $this->newCompany();
        $this->assertError($this->api('GET', 'users', null, $owner, ['co' => 'likha']), 401, 'unauthorized');
    }

    /** Running every call as the actor's company changes no answer of Likha's or Incepxion's (GET routes). */
    public function test_running_as_the_actor_s_company_changes_no_answer_of_likha_or_incepxion(): void
    {
        $this->newCompany();
        $answers = function (): array {
            $out = [];
            foreach (['likha', 'incepxion'] as $co) {
                $ceo = \App\Models\User::where('email', "as.{$co}@example.test")->first();
                foreach (['roles', 'roles/assignable', 'users', "users/{$ceo->id}", 'chart', 'chart?org=1', 'chart/pages', 'chart/history',
                    'chart/history?kind=role', 'platform/companies', 'page-settings/list'] as $path) {
                    $r = $this->api('GET', $path, null, $ceo);
                    $out["{$co} {$path}"] = [$r->getStatusCode(), $r->getContent()];
                }
            }

            return $out;
        };
        foreach (['likha', 'incepxion'] as $co) {
            $ceo = $this->person($co, 'CEO', "as.{$co}@example.test");
            $staff = $this->person($co, 'Marketing Staff 1', "staff.{$co}@example.test");
            $this->seat($ceo, "Team {$co}", $staff);
        }

        $on = $answers();
        config(['site_identity.as_actor_company' => false]);
        $off = $answers();
        $this->assertSame($off, $on);
        $this->assertSame(200, $on['likha users'][0]);
        $this->assertSame(200, $on['incepxion chart?org=1'][0]);
    }

    // ---- (c) Who is never covered ----

    public function test_pending_rejected_and_cancelled_requests_give_no_sign_in(): void
    {
        $this->botRequest('pending@gmail.com', 'sub-pending');
        $this->assertError($this->googleApi('sub-pending'), 401, 'not_linked');

        $rejected = $this->botRequest('rejected@gmail.com', 'sub-rejected');
        \App\Services\CompanySignup\CompanySignup::reject($rejected, (int) $this->platformAdmin()->id, 'No.');
        $this->assertError($this->googleApi('sub-rejected'), 401, 'not_linked');

        $this->botRequest('cancelled@gmail.com', 'sub-cancelled');
        $this->cancelApi('cancelled@gmail.com', 'sub-cancelled')->assertOk();
        $this->assertError($this->googleApi('sub-cancelled'), 401, 'not_linked');

        $this->assertEqualsCanonicalizing(['likha', 'incepxion'], Company::active());
    }

    public function test_a_company_whose_request_is_no_longer_approved_is_refused(): void
    {
        [$slug, $owner] = $this->newCompany();
        $this->api('GET', 'users', null, $owner)->assertOk();
        $id = (int) DB::table('app_settings')->where('key', "company.{$slug}.signup_request")->value('value');
        DB::transaction(fn () => SignupRequests::change($id, [SignupRequests::APPROVED], fn () => ['status' => SignupRequests::REJECTED]));
        Company::flush();

        $this->assertError($this->api('GET', 'users', null, $owner), 401, 'unauthorized');
    }

    public function test_a_request_approved_for_another_company_does_not_cover_this_one(): void
    {
        [$slug, $owner] = $this->newCompany();
        [$other] = $this->newCompany('second.owner@gmail.com', 'sub-second', 'Second Salon');
        $otherId = DB::table('app_settings')->where('key', "company.{$other}.signup_request")->value('value');
        DB::table('app_settings')->where('key', "company.{$slug}.signup_request")->update(['value' => $otherId]);
        Company::flush();

        $this->assertError($this->api('GET', 'users', null, $owner), 401, 'unauthorized');
    }

    public function test_an_inactive_company_is_refused(): void
    {
        [$slug, $owner] = $this->newCompany();
        DB::table('app_settings')->where('key', Company::activeKey($slug))->update(['value' => '0']);
        Company::flush();

        $this->assertError($this->api('GET', 'users', null, $owner), 401, 'unauthorized');
        $this->assertError($this->googleApi(self::NEW_SUB), 403, 'company_inactive');
    }

    public function test_a_company_with_its_own_secret_is_signed_only_with_it(): void
    {
        [$slug, $owner] = $this->newCompany();
        foreach (['services.incepxionbot.site_key' => 'ibs_glow', 'services.incepxionbot.site_secret' => 'glow-own-secret-425'] as $key => $value) {
            DB::table('app_settings')->updateOrInsert(['key' => CompanyConfig::rowKey($key, $slug)],
                ['value' => CompanyConfig::secret($key) ? Crypt::encryptString($value) : $value]);
        }
        Company::flush();

        $this->assertError($this->api('GET', 'users', null, $owner, ['co' => 'incepxion']), 401, 'unauthorized');
        $this->api('GET', 'users', null, $owner, ['secret' => 'glow-own-secret-425'])->assertOk();
    }

    public function test_a_company_made_by_a_platform_admin_without_a_request_is_not_covered(): void
    {
        $made = \App\Services\CompanySignup\CompanySignup::createDirect(['name' => 'Direct Clinic', 'business_type' => 'orders',
            'email' => 'direct.owner@clinic.test'], 0, 'Direct-first-pass-425', 'Direct-first-pass-425');
        Company::flush();

        $this->assertError($this->api('GET', 'users', null, $made['user_id'], ['co' => 'incepxion']), 401, 'unauthorized');
    }

    // ---- (d) A Gmail of Likha or Incepxion cannot sign up ----

    public function test_a_gmail_that_belongs_to_likha_or_incepxion_cannot_sign_up(): void
    {
        $this->person('likha', 'Marketing Staff 1', 'likha.person@gmail.com');
        $this->person('incepxion', 'CEO', 'incep.person@gmail.com');
        $linked = $this->person('likha', 'Admin', 'admin.likha@example.test');
        GmailLinks::link((int) $linked->id, 'sub-linked-likha', 'linked.likha@gmail.com', (int) $linked->id, 'test');

        foreach ([['likha.person@gmail.com', 'sub-a'], ['incep.person@gmail.com', 'sub-b'], ['linked.likha@gmail.com', 'sub-c'],
            ['brand.new@gmail.com', 'sub-linked-likha']] as [$gmail, $sub]) {
            $r = $this->api('POST', 'signup/company', ['google_subject' => $sub, 'gmail' => $gmail, 'name' => 'Taken Co'], 0);
            $this->assertError($r, 409, 'account_exists');
        }
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', 'signup.request.%')->count());
    }

    // ---- (f) Cancel request ----

    public function test_cancel_by_the_requesting_gmail_while_pending(): void
    {
        $this->botRequest();
        $r = $this->cancelApi(self::NEW_GMAIL, self::NEW_SUB);
        $r->assertOk();
        $this->assertSame('cancelled', $r->json('request.status'));
        $this->assertSame('cancelled', $this->stored(self::NEW_GMAIL)['status']);
        $this->assertError($this->cancelApi(self::NEW_GMAIL, self::NEW_SUB), 409, 'not_pending');

        // Cancelled frees the Gmail: a new request may follow.
        $this->botRequest();
        $this->assertSame('pending', $this->stored(self::NEW_GMAIL)['status']);
    }

    public function test_cancel_refuses_another_google_account_another_gmail_and_a_decided_request(): void
    {
        $this->botRequest();
        $this->assertError($this->cancelApi(self::NEW_GMAIL, 'another-subject'), 404, 'not_found');
        $this->assertError($this->cancelApi('nobody@gmail.com', self::NEW_SUB), 404, 'not_found');
        $this->assertError($this->cancelApi('not-an-address', self::NEW_SUB), 422, 'invalid');
        $this->assertError($this->cancelApi(self::NEW_GMAIL, ''), 422, 'invalid');
        $this->assertSame('pending', $this->stored(self::NEW_GMAIL)['status']);

        // A person's actor is refused: cancel is the bot's sign-up call (actor 0).
        $ceo = $this->person('incepxion', 'CEO');
        $this->assertError($this->cancelApi(self::NEW_GMAIL, self::NEW_SUB, $ceo), 403, 'forbidden');
        // Unsigned: 401.
        $this->assertError($this->cancelApi(self::NEW_GMAIL, self::NEW_SUB, 0, ['secret' => 'wrong']), 401, 'unauthorized');
        $this->assertSame('pending', $this->stored(self::NEW_GMAIL)['status']);

        // Approved, then rejected: no cancel.
        $this->approveDirect((int) $this->stored(self::NEW_GMAIL)['id']);
        $this->assertError($this->cancelApi(self::NEW_GMAIL, self::NEW_SUB), 409, 'not_pending');
        $this->assertSame('approved', $this->stored(self::NEW_GMAIL)['status']);

        $this->botRequest('rej@gmail.com', 'sub-rej');
        \App\Services\CompanySignup\CompanySignup::reject((int) $this->stored('rej@gmail.com')['id'], 1, 'No.');
        $this->assertError($this->cancelApi('rej@gmail.com', 'sub-rej'), 409, 'not_pending');
    }

    public function test_cancel_is_limited_per_gmail(): void
    {
        $this->botRequest();
        for ($i = 0; $i < 30; $i++) $this->cancelApi(self::NEW_GMAIL, 'wrong-subject');
        $this->assertError($this->cancelApi(self::NEW_GMAIL, self::NEW_SUB), 429, 'slow_down');
        $this->assertSame('pending', $this->stored(self::NEW_GMAIL)['status']);
    }
}
