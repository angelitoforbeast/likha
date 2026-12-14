<?php

namespace Tests\Feature\SiteIdentity;

use App\Listeners\RefuseRememberedLoginUnlessCeo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 379 S-379.B: /login on both addresses works as before; a password changed through the API ends the person's site
 * sessions and remember token. Ruling 3: while the API is on, a deactivated person gets "Invalid credentials.".
 */
class LoginUnchangedTest extends SiteIdentityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
    }

    public static function hosts(): array
    {
        return ['incepxion.pro' => ['https://incepxion.pro'], 'likhaaitech.com' => ['https://likhaaitech.com']];
    }

    #[DataProvider('hosts')]
    public function test_B_1_a_ceo_and_a_marketing_user_sign_in_and_the_ceo_keeps_the_30_day_remember(string $host): void
    {
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $m = $this->person('incepxion', 'Marketing', 'm@example.test');

        $r = $this->post($host . '/login', ['email' => 'boss@example.test', 'password' => self::PASSWORD]);
        $r->assertRedirect('/');
        $this->assertAuthenticatedAs($ceo);
        $remember = $r->getCookie(\Illuminate\Support\Facades\Auth::guard()->getRecallerName());
        $this->assertNotNull($remember);
        $this->assertNotNull($r->getCookie(RefuseRememberedLoginUnlessCeo::SINCE_COOKIE));
        $this->assertEqualsWithDelta(now()->addMinutes(RefuseRememberedLoginUnlessCeo::REMEMBER_MINUTES)->getTimestamp(), $remember->getExpiresTime(), 5);

        $this->post($host . '/logout');
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $r = $this->post($host . '/login', ['email' => 'm@example.test', 'password' => self::PASSWORD]);
        $r->assertRedirect('/');
        $this->assertAuthenticatedAs($m);
        $this->assertNull($r->getCookie(\Illuminate\Support\Facades\Auth::guard()->getRecallerName()));
    }

    public function test_B_2_a_wrong_password_is_invalid_credentials_and_no_session(): void
    {
        $this->person('likha', 'CEO', 'boss@example.test');
        Event::fake([\Illuminate\Auth\Events\Login::class]);
        $this->from('/login')->post('/login', ['email' => 'boss@example.test', 'password' => 'wrong'])
            ->assertRedirect('/login')->assertSessionHasErrors(['email' => 'Invalid credentials.']);
        $this->assertGuest();
        Event::assertNotDispatched(\Illuminate\Auth\Events\Login::class);
    }

    public function test_B_3_a_password_changed_through_the_api_ends_site_sessions_and_the_remember_token(): void
    {
        config(['session.driver' => 'database']);
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $m = $this->person('likha', 'Marketing', 'm@example.test');
        DB::table('users')->where('id', $m->id)->update(['remember_token' => 'remember-before']);
        DB::table('sessions')->insert(['id' => 'm-browser-1', 'user_id' => $m->id, 'payload' => 'x', 'last_activity' => time()]);
        DB::table('sessions')->insert(['id' => 'ceo-browser', 'user_id' => $ceo->id, 'payload' => 'x', 'last_activity' => time()]);

        $this->api('POST', "users/{$m->id}/password", ['password' => 'after-379'], $ceo)->assertOk();

        $this->assertSame(0, DB::table('sessions')->where('user_id', $m->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $ceo->id)->count());
        $this->assertNotSame('remember-before', DB::table('users')->where('id', $m->id)->value('remember_token'));
        $this->from('/login')->post('/login', ['email' => 'm@example.test', 'password' => self::PASSWORD])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => 'm@example.test', 'password' => 'after-379'])->assertRedirect('/');
    }

    public function test_ruling_3_a_deactivated_person_is_refused_at_login_only_while_the_api_is_on(): void
    {
        $gone = $this->person('likha', 'Marketing', 'gone@example.test', 'Inactive');
        Event::fake([\Illuminate\Auth\Events\Login::class]);
        $this->from('/login')->post('/login', ['email' => 'gone@example.test', 'password' => self::PASSWORD])
            ->assertRedirect('/login')->assertSessionHasErrors(['email' => 'Invalid credentials.']);
        $this->assertGuest();
        Event::assertNotDispatched(\Illuminate\Auth\Events\Login::class);

        // Off: exactly as before 379, a deactivated person still signs in at /login.
        $this->identityOn(false);
        $this->post('/login', ['email' => 'gone@example.test', 'password' => self::PASSWORD])->assertRedirect('/');
        $this->assertAuthenticatedAs(User::find($gone->id));
    }
}
