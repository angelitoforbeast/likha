<?php

namespace Tests\Feature\Company\Slice368bB;

use App\Models\AppSetting;
use App\Models\PageSetting;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SummaryOverall\SummaryOverallTestCase;

/**
 * Spec 368b slice B: /summary/overall (page list and numbers) counts only the user's company. The fixture of the
 * existing summary tests: Page Alpha and Page Gamma are likha's, Page Beta incepxion's (spec 368c D9: with two active
 * companies every page has its company row).
 */
class SummaryOverallCompanyTest extends SummaryOverallTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_17_100000_create_page_settings_table.php',
            'database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php',
            'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
            'database/migrations/2026_12_10_368000_seed_company_rows.php',
        ]]);
        config(['company.default' => 'likha', 'company.rows' => true]);
        foreach (['Page Alpha' => 'likha', 'Page Gamma' => 'likha', 'Page Beta' => 'incepxion', ' page beta' => 'incepxion'] as $page => $co) {
            \Tests\Feature\Company\ActiveCompanies::activate($co);
            PageSetting::create(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => $co, 'active' => true]);
        }
        foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
            DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01', 'host_scope' => 'incepxion', 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (['cogs', 'cogs_ceo'] as $t) {
            if (!\Illuminate\Support\Facades\Schema::hasColumn($t, 'host_scope')) {
                \Illuminate\Support\Facades\Schema::table($t, fn ($b) => $b->string('host_scope', 32)->nullable());
            }
        }
        Company::flush();
        $this->seedFixture();
    }

    private function ceoOf(string $co): \App\Models\User
    {
        $user = $this->user('CEO', $co . '-ceo@example.test');
        \Tests\Feature\Company\ActiveCompanies::activate($co);
        if ($co !== 'likha') AppSetting::set(Company::USER_PREFIX . $user->id, $co);
        Company::flush();

        return $user;
    }

    public function test_S_368b_1_page_list_holds_only_the_users_company(): void
    {
        $this->actingAs($this->ceoOf('likha'))->get('/summary/overall')->assertOk()->assertViewHas('pages', ['Page Alpha', 'Page Gamma']);
        $this->actingAs($this->ceoOf('incepxion'))->get('/summary/overall')->assertOk()->assertViewHas('pages', ['Page Beta']);
    }

    public function test_S_368b_1_numbers_count_only_the_users_company(): void
    {
        $q = '/summary/overall/data?' . http_build_query(['start_date' => self::START, 'end_date' => self::END, 'page_name' => 'all']);
        $rows = $this->actingAs($this->ceoOf('likha'))->getJson($q)->assertOk()->json()['ads_daily'];
        $likha = end($rows);
        $this->assertSame(11, $likha['orders']);
        $this->assertEqualsWithDelta(1050.5, (float) $likha['adspent'], 1e-6);

        $rows = $this->actingAs($this->ceoOf('incepxion'))->getJson($q)->assertOk()->json()['ads_daily'];
        $inc = end($rows);
        $this->assertSame(4, $inc['orders']);
        $this->assertEqualsWithDelta(600.0, (float) $inc['adspent'], 1e-6);
    }
}
