<?php

namespace Tests\Feature\OwnerPrivate;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 352 S-352.6: an ad_catalog row of an ad that was created but has no report row yet (first_started null, written
 * by the sync's created-ads list) changes no number on the other pages that read ad_catalog: /ads_manager campaigns
 * (also the /owner/private expand) and the /ads_manager/catalog viewer. Each page is read before and after the row is
 * added, and must answer the same. Made-up pages and ids.
 */
class AdCatalogCreatedOnlyRowTest extends OwnerPrivateTestCase
{
    protected function migrationPaths(): array
    {
        return array_merge(parent::migrationPaths(), [
            'database/migrations/2026_05_22_140000_create_ad_catalog_table.php',
            'database/migrations/2026_12_04_352000_add_ad_created_day_to_ad_catalog.php',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('ads_manager_reports', function (Blueprint $t) {
            $t->id();
            $t->date('day')->nullable();
            foreach (['page_name', 'campaign_name', 'ad_set_id', 'ad_set_name', 'campaign_id', 'campaign_delivery', 'ad_set_delivery',
                'ad_set_budget', 'ad_set_budget_type', 'attribution_setting', 'result_type', 'cost_per_result', 'starts', 'ends',
                'headline', 'body_ad_settings', 'ad_id', 'welcome_message', 'item_name', 'account_id'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['reach', 'impressions', 'results', 'messaging_conversations_started', 'purchases', 'link_clicks'] as $c) {
                $t->integer($c)->nullable();
            }
            $t->decimal('amount_spent_php', 14, 2)->nullable();
            $t->date('reporting_starts')->nullable();
            $t->date('reporting_ends')->nullable();
            $t->timestamps();
        });
        Schema::create('ad_campaign_creatives', function (Blueprint $t) {
            $t->id();
            foreach (['campaign_id', 'campaign_name', 'headline', 'body_ad_settings', 'welcome_message', 'page_name', 'ad_set_delivery',
                'ad_id', 'ad_link', 'feedback', 'account_id', 'quick_reply_1', 'quick_reply_2', 'quick_reply_3'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamps();
        });
        Schema::create('tasks', function (Blueprint $t) { // counted by the layout's view composer
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('ad_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('ad_account_id')->nullable();
            $t->string('name')->nullable();
            $t->timestamps();
        });

        // Two ads that ran (report rows and their catalog rows, as the upload writes them).
        foreach ([['a1', 's1', '2026-10-03', 100], ['a2', 's1', '2026-10-04', 50], ['a3', 's2', '2026-10-05', 70]] as [$ad, $set, $day, $spend]) {
            DB::table('ads_manager_reports')->insert([
                'day' => $day, 'page_name' => 'Page Uno', 'campaign_id' => 'c1', 'campaign_name' => 'Campaign Uno',
                'ad_set_id' => $set, 'ad_set_name' => 'Set '.$set, 'ad_set_delivery' => 'active', 'campaign_delivery' => 'active',
                'ad_id' => $ad, 'headline' => 'Ad '.$ad, 'amount_spent_php' => $spend, 'impressions' => 1000, 'reach' => 900,
                'messaging_conversations_started' => 10, 'purchases' => 2, 'results' => 10, 'link_clicks' => 20,
            ]);
            DB::table('ad_catalog')->insert([
                'ad_id' => $ad, 'ad_set_id' => $set, 'ad_set_name' => 'Set '.$set, 'campaign_id' => 'c1', 'campaign_name' => 'Campaign Uno',
                'page_name' => 'Page Uno', 'ad_name' => 'Ad '.$ad, 'first_started' => $day, 'first_spend_day' => $day,
                'ad_created_day' => $day, 'created_at' => '2026-10-06 10:00:00', 'updated_at' => '2026-10-06 10:00:00',
            ]);
        }
    }

    /** The row the sync writes for an ad created on Oct 6 that has not spent: no first_started, no first_spend_day. */
    private function createdOnly(string $ad = 'n9', string $set = 's1', string $campaign = 'c1'): void
    {
        DB::table('ad_catalog')->insert([
            'ad_id' => $ad, 'ad_set_id' => $set, 'ad_set_name' => 'Set '.$set, 'campaign_id' => $campaign, 'campaign_name' => 'Campaign '.$campaign,
            'page_name' => 'Page Uno', 'ad_name' => 'Ad '.$ad, 'account_id' => '111', 'first_started' => null, 'first_spend_day' => null,
            'ad_created_day' => '2026-10-06', 'created_at' => '2026-10-06 11:00:00', 'updated_at' => '2026-10-06 11:00:00',
        ]);
    }

    /** @return array<string, mixed> every answer of the pages, by name */
    private function answers(): array
    {
        $ceo = $this->user('CEO', uniqid('ceo').'@example.test');
        $range = ['start_date' => '2026-10-01', 'end_date' => '2026-10-10', 'page_name' => 'Page Uno'];
        $out = [];
        foreach ([
            'campaigns' => $range,
            'adsets' => $range + ['level' => 'adsets', 'campaign_id' => 'c1'],
            'ads' => $range + ['level' => 'ads', 'campaign_id' => 'c1', 'ad_set_id' => 's1'],
        ] as $name => $query) {
            $res = $this->actingAs($ceo)->getJson('/ads_manager/campaigns/data?'.http_build_query($query));
            $res->assertOk();
            $out['campaigns/data '.$name] = $res->json();
        }
        $catalog = $this->actingAs($ceo)->get('/ads_manager/catalog');
        $catalog->assertOk();
        foreach (['totalAds', 'totalCampaigns', 'totalAdSets', 'totalPages'] as $k) {
            $out['catalog '.$k] = $catalog->viewData($k);
        }
        $out['catalog campaigns'] = json_decode(json_encode($catalog->viewData('campaigns')), true);
        $out['catalog adsets'] = $this->actingAs($ceo)->getJson('/ads_manager/catalog/adsets?campaign_id=c1')->json();
        $out['catalog ads'] = $this->actingAs($ceo)->getJson('/ads_manager/catalog/ads?ad_set_id=s1')->json();

        return $out;
    }

    public function test_S_352_6_a_created_only_row_changes_no_number_on_the_campaigns_data_or_the_catalog_viewer(): void
    {
        $before = $this->answers();
        $this->assertSame(3, $before['catalog totalAds']);

        $this->createdOnly();
        $this->createdOnly('n8', 's9', 'c9'); // a new ad set of a new campaign, too

        $after = $this->answers();
        foreach ($before as $name => $answer) {
            $this->assertSame($answer, $after[$name], $name);
        }
    }

    /** Review fix-up 4: an ids-only row (AdGroups) counted by the viewer stays counted after it gets its creation day. */
    public function test_S_352_6_an_ids_only_row_that_gets_its_creation_day_stays_counted_by_the_catalog_viewer(): void
    {
        DB::table('ad_catalog')->insert(['ad_id' => 'g1', 'ad_set_id' => 's1', 'campaign_id' => 'c1', 'first_started' => null,
            'created_at' => '2026-10-06 10:00:00', 'updated_at' => '2026-10-06 10:00:00']);
        $before = $this->answers();
        $this->assertSame(4, $before['catalog totalAds']);

        \App\Services\MetaAds\CreatedDay::store([['ad_id' => 'g1', 'ad_set_id' => 's1', 'ad_set_name' => 'Set s1', 'campaign_id' => 'c1',
            'campaign_name' => 'Campaign Uno', 'page_name' => 'Page Uno', 'ad_name' => null, 'account_id' => '111', 'ad_created_day' => '2026-10-06']]);
        // Only the day is filled (updated_at too); the counts stay.
        $after = $this->answers();
        $this->assertSame($before['catalog totalAds'], $after['catalog totalAds']);
        $this->assertSame($before['catalog totalAdSets'], $after['catalog totalAdSets']);
        $this->assertSame(array_column($before['catalog ads']['rows'], 'ad_id'), array_column($after['catalog ads']['rows'], 'ad_id'));
    }

    public function test_S_352_6_once_the_created_ad_has_a_report_row_the_pages_count_it_as_before(): void
    {
        $this->createdOnly();
        // The ad spends: the upload/sync sets first_started and first_spend_day on its row, as for any ad.
        DB::table('ads_manager_reports')->insert([
            'day' => '2026-10-07', 'page_name' => 'Page Uno', 'campaign_id' => 'c1', 'campaign_name' => 'Campaign Uno', 'ad_set_id' => 's1',
            'ad_set_name' => 'Set s1', 'ad_set_delivery' => 'active', 'campaign_delivery' => 'active', 'ad_id' => 'n9', 'headline' => 'Ad n9',
            'amount_spent_php' => 30, 'impressions' => 10, 'reach' => 9,
        ]);
        DB::table('ad_catalog')->where('ad_id', 'n9')->update(['first_started' => '2026-10-07', 'first_spend_day' => '2026-10-07']);

        $answers = $this->answers();
        $this->assertSame(4, $answers['catalog totalAds']);
        $this->assertContains('n9', array_column($answers['catalog ads']['rows'], 'ad_id'));
    }
}
