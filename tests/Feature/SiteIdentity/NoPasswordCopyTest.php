<?php

namespace Tests\Feature\SiteIdentity;

use Illuminate\Support\Facades\DB;

/**
 * Spec 379: no reversible copy of a password is written anywhere. users.password_plain stays NULL after every
 * create and reset (a reset also clears an old copy); the one-way hash is the only stored form. The move tool's copy of
 * users is in Tests\Feature\CompanyMove\PasswordCopyNotMovedTest.
 */
class NoPasswordCopyTest extends SiteIdentityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
    }

    private function copyOf(string $email): ?string
    {
        return DB::table('users')->where('email', $email)->value('password_plain');
    }

    public function test_a_create_on_accounts_writes_no_copy(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $this->actingAs($ceo)->post('/accounts', ['name' => 'New One', 'email' => 'new-acc@example.test', 'role' => 'Marketing',
            'password' => 'secret-379', 'password_confirmation' => 'secret-379'])->assertSessionHasNoErrors();
        $this->assertNotNull(DB::table('users')->where('email', 'new-acc@example.test')->value('password'));
        $this->assertNull($this->copyOf('new-acc@example.test'));
    }

    public function test_a_create_on_the_api_writes_no_copy(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $this->api('POST', 'users', ['idempotency_key' => 'create-no-copy-1', 'name' => 'Api One', 'email' => 'new-api@example.test',
            'password' => 'secret-379', 'role' => 'Marketing'], $ceo)->assertOk();
        $this->assertNull($this->copyOf('new-api@example.test'));
        $this->signIn('new-api@example.test', 'secret-379', '203.0.113.7')->assertStatus(403); // signs in with the hash (IP not on the list)
    }

    public function test_a_reset_on_owner_users_and_on_the_api_writes_no_copy_and_clears_an_old_one(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $a = $this->person('likha', 'Marketing', 'reset-a@example.test');
        $b = $this->person('likha', 'Marketing', 'reset-b@example.test');
        DB::table('users')->whereIn('id', [$a->id, $b->id])->update(['password_plain' => 'an-old-sealed-copy']);

        $this->actingAs($ceo)->postJson("/owner/users/{$a->id}/password", ['password' => 'new-pass-a'])->assertOk();
        $this->api('POST', "users/{$b->id}/password", ['password' => 'new-pass-b'], $ceo)->assertOk();

        $this->assertNull($this->copyOf('reset-a@example.test'));
        $this->assertNull($this->copyOf('reset-b@example.test'));
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('new-pass-b', (string) DB::table('users')->where('id', $b->id)->value('password')));
    }

    public function test_a_name_email_or_role_change_writes_no_copy(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $m = $this->person('likha', 'Marketing', 'change@example.test');
        $this->api('PATCH', "users/{$m->id}", ['name' => 'Changed', 'email' => 'changed@example.test', 'role' => 'Data Encoder'], $ceo)->assertOk();
        $this->assertNull($this->copyOf('changed@example.test'));
    }

    public function test_no_code_reads_or_decrypts_a_password_copy(): void
    {
        $this->assertFileDoesNotExist(base_path('app/Support/PasswordCopy.php'));
        $files = array_merge(
            iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS))),
            array_map(fn ($p) => new \SplFileInfo($p), glob(base_path('database/migrations/*.php'))),
            iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('resources/views'), \FilesystemIterator::SKIP_DOTS))),
        );
        foreach ($files as $file) {
            $src = file_get_contents($file->getPathname());
            $this->assertStringNotContainsString('PasswordCopy', $src, $file->getPathname());
            if (str_contains($src, 'password_plain')) {
                $this->assertDoesNotMatchRegularExpression('/decrypt/i', $src, $file->getPathname() . ' reads the password copy');
            }
        }
    }
}
