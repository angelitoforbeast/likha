<?php

namespace Tests\Feature\Company;

use App\Models\FeeSetting;
use App\Services\OrderEncode\ForbeastOrders;
use App\Services\OrderEncode\TelesmsOrders;
use App\Services\ValidationLists;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** S-368.C: one server, two companies in one database: each row uses its own company's lists, fee rate and order ref. */
class HostChecksTest extends CompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_03_05_000001_create_fee_settings_table.php',
            'database/migrations/2026_03_06_000002_create_phone_whitelist_table.php',
            'database/migrations/2026_03_06_000003_create_blacklist_tables.php',
            'database/migrations/2026_06_26_120000_create_address_keyword_blacklist_table.php',
        ]]);
        $this->twoCompanies();
        foreach (['likha' => 'L', 'incepxion' => 'I'] as $co => $x) {
            DB::table('phone_whitelist')->insert(['phone_number' => "0917000000{$x}", 'host_scope' => $co]);
            DB::table('fbname_blacklist')->insert(['fb_name' => "Bad {$x}", 'host_scope' => $co]);
            DB::table('keyword_blacklist')->insert(['keyword' => "kw{$x}", 'host_scope' => $co]);
            DB::table('address_keyword_blacklist')->insert(['keyword' => "addr{$x}", 'host_scope' => $co]);
            DB::table('fee_settings')->insert(['setting_key' => 'cod_fee_rate', 'setting_value' => $co === 'likha' ? 0.02 : 0.03,
                'effective_date' => '2026-01-01', 'host_scope' => $co]);
        }
    }

    public function test_S_368_C_each_row_gets_its_own_company_blacklists_and_whitelist(): void
    {
        $lists = new ValidationLists();
        $l = $lists->forPage('Shop L');
        $i = $lists->forPage('Shop I');

        $this->assertSame(['bad l'], $l['fbname']);
        $this->assertSame(['kwl'], $l['keyword']);
        $this->assertSame(['addrl'], $l['addrkw']);
        $this->assertSame(['0917000000L'], array_keys($l['whitelist']));
        $this->assertSame(['bad i'], $i['fbname']);
        $this->assertSame(['addri'], $i['addrkw']);
        $this->assertSame(['0917000000I'], array_keys($i['whitelist']));
        $this->assertSame(['bad l'], $lists->forPage('No Row Page')['fbname'], 'no row = the default company');
    }

    public function test_S_368_C_each_company_gets_its_own_fee_rate_and_a_host_is_never_read(): void
    {
        $this->assertSame(0.02, FeeSetting::getRate('cod_fee_rate', 'likha', '2026-12-01'));
        $this->assertSame(0.03, FeeSetting::getRate('cod_fee_rate', 'incepxion', '2026-12-01'));
        // The server's own address (Company::host of the default company) is the default company, as before.
        $this->assertSame(0.02, FeeSetting::getRate('cod_fee_rate', Company::host(), '2026-12-01'));
        // A host that is no company's address is the default company.
        $this->assertSame(0.02, FeeSetting::getRate('cod_fee_rate', 'shop.example.test', '2026-12-01'));
        $this->assertSame(0.03, Company::as('incepxion', fn () => FeeSetting::getRate('cod_fee_rate', Company::current(), '2026-12-01')));
    }

    public function test_S_368_C_a_company_address_maps_back_to_its_company(): void
    {
        // The address is the company's url row (written by the 368 seed migration).
        $this->assertSame('incepxion.pro', Company::host('incepxion'));
        $this->assertSame('incepxion', FeeSetting::scopeOf('incepxion.pro'));
        $this->assertSame(0.03, FeeSetting::getRate('cod_fee_rate', Company::as('incepxion', fn () => Company::host()), '2026-12-01'));
    }

    public function test_S_368_C_each_order_ref_carries_its_page_company(): void
    {
        config(['order_encode.forbeast.site' => null]);
        $this->assertSame('likha-mo-10', ForbeastOrders::ref(10, 'Shop L'));
        $this->assertSame('incepxion-mo-11', ForbeastOrders::ref(11, 'Shop I'));
        $this->assertSame('incepxion', TelesmsOrders::source('incepxion'));
        $this->assertSame('likha', TelesmsOrders::source('likha'));
    }

    public function test_S_368_I_one_company_server_refs_need_no_row_read(): void
    {
        DB::table('page_settings')->delete();
        DB::table('app_settings')->where('key', Company::activeKey('incepxion'))->delete();
        Company::flush();
        config(['order_encode.forbeast.site' => null]);
        $this->assertTrue(Company::single());
        // No macro_output table here: a read would fail; the default company is used without one.
        $this->assertSame('likha-mo-12', ForbeastOrders::ref(12));
    }
}
