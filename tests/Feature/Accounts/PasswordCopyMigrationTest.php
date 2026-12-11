<?php

namespace Tests\Feature\Accounts;

use App\Support\PasswordCopy;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S-369.C: the 369 migration encrypts the stored password copies once. Each test starts from the column as it is on
 * the servers today (the 369 migration rolled back: string(255), readable values), then runs it.
 */
class PasswordCopyMigrationTest extends AccountsTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_11_369000_encrypt_password_plain_on_users.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->migration()->down();
        $this->assertSame('varchar', Schema::getColumnType('users', 'password_plain'));
    }

    public function test_S_369_C1_plain_values_become_encrypted_and_open_to_the_same_text(): void
    {
        $a = $this->userWithCopy('alpha-pass-1');
        $b = $this->userWithCopy('Ñ ünïcode & <tags> "quoted"');

        $this->migration()->up();

        $this->assertSame('text', Schema::getColumnType('users', 'password_plain'));
        foreach ([$a => 'alpha-pass-1', $b => 'Ñ ünïcode & <tags> "quoted"'] as $id => $plain) {
            $raw = $this->raw($id);
            $this->assertNotSame($plain, $raw);
            $this->assertStringNotContainsString($plain, $raw);
            $this->assertSame($plain, Crypt::decryptString($raw));
            $this->assertSame($plain, PasswordCopy::open($raw));
        }
    }

    public function test_S_369_C2_running_it_twice_changes_nothing(): void
    {
        $a = $this->userWithCopy('alpha-pass-1');
        $b = $this->userWithCopy(null);

        $this->migration()->up();
        $first = [$this->raw($a), $this->raw($b)];
        $this->migration()->up();

        $this->assertSame($first, [$this->raw($a), $this->raw($b)]);
        $this->assertSame('alpha-pass-1', PasswordCopy::open($this->raw($a)));
    }

    public function test_S_369_C3_a_value_already_encrypted_is_left_alone(): void
    {
        $sealed = Crypt::encryptString('already-sealed');
        $id = $this->userWithCopy($sealed);

        $this->migration()->up();

        $this->assertSame($sealed, $this->raw($id));
    }

    public function test_S_369_C4_null_and_empty_stay_as_they_are(): void
    {
        $null = $this->userWithCopy(null);
        $empty = $this->userWithCopy('');

        $this->migration()->up();

        $this->assertNull($this->raw($null));
        $this->assertSame('', $this->raw($empty));
    }

    public function test_S_369_C5_down_restores_readable_values_and_the_string_column(): void
    {
        $a = $this->userWithCopy('alpha-pass-1');
        $null = $this->userWithCopy(null);

        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame('varchar', Schema::getColumnType('users', 'password_plain'));
        $this->assertSame('alpha-pass-1', $this->raw($a));
        $this->assertNull($this->raw($null));
    }

    public function test_S_369_C6_down_keeps_a_value_it_cannot_open_and_never_cuts_it(): void
    {
        $this->migration()->up();
        $foreign = (new \Illuminate\Encryption\Encrypter(random_bytes(32), 'AES-256-CBC'))
            ->encryptString(str_repeat('long-password-', 10));
        $this->assertGreaterThan(255, strlen($foreign));
        $id = $this->userWithCopy($foreign);
        $a = $this->userWithCopy(Crypt::encryptString('alpha-pass-1'));

        $this->migration()->down();

        $this->assertSame($foreign, $this->raw($id));
        $this->assertSame('alpha-pass-1', $this->raw($a));
        $this->assertSame('text', Schema::getColumnType('users', 'password_plain'));
    }

    private function migration(): object
    {
        return require base_path(self::MIGRATION);
    }

    private function userWithCopy(?string $value): int
    {
        $user = $this->user('Marketing');
        DB::table('users')->where('id', $user->id)->update(['password_plain' => $value]);

        return $user->id;
    }

    private function raw(int $id): ?string
    {
        return DB::table('users')->where('id', $id)->value('password_plain');
    }
}
