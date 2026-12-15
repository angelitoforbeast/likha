<?php

namespace Tests\Feature\SiteRead;

use App\Services\SiteRead\CppRead;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 388: GET /api/gateway/site/reads/cpp, the CPP table of /ads_manager/cpp for the signing company, view only.
 * One company per site line here (both lines, through the data provider); two companies on one server are in
 * SiteReadCppCompaniesTest, the page's own numbers in tests/Feature/CPP/CppReadSameNumbersTest.
 *
 * Made-up rows (the clock is 2026-12-05 10:00 Manila):
 * - Shop A (Page 1001): Dec 1 spend 100 (10 messages, 2,000 impressions), orders 2 PROCEED + 1 CANNOT PROCEED Tripod 499;
 *   Dec 2 spend 50 (5, 1,000), 1 order Lamp 350; Dec 3 one order and no spend (not counted).
 * - Shop B (Page 1002): Dec 2 spend 200 (20, 4,000), 4 orders Fan 899.
 * - Shop A, Nov 20: spend 999, outside the range.
 */
class SiteReadCppTest extends SiteReadTestCase
{
    use CppRows;

    private array $cppQueries = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cppTables();
        $this->page('Shop A', '1001');
        $this->page('Shop B', '1002');
        $this->spend('Shop A', '2026-12-01', 100, 10, 2000);
        foreach (['PROCEED', 'PROCEED', 'CANNOT PROCEED'] as $s) $this->sale('Shop A', '2026-12-01', $s);
        $this->spend('Shop A', '2026-12-02', 50, 5, 1000);
        $this->sale('Shop A', '2026-12-02', 'PROCEED', 'Lamp', '350');
        $this->sale('Shop A', '2026-12-03', 'PROCEED', 'Mug', '199');
        $this->spend('Shop B', '2026-12-02', 200, 20, 4000);
        for ($i = 0; $i < 4; $i++) $this->sale('Shop B', '2026-12-02', 'PROCEED', 'Fan', '899');
        $this->spend('Shop A', '2026-11-20', 999, 99, 9999);
        DB::listen(function ($q) {
            if (str_contains($q->sql, 'ads_manager_reports') || str_contains($q->sql, 'macro_output')) $this->cppQueries[] = $q->sql;
        });
    }

    private const RANGE = 'from=2026-12-01&to=2026-12-05';

    /** JSON writes 150.0 as 150: numbers are compared as numbers (ints as floats on both sides), null stays null. */
    private static function n(mixed $v): mixed
    {
        return is_array($v) ? array_map([self::class, 'n'], $v) : (is_int($v) ? (float) $v : $v);
    }

    private function same(array $expected, mixed $actual): void
    {
        $this->assertSame(self::n($expected), self::n($actual));
    }

    private static function line(string $date, string $item, string $price): array
    {
        return ['date' => $date, 'items' => [$item], 'prices' => [$price], 'tie' => false];
    }

    #[DataProvider('sites')]
    public function test_S_388_A_1_the_table_has_the_pages_rows_totals_and_days_with_spend(string $site): void
    {
        $this->onSite($site);
        $data = $this->okData($this->read('cpp', self::RANGE));

        $this->assertSame(['from', 'to', 'item', 'rows', 'by_date', 'total'], array_keys($data));
        $this->assertSame(['2026-12-01', '2026-12-05', null], [$data['from'], $data['to'], $data['item']]);
        $this->same([
            ['page' => 'Shop A', 'spent' => 150.0, 'orders' => 4, 'cpp' => 37.5, 'cpi' => 50.0, 'cpm' => 10.0, 'tcpr_pct' => 25.0,
                'main_items' => [self::line('2026-12-02', 'Lamp', '350'), self::line('2026-12-01', 'Tripod', '499')]],
            ['page' => 'Shop B', 'spent' => 200.0, 'orders' => 4, 'cpp' => 50.0, 'cpi' => 50.0, 'cpm' => 10.0, 'tcpr_pct' => 0.0,
                'main_items' => [self::line('2026-12-02', 'Fan', '899')]],
        ], $data['rows']);
        $this->same([
            ['date' => '2026-12-01', 'spent' => 100.0, 'orders' => 3, 'cpp' => 100 / 3, 'cpi' => 50.0, 'cpm' => 10.0, 'tcpr_pct' => 1 / 3 * 100],
            ['date' => '2026-12-02', 'spent' => 250.0, 'orders' => 5, 'cpp' => 50.0, 'cpi' => 50.0, 'cpm' => 10.0, 'tcpr_pct' => 0.0],
        ], $data['by_date']);
        $this->same(['pages' => 2, 'spent' => 350.0, 'orders' => 8, 'cpp' => 43.75, 'cpi' => 50.0, 'cpm' => 10.0, 'tcpr_pct' => 12.5,
            'main_items' => [self::line('2026-12-02', 'Fan', '899'), self::line('2026-12-01', 'Tripod', '499')]], $data['total']);
        $this->assertStringNotContainsString('CUSTOMER-MARKER-388', $this->read('cpp', self::RANGE)->getContent());
    }

    public function test_S_388_A_1_no_dates_is_the_pages_default_of_the_7_days_ending_today(): void
    {
        $data = $this->okData($this->read('cpp'));

        $this->assertSame(['2026-11-29', '2026-12-05'], [$data['from'], $data['to']]);
        $this->assertSame(['Shop A', 'Shop B'], array_column($data['rows'], 'page'));
    }

    public function test_S_388_A_1_the_item_filter_is_the_pages(): void
    {
        $data = $this->okData($this->read('cpp', self::RANGE . '&item=Lamp'));

        // A page with the item on a day with spend keeps all its numbers; the days list only pages with the item that day.
        $this->assertSame('Lamp', $data['item']);
        $this->assertSame(['Shop A'], array_column($data['rows'], 'page'));
        $this->same([150.0], [$data['rows'][0]['spent']]);
        $this->same([['date' => '2026-12-02', 'spent' => 50.0, 'orders' => 1, 'cpp' => 50.0, 'cpi' => 50.0, 'cpm' => 10.0, 'tcpr_pct' => 0.0]], $data['by_date']);
        $this->same([1, 150.0, 4], [$data['total']['pages'], $data['total']['spent'], $data['total']['orders']]);
        // An item only on a day with no spend (Mug, Dec 3) shows nothing.
        $none = $this->okData($this->read('cpp', self::RANGE . '&item=Mug'));
        $this->same([[], [], 0, 0.0, null], [$none['rows'], $none['by_date'], $none['total']['pages'], $none['total']['spent'], $none['total']['cpp']]);
    }

    public function test_S_388_A_1_a_range_with_no_spend_is_an_empty_table(): void
    {
        $data = $this->okData($this->read('cpp', 'from=2026-11-25&to=2026-11-28'));

        $this->assertSame([[], []], [$data['rows'], $data['by_date']]);
        $this->same(['pages' => 0, 'spent' => 0.0, 'orders' => 0, 'cpp' => null, 'cpi' => null, 'cpm' => null, 'tcpr_pct' => null, 'main_items' => []], $data['total']);
    }

    /** @return array<string, array{0: string}> */
    public static function badFilters(): array
    {
        return [
            'only from' => ['from=2026-12-01'],
            'only to' => ['to=2026-12-05'],
            'reversed' => ['from=2026-12-05&to=2026-12-01'],
            '32 days' => ['from=2026-11-04&to=2026-12-05'],
            'a future end' => ['from=2026-12-01&to=2026-12-06'],
            'an impossible date' => ['from=2026-11-31&to=2026-12-05'],
            'not a date' => ['from=last-week&to=2026-12-05'],
            'an unknown filter' => [self::RANGE . '&page=Shop%20A'],
            'the page snapshot' => [self::RANGE . '&snapshot=1'],
            'an empty item' => [self::RANGE . '&item='],
            'an item with a space at the end' => [self::RANGE . '&item=Lamp%20'],
            'an item with a line break' => [self::RANGE . '&item=La%0Amp'],
            'an item of 201 characters' => [self::RANGE . '&item=' . str_repeat('a', 201)],
            'a malformed page list' => [self::RANGE . '&pages=1002%2C1001'],
            'an empty page list' => [self::RANGE . '&pages='],
        ];
    }

    #[DataProvider('badFilters')]
    public function test_S_388_A_3_bad_filters_are_422_before_anything_is_read(string $query): void
    {
        $this->assertError($this->read('cpp', $query), 422, 'filters');
        $this->assertSame([], $this->cppQueries);
    }

    public function test_S_388_A_3_31_days_and_an_item_of_200_characters_pass(): void
    {
        $this->okData($this->read('cpp', 'from=2026-11-05&to=2026-12-05'));
        $this->okData($this->read('cpp', self::RANGE . '&item=' . str_repeat('ñ', 200)));
    }

    #[DataProvider('sites')]
    public function test_S_388_A_3_the_357_checks_answer_as_for_replies(string $site): void
    {
        $this->onSite($site);
        $uri = '/api/gateway/site/reads/cpp?' . self::RANGE;

        $this->assertError($this->send('GET', $uri), 401, 'refused'); // unsigned
        $this->assertError($this->read('cpp', self::RANGE, ['signed_query' => 'from=2026-12-01&to=2026-12-04']), 401, 'refused'); // changed
        $this->assertError($this->read('cpp', self::RANGE, ['path' => '/api/gateway/site/reads/results']), 401, 'refused'); // another route's path
        $this->assertError($this->read('cpp', self::RANGE, ['secret' => 'wrong-secret']), 401, 'refused');
        $this->assertError($this->read('cpp', self::RANGE, ['actor' => '43']), 403, 'actor');
        foreach (['POST', 'HEAD', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $r = $this->read('cpp', self::RANGE, ['send_method' => $method]);
            $this->assertSame(405, $r->status(), $method);
            if ($method !== 'HEAD') $this->assertError($r, 405, 'method');
        }
        $this->actors(null);
        $this->assertError($this->read('cpp', self::RANGE), 404, 'not_enabled');
        $this->actors('forbeast:4x');
        $this->assertError($this->read('cpp', self::RANGE), 503, 'unavailable');
        $this->assertSame([], $this->cppQueries, 'a refused request reads nothing');
    }

    public function test_S_388_A_3_a_body_is_413_and_a_repeated_nonce_is_401(): void
    {
        $this->assertError($this->read('cpp', self::RANGE, ['content' => 'x', 'server' => ['CONTENT_LENGTH' => '1']]), 413, 'body');
        $h = $this->signedHeaders('cpp', self::RANGE);
        $this->okData($this->send('GET', '/api/gateway/site/reads/cpp?' . self::RANGE, $h));
        $this->assertError($this->send('GET', '/api/gateway/site/reads/cpp?' . self::RANGE, $h), 401, 'refused');
    }

    #[DataProvider('sites')]
    public function test_S_388_A_4_a_page_scoped_actor_gets_only_its_pages_rows_and_totals(string $site): void
    {
        $this->onSite($site);
        $this->actors('forbeast:*');

        $this->assertError($this->read('cpp', self::RANGE), 422, 'filters');
        $this->assertSame([], $this->cppQueries, 'a "*" actor without a list reads nothing');

        $a = $this->okData($this->read('cpp', self::RANGE . '&pages=1001'));
        $this->assertSame(['Shop A'], array_column($a['rows'], 'page'));
        $this->same(['pages' => 1, 'spent' => 150.0, 'orders' => 4, 'cpp' => 37.5, 'cpi' => 50.0, 'cpm' => 10.0, 'tcpr_pct' => 25.0,
            'main_items' => [self::line('2026-12-02', 'Lamp', '350'), self::line('2026-12-01', 'Tripod', '499')]], $a['total']);
        // Performance by Date has Shop A's numbers only (Dec 2 would be 250 with Shop B).
        $this->same([100.0, 50.0], array_column($a['by_date'], 'spent'));
        $this->assertStringNotContainsString('Shop B', $this->read('cpp', self::RANGE . '&pages=1001')->getContent());

        $this->assertSame(['Shop B'], array_column($this->okData($this->read('cpp', self::RANGE . '&pages=1002'))['rows'], 'page'));
        $this->assertSame(['Shop A', 'Shop B'], array_column($this->okData($this->read('cpp', self::RANGE . '&pages=1001%2C1002'))['rows'], 'page'));
        // An id this site doesn't have is ignored; a list of only such ids is an empty table, never the whole site.
        $this->assertSame(['Shop A'], array_column($this->okData($this->read('cpp', self::RANGE . '&pages=1001%2C999999'))['rows'], 'page'));
        $none = $this->okData($this->read('cpp', self::RANGE . '&pages=999999'));
        $this->assertSame([[], [], 0], [$none['rows'], $none['by_date'], $none['total']['pages']]);
    }

    public function test_S_388_A_4_an_exact_pair_may_send_a_list_or_not(): void
    {
        $this->assertSame(['Shop A', 'Shop B'], array_column($this->okData($this->read('cpp', self::RANGE))['rows'], 'page'));
        $this->assertSame(['Shop B'], array_column($this->okData($this->read('cpp', self::RANGE . '&pages=1002'))['rows'], 'page'));
    }

    public function test_S_388_A_4_a_page_name_matches_as_the_cpp_page_matches_it_spaces_and_case_aside(): void
    {
        $this->spend('shop  a', '2026-12-04', 10, 1, 100);
        $this->actors('forbeast:*');

        // "shop  a" is Shop A on the CPP page (its key drops whitespace and case), so it is in Shop A's scope.
        $this->assertSame(['Shop A', 'shop  a'], array_column($this->okData($this->read('cpp', self::RANGE . '&pages=1001'))['rows'], 'page'));
    }

    /** Inserts $n rows into $table, 500 at a time; $row($i) is the i-th row. */
    private function many(string $table, int $n, \Closure $row): void
    {
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $rows[] = $row($i);
            if (count($rows) === 500) {
                DB::table($table)->insert($rows);
                $rows = [];
            }
        }
        if ($rows) DB::table($table)->insert($rows);
    }

    public function test_S_388_A_6_the_live_volume_of_one_day_is_read_counted_not_row_by_row(): void
    {
        // 60,001 orders and 20,001 ad rows of one page on one day (more than a day of the live site) fold into one group
        // each: the read answers, with every row counted.
        $this->many('macro_output', 60001, fn ($i) => ['PAGE' => 'Shop Z', 'ts_date' => '2026-12-03', 'TIMESTAMP' => '10:00 03-12-2026',
            'STATUS' => $i % 4 === 0 ? 'CANNOT PROCEED' : 'PROCEED', 'ITEM_NAME' => 'Tripod', 'COD' => '499']);
        $this->many('ads_manager_reports', 20001, fn ($i) => ['day' => '2026-12-03', 'page_name' => 'Shop Z', 'ad_id' => 'x' . $i,
            'amount_spent_php' => 1, 'messaging_conversations_started' => 1, 'impressions' => 1000]);

        $data = $this->okData($this->read('cpp', self::RANGE));

        $z = collect($data['rows'])->firstWhere('page', 'Shop Z');
        $this->assertSame([20001.0, 60001], [(float) $z['spent'], $z['orders']]);
        $this->assertEqualsWithDelta(15001 / 60001 * 100, $z['tcpr_pct'], 1e-9);
    }

    public function test_S_388_A_6_more_ad_rows_than_the_cap_is_too_large_before_any_order_is_read(): void
    {
        $this->many('ads_manager_reports', CppRead::MAX_AD_ROWS + 1, fn ($i) => ['day' => '2026-12-0' . (1 + $i % 5),
            'page_name' => 'Shop A', 'ad_id' => 'x' . $i, 'amount_spent_php' => 1]);
        $orders = 0;
        DB::listen(function ($q) use (&$orders) { if (str_contains($q->sql, 'macro_output')) $orders++; });

        $this->assertError($this->read('cpp', self::RANGE), 503, 'too_large');
        $this->assertSame(0, $orders);
    }

    public function test_S_388_A_6_more_order_groups_than_the_cap_is_too_large_never_partial(): void
    {
        // A group is one (day, page, item, price, status): half the rows differ by item, half by status.
        $this->many('macro_output', CppRead::MAX_ORDER_GROUPS + 1, fn ($i) => ['PAGE' => 'Shop A', 'ts_date' => '2026-12-03',
            'TIMESTAMP' => '10:00 03-12-2026', 'STATUS' => $i % 2 ? 'S' . $i : 'PROCEED', 'ITEM_NAME' => $i % 2 ? 'Tripod' : 'Item ' . $i, 'COD' => '499']);

        $this->assertError($this->read('cpp', self::RANGE), 503, 'too_large');
        // The cap is on what the range reads: a range without them still answers.
        $this->okData($this->read('cpp', 'from=2026-12-01&to=2026-12-02'));
    }
    public function test_S_388_A_1_names_spelled_two_ways_are_two_items_as_on_the_page(): void
    {
        // MySQL's collation would group these; the read groups by the bytes, so the cell is the page's: two items, and the
        // (item, price) pair of "Lamp" and "Lamp " is one pair (the page trims the name for the pair).
        foreach (['Lamp', 'lamp', 'Lamp ', 'Lamp'] as $name) {
            DB::table('macro_output')->insert(['PAGE' => 'Shop Z', 'ts_date' => '2026-12-03', 'TIMESTAMP' => '10:00 03-12-2026',
                'STATUS' => 'PROCEED', 'ITEM_NAME' => $name, 'COD' => '₱350']);
        }
        $this->spend('Shop Z', '2026-12-03', 100);

        $matrix = \App\Services\SiteRead\CppRead::matrix('2026-12-03', '2026-12-03', fn ($q, $cap) => $q->get()->all());

        $cell = $matrix['Shop Z']['2026-12-03'];
        $this->assertSame(['Lamp', 'lamp', 'Lamp '], $cell['item_names']);
        $this->assertSame([['i' => 'Lamp', 'c' => '350', 'n' => 3], ['i' => 'lamp', 'c' => '350', 'n' => 1]], $cell['item_pairs']);
        $this->assertSame(4, $cell['orders']);
    }

    public function test_S_388_A_6_more_pages_than_the_cap_is_too_large(): void
    {
        $rows = [];
        for ($i = 0; $i < CppRead::MAX_PAGES; $i++) $rows[] = ['day' => '2026-12-04', 'page_name' => 'P' . $i, 'amount_spent_php' => 1];
        foreach (array_chunk($rows, 250) as $chunk) DB::table('ads_manager_reports')->insert($chunk);

        // 2 + 500 pages.
        $this->assertError($this->read('cpp', self::RANGE), 503, 'too_large');
        $this->okData($this->read('cpp', 'from=2026-12-01&to=2026-12-02'));
    }

    public function test_S_388_A_6_an_answer_over_1_mib_is_too_large(): void
    {
        for ($i = 0; $i < 120; $i++) {
            $this->spend('Long ' . $i, '2026-12-04', 5);
            $this->sale('Long ' . $i, '2026-12-04', 'PROCEED', str_repeat(chr(65 + $i % 26), 4990) . $i);
        }

        $r = $this->read('cpp', self::RANGE);
        $this->assertError($r, 503, 'too_large');
        $this->assertLessThan(100, strlen($r->getContent()));
    }

    public function test_S_388_the_read_writes_nothing(): void
    {
        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|create|alter|drop)/i', $q->sql) && !str_contains($q->sql, '"cache')) $writes[] = $q->sql;
        });

        $this->okData($this->read('cpp', self::RANGE));
        $this->assertSame([], $writes);
        $this->assertSame([], array_values(array_filter($this->writtenKeys(), fn ($k) => !str_contains($k, 'site-read:nonce:'))), 'only the nonce is written');
    }
}
