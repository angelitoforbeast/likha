<?php

namespace Tests\Feature\Google391;

use App\Services\GoogleSignIn\GmailRefused;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;

require_once __DIR__ . '/Google391TestCase.php';

/** Spec 391 S-391.B.1: a person links and unlinks their own Gmail from /profile. */
class ProfileGmailTest extends Google391TestCase
{
    private const SUB = '220000000000000000391';
    private const IP = '198.51.100.7';

    protected function setUp(): void
    {
        parent::setUp();
        $this->allowIp('likha', self::IP);
        $this->withServerVariables(['REMOTE_ADDR' => self::IP]);
    }

    private function linkRound(string $sub, string $email, array $over = []): \Illuminate\Testing\TestResponse
    {
        [$state, $nonce, $q] = $this->startTrip(self::LIKHA, 'POST', '/auth/google/link');
        $this->assertSame(self::LIKHA . '/auth/google/callback', $q['redirect_uri']);
        $this->fakeGoogle($this->claims($sub, $email, $nonce, $over));

        return $this->get(self::LIKHA . '/auth/google/callback?' . http_build_query(['state' => $state, 'code' => 'c']));
    }

    public function test_B_1_a_person_links_their_own_gmail_and_then_signs_in_with_it(): void
    {
        $m = $this->person('likha', 'Marketing', 'mara@example.test');
        $html = $this->actingAs($m)->get(self::LIKHA . '/profile')->assertOk()->getContent();
        $this->assertStringContainsString('data-gmail-state="none"', $html);
        $this->assertStringContainsString('data-gmail-link', $html);
        Log::spy();

        $this->linkRound(self::SUB, 'Mara.Personal@gmail.com')->assertRedirect('/profile')->assertSessionHas('status');
        $row = $this->row($m);
        $this->assertSame(self::SUB, $row->google_subject);
        $this->assertSame('mara.personal@gmail.com', $row->google_email);
        Log::shouldHaveReceived('info')->with('GMAIL_LINK_CHANGE', Mockery::on(fn ($c) => $c['actor'] === $m->id && $c['user'] === $m->id
            && $c['action'] === 'own_link' && $c['new'] === 'linked ma•••@gmail.com'));
        $html = $this->get(self::LIKHA . '/profile')->assertOk()->getContent();
        $this->assertStringContainsString('data-gmail-state="linked"', $html);
        $this->assertStringContainsString('ma•••@gmail.com', $html);
        $this->assertStringNotContainsString('mara.personal@gmail.com', $html);

        $this->signOut();
        $this->googleSignIn(self::LIKHA, self::SUB, 'mara.personal@gmail.com')->assertRedirect('/');
        $this->assertAuthenticatedAs($m);
    }

    public function test_B_1_a_person_unlinks_their_gmail(): void
    {
        $m = $this->person('likha', 'Marketing', 'mara@example.test');
        DB::table('users')->where('id', $m->id)->update(['google_subject' => self::SUB, 'google_email' => 'mara.g@gmail.com']);
        Log::spy();

        $this->actingAs($m)->post(self::LIKHA . '/auth/google/unlink')->assertRedirect('/profile');
        $row = $this->row($m);
        $this->assertNull($row->google_subject);
        $this->assertNull($row->google_email);
        Log::shouldHaveReceived('info')->with('GMAIL_LINK_CHANGE', Mockery::on(fn ($c) => $c['action'] === 'own_unlink' && $c['old'] === 'linked ma•••@gmail.com' && $c['new'] === null));

        $this->signOut();
        // Spec 414: the unlinked Gmail now belongs to no account: it is not signed in (it is offered "Create your company").
        $this->googleSignIn(self::LIKHA, self::SUB, 'mara.g@gmail.com')->assertRedirect('/signup/company');
        $this->assertGuest();
        $this->assertNull($this->row($m)->google_subject);
    }

    public function test_B_1_a_google_account_already_linked_to_someone_else_is_refused(): void
    {
        $other = $this->person('likha', 'Marketing', 'other@example.test');
        DB::table('users')->where('id', $other->id)->update(['google_subject' => self::SUB]);
        $m = $this->person('likha', 'Marketing', 'mara@example.test');

        $this->actingAs($m);
        $this->linkRound(self::SUB, 'shared@gmail.com')->assertRedirect('/profile')->assertSessionHasErrors(['gmail' => GmailRefused::TAKEN]);
        $this->assertNull($this->row($m)->google_subject);
        $this->assertSame((string) $other->id, (string) DB::table('users')->where('google_subject', self::SUB)->value('id'));
    }

    public function test_B_1_a_link_completes_only_for_the_person_who_started_it(): void
    {
        $a = $this->person('likha', 'Marketing', 'a@example.test');
        $b = $this->person('likha', 'Marketing', 'b@example.test');
        $this->actingAs($a);
        [$state, $nonce] = $this->startTrip(self::LIKHA, 'POST', '/auth/google/link');
        $this->fakeGoogle($this->claims(self::SUB, 'a@gmail.com', $nonce));
        $this->actingAs($b)->get(self::LIKHA . '/auth/google/callback?' . http_build_query(['state' => $state, 'code' => 'c']))
            ->assertRedirect('/profile')->assertSessionHasErrors(['gmail' => GmailRefused::WRONG_PERSON]);
        $this->assertNull($this->row($a)->google_subject);
        $this->assertNull($this->row($b)->google_subject);
    }

    public function test_B_1_an_unconfirmed_gmail_is_not_linked(): void
    {
        $m = $this->person('likha', 'Marketing', 'mara@example.test');
        $this->actingAs($m);
        $this->linkRound(self::SUB, 'mara@gmail.com', ['email_verified' => false])->assertSessionHasErrors(['gmail' => GmailRefused::UNVERIFIED]);
        $this->assertNull($this->row($m)->google_subject);
    }

    public function test_B_1_without_the_keys_the_card_shows_the_state_and_no_buttons(): void
    {
        $m = $this->person('likha', 'Marketing', 'mara@example.test');
        DB::table('users')->where('id', $m->id)->update(['google_pending_email' => 'mara.g@gmail.com']);
        $this->googleOn(false);
        $html = $this->actingAs($m)->get(self::LIKHA . '/profile')->assertOk()->getContent();
        $this->assertStringContainsString('data-gmail-state="pending"', $html);
        $this->assertStringContainsString('ma•••@gmail.com', $html);
        $this->assertStringNotContainsString('data-gmail-link', $html);
        $this->assertStringNotContainsString('/auth/google', $html);
    }

    public function test_B_1_link_and_unlink_need_a_signed_in_person(): void
    {
        $this->post(self::LIKHA . '/auth/google/link')->assertRedirect('/login');
        $this->post(self::LIKHA . '/auth/google/unlink')->assertRedirect('/login');
    }

    private function refused($r): void
    {
        $r->assertRedirect('/login')->assertSessionHasErrors(['email' => GmailRefused::NOT_LINKED]);
        $this->assertGuest();
    }
}
