<?php

namespace Tests\Feature\Signup414;

use App\Services\CompanySignup\CompanySignup;
use App\Services\GoogleSignIn\GmailRefused;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/Signup414TestCase.php';

/** Spec 414 item 2: unknown Gmail → "Create your company" → pending → "Waiting for approval". */
class SignupFlowTest extends Signup414TestCase
{
    public function test_an_unknown_gmail_gets_the_form_and_no_account_is_made(): void
    {
        $users = DB::table('users')->count();
        $r = $this->arrive();
        $r->assertRedirect('/signup/company');
        $this->assertGuest();
        $this->assertSame($users, DB::table('users')->count());
        $this->assertSame(['subject' => self::SUB, 'gmail' => self::GMAIL], array_intersect_key($this->signupSession(), ['subject' => 1, 'gmail' => 1]));

        $form = $this->get(self::INCEPXION . '/signup/company');
        $form->assertOk()->assertSee('Create your company')->assertSee(self::GMAIL)
            ->assertSee('Company name')->assertSee('Logo')->assertSee('Industry')->assertSee('Business type')
            ->assertSee('Dental clinic')->assertSee('Salon / Spa')->assertSee('Appointments');
    }

    public function test_the_form_is_closed_without_a_google_round_trip(): void
    {
        $this->get(self::INCEPXION . '/signup/company')->assertRedirect('/login');
        $this->post(self::INCEPXION . '/signup/company', ['name' => 'Sneaky Co', 'business_type' => 'orders'])->assertRedirect('/login');
        $this->assertNull($this->stored());
    }

    public function test_the_form_stores_a_pending_request_and_shows_the_waiting_page(): void
    {
        $this->request(['logo' => $this->png()])->assertRedirect('/signup/status');
        $req = $this->stored();
        $this->assertSame('pending', $req['status']);
        $this->assertSame(['Bright Smile Dental', self::GMAIL, self::SUB, 'appointments', 'dental_clinic', 'A family dental clinic.'],
            [$req['name'], $req['gmail'], $req['subject'], $req['business_type'], $req['industry'], $req['profile']]);
        $this->assertNotNull($req['logo']);
        Storage::disk('local')->assertExists($req['logo']);
        $this->assertStringEndsWith('.png', $req['logo']);

        $this->get(self::INCEPXION . '/signup/status')->assertOk()->assertSee('Waiting for approval')
            ->assertSee('Bright Smile Dental')->assertSee(self::GMAIL)->assertSee('Appointments')->assertSee('Dental clinic')
            ->assertSee('Cancel request');
    }

    public function test_a_pending_person_sees_only_the_waiting_page(): void
    {
        $this->request();
        $this->assertGuest();
        foreach (['/owner/users', '/accounts/create', '/platform/companies', '/company/profile', '/assign-roles'] as $path) {
            $this->get(self::INCEPXION . $path)->assertRedirect('/login');
        }
        // Every other GET page of the site: never an answer with content for this person.
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (!in_array('GET', $route->methods(), true) || str_contains($uri, '{') || str_starts_with($uri, 'signup')
                || str_starts_with($uri, 'api/') || !in_array('auth', $route->gatherMiddleware(), true)) continue;
            $status = $this->get(self::INCEPXION . '/' . $uri)->status();
            $this->assertContains($status, [302, 401, 403, 404], "/{$uri} answered {$status}");
        }
        // The form sends a pending person back to the waiting page; so does signing in with Google again.
        $this->get(self::INCEPXION . '/signup/company')->assertRedirect('/signup/status');
        $this->signOut();
        $this->arrive()->assertRedirect('/signup/status');
        $this->assertGuest();
    }

    public function test_cancel_ends_the_request_and_the_form_opens_again(): void
    {
        $this->request();
        $this->post(self::INCEPXION . '/signup/cancel')->assertRedirect('/login');
        $this->assertSame('cancelled', $this->stored()['status']);
        $this->arrive()->assertRedirect('/signup/company');
        $this->post(self::INCEPXION . '/signup/company', ['name' => 'Second Try', 'business_type' => 'orders'])->assertRedirect('/signup/status');
        $this->assertSame(['Second Try', 'pending'], [$this->stored()['name'], $this->stored()['status']]);
    }

    public function test_one_pending_request_per_gmail(): void
    {
        $this->request();
        $first = $this->stored()['id'];
        $this->post(self::INCEPXION . '/signup/company', ['name' => 'Another Co', 'business_type' => 'orders'])->assertRedirect('/signup/status');
        $this->assertSame($first, $this->stored()['id']);
        $this->assertSame(1, DB::table('app_settings')->where('key', 'like', 'signup.request.%')->count());
    }

    public function test_a_gmail_already_on_an_account_never_gets_the_form(): void
    {
        // An account of the other company has this address as its email: not "unknown", the 391 refusal stays.
        $this->person('likha', 'Marketing', self::GMAIL);
        $r = $this->arrive();
        $r->assertRedirect('/login');
        $r->assertSessionHasErrors(['email' => GmailRefused::NOT_LINKED]);
        $this->assertNull($this->signupSession());

        // A linked Gmail signs in as today.
        $this->signOut();
        $m = $this->person('incepxion', 'Marketing', 'staff@example.test');
        DB::table('users')->where('id', $m->id)->update(['google_subject' => 'sub-staff', 'google_email' => 'staff.g@gmail.com']);
        $this->googleSignIn(self::INCEPXION, 'sub-staff', 'staff.g@gmail.com')->assertRedirect('/');
        $this->assertAuthenticatedAs($m);
    }

    public function test_the_gmail_comes_only_from_google_never_from_the_form(): void
    {
        $this->request(['gmail' => 'someone.else@gmail.com', 'email' => 'x@gmail.com', 'subject' => 'forged']);
        $req = $this->stored();
        $this->assertSame([self::GMAIL, self::SUB], [$req['gmail'], $req['subject']]);
        $this->assertNull($this->stored('someone.else@gmail.com'));
    }

    public function test_typed_fields_are_checked(): void
    {
        $this->arrive();
        $post = fn (array $f) => $this->post(self::INCEPXION . '/signup/company', $f);
        $post(['name' => '', 'business_type' => 'orders'])->assertSessionHasErrors('name');
        $post(['name' => str_repeat('n', 81), 'business_type' => 'orders'])->assertSessionHasErrors('name');
        $post(['name' => 'Ok Co', 'business_type' => 'hotel'])->assertSessionHasErrors('business_type');
        $post(['name' => 'Ok Co', 'profile' => str_repeat('p', 501)])->assertSessionHasErrors('profile');
        $post(['name' => 'Ok Co', 'industry' => 'casino'])->assertSessionHasErrors('industry');
        $post(['name' => 'Ok Co', 'industry' => 'other'])->assertSessionHasErrors('industry_other');
        $post(['name' => 'Ok Co', 'industry' => 'other', 'industry_other' => str_repeat('o', 61)])->assertSessionHasErrors('industry_other');
        $this->assertNull($this->stored());
    }

    public function test_the_logo_is_checked_and_stored_as_a_png(): void
    {
        $this->arrive();
        $post = fn ($logo) => $this->post(self::INCEPXION . '/signup/company', ['name' => 'Logo Co', 'business_type' => 'orders', 'logo' => $logo]);
        $svg = \Illuminate\Http\UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $post($svg)->assertSessionHasErrors('logo');
        $fakePng = \Illuminate\Http\UploadedFile::fake()->createWithContent('logo.png', '<?php echo 1; ?>');
        $post($fakePng)->assertSessionHasErrors('logo');
        $big = \Illuminate\Http\UploadedFile::fake()->create('big.png', 1500, 'image/png');
        $post($big)->assertSessionHasErrors('logo');
        $this->assertNull($this->stored());

        $post($this->png(1200, 600))->assertRedirect('/signup/status');
        $path = $this->stored()['logo'];
        [$w, $h, $type] = getimagesizefromstring(Storage::disk('local')->get($path));
        $this->assertSame([512, 256, IMAGETYPE_PNG], [$w, $h, $type]);

        $logo = $this->get(self::INCEPXION . '/signup/logo');
        $logo->assertOk();
        $this->assertSame('image/png', $logo->headers->get('Content-Type'));
        $this->assertSame('nosniff', $logo->headers->get('X-Content-Type-Options'));
    }

    public function test_names_are_shown_as_text(): void
    {
        $this->request(['name' => '<script>alert("x")</script> Co', 'profile' => '<img src=x onerror=alert(1)>']);
        $page = $this->get(self::INCEPXION . '/signup/status');
        $page->assertOk();
        $this->assertStringNotContainsString('<script>alert("x")</script>', $page->getContent());
        $this->assertStringNotContainsString('<img src=x', $page->getContent());
        $page->assertSee('<script>alert("x")</script> Co');
    }

    public function test_requests_are_rate_limited(): void
    {
        $this->arrive();
        for ($i = 0; $i < 10; $i++) {
            $this->post(self::INCEPXION . '/signup/company', ['name' => '', 'business_type' => 'orders']);
        }
        $this->post(self::INCEPXION . '/signup/company', ['name' => 'Late Co', 'business_type' => 'orders'])->assertStatus(429);
        $this->assertNull($this->stored());
    }

    public function test_signup_is_off_with_google_sign_in(): void
    {
        $this->googleOn(false);
        $this->get(self::INCEPXION . '/signup/company')->assertNotFound();
        $this->get(self::INCEPXION . '/signup/status')->assertNotFound();
    }

    public function test_a_signed_in_person_is_sent_home(): void
    {
        $this->actingAs($this->person('incepxion', 'CEO'));
        $this->get(self::INCEPXION . '/signup/company')->assertRedirect('/');
    }

    public function test_the_signup_session_is_kept_for_one_hour(): void
    {
        $this->arrive();
        $this->travel(61)->minutes();
        $this->get(self::INCEPXION . '/signup/company')->assertRedirect('/login');
        $this->assertNull(session(CompanySignup::SESSION));
    }
}
