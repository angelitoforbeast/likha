<?php

namespace Tests\Feature\Accounts;

use App\Support\PasswordCopy;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;

/**
 * S-369.A, B and D: the password copy is stored encrypted, the CEO still reads it on /owner/users, nobody else gets
 * it, and a value encrypted with another key shows "—" without breaking the page.
 */
class PasswordCopyTest extends AccountsTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_11_369000_encrypt_password_plain_on_users.php';

    // S-369.A ------------------------------------------------------------------------------------------------

    /** Spec 379: no reversible copy is kept any more; the new account has only its hash. */
    public function test_S_369_A1_a_new_account_stores_no_copy(): void
    {
        $this->actingAs($this->user('CEO'))->post('/accounts', $this->form())->assertSessionHasNoErrors();

        $this->assertNull($this->rawOf('nina@example.test'));
    }

    /** Spec 379: a reset stores no copy and clears an old one. */
    public function test_S_369_A2_a_password_set_by_the_ceo_stores_no_copy(): void
    {
        $ceo = $this->user('CEO');
        $staff = $this->user('Marketing', 'Staff', 'staff@example.test');
        DB::table('users')->where('id', $staff->id)->update(['password_plain' => 'an-old-copy']);

        $this->actingAs($ceo)
            ->postJson(route('owner.users.password', $staff->id), ['password' => 'ceo-set-pass-2'])
            ->assertOk()
            ->assertExactJson(['ok' => true, 'id' => $staff->id]); // the reset never sends the password back

        $this->assertNull($this->rawOf('staff@example.test'));
    }

    /** Spec 379: two saves of the same password leave no copy either time, and the hash still checks. */
    public function test_S_369_A3_two_saves_of_the_same_password_store_no_copy(): void
    {
        $ceo = $this->user('CEO');
        $staff = $this->user('Marketing', 'Staff', 'staff@example.test');

        $this->actingAs($ceo)->postJson(route('owner.users.password', $staff->id), ['password' => 'same-pass-3'])->assertOk();
        $this->actingAs($ceo)->postJson(route('owner.users.password', $staff->id), ['password' => 'same-pass-3'])->assertOk();

        $this->assertNull($this->rawOf('staff@example.test'));
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('same-pass-3', (string) DB::table('users')->where('id', $staff->id)->value('password')));
    }

    // S-369.B ------------------------------------------------------------------------------------------------

    /** The copy is still sealed, but no page shows it, the CEO included. */
    public function test_S_369_B1_a_copy_set_before_the_migration_is_sealed_and_never_shown(): void
    {
        $ceo = $this->user('CEO');
        (require base_path(self::MIGRATION))->down();
        $old = $this->user('Marketing', 'Old Staff', 'old@example.test');
        DB::table('users')->where('id', $old->id)->update(['password_plain' => 'old-plain-pass']);
        (require base_path(self::MIGRATION))->up();
        $this->assertSealed('old-plain-pass', $this->rawOf('old@example.test'));

        $tr = $this->rowOf($this->actingAs($ceo)->get('/owner/users')->assertOk()->getContent(), 'old@example.test');

        $this->assertStringNotContainsString('old-plain-pass', $tr);
        $this->assertStringContainsString('data-reset="' . $old->id . '"', $tr);
    }

    /** Passwords set after the migration are not shown either. */
    public function test_S_369_B2_a_password_set_after_the_migration_is_never_shown(): void
    {
        $ceo = $this->user('CEO');
        $staff = $this->user('Marketing', 'Staff', 'staff@example.test');
        $this->actingAs($ceo)->postJson(route('owner.users.password', $staff->id), ['password' => 'new-pass-<&>"'])->assertOk();
        $this->actingAs($ceo)->post('/accounts', $this->form())->assertSessionHasNoErrors();

        $html = $this->actingAs($ceo)->get('/owner/users')->assertOk()->getContent();

        $staffRow = $this->rowOf($html, 'staff@example.test');
        $this->assertStringNotContainsString('new-pass-', $staffRow);
        $this->assertStringNotContainsString('data-pw', $html);
        $this->assertStringNotContainsString('nina-pass-1', $html);
        $this->assertNull($this->rawOf('nina@example.test'));
    }

    /** Every row the CEO may reset has only the reset button. */
    public function test_S_369_B3_a_user_never_given_a_copy_has_only_the_reset(): void
    {
        $ceo = $this->user('CEO');
        $this->user('Marketing', 'Old Staff', 'old@example.test');

        $tr = $this->rowOf($this->actingAs($ceo)->get('/owner/users')->assertOk()->getContent(), 'old@example.test');

        $this->assertStringNotContainsString('not set via this page', $tr);
        $this->assertStringContainsString('Reset password', $tr);
    }

    public function test_S_369_B4_a_non_ceo_gets_404_and_no_password(): void
    {
        $staff = $this->user('Marketing - OIC', 'Olivia', 'olivia@example.test');
        $other = $this->user('Marketing', 'Other', 'other@example.test');
        DB::table('users')->where('id', $other->id)->update(['password_plain' => PasswordCopy::seal('other-secret-4')]);

        $get = $this->actingAs($staff)->get('/owner/users')->assertNotFound();
        $post = $this->actingAs($staff)
            ->postJson(route('owner.users.password', $other->id), ['password' => 'forged-pass-5'])
            ->assertNotFound();

        foreach ([$get, $post] as $response) {
            $body = $response->getContent();
            $this->assertStringNotContainsString('other-secret-4', $body);
            $this->assertStringNotContainsString('forged-pass-5', $body);
            $this->assertStringNotContainsString($this->rawOf('other@example.test'), $body);
        }
        $this->assertSame('other-secret-4', PasswordCopy::open($this->rawOf('other@example.test')));
    }

    // S-369.D ------------------------------------------------------------------------------------------------

    /** The page no longer decrypts anything; it loads whatever the stored copies are. */
    public function test_S_369_D1_a_value_encrypted_with_another_key_is_never_read_and_the_page_loads(): void
    {
        $ceo = $this->user('CEO');
        $moved = $this->user('Marketing', 'Moved Staff', 'moved@example.test');
        $foreign = (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('other-server-pass');
        DB::table('users')->where('id', $moved->id)->update(['password_plain' => $foreign]);
        $staff = $this->user('Marketing', 'Staff', 'staff@example.test');
        DB::table('users')->where('id', $staff->id)->update(['password_plain' => PasswordCopy::seal('readable-pass-6')]);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = $e->message . ' ' . json_encode($e->context);
        });

        $html = $this->actingAs($ceo)->get('/owner/users')->assertOk()->getContent();

        $tr = $this->rowOf($html, 'moved@example.test');
        $this->assertStringContainsString('data-reset="' . $moved->id . '"', $tr);
        $this->assertStringNotContainsString($foreign, $html);
        $this->assertStringNotContainsString('other-server-pass', $html);
        $this->assertStringNotContainsString('readable-pass-6', $html);
        // Nothing about the copy reaches the log (the layout's own unrelated warnings may be there in this test base).
        foreach ($logged as $line) {
            $this->assertDoesNotMatchRegularExpression('/decrypt|MAC|payload|password/i', $line);
            $this->assertStringNotContainsString($foreign, $line);
        }
    }

    /** A damaged copy is never read either. */
    public function test_S_369_D2_a_damaged_or_old_plain_value_is_never_shown(): void
    {
        $ceo = $this->user('CEO');
        $damaged = $this->user('Marketing', 'Damaged', 'damaged@example.test');
        DB::table('users')->where('id', $damaged->id)->update(['password_plain' => 'not-encrypted-at-all']);

        $html = $this->actingAs($ceo)->get('/owner/users')->assertOk()->getContent();

        $tr = $this->rowOf($html, 'damaged@example.test');
        $this->assertStringContainsString('data-reset="' . $damaged->id . '"', $tr);
        $this->assertStringNotContainsString('not-encrypted-at-all', $html);
    }

    public function test_S_369_D3_a_value_sealed_with_a_previous_app_key_still_opens(): void
    {
        $oldKey = random_bytes(32);
        $sealed = (new Encrypter($oldKey, 'AES-256-CBC'))->encryptString('previous-key-pass');
        $this->app->forgetInstance('encrypter');
        config(['app.previous_keys' => ['base64:' . base64_encode($oldKey)]]);
        Crypt::clearResolvedInstance('encrypter');

        $this->assertSame('previous-key-pass', PasswordCopy::open($sealed));
    }

    private function assertSealed(string $plain, ?string $raw): void
    {
        $this->assertNotNull($raw);
        $this->assertNotSame($plain, $raw);
        $this->assertStringNotContainsString($plain, $raw);
        $this->assertSame($plain, Crypt::decryptString($raw));
    }

    private function rawOf(string $email): ?string
    {
        return DB::table('users')->where('email', $email)->value('password_plain');
    }

    /** The <tr> of /owner/users that holds this email. */
    private function rowOf(string $html, string $email): string
    {
        foreach (preg_split('/<tr\b/', $html) as $chunk) {
            if (str_contains($chunk, $email)) {
                return explode('</tr>', $chunk)[0];
            }
        }
        $this->fail("No row for $email on /owner/users.");
    }
}
