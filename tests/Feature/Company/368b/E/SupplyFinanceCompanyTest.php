<?php

namespace Tests\Feature\Company\SliceE;

use App\Models\AppSetting;
use App\Models\PageSetting;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SupplyFinance\SupplyFinanceTestCase;

/** Spec 368b slice E: Supply Finance lists, totals and edits stay inside the signed-in user's company. */
class SupplyFinanceCompanyTest extends SupplyFinanceTestCase
{
    private int $supL;
    private int $supI;

    protected function setUp(): void
    {
        parent::setUp();
        config(['company.default' => 'likha', 'company.rows' => true]);
        Artisan::call('migrate', ['--force' => true, '--path' => [
            'database/migrations/2026_10_17_100000_create_page_settings_table.php',
            'database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php',
            'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
            'database/migrations/2026_12_10_368000_seed_company_rows.php',
            'database/migrations/2026_12_10_368200_add_host_scope_to_item_and_supply_tables.php',
        ]]);
        PageSetting::create(['page_name' => 'Shop I', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'incepxion', 'active' => true]);
        \Tests\Feature\Company\ActiveCompanies::activate('incepxion');
        Company::flush();

        $this->supL = $this->supplier(['name' => 'Likha Supplier']);
        $this->supI = $this->supplier(['name' => 'Incepxion Supplier', 'host_scope' => 'incepxion']);
    }

    private function incepxionUser(string $role = 'CEO')
    {
        $u = $this->person($role);
        AppSetting::set(Company::USER_PREFIX . $u->id, 'incepxion');
        \Tests\Feature\Company\ActiveCompanies::activate('incepxion');
        Company::flush();

        return $u;
    }

    public function test_S_368b_1_lists_and_totals_show_only_the_users_company(): void
    {
        $month = now('Asia/Manila')->toDateString();
        $this->payment($this->supL, 200, $month);
        $this->payment($this->supI, 900, $month);

        $this->actingAs($this->ceo())->get('/finance/supply')->assertOk()
            ->assertSee('Likha Supplier')->assertDontSee('Incepxion Supplier')->assertViewHas('paidThisMonth', 200.0);
        $this->actingAs($this->incepxionUser())->get('/finance/supply/suppliers')->assertOk()
            ->assertSee('Incepxion Supplier')->assertDontSee('Likha Supplier');
    }

    public function test_S_368b_2_another_companys_rows_are_not_found(): void
    {
        $orderI = $this->order($this->supI, 'ordered');
        DB::table('supply_orders')->where('id', $orderI)->update(['host_scope' => 'incepxion']);
        $payI = $this->payment($this->supI);
        $fileI = $this->receipt($payI);
        $this->actingAs($this->ceo());

        $this->put("/finance/supply/suppliers/{$this->supI}", ['name' => 'Taken'])->assertNotFound();
        $this->post("/finance/supply/orders/$orderI/deliver")->assertNotFound();
        $this->delete("/finance/supply/orders/$orderI")->assertNotFound();
        $this->put("/finance/supply/payments/$payI", ['amount' => 1, 'paid_date' => '2026-11-05'])->assertNotFound();
        $this->delete("/finance/supply/payments/$payI")->assertNotFound();
        $this->delete("/finance/supply/files/$fileI")->assertNotFound();
        $this->post('/finance/supply/orders', ['supplier_id' => $this->supI, 'order_date' => '2026-11-02',
            'items' => [['item_name' => 'X', 'ordered_qty' => 1, 'unit_cost' => 1]]])->assertSessionHasErrors('supplier_id');
        $this->post('/finance/supply/payments', ['supplier_id' => $this->supI, 'amount' => 5, 'paid_date' => '2026-11-05'])
            ->assertSessionHasErrors('supplier_id');

        $this->assertSame('Incepxion Supplier', DB::table('suppliers')->where('id', $this->supI)->value('name'));
        $this->assertSame('ordered', DB::table('supply_orders')->where('id', $orderI)->value('status'));
        $this->assertNull(DB::table('supply_payments')->where('id', $payI)->value('deleted_at'));
        $this->assertSame(1, DB::table('supply_payments')->count());
        $this->assertSame(0, DB::table('supply_orders')->where('supplier_id', $this->supI)->where('id', '<>', $orderI)->count());
    }

    public function test_S_368b_2_access_grants_list_and_change_only_the_users_company(): void
    {
        $other = $this->incepxionUser('Data Encoder');
        $mine = $this->person('Data Encoder', 'Likha Encoder');
        $this->actingAs($this->ceo());

        $this->get('/finance/supply/settings')->assertOk()->assertSee('Likha Encoder')->assertDontSee($other->name);
        $this->post('/finance/supply/access', ['user_id' => $other->id, 'level' => 'view'])->assertNotFound();
        $this->delete("/finance/supply/access/{$other->id}")->assertNotFound();
        $this->post('/finance/supply/access', ['user_id' => $mine->id, 'level' => 'view'])->assertRedirect();
        $this->assertSame(['supply.access.user.' . $mine->id], DB::table('app_settings')->where('key', 'like', 'supply.access.%')->pluck('key')->all());
    }

    public function test_S_368b_4_one_company_reads_payments_as_before(): void
    {
        DB::table('page_settings')->delete();
        DB::table('suppliers')->update(['host_scope' => null]);
        Company::flush();
        $month = now('Asia/Manila')->toDateString();
        $this->payment($this->supL, 200, $month);
        $this->payment($this->supI, 900, $month);

        $this->actingAs($this->ceo())->get('/finance/supply')->assertOk()->assertViewHas('paidThisMonth', 1100.0);
    }
}
