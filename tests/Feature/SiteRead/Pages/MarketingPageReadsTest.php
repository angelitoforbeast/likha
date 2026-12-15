<?php

namespace Tests\Feature\SiteRead\Pages;

use App\Models\User;
use App\Services\SiteReads\Pages\PageRead;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 396 S-396.1: GET /api/gateway/site/reads/page/{key} for the marketing pages. Each key answers what the site page
 * shows for the same made-up data and filters (MarketingPagesTestCase), only to a person whose role's menu shows the
 * page, within its bounds, caps and time limit.
 */
class MarketingPageReadsTest extends MarketingPagesTestCase
{
    /** The page read's envelope, checked; its `data`. */
    private function pageData(string $key, string $query = '', int $siteUser = self::CEO): array
    {
        $env = $this->okData($this->pageRead($key, $query, $siteUser));
        $this->assertSame(['key', 'built_at', 'data', 'meta'], array_keys($env));
        $this->assertSame($key, $env['key']);
        $this->assertSame('2026-12-05T10:00:00+08:00', $env['built_at']);
        $this->assertSame(['rows', 'capped'], array_keys($env['meta']));
        $this->assertFalse($env['meta']['capped']);

        return $env['data'] + ['__rows' => $env['meta']['rows']];
    }

    /** The page's view lists (page => campaign => describe + rows), as the read sends them. */
    private static function listsOf(array $viewLists): array
    {
        $out = [];
        foreach (\App\Services\AdsManager\DailyOutputReport::KINDS as $kind => $label) {
            $pages = [];
            foreach ($viewLists[$kind] as $page => $campaigns) {
                $cs = [];
                foreach ($campaigns as $campaign => $c) {
                    $rows = array_map(fn ($r) => ['ad_set' => $r['ad_set'], 'ad_set_id' => $r['ad_set_id'], 'ads' => $r['ads'], 'prev_budget' => $r['prev_budget'],
                        'budget' => $r['budget'], 'prev_spend' => $r['prev_spend'], 'spend' => $r['spend'], 'day' => $r['day'], 'life' => $r['life']], $c['rows']);
                    $cs[] = ['campaign' => (string) $campaign] + array_intersect_key($c, array_flip(['item', 'item_from', 'item_day', 'item_target', 'promo', 'picture'])) + ['rows' => $rows];
                }
                $pages[] = ['page' => (string) $page, 'campaigns' => $cs];
            }
            $out[] = ['kind' => $kind, 'label' => $label, 'pages' => $pages];
        }

        return $out;
    }

    public static function days(): array
    {
        return ['today (default)' => ['', '/ads_manager/daily-output'], 'Dec 4' => ['day=2026-12-04', '/ads_manager/daily-output?day=2026-12-04']];
    }

    #[DataProvider('days')]
    public function test_S_396_1_ads_daily_output_is_the_pages_report(string $query, string $uri): void
    {
        $view = $this->web($uri, self::MARKETING)->assertOk();
        $data = $this->pageData('ads_daily_output', $query, self::MARKETING);

        $this->assertSame(['day', 'prev_day', 'next_day', 'is_today', 'synced_at', 'life_end', 'tiles', 'mini', 'lists', '__rows'], array_keys($data));
        $this->assertSame([$view->viewData('day'), $view->viewData('prevDay'), $view->viewData('nextDay'), $view->viewData('isToday'), $view->viewData('syncedAt'), $view->viewData('lifeEnd')],
            [$data['day'], $data['prev_day'], $data['next_day'], $data['is_today'], $data['synced_at'], $data['life_end']]);
        $this->assertSame($view->viewData('tiles'), $data['tiles']);
        $this->assertSame($view->viewData('mini'), $data['mini']);
        $this->assertEquals(self::listsOf($view->viewData('lists')), $data['lists']);
        $this->assertStringNotContainsString('ad_ids', json_encode($data));
    }

    public function test_S_396_1_ads_daily_output_today_has_the_made_up_moves(): void
    {
        $d = $this->pageData('ads_daily_output');

        $this->assertSame(['new' => 1, 'off' => 1, 'off_campaigns' => 1, 'on' => 1, 'budget_up' => 1, 'budget_down' => 0, 'running_ads' => 2, 'running_pages' => 1], $d['tiles']);
        $lists = array_column($d['lists'], 'pages', 'kind');
        $this->assertSame('Shop B', $lists['off'][0]['page']);
        $up = $lists['budget_up'][0]['campaigns'][0];
        $this->assertSame(['Shop A | TRIPOD | FB', 'Tripod', '499 FREE SF', 'https://cdn.example.test/a.jpg'], [$up['campaign'], $up['item'], $up['promo'], $up['picture']]);
        $this->assertEquals([500.0, 700.0, 170.0], [$up['rows'][0]['prev_budget'], $up['rows'][0]['budget'], $up['rows'][0]['spend']]);
        $this->assertSame(2, $up['rows'][0]['day']['orders']);
        $this->assertSame(4, $d['__rows']);
    }

    public function test_S_396_1_the_timeline_buckets_are_the_pages_grid(): void
    {
        foreach (['' => '', 'start=2026-12-01&end=2026-12-05&cutoff_mode=clock' => '?start=2026-12-01&end=2026-12-05&cutoff_mode=clock'] as $q => $web) {
            $grid = $this->webJson('/ads_manager/cpp/timeline/data' . $web, self::MARKETING)->assertOk()->json();
            $data = $this->pageData('cpp_timeline', $q, self::MARKETING);

            $cells = [];
            foreach ($grid['buckets'] as $b) foreach ($grid['dates'] as $date) if (isset($grid['cells'][$b][$date])) $cells[] = ['bucket' => $b, 'date' => $date] + $grid['cells'][$b][$date];
            $this->assertEquals(['start' => $grid['start'], 'end' => $grid['end'], 'dates' => $grid['dates'], 'buckets' => $grid['buckets'],
                'cutoff_mode' => $grid['cutoff_mode'], 'cells' => $cells, '__rows' => count($cells)], $data);
        }
        // Spec 398: the 393 envelope keeps a float's .0 (the page's own JSON writes 50).
        $this->assertSame(['bucket' => '10AM', 'date' => '2026-12-04', 'spent' => 50.0, 'orders' => 2, 'cpp' => 25.0], array_slice($data['cells'][0], 0, 5));
    }

    public function test_S_396_1_hourly_and_hourly_totals_are_the_pages_json(): void
    {
        foreach (['date=2026-12-04' => '?date=2026-12-04', '' => ''] as $q => $web) {
            $page = $this->webJson('/ads_manager/cpp/timeline/hourly' . $web)->assertOk()->json();
            $this->assertEquals($page + ['__rows' => count($page['pages'])], $this->pageData('cpp_hourly', $q));
        }
        foreach (['start=2026-11-20&end=2026-12-04' => '?start=2026-11-20&end=2026-12-04', '' => '', 'start=2026-10-01&end=2026-12-04' => '?start=2026-10-01&end=2026-12-04'] as $q => $web) {
            $page = $this->webJson('/ads_manager/cpp/timeline/hourly-totals' . $web)->assertOk()->json();
            $this->assertEquals($page + ['__rows' => count($page['days'])], $this->pageData('cpp_hourly_totals', $q));
        }
        $this->assertTrue($page['clamped'], 'the page clamps a long range to 31 days, and so does the read');
    }

    public static function retrieveFilters(): array
    {
        return [
            'default (yesterday)' => [''],
            'range' => ['date_from=2026-12-04&date_to=2026-12-05'],
            'last 7, page contains' => ['preset=last7&page_contains=shop'],
            'name contains' => ['date_from=2026-12-04&date_to=2026-12-05&name_contains=li'],
            'this month' => ['preset=this_month'],
        ];
    }

    #[DataProvider('retrieveFilters')]
    public function test_S_396_1_retrieve_is_the_pages_rows_and_totals(string $query): void
    {
        $view = $this->web('/pancake/retrieve2' . ($query === '' ? '' : '?' . $query), self::MARKETING)->assertOk();
        $data = $this->pageData('retrieve', $query, self::MARKETING);
        $rows = $view->viewData('rows');

        $this->assertSame([$view->viewData('preset'), $view->viewData('date_from'), $view->viewData('date_to'), $view->viewData('page_contains'), $view->viewData('name_contains')],
            [$data['preset'], $data['date_from'], $data['date_to'], $data['page_contains'], $data['name_contains']]);
        $this->assertSame([1, 200, $rows->total(), $rows->lastPage(), 'Asia/Manila'], [$data['page'], $data['per_page'], $data['total'], $data['last_page'], $data['tz']]);
        $this->assertSame($rows->getCollection()->map(fn ($r) => [
            'date_created' => $r->date_created, 'page' => $r->page, 'full_name' => $r->full_name, 'psid' => $r->psid, 'phone_number' => $r->phone_number,
            'customers_chat' => $r->customers_chat, 'shop_details' => $r->shop_details,
        ])->all(), $data['rows']);
    }

    public function test_S_396_1_retrieve_range_lists_the_conversations_without_an_order_newest_first(): void
    {
        $data = $this->pageData('retrieve', 'date_from=2026-12-04&date_to=2026-12-05');

        $this->assertSame(['Cara Today', 'Ben Psid', 'Lia Nobody'], array_column($data['rows'], 'full_name'));
        $this->assertSame(['09171234567', 'Shop A Main Branch'], [$data['rows'][2]['phone_number'], $data['rows'][2]['shop_details']]);
        $this->assertSame(3, $data['total']);
    }

    public function test_S_396_1_retrieve_pages_like_the_site(): void
    {
        for ($i = 0; $i < 205; $i++) $this->conversation('5001', sprintf('Bulk %03d', $i), 'x', '2026-12-03 ' . sprintf('%02d:%02d:00', intdiv($i, 60), $i % 60));

        $two = $this->pageData('retrieve', 'date_from=2026-12-03&date_to=2026-12-03&page=2');
        $view = $this->web('/pancake/retrieve2?date_from=2026-12-03&date_to=2026-12-03&page=2')->viewData('rows');

        $this->assertSame([2, 2, 205, 5], [$two['page'], $two['last_page'], $two['total'], count($two['rows'])]);
        $this->assertSame($view->getCollection()->pluck('full_name')->all(), array_column($two['rows'], 'full_name'));
    }

    public static function hidden(): array
    {
        return [
            'daily output' => ['ads_daily_output', ''],
            'timeline' => ['cpp_timeline', ''],
            'hourly' => ['cpp_hourly', ''],
            'hourly totals' => ['cpp_hourly_totals', ''],
            'retrieve' => ['retrieve', ''],
            'retrieve export' => ['retrieve_export', ''],
        ];
    }

    #[DataProvider('hidden')]
    public function test_S_396_1_a_role_whose_menu_hides_the_page_and_an_inactive_person_are_refused(string $key, string $query): void
    {
        $this->assertError($this->pageRead($key, $query, self::ENCODER), 403, 'actor');
        $this->assertError($this->pageRead($key, $query, self::GONE), 403, 'actor');
        $this->assertError($this->pageRead($key, $query, 999), 403, 'actor');
        $this->assertError($this->pageRead($key, $query, null), 422, 'filters');
        $this->pageRead($key, $query, self::MARKETING)->assertOk();
    }

    public function test_S_396_1_the_timeline_keeps_the_pages_own_marketing_rule_even_when_the_menu_shows_cpp(): void
    {
        $link = DB::table('nav_links')->where('route_url', '/ads_manager/cpp')->value('id');
        DB::table('nav_link_role_visibility')->updateOrInsert(['nav_link_id' => $link, 'role' => 'Data Encoder'], ['is_visible' => true]);
        $this->web('/ads_manager/cpp/timeline', self::ENCODER)->assertNotFound();

        foreach (['cpp_timeline', 'cpp_hourly', 'cpp_hourly_totals'] as $key) $this->assertError($this->pageRead($key, '', self::ENCODER), 403, 'actor');
    }

    public static function refusals(): array
    {
        return [
            'unknown key' => ['nope', '', 404, 'not_found'],
            'a parameter the key does not take' => ['ads_daily_output', 'day=2026-12-04&page_contains=x', 422, 'filters'],
            'pages' => ['ads_daily_output', 'pages=1001', 422, 'filters'],
            'impossible day' => ['ads_daily_output', 'day=2026-02-30', 422, 'filters'],
            'future day' => ['ads_daily_output', 'day=2026-12-06', 422, 'filters'],
            'timeline 32 days' => ['cpp_timeline', 'start=2026-11-04&end=2026-12-05', 422, 'filters'],
            'timeline mode' => ['cpp_timeline', 'cutoff_mode=other', 422, 'filters'],
            'hourly date' => ['cpp_hourly', 'date=12/04/2026', 422, 'filters'],
            'retrieve one date only' => ['retrieve', 'date_from=2026-12-04', 422, 'filters'],
            'retrieve 32 days' => ['retrieve', 'date_from=2026-11-01&date_to=2026-12-02', 422, 'filters'],
            'retrieve preset' => ['retrieve', 'preset=all', 422, 'filters'],
            'retrieve long text' => ['retrieve', 'name_contains=' . str_repeat('a', 201), 422, 'filters'],
            'retrieve page 0' => ['retrieve', 'page=0', 422, 'filters'],
            'site_user not digits' => ['retrieve', '', 422, 'filters', 'site_user=1e3'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_S_396_1_wrong_input_is_refused_before_anything_is_read(string $key, string $query, int $status, string $code, ?string $raw = null): void
    {
        $count = 0;
        DB::listen(function ($q) use (&$count) {
            if (preg_match('/ads_manager_reports|macro_output|cpp_snapshots|pancake_conversations/', $q->sql)) $count++;
        });
        $r = $raw !== null ? $this->read('page/' . $key, $raw) : $this->pageRead($key, $query);
        $this->assertError($r, $status, $code);
        $this->assertSame(0, $count);
    }

    public function test_S_396_1_a_star_actor_reads_no_page(): void
    {
        $this->actors('forbeast:*');

        $this->assertError($this->pageRead('retrieve', 'pages=1001'), 403, 'actor');
        $this->assertError($this->pageRead('retrieve'), 403, 'actor');
    }

    public function test_S_396_1_the_signature_covers_the_key(): void
    {
        $headers = $this->signedHeaders('page/retrieve', 'site_user=501');
        $r = $this->send('GET', '/api/gateway/site/reads/page/retrieve_export?site_user=501', $headers);

        $this->assertError($r, 401, 'refused');
    }

    public function test_S_396_1_too_many_rows_is_too_large_never_part_of_a_list(): void
    {
        $rows = [];
        for ($i = 0; $i < 2001; $i++) {
            $rows[] = ['ad_id' => "n{$i}", 'first_started' => '2026-12-05', 'ad_created_day' => '2026-12-05', 'page_name' => 'Shop A',
                'campaign_id' => 'cn', 'campaign_name' => 'Shop A | NEW | FB', 'ad_set_id' => "sn{$i}", 'ad_set_name' => "Set {$i}", 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 200) as $chunk) DB::table('ad_catalog')->insert($chunk);

        $this->assertError($this->pageRead('ads_daily_output'), 503, 'too_large');
    }

    public function test_S_396_1_a_read_past_its_time_is_too_slow(): void
    {
        config(['site_page_reads.slow_test' => SlowTestRead::class]);

        $this->assertError($this->pageRead('slow_test'), 503, 'too_slow');
        $this->assertSame(1, SlowTestRead::$statements, 'the statement after the budget ran out never ran');
    }
}

/** A key that spends its 50 ms budget before its second statement. */
final class SlowTestRead implements PageRead, \App\Services\SiteReads\Pages\PageReadLimits
{
    public const LIMIT_MS = 50;

    /** Spec 398: the 393 controller reads a key's limits through PageReadLimits. */
    public function maxRows(): int
    {
        return 2000;
    }

    public function limitMs(): int
    {
        return self::LIMIT_MS;
    }

    public static int $statements = 0;

    public function key(): string
    {
        return 'slow_test';
    }

    public function navPath(): string
    {
        return '/pancake/retrieve2';
    }

    public function rules(): array
    {
        return [];
    }

    public function read(array $params, User $siteUser): array
    {
        self::$statements = 0;
        DB::table('users')->count();
        self::$statements++;
        usleep(80000);
        DB::table('users')->count();
        self::$statements++;

        return ['data' => [], 'rows' => 0];
    }
}
