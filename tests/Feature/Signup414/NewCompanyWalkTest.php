<?php

namespace Tests\Feature\Signup414;

use App\Services\CompanySignup\CompanySignup;
use App\Services\CompanySignup\NewCompany;
use App\Services\CompanySignup\SignupRequests;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\S381\GetRouteWalk;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../Company/368b/D/JntCompanyTestCase.php';
require_once __DIR__ . '/../Company/381/GetRouteWalk.php';

/**
 * Spec 414 done-when 1: a company made by an approved sign-up is isolated. With both companies' rows seeded (spec 381's
 * walk: pages, orders, J&T rows, ads, suppliers, chats, users, ...), its Owner opens every GET route of the site; no
 * answer carries a value of Likha's or Incepxion's rows. The routes that take an id are called with Likha's and
 * Incepxion's ids. Routes spec 381 lists as not runnable on sqlite are skipped as there.
 */
class NewCompanyWalkTest extends JntCompanyTestCase
{
    use GetRouteWalk;

    /** Values only the seeded rows of Likha and Incepxion carry. */
    private const MARKERS = ['Shop L', 'Shop I', 'Supplier likha', 'Supplier incepxion', 'Sender L', 'Sender I', 'owner.likha@',
        'owner.incepxion@', 'x-likha', 'x-incepxion', 'tok-1001', 'tok-2001'];

    /** The company whose seeded rows carry marker $m (null: both, e.g. "Buyer Shop"). */
    private static function ownerOf(string $m): ?string
    {
        if (preg_match('/(Shop L|Sender L|likha|tok-1001)/', $m)) return 'likha';
        if (preg_match('/(Shop I|Sender I|incepxion|tok-2001)/', $m)) return 'incepxion';

        return null;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->walkSetUp();
    }

    public function test_the_owner_of_a_new_company_sees_nothing_of_the_others_on_any_page(): void
    {
        $req = SignupRequests::create(['gmail' => 'walk.owner@gmail.com', 'subject' => 'sub-walk-414', 'name' => 'Walk Clinic',
            'business_type' => 'appointments', 'industry' => 'dental_clinic', 'industry_other' => null, 'profile' => null, 'logo' => null]);
        $made = NewCompany::create($req, 0);
        $slug = $made['slug'];
        $this->assertSame(['likha', 'incepxion', $slug], Company::active());
        $this->actingAs(\App\Models\User::find($made['user_id']));
        $this->walk($slug);
    }

    /**
     * Amendment 414-2: a company made with "New company" (no request; the Owner's first password typed by the platform
     * admin). Its Owner signs in at /login with that email and password, then opens every GET route the same way.
     */
    public function test_the_owner_of_a_company_made_by_the_admin_signs_in_with_the_password_and_sees_nothing_of_the_others(): void
    {
        $password = 'Walk-first-pass-4142';
        $made = CompanySignup::createDirect(['name' => 'Walk Direct Clinic', 'business_type' => 'appointments', 'email' => 'direct.owner@walk.test'],
            0, $password, $password);
        $slug = $made['slug'];
        $this->assertSame(['likha', 'incepxion', $slug], Company::active());
        $this->post('/login', ['email' => 'direct.owner@walk.test', 'password' => $password])->assertRedirect();
        $this->assertSame($made['user_id'], (int) \Illuminate\Support\Facades\Auth::id());
        $this->assertSame($slug, Company::current());
        $this->walk($slug);
    }

    /** The signed-in Owner of $slug opens every GET route; nothing of Likha's or Incepxion's rows may show. */
    private function walk(string $slug): void
    {
        ['routes' => $allow] = require __DIR__ . '/../Company/381/route-allow-381.php';
        $foreignIds = [$this->params('likha'), $this->params('incepxion')];
        $seen = $errors = [];
        $calls = 0;
        foreach ($this->routes() as $uri) {
            if (isset($allow[$uri])) continue;
            $urls = [];
            if (str_contains($uri, '{')) {
                foreach ($foreignIds as $p) if (isset($p[$uri])) $urls[] = '/' . ltrim($p[$uri], '/');
                if ($urls === [] && !preg_match('/\{\w+\}/', $uri)) $urls[] = '/' . ltrim((string) preg_replace('#/?\{\w+\?\}#', '', $uri), '/');
            } else {
                $urls[] = (string) $this->url($uri, 'likha');
            }
            foreach ($urls as $url) {
                $calls++;
                $res = $this->get($url);
                if ($res->status() >= 500) { $errors[$url] = substr((string) ($res->exception?->getMessage() ?? $res->status()), 0, 200); continue; }
                $body = (string) $res->getContent();
                foreach (self::MARKERS as $m) if (str_contains($body, $m)) $seen[$url][] = $m;
            }
        }
        $this->assertGreaterThan(300, $calls);

        // A value of company X that the new company sees is a leak of 414 unless the other existing company sees it on the
        // same page too: then it is data the site shares between companies by design (or a known gap of every company,
        // e.g. Boardroom, spec 381's allow list), not something a new company gets more of.
        $shared = $leaks = [];
        $viewers = [];
        foreach (['likha', 'incepxion'] as $co) {
            $viewers[$co] = $this->signIn($co);
        }
        foreach ($seen as $url => $markers) {
            foreach (array_unique($markers) as $m) {
                $owner = self::ownerOf($m);
                $other = $owner === 'likha' ? 'incepxion' : 'likha';
                $this->actingAs($viewers[$other]);
                $also = $owner !== null && str_contains((string) $this->get($url)->getContent(), $m);
                if ($also) $shared[$url][] = $m;
                else $leaks[$url][] = $m;
            }
        }
        if ($out = getenv('S414_WALK_OUT')) file_put_contents($out, json_encode(['shared' => $shared, 'leaks' => $leaks, 'errors' => $errors], JSON_PRETTY_PRINT));
        $this->assertSame([], $leaks, 'values of another company shown only to the new company: ' . json_encode($leaks, JSON_PRETTY_PRINT));
        $this->assertSame([], $errors, 'routes failing for the new company: ' . json_encode($errors, JSON_PRETTY_PRINT));
        // Nothing of the others was changed by the walk.
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', 'company.' . $slug . '.%')->where('key', 'like', '%likha%')->count());
    }
}
