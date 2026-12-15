<?php

namespace Tests\Feature\Google391;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;

require_once __DIR__ . '/Google391TestCase.php';

/**
 * Spec 391 S-391.D.1: the identity API gives the Gmail state when asked (`?gmail=1`), as a sibling of `user` / `users`,
 * and is byte-for-byte the 379 answer otherwise (the 379/385/389 tests run unchanged; the bot's parser takes `user` as
 * exactly eight fields).
 */
class IdentityGmailTest extends Google391TestCase
{
    public function test_D_1_users_and_users_id_with_gmail_1_carry_the_state_beside_the_unchanged_user(): void
    {
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $linked = $this->person('likha', 'Marketing', 'linked@example.test');
        $pending = $this->person('likha', 'Marketing', 'pending@example.test');
        DB::table('users')->where('id', $linked->id)->update(['google_subject' => 's1', 'google_email' => 'lin.ked@gmail.com']);
        DB::table('users')->where('id', $pending->id)->update(['google_pending_email' => 'pen.ding@gmail.com']);

        $j = $this->api('GET', "users/{$linked->id}?gmail=1", null, $ceo)->assertOk()->json();
        $this->assertSame(['user', 'gmail'], array_keys($j));
        $this->assertUserShape($j['user']);
        $this->assertTrue($j['user']['google_linked']);
        $this->assertSame(['state' => 'linked', 'address' => 'li•••@gmail.com'], $j['gmail']);

        $j = $this->api('GET', 'users?gmail=1', null, $ceo)->assertOk()->json();
        $this->assertSame(['users', 'next_page', 'gmail'], array_keys($j));
        foreach ($j['users'] as $u) $this->assertUserShape($u);
        $this->assertSame(['state' => 'pending', 'address' => 'pe•••@gmail.com'], $j['gmail'][(string) $pending->id]);
        $this->assertSame(['state' => 'none', 'address' => null], $j['gmail'][(string) $ceo->id]);
        $this->assertSame(['state' => 'linked', 'address' => 'li•••@gmail.com'], $j['gmail'][(string) $linked->id]);
        $this->assertStringNotContainsString('pen.ding@gmail.com', $this->api('GET', 'users?gmail=1', null, $ceo)->getContent());
    }

    public function test_D_1_without_gmail_1_every_answer_is_as_in_379(): void
    {
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $m = $this->person('likha', 'Marketing', 'm@example.test');
        DB::table('users')->where('id', $m->id)->update(['google_pending_email' => 'm.g@gmail.com']);
        $this->assertSame(['user'], array_keys($this->api('GET', "users/{$m->id}", null, $ceo)->assertOk()->json()));
        $this->assertSame(['users', 'next_page'], array_keys($this->api('GET', 'users', null, $ceo)->assertOk()->json()));
        $this->assertSame(['user'], array_keys($this->signIn('boss@example.test')->assertOk()->json()));
        $this->assertFalse($this->api('GET', "users/{$m->id}", null, $ceo)->json('user.google_linked'), 'a pending Gmail is not a link');
    }

    public function test_D_1_the_bots_sign_in_google_keeps_working_and_can_ask_for_the_state(): void
    {
        $m = $this->person('likha', 'Marketing', 'm@example.test');
        DB::table('users')->where('id', $m->id)->update(['google_subject' => 'bot-sub', 'google_email' => 'mm.g@gmail.com']);
        $this->allowIp('likha', '203.0.113.7');
        $j = $this->api('POST', 'sign-in-google', ['google_subject' => 'bot-sub', 'client_ip' => '203.0.113.7'], 0)->assertOk()->json();
        $this->assertSame(['user'], array_keys($j));
        $this->assertSame($m->id, $j['user']['id']);
        $j = $this->api('POST', 'sign-in-google?gmail=1', ['google_subject' => 'bot-sub', 'client_ip' => '203.0.113.7'], 0)->assertOk()->json();
        $this->assertSame(['user', 'gmail'], array_keys($j));
        $this->assertSame('linked', $j['gmail']['state']);
    }

    public function test_D_1_a_link_through_the_api_keeps_the_gmail_clears_a_pending_one_and_is_logged(): void
    {
        $m = $this->person('likha', 'Marketing', 'm@example.test');
        DB::table('users')->where('id', $m->id)->update(['google_pending_email' => 'waiting.g@gmail.com']);
        Log::spy();
        $j = $this->api('POST', "users/{$m->id}/google?gmail=1", ['google_subject' => 'api-sub', 'google_email' => 'Mara.Api@gmail.com'], $m)->assertOk()->json();
        $this->assertSame(['state' => 'linked', 'address' => 'ma•••@gmail.com'], $j['gmail']);
        $row = $this->row($m);
        $this->assertSame(['api-sub', 'mara.api@gmail.com', null], [$row->google_subject, $row->google_email, $row->google_pending_email]);
        Log::shouldHaveReceived('info')->with('GMAIL_LINK_CHANGE', Mockery::on(fn ($c) => $c['action'] === 'api_link' && $c['actor'] === $m->id
            && $c['old'] === 'pending wa•••@gmail.com' && $c['new'] === 'linked ma•••@gmail.com'));

        $this->api('DELETE', "users/{$m->id}/google", null, $m)->assertOk();
        $this->assertNull($this->row($m)->google_subject);
        Log::shouldHaveReceived('info')->with('GMAIL_LINK_CHANGE', Mockery::on(fn ($c) => $c['action'] === 'api_unlink'));
    }
}
