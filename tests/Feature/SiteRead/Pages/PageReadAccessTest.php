<?php

namespace Tests\Feature\SiteRead\Pages;

require_once __DIR__ . '/PageReadTestCase.php';

use App\Models\AppSetting;
use App\Support\Company;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\OrgChartStore;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 393 S-393.1: who may read which page, and which company's rows. Unknown key 404; site_user missing or malformed,
 * an unknown parameter or a bad value 422; a person of another company, an inactive one, a role whose site menu hides
 * the page, or a team with no page 403; the read signed for one company never answers another company's rows; a team
 * narrows the rows to its pages.
 */
class PageReadAccessTest extends PageReadTestCase
{
    public function test_S_393_1_an_unknown_key_is_404_not_found(): void
    {
        foreach (['no-such-page', 'Order-Summary', 'order_summary', 'a.b'] as $key) {
            $this->assertPageError($this->pageRead($key), 404, 'not_found');
        }
    }

    /** @return array<string, array{0: string, 1: string, 2: mixed}> */
    public static function refusedInput(): array
    {
        return [
            'no site_user' => ['order-summary', 'start_date=2026-12-10&end_date=2026-12-10', false],
            'site_user not digits' => ['order-summary', '', 'abc'],
            'site_user 0' => ['order-summary', '', '0'],
            'a parameter the key has no rule for' => ['order-summary', 'item=Fan', null],
            'pending rate: a page filter it lacks' => ['pending-rate', 'page=Shop%20L', null],
            'only one date' => ['order-summary', 'start_date=2026-12-10', null],
            'an impossible date' => ['order-summary', 'start_date=2026-02-31&end_date=2026-03-01', null],
            'reversed dates' => ['order-summary', 'start_date=2026-12-11&end_date=2026-12-10', null],
            'over the page\'s 60 days' => ['order-summary', 'start_date=2026-10-01&end_date=2026-12-11', null],
            'pending rate over 31 days' => ['pending-rate', 'start_date=2026-11-10&end_date=2026-12-11', null],
            'macro orders over 31 days' => ['macro-orders', 'from=2026-11-10&to=2026-12-11', null],
            'purchases over 31 days' => ['purchases', 'from=2026-11-01&to=2026-12-11', null],
            'macro orders: unknown count' => ['macro-orders', 'by=units', null],
            'address search: limit 500' => ['address-search', 'q=abra&limit=500', null],
            'address search: q too long' => ['address-search', 'q=' . str_repeat('a', 201), null],
        ];
    }

    #[DataProvider('refusedInput')]
    public function test_S_393_1_bad_input_is_422_filters_before_any_read(string $key, string $query, mixed $user): void
    {
        $o = $user === null ? [] : ['user' => $user];
        DB::enableQueryLog();
        $this->assertPageError($this->pageRead($key, $query, $o), 422, 'filters');
        $this->assertSame([], array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_contains($q, 'macro_output')));
    }

    public function test_S_393_1_a_person_of_another_company_or_inactive_or_unknown_is_403_actor(): void
    {
        $other = $this->userOf('incepxion');
        $this->assertPageError($this->pageRead('order-summary', '', ['user' => $other->id]), 403, 'actor');
        $this->assertPageError($this->pageRead('order-summary', '', ['user' => 999999]), 403, 'actor');
        $gone = $this->userOf('likha', 'Marketing Staff 1');
        $gone->employeeProfile()->update(['status' => 'Inactive']);
        $this->assertPageError($this->pageRead('order-summary', '', ['user' => $gone->id]), 403, 'actor');
    }

    public function test_S_393_1_a_role_whose_site_menu_hides_the_page_is_refused(): void
    {
        $encoder = $this->userOf('likha', 'Tester Role');
        // Spec 398: the registry also holds the other sections' keys, some with required parameters (422 first); these are 393's.
        foreach (['order-summary', 'pending-rate', 'encoding-timetable', 'address-search', 'purchases', 'macro-orders'] as $key) {
            $this->assertPageError($this->pageRead($key, '', ['user' => $encoder->id]), 403, 'actor');
        }
        // Checked for the role in nav settings: the page opens; the others stay refused.
        $id = DB::table('nav_links')->insertGetId(['key' => 'summary_393', 'label' => 'Summary', 'route_url' => '/encoder/summary', 'sort_order' => 999, 'is_active' => true]);
        DB::table('nav_link_role_visibility')->insert(['nav_link_id' => $id, 'role' => 'Tester Role', 'is_visible' => true]);
        $this->okPage($this->pageRead('order-summary', '', ['user' => $encoder->id]), 'order-summary');
        $this->assertPageError($this->pageRead('pending-rate', '', ['user' => $encoder->id]), 403, 'actor');
        // Unchecked again: refused.
        DB::table('nav_link_role_visibility')->where('nav_link_id', $id)->update(['is_visible' => false]);
        $this->assertPageError($this->pageRead('order-summary', '', ['user' => $encoder->id]), 403, 'actor');
    }

    public function test_S_393_1_the_signature_covers_the_key_and_only_get_reads(): void
    {
        // Signed for pending-rate, sent to order-summary: refused.
        $this->assertPageError($this->pageRead('order-summary', '', ['path' => '/api/gateway/site/reads/page/pending-rate']), 401, 'refused');
        // Signed for the CPP read's path: refused.
        $this->assertPageError($this->pageRead('order-summary', '', ['path' => '/api/gateway/site/reads/cpp']), 401, 'refused');
        $this->assertPageError($this->pageRead('order-summary', '', ['method' => 'POST']), 405, 'method');
        // A "*" actor (spec 360: reads only with a Page list) never reads a page.
        DB::table('app_settings')->where('key', 'site_read.actors')->update(['value' => 'forbeast:*']);
        $this->assertPageError($this->pageRead('order-summary'), 403, 'actor');
    }

    public function test_S_393_1_each_company_reads_only_its_own_rows(): void
    {
        $other = $this->userOf('incepxion');
        foreach (['order-summary' => 'start_date=2026-12-10&end_date=2026-12-11', 'pending-rate' => 'start_date=2026-12-10&end_date=2026-12-11',
            'purchases' => 'from=2026-12-10&to=2026-12-11', 'macro-orders' => 'from=2026-12-10&to=2026-12-11', 'encoding-timetable' => 'date_from=2026-12-10&date_to=2026-12-11'] as $key => $q) {
            $likha = json_encode($this->okPage($this->pageRead($key, $q), $key));
            $this->assertStringNotContainsString('Shop I', $likha, $key);
            $this->assertStringNotContainsString('SECRET', $likha, $key);
            $incepxion = $this->okPage($this->pageRead($key, $q, ['site' => 'incepxion', 'user' => $other->id]), $key);
            $text = json_encode($incepxion);
            foreach (['Shop L', 'Shop M', 'GLOW', 'LAMP'] as $likhaOnly) $this->assertStringNotContainsString($likhaOnly, $text, $key);
        }
        // Incepxion's own numbers: 1 order on Dec 10 (Shop I, PROCEED, WB-9 scanned), 1 on Dec 11.
        $d = $this->okPage($this->pageRead('order-summary', 'start_date=2026-12-10&end_date=2026-12-11', ['site' => 'incepxion', 'user' => $other->id]), 'order-summary')['data'];
        $this->assertSame([['2026-12-10', 'Shop I', 1, 1], ['2026-12-11', 'Shop I', 1, 0]], array_map(fn ($r) => [$r['date'], $r['page'], $r['total'], $r['scanned_waybills']], $d['rows']));
        // Likha's person on Incepxion's signature: not a person of that company.
        $this->assertPageError($this->pageRead('order-summary', '', ['site' => 'incepxion']), 403, 'actor');
        // Likha's secret on Incepxion's host: refused.
        $this->assertPageError($this->pageRead('order-summary', '', ['site' => 'incepxion', 'user' => $other->id, 'secret' => self::SECRET]), 401, 'refused');
    }

    public function test_S_393_1_a_team_reads_only_its_pages_and_a_team_with_none_is_refused(): void
    {
        AppSetting::set('site_identity.enabled', '1');
        $this->pageId('Shop L', '1001');
        $this->pageId('Shop M', '1002');
        $lead = $this->userOf('likha', 'Marketing - OIC');
        $staff = $this->userOf('likha', 'Marketing Staff 1');
        $empty = $this->userOf('likha', 'Marketing - OIC');
        // Every read is open to these roles in nav settings, so only the team decides.
        foreach (config('site_page_reads') as $class) {
            $id = DB::table('nav_links')->insertGetId(['key' => 'k' . md5($class), 'label' => 'x', 'route_url' => app($class)->navPath(), 'sort_order' => 999, 'is_active' => true]);
            foreach (['Marketing - OIC', 'Marketing Staff 1'] as $role) DB::table('nav_link_role_visibility')->insert(['nav_link_id' => $id, 'role' => $role, 'is_visible' => true]);
        }
        $chart = ['v' => 1, 'boxes' => [
            ['id' => 'aaaaaaaaaaa0', 'title' => 'CEO', 'parent_id' => null, 'user_id' => $this->ceo->id],
            ['id' => 'aaaaaaaaaaa1', 'title' => 'Team L', 'parent_id' => 'aaaaaaaaaaa0', 'user_id' => $lead->id],
            ['id' => 'aaaaaaaaaaa2', 'title' => 'Staff', 'parent_id' => 'aaaaaaaaaaa1', 'user_id' => $staff->id],
            ['id' => 'aaaaaaaaaaa3', 'title' => 'Team M', 'parent_id' => 'aaaaaaaaaaa0', 'user_id' => $empty->id],
        ], 'adds' => [], 'org' => OrgChart::defaultOrg()];
        $chart['org']['boxes'] = [
            'aaaaaaaaaaa1' => ['level' => 'team-leader', 'team' => ['name' => 'L', 'pages' => ['Shop L']]],
            'aaaaaaaaaaa3' => ['level' => 'team-leader', 'team' => ['name' => 'M', 'pages' => []]],
        ];
        $co = Company::current();
        DB::table('app_settings')->updateOrInsert(['key' => OrgChartStore::chartKey($co)], ['value' => json_encode($chart)]);
        DB::table('app_settings')->updateOrInsert(['key' => OrgChartStore::versionKey($co)], ['value' => '7']);
        Company::flush();

        $q = 'start_date=2026-12-10&end_date=2026-12-11';
        $rows = $this->okPage($this->pageRead('order-summary', $q, ['user' => $staff->id]), 'order-summary')['data'];
        $this->assertSame(['Shop L', 'Shop L'], array_column($rows['rows'], 'page'));
        $this->assertSame(5, $rows['total']['total']);
        $this->assertSame(5, $this->okPage($this->pageRead('pending-rate', $q, ['user' => $staff->id]), 'pending-rate')['data']['total']['total']);
        $this->assertSame(['Shop L'], array_column($this->okPage($this->pageRead('purchases', 'from=2026-12-10&to=2026-12-11', ['user' => $staff->id]), 'purchases')['data']['rows'], 'page'));
        $this->assertSame(['FAN', 'GLOW SERUM'], array_column($this->okPage($this->pageRead('macro-orders', 'from=2026-12-10&to=2026-12-11', ['user' => $staff->id]), 'macro-orders')['data']['rows'], 'label'));
        // Waybill print runs on Dec 10: Shop L's, Shop M's (another team's page: dropped), one by item (no page: kept).
        foreach ([['page', 'Shop L', '2026-12-11 09:00:00'], ['page', 'Shop M', '2026-12-11 11:00:00'], ['item', 'LAMP', '2026-12-11 10:00:00']] as [$by, $value, $at]) {
            DB::table('jnt_waybill_print_runs')->insert(['created_by' => $this->ceo->id, 'date' => '2026-12-10', 'mode' => 'all', 'filter_by' => $by,
                'filter_value' => $value, 'status' => 'finished', 'started_at' => $at, 'finished_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
        }
        $tq = 'date_from=2026-12-10&date_to=2026-12-10';
        $w = $this->okPage($this->pageRead('encoding-timetable', $tq, ['user' => $staff->id]), 'encoding-timetable')['data']['rows'][0]['waybill'];
        $this->assertSame([['LAMP', 'Shop L'], 2, 2, '10:00'], [array_column($w['items'], 'label'), $w['runs'], $w['done'], $w['finish_text']], json_encode($w));
        $this->assertSame(['Shop M', 'LAMP', 'Shop L'], array_column($this->okPage($this->pageRead('encoding-timetable', $tq), 'encoding-timetable')['data']['rows'][0]['waybill']['items'], 'label'));
        // The CEO still reads every page.
        $this->assertSame(['Shop L', 'Shop M', 'Shop L', 'Shop M'], array_column($this->okPage($this->pageRead('order-summary', $q), 'order-summary')['data']['rows'], 'page'));
        // A team with no page: refused.
        $this->assertPageError($this->pageRead('order-summary', $q, ['user' => $empty->id]), 403, 'actor');
    }
}
