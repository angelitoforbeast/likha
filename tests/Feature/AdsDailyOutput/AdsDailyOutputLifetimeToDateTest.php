<?php

namespace Tests\Feature\AdsDailyOutput;

use Illuminate\Support\Facades\DB;

/**
 * Spec 356: on /ads_manager/daily-output?day=D the Lifetime line of every ad set row counts the ad set's whole life up
 * to the latest day that has data (never past today), whatever D is picked. The Araw line stays the list's own day (D,
 * or D-1 for Turned off), and the header says "Lifetime (hanggang <latest day>)". "Now" is 2026-11-12 19:00 Manila.
 */
class AdsDailyOutputLifetimeToDateTest extends AdsDailyOutputTestCase
{
    private const PAGE = 'Sample Rice Store';

    private const CAMP = ['c-rice', 'Sample Rice Store | RICE COOKER | FB'];

    private const NSET = ['s-new', 'Sample new set'];

    private const KEYS = ['spend', 'messages', 'orders', 'purchases'];

    private function row($response, string $kind, string $campaign, int $i = 0): array
    {
        return $response->viewData('lists')[$kind][self::PAGE][$campaign]['rows'][$i];
    }

    private function nums(array $g): array
    {
        return array_intersect_key($g, array_flip(self::KEYS));
    }

    /** The "(hanggang ...)" of every list's header. */
    private function labels(string $html): array
    {
        preg_match_all('#data-group="day-life"[^>]*>.*?Lifetime\s*<span[^>]*>\((hanggang [^)]*)\)</span>#s', $html, $m);

        return $m[1];
    }

    /** The Araw and Lifetime values of one result column in one row's HTML (spec 351 / amendment 352-1 markup). */
    private function cells(string $html, string $kind, string $setId): array
    {
        $section = substr($html, strpos($html, 'data-list="'.$kind.'"'));
        $end = strpos($section, '</section>');
        $section = substr($section, 0, $end === false ? null : $end);
        $this->assertSame(1, preg_match('#<tr\b(?:(?!</tr>).)*data-ad-set-id="'.preg_quote($setId, '#').'"(?:(?!</tr>).)*</tr>#s', $section, $m), "row {$setId}");
        $out = [];
        foreach (['spend', 'messages', 'orders', 'purchases', 'cpp-orders', 'cpp-meta', 'cpm'] as $col) {
            preg_match('#data-col="day-'.$col.'"[^>]*>(.*?)</div>\s*<div[^>]*data-col="life-'.$col.'"[^>]*>(.*?)</div>#s', $m[0], $c);
            $out['day'][] = trim(html_entity_decode(strip_tags($c[1] ?? '?')));
            $out['life'][] = trim(html_entity_decode(strip_tags($c[2] ?? '?')));
        }

        return $out;
    }

    /**
     * The Dec 2-like case on made-up data: an ad set created on 11-09 (D) that kept running to 11-11 (D+2). Nothing at
     * all has a row on 11-12 (today) yet.
     */
    private function seedNewRunning(): void
    {
        $this->catalog('n1', '2026-11-09', self::PAGE, self::CAMP, self::NSET);
        $this->report('2026-11-09', self::PAGE, self::CAMP, self::NSET, 'n1', 774.77, 1000, null, 30, 2);
        $this->report('2026-11-10', self::PAGE, self::CAMP, self::NSET, 'n1', 800.00, 1000, null, 35, 3);
        $this->report('2026-11-11', self::PAGE, self::CAMP, self::NSET, 'n1', 650.23, 1000, null, 25, 1);
        $this->orders('2026-11-09', 'n1', 3);
        $this->orders('2026-11-10', 'n1', 4);
        $this->orders('2026-11-11', 'n1', 2);
    }

    public function test_S_356_1_1_a_new_ad_set_that_kept_running_counts_d_to_d_plus_2_and_the_label_says_d_plus_2(): void
    {
        $this->seedNewRunning();

        $response = $this->open('?day=2026-11-09');
        $r = $this->row($response, 'new', self::CAMP[1]);

        // Araw: 11-09 only, as before.
        $this->assertSame('2026-11-09', $r['day']['on']);
        $this->assertSame(['spend' => 774.77, 'messages' => 30, 'orders' => 3, 'purchases' => 2], $this->nums($r['day']));
        // Lifetime: 11-09 + 11-10 + 11-11 (was 774.77 / 30 / 3 / 2, the same as the day).
        $this->assertSame(['spend' => 2225.0, 'messages' => 90, 'orders' => 9, 'purchases' => 6], $this->nums($r['life']));
        $this->assertEqualsWithDelta(2225 / 9, $r['life']['cpp_orders'], 0.0001);
        $this->assertEqualsWithDelta(2225 / 6, $r['life']['cpp_meta'], 0.0001);
        $this->assertEqualsWithDelta(2225 / 90, $r['life']['cpm'], 0.0001);
        $this->assertSame('2026-11-09', $r['life']['first_day']);

        $html = $response->getContent();
        $cells = $this->cells($html, 'new', 's-new');
        $this->assertSame(['₱774.77', '30', '3', '2', '₱258.26', '₱387.39', '₱25.83'], $cells['day']);
        $this->assertSame(['₱2,225.00', '90', '9', '6', '₱247.22', '₱370.83', '₱24.72'], $cells['life']);
        // The latest day with data is 11-11 (nothing on 11-12 yet), in every list's header.
        $this->assertSame(array_fill(0, count($this->labels($html)), 'hanggang Nov 11'), $this->labels($html));
        $this->assertNotEmpty($this->labels($html));
        $this->assertStringContainsString('every day of the ad set up to Nov 11', $html);

        // Today's sync arrives: Lifetime and the label move to today.
        $this->report('2026-11-12', self::PAGE, self::CAMP, self::NSET, 'n1', 100.00, 1000, null, 10, 0);
        $this->orders('2026-11-12', 'n1', 1);
        $again = $this->open('?day=2026-11-09');
        $r = $this->row($again, 'new', self::CAMP[1]);
        $this->assertSame(['spend' => 774.77, 'messages' => 30, 'orders' => 3, 'purchases' => 2], $this->nums($r['day']));
        $this->assertSame(['spend' => 2325.0, 'messages' => 100, 'orders' => 10, 'purchases' => 6], $this->nums($r['life']));
        $this->assertContains('hanggang Nov 12', $this->labels($again->getContent()));
    }

    public function test_S_356_1_2_an_ad_set_with_data_only_on_d_shows_the_same_lifetime_as_its_day(): void
    {
        $this->catalog('o1', '2026-11-09', self::PAGE, self::CAMP, self::NSET);
        $this->report('2026-11-09', self::PAGE, self::CAMP, self::NSET, 'o1', 774.77, 1000, null, 30, 2);
        $this->orders('2026-11-09', 'o1', 3);

        $response = $this->open('?day=2026-11-09');
        $r = $this->row($response, 'new', self::CAMP[1]);

        $this->assertSame(['spend' => 774.77, 'messages' => 30, 'orders' => 3, 'purchases' => 2], $this->nums($r['day']));
        $this->assertSame($this->nums($r['day']), $this->nums($r['life']));
        $this->assertSame([$r['day']['cpp_orders'], $r['day']['cpp_meta'], $r['day']['cpm']], [$r['life']['cpp_orders'], $r['life']['cpp_meta'], $r['life']['cpm']]);
        // The latest day with data is D itself.
        $this->assertContains('hanggang Nov 9', $this->labels($response->getContent()));
        $this->assertNotContains('hanggang Nov 12', $this->labels($response->getContent()));
    }

    public function test_S_356_1_3_viewing_today_shows_lifetime_up_to_today_and_a_row_dated_after_today_is_not_counted(): void
    {
        $this->seedNewRunning();
        // A second ad set, created today.
        $set = ['s-today', 'Sample today set'];
        $this->catalog('t1', self::D, self::PAGE, self::CAMP, $set);
        $this->report(self::D, self::PAGE, self::CAMP, $set, 't1', 120.00, 500, null, 12, 1);
        $this->orders(self::D, 't1', 2);
        // The older set keeps running today: its Lifetime is 11-09..11-12.
        $this->report(self::D, self::PAGE, self::CAMP, self::NSET, 'n1', 100.00, 1000, null, 10, 0);
        // A row dated after today (bad data) is never counted.
        $this->report('2026-11-13', self::PAGE, self::CAMP, $set, 't1', 9999.00, 500, null, 999, 99);
        $this->orders('2026-11-13', 't1', 50);

        $response = $this->open();
        $html = $response->getContent();

        $this->assertNotEmpty($this->labels($html));
        $this->assertSame(array_fill(0, count($this->labels($html)), 'hanggang Nov 12'), $this->labels($html));
        $today = $response->viewData('lists')['new'][self::PAGE][self::CAMP[1]]['rows'];
        $this->assertSame(['Sample today set'], array_column($today, 'ad_set'));
        $this->assertSame(['spend' => 120.0, 'messages' => 12, 'orders' => 2, 'purchases' => 1], $this->nums($today[0]['day']));
        $this->assertSame(['spend' => 120.0, 'messages' => 12, 'orders' => 2, 'purchases' => 1], $this->nums($today[0]['life']));

        // The 11-09 page of the older set: Lifetime to today (11-12), not 11-13.
        $older = $this->row($this->open('?day=2026-11-09'), 'new', self::CAMP[1]);
        $this->assertSame(['spend' => 2325.0, 'messages' => 100, 'orders' => 9, 'purchases' => 6], $this->nums($older['life']));
    }

    public function test_S_356_2_a_turned_off_ad_set_counts_its_whole_life_to_the_latest_day_and_its_araw_stays_d_minus_1(): void
    {
        $off = ['s-off', 'Sample off set'];
        $this->catalog('f1', '2026-11-05', self::PAGE, self::CAMP, $off);
        foreach (['2026-11-05' => 100, '2026-11-06' => 200, '2026-11-07' => 300] as $day => $spend) {
            $this->report($day, self::PAGE, self::CAMP, $off, 'f1', $spend, 500, null, $spend / 10, 1);
            $this->orders($day, 'f1', 1);
        }
        $this->report('2026-11-08', self::PAGE, self::CAMP, $off, 'f1', 0, 500, null, 0, 0);   // off on 11-08
        $this->orders('2026-11-10', 'f1', 1);   // a late order for the ad, two days after it stopped
        // Another listed ad set (New on 11-08) runs to 11-12, so the latest day with data is today.
        $run = ['s-run', 'Sample running set'];
        $this->catalog('r1', '2026-11-08', self::PAGE, self::CAMP, $run);
        $this->report('2026-11-08', self::PAGE, self::CAMP, $run, 'r1', 10.00, 1000, null, 1, 0);
        $this->report(self::D, self::PAGE, self::CAMP, $run, 'r1', 10.00, 1000, null, 1, 0);

        $response = $this->open('?day=2026-11-08');
        $r = $this->row($response, 'off', self::CAMP[1]);

        $this->assertSame('Sample off set', $r['ad_set']);
        // Araw = D-1 (11-07), as before.
        $this->assertSame('2026-11-07', $r['day']['on']);
        $this->assertSame(['spend' => 300.0, 'messages' => 30, 'orders' => 1, 'purchases' => 1], $this->nums($r['day']));
        // Lifetime: its whole life (11-05..11-07) and the late order of 11-10, to the latest day (11-12).
        $this->assertSame(['spend' => 600.0, 'messages' => 60, 'orders' => 4, 'purchases' => 3], $this->nums($r['life']));
        $this->assertSame(150.0, $r['life']['cpp_orders']);
        $this->assertSame(200.0, $r['life']['cpp_meta']);
        $this->assertSame(10.0, $r['life']['cpm']);
        $this->assertContains('hanggang Nov 12', $this->labels($response->getContent()));
        // Its Araw header still says D-1.
        $this->assertMatchesRegularExpression('#data-list="off".*?data-group="day-life"[^>]*>\s*Araw\s*<span[^>]*>\(Nov 7\)</span>#s', $response->getContent());
    }

    public function test_S_356_3_ratios_come_from_the_lifetime_sums_never_averaged_and_a_zero_divisor_shows_a_dash(): void
    {
        $set = ['s-ratio', 'Sample ratio set'];
        $this->catalog('q1', '2026-11-09', self::PAGE, self::CAMP, $set);
        // 11-09: 100 / 1 order (CPP 100); 11-10: 900 / 2 orders (CPP 450). Average of the days = 275; sums = 333.33.
        $this->report('2026-11-09', self::PAGE, self::CAMP, $set, 'q1', 100, 500, null, 0, 0);
        $this->report('2026-11-10', self::PAGE, self::CAMP, $set, 'q1', 900, 500, null, 30, 0);
        $this->orders('2026-11-09', 'q1', 1);
        $this->orders('2026-11-10', 'q1', 2);

        $response = $this->open('?day=2026-11-09');
        $r = $this->row($response, 'new', self::CAMP[1]);

        $this->assertSame(['spend' => 1000.0, 'messages' => 30, 'orders' => 3, 'purchases' => 0], $this->nums($r['life']));
        $this->assertEqualsWithDelta(1000 / 3, $r['life']['cpp_orders'], 0.0001);
        $this->assertNull($r['life']['cpp_meta']);                 // 0 purchases over the whole life
        $this->assertEqualsWithDelta(1000 / 30, $r['life']['cpm'], 0.0001);
        $this->assertNull($r['day']['cpm']);                       // 0 messages on the day, 30 over the life

        $cells = $this->cells($response->getContent(), 'new', 's-ratio');
        $this->assertSame(['₱100.00', '0', '1', '0', '₱100.00', '—', '—'], $cells['day']);
        $this->assertSame(['₱1,000.00', '30', '3', '0', '₱333.33', '—', '₱33.33'], $cells['life']);
    }

    public function test_S_356_4_back_on_and_budget_rows_follow_the_same_rule(): void
    {
        $on = ['s-on', 'Sample back on set'];
        $up = ['s-up', 'Sample budget up set'];
        $down = ['s-down', 'Sample budget down set'];
        $this->catalog('b1', '2026-11-01', self::PAGE, self::CAMP, $on);
        $this->report('2026-11-01', self::PAGE, self::CAMP, $on, 'b1', 50, 500, null, 5, 0);
        $this->report('2026-11-08', self::PAGE, self::CAMP, $on, 'b1', 0, 500, null, 0, 0);
        $this->report('2026-11-09', self::PAGE, self::CAMP, $on, 'b1', 70, 500, null, 7, 1);   // back on 11-09
        $this->report('2026-11-11', self::PAGE, self::CAMP, $on, 'b1', 80, 500, null, 8, 1);   // after D
        $this->orders('2026-11-09', 'b1', 1);
        $this->orders('2026-11-11', 'b1', 2);

        foreach ([[$up, 'u1', 500, 800], [$down, 'w1', 800, 500]] as [$set, $id, $before, $after]) {
            $this->catalog($id, '2026-11-01', self::PAGE, self::CAMP, $set);
            $this->report('2026-11-08', self::PAGE, self::CAMP, $set, $id, 100, $before, null, 10, 1);
            $this->report('2026-11-09', self::PAGE, self::CAMP, $set, $id, 100, $after, null, 10, 1);
            $this->report('2026-11-12', self::PAGE, self::CAMP, $set, $id, 100, $after, null, 10, 1);   // after D, today
            $this->orders('2026-11-09', $id, 1);
            $this->orders('2026-11-12', $id, 1);
        }

        $response = $this->open('?day=2026-11-09');

        $b = $this->row($response, 'on', self::CAMP[1]);
        $this->assertSame(['spend' => 70.0, 'messages' => 7, 'orders' => 1, 'purchases' => 1], $this->nums($b['day']));
        $this->assertSame(['spend' => 200.0, 'messages' => 20, 'orders' => 3, 'purchases' => 2], $this->nums($b['life']));
        foreach (['budget_up' => $up, 'budget_down' => $down] as $kind => $set) {
            $r = $this->row($response, $kind, self::CAMP[1]);
            $this->assertSame($set[1], $r['ad_set']);
            $this->assertSame(['spend' => 100.0, 'messages' => 10, 'orders' => 1, 'purchases' => 1], $this->nums($r['day']), $kind);
            $this->assertSame(['spend' => 300.0, 'messages' => 30, 'orders' => 2, 'purchases' => 3], $this->nums($r['life']), $kind);
        }
        $labels = $this->labels($response->getContent());
        $this->assertCount(3, $labels); // Back on, Budget up and Budget down (New and Turned off are empty)
        $this->assertSame(array_fill(0, count($labels), 'hanggang Nov 12'), $labels);
    }

    public function test_S_356_5_later_data_changes_only_the_lifetime_line_and_its_label(): void
    {
        $this->seedNewRunning();
        $off = ['s-off', 'Sample off set'];
        $this->catalog('f1', '2026-11-01', self::PAGE, self::CAMP, $off);
        $this->report('2026-11-08', self::PAGE, self::CAMP, $off, 'f1', 300, 500, null, 30, 1);
        $this->report('2026-11-09', self::PAGE, self::CAMP, $off, 'f1', 0, 500, null, 0, 0);

        $strip = function ($lists) {
            foreach ($lists as &$pages) {
                foreach ($pages as &$campaigns) {
                    foreach ($campaigns as &$c) {
                        foreach ($c['rows'] as &$row) {
                            unset($row['life']);
                        }
                    }
                }
            }

            return $lists;
        };

        // Before the later days exist (only 11-08..11-09 so far).
        DB::table('ads_manager_reports')->where('day', '>', '2026-11-09')->delete();
        DB::table('macro_output')->where('ts_date', '>', '2026-11-09')->delete();
        $before = $this->open('?day=2026-11-09');
        $this->assertContains('hanggang Nov 9', $this->labels($before->getContent()));
        $lifeBefore = $this->row($before, 'new', self::CAMP[1])['life'];

        // The later days arrive.
        $this->report('2026-11-10', self::PAGE, self::CAMP, self::NSET, 'n1', 800.00, 1000, null, 35, 3);
        $this->report('2026-11-11', self::PAGE, self::CAMP, self::NSET, 'n1', 650.23, 1000, null, 25, 1);
        $this->orders('2026-11-10', 'n1', 4);
        $after = $this->open('?day=2026-11-09');

        // The tiles, the 14-day table, the lists and every Araw number are the same.
        $this->assertSame($before->viewData('tiles'), $after->viewData('tiles'));
        $this->assertSame($before->viewData('mini'), $after->viewData('mini'));
        $this->assertSame($strip($before->viewData('lists')), $strip($after->viewData('lists')));
        // Only the Lifetime line and its label moved.
        $lifeAfter = $this->row($after, 'new', self::CAMP[1])['life'];
        $this->assertSame(['spend' => 774.77, 'messages' => 30, 'orders' => 3, 'purchases' => 2], $this->nums($lifeBefore));
        $this->assertSame(['spend' => 2225.0, 'messages' => 90, 'orders' => 7, 'purchases' => 6], $this->nums($lifeAfter));
        $this->assertContains('hanggang Nov 11', $this->labels($after->getContent()));
        $this->assertNotContains('hanggang Nov 9', $this->labels($after->getContent()));
    }

    /** Writes the Dec 2-like page for the browser screenshot (skipped unless RENDER_356_DIR is set). */
    public function test_S_356_render_for_the_browser_check(): void
    {
        $dir = getenv('RENDER_356_DIR');
        if (! $dir || ! is_dir($dir)) {
            $this->markTestSkipped('RENDER_356_DIR is not set');
        }
        $this->seedNewRunning();
        $this->report(self::D, self::PAGE, self::CAMP, self::NSET, 'n1', 100.00, 1000, null, 10, 0);
        file_put_contents($dir.DIRECTORY_SEPARATOR.'daily-output-356.html', $this->open('?day=2026-11-09')->assertOk()->getContent());
        $this->assertTrue(true);
    }
}
