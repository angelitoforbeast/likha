<?php

namespace Tests\Feature\Owner385;

use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Tests\Feature\SiteIdentity\SiteIdentityTestCase;

require_once __DIR__ . '/../SiteIdentity/SiteIdentityTestCase.php';

/**
 * Spec 385 S-385.D: the release data step `users:set-owner` (production's shape: Incepxion the server's company, Likha
 * the second, both active).
 */
class SetOwnerCommandTest extends SiteIdentityTestCase
{
    /** @var list<string> every log line written during the test */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        Log::listen(function ($e) { $this->logged[] = $e->level . ' ' . $e->message . ' ' . json_encode($e->context); });
    }

    /** @return array{0: int, 1: string} exit code and output */
    private function run385(array $args): array
    {
        $code = Artisan::call('users:set-owner', $args);

        return [$code, Artisan::output()];
    }

    /** Every row of the tables the command may write, to prove a run wrote nothing. */
    private function snapshot(): array
    {
        $rows = fn (string $t) => DB::table($t)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        return [$rows('users'), $rows('employee_profiles'), $rows('app_settings')];
    }

    public function test_S_385_D_1_user_makes_an_existing_ceo_the_owner_dry_run_writes_nothing_and_a_second_run_changes_nothing(): void
    {
        $ceo = $this->person('likha', 'CEO', 'likha.ceo@example.test');
        $this->person('likha', 'CEO', 'other.ceo@example.test');

        $before = $this->snapshot();
        [$code, $out] = $this->run385(['--user' => (string) $ceo->id, '--dry-run' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("Dry run: would make user {$ceo->id} the Owner of likha (role now: CEO)", $out);
        $this->assertSame($before, $this->snapshot());

        [$code, $out] = $this->run385(['--user' => (string) $ceo->id]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("User {$ceo->id} is now the Owner of likha (was: CEO).", $out);
        $this->assertSame('Owner', DB::table('employee_profiles')->where('user_id', $ceo->id)->value('role'));
        $this->assertSame('likha', Company::ofUser($ceo->id));

        $after = $this->snapshot();
        [$code, $out] = $this->run385(['--user' => (string) $ceo->id]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('already the Owner of likha. Nothing to do.', $out);
        $this->assertSame($after, $this->snapshot());
        $this->assertStringNotContainsString('@', $out);
    }

    public function test_S_385_D_2_company_email_name_creates_an_owner_whose_password_is_never_shown_or_logged(): void
    {
        $this->person('incepxion', 'CEO', 'incepxion.ceo@example.test');
        $args = ['--company' => 'incepxion', '--email' => 'company.owner@example.test', '--name' => 'Incepxion Owner'];

        $before = $this->snapshot();
        [$code, $out] = $this->run385($args + ['--dry-run' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Dry run: would create a new account in incepxion with the role Owner', $out);
        $this->assertSame($before, $this->snapshot());

        $hashes = [];
        $original = Hash::getFacadeRoot();
        Hash::shouldReceive('make')->andReturnUsing(function ($plain) use (&$hashes, $original) {
            $hashes[] = $plain;

            return $original->make($plain);
        });
        Hash::shouldReceive('isHashed')->andReturnUsing(fn ($v) => $original->isHashed($v));
        Hash::shouldReceive('needsRehash')->andReturnUsing(fn ($v) => $original->needsRehash($v));
        Hash::shouldReceive('verifyConfiguration')->andReturnUsing(fn ($v) => $original->verifyConfiguration($v));
        [$code, $out] = $this->run385($args);
        Hash::swap($original);
        $this->assertSame(0, $code, $out);
        $user = DB::table('users')->where('email', 'company.owner@example.test')->first();
        $this->assertNotNull($user);
        $this->assertStringContainsString("Created user {$user->id} in incepxion with the role Owner.", $out);
        $profile = DB::table('employee_profiles')->where('user_id', $user->id)->first();
        $this->assertSame(['Owner', 'Incepxion Owner', 'Active'], [$profile->role, $profile->name, $profile->status]);
        $this->assertSame('incepxion', Company::ofUser((int) $user->id));
        // The password: random, long, stored only as its hash, in no output or log line, and no copy kept.
        $this->assertCount(1, $hashes);
        $plain = $hashes[0];
        $this->assertSame(64, strlen($plain));
        $this->assertTrue(Hash::check($plain, $user->password));
        $this->assertStringNotContainsString($plain, $out);
        foreach ($this->logged as $line) $this->assertStringNotContainsString($plain, $line);
        if (property_exists($user, 'password_plain')) $this->assertNull($user->password_plain);
        $this->assertStringNotContainsString('company.owner@example.test', $out);
        $this->assertStringNotContainsString('incepxion.ceo@example.test', $out);

        // A second run: the account is there and is the Owner; nothing changes.
        $after = $this->snapshot();
        [$code, $out] = $this->run385($args);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('already the Owner of incepxion. Nothing to do.', $out);
        $this->assertSame($after, $this->snapshot());
    }

    public function test_S_385_D_2_a_new_owner_of_the_servers_own_company_needs_no_row_while_it_is_alone_but_gets_one_with_two(): void
    {
        // Two active companies (this test case): the new user of the server's company gets its company row, as People does.
        [$code] = $this->run385(['--company' => 'incepxion', '--email' => 'o2@example.test', '--name' => 'O']);
        $this->assertSame(0, $code);
        $id = (int) DB::table('users')->where('email', 'o2@example.test')->value('id');
        $this->assertSame('incepxion', DB::table('app_settings')->where('key', Company::USER_PREFIX . $id)->value('value'));
    }

    public function test_S_385_D_3_it_refuses_a_second_owner_a_deactivated_user_and_an_unknown_company(): void
    {
        $owner = $this->person('likha', 'Owner');
        $ceo = $this->person('likha', 'CEO');
        $gone = $this->person('incepxion', 'CEO', status: 'Inactive');
        $taken = $this->person('likha', 'Marketing', 'used@example.test');
        $before = $this->snapshot();

        [$code, $out] = $this->run385(['--user' => (string) $ceo->id]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString("Company likha already has an active Owner (user id {$owner->id}). A company has one Owner.", $out);

        [$code, $out] = $this->run385(['--company' => 'likha', '--email' => 'new.owner@example.test', '--name' => 'Likha Owner 2']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Company likha already has an active Owner', $out);

        [$code, $out] = $this->run385(['--user' => (string) $gone->id]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString("User {$gone->id} is deactivated. Reactivate them first.", $out);

        [$code, $out] = $this->run385(['--company' => 'nosuchco', '--email' => 'a@example.test', '--name' => 'A']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Unknown company: nosuchco.', $out);

        [$code, $out] = $this->run385(['--company' => 'incepxion', '--email' => 'used@example.test', '--name' => 'A']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('This email is already used by another account.', $out);
        $this->assertStringNotContainsString('used@example.test', $out);

        foreach ([['--user' => '999999'], ['--user' => 'abc'], [], ['--user' => (string) $ceo->id, '--company' => 'likha'],
            ['--company' => 'likha', '--email' => 'z@example.test'], ['--company' => 'likha', '--email' => 'not-an-email', '--name' => 'Z']] as $args) {
            [$code] = $this->run385($args);
            $this->assertSame(1, $code, json_encode($args));
        }
        // The dry run refuses the same way.
        [$code] = $this->run385(['--user' => (string) $ceo->id, '--dry-run' => true]);
        $this->assertSame(1, $code);
        $this->assertSame($before, $this->snapshot());

        // A company that is not active on this server (Likha switched off: Incepxion is the server's company here).
        $likhaCeo = $this->person('likha', 'CEO');
        $this->assertNull(\App\Support\Company::setActive('likha', false));
        \App\Support\Company::flush();
        $before = $this->snapshot();
        [$code, $out] = $this->run385(['--company' => 'likha', '--email' => 'off.owner@example.test', '--name' => 'Off Owner']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Company likha is not active on this server.', $out);
        [$code, $out] = $this->run385(['--user' => (string) $likhaCeo->id]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('which is not active on this server.', $out);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame('Marketing', DB::table('employee_profiles')->where('user_id', $taken->id)->value('role'));
    }
}
