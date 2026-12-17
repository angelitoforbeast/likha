<?php

namespace Tests\Feature\SiteIdentity;

use App\Models\User;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 379 S-379.C, with C.13 to C.15 (the CEO is the top account; an OIC acts only on Marketing and Data Encoders): the people of one company through the identity API.
 */
class PeopleTest extends SiteIdentityTestCase
{
    private function newPerson(array $over = []): array
    {
        return $over + ['name' => 'Nina Santos', 'email' => 'nina@example.test', 'role' => 'Data Encoder', 'password' => 'nina-pass-1', 'idempotency_key' => 'key-' . uniqid()];
    }

    public function test_C_1_a_likha_ceo_creates_a_data_encoder_who_signs_in_on_both_apps(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $j = $this->api('POST', 'users', $this->newPerson(), $ceo)->assertOk()->json('user');
        $this->assertUserShape($j);
        $this->assertSame(['likha', 'Data Encoder', 'Nina Santos'], [$j['company'], $j['role'], $j['name']]);
        $this->assertSame('likha', DB::table('app_settings')->where('key', Company::USER_PREFIX . $j['id'])->value('value'));
        $this->assertSame('Data Encoder', DB::table('employee_profiles')->where('user_id', $j['id'])->value('role'));
        $this->assertSame($ceo->id, (int) DB::table('users')->where('id', $j['id'])->value('created_by'));

        $this->allowIp('likha', '203.0.113.7');
        $this->signIn('nina@example.test', 'nina-pass-1')->assertOk(); // the bot
        $this->post('/login', ['email' => 'nina@example.test', 'password' => 'nina-pass-1'])->assertRedirect('/'); // the site
        $this->assertAuthenticatedAs(User::find($j['id']));
    }

    public function test_C_2_an_admin_creates_a_marketing_oic_and_a_marketing_oic_creates_a_marketing(): void
    {
        $admin = $this->person('likha', 'Admin');
        $oic = $this->api('POST', 'users', $this->newPerson(['email' => 'oic@example.test', 'role' => 'Marketing - OIC']), $admin)->assertOk()->json('user');
        $this->assertSame('Marketing - OIC', $oic['role']);
        $m = $this->api('POST', 'users', $this->newPerson(['email' => 'm@example.test', 'role' => 'Marketing Staff 1']), $oic['id'])->assertOk()->json('user');
        $this->assertSame(['Marketing Staff 1', 'likha'], [$m['role'], $m['company']]);
    }

    public static function refusedCreates(): array
    {
        return [
            'Marketing - OIC makes a CEO' => ['Marketing - OIC', 'CEO', 'ceo_protected'],
            'Marketing - OIC makes an Admin' => ['Marketing - OIC', 'Admin', 'forbidden'],
            'Admin makes a CEO' => ['Admin', 'CEO', 'ceo_protected'],
        ];
    }

    #[DataProvider('refusedCreates')]
    public function test_C_3_a_role_above_the_actor_is_refused(string $actorRole, string $role, string $code): void
    {
        $actor = $this->person('likha', $actorRole);
        $before = DB::table('users')->count();
        $this->assertError($this->api('POST', 'users', $this->newPerson(['role' => $role]), $actor), 403, $code);
        $this->assertSame($before, DB::table('users')->count());
    }

    public function test_C_4_the_other_companys_person_is_not_found_for_every_call_the_owner_too(): void
    {
        $other = $this->person('likha', 'Marketing Staff 1', 'l@example.test');
        $owner = $this->person('incepxion', 'CEO'); // a CEO of the server's own company: the owner
        $this->assertTrue(\App\Support\CompanyNoOwner::isOwner($owner));
        $hash = DB::table('users')->where('id', $other->id)->value('password');

        $calls = [
            ['GET', "users/{$other->id}", null],
            ['PATCH', "users/{$other->id}", ['name' => 'Changed']],
            ['POST', "users/{$other->id}/password", ['password' => 'new-pass-99']],
            ['POST', "users/{$other->id}/deactivate", null],
            ['POST', "users/{$other->id}/reactivate", null],
            ['DELETE', "users/{$other->id}/google", null],
        ];
        foreach ($calls as [$m, $p, $b]) $this->assertError($this->api($m, $p, $b, $owner), 404, 'not_found');
        $listed = array_column($this->api('GET', 'users', null, $owner)->assertOk()->json('users'), 'id');
        $this->assertNotContains($other->id, $listed);
        $this->assertSame($hash, DB::table('users')->where('id', $other->id)->value('password'));
        $this->assertSame('Marketing Staff 1 of likha', DB::table('users')->where('id', $other->id)->value('name'));
        $this->assertSame('Active', DB::table('employee_profiles')->where('user_id', $other->id)->value('status'));
    }

    public static function lowRoles(): array
    {
        return ['Marketing Staff 1' => ['Marketing Staff 1'], 'Data Encoder' => ['Data Encoder'], 'Data Encoder - OIC' => ['Data Encoder - OIC']];
    }

    #[DataProvider('lowRoles')]
    public function test_C_5_a_marketing_or_data_encoder_actor_calls_no_write(string $role): void
    {
        $actor = $this->person('likha', $role);
        $peer = $this->person('likha', 'Data Encoder');
        $this->assertError($this->api('POST', 'users', $this->newPerson(), $actor), 403, 'forbidden');
        $this->assertError($this->api('PATCH', "users/{$peer->id}", ['name' => 'X'], $actor), 403, 'forbidden');
        $this->assertError($this->api('POST', "users/{$peer->id}/password", ['password' => 'new-pass-99'], $actor), 403, 'forbidden');
        $this->assertError($this->api('POST', "users/{$peer->id}/deactivate", null, $actor), 403, 'forbidden');
        // Reads of their own company are allowed.
        $this->api('GET', "users/{$peer->id}", null, $actor)->assertOk();
    }

    public function test_C_6_an_email_in_use_in_any_case_and_any_company_is_refused(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $this->person('incepxion', 'Marketing Staff 1', 'Taken@Example.test');
        $this->assertError($this->api('POST', 'users', $this->newPerson(['email' => 'taken@example.TEST']), $ceo), 422, 'email_taken');
        $mine = $this->person('likha', 'Marketing Staff 1', 'mine@example.test');
        $this->assertError($this->api('PATCH', "users/{$mine->id}", ['email' => 'TAKEN@example.test'], $ceo), 422, 'email_taken');
    }

    public function test_C_7_an_unknown_role_is_refused_and_a_ceo_spelling_is_saved_canonical(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $this->assertError($this->api('POST', 'users', $this->newPerson(['role' => 'Janitor']), $ceo), 422, 'invalid');
        $j = $this->api('POST', 'users', $this->newPerson(['role' => ' ceo ']), $ceo)->assertOk()->json('user');
        $this->assertSame('CEO', DB::table('employee_profiles')->where('user_id', $j['id'])->value('role'));
    }

    public function test_C_8_the_last_active_ceo_is_not_deactivated_or_demoted(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $this->person('likha', 'CEO', status: 'Inactive');
        $this->person('incepxion', 'CEO'); // another company's CEO does not count
        $this->assertError($this->api('POST', "users/{$ceo->id}/deactivate", null, $ceo), 422, 'last_ceo');
        $this->assertError($this->api('PATCH', "users/{$ceo->id}", ['role' => 'Admin'], $ceo), 422, 'last_ceo');
        $second = $this->person('likha', 'CEO');
        $this->api('PATCH', "users/{$ceo->id}", ['role' => 'Admin'], $second)->assertOk();
        $this->assertError($this->api('POST', "users/{$second->id}/deactivate", null, $second), 422, 'last_ceo');
    }

    public function test_C_9_a_reset_sets_the_hash_only_ends_sessions_and_never_returns_the_password(): void
    {
        config(['session.driver' => 'database']);
        $ceo = $this->person('likha', 'CEO');
        $m = $this->person('likha', 'Marketing Staff 1');
        DB::table('users')->where('id', $m->id)->update(['remember_token' => 'old-token']);
        DB::table('sessions')->insert(['id' => 'sess-m', 'user_id' => $m->id, 'payload' => 'x', 'last_activity' => time()]);

        $r = $this->api('POST', "users/{$m->id}/password", ['password' => 'brand-new-379'], $ceo)->assertOk();
        $this->assertSame(['ok' => true], $r->json());
        $this->assertStringNotContainsString('brand-new-379', $r->getContent());
        $row = DB::table('users')->where('id', $m->id)->first();
        $this->assertTrue(Hash::check('brand-new-379', $row->password));
        $this->assertNull($row->password_plain); // no reversible copy of a password is kept
        $this->assertNotSame('old-token', $row->remember_token);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $m->id)->count());
    }

    public function test_C_10_password_length_5_is_refused_6_and_255_are_accepted(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $m = $this->person('likha', 'Marketing Staff 1');
        $this->assertError($this->api('POST', "users/{$m->id}/password", ['password' => '12345'], $ceo), 422, 'invalid');
        $this->assertError($this->api('POST', "users/{$m->id}/password", ['password' => str_repeat('x', 256)], $ceo), 422, 'invalid');
        $this->api('POST', "users/{$m->id}/password", ['password' => '123456'], $ceo)->assertOk();
        $this->api('POST', "users/{$m->id}/password", ['password' => str_repeat('x', 255)], $ceo)->assertOk();
        $this->assertError($this->api('POST', 'users', $this->newPerson(['password' => '12345']), $ceo), 422, 'invalid');
        $this->api('POST', 'users', $this->newPerson(['password' => '123456']), $ceo)->assertOk();
    }

    public function test_C_11_company_and_ids_in_the_body_are_ignored(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $j = $this->api('POST', 'users', $this->newPerson(['company' => 'incepxion', 'company_id' => 2, 'id' => 1, 'created_by' => 999]), $ceo)->assertOk()->json('user');
        $this->assertSame('likha', $j['company']);
        $this->assertSame($ceo->id, (int) DB::table('users')->where('id', $j['id'])->value('created_by'));
        $m = $this->person('likha', 'Marketing Staff 1');
        $this->api('PATCH', "users/{$m->id}", ['name' => 'Renamed', 'company' => 'incepxion', 'id' => $ceo->id], $ceo)->assertOk();
        $this->assertSame('likha', Company::ofUser($m->id));
        $this->assertSame('Renamed', DB::table('users')->where('id', $m->id)->value('name'));
        $this->assertNotSame('Renamed', DB::table('users')->where('id', $ceo->id)->value('name'));
    }

    public function test_C_12_the_same_create_twice_makes_one_account_and_the_same_answer(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $body = $this->newPerson(['idempotency_key' => 'create-nina-0001']);
        $first = $this->api('POST', 'users', $body, $ceo)->assertOk()->json();
        $second = $this->api('POST', 'users', $body, $ceo)->assertOk()->json();
        $this->assertSame($first, $second);
        $this->assertSame(1, DB::table('users')->whereRaw('LOWER(email) = ?', ['nina@example.test'])->count());
        // The same key for another email is refused.
        $this->assertError($this->api('POST', 'users', $this->newPerson(['idempotency_key' => 'create-nina-0001', 'email' => 'x@example.test']), $ceo), 422, 'idempotency_conflict');
    }

    public function test_C_13_an_admin_cannot_reset_edit_deactivate_demote_or_change_the_email_of_a_ceo(): void
    {
        $admin = $this->person('likha', 'Admin');
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $this->person('likha', 'CEO'); // not the last CEO: the refusal is the protection, not last_ceo
        $hash = DB::table('users')->where('id', $ceo->id)->value('password');
        foreach ([
            ['POST', "users/{$ceo->id}/password", ['password' => 'taken-over-1']],
            ['PATCH', "users/{$ceo->id}", ['name' => 'Changed']],
            ['PATCH', "users/{$ceo->id}", ['email' => 'mine@example.test']],
            ['PATCH', "users/{$ceo->id}", ['role' => 'Marketing Staff 1']],
            ['POST', "users/{$ceo->id}/deactivate", null],
            ['DELETE', "users/{$ceo->id}/google", null],
        ] as [$m, $p, $b]) {
            $this->assertError($this->api($m, $p, $b, $admin), 403, 'ceo_protected');
        }
        $this->assertSame($hash, DB::table('users')->where('id', $ceo->id)->value('password'));
        $this->assertSame('boss@example.test', DB::table('users')->where('id', $ceo->id)->value('email'));
        $this->assertSame('CEO', DB::table('employee_profiles')->where('user_id', $ceo->id)->value('role'));
        $this->assertSame('Active', DB::table('employee_profiles')->where('user_id', $ceo->id)->value('status'));
    }

    public function test_C_14_an_admin_cannot_promote_anyone_to_ceo_and_a_ceo_can(): void
    {
        $admin = $this->person('likha', 'Admin');
        $m = $this->person('likha', 'Marketing Staff 1');
        $this->assertError($this->api('PATCH', "users/{$m->id}", ['role' => 'CEO'], $admin), 403, 'ceo_protected');
        $this->assertSame('Marketing Staff 1', DB::table('employee_profiles')->where('user_id', $m->id)->value('role'));
        $this->api('PATCH', "users/{$m->id}", ['role' => 'Admin'], $admin)->assertOk();
        $ceo = $this->person('likha', 'CEO');
        $this->assertSame('CEO', $this->api('PATCH', "users/{$m->id}", ['role' => 'CEO'], $ceo)->assertOk()->json('user.role'));
    }

    public static function oicTargets(): array
    {
        return [
            'CEO' => ['CEO', 'ceo_protected'],
            'Admin' => ['Admin', 'forbidden'],
            'Marketing - OIC' => ['Marketing - OIC', 'forbidden'],
            'Marketing Staff 1' => ['Marketing Staff 1', null],
            'Data Encoder - OIC' => ['Data Encoder - OIC', null],
            'Data Encoder' => ['Data Encoder', null],
        ];
    }

    #[DataProvider('oicTargets')]
    public function test_C_15_a_marketing_oic_acts_only_on_marketing_and_data_encoders(string $target, ?string $code): void
    {
        $oic = $this->person('likha', 'Marketing - OIC');
        $this->person('likha', 'CEO');
        $t = $this->person('likha', $target);
        $calls = [
            ['POST', "users/{$t->id}/password", ['password' => 'new-pass-99']],
            ['PATCH', "users/{$t->id}", ['name' => 'Changed']],
            ['POST', "users/{$t->id}/deactivate", null],
            ['POST', "users/{$t->id}/reactivate", null],
        ];
        foreach ($calls as [$m, $p, $b]) {
            $r = $this->api($m, $p, $b, $oic);
            $code === null ? $r->assertOk() : $this->assertError($r, 403, $code);
        }
    }

    public function test_C_15_an_admin_acts_on_every_role_but_ceo_and_a_ceo_on_every_role(): void
    {
        $admin = $this->person('likha', 'Admin');
        $ceo = $this->person('likha', 'CEO');
        foreach (['Admin', 'Marketing - OIC', 'Marketing Staff 1', 'Data Encoder - OIC', 'Data Encoder'] as $role) {
            $t = $this->person('likha', $role);
            $this->api('POST', "users/{$t->id}/password", ['password' => 'new-pass-99'], $admin)->assertOk();
        }
        $other = $this->person('likha', 'CEO');
        $this->api('POST', "users/{$other->id}/password", ['password' => 'new-pass-99'], $ceo)->assertOk();
    }

    public function test_users_lists_the_actors_company_100_a_page(): void
    {
        $ceo = $this->person('likha', 'CEO');
        for ($i = 0; $i < 100; $i++) $this->person('likha', 'Marketing Staff 1');
        $this->person('incepxion', 'Marketing Staff 1');
        $p1 = $this->api('GET', 'users', null, $ceo)->assertOk()->json();
        $this->assertCount(100, $p1['users']);
        $this->assertSame(2, $p1['next_page']);
        $p2 = $this->api('GET', 'users?page=2', null, $ceo)->assertOk()->json();
        $this->assertCount(1, $p2['users']);
        $this->assertNull($p2['next_page']);
        foreach ([...$p1['users'], ...$p2['users']] as $u) {
            $this->assertSame('likha', $u['company']);
            $this->assertUserShape($u);
        }
    }

    public function test_deactivate_and_reactivate(): void
    {
        config(['session.driver' => 'database']);
        $ceo = $this->person('likha', 'CEO');
        $m = $this->person('likha', 'Marketing Staff 1', 'm@example.test');
        DB::table('sessions')->insert(['id' => 'sess-m', 'user_id' => $m->id, 'payload' => 'x', 'last_activity' => time()]);
        $this->assertFalse($this->api('POST', "users/{$m->id}/deactivate", null, $ceo)->assertOk()->json('user.active'));
        $this->assertSame('Inactive', DB::table('employee_profiles')->where('user_id', $m->id)->value('status'));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $m->id)->count());
        $this->assertError($this->signIn('m@example.test'), 401, 'invalid_credentials');
        $this->assertTrue($this->api('POST', "users/{$m->id}/reactivate", null, $ceo)->assertOk()->json('user.active'));
        $this->assertError($this->api('GET', 'users', null, $m->id + 1000), 403, 'forbidden');
    }

    public function test_a_deactivated_actor_is_refused(): void
    {
        $gone = $this->person('likha', 'CEO', status: 'Inactive');
        $this->person('likha', 'CEO');
        $this->assertError($this->api('GET', 'users', null, $gone), 403, 'forbidden');
    }
}
