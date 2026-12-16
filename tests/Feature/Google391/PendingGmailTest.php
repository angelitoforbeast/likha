<?php

namespace Tests\Feature\Google391;

use App\Services\GoogleSignIn\GmailRefused;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;

require_once __DIR__ . '/Google391TestCase.php';

/** Spec 391 S-391.B.2: the Owner, a CEO (and an Admin) set or clear another person's Gmail on the accounts screen. */
class PendingGmailTest extends Google391TestCase
{
    private const SUB = '330000000000000000391';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
    }

    private function setGmail($actor, $target, ?string $gmail): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($actor)->postJson(self::LIKHA . "/owner/users/{$target->id}/gmail", ['gmail' => $gmail]);
    }

    public function test_B_2_a_ceo_sets_a_pending_gmail_and_the_staff_members_first_google_sign_in_with_it_links(): void
    {
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $staff = $this->person('likha', 'Marketing', 'staff@example.test');
        Log::spy();

        $this->setGmail($ceo, $staff, ' Sam.Personal@Gmail.com ')->assertOk()->assertJsonPath('gmail', ['state' => 'pending', 'address' => 'sa•••@gmail.com']);
        $this->assertSame('sam.personal@gmail.com', $this->row($staff)->google_pending_email);
        Log::shouldHaveReceived('info')->with('GMAIL_LINK_CHANGE', Mockery::on(fn ($c) => $c['actor'] === $ceo->id && $c['user'] === $staff->id
            && $c['action'] === 'manager_set' && $c['old'] === null && $c['new'] === 'pending sa•••@gmail.com' && isset($c['at'])));

        $this->signOut();
        $this->googleSignIn(self::LIKHA, self::SUB, 'sam.personal@gmail.com')->assertRedirect('/');
        $this->assertAuthenticatedAs($staff);
        $row = $this->row($staff);
        $this->assertSame(self::SUB, $row->google_subject);
        $this->assertSame('sam.personal@gmail.com', $row->google_email);
        $this->assertNull($row->google_pending_email);
        Log::shouldHaveReceived('info')->with('GMAIL_LINK_CHANGE', Mockery::on(fn ($c) => $c['user'] === $staff->id && $c['action'] === 'first_sign_in'
            && $c['old'] === 'pending sa•••@gmail.com' && $c['new'] === 'linked sa•••@gmail.com'));
    }

    public function test_B_2_a_different_gmail_is_refused_even_the_accounts_own_email(): void
    {
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $staff = $this->person('likha', 'Marketing', 'sam@gmail.com');
        $this->setGmail($ceo, $staff, 'sam.personal@gmail.com')->assertOk();
        $this->signOut();

        // Spec 414: a Gmail of no account (someone.else@) is offered "Create your company" instead of the refusal; the
        // account's own email (sam@, known) is refused as before. Neither signs in nor links.
        foreach (['someone.else@gmail.com' => '/signup/company', 'sam@gmail.com' => null] as $gmail => $to) {
            $r = $this->googleSignIn(self::LIKHA, self::SUB, $gmail);
            if ($to !== null) $r->assertRedirect($to);
            else $r->assertRedirect('/login')->assertSessionHasErrors(['email' => GmailRefused::NOT_LINKED]);
            $this->assertGuest();
            $this->signOut();
        }
        $row = $this->row($staff);
        $this->assertNull($row->google_subject);
        $this->assertSame('sam.personal@gmail.com', $row->google_pending_email);
    }

    public function test_B_2_a_gmail_another_account_uses_is_refused(): void
    {
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $staff = $this->person('likha', 'Marketing', 'staff@example.test');
        $other = $this->person('likha', 'Marketing', 'other@gmail.com');
        $linked = $this->person('likha', 'Marketing', 'linked@example.test');
        DB::table('users')->where('id', $linked->id)->update(['google_subject' => 'x', 'google_email' => 'linked.g@gmail.com']);
        $waiting = $this->person('likha', 'Marketing', 'waiting@example.test');
        $this->setGmail($ceo, $waiting, 'waiting.g@gmail.com')->assertOk();
        $ina = $this->person('incepxion', 'Marketing', 'ina@gmail.com'); // another company's account email counts too

        foreach (['Other@gmail.com', 'linked.g@gmail.com', 'waiting.g@gmail.com', 'ina@gmail.com'] as $used) {
            $this->setGmail($ceo, $staff, $used)->assertStatus(422)->assertJsonPath('message', GmailRefused::GMAIL_TAKEN);
        }
        $this->setGmail($ceo, $staff, 'not-an-address')->assertStatus(422)->assertJsonPath('message', GmailRefused::BAD_GMAIL);
        $this->assertNull($this->row($staff)->google_pending_email);
    }

    public function test_B_2_a_new_gmail_replaces_a_link_and_clearing_removes_link_and_pending(): void
    {
        $owner = $this->person('likha', 'Owner', 'owner@example.test');
        $staff = $this->person('likha', 'Marketing', 'staff@example.test');
        DB::table('users')->where('id', $staff->id)->update(['google_subject' => self::SUB, 'google_email' => 'old.g@gmail.com']);

        $this->setGmail($owner, $staff, 'old.g@gmail.com')->assertOk()->assertJsonPath('gmail.state', 'linked'); // the same: kept
        $this->assertSame(self::SUB, $this->row($staff)->google_subject);

        $this->setGmail($owner, $staff, 'new.g@gmail.com')->assertOk()->assertJsonPath('gmail.state', 'pending');
        $row = $this->row($staff);
        $this->assertNull($row->google_subject);
        $this->assertSame('new.g@gmail.com', $row->google_pending_email);

        Log::spy();
        $this->setGmail($owner, $staff, null)->assertOk()->assertJsonPath('gmail', ['state' => 'none', 'address' => null]);
        $row = $this->row($staff);
        $this->assertNull($row->google_subject);
        $this->assertNull($row->google_pending_email);
        Log::shouldHaveReceived('info')->with('GMAIL_LINK_CHANGE', Mockery::on(fn ($c) => $c['action'] === 'manager_clear' && $c['actor'] === $owner->id
            && $c['old'] === 'pending ne•••@gmail.com' && $c['new'] === null));
    }

    public function test_B_2_who_may_set_whose_gmail(): void
    {
        $owner = $this->person('likha', 'Owner', 'owner@example.test');
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $admin = $this->person('likha', 'Admin', 'admin@example.test');
        $staff = $this->person('likha', 'Marketing', 'staff@example.test');

        $this->setGmail($owner, $ceo, 'boss.g@gmail.com')->assertOk();
        $this->setGmail($ceo, $owner, 'owner.g@gmail.com')->assertStatus(403)->assertJsonPath('error', 'owner_protected');
        $this->setGmail($admin, $ceo, 'boss.h@gmail.com')->assertStatus(403)->assertJsonPath('error', 'ceo_protected');
        $this->setGmail($admin, $staff, 'staff.g@gmail.com')->assertOk(); // the Admin edits accounts on this screen
        $this->setGmail($this->person('likha', 'Marketing - OIC'), $staff, 'staff.h@gmail.com')->assertNotFound();
        $this->assertSame('boss.g@gmail.com', $this->row($ceo)->google_pending_email);
        $this->assertNull($this->row($owner)->google_pending_email);
        $this->assertSame('staff.g@gmail.com', $this->row($staff)->google_pending_email);
    }
}
