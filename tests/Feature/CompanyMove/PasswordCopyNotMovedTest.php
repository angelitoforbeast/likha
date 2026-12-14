<?php

namespace Tests\Feature\CompanyMove;

use App\Support\CompanyMove\SourceAppKey;
use Illuminate\Support\Facades\Artisan;

/**
 * Spec 379: no reversible copy of a password is kept, so the move tool never carries users.password_plain: a copy still
 * on the source is written as NULL on the target (the hash moves as it is), it needs no source key, and --verify and
 * company:check pass with the column NULL.
 */
class PasswordCopyNotMovedTest extends MoveTestCase
{
    private const O = self::OFFSET;

    private function run_(array $args): array
    {
        $code = Artisan::call('company:move', ['--from' => 'likha', '--target-is-copy' => true] + $args);

        return [$code, str_replace("\r", '', Artisan::output())];
    }

    public function test_a_copy_on_the_source_is_written_as_null_and_the_hash_moves_unchanged(): void
    {
        $this->user($this->src(), 1, 'one@likha.test', ['password_plain' => $this->sourceEncrypt('pw-1')]);
        $this->src()->table('users')->where('id', 1)->update(['password' => '$2y$10$abcdefghijklmnopqrstuv']);
        $this->user($this->src(), 2, 'two@likha.test');

        [$code, $out] = $this->run_(['--plan' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('users.password_plain', $out);

        [$code, $out] = $this->run_(['--phase' => 'setup']);
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('pw-1', $out);
        $moved = $this->tgt()->table('users')->where('id', self::O + 1)->first();
        $this->assertNull($moved->password_plain);
        $this->assertSame('$2y$10$abcdefghijklmnopqrstuv', $moved->password);

        [$code, $out] = $this->run_(['--verify' => true, '--table' => ['users']]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/^users\s+OK /m', $out);
    }

    public function test_a_copy_on_the_source_needs_no_source_key(): void
    {
        $this->user($this->src(), 1, 'one@likha.test', ['password_plain' => $this->sourceEncrypt('pw-1')]);
        unlink($this->keyFile);
        SourceAppKey::flush('likha');

        [$code, $out] = $this->run_(['--plan' => true]);
        $this->assertStringNotContainsString('users.password_plain', $out);
        $this->assertSame(0, $code, $out);
    }

    public function test_with_the_column_null_on_both_sides_setup_verify_and_company_check_pass(): void
    {
        $this->user($this->src(), 1, 'one@likha.test');
        $this->user($this->tgt(), 1, 'one@incepxion.test');

        [$code, $out] = $this->run_(['--phase' => 'setup']);
        $this->assertSame(0, $code, $out);
        [$code, $out] = $this->run_(['--verify' => true, '--table' => ['users']]);
        $this->assertSame(0, $code, $out);
        $this->assertSame(0, $this->tgt()->table('users')->whereNotNull('password_plain')->count());

        $this->assertSame(0, Artisan::call('company:check'), Artisan::output());
    }
}
