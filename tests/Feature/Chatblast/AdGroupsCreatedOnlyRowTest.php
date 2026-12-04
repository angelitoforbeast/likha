<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\AdGroups;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 352 S-352.6: AdGroups (the ad groups screen and the Botcake ad mapping) answers the same after the sync writes an
 * ad_catalog row for an ad that was created but has no report row yet (first_started null). Made-up ids.
 */
class AdGroupsCreatedOnlyRowTest extends ChatblastTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_05_22_140000_create_ad_catalog_table.php',
            'database/migrations/2026_12_04_352000_add_ad_created_day_to_ad_catalog.php',
        ]]);
        $this->page('Page P', '1001');
        foreach ([['40001', '50001', '60001'], ['40002', '50002', '60001']] as [$ad, $set, $camp]) {
            DB::table('ad_catalog')->insert(['ad_id' => $ad, 'ad_set_id' => $set, 'campaign_id' => $camp, 'first_started' => '2026-10-01',
                'ad_created_day' => '2026-09-30', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function ag(): AdGroups
    {
        return app(AdGroups::class);
    }

    private function snapshot(int $group): array
    {
        Cache::flush();

        return [
            'overview' => $this->ag()->overview('Page P')['groups'][$group]['rows'],
            'groupForAd' => [$this->ag()->groupForAd('Page P', '40001'), $this->ag()->groupForAd('Page P', '40002')],
            'groupsForAds' => $this->ag()->groupsForAds('Page P', ['40001', '40002']),
        ];
    }

    public function test_S_352_6_a_created_only_row_under_a_grouped_ad_set_and_campaign_changes_nothing(): void
    {
        $g = $this->ag()->save('Page P', null, 'Group', ['50001', '60001'], [])['id'];
        $before = $this->snapshot($g);

        // Created in Ads Manager under the same ad set and campaign, no report row yet.
        DB::table('ad_catalog')->insert(['ad_id' => '40009', 'ad_set_id' => '50001', 'campaign_id' => '60001', 'ad_set_name' => 'New set',
            'campaign_name' => 'Camp', 'page_name' => 'Page P', 'account_id' => '111', 'first_started' => null, 'ad_created_day' => '2026-12-03',
            'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame($before, $this->snapshot($g));
    }

    /** Review fix-up 4: an AdGroups ids-only row (no first_started) that gets its creation day is still counted. */
    public function test_S_352_6_an_ids_only_row_that_gets_its_creation_day_is_still_counted(): void
    {
        DB::table('ad_catalog')->insert(['ad_id' => '40005', 'ad_set_id' => '50005', 'campaign_id' => '60005', 'first_started' => null,
            'created_at' => now(), 'updated_at' => now()]);
        $g = $this->ag()->save('Page P', null, 'Group', ['50005'], [])['id'];
        $before = $this->snapshot($g) + ['kind' => AdGroups::kindOf('50005')];
        $this->assertSame('adset', $before['kind']);

        \App\Services\MetaAds\CreatedDay::store([['ad_id' => '40005', 'ad_set_id' => '50005', 'ad_set_name' => 'S', 'campaign_id' => '60005',
            'campaign_name' => 'C', 'page_name' => 'Page P', 'ad_name' => null, 'account_id' => '111', 'ad_created_day' => '2026-12-03']]);
        $this->assertSame('2026-12-03', substr((string) DB::table('ad_catalog')->where('ad_id', '40005')->value('ad_created_day'), 0, 10));

        $this->assertSame($before, $this->snapshot($g) + ['kind' => AdGroups::kindOf('50005')]);
    }
}
