<?php

namespace Tests\Feature\Company415;

use App\Models\AppSetting;
use App\Models\User;
use App\Support\AccountRoles;
use App\Support\Company;
use App\Support\CompanySetting;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\S381\GetRouteWalk;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../Company/368b/D/JntCompanyTestCase.php';
require_once __DIR__ . '/../Company/381/GetRouteWalk.php';

/**
 * Spec 415 done-when 1 (the 414 isolation walk, ported and made strict): with rows of Likha and Incepxion seeded (spec
 * 381's walk) and a third company made at runtime as spec 414's approval makes it, each company's top person opens every
 * GET route of the site, the id routes with every company's ids. No answer may carry a value of another company's rows.
 * Chatbot flows are shared by every company (owner's decision, spec 415): the routes in ALLOWED show them and nothing
 * else of another company. Routes spec 381 can't run on sqlite are skipped as there.
 */
class CompanyIsolationWalkTest extends JntCompanyTestCase
{
    use GetRouteWalk;

    /** Values only the seeded rows of one company carry. */
    private const MARKERS = ['Shop L', 'Shop I', 'Supplier likha', 'Supplier incepxion', 'Sender L', 'Sender I', 'owner.likha@',
        'owner.incepxion@', 'x-likha', 'x-incepxion', 'tok-1001', 'tok-2001', 'x-walk', 'Shop W', 'owner.walk@'];

    /**
     * Routes that may show another company's markers, with the reason (spec 415: flows stay shared). Empty for every
     * other route.
     */
    public const ALLOWED = [
        // Spec 368f F2 (by design, the owner's decision then): the server company's CEO is the owner and oversees every
        // company's chats. Listed as a decision for spec 415; the other companies' CEOs see only their own.
        'chat/{conversation}' => 'spec 368f F2: the owner (the server company\'s CEO) oversees every company\'s chats',
    ];

    private const NEW = 'walk-clinic';

    /** The company whose seeded rows carry marker $m. */
    private static function ownerOf(string $m): ?string
    {
        if (preg_match('/(Shop L|Sender L|likha|tok-1001)/', $m)) return 'likha';
        if (preg_match('/(Shop I|Sender I|incepxion|tok-2001)/', $m)) return 'incepxion';
        if (preg_match('/(walk|Shop W)/i', $m)) return self::NEW;

        return null;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->walkSetUp();
    }

    /**
     * A company made as spec 414's approval makes one (NewCompany::create): its rows, own-only settings, active, and an
     * Owner account tagged with it. It has no page.
     */
    public static function makeCompany(string $slug, string $name): User
    {
        foreach (['name' => $name, 'url' => Company::url(Company::default()), 'ref_prefix' => strtoupper(str_replace('-', '', $slug))] as $field => $value) {
            DB::table('app_settings')->updateOrInsert(['key' => "company.{$slug}.{$field}"], ['value' => $value]);
        }
        DB::table('app_settings')->updateOrInsert(['key' => CompanySetting::ownOnlyKey($slug)], ['value' => '1']);
        DB::table('app_settings')->updateOrInsert(['key' => Company::activeKey($slug)], ['value' => '1']);
        Company::flush();
        $user = User::create(['name' => 'walk', 'email' => 'owner.walk@example.test', 'password' => 'secret-password-walk']);
        DB::table('employee_profiles')->where('user_id', $user->id)->update(['role' => AccountRoles::OWNER, 'status' => 'Active']);
        AppSetting::set(Company::USER_PREFIX . $user->id, $slug);
        Company::flush();

        return $user->fresh();
    }

    /** Rows of the new company in the tables spec 415 closed, as its Owner would make them (its company key). */
    private static function seedNewCompanyRows(): void
    {
        $now = now();
        DB::table('br_agents')->insert(['handle' => 'XWALK', 'display_name' => 'x-walk agent', 'role_type' => 'contributor', 'provider' => 'openai',
            'model' => 'x', 'host_scope' => self::NEW, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('br_groups')->insert(['name' => 'x-walk group', 'host_scope' => self::NEW, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('chatbot_sequences')->insert(['name' => 'x-walk sequence', 'host_scope' => self::NEW, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('chatblast_messages')->insert(['name' => 'x-walk message', 'versions' => json_encode(['x-walk text']), 'host_scope' => self::NEW,
            'created_at' => $now, 'updated_at' => $now]);
    }

    public function test_a_new_company_sees_nothing_of_likha_or_incepxion_on_any_page(): void
    {
        $owner = self::makeCompany(self::NEW, 'Walk Clinic');
        self::seedNewCompanyRows();
        $this->assertSame(['likha', 'incepxion', self::NEW], Company::active());
        $this->walkAs($owner, self::NEW);
    }

    public function test_likha_sees_nothing_of_incepxion_or_the_new_company_on_any_page(): void
    {
        self::makeCompany(self::NEW, 'Walk Clinic');
        self::seedNewCompanyRows();
        $this->walkAs($this->signIn('likha'), 'likha');
    }

    public function test_incepxion_sees_nothing_of_likha_or_the_new_company_on_any_page(): void
    {
        self::makeCompany(self::NEW, 'Walk Clinic');
        self::seedNewCompanyRows();
        $this->walkAs($this->signIn('incepxion'), 'incepxion');
    }

    /** Every GET route as $viewer of $co; fails with each route that shows another company's marker or answers 500. */
    private function walkAs(User $viewer, string $co): void
    {
        ['routes' => $allow] = require __DIR__ . '/../Company/381/route-allow-381.php';
        $ids = [$this->params('likha'), $this->params('incepxion')];
        $this->actingAs($viewer);
        $leaks = $errors = $allowed = [];
        $calls = 0;
        foreach ($this->routes() as $uri) {
            if (isset($allow[$uri])) continue;
            $urls = [];
            if (str_contains($uri, '{')) {
                foreach ($ids as $p) if (isset($p[$uri])) $urls[] = '/' . ltrim($p[$uri], '/');
                if ($urls === [] && !preg_match('/\{\w+\}/', $uri)) $urls[] = '/' . ltrim((string) preg_replace('#/?\{\w+\?\}#', '', $uri), '/');
            } else {
                $urls[] = (string) $this->url($uri, 'likha');
            }
            foreach (array_unique($urls) as $url) {
                $calls++;
                $res = $this->get($url);
                if ($res->status() >= 500) { $errors[$url] = substr((string) ($res->exception?->getMessage() ?? $res->status()), 0, 200); continue; }
                $body = (string) $res->getContent();
                foreach (self::MARKERS as $m) {
                    $of = self::ownerOf($m);
                    if ($of === null || $of === $co || !str_contains($body, $m)) continue;
                    if (isset(self::ALLOWED[$uri])) $allowed[$url][] = $m;
                    else $leaks[$url][] = $m;
                }
            }
        }
        $this->assertGreaterThan(300, $calls);
        if ($out = getenv('S415_WALK_OUT')) file_put_contents($out . '-' . $co . '.json', json_encode(['leaks' => $leaks, 'allowed' => $allowed, 'errors' => $errors, 'calls' => $calls], JSON_PRETTY_PRINT));
        $this->assertSame([], $leaks, "pages showing another company's rows to {$co}: " . json_encode($leaks, JSON_PRETTY_PRINT));
        $this->assertSame([], $errors, "routes failing for {$co}: " . json_encode($errors, JSON_PRETTY_PRINT));
    }
}
