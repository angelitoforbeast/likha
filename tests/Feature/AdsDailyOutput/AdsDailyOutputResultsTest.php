<?php

namespace Tests\Feature\AdsDailyOutput;

use Illuminate\Support\Facades\DB;

/**
 * Spec 351: every ad set row of /ads_manager/daily-output opens its ads' creative preview ("Video") and shows the ad
 * set's spend, messages, orders, purchases, CPP (Orders), CPP (Meta) and CPM, for the list's own day (D, or D-1 for
 * "Turned off") and for its lifetime up to D. The ad set's ads are every ad of the ad set (ad_catalog and the day's
 * report rows), not only the ads that changed. Orders are macro_output rows by botcake_ad_id and ts_date.
 */
class AdsDailyOutputResultsTest extends AdsDailyOutputTestCase
{
    private const KETTLE = ['c-k', 'Page Kettle | KETTLE | FB'];

    private const KSET = ['s-k', 'Kettle set'];

    private const TOASTER = ['c-t', 'Page Toaster | TOASTER | FB'];

    private const TSET = ['s-t', 'Toaster set'];

    private const OTHER = ['c-o', 'Page Kettle | OTHER | FB'];

    /**
     * Kettle set: k1 back on today, k2 running both days (not listed), k3 only in ad_catalog with an older row.
     * Toaster set (started 2026-10-01): t1 turned off today, t2 still running. Page Zero: a new ad with nothing.
     * Page Blank: an ad without an ad set id, turned off.
     */
    private function seedSets(): void
    {
        $d = self::D;
        $p = self::PREV;

        // Kettle set.
        $this->catalog('k1', '2026-11-01', 'Page Kettle', self::KETTLE, self::KSET);
        $this->catalog('k2', '2026-11-01', 'Page Kettle', self::KETTLE, self::KSET);
        $this->catalog('k3', '2026-11-01', 'Page Kettle', self::KETTLE, self::KSET);
        $this->report('2026-11-01', 'Page Kettle', self::KETTLE, self::KSET, 'k1', 100, null, null, 10, 1);
        $this->report($p, 'Page Kettle', self::KETTLE, self::KSET, 'k1', 0, null, null, 0, 0);
        $this->report($d, 'Page Kettle', self::KETTLE, self::KSET, 'k1', 200, null, null, 20, 2);
        $this->report('2026-11-13', 'Page Kettle', self::KETTLE, self::KSET, 'k1', 999, null, null, 99, 9); // after D and today (spec 356: never counted)
        $this->report($p, 'Page Kettle', self::KETTLE, self::KSET, 'k2', 50, null, null, 5, 0);
        $this->report($d, 'Page Kettle', self::KETTLE, self::KSET, 'k2', 60, null, null, 6, 2);
        $this->report('2026-11-04', 'Page Kettle', self::KETTLE, self::KSET, 'k3', 0, null, null, 0, 0);
        $this->report('2026-11-05', 'Page Kettle', self::KETTLE, self::KSET, 'k3', 40, null, null, 4, 1);
        // Another ad set of the same page: its orders never count for the Kettle set.
        $this->catalog('z9', '2026-11-01', 'Page Kettle', self::OTHER, ['s-o', 'Other set']);
        $this->report($d, 'Page Kettle', self::OTHER, ['s-o', 'Other set'], 'z9', 70, null, null, 7, 1);

        // Toaster set, started before 2026-10-17.
        $this->catalog('t1', '2026-10-01', 'Page Toaster', self::TOASTER, self::TSET);
        $this->catalog('t2', '2026-10-20', 'Page Toaster', self::TOASTER, self::TSET);
        $this->report('2026-10-01', 'Page Toaster', self::TOASTER, self::TSET, 't1', 100, null, null, 0, 0);
        $this->report($p, 'Page Toaster', self::TOASTER, self::TSET, 't1', 300, null, null, 30, 0);
        $this->report($d, 'Page Toaster', self::TOASTER, self::TSET, 't1', 0, null, null, 0, 0);
        $this->report($p, 'Page Toaster', self::TOASTER, self::TSET, 't2', 100, null, null, 10, null);
        $this->report($d, 'Page Toaster', self::TOASTER, self::TSET, 't2', 50, null, null, 5, 0);

        // Page Zero: new today, no spend, no messages, no purchases, no orders.
        $this->catalog('n0', $d, 'Page Zero', ['c-z', 'Page Zero | ZERO | FB'], ['s-z', 'Zero set']);
        $this->report($d, 'Page Zero', ['c-z', 'Page Zero | ZERO | FB'], ['s-z', 'Zero set'], 'n0', 0);

        // Page Blank: no ad set id (no Video button); its own ad is its set.
        $this->report($p, 'Page Blank', ['c-b', 'Page Blank | BLANK | FB'], ['', ''], 'b0', 90, null, null, 9, 1);
        $this->report($d, 'Page Blank', ['c-b', 'Page Blank | BLANK | FB'], ['', ''], 'b0', 0);

        // Orders (all statuses count).
        $this->orders($d, 'k1', 2);
        $this->orders($d, 'k2', 1, 'RETURNED');
        $this->orders('2026-11-05', 'k3', 1, 'CANCELLED');
        $this->orders('2026-11-13', 'k1', 5);      // after D and today: never counted
        $this->orders($d, null, 3);                 // no ad id: in no row
        $this->orders($d, '', 2);                   // empty ad id: in no row
        $this->orders($d, 'z9', 4);                 // another ad set
        $this->orders($p, 't1', 4);
        $this->orders($d, 't2', 1);
        $this->orders($p, 'b0', 3);
        DB::table('macro_output')->insert(['PAGE' => 'Page Kettle', 'STATUS' => 'SHIPPED', 'ts_date' => null, 'botcake_ad_id' => 'k1']); // no date
    }

    private function row($response, string $kind, string $page, string $campaign, int $i = 0): array
    {
        return $response->viewData('lists')[$kind][$page][$campaign]['rows'][$i];
    }

    public function test_S4_an_ad_set_with_several_ads_where_only_one_changed_counts_every_ad_of_the_set(): void
    {
        $this->seedSets();

        $response = $this->open();
        $r = $this->row($response, 'on', 'Page Kettle', self::KETTLE[1]);

        // The list itself is unchanged: one changed ad, its own spend.
        $this->assertSame(['Kettle set', 1, 0.0, 200.0], [$r['ad_set'], $r['ads'], $r['prev_spend'], $r['spend']]);
        $this->assertSame('s-k', $r['ad_set_id']);
        // The day (D) and lifetime numbers are of k1, k2 and k3 (k3 is only in ad_catalog and has no row on D-1..D).
        $this->assertSame(['k1', 'k2', 'k3'], $r['set_ads']);
        $this->assertSame(self::D, $r['day']['on']);
        $this->assertSame(['spend' => 260.0, 'messages' => 26, 'orders' => 3, 'purchases' => 4], array_intersect_key($r['day'], array_flip(['spend', 'messages', 'orders', 'purchases'])));
        $this->assertEqualsWithDelta(86.6667, $r['day']['cpp_orders'], 0.001);
        $this->assertSame(65.0, $r['day']['cpp_meta']);
        $this->assertSame(10.0, $r['day']['cpm']);
        $this->assertSame(['spend' => 450.0, 'messages' => 45, 'orders' => 4, 'purchases' => 6], array_intersect_key($r['life'], array_flip(['spend', 'messages', 'orders', 'purchases'])));
        $this->assertSame(112.5, $r['life']['cpp_orders']);
        $this->assertSame(75.0, $r['life']['cpp_meta']);
        $this->assertSame(10.0, $r['life']['cpm']);
        $this->assertSame('2026-11-01', $r['life']['first_day']);
        $this->assertFalse($r['life']['since_mark']);

        // The HTML shows them in the row, after the existing spend columns.
        $html = $response->getContent();
        $tr = $this->rowHtml($html, 'on', 's-k');
        $this->assertSame(['₱260.00', '26', '3', '4', '₱86.67', '₱65.00', '₱10.00'], $this->cells($tr, 'day'));
        $this->assertSame(['₱450.00', '45', '4', '6', '₱112.50', '₱75.00', '₱10.00'], $this->cells($tr, 'life'));
    }

    public function test_S2_S3_turned_off_uses_d_minus_1_for_the_day_and_lifetime_up_to_d(): void
    {
        $this->seedSets();

        $response = $this->open();
        $r = $this->row($response, 'off', 'Page Toaster', self::TOASTER[1]);

        $this->assertSame(['Toaster set', 1, 300.0, 0.0], [$r['ad_set'], $r['ads'], $r['prev_spend'], $r['spend']]);
        $this->assertSame(self::PREV, $r['day']['on']);
        $this->assertSame(['spend' => 400.0, 'messages' => 40, 'orders' => 4, 'purchases' => 0], array_intersect_key($r['day'], array_flip(['spend', 'messages', 'orders', 'purchases'])));
        $this->assertSame(100.0, $r['day']['cpp_orders']);
        $this->assertNull($r['day']['cpp_meta']);   // 0 purchases
        $this->assertSame(10.0, $r['day']['cpm']);
        // Lifetime: every day <= D, including D itself (t2 still spent on D, and its order on D counts).
        $this->assertSame(['spend' => 550.0, 'messages' => 45, 'orders' => 5, 'purchases' => 0], array_intersect_key($r['life'], array_flip(['spend', 'messages', 'orders', 'purchases'])));
        $this->assertSame(110.0, $r['life']['cpp_orders']);
        $this->assertNull($r['life']['cpp_meta']);
        $this->assertEqualsWithDelta(12.2222, $r['life']['cpm'], 0.001);

        $tr = $this->rowHtml($response->getContent(), 'off', 's-t');
        $this->assertSame(['₱400.00', '40', '4', '0', '₱100.00', '—', '₱10.00'], $this->cells($tr, 'day'));
        $this->assertSame(['₱550.00', '45', '5', '0', '₱110.00', '—', '₱12.22'], $this->cells($tr, 'life'));
        // The day header of the Turned off list says which day it is.
        // Amendment 352-1: one "Araw / Lifetime" group.
        $this->assertMatchesRegularExpression('#data-list="off".*?data-group="day-life"[^>]*>\s*Araw\s*<span[^>]*>\(Nov 11\)</span>#s', $response->getContent());
        $this->assertMatchesRegularExpression('#data-list="on".*?data-group="day-life"[^>]*>\s*Araw\s*<span[^>]*>\(Nov 12\)</span>#s', $response->getContent());
    }

    public function test_S2_zero_orders_purchases_and_messages_show_a_dash_never_0_or_an_error(): void
    {
        $this->seedSets();

        $response = $this->open();
        $r = $this->row($response, 'new', 'Page Zero', 'Page Zero | ZERO | FB');

        foreach (['day', 'life'] as $g) {
            $this->assertSame(['spend' => 0.0, 'messages' => 0, 'orders' => 0, 'purchases' => 0], array_intersect_key($r[$g], array_flip(['spend', 'messages', 'orders', 'purchases'])));
            $this->assertNull($r[$g]['cpp_orders']);
            $this->assertNull($r[$g]['cpp_meta']);
            $this->assertNull($r[$g]['cpm']);
        }
        $tr = $this->rowHtml($response->getContent(), 'new', 's-z');
        $this->assertSame(['₱0.00', '0', '0', '0', '—', '—', '—'], $this->cells($tr, 'day'));
        $this->assertSame(['₱0.00', '0', '0', '0', '—', '—', '—'], $this->cells($tr, 'life'));

        // Messages and purchases stored as NULL are 0, and a 0 spend over real divisors is ₱0.00 (not a dash).
        DB::table('ads_manager_reports')->where('ad_id', 'n0')->update(['messaging_conversations_started' => 3, 'purchases' => 1]);
        $this->orders(self::D, 'n0', 1);
        $again = $this->row($this->open(), 'new', 'Page Zero', 'Page Zero | ZERO | FB');
        $this->assertSame([0.0, 0.0, 0.0], [$again['day']['cpp_orders'], $again['day']['cpp_meta'], $again['day']['cpm']]);
    }

    public function test_S2_orders_without_an_ad_id_of_another_ad_set_after_d_or_undated_are_not_counted(): void
    {
        $this->seedSets();

        $response = $this->open();
        $kettle = $this->row($response, 'on', 'Page Kettle', self::KETTLE[1]);
        $this->assertSame(3, $kettle['day']['orders']);   // 2 (k1) + 1 (k2), not the 3 + 2 without an ad id, 4 of z9, 5 after today
        $this->assertSame(4, $kettle['life']['orders']);  // + k3's on 11-05, not the undated one

        // The other ad set has its own orders (it isn't listed today, so open the day it is new).
        DB::table('ad_catalog')->where('ad_id', 'z9')->update(['first_started' => self::D]);
        $other = $this->row($this->open(), 'new', 'Page Kettle', self::OTHER[1]);
        $this->assertSame([4, 4], [$other['day']['orders'], $other['life']['orders']]);
    }

    public function test_S5_the_note_and_the_since_oct_17_mark_on_ad_sets_that_started_before(): void
    {
        $this->seedSets();

        $response = $this->open();
        $toaster = $this->row($response, 'off', 'Page Toaster', self::TOASTER[1]);
        $this->assertSame('2026-10-01', $toaster['life']['first_day']);
        $this->assertTrue($toaster['life']['since_mark']);
        $this->assertFalse($this->row($response, 'on', 'Page Kettle', self::KETTLE[1])['life']['since_mark']);

        $html = $response->getContent();
        $this->assertSame(1, substr_count($this->rowHtml($html, 'off', 's-t'), 'data-test="since-oct17"'));
        $this->assertSame(0, substr_count($this->rowHtml($html, 'on', 's-k'), 'data-test="since-oct17"'));
        $this->assertMatchesRegularExpression('#data-col="life-orders"[^>]*>\s*5\s*<span[^>]*data-test="since-oct17"[^>]*>since Oct 17</span>#', $this->rowHtml($html, 'off', 's-t'));

        $response->assertSee('data-test="orders-note"', false);
        $response->assertSeeInOrder([
            'data-test="orders-note"',
            'Orders are counted by the ad id on the order, which has been recorded since 2026-10-17.',
            'For ads that ran before that, lifetime orders are low and lifetime CPP (Orders) is high.',
            'Orders without an ad id are not in any row.',
        ]);

        // An ad set whose earliest report row is before Oct 17 has the mark even when ad_catalog says later.
        DB::table('ad_catalog')->whereIn('ad_id', ['k1', 'k2', 'k3'])->update(['first_started' => '2026-11-01']);
        $this->report('2026-10-16', 'Page Kettle', self::KETTLE, self::KSET, 'k2', 5);
        $this->assertTrue($this->row($this->open(), 'on', 'Page Kettle', self::KETTLE[1])['life']['since_mark']);
    }

    public function test_S1_every_ad_set_row_has_a_video_button_except_a_row_without_an_ad_set_id(): void
    {
        $this->seedSets();

        $response = $this->open();
        $html = $response->getContent();

        foreach ([['on', 's-k', 'Kettle set', 'Page Kettle'], ['off', 's-t', 'Toaster set', 'Page Toaster'], ['new', 's-z', 'Zero set', 'Page Zero']] as [$kind, $id, $name, $page]) {
            $tr = $this->rowHtml($html, $kind, $id);
            $this->assertSame(1, substr_count($tr, 'data-test="video"'), "{$kind} {$id}");
            $this->assertStringContainsString('data-ad-set-id="'.$id.'"', $tr);
            $this->assertStringContainsString('data-ad-set-name="'.$name.'"', $tr);
            $this->assertStringContainsString('data-page="'.$page.'"', $tr);
            $this->assertStringContainsString("@click=\"openCreativePreview('adset', \$el.dataset.adSetId, \$el.dataset.adSetName, \$el.dataset.page)\"", $tr);
        }

        // Page Blank's ad has no ad set id: no button, but its own ad's numbers.
        $blank = $this->row($response, 'off', 'Page Blank', 'Page Blank | BLANK | FB');
        $this->assertSame('', $blank['ad_set_id']);
        $this->assertSame(['b0'], $blank['set_ads']);
        $this->assertSame([90.0, 9, 3, 1], [$blank['day']['spend'], $blank['day']['messages'], $blank['day']['orders'], $blank['day']['purchases']]);
        $tr = $this->rowHtml($html, 'off', '');
        $this->assertStringContainsString('Page Blank', $tr);
        $this->assertStringNotContainsString('data-test="video"', $tr);

        // The page carries the shared modal and its script, inside the Alpine scope of the lists.
        $this->assertSame(1, substr_count($html, '<template x-if="creativeModal.open">'));
        $this->assertSame(1, substr_count($html, 'async openCreativePreview(level, id, entityName, pageName){'));
        $this->assertSame(1, substr_count($html, 'fbEmbedSrc(adLink) {'));
        $this->assertStringContainsString("const url = '/ads_manager/creative-preview?level=' + encodeURIComponent(level) + '&id=' + encodeURIComponent(id);", $html);
        $this->assertStringContainsString('Open on Facebook', $html);
        $this->assertStringContainsString('No ad link saved yet.', $html);
        $this->assertStringContainsString("x-text=\"'⚠ ' + creativeModal.error\"", $html);
        $this->assertStringContainsString('creativeModal.data.creatives.length + \' different creatives\'', $html);
        $this->assertStringContainsString('.creative-modal-grid{', $html);
        $this->assertMatchesRegularExpression('#x-data="adsDailyOutputVideo\(\)".*data-list="new".*<template x-if="creativeModal.open">.*</template>\s*</div>#s', $html);
        // Its modal is the same markup and its helpers the same code as /owner/private's.
        $flat = preg_replace('/\s+/u', ' ', $html);
        $before = json_decode((string) file_get_contents(__DIR__.'/../OwnerPrivate/fixtures/creative-modal-before-351.json'), true);
        foreach (['markup', 'state', 'helpers'] as $part) {
            $this->assertStringContainsString($before[$part], $flat, $part);
        }
    }

    public function test_S1_stored_names_are_escaped(): void
    {
        $evil = '<b onclick="x()">Set\'s "best"</b>';
        $this->catalog('e1', self::D, 'Page <i>', ['c-e', 'Page <i> | EVIL | FB'], ['s-"e', $evil]);
        $this->report(self::D, 'Page <i>', ['c-e', 'Page <i> | EVIL | FB'], ['s-"e', $evil], 'e1', 10);

        $html = $this->open()->getContent();

        $this->assertStringNotContainsString('<b onclick', $html);
        $this->assertStringContainsString('data-ad-set-name="&lt;b onclick=&quot;x()&quot;&gt;Set&#039;s &quot;best&quot;&lt;/b&gt;"', $html);
        $this->assertStringContainsString('data-ad-set-id="s-&quot;e"', $html);
        $this->assertStringContainsString('data-page="Page &lt;i&gt;"', $html);
    }

    public function test_S2_S3_headers_group_the_day_and_lifetime_columns(): void
    {
        $this->seedSets();

        $html = $this->open()->getContent();
        $section = substr($html, strpos($html, 'data-list="on"'), strpos($html, 'data-list="budget_up"') - strpos($html, 'data-list="on"'));

        // Amendment 352-1: one group of 7, labelled once: "Araw (D) / Lifetime (hanggang D)"; each cell has both values.
        $this->assertMatchesRegularExpression('#<th[^>]*colspan="7"[^>]*data-group="day-life"[^>]*>\s*Araw\s*<span[^>]*>\(Nov 12\)</span>\s*/\s*<span[^>]*>Lifetime\s*<span[^>]*>\(hanggang Nov 12\)</span>#', $section);
        $this->assertSame(1, substr_count($section, 'colspan="7"'));
        $labels = ['Spend', 'Messages', 'Orders', 'Purchases (Meta)', 'CPP (Orders)', 'CPP (Meta)', 'CPM'];
        preg_match_all('#<th[^>]*data-sub="day-life"[^>]*>(.*?)</th>#s', $section, $m);
        $this->assertSame($labels, array_map(fn ($s) => trim(strip_tags($s)), $m[1]));
        $this->assertSame(1, substr_count($section, 'title="Cost per message = spend ÷ messaging conversations started"'));
        // The existing columns are still there, in their order, before the group.
        $this->assertMatchesRegularExpression('#>Ad set</th>.*>Ads</th>.*>Spend kahapon</th>.*>Spend ngayon</th>.*data-group="day-life"#s', $section);
        $this->assertStringNotContainsString('Likha', strip_tags($section));
        $this->assertStringNotContainsString('Incepxion', strip_tags($section));
    }

    /** Spec 356 changed this case: the lifetime of a past day's page runs to the latest day with data, not to that day. */
    public function test_S3_the_same_page_for_a_day_in_the_past_counts_the_lifetime_to_the_latest_day(): void
    {
        $this->seedSets();

        // 2026-11-05: k3 is back on (0 on 11-04, first seen 11-01).
        $response = $this->open('?day=2026-11-05');
        $r = $this->row($response, 'on', 'Page Kettle', self::KETTLE[1]);

        $this->assertSame(['k3'], $r['ad_ids']);
        $this->assertSame(['k1', 'k2', 'k3'], $r['set_ads']);
        $this->assertSame('2026-11-05', $r['day']['on']);
        $this->assertSame([40.0, 4, 1, 1], [$r['day']['spend'], $r['day']['messages'], $r['day']['orders'], $r['day']['purchases']]);
        // Lifetime to the latest day with data (today, 11-12): the same as on today's page; nothing of 11-13 (after today).
        $this->assertSame([450.0, 45, 4, 6], [$r['life']['spend'], $r['life']['messages'], $r['life']['orders'], $r['life']['purchases']]);
        $this->assertSame('(hanggang Nov 12)', preg_match('#\(hanggang Nov 12\)#', $response->getContent(), $m) ? $m[0] : null);
        $this->assertDoesNotMatchRegularExpression('#\(hanggang Nov 5\)#', $response->getContent());
    }

    public function test_S7_the_existing_lists_and_tiles_are_the_same_with_the_new_columns(): void
    {
        $this->seedSets();

        $response = $this->open();

        $this->assertSame([
            'new' => 1, 'off' => 2, 'off_campaigns' => 2, 'on' => 2, 'budget_up' => 0, 'budget_down' => 0,
            'running_ads' => 4, 'running_pages' => 2,
        ], $response->viewData('tiles'));
        foreach ($response->viewData('lists') as $pages) {
            foreach ($pages as $campaigns) {
                foreach ($campaigns as $c) {
                    $this->assertSame(['item', 'item_from', 'item_day', 'item_target', 'promo', 'picture', 'rows'], array_keys($c));
                    foreach ($c['rows'] as $row) {
                        $this->assertSame(['ad_set', 'ads', 'prev_spend', 'spend', 'prev_budget', 'budget', 'ad_set_id', 'ad_ids', 'set_ads', 'day', 'life'], array_keys($row));
                    }
                }
            }
        }
    }

    /** @return array<int, array{sql: string, bindings: array}> the request's data queries (no schema lookups) */
    private function dataQueries(string $query = ''): array
    {
        $user = $this->user('CEO');
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            if (! str_contains($q->sql, 'sqlite_master') && ! str_contains($q->sql, 'pragma')) {
                $queries[] = ['sql' => $q->sql, 'bindings' => $q->bindings];
            }
        });
        $this->actingAs($user)->get(self::URL.$query)->assertOk();

        return $queries;
    }

    private function plan(array $q): string
    {
        return collect(DB::select('EXPLAIN QUERY PLAN '.$q['sql'], $q['bindings']))->pluck('detail')->implode("\n");
    }

    public function test_S6_a_fixed_number_of_grouped_read_only_queries_bounded_by_the_ad_id_indexes(): void
    {
        $this->seedSets();
        $small = $this->dataQueries();

        // Ten times the ad sets and ads (all listed): the same queries.
        for ($i = 0; $i < 30; $i++) {
            $c = ['c-x'.$i, 'Page X'.$i.' | X | FB'];
            $s = ['s-x'.$i, 'X set '.$i];
            foreach (['a', 'b', 'c'] as $j) {
                $this->catalog("x{$i}{$j}", self::D, 'Page X'.$i, $c, $s);
                $this->report(self::D, 'Page X'.$i, $c, $s, "x{$i}{$j}", 10, null, null, 1, 1);
                $this->orders(self::D, "x{$i}{$j}", 2);
            }
        }
        $big = $this->dataQueries();
        // The page's tables only (the layout's nav query is cached after the first request); IN lists as one "(?)".
        $shape = fn (array $qs) => array_map(
            fn ($q) => preg_replace('/\(\?(, \?)*\)/', '(?)', $q['sql']),
            array_values(array_filter($qs, fn ($q) => preg_match('/"(ads_manager_reports|ad_catalog|page_item_settings|daily_page_primary_item|page_settings|macro_output)"/', $q['sql']))),
        );
        $this->assertCount(11, $shape($big)); // the 8 from before spec 351 + 3
        $this->assertSame($shape($small), $shape($big));

        // The new ones: the ad sets' ads (ad_catalog by ad_set_id), one grouped read of the reports by ad id (day and
        // lifetime together) and one of the orders by ad id. Each is a plain grouped SELECT on an index.
        $catalog = array_values(array_filter($big, fn ($q) => str_contains($q['sql'], 'from "ad_catalog" where "ad_set_id" in (')));
        $reports = array_values(array_filter($big, fn ($q) => str_contains($q['sql'], '"ads_manager_reports"') && str_contains($q['sql'], '"ad_id" in (')));
        $orders = array_values(array_filter($big, fn ($q) => str_contains($q['sql'], '"macro_output"')));
        $this->assertCount(1, $catalog);
        $this->assertCount(1, $reports);
        $this->assertCount(1, $orders);
        foreach ([$catalog[0], $reports[0], $orders[0]] as $q) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $q['sql']);
            $this->assertDoesNotMatchRegularExpression('/\b(create|insert|update|delete|drop|alter|replace|temporary)\b/i', $q['sql']);
        }
        // The ad id indexes are forced (MySQL may scan otherwise; see the result): SQLite writes it as "indexed by".
        $this->assertStringContainsString('from "ads_manager_reports" indexed by ads_report_adid_idx', $reports[0]['sql']);
        $this->assertStringContainsString('from "macro_output" indexed by macro_output_botcake_ad_id_idx', $orders[0]['sql']);
        $this->assertStringContainsString('group by "ad_id"', $reports[0]['sql']);
        $this->assertStringContainsString('group by "botcake_ad_id"', $orders[0]['sql']);
        $this->assertStringContainsString('"botcake_ad_id" in (', $orders[0]['sql']);
        // 30 x 3 new ads + the seeded set ads, each once.
        $this->assertContains('x29c', $reports[0]['bindings']);
        $this->assertSame(count(array_unique(array_filter($reports[0]['bindings'], fn ($b) => ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $b)))),
            count(array_filter($reports[0]['bindings'], fn ($b) => ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $b))));

        $this->assertMatchesRegularExpression('/SEARCH ad_catalog USING INDEX ad_catalog_ad_set_id_index \(ad_set_id=\?\)/', $this->plan($catalog[0]));
        $this->assertMatchesRegularExpression('/SEARCH ads_manager_reports USING INDEX ads_report_adid_idx \(ad_id=\?\)/', $this->plan($reports[0]));
        $this->assertMatchesRegularExpression('/SEARCH macro_output USING INDEX macro_output_botcake_ad_id_idx \(botcake_ad_id=\?\)/', $this->plan($orders[0]));
        foreach (['ad_catalog', 'ads_manager_reports', 'macro_output'] as $i => $table) {
            $this->assertStringNotContainsString('SCAN '.$table, $this->plan([$catalog[0], $reports[0], $orders[0]][$i]));
        }
        fwrite(STDERR, "\n[351 S6] EXPLAIN QUERY PLAN (sqlite):\n".$this->plan($reports[0])."\n".$this->plan($orders[0])."\n");

        // The numbers of the new rows are right too.
        $x = $this->row($this->open(), 'new', 'Page X7', 'Page X7 | X | FB');
        $this->assertSame([30.0, 3, 6, 3], [$x['day']['spend'], $x['day']['messages'], $x['day']['orders'], $x['day']['purchases']]);
    }

    public function test_S6_an_empty_day_reads_nothing_more(): void
    {
        $this->seedSets();

        $queries = $this->dataQueries('?day=2026-09-01');

        $this->assertSame([], array_values(array_filter($queries, fn ($q) => str_contains($q['sql'], '"macro_output"')
            || str_contains($q['sql'], 'where "ad_set_id" in (')
            || (str_contains($q['sql'], '"ads_manager_reports"') && str_contains($q['sql'], '"ad_id" in (')))));
    }

    /** The <tr> of the row of ad set $adSetId in list $kind ('' = the row without an ad set id). */
    private function rowHtml(string $html, string $kind, string $adSetId): string
    {
        $a = strpos($html, 'data-list="'.$kind.'"');
        $b = strpos($html, '</section>', $a);
        $section = substr($html, $a, $b - $a);
        preg_match_all('#<tr\b[^>]*data-ad-set-row="([^"]*)"[^>]*>.*?</tr>#s', $section, $m, PREG_SET_ORDER);
        foreach ($m as $tr) {
            if (html_entity_decode($tr[1], ENT_QUOTES) === $adSetId) {
                return $tr[0];
            }
        }
        $this->fail("no row for ad set '{$adSetId}' in {$kind}");
    }

    /** The seven cells of a group ('day' or 'life') of a row, as shown. */
    private function cells(string $tr, string $group): array
    {
        $out = [];
        foreach (['spend', 'messages', 'orders', 'purchases', 'cpp-orders', 'cpp-meta', 'cpm'] as $col) {
            // Amendment 352-1: the Araw value is the cell's first line, the Lifetime value the second line of the same cell.
            $this->assertSame(1, preg_match('#<td[^>]*data-res="'.$col.'"[^>]*>\s*<div[^>]*data-col="day-'.$col.'"[^>]*>(.*?)</div>\s*<div[^>]*data-col="life-'.$col.'"[^>]*>(.*?)</div>\s*</td>#s', $tr, $mm), "{$group}-{$col}");
            $m = [1 => $group === 'day' ? $mm[1] : $mm[2]];
            $out[] = trim(preg_replace('#<span[^>]*data-test="since-oct17"[^>]*>.*?</span>#s', '', $m[1]));
        }

        return array_map(fn ($s) => trim(strip_tags($s)), $out);
    }
}
