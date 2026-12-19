<?php

namespace Tests\Feature\Signup425;

use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SiteIdentity\IdentityContractTest;

require_once __DIR__ . '/Signup425TestCase.php';
require_once __DIR__ . '/../SiteIdentity/IdentityContractTest.php';

/**
 * Spec 425 (a): a new company's Owner, signed as the bot signs (the server company's secret), calls every identity
 * route of the contract list. Likha and Incepxion each have people, an org chart and pages, all marked; the routes that
 * take an id are called with Likha's and Incepxion's ids, the writes aimed at their people and boxes. No answer carries a
 * marker, and no row of Likha or Incepxion changes.
 */
class IdentityWalk425Test extends Signup425TestCase
{
    private const MARKERS = ['MARKL', 'MARKI', 'markl.', 'marki.'];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_17_100000_create_page_settings_table.php',
            'database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php', 'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
            'database/migrations/2026_12_17_412000_create_booking_tables.php'], '--force' => true]);
    }

    public function test_a_new_company_s_owner_gets_nothing_of_likha_or_incepxion_from_any_identity_route(): void
    {
        $seed = [];
        foreach (['likha' => 'L', 'incepxion' => 'I'] as $co => $c) {
            $ceo = $this->person($co, 'CEO', "mark{$c}.ceo@example.test", 'Active', "MARK{$c} Boss");
            $staff = $this->person($co, 'Marketing Staff 1', "mark{$c}.staff@example.test", 'Active', "MARK{$c} Staff");
            $box = $this->seat($ceo, "MARK{$c} Sales", $staff);
            $this->tagPage("Shop{$c}425", $co);
            $seed[$co] = ['ceo' => $ceo, 'staff' => $staff, 'box' => $box];
        }
        [$slug, $owner] = $this->newCompany();
        $this->assertSame(200, $this->googleApi(self::NEW_SUB)->getStatusCode());
        $before = $this->snapshot($slug);

        $calls = 0;
        foreach (IdentityContractTest::ROUTES as [$method, $path]) {
            foreach ($this->variants($method, $path, $seed) as $p) {
                foreach ($this->bodies($method, $path, $seed) as $body) {
                    $r = $this->callAs($method, $p, $body, $owner, $path);
                    $calls++;
                    // The guard let every call through as the Owner: the walk reached the routes' own checks.
                    $this->assertNotSame('unauthorized', $r->json('error'), "{$method} {$p}: " . $r->getContent());
                    $seen[$r->getStatusCode()][] = "{$method} {$p}";
                    $this->assertLessThan(500, $r->getStatusCode() === 503 ? 0 : $r->getStatusCode(), "{$method} {$p}: " . $r->getContent());
                    foreach (self::MARKERS as $m) {
                        $this->assertStringNotContainsStringIgnoringCase($m, (string) $r->getContent(), "{$method} {$p} shows {$m}");
                    }
                }
            }
        }

        $this->assertGreaterThan(count(IdentityContractTest::ROUTES), $calls);
        if (getenv('WALK_425_DUMP')) fwrite(STDERR, json_encode($seen, JSON_PRETTY_PRINT));
        $this->assertGreaterThan(10, count($seen[200] ?? []), 'most reads answer');
        $this->assertSame($before, $this->snapshot($slug), 'a row of Likha or Incepxion changed');
        $this->assertSame([$slug], array_values(array_unique(array_column($this->api('GET', 'users', null, $owner)->json('users'), 'company'))));
    }

    /** Actor-0 routes go as the bot sends them for the new company's own Gmail; every other route as the Owner. */
    private function callAs(string $method, string $p, ?array $body, $owner, string $path): \Illuminate\Testing\TestResponse
    {
        // Each call is its own request on the server (PHP-FPM): ChartLog's who-is-acting, a static set by an earlier
        // chart write in this test process, starts empty as it does there.
        \App\Support\OrgChart\ChartLog::actAs(null);
        $actorZero = in_array($path, ['sign-in', 'sign-in-google', 'sign-on/match', 'signup/company', 'signup/status', 'signup/cancel'], true);

        return $this->api($method, $p, $body, $actorZero ? 0 : $owner);
    }

    /** @return list<string> the path with its placeholders filled with Likha's and Incepxion's ids */
    private function variants(string $method, string $path, array $seed): array
    {
        $out = [];
        foreach ($seed as $co => $s) {
            $p = str_replace(['{id}', '{box}', '{action}', '{company}'], [(string) $s['staff']->id, $s['box'], 'list', $co], $path);
            if ($path === 'signup/status') $p .= '?gmail=' . rawurlencode(self::NEW_GMAIL);
            if (str_starts_with($path, 'bookings') && $method === 'GET') $p .= '?date=2026-12-15&page=Shop' . ($co === 'likha' ? 'L' : 'I') . '425';
            $out[] = $p;
        }
        if (str_starts_with($path, 'page-settings')) $out[] = 'page-settings/page?page=' . rawurlencode('ShopL425');

        return array_values(array_unique($out));
    }

    /** @return list<?array> the bodies sent to a route: aimed at Likha's and Incepxion's people where a person is named */
    private function bodies(string $method, string $path, array $seed): array
    {
        if ($method === 'GET' || $method === 'DELETE' && !str_starts_with($path, 'chart')) return [null];
        $l = $seed['likha'];
        $i = $seed['incepxion'];

        return match ($path) {
            'sign-in' => [['email' => 'markl.ceo@example.test', 'password' => 'wrong-pass', 'client_ip' => '203.0.113.7']],
            'sign-in-google' => [['google_subject' => self::NEW_SUB, 'client_ip' => '203.0.113.7']],
            'sign-on/match' => [['email' => 'markl.ceo@example.test']],
            'sign-on' => [['path' => '/dashboard']],
            'signup/company' => [['google_subject' => self::NEW_SUB, 'gmail' => self::NEW_GMAIL, 'name' => 'Again']],
            'signup/cancel' => [['gmail' => self::NEW_GMAIL, 'google_subject' => self::NEW_SUB]],
            'users' => [['name' => 'Glow New', 'email' => 'glow.new@example.test', 'role' => 'Marketing Staff 1', 'password' => 'pass-425-new', 'idempotency_key' => 'walk-425-0001']],
            'users/roles' => [['changes' => [['user_id' => $l['staff']->id, 'role' => 'CEO'], ['user_id' => $i['staff']->id, 'role' => 'CEO']]]],
            'users/{id}' => [['name' => 'Renamed', 'email' => 'renamed@example.test', 'role' => 'Admin']],
            'users/{id}/password' => [['password' => 'taken-over-425']],
            'users/{id}/google' => [['google_subject' => 'sub-takeover', 'google_email' => 'takeover@gmail.com']],
            'chart' => [['mode' => 'import', 'version' => 0, 'chart' => ['v' => 1, 'boxes' => [['id' => 'aaaaaaaaaaaa', 'title' => 'CEO', 'parent_id' => null, 'user_id' => null]]]]],
            'chart/boxes' => [['title' => 'Glow Box', 'parent_id' => $l['box'], 'add_key' => str_repeat('a', 32), 'version' => 0],
                ['title' => 'Glow Box', 'parent_id' => $i['box'], 'add_key' => str_repeat('b', 32), 'version' => 0]],
            'chart/boxes/{box}' => [['title' => 'Taken', 'version' => 1], ['user_id' => $l['staff']->id, 'version' => 1], ['version' => 1]],
            'chart/moves' => [['user_id' => $l['staff']->id, 'box_id' => $i['box'], 'version' => 1], ['user_id' => $i['staff']->id, 'box_id' => $l['box'], 'version' => 1]],
            'chart/levels' => [['levels' => ['Top', 'Middle'], 'version' => 0]],
            'chart/roles' => [['roles' => ['CEO' => 'Top'], 'version' => 0]],
            'chart/page-access' => [['on' => true]],
            'chart/team-pages/claim' => [['facebook_page_id' => '425000000001', 'name' => 'ShopL425']],
            'bookings' => [['page' => 'ShopL425', 'service_id' => 1, 'date' => '2026-12-16', 'time' => '10:00', 'customer_name' => 'X']],
            'bookings/{id}' => [['page' => 'ShopL425', 'status' => 'cancelled']],
            'bookings/setup/services', 'bookings/setup/staff' => [['page' => 'ShopL425', 'services' => [], 'staff' => []]],
            'bookings/setup/staff/{id}/hours' => [['page' => 'ShopL425', 'hours' => []]],
            'bookings/setup/settings' => [['page' => 'ShopI425', 'business_type' => 'orders']],
            'platform/companies/{id}/approve', 'platform/companies/{id}/reject' => [['reason' => 'No.']],
            'page-settings/{action}' => [null],
            default => [[]],
        };
    }

    /** Every row of Likha's and Incepxion's: users, profiles, their company rows and settings, chart logs, allowed IPs. */
    private function snapshot(string $slug): string
    {
        Company::flush();
        $own = array_map('intval', Company::users($slug));
        $rows = fn ($q) => $q->get()->map(fn ($r) => (array) $r)->all();

        return json_encode([
            'users' => $rows(DB::table('users')->whereNotIn('id', $own)->orderBy('id')),
            'profiles' => $rows(DB::table('employee_profiles')->whereNotIn('user_id', $own)->orderBy('id')),
            'settings' => $rows(DB::table('app_settings')->where('key', 'not like', "company.{$slug}.%")->where('value', '!=', $slug)
                ->where('key', 'not like', 'signup.request.%')->orderBy('id')->select(['key', 'value'])),
            'logs' => $rows(DB::table('org_change_logs')->where('company', '!=', $slug)->orderBy('id')),
            'ips' => $rows(DB::table('allowed_ips')->orderBy('id')),
            'bookings' => array_map(fn (string $t) => \Illuminate\Support\Facades\Schema::hasTable($t) ? $rows(DB::table($t)->orderBy('id')) : [],
                ['appointments', 'booking_services', 'booking_staff', 'staff_hours']),
            'pages' => \Illuminate\Support\Facades\Schema::hasTable('page_settings')
                ? $rows(DB::table('page_settings')->whereNotIn('page_name', Company::pages($slug))->orderBy('id')) : [],
        ]);
    }
}
