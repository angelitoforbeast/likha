<?php

namespace Tests\Feature\Accounts;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S-369.C, as spec 379 left it: the 369 migration changes only the column type of users.password_plain. It never reads,
 * seals or opens a value (spec 379 keeps no password copy; 2026_12_15_379200 clears them). Each test starts from the
 * column as it was before 369 (string(255)), then runs it.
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

    public function test_S_369_C1_up_makes_the_column_text_and_touches_no_value(): void
    {
        $a = $this->userWithCopy('alpha-pass-1');
        $null = $this->userWithCopy(null);

        $this->migration()->up();

        $this->assertSame('text', Schema::getColumnType('users', 'password_plain'));
        $this->assertSame('alpha-pass-1', $this->raw($a)); // left for the clearing migration, never sealed again
        $this->assertNull($this->raw($null));
    }

    public function test_S_369_C2_running_it_twice_changes_nothing(): void
    {
        $a = $this->userWithCopy('alpha-pass-1');

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame('text', Schema::getColumnType('users', 'password_plain'));
        $this->assertSame('alpha-pass-1', $this->raw($a));
    }

    public function test_S_369_C5_down_restores_the_string_column(): void
    {
        $null = $this->userWithCopy(null);

        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame('varchar', Schema::getColumnType('users', 'password_plain'));
        $this->assertNull($this->raw($null));
    }

    public function test_S_369_C6_down_keeps_a_long_value_and_the_text_column_never_cutting_it(): void
    {
        $this->migration()->up();
        $long = str_repeat('x', 300);
        $id = $this->userWithCopy($long);

        $this->migration()->down();

        $this->assertSame($long, $this->raw($id));
        $this->assertSame('text', Schema::getColumnType('users', 'password_plain'));
    }

    /** Spec 379: rolling the 369 migration back never turns a copy into readable text again. */
    public function test_S_369_C7_down_never_decrypts_a_copy(): void
    {
        $this->migration()->up();
        $sealed = Crypt::encryptString('alpha-pass-1');
        $id = $this->userWithCopy($sealed);

        $this->migration()->down();

        $this->assertSame($sealed, $this->raw($id));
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
