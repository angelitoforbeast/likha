<?php

namespace Tests\Feature\SiteReads\Shipping397;

use App\Services\SiteReads\Pages\Shipping\HoldRead;
use App\Services\SiteReads\Pages\Shipping\RtsRead;
use App\Services\SiteReads\Pages\Shipping\SupplyRead;
use App\Services\SiteReads\Pages\ReadBudget;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../../Company/368b/D/JntCompanyTestCase.php';
require_once __DIR__ . '/ShippingFixture.php';
require_once __DIR__ . '/SignsPageReads.php';

/**
 * Spec 397 S-397.1 and S-397.2 through the signed API: each shipping key answers the site page's own rows, totals and
 * order for the same made-up rows and filters; the export is the page's file byte for byte; a person whose role's menu
 * hides the page, an inactive person, an unknown key or parameter is refused before anything is read; caps and the
 * time limit hold.
 */
class ShippingReadTest extends JntCompanyTestCase
{
    use ShippingFixture;
    use SignsPageReads;

    private int $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeNow();
        $this->seedShipping();
        $this->readApiOn();
        $this->reader = $this->person('Marketing Staff 1');
        foreach (['/jnt_rts', '/jnt/hold', '/jnt/supply'] as $path) $this->menuShows($path, 'Marketing Staff 1');
    }

    /** The page's view data, as the signed-in CEO sees it. */
    private function page(string $url): array
    {
        $this->signIn('likha');
        $data = $this->get($url)->assertOk()->original->getData();
        auth()->forgetGuards();

        return $data;
    }

    private static function asJson(mixed $v): mixed
    {
        return json_decode(json_encode(self::plain($v), JSON_PRESERVE_ZERO_FRACTION), true);
    }

    public function test_S_397_1_rts_answers_the_pages_groups_in_its_table_order_with_its_charts(): void
    {
        $page = $this->page('/jnt_rts?from=2026-10-01&to=2026-12-10');
        $j = $this->pageData($this->pageRead('page', 'rts', 'from=2026-10-01&site_user=' . $this->reader . '&to=2026-12-10'), 'rts');
        $d = $j['data'];

        $expected = self::asJson($page['results']);
        usort($expected, fn ($a, $b) => $b['rts_percent'] <=> $a['rts_percent']);
        $this->assertEqualsCanonicalizing($expected, $d['rows']);
        $this->assertSame(array_column($expected, 'rts_percent'), array_column($d['rows'], 'rts_percent'), 'RTS% high to low, as the page table');
        $this->assertEquals(self::asJson($page['full']), $d['full']);
        $this->assertEquals(self::asJson($page['projection']), $d['projection']);
        $this->assertSame(self::asJson($page['itemOptions']), $d['item_options']);
        $this->assertSame(['from' => '2026-10-01', 'to' => '2026-12-10', 'notice' => null], array_intersect_key($d, ['from' => 1, 'to' => 1, 'notice' => 1]));
        $this->assertSame(['rows' => count($expected), 'capped' => false], $j['meta']);
        // Made-up rows: 13 J&T rows, 4 RTS, 6 delivered, 3 in transit.
        $this->assertSame([13, 4, 6, 3], [$d['full']['total'], $d['full']['totalRts'], $d['full']['totalDelivered'], $d['full']['totalTransit']]);

        // The defaults (this month to today) and the 93-day notice, as the page.
        $def = $this->pageData($this->pageRead('page', 'rts', 'site_user=' . $this->reader), 'rts')['data'];
        $this->assertSame(['2026-12-01', '2026-12-10'], [$def['from'], $def['to']]);
        $long = $this->pageData($this->pageRead('page', 'rts', 'from=2026-01-01&site_user=' . $this->reader . '&to=2026-12-10'), 'rts')['data'];
        $this->assertSame([], $long['rows']);
        $this->assertSame($this->page('/jnt_rts?from=2026-01-01&to=2026-12-10')['rangeNotice'], $long['notice']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function holdCases(): array
    {
        return [
            'item name, per date' => ['from=2026-11-01&group=item_name&lookback_days=3&per_date=1&to=2026-12-10&as_of_date=2026-12-10',
                'q=&date_range=2026-11-01+to+2026-12-10&group=item_name&per_date=1&lookback_days=3&as_of_date=2026-12-10'],
            'units, per date' => ['from=2026-11-01&group=item&lookback_days=5&per_date=1&to=2026-12-10&as_of_date=2026-12-10',
                'q=&date_range=2026-11-01+to+2026-12-10&group=item&per_date=1&lookback_days=5&as_of_date=2026-12-10'],
            'page, list' => ['from=2026-11-01&group=page&lookback_days=3&per_date=0&to=2026-12-10&as_of_date=2026-12-09',
                'q=&date_range=2026-11-01+to+2026-12-10&group=page&per_date=0&lookback_days=3&as_of_date=2026-12-09'],
            'search and blank waybills' => ['from=2026-11-01&group=item_name&include_blank=1&lookback_days=7&per_date=0&q=soap&to=2026-12-10&as_of_date=2026-12-10',
                'q=soap&date_range=2026-11-01+to+2026-12-10&group=item_name&per_date=0&lookback_days=7&as_of_date=2026-12-10&include_blank=1'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('holdCases')]
    public function test_S_397_1_hold_answers_the_pages_rows_totals_and_order(string $query, string $pageQuery): void
    {
        $page = $this->page('/jnt/hold?' . $pageQuery);
        $d = $this->pageData($this->pageRead('page', 'hold', $query . '&site_user=' . $this->reader), 'hold')['data'];

        $this->assertEquals(self::asJson(HoldRead::shape($page, '2026-11-01', '2026-12-10')), $d);
        $this->assertSame($page['holdsCount'], $d['holds_count']);
        $this->assertSame((int) $page['grandTotal'], $d['grand_total']);
        $this->assertNotEmpty($d['rows']);
    }

    public function test_S_397_1_hold_defaults_are_the_pages_default_view(): void
    {
        $d = $this->pageData($this->pageRead('page', 'hold', 'site_user=' . $this->reader), 'hold')['data'];
        $page = $this->page('/jnt/hold?q=&date_range=2026-11-01+to+2026-12-10&group=item_name&per_date=1&lookback_days=3&as_of_date=2026-12-10');
        $this->assertEquals(self::asJson(HoldRead::shape($page, '2026-11-01', '2026-12-10')), $d);
        // Made-up rows: 8 orders with a waybill and no J&T row from Nov 1 (W102, W105, W107, W108, W200, W202, W203, W204).
        $this->assertSame(8, $d['holds_count']);
    }

    public function test_S_397_1_hold_download_answers_the_pages_list(): void
    {
        foreach (['from=2026-11-01&to=2026-12-10' => 'date_range=2026-11-01+to+2026-12-10',
                  'from=2026-11-01&page_name=Shop%20L2&q=fan&to=2026-12-10' => 'date_range=2026-11-01+to+2026-12-10&PAGE=Shop+L2&q=fan'] as $q => $pq) {
            $page = $this->page('/jnt/hold/download?' . $pq);
            $d = $this->pageData($this->pageRead('page', 'hold-download', $q . '&site_user=' . $this->reader), 'hold-download')['data'];
            $this->assertSame($page['totalHolds'], $d['total']);
            $this->assertSame(self::asJson($page['pages']), $d['pages']);
            $this->assertEquals(self::asJson(collect($page['records']->items())->map(fn ($r) => (array) $r)->all()), $d['rows']);
            $this->assertSame([1, 1, 100], [$d['current_page'], $d['last_page'], $d['per_page']]);
        }
        $this->assertSame(['2 x Fan', 'Fan'], array_column($d['rows'], 'item_name'), 'newest first, as the page');
    }

    public function test_S_397_1_supply_answers_the_pages_items_cards_and_rules(): void
    {
        foreach (['' => '', 'as_of_date=2026-12-09&q=soap&recent_days=7&running_threshold=0.2&velocity_days=14' => 'q=soap&velocity_days=14&running_threshold=0.2&as_of_date=2026-12-09&recent_days=7'] as $q => $pq) {
            $page = $this->page('/jnt/supply' . ($pq === '' ? '' : '?' . $pq));
            $d = $this->pageData($this->pageRead('page', 'supply', ($q === '' ? '' : $q . '&') . 'site_user=' . $this->reader), 'supply')['data'];
            $this->assertEquals(self::asJson(array_map([SupplyRead::class, 'row'], array_values($page['items']))), $d['rows']);
            $this->assertSame([$page['itemsWithHolds'], $page['totalHoldUnits'], $page['totalRecommended']], [$d['items_with_holds'], $d['total_hold_units'], $d['total_recommended']]);
            $this->assertSame(collect($page['classRules'])->pluck('class_key')->all(), array_column($d['class_rules'], 'class_key'));
            $this->assertEquals(self::asJson($page['dloColorRules']), $d['dlo_color_rules']);
            $this->assertFalse($d['can_edit']);
            $this->assertSame('2026-12-10', $d['today']);
        }
        // Made-up rows: Fan has 3 hold units and a projected profit of 35.97%.
        $all = $this->pageData($this->pageRead('page', 'supply', 'site_user=' . $this->reader), 'supply')['data']['rows'];
        $this->assertSame(['Fan', 3, 35.97], [$all[0]['item'], $all[0]['hold_units'], $all[0]['profit_pct']]);
    }

    public function test_S_397_1_supply_sends_the_saved_layout_checked(): void
    {
        DB::table('app_settings')->insert(['key' => 'ui_supply_table_state', 'value' => json_encode(['time' => 1, 'order' => [[2, 'asc'], [99, 'desc'], [1, 'up']],
            'ColReorder' => [1, 0, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11], 'columns' => array_map(fn ($i) => ['visible' => $i !== 10, 'search' => ['search' => 'x']], range(0, 11))]),
            'created_at' => now(), 'updated_at' => now()]);
        $d = $this->pageData($this->pageRead('page', 'supply', 'site_user=' . $this->reader), 'supply')['data'];
        $this->assertSame(['order' => [[2, 'asc']], 'col_reorder' => [1, 0, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11],
            'visible' => array_map(fn ($i) => $i !== 10, range(0, 11))], $d['table_state']);
    }

    public function test_S_397_2_the_export_is_the_pages_file_byte_for_byte(): void
    {
        foreach (['from=2026-11-01&to=2026-12-10' => 'date_range=2026-11-01+to+2026-12-10',
                  'from=2026-11-01&page_name=Shop%20L&q=soap&to=2026-12-10' => 'date_range=2026-11-01+to+2026-12-10&PAGE=Shop+L&q=soap'] as $q => $pq) {
            $this->signIn('likha');
            $page = $this->get('/jnt/hold/export?' . $pq)->assertOk();
            auth()->forgetGuards();
            $r = $this->pageRead('export', 'hold-download', $q . '&site_user=' . $this->reader);
            $r->assertOk();
            $this->assertSame($page->getContent(), $r->getContent());
            $this->assertSame($page->headers->get('Content-Disposition'), $r->headers->get('Content-Disposition'));
            $this->assertSame('text/csv; charset=UTF-8', $r->headers->get('Content-Type'));
            $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        }
        $this->assertRefused($this->pageRead('export', 'hold-download', 'from=2026-01-01&site_user=' . $this->reader . '&to=2026-01-02'), 409, 'empty');
        $this->assertRefused($this->pageRead('export', 'rts', 'site_user=' . $this->reader), 404, 'not_found');
        $this->assertRefused($this->pageRead('export', 'hold-download', 'p=2&site_user=' . $this->reader), 422, 'filters');
    }

    public function test_S_397_2_the_export_refuses_over_its_row_cap(): void
    {
        $orig = \App\Services\SiteReads\Pages\Shipping\HoldDownloadExport::MAX_ROWS;
        $this->app->bind(\App\Services\SiteReads\Pages\Shipping\HoldDownloadExport::class, fn () => new class extends \App\Services\SiteReads\Pages\Shipping\HoldDownloadExport {
            public function export(array $params, \App\Models\User $siteUser): ?array
            {
                [, , $in] = \App\Services\SiteReads\Pages\Shipping\HoldDownloadRead::request($params);

                return app(\App\Services\Jnt\HoldDownloadReport::class)->csv(\Illuminate\Http\Request::create('/', 'GET', $in), 2);
            }
        });
        $this->assertSame(20000, $orig);
        $this->assertRefused($this->pageRead('export', 'hold-download', 'from=2026-11-01&site_user=' . $this->reader . '&to=2026-12-10'), 503, 'too_large');
    }

    public function test_S_397_1_refusals_before_anything_is_read(): void
    {
        $u = 'site_user=' . $this->reader;
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertRefused($this->pageRead('page', 'nope', $u), 404, 'not_found');
        // A gateway's "*" actor reads only with a Page list (spec 360): never a page read or export.
        DB::table('app_settings')->where('key', 'site_read.actors')->update(['value' => 'forbeast:*']);
        \App\Support\Company::flush();
        $this->assertRefused($this->pageRead('page', 'rts', $u), 403, 'actor');
        $this->assertRefused($this->pageRead('export', 'hold-download', $u), 403, 'actor');
        $this->readApiOn();
        $this->assertRefused($this->pageRead('page', 'rts', ''), 422, 'filters');
        $this->assertRefused($this->pageRead('page', 'rts', 'site_user=0'), 422, 'filters');
        $this->assertRefused($this->pageRead('page', 'rts', 'debug=1&' . $u), 422, 'filters');
        $this->assertRefused($this->pageRead('page', 'rts', 'from=2026-13-01&' . $u), 422, 'filters');
        $this->assertRefused($this->pageRead('page', 'supply', 'debug_item=fan&' . $u), 422, 'filters');
        $this->assertRefused($this->pageRead('page', 'supply', 'velocity_days=0&' . $u), 422, 'filters');
        $this->assertRefused($this->pageRead('page', 'hold', 'group=sender&' . $u), 422, 'filters');
        $this->assertRefused($this->pageRead('page', 'hold', 'from=2026-12-01&' . $u), 422, 'filters');
        $this->assertRefused($this->pageRead('page', 'hold', 'from=2026-12-02&' . $u . '&to=2026-12-01'), 422, 'filters');
        $this->assertRefused($this->pageRead('page', 'hold', 'from=2026-08-01&' . $u . '&to=2026-12-10'), 422, 'filters');
        $this->assertSame([], array_filter(DB::getQueryLog(), fn ($q) => preg_match('/macro_output|from_jnts/', $q['query'])));

        // A person whose role's menu hides the page, an inactive person, someone of no profile: 403 actor.
        $hidden = $this->person('Data Encoder');
        $this->assertRefused($this->pageRead('page', 'rts', 'site_user=' . $hidden), 403, 'actor');
        $this->assertRefused($this->pageRead('export', 'hold-download', 'site_user=' . $hidden), 403, 'actor');
        $gone = $this->person('Marketing Staff 1', 'Inactive');
        $this->assertRefused($this->pageRead('page', 'hold', 'site_user=' . $gone), 403, 'actor');
        $this->assertRefused($this->pageRead('page', 'hold', 'site_user=999999'), 403, 'actor');
        // Hidden again for Marketing: refused at once.
        DB::table('nav_link_role_visibility')->where('role', 'Marketing Staff 1')->update(['is_visible' => 0]);
        $this->assertRefused($this->pageRead('page', 'supply', $u), 403, 'actor');
        // The CEO sees every page.
        $this->pageData($this->pageRead('page', 'supply', 'site_user=' . $this->person('CEO')), 'supply');

        // A signature for one key never reads another.
        $this->assertRefused($this->pageRead('page', 'supply', $u, ['signed_path' => '/api/gateway/site/reads/page/rts']), 401, 'refused');
        $this->assertRefused($this->pageRead('page', 'rts', $u, ['signed_path' => '/api/gateway/site/reads/page']), 401, 'refused');
    }

    public function test_S_397_1_the_row_cap_cuts_rows_and_says_so(): void
    {
        $this->app->bind(RtsRead::class, fn () => new class extends RtsRead {
            public function maxRows(): int
            {
                return 2;
            }
        });
        $j = $this->pageData($this->pageRead('page', 'rts', 'from=2026-10-01&site_user=' . $this->reader . '&to=2026-12-10'), 'rts');
        $this->assertCount(2, $j['data']['rows']);
        $this->assertSame(100.0, $j['data']['rows'][0]['rts_percent']);
        $this->assertTrue($j['meta']['capped']);
        $this->assertSame(2, $j['meta']['rows']); // spec 398: 393's meta.rows counts the rows sent
        // The charts stay the whole range's.
        $this->assertSame(13, $j['data']['full']['total']);
    }

    public function test_S_397_1_a_team_reads_only_its_pages_rows_and_a_team_with_none_is_refused(): void
    {
        // Spec 389 teams, as the generic page read (393) applies them: Team L has Shop L only, Team M no page.
        \App\Models\AppSetting::set('site_identity.enabled', '1');
        foreach (['Shop L' => '1001', 'Shop L2' => '1002'] as $page => $id) {
            \App\Models\PageSetting::create(['page_name' => $page, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $id, 'active' => true]);
        }
        $ceo = $this->person('CEO');
        $lead = $this->person('Marketing - OIC');
        $empty = $this->person('Marketing - OIC');
        foreach (['/jnt_rts', '/jnt/hold', '/jnt/supply'] as $path) $this->menuShows($path, 'Marketing - OIC');
        $chart = ['v' => 1, 'boxes' => [
            ['id' => 'aaaaaaaaaaa0', 'title' => 'CEO', 'parent_id' => null, 'user_id' => $ceo],
            ['id' => 'aaaaaaaaaaa1', 'title' => 'Team L', 'parent_id' => 'aaaaaaaaaaa0', 'user_id' => $lead],
            ['id' => 'aaaaaaaaaaa2', 'title' => 'Staff', 'parent_id' => 'aaaaaaaaaaa1', 'user_id' => $this->reader],
            ['id' => 'aaaaaaaaaaa3', 'title' => 'Team M', 'parent_id' => 'aaaaaaaaaaa0', 'user_id' => $empty],
        ], 'adds' => [], 'org' => \App\Support\OrgChart\OrgChart::defaultOrg()];
        $chart['org']['boxes'] = [
            'aaaaaaaaaaa1' => ['level' => 'team-leader', 'team' => ['name' => 'L', 'pages' => ['Shop L']]],
            'aaaaaaaaaaa3' => ['level' => 'team-leader', 'team' => ['name' => 'M', 'pages' => []]],
        ];
        $co = \App\Support\Company::current();
        DB::table('app_settings')->updateOrInsert(['key' => \App\Support\OrgChart\OrgChartStore::chartKey($co)], ['value' => json_encode($chart)]);
        DB::table('app_settings')->updateOrInsert(['key' => \App\Support\OrgChart\OrgChartStore::versionKey($co)], ['value' => '7']);
        \App\Support\Company::flush();
        $this->assertSame(['Shop L'], \App\Support\OrgChart\TeamPages::visibleTo($this->reader, $co));

        $read = fn (string $key, string $q, ?int $who = null) => $this->pageData($this->pageRead('page', $key,
            ($q === '' ? '' : $q . '&') . 'site_user=' . ($who ?? $this->reader)), $key)['data'];
        $range = 'from=2026-10-01&to=2026-12-10';

        // RTS: only Shop L's sender, and its charts and item list are Shop L's too.
        $rts = $read('rts', $range);
        $this->assertSame(['Sender L'], array_values(array_unique(array_column($rts['rows'], 'sender'))));
        $this->assertSame(9, $rts['full']['total']);
        $this->assertNotContains('Fan', $rts['item_options']);
        $this->assertSame(13, $read('rts', $range, $ceo)['full']['total'], 'the CEO still reads every page');

        // Hold: the page list has Shop L only; the item list has no Shop L2 item.
        $this->assertSame(['Shop L'], array_column($read('hold', 'from=2026-10-01&group=page&to=2026-12-10')['rows'], 'label'));
        $this->assertNotContains('Fan', array_column($read('hold', $range)['rows'], 'label'));

        // Hold orders, its export and Supply: Shop L's orders only.
        $this->assertSame(['Shop L'], array_values(array_unique(array_column($read('hold-download', $range)['rows'], 'page'))));
        $csv = $this->pageRead('export', 'hold-download', 'from=2026-10-01&site_user=' . $this->reader . '&to=2026-12-10');
        $csv->assertOk();
        $this->assertStringContainsString('"BUYER 9 LIKHA"', $csv->getContent());
        $this->assertStringNotContainsString('FAN', $csv->getContent(), 'no Shop L2 order');
        $team = $read('supply', '');
        $this->assertNotContains('Fan', array_column($team['rows'], 'item'));
        $this->assertContains('Fan', array_column($read('supply', '', $ceo)['rows'], 'item'));

        // A team with no page: refused, before any shipping table is read.
        foreach (['rts', 'hold', 'hold-download', 'supply'] as $key) {
            $this->assertRefused($this->pageRead('page', $key, 'site_user=' . $empty), 403, 'actor');
        }
        $this->assertRefused($this->pageRead('export', 'hold-download', 'site_user=' . $empty), 403, 'actor');

        // The team's Supply is the CEO's Supply once Shop L2 had no orders, slices or ads: profit counts its pages only.
        DB::table('macro_output')->where('PAGE', 'Shop L2')->delete();
        DB::table('daily_page_primary_item')->where('page_key', 'shop l2')->delete();
        DB::table('ads_manager_reports')->where('page_name', 'Shop L2')->delete();
        $this->assertSame($read('supply', '', $ceo)['rows'], $team['rows']);
    }

    public function test_S_397_1_the_time_limit_refuses_too_slow(): void
    {
        // No statement starts once the budget is spent.
        $this->app->bind(RtsRead::class, fn () => new class extends RtsRead {
            public function limitMs(): int
            {
                return 5;
            }

            public function read(array $params, \App\Models\User $siteUser): array
            {
                usleep(20000);

                return parent::read($params, $siteUser);
            }
        });
        $this->assertRefused($this->pageRead('page', 'rts', 'site_user=' . $this->reader), 503, 'too_slow');
        $this->assertNull(ReadBudget::left(), 'the budget ends with the read'); // spec 398: 393's ReadBudget, null outside a read

        // PHP past the budget after the last statement: refused too.
        $this->app->bind(RtsRead::class, fn () => new class extends RtsRead {
            public function limitMs(): int
            {
                return 5;
            }

            public function read(array $params, \App\Models\User $siteUser): array
            {
                usleep(20000);

                return ['rows' => []];
            }
        });
        $this->assertRefused($this->pageRead('page', 'rts', 'site_user=' . $this->reader), 503, 'too_slow');
    }
}
