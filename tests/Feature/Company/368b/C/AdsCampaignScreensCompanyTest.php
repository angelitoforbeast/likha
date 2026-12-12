<?php

namespace Tests\Feature\Company\C368b;

require_once __DIR__ . '/TwoCompanies.php';

use App\Http\Controllers\AdsManagerCatalogController;
use App\Support\Company;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\OwnerPrivate\OwnerPrivateTestCase;

/**
 * Spec 368b slice C, the campaign screens: /ads_manager/campaigns (data, batch data, creative preview), the catalog and
 * the messaging templates (ad_campaign_creatives). S-368b.1 lists, S-368b.2 direct access, S-368b.4 one company.
 * Shop L is likha (the server's default company), Shop I incepxion.
 */
class AdsCampaignScreensCompanyTest extends OwnerPrivateTestCase
{
    use TwoCompanies;

    protected function migrationPaths(): array
    {
        return array_merge(parent::migrationPaths(), [
            'database/migrations/2026_05_22_140000_create_ad_catalog_table.php',
            'database/migrations/2026_10_17_100000_create_page_settings_table.php',
            'database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php',
            'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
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
        foreach (['L' => 100, 'I' => 40] as $s => $spend) {
            DB::table('ads_manager_reports')->insert([
                'day' => '2026-12-05', 'page_name' => "Shop {$s}", 'campaign_id' => "c{$s}", 'campaign_name' => "Camp {$s}",
                'ad_set_id' => "s{$s}", 'ad_set_name' => "Set {$s}", 'ad_set_delivery' => 'active', 'campaign_delivery' => 'active',
                'ad_id' => "a{$s}", 'headline' => "Ad {$s}", 'amount_spent_php' => $spend, 'impressions' => 1000, 'reach' => 900, 'purchases' => 2,
            ]);
            DB::table('ad_campaign_creatives')->insert([
                'campaign_id' => "c{$s}", 'ad_id' => "a{$s}", 'page_name' => "Shop {$s}", 'campaign_name' => "Camp {$s}", 'headline' => "Head {$s}",
            ]);
            DB::table('ad_catalog')->insert([
                'ad_id' => "a{$s}", 'page_name' => "Shop {$s}", 'campaign_id' => "c{$s}", 'campaign_name' => "Camp {$s}",
                'ad_set_id' => "s{$s}", 'ad_set_name' => "Set {$s}", 'first_started' => '2026-12-05', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function signIn(string $co)
    {
        $u = $this->user('CEO', "{$co}@example.test");
        $this->userCompany($u->id, $co);
        $this->actingAs($u);

        return $u;
    }

    private function data(array $q = [])
    {
        $q += ['level' => 'campaigns', 'start_date' => '2026-12-01', 'end_date' => '2026-12-10'];

        return collect($this->getJson('/ads_manager/campaigns/data?' . http_build_query($q))->assertOk()->json('rows'));
    }

    public function test_S_368b_1_campaign_data_and_batch_data_list_only_the_companys_pages(): void
    {
        $this->companyPages(['Shop L' => 'likha', 'Shop I' => 'incepxion']);

        $this->signIn('incepxion');
        $this->assertSame(['Camp I'], $this->data()->pluck('campaign_name')->all());
        $this->assertSame([], $this->data(['page_name' => 'Shop L'])->all()); // another company's page by name: nothing

        $res = $this->postJson('/ads_manager/campaigns/batch-data', [
            'end_date' => '2026-12-10', 'pages' => [['name' => 'Shop L', 'start_date' => '2026-12-01'], ['name' => 'Shop I', 'start_date' => '2026-12-01']],
        ])->assertOk();
        $this->assertEmpty($res->json('by_page.Shop L.rows') ?? []);
        $this->assertSame(['Camp I'], collect($res->json('by_page.Shop I.rows'))->pluck('campaign_name')->all());

        $staff = $this->user('Marketing', 'likha-marketing@example.test');
        $this->userCompany($staff->id, 'likha');
        $this->actingAs($staff);
        $this->assertSame(['Camp L'], $this->data()->pluck('campaign_name')->all());

        // Spec 368i review (Q4): the owner (a CEO of the server's company) sees every company's campaigns.
        $this->signIn('likha');
        $this->assertSame(['Camp I', 'Camp L'], $this->data()->pluck('campaign_name')->sort()->values()->all());
    }

    public function test_S_368b_1_catalog_lists_only_the_companys_campaigns(): void
    {
        $this->companyPages(['Shop L' => 'likha', 'Shop I' => 'incepxion']);

        $this->signIn('incepxion');
        $v = app(AdsManagerCatalogController::class)->index(Request::create('/ads_manager/catalog'))->getData();
        $this->assertSame(['Camp I'], collect($v['campaigns'])->pluck('campaign_name')->all());
        $this->assertSame(['Shop I'], collect($v['allPages'])->values()->all());
        $this->assertSame([], $this->getJson('/ads_manager/catalog/adsets?campaign_id=cL')->assertOk()->json('rows'));
        $this->assertSame([], $this->getJson('/ads_manager/catalog/ads?ad_set_id=sL')->assertOk()->json('rows'));
        $this->assertCount(1, $this->getJson('/ads_manager/catalog/ads?ad_set_id=sI')->json('rows'));
    }

    public function test_S_368b_2_another_companys_creative_is_not_found(): void
    {
        $this->companyPages(['Shop L' => 'likha', 'Shop I' => 'incepxion']);
        $rowL = DB::table('ad_campaign_creatives')->where('page_name', 'Shop L')->value('id');

        $this->signIn('incepxion');
        $this->getJson('/ads_manager/creative-preview?level=campaign&id=cL')->assertNotFound();
        $this->getJson('/ads_manager/creative-preview?level=ad&id=aL')->assertNotFound();
        $this->assertSame('Head I', $this->getJson('/ads_manager/creative-preview?level=ad&id=aI')->assertOk()->json('creative.headline'));

        $this->putJson("/ads-manager/edit-messaging-template/{$rowL}", ['headline' => 'changed'])->assertNotFound();
        $this->assertSame('Head L', DB::table('ad_campaign_creatives')->where('id', $rowL)->value('headline'));

        $this->signIn('likha');
        $this->putJson("/ads-manager/edit-messaging-template/{$rowL}", ['headline' => 'changed'])->assertOk();
        $this->assertSame('changed', DB::table('ad_campaign_creatives')->where('id', $rowL)->value('headline'));
    }

    public function test_S_368b_4_one_company_reads_both_pages_with_no_company_sql(): void
    {
        $this->actingAs($this->user());
        Company::flush();
        $rows = null;
        $sql = $this->sqlOf(function () use (&$rows) {
            $rows = $this->data();
            $this->getJson('/ads_manager/creative-preview?level=campaign&id=cL')->assertOk();
            app(AdsManagerCatalogController::class)->index(Request::create('/ads_manager/catalog'));
        });
        $this->assertSame(['Camp I', 'Camp L'], $rows->pluck('campaign_name')->sort()->values()->all());
        $this->assertNoCompanySql($sql);
    }
}
