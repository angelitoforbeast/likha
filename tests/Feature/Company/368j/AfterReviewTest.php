<?php

namespace Tests\Feature\Company\S368j;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Services\OwnerPrivate\SummaryDays;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368j: the follow-ups after the 368i review. The 368i fixture: "TELE 1" is a channel name the server's company
 * (likha) tagged, and incepxion's orders and ads use it too. Orders on 2026-12-01: Shop L (likha), Shop I (incepxion),
 * TELE 1 (likha's) and TELE 1 (incepxion's). Ads that day, one campaign each: Shop L cL (no company: the server's),
 * Shop I cI (incepxion), TELE 1 cTL (the server's) and TELE 1 cTI (incepxion), with a creative row each.
 */
class AfterReviewTest extends SliceCTestCase
{
    private const DAY = ['start_date' => '2026-12-01', 'end_date' => '2026-12-01'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->pageOf('TELE 1', 'likha');
        $this->mysqlFunctions();
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'Asia/Manila'));
        $this->order('Shop L', 'L');
        $this->order('Shop I', 'I', 'incepxion');
        $this->order('TELE 1', 'TL');
        $this->order('TELE 1', 'TI', 'incepxion');
        foreach (['likha', 'incepxion'] as $host) {
            foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
                DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01',
                    'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $ad = 0;
        foreach ([['Shop L', 50, null, 'L'], ['Shop I', 70, 'incepxion', 'I'], ['TELE 1', 20, null, 'TL'], ['TELE 1', 30, 'incepxion', 'TI']] as [$page, $spend, $host, $x]) {
            $adId = '12025000000000000' . (++$ad);
            DB::table('ads_manager_reports')->insert(['day' => '2026-12-01', 'page_name' => $page, 'amount_spent_php' => $spend,
                'ad_id' => $adId, 'host_scope' => $host, 'campaign_id' => 'c' . $x, 'campaign_name' => 'Camp ' . $x,
                'ad_set_id' => 's' . $x, 'ad_set_name' => 'Set ' . $x, 'campaign_delivery' => 'active', 'ad_set_delivery' => 'active',
                'impressions' => 1000, 'purchases' => 1]);
            DB::table('ad_campaign_creatives')->insert(['campaign_id' => 'c' . $x, 'ad_id' => $adId, 'page_name' => $page,
                'campaign_name' => 'Camp ' . $x, 'headline' => 'Head ' . $x, 'host_scope' => $host]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function order(string $page, string $x, ?string $co = null): int
    {
        $id = $this->macro($page, ['ITEM_NAME' => 'Item ' . $x, 'ts_date' => '2026-12-01', 'waybill' => 'W' . $x,
            'fb_name' => 'Buyer ' . $x, 'COD' => '100']);
        if ($co !== null) $this->stamp($id, $co);

        return $id;
    }

    private function actAs(string $co, string $role = 'CEO', bool $flush = true): void
    {
        $this->signIn($co, $role);
        Company::flush();
        if ($flush) Cache::flush();
    }

    // ---- 1. The campaign preview: mine by the row's company ----

    public function test_j1_creative_preview_is_found_by_the_row_s_company(): void
    {
        $status = fn (string $campaign) => $this->getJson('/ads_manager/creative-preview?level=campaign&id=' . $campaign)->status();

        $this->actAs('likha', 'Marketing');
        $this->assertSame([200, 200, 404, 404], [$status('cL'), $status('cTL'), $status('cTI'), $status('cI')],
            "the server company's staff: not incepxion's campaign on the shared TELE 1");

        $this->actAs('incepxion');
        $this->assertSame([200, 200, 404, 404], [$status('cI'), $status('cTI'), $status('cTL'), $status('cL')],
            "another company's CEO: its own campaign on the shared TELE 1");

        $this->actAs('likha');
        $this->assertSame([200, 200, 404, 404], [$status('cL'), $status('cTL'), $status('cTI'), $status('cI')], 'the owner: his own company (spec 368k)');
    }

    // ---- 2. The campaign list page and the history ----

    public function test_j2_campaign_and_history_pages_list_the_viewer_s_pages(): void
    {
        $pages = function (string $url) {
            $p = $this->get($url)->assertOk()->viewData('pages');
            sort($p);

            return $p;
        };

        $this->actAs('incepxion');
        $this->assertSame(['Shop I', 'TELE 1'], $pages('/ads_manager/campaigns'), "another company's CEO: its own ad rows' pages");
        $this->assertSame(['Shop I', 'TELE 1'], $pages('/ads_manager/campaigns/history'));

        $this->actAs('likha');
        $this->assertSame(['Shop L', 'TELE 1'], $pages('/ads_manager/campaigns'), 'the owner: his own company (spec 368k)');
        $this->assertSame(['Shop L', 'TELE 1'], $pages('/ads_manager/campaigns/history'));
    }

    public function test_j2_history_data_follows_the_row_s_company(): void
    {
        $campaigns = function (array $q = []) {
            $ids = collect($this->getJson('/ads_manager/campaigns/history/data?' . http_build_query(self::DAY + ['level' => 'campaigns'] + $q))
                ->assertOk()->json('events'))->pluck('campaign_id')->unique()->sort()->values()->all();

            return $ids;
        };

        $this->actAs('likha', 'Marketing');
        $this->assertSame(['cL', 'cTL'], $campaigns(), "the server company's staff: not incepxion's TELE 1 campaign");
        $this->assertSame(['cTL'], $campaigns(['page_name' => 'TELE 1']));

        $this->actAs('incepxion');
        $this->assertSame(['cI', 'cTI'], $campaigns());

        $this->actAs('likha');
        $this->assertSame(['cL', 'cTL'], $campaigns(), 'the owner: his own company (spec 368k)');
    }

    // ---- 3 and 4. The day entries follow the number of companies ----

    public function test_j3_turning_company_rows_on_renews_the_day_entries_kept_with_one_company(): void
    {
        $q = '/owner/private/item-summary?' . http_build_query(self::DAY);
        $pages = fn () => array_values(array_unique(array_column(Cache::get('owner_private:day:v1:orders:2026-12-01')['rows'] ?? [], 0)));

        // APP_COMPANY_ROWS off: one company, every order under the server company's key.
        config(['company.rows' => false]);
        $this->actAs('likha', 'Marketing');
        $this->assertTrue(Company::single());
        $this->getJson($q)->assertOk();
        $this->assertEqualsCanonicalizing(['shop l', 'shop i', 'tele 1'], $pages());

        // Turned on (incepxion already active): the same cache, the server company's staff see their own orders.
        config(['company.rows' => true]);
        $this->actAs('likha', 'Marketing', false);
        $this->assertFalse(Company::single());
        $this->getJson($q)->assertOk();
        $this->assertEqualsCanonicalizing(['shop l', 'tele 1'], $pages(), 'the entry kept with one company is not reused');

        // And back off: one company again, every order.
        config(['company.rows' => false]);
        $this->actAs('likha', 'Marketing', false);
        $this->getJson($q)->assertOk();
        $this->assertEqualsCanonicalizing(['shop l', 'shop i', 'tele 1'], $pages(), 'the entry kept with two companies is not reused');
    }

    public function test_j3_deactivating_a_company_renews_the_day_entries(): void
    {
        SummaryDays::touchAll(SummaryDays::PARTS);
        $gen = Cache::get('owner_private:daygen:orders');

        $this->assertSame(0, Artisan::call('company:deactivate', ['company' => 'incepxion']));
        $said = Artisan::output();
        $this->assertStringContainsString('day entries were renewed', $said);
        $this->assertNotSame($gen, Cache::get('owner_private:daygen:orders'), 'a new generation');

        // Deactivating it again (no change) renews nothing.
        $gen = Cache::get('owner_private:daygen:orders');
        Artisan::call('company:deactivate', ['company' => 'incepxion']);
        $this->assertStringNotContainsString('day entries', Artisan::output());
        $this->assertSame($gen, Cache::get('owner_private:daygen:orders'));
    }

    public function test_j4_a_failed_renewal_is_reported_as_a_warning(): void
    {
        $store = $this->flakyStore();

        $this->assertTrue(SummaryDays::touchAll(SummaryDays::PARTS));
        $store->down = 'owner_private:';
        $this->assertFalse(SummaryDays::touchAll(SummaryDays::PARTS));

        $this->assertSame(0, Artisan::call('company:deactivate', ['company' => 'incepxion']), 'the deactivation itself is done');
        $said = Artisan::output();
        $this->assertStringContainsString('could not be renewed', $said);
        $this->assertStringNotContainsString('were renewed', $said);
    }

    public function test_j4_a_failed_renewal_on_activation_is_reported_as_a_warning(): void
    {
        // incepxion inactive, without the shared TELE 1 order (the activation refuses a shared name, spec 368g G3).
        $ti = DB::table('macro_output')->where('waybill', 'WTI')->value('id');
        DB::table(\App\Services\OrderEncode\OrderPages::TABLE)->where('macro_output_id', $ti)->delete();
        DB::table('macro_output')->where('id', $ti)->delete();
        \Tests\Feature\Company\ActiveCompanies::onlyDefault();
        Artisan::call('company:tag-own');
        $store = $this->flakyStore();
        $store->down = 'owner_private:';

        $this->assertSame(0, Artisan::call('company:activate', ['company' => 'incepxion']), 'the activation itself is done');
        $said = Artisan::output();
        $this->assertTrue(Company::isActive('incepxion'));
        $this->assertStringContainsString('could not be renewed', $said);
        $this->assertStringNotContainsString('were renewed', $said);
    }

    /**
     * An array cache as the default store; a write kept forever whose key starts with $store->down fails (none while
     * null).
     */
    private function flakyStore(): \Illuminate\Cache\ArrayStore
    {
        $store = new class extends \Illuminate\Cache\ArrayStore {
            public ?string $down = null;

            public function forever($key, $value)
            {
                if ($this->down !== null && str_starts_with((string) $key, $this->down)) throw new \RuntimeException('cache down');

                return parent::forever($key, $value);
            }
        };
        Cache::extend('flaky', fn () => Cache::repository($store));
        config(['cache.stores.flaky' => ['driver' => 'flaky']]);
        Cache::setDefaultDriver('flaky');
        Company::flush();

        return $store;
    }

    /** One load of a day (the token check runs first; no budget, so nothing is read). */
    private function loadOnce(): void
    {
        (new SummaryDays('likha'))->load(['orders' => ['2026-12-01']], 0.0);
    }

    public function test_j6_a_failed_mark_write_does_not_renew_on_every_load(): void
    {
        $store = $this->flakyStore();
        $store->down = 'owner_private:days:many';
        $this->assertFalse(Company::single());

        $this->loadOnce();
        $gen = Cache::get('owner_private:daygen:orders');
        $this->loadOnce();
        $this->loadOnce();
        $this->assertSame($gen, Cache::get('owner_private:daygen:orders'), 'no new generation on each load while the mark cannot be written');
    }

    public function test_j6_one_load_renews_while_another_holds_the_renewal(): void
    {
        $this->assertFalse(Company::single());
        $this->assertNull(Cache::get('owner_private:days:many'), 'no mark: two companies, entries not yet renewed for them');
        $this->assertTrue(Cache::add('owner_private:days:renewing', 1, 60), 'another load is renewing');

        $this->loadOnce();
        $this->assertNull(Cache::get('owner_private:daygen:orders'), 'this load does not renew again');

        Cache::forget('owner_private:days:renewing');
        $this->loadOnce();
        $this->assertNotNull(Cache::get('owner_private:daygen:orders'), 'with the renewal free, one load renews');
        $this->assertNotNull(Cache::get('owner_private:days:many'));
    }

    // ---- The campaign diagnostics ----

    public function test_j7_campaign_diagnostics_follow_the_row_s_company(): void
    {
        $diag = fn () => $this->getJson('/ads_manager/campaigns/_diag?q=Camp')->assertOk()->json();

        $this->actAs('incepxion');
        $d = $diag();
        $this->assertSame([2, 2], [(int) $d['global']['total_rows'], (int) $d['global']['total_creative_rows']], "another company's CEO: its own rows");
        $this->assertSame(['cI', 'cTI'], collect($d['per_campaign'])->pluck('campaign_id')->sort()->values()->all());

        $this->actAs('likha');
        $d = $diag();
        $this->assertSame([2, 2], [(int) $d['global']['total_rows'], (int) $d['global']['total_creative_rows']], 'the owner: his own company (spec 368k)');
        $this->assertSame(['cL', 'cTL'], collect($d['per_campaign'])->pluck('campaign_id')->sort()->values()->all());
    }

    // ---- 5. The warm's exit code ----

    public function test_j5_warm_exits_non_zero_when_a_view_failed_after_running_the_others(): void
    {
        config(['owner_private.inline_seconds' => 0]);
        $q = '/owner/private/item-summary?' . http_build_query(self::DAY + ['async' => 1]);
        $this->actAs('incepxion');
        $this->getJson($q)->assertStatus(202);
        Cache::forever('owner_private:days:wanted', ['broken' => ['need' => ['orders' => 'not a list of days'], 'at' => now()->timestamp]]);

        $code = Artisan::call('owner-private:warm');
        $said = Artisan::output();

        $this->assertSame(1, $code, $said);
        $this->assertStringContainsString('view likha: failed', $said);
        $this->assertIsArray(Cache::get('owner_private:day:v1:incepxion:orders:2026-12-01'), "incepxion's range is still read");
    }
}
