<?php

namespace Tests\Feature\SupplyFinance\Slice423;

use App\Models\AppSetting;
use App\Models\PageSetting;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Spec 423 S-A4.5, S-A5.7, S-A6.6, S-A6.7: two companies in one database (likha the server's own, incepxion the other).
 * Pcs/box, the rows, the states and the tags stay inside the signed-in user's company. Made-up data only.
 */
class CompanyTest extends Slice423TestCase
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
        \Tests\Feature\Company\ActiveCompanies::activate('incepxion');
        PageSetting::create(['page_name' => 'Shop I', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'incepxion', 'active' => true]);
        Company::flush();

        $this->supL = $this->supplier(['name' => 'Likha Supplier', 'opening_balance' => 0]);
        $this->supI = $this->supplier(['name' => 'Incepxion Supplier', 'opening_balance' => 0, 'host_scope' => 'incepxion']);
    }

    private function incepxionUser(string $role = 'CEO')
    {
        $u = $this->person($role);
        AppSetting::set(Company::USER_PREFIX . $u->id, 'incepxion');
        Company::flush();

        return $u;
    }

    private function orderI(string $status = 'delivered', array $items = [['Test Item One', 24, 5, null]]): int
    {
        $id = $this->order($this->supI, $status, $items);
        DB::table('supply_orders')->where('id', $id)->update(['host_scope' => 'incepxion']);

        return $id;
    }

    public function test_S_A4_5_pcs_per_box_is_per_company(): void
    {
        $oL = $this->order($this->supL, 'delivered', [['Test Item One', 24, 5, null]]);
        $oI = $this->orderI();
        $this->pcs('Test Item One', 6, ['host_scope' => 'incepxion']);
        $lineI = (int) DB::table('supply_order_items')->where('supply_order_id', $oI)->value('id');
        $lineL = (int) DB::table('supply_order_items')->where('supply_order_id', $oL)->value('id');

        // Likha does not see Incepxion's pcs/box, and cannot set it on Incepxion's line.
        $this->assertNull($this->rows($this->actingAs($this->ceo())->get('/finance/supply'))[0]['pcs_per_box']);
        $this->actingAs($this->ceo())->post('/finance/supply/items/pcs-per-box', ['item_id' => $lineI, 'pcs_per_box' => '12'])->assertNotFound();

        // Likha's own: a row of its own; Incepxion's stays 6.
        $this->actingAs($this->ceo())->post('/finance/supply/items/pcs-per-box', ['item_id' => $lineL, 'pcs_per_box' => '12'])->assertRedirect();
        $this->assertSame([12, null], [(int) DB::table('supply_item_settings')->whereNull('host_scope')->value('pcs_per_box'), null]);
        $this->assertSame(6, (int) DB::table('supply_item_settings')->where('host_scope', 'incepxion')->value('pcs_per_box'));
        $this->assertSame([12, 2.0], [$this->rows($this->actingAs($this->ceo())->get('/finance/supply'))[0]['pcs_per_box'], $this->rows($this->actingAs($this->ceo())->get('/finance/supply'))[0]['boxes']]);
        $rowsI = $this->rows($this->actingAs($this->incepxionUser())->get('/finance/supply')->assertOk());
        $this->assertSame([6, 4.0], [$rowsI[0]['pcs_per_box'], $rowsI[0]['boxes']]);
    }

    public function test_S_A5_7_another_companys_supplier_page_is_not_found(): void
    {
        $this->actingAs($this->ceo())->get("/finance/supply/{$this->supI}")->assertNotFound();
        $this->actingAs($this->incepxionUser())->get("/finance/supply/{$this->supL}")->assertNotFound();
        $this->actingAs($this->ceo())->get("/finance/supply/{$this->supL}")->assertOk();
    }

    public function test_S_A6_6_rows_and_states_stay_in_the_users_company(): void
    {
        $oL = $this->order($this->supL, 'delivered', [['Likha Item', 1, 100, null]]);
        $oI = $this->orderI('delivered', [['Incepxion Item', 1, 100, null]]);
        $this->payment($this->supI, 100);

        $likha = $this->actingAs($this->ceo())->get('/finance/supply')->assertOk();
        $this->assertSame(["order-$oL"], array_values(array_unique(array_column($this->rows($likha), 'record'))));
        $likha->assertDontSee('Incepxion Item');
        $this->assertSame('Unpaid', $this->labelOf($likha, $oL));
        // Even a supplier filter on the other company's supplier shows nothing.
        $this->assertSame([], $this->rows($this->actingAs($this->ceo())->get("/finance/supply?supplier={$this->supI}")->assertOk()));

        $inc = $this->actingAs($this->incepxionUser())->get('/finance/supply')->assertOk();
        $this->assertSame('Paid', $this->labelOf($inc, $oI));
        $inc->assertDontSee('Likha Item');
        // A Likha user cannot mark Incepxion's order delivered.
        $this->actingAs($this->ceo())->post("/finance/supply/orders/$oI/deliver", ['delivered_on' => '2026-11-03'])->assertNotFound();
    }

    public function test_S_A6_7_a_tag_to_another_companys_order_is_ignored(): void
    {
        $oL = $this->order($this->supL, 'delivered', [['Likha Item', 1, 100, null]], ['order_date' => '2026-11-01']);
        $oL2 = $this->order($this->supL, 'delivered', [['Likha Item Two', 1, 100, null]], ['order_date' => '2026-11-02']);
        $oI = $this->orderI('delivered', [['Incepxion Item', 1, 100, null]]);
        // A Likha payment whose tag points at Incepxion's order (written by hand): untagged money of Likha's supplier.
        $pid = $this->payment($this->supL, 100);
        DB::table('supply_payments')->where('id', $pid)->update(['supply_order_id' => $oI]);

        $res = $this->actingAs($this->ceo())->get('/finance/supply')->assertOk();

        $this->assertSame(['Paid', 'Unpaid'], [$this->labelOf($res, $oL), $this->labelOf($res, $oL2)]);
        $pay = collect($this->rows($res))->firstWhere('kind', 'payment');
        $this->assertNull($pay['tag_order_id']);
        $this->assertSame('Unpaid', $this->labelOf($this->actingAs($this->incepxionUser())->get('/finance/supply'), $oI));
        // The payment form still refuses such a tag.
        $this->actingAs($this->ceo())->post('/finance/supply/payments', ['supplier_id' => $this->supL, 'supply_order_id' => $oI, 'amount' => 5, 'paid_date' => '2026-11-05'])
            ->assertSessionHasErrors('supply_order_id');
    }
}
