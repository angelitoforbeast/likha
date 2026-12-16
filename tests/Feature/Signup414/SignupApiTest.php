<?php

namespace Tests\Feature\Signup414;

use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/Signup414TestCase.php';

/** Spec 414 item 4: the signed identity API routes for the bot. */
class SignupApiTest extends Signup414TestCase
{
    private function body(array $over = []): array
    {
        return $over + ['google_subject' => self::SUB, 'gmail' => self::GMAIL, 'name' => 'Glow Salon', 'business_type' => 'appointments',
            'industry' => 'salon_spa', 'profile' => 'Hair and nails.'];
    }

    private function shapeKeys(): array
    {
        return ['id', 'status', 'company_name', 'gmail', 'business_type', 'industry', 'industry_other', 'profile', 'has_logo',
            'created_at', 'decided_at', 'reason', 'company'];
    }

    public function test_post_signup_company_stores_a_pending_request(): void
    {
        $r = $this->api('POST', 'signup/company', $this->body(), 0);
        $r->assertStatus(201);
        $req = $r->json('request');
        $this->assertSame($this->shapeKeys(), array_keys($req));
        $this->assertSame(['pending', 'Glow Salon', self::GMAIL, 'appointments', 'salon_spa', false, null],
            [$req['status'], $req['company_name'], $req['gmail'], $req['business_type'], $req['industry'], $req['has_logo'], $req['company']]);
        $this->assertSame('api', $this->stored()['via']);

        $this->assertError($this->api('POST', 'signup/company', $this->body(['name' => 'Again']), 0), 409, 'request_pending');
    }

    public function test_post_signup_company_with_a_logo(): void
    {
        $im = imagecreatetruecolor(20, 20);
        ob_start();
        imagejpeg($im);
        $jpeg = (string) ob_get_clean();
        $r = $this->api('POST', 'signup/company', $this->body(['logo_base64' => base64_encode($jpeg)]), 0);
        $r->assertStatus(201);
        $this->assertTrue($r->json('request.has_logo'));
        Storage::disk('local')->assertExists($this->stored()['logo']);

        $bad = $this->api('POST', 'signup/company', $this->body(['gmail' => 'b@gmail.com', 'google_subject' => 's2', 'logo_base64' => base64_encode('<svg/>')]), 0);
        $this->assertError($bad, 422, 'invalid');
    }

    public function test_post_signup_company_refusals(): void
    {
        $this->person('likha', 'Marketing', self::GMAIL);
        $this->assertError($this->api('POST', 'signup/company', $this->body(), 0), 409, 'account_exists');
        $this->assertError($this->api('POST', 'signup/company', $this->body(['gmail' => 'not-an-address']), 0), 422, 'invalid');
        $this->assertError($this->api('POST', 'signup/company', $this->body(['gmail' => 'x@gmail.com', 'google_subject' => '']), 0), 422, 'invalid');
        $noName = $this->api('POST', 'signup/company', $this->body(['gmail' => 'x@gmail.com', 'name' => '']), 0);
        $this->assertError($noName, 422, 'invalid');
        $this->assertSame(['name'], array_keys($noName->json('errors')));
        // A person's actor is not allowed: sign-up is actor 0.
        $ceo = $this->person('incepxion', 'CEO');
        $this->assertError($this->api('POST', 'signup/company', $this->body(['gmail' => 'y@gmail.com']), $ceo), 403, 'forbidden');
        // Unsigned or badly signed: 401.
        $this->assertError($this->api('POST', 'signup/company', $this->body(['gmail' => 'z@gmail.com']), 0, ['secret' => 'wrong']), 401, 'unauthorized');
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', 'signup.request.%')->count());
    }

    public function test_get_signup_status(): void
    {
        $none = $this->api('GET', 'signup/status?gmail=' . rawurlencode(self::GMAIL), null, 0);
        $none->assertOk();
        $this->assertSame(['request' => null], $none->json());

        $this->api('POST', 'signup/company', $this->body(), 0)->assertStatus(201);
        $r = $this->api('GET', 'signup/status?gmail=' . rawurlencode(self::GMAIL), null, 0);
        $r->assertOk();
        $this->assertSame('pending', $r->json('request.status'));
        $this->assertError($this->api('GET', 'signup/status?gmail=bad', null, 0), 422, 'invalid');
    }

    public function test_platform_routes_approve_and_reject(): void
    {
        $admin = $this->platformAdmin();
        $this->api('POST', 'signup/company', $this->body(), 0)->assertStatus(201);
        $this->api('POST', 'signup/company', $this->body(['gmail' => 'two@gmail.com', 'google_subject' => 'sub-two', 'name' => 'Two Shop',
            'industry' => 'online_store', 'business_type' => 'orders']), 0)->assertStatus(201);
        $one = $this->stored()['id'];
        $two = $this->stored('two@gmail.com')['id'];

        $list = $this->api('GET', 'platform/companies', null, $admin);
        $list->assertOk();
        $this->assertSame(['requests', 'companies', 'admins'], array_keys($list->json()));
        $this->assertSame([$two, $one], array_column($list->json('requests'), 'id'));
        $this->assertSame(['slug', 'name', 'active', 'business_type', 'industry', 'owner_user_id'], array_keys($list->json('companies.0')));
        $this->assertSame(['incepxion', 'likha'], array_column($list->json('companies'), 'slug'));
        $this->assertSame([['id' => (int) $admin->id, 'name' => $admin->name, 'email' => 'platform@example.test']], $list->json('admins'));

        $ok = $this->api('POST', "platform/companies/{$one}/approve", [], $admin);
        $ok->assertOk();
        $this->assertSame('approved', $ok->json('request.status'));
        $slug = $ok->json('company.slug');
        $this->assertSame('glow-salon', $slug);
        $this->assertSame(['slug' => 'glow-salon', 'name' => 'Glow Salon', 'active' => true, 'business_type' => 'appointments',
            'industry' => 'salon_spa', 'owner_user_id' => $this->stored()['user_id']], $ok->json('company'));
        $this->assertTrue(Company::isActive($slug));
        $this->assertError($this->api('POST', "platform/companies/{$one}/approve", [], $admin), 409, 'not_pending');

        $this->assertError($this->api('POST', "platform/companies/{$two}/reject", ['reason' => ''], $admin), 422, 'invalid');
        $no = $this->api('POST', "platform/companies/{$two}/reject", ['reason' => 'Not a real shop.'], $admin);
        $no->assertOk();
        $this->assertSame(['rejected', 'Not a real shop.'], [$no->json('request.status'), $no->json('request.reason')]);
        $this->assertError($this->api('POST', 'platform/companies/999999/approve', [], $admin), 404, 'not_found');
    }

    public function test_platform_routes_are_404_for_anyone_but_a_platform_admin(): void
    {
        $this->platformAdmin();
        $this->api('POST', 'signup/company', $this->body(), 0)->assertStatus(201);
        $id = $this->stored()['id'];
        foreach ([$this->person('incepxion', 'CEO'), $this->person('incepxion', 'Owner', 'o2@example.test'), $this->person('likha', 'CEO')] as $u) {
            $this->assertError($this->api('GET', 'platform/companies', null, $u), 404, 'not_found');
            $this->assertError($this->api('POST', "platform/companies/{$id}/approve", [], $u), 404, 'not_found');
            $this->assertError($this->api('POST', "platform/companies/{$id}/reject", ['reason' => 'x'], $u), 404, 'not_found');
        }
        $this->assertError($this->api('GET', 'platform/companies', null, 0), 403, 'forbidden');
        $this->assertSame('pending', $this->stored()['status']);
    }

    public function test_the_routes_are_off_with_the_identity_api(): void
    {
        $this->identityOn(false);
        $this->assertError($this->api('POST', 'signup/company', $this->body(), 0), 404, 'not_found');
    }
}
