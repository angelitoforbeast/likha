<?php

namespace Tests\Feature\Company;

use App\Models\Cogs;
use App\Models\ItemTypeMapping;
use App\Services\Nexus\StockInSync;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** S-368.E: an item belongs to a company; the same item name in two companies is two items with their own COGS and stock. */
class ItemTablesTest extends CompanyTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_10_368200_add_host_scope_to_item_and_supply_tables.php';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2025_09_08_134839_create_cogs_table.php',
            'database/migrations/2026_04_13_000001_create_item_type_mappings_table.php',
            'database/migrations/2026_11_16_100000_create_nexus_stock_ins_table.php',
            self::MIGRATION,
        ]]);
    }

    public function test_S_368_E_same_item_name_in_two_companies_has_its_own_cogs(): void
    {
        $this->twoCompanies();
        Cogs::create(['item_name' => 'SOAP', 'date' => '2026-12-01', 'unit_cost' => 50]);
        Company::as('incepxion', fn () => Cogs::create(['item_name' => 'SOAP', 'date' => '2026-12-01', 'unit_cost' => 80]));

        $this->assertEquals(50, Cogs::where('item_name', 'SOAP')->value('unit_cost'));
        $this->assertEquals(80, Company::as('incepxion', fn () => Cogs::where('item_name', 'SOAP')->value('unit_cost')));
        $this->assertEquals(80, Company::as('incepxion', fn () => Company::table('cogs')->where('item_name', 'SOAP')->value('unit_cost')));
        $this->assertSame([null, 'incepxion'], DB::table('cogs')->orderBy('id')->pluck('host_scope')->all(), 'the default company keeps NULL');
    }

    public function test_S_368_E_the_unique_index_still_guards_one_companys_rows(): void
    {
        DB::table('cogs')->insert(['item_name' => 'SOAP', 'date' => '2026-12-01', 'unit_cost' => 50]);
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('cogs')->insert(['item_name' => 'SOAP', 'date' => '2026-12-01', 'unit_cost' => 60]);
    }

    public function test_S_368_E_a_likha_order_uses_likhas_cost_and_types(): void
    {
        $this->twoCompanies();
        Company::as('incepxion', fn () => ItemTypeMapping::create(['item_type' => 'I-TYPE', 'item_name' => 'SOAP']));
        ItemTypeMapping::create(['item_type' => 'L-TYPE', 'item_name' => 'SOAP']);

        $this->assertSame('L-TYPE', Company::as(Company::ofPage('Shop L'), fn () => ItemTypeMapping::where('item_name', 'SOAP')->value('item_type')));
        $this->assertSame('I-TYPE', Company::as(Company::ofPage('Shop I'), fn () => ItemTypeMapping::where('item_name', 'SOAP')->value('item_type')));
    }

    public function test_S_368_E_stock_in_moves_only_its_companys_stock(): void
    {
        $this->twoCompanies();
        $row = ['stock_date' => '2026-12-01', 'name_key' => 'soap', 'item_name' => 'SOAP', 'stock_in_lots' => 1, 'stock_in_pieces' => 10];
        DB::table(StockInSync::TABLE)->insert($row);
        DB::table(StockInSync::TABLE)->insert(['stock_in_pieces' => 99, 'host_scope' => 'incepxion'] + $row);

        $this->assertSame(10, (int) Company::table(StockInSync::TABLE)->sum('stock_in_pieces'));
        $this->assertSame(99, (int) Company::as('incepxion', fn () => Company::table(StockInSync::TABLE)->sum('stock_in_pieces')));
    }

    public function test_S_368_I_one_company_reads_add_no_sql(): void
    {
        $this->assertSame('select * from "cogs"', Company::table('cogs')->toSql());
        $this->assertSame('select * from "cogs"', Cogs::query()->toSql());
        Cogs::create(['item_name' => 'SOAP', 'date' => '2026-12-01', 'unit_cost' => 50]);
        $this->assertNull(DB::table('cogs')->value('host_scope'));
    }

    public function test_Q2_the_sender_check_lists_a_sender_of_both_companies(): void
    {
        $this->twoCompanies();
        DB::table('page_sender_mappings')->insert([['PAGE' => 'Shop L', 'SENDER_NAME' => 'Shared Sender'], ['PAGE' => 'Shop I', 'SENDER_NAME' => 'shared sender '],
            ['PAGE' => 'Shop I2', 'SENDER_NAME' => 'Only I']]);

        $this->assertSame(1, Artisan::call('company:sender-check'));
        $out = Artisan::output();
        $this->assertStringContainsString('shared sender', $out);
        $this->assertStringNotContainsString('only i', $out);
        $this->assertSame(['Shop L', 'Shop I', 'Shop I2'], Company::as('incepxion', fn () => Company::scope(DB::table('page_sender_mappings'), 'SENDER_NAME', null, 'sender')->orderBy('id')->pluck('PAGE')->all()),
            'a shared sender counts for both companies until the check is clean');
    }

    public function test_the_migration_goes_down_and_up(): void
    {
        Artisan::call('migrate:rollback', ['--path' => [self::MIGRATION]]);
        $this->assertFalse(Schema::hasColumn('cogs', 'host_scope'));
        Artisan::call('migrate', ['--path' => [self::MIGRATION]]);
        $this->assertTrue(Schema::hasColumn('cogs', 'host_key'));
    }
}
