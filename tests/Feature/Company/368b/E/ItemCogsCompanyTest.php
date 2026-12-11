<?php

namespace Tests\Feature\Company\SliceE;

require_once __DIR__ . '/SliceETestCase.php';

use App\Models\Cogs;
use App\Services\ItemSettingsLog;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Spec 368b slice E: /item/cogs, the item category and quote saves, cogs:sync-from-macro and the COGS edit log. */
class ItemCogsCompanyTest extends SliceETestCase
{
    private function orderOn(string $item, string $page, string $day): void
    {
        DB::table('macro_output')->insert(['ITEM_NAME' => $item, 'PAGE' => $page, 'TIMESTAMP' => "$day 10:15:00", 'STATUS' => 'PROCEED', 'ts_date' => $day]);
    }

    private function fixtures(): void
    {
        $this->twoCompanies();
        $this->orderOn('SOAP', 'Shop L', '2026-12-03');
        $this->orderOn('CREAM', 'Shop I', '2026-12-03');
        Cogs::create(['item_name' => 'SOAP', 'date' => '2026-12-01', 'unit_cost' => 50]);
        $this->as('incepxion', function () {
            Cogs::create(['item_name' => 'SOAP', 'date' => '2026-12-01', 'unit_cost' => 80]);
            Cogs::create(['item_name' => 'CREAM', 'date' => '2026-12-01', 'unit_cost' => 30]);
        });
    }

    public function test_S_368b_1_the_cogs_grid_lists_only_the_users_company_items_and_costs(): void
    {
        $this->fixtures();

        $likha = $this->actingAs($this->userOf('likha'))->getJson('/item/cogs/grid?month=2026-12')->assertOk()->json('rows');
        $this->assertSame(['SOAP'], array_column($likha, 'item_name'));
        $this->assertEquals(50, $likha[0]['prices'][3]);

        $incepxion = $this->actingAs($this->userOf('incepxion'))->getJson('/item/cogs/grid?month=2026-12')->assertOk()->json('rows');
        $this->assertSame(['CREAM'], array_column($incepxion, 'item_name'));
        $this->assertEquals(30, $incepxion[0]['prices'][3]);
    }

    public function test_S_368b_2_a_cogs_cell_of_another_companys_item_cannot_be_set(): void
    {
        $this->fixtures();
        $this->actingAs($this->userOf('incepxion'));

        $this->postJson('/item/cogs/update', ['item_name' => 'SOAP', 'date' => '2026-12-03', 'price' => 99])->assertStatus(422);
        $this->postJson('/item/cogs/update', ['item_name' => 'CREAM', 'date' => '2026-12-03', 'price' => 35])->assertOk();

        $this->assertSame('incepxion', DB::table('cogs')->where('item_name', 'CREAM')->where('date', 'like', '2026-12-03%')->value('host_scope'));
        $this->assertEquals(50, DB::table('cogs')->whereNull('host_scope')->where('item_name', 'SOAP')->value('unit_cost'), 'Likha cost untouched');
        $this->assertSame(['_all@incepxion'], DB::table('page_item_settings_log')->pluck('page_name')->all());
    }

    public function test_S_368b_1_the_cogs_edit_log_rows_stay_with_their_company(): void
    {
        $this->twoCompanies();
        ItemSettingsLog::write(['action' => 'create', 'item_name' => 'SOAP', 'effective_date' => '2026-12-01', 'new_item_value' => 50]);
        $this->as('incepxion', fn () => ItemSettingsLog::write(['action' => 'create', 'item_name' => 'SOAP', 'effective_date' => '2026-12-01', 'new_item_value' => 80]));
        DB::table('page_item_settings_log')->insert([
            ['action' => 'update', 'page_name' => 'Shop L', 'item_name' => 'SOAP', 'effective_date' => '2026-12-01', 'new_rts_pct' => 10],
            ['action' => 'update', 'page_name' => 'Shop I', 'item_name' => 'SOAP', 'effective_date' => '2026-12-01', 'new_rts_pct' => 20],
        ]);

        $read = fn () => ItemSettingsLog::scope(DB::table('page_item_settings_log'))->orderBy('id')->get()
            ->map(fn ($r) => $r->page_name . ':' . (float) ($r->new_item_value ?? $r->new_rts_pct))->all();
        $this->assertSame([':50', 'Shop L:10'], $read());
        $this->assertSame(['_all@incepxion:80', 'Shop I:20'], $this->as('incepxion', $read));
    }

    public function test_S_368b_2_another_companys_category_or_supplier_id_is_refused(): void
    {
        $this->twoCompanies();
        $catI = $this->as('incepxion', fn () => \App\Models\ItemCategory::create(['name' => 'Skin', 'sort_order' => 1])->id);
        $supI = $this->as('incepxion', fn () => \App\Models\Supplier::create(['name' => 'I Supplier'])->id);
        $this->actingAs($this->userOf('likha'));

        $this->postJson('/item/category', ['item_name' => 'SOAP', 'category_id' => $catI])->assertStatus(422)->assertJsonValidationErrors('category_id');
        $this->postJson('/item/quotes', ['item_name' => 'SOAP', 'supplier_id' => $supI, 'price' => 10])->assertStatus(422)->assertJsonValidationErrors('supplier_id');
        $this->assertSame(0, DB::table('item_category_assignments')->count());
        $this->assertSame(0, DB::table('item_supplier_quotes')->count());

        $this->actingAs($this->userOf('incepxion'));
        $this->postJson('/item/category', ['item_name' => 'CREAM', 'category_id' => $catI])->assertOk();
        $this->assertSame('incepxion', DB::table('item_category_assignments')->value('host_scope'));
    }

    public function test_S_368b_3_cogs_sync_runs_for_one_company(): void
    {
        $this->fixtures();
        DB::table('cogs')->delete();
        $this->orderOn('SOAP', 'Shop L', '2026-12-04');
        $this->orderOn('CREAM', 'Shop I2', '2026-12-04');

        Artisan::call('cogs:sync-from-macro', ['--month' => '2026-12', '--company' => 'incepxion']);

        $this->assertSame([['CREAM', 'incepxion'], ['CREAM', 'incepxion']], DB::table('cogs')->orderBy('date')->get()
            ->map(fn ($r) => [$r->item_name, $r->host_scope])->all());
    }

    public function test_S_368b_4_one_company_adds_no_sql(): void
    {
        $plain = DB::table('page_item_settings_log')->toSql();
        $this->assertSame($plain, ItemSettingsLog::scope(DB::table('page_item_settings_log'))->toSql());
        $this->assertSame('', ItemSettingsLog::noPage());
        config(['company.rows' => false]);
        Company::flush();
        $this->assertSame($plain, ItemSettingsLog::scope(DB::table('page_item_settings_log'))->toSql());
    }
}
