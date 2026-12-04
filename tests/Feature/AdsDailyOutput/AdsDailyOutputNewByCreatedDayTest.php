<?php

namespace Tests\Feature\AdsDailyOutput;

use Illuminate\Support\Facades\DB;

/**
 * Spec 352 S-352.3: on day D, "New" lists every ad created in Ads Manager on D (ad_catalog.ad_created_day, Manila),
 * whether or not it has spent. An ad without a creation day falls back to the old rule (first_started = D). The 14-day
 * table counts New the same way, and an ad is New on one day only. Made-up pages, campaigns and ads.
 */
class AdsDailyOutputNewByCreatedDayTest extends AdsDailyOutputTestCase
{
    private const SOAP = ['c-soap', 'Sample Soap | SOAP BAR | FB'];

    private const LAMP = ['c-lamp', 'Sample Lamp | DESK LAMP | FB'];

    /** One ad_catalog row with its creation day (null = not backfilled) and first report day (null = no report yet). */
    private function adRow(string $adId, ?string $created, ?string $firstStarted, string $page = 'Page Soap', array $campaign = self::SOAP, array $adSet = ['s-soap', 'Soap set']): void
    {
        DB::table('ad_catalog')->insert([
            'ad_id' => $adId, 'first_started' => $firstStarted, 'ad_created_day' => $created, 'page_name' => $page,
            'campaign_id' => $campaign[0], 'campaign_name' => $campaign[1], 'ad_set_id' => $adSet[0], 'ad_set_name' => $adSet[1],
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return string[] the ad ids listed under $kind (all rows of all pages and campaigns) */
    private function listed($response, string $kind = 'new'): array
    {
        $ids = [];
        foreach ($response->viewData('lists')[$kind] as $campaigns) {
            foreach ($campaigns as $c) {
                foreach ($c['rows'] as $r) {
                    $ids = array_merge($ids, $r['ad_ids']);
                }
            }
        }
        sort($ids);

        return $ids;
    }

    /** @return array<string, int> day => New count of the 14-day table */
    private function miniNew($response): array
    {
        return array_column($response->viewData('mini'), 'new', 'day');
    }

    public function test_S_352_3_created_on_D_but_first_spend_two_days_later_is_new_on_D_not_on_the_spend_day(): void
    {
        // Created Nov 8, first report and spend on Nov 10.
        $this->adRow('k1', '2026-11-08', '2026-11-10');
        $this->report('2026-11-10', 'Page Soap', self::SOAP, ['s-soap', 'Soap set'], 'k1', 120);
        $this->report('2026-11-11', 'Page Soap', self::SOAP, ['s-soap', 'Soap set'], 'k1', 140);

        $created = $this->open('?day=2026-11-08')->assertOk();
        $this->assertSame(['k1'], $this->listed($created));
        $this->assertSame(1, $created->viewData('tiles')['new']);

        $spend = $this->open('?day=2026-11-10')->assertOk();
        $this->assertSame([], $this->listed($spend), 'not New again on its first spend day');
        $this->assertSame(0, $spend->viewData('tiles')['new']);
        $this->assertSame([], $this->listed($spend, 'on'), 'and not Back on either (first_started = D, as before)');
    }

    public function test_S_352_3_created_three_days_before_its_first_report_is_new_on_the_creation_day_only(): void
    {
        // Created Nov 9, first seen in the Ads report on Nov 12 (D).
        $this->adRow('k2', '2026-11-09', self::D);
        $this->report(self::D, 'Page Soap', self::SOAP, ['s-soap', 'Soap set'], 'k2', 90);

        $d = $this->open()->assertOk();
        $this->assertSame([], $this->listed($d));
        $mini = $this->miniNew($d);
        $this->assertSame(0, $mini[self::D]);
        $this->assertSame(1, $mini['2026-11-09']);

        $this->assertSame(['k2'], $this->listed($this->open('?day=2026-11-09')));
    }

    public function test_S_352_3_created_on_D_and_never_spent_is_listed_with_zero_spend_and_dashes(): void
    {
        $this->adRow('k3', self::D, null, 'Page Lamp', self::LAMP, ['s-lamp', 'Lamp set']);

        $response = $this->open()->assertOk();
        $this->assertSame(['k3'], $this->listed($response));
        $this->assertSame(1, $response->viewData('tiles')['new']);
        $row = $response->viewData('lists')['new']['Page Lamp'][self::LAMP[1]]['rows'][0];
        $this->assertSame(['Lamp set', 1, 0.0, 0.0], [$row['ad_set'], $row['ads'], $row['spend'], $row['prev_spend']]);
        foreach (['day', 'life'] as $group) {
            $this->assertSame([0.0, null, null, null], [$row[$group]['spend'], $row[$group]['cpp_orders'], $row[$group]['cpp_meta'], $row[$group]['cpm']], $group);
        }

        // In the page: ₱0.00 spend and "—" for the three ratios of Araw and of Lifetime.
        $html = $response->getContent();
        $tr = substr($html, strpos($html, 'data-ad-set-row="s-lamp"'));
        $tr = substr($tr, 0, strpos($tr, '</tr>'));
        $this->assertStringContainsString('data-col="spend">₱0.00<', $tr);
        foreach (['day', 'life'] as $group) {
            $this->assertStringContainsString('data-col="'.$group.'-spend">₱0.00<', $tr);
            foreach (['cpp-orders', 'cpp-meta', 'cpm'] as $col) {
                $this->assertMatchesRegularExpression('#data-col="'.$group.'-'.$col.'">\s*—\s*<#', $tr, "{$group}-{$col}");
            }
        }
        $this->assertSame(1, $this->miniNew($response)[self::D]);
    }

    public function test_S_352_3_an_ad_without_a_creation_day_falls_back_to_its_first_report_day(): void
    {
        $this->adRow('old1', null, self::D);
        $this->report(self::D, 'Page Soap', self::SOAP, ['s-soap', 'Soap set'], 'old1', 75);
        $this->adRow('old2', null, '2026-11-05');

        $d = $this->open()->assertOk();
        $this->assertSame(['old1'], $this->listed($d));
        $mini = $this->miniNew($d);
        $this->assertSame([1, 1], [$mini[self::D], $mini['2026-11-05']]);
    }

    public function test_S_352_3_the_14_day_table_counts_new_by_creation_day_with_the_fallback_and_each_ad_once(): void
    {
        $this->adRow('a1', '2026-11-12', '2026-11-12');
        $this->adRow('a2', '2026-11-12', null);           // created today, no report yet
        $this->adRow('a3', '2026-11-10', '2026-11-12');   // created Nov 10, first report today
        $this->adRow('a4', null, '2026-11-10');           // not backfilled: first report day
        $this->adRow('a5', '2026-11-07', '2026-11-08');
        $this->adRow('a6', '2026-10-20', '2026-11-11');   // created before the 14 days: in none of them
        $this->adRow('a7', '2026-11-13', null);           // created after D: not in D's table

        $response = $this->open()->assertOk();
        $mini = $this->miniNew($response);
        $this->assertSame(2, $mini['2026-11-12']);
        $this->assertSame(0, $mini['2026-11-11']);
        $this->assertSame(2, $mini['2026-11-10']);
        $this->assertSame(0, $mini['2026-11-08']);
        $this->assertSame(1, $mini['2026-11-07']);
        $this->assertSame(5, array_sum($mini), 'each ad counted on one day only');
        $this->assertSame(['a1', 'a2'], $this->listed($response));
        $this->assertSame($mini[self::D], $response->viewData('tiles')['new'], 'the tile and the table agree');
    }

    public function test_S_352_3_an_ad_never_appears_under_new_on_two_different_days(): void
    {
        $this->adRow('m1', '2026-11-03', '2026-11-05');
        $this->adRow('m2', null, '2026-11-06');
        $this->adRow('m3', '2026-11-08', null);
        $this->adRow('m4', '2026-11-09', '2026-11-09');

        $seen = [];
        for ($day = '2026-11-01'; $day <= self::D; $day = date('Y-m-d', strtotime($day.' +1 day'))) {
            foreach ($this->listed($this->open('?day='.$day)) as $ad) {
                $seen[$ad][] = $day;
            }
        }
        ksort($seen);
        $this->assertSame(['m1' => ['2026-11-03'], 'm2' => ['2026-11-06'], 'm3' => ['2026-11-08'], 'm4' => ['2026-11-09']], $seen);
    }

    public function test_S_352_3_turned_off_back_on_and_budget_are_unchanged_by_the_creation_day(): void
    {
        // Back on still means first_started < D: an old ad back on today, whatever its creation day.
        $this->adRow('b1', '2026-10-01', '2026-10-02');
        $this->report(self::PREV, 'Page Soap', self::SOAP, ['s-soap', 'Soap set'], 'b1', 0);
        $this->report(self::D, 'Page Soap', self::SOAP, ['s-soap', 'Soap set'], 'b1', 60);
        // Turned off: spent yesterday, nothing today; created yesterday (New on PREV, not today).
        $this->adRow('o1', self::PREV, self::PREV);
        $this->report(self::PREV, 'Page Lamp', self::LAMP, ['s-lamp', 'Lamp set'], 'o1', 80);
        // Budget up on another ad set.
        $this->report(self::PREV, 'Page Lamp', self::LAMP, ['s-lamp2', 'Lamp set 2'], 'u1', 50, 500);
        $this->report(self::D, 'Page Lamp', self::LAMP, ['s-lamp2', 'Lamp set 2'], 'u1', 70, 900);

        $response = $this->open()->assertOk();
        $this->assertSame(['b1'], $this->listed($response, 'on'));
        $this->assertSame(['o1'], $this->listed($response, 'off'));
        $this->assertSame(['u1'], $this->listed($response, 'budget_up'));
        $this->assertSame([], $this->listed($response));
        $this->assertSame(1, $this->miniNew($response)[self::PREV]);
    }
}
