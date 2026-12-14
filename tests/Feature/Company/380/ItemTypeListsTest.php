<?php

namespace Tests\Feature\Company\S380;

use App\Http\Controllers\ItemTypeMappingController;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/** Spec 380 A7: the item-type screens list the item names of the viewer's company's orders only (OrderPages::scope). */
class ItemTypeListsTest extends JntCompanyTestCase
{
    private function seedOrders(): void
    {
        $this->twoCompanies();
        $today = now('Asia/Manila')->toDateString();
        $this->macro('Shop L', ['ITEM_NAME' => 'Soap L', 'ts_date' => $today]);
        $this->macro('Shop I', ['ITEM_NAME' => 'Soap I', 'ts_date' => $today]);
        $this->macro('Shop I2', ['ITEM_NAME' => 'Soap I2', 'ts_date' => $today]);
    }

    public function test_S_380_5_unmapped_item_names_are_the_viewers_company_only(): void
    {
        $this->seedOrders();
        // Orders with a macro_output_pages row follow the row, not the page name: an Incepxion order on Likha's page,
        // a Likha order (NULL = the server's default company) and an 'likha' one on Incepxion's page.
        $row = fn (int $id, ?string $host) => DB::table('macro_output_pages')->insert(['macro_output_id' => $id, 'host_scope' => $host]);
        $row($this->macro('Shop L', ['ITEM_NAME' => 'Cream I']), 'incepxion');
        $row($this->macro('Shop I', ['ITEM_NAME' => 'Cream L']), null);
        $row($this->macro('Shop I2', ['ITEM_NAME' => 'Cream L2']), 'likha');
        $this->signIn('likha');
        $this->assertSame(['Cream L', 'Cream L2', 'Soap L'], \App\Http\Controllers\ItemTypeMappingController::unmapped()->all());
        $this->signIn('incepxion');
        $this->assertSame(['Cream I', 'Soap I', 'Soap I2'], \App\Http\Controllers\ItemTypeMappingController::unmapped()->all());
    }

    public function test_S_380_5_the_inline_item_list_is_the_viewers_company_only(): void
    {
        $this->seedOrders();
        $this->signIn('likha');
        $this->assertSame(['Soap L'], $this->get('/jnt/item-types/inline')->assertOk()->viewData('rows')->pluck('item_name')->values()->all());
        $this->signIn('incepxion');
        $this->assertSame(['Soap I', 'Soap I2'], $this->get('/jnt/item-types/inline')->assertOk()->viewData('rows')->pluck('item_name')->values()->all());
    }

    /**
     * The company's orders are read as two plain parts (OrderPages::scopeParts): its orders with a macro_output_pages
     * row, joined, and its orders with none, by page name. Production: the scope inside an OR (a subquery per order)
     * was 2.8x to 4.5x slower than the statement before this spec.
     */
    public function test_S_380_8_the_unmapped_list_reads_the_companys_orders_as_a_join_and_an_anti_join(): void
    {
        $this->seedOrders();
        $this->signIn('incepxion');
        DB::flushQueryLog();
        DB::enableQueryLog();
        \App\Http\Controllers\ItemTypeMappingController::unmapped();
        $sql = collect(DB::getQueryLog())->pluck('query')->first(fn ($s) => str_contains($s, 'from "macro_output" as "mo"'));
        $this->assertNotNull($sql);
        $this->assertStringContainsString('inner join "macro_output_pages" as "mop" on "mop"."macro_output_id" = "mo"."id"', $sql);
        $this->assertStringContainsString(' union ', $sql);
        $this->assertDoesNotMatchRegularExpression('/\bor \(?(?:not )?exists \(select 1 from "macro_output_pages"/', $sql);
        $this->assertStringNotContainsString('(exists (select 1 from "macro_output_pages"', $sql);
    }

    public function test_S_380_8_the_unmapped_list_is_cached_per_company(): void
    {
        $this->seedOrders();
        $this->signIn('likha');
        $this->assertSame(['Soap L'], ItemTypeMappingController::unmapped()->all());
        $this->signIn('incepxion');
        $this->assertSame(['Soap I', 'Soap I2'], ItemTypeMappingController::unmapped()->all());
        $this->assertNotSame(ItemTypeMappingController::unmappedKey('likha'), ItemTypeMappingController::unmappedKey('incepxion'));
        $this->assertSame(['Soap L'], Cache::get(ItemTypeMappingController::unmappedKey('likha')));
        $this->assertSame(['Soap I', 'Soap I2'], Cache::get(ItemTypeMappingController::unmappedKey('incepxion')));

        // A new order shows when the cache runs out, not before.
        $this->macro('Shop I', ['ITEM_NAME' => 'Soap New']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame(['Soap I', 'Soap I2'], ItemTypeMappingController::unmapped()->all());
        $this->assertFalse(collect(DB::getQueryLog())->contains(fn ($q) => str_contains($q['query'], '"macro_output"')), 'read from the cache');
        $this->travel(ItemTypeMappingController::UNMAPPED_SECONDS + 1)->seconds();
        $this->assertSame(['Soap I', 'Soap I2', 'Soap New'], ItemTypeMappingController::unmapped()->all());
    }

    /** @return array<string, array{0: callable}> each mapping write: create (paste), create and update (one), delete */
    public static function mappingWrites(): array
    {
        return [
            'paste create' => [fn ($t) => $t->post('/jnt/item-types/save', ['bulk_data' => "Soap I\tSoap"])],
            'one create' => [fn ($t) => $t->post('/jnt/item-types/save-one', ['item_name' => 'Soap I', 'item_type' => 'Soap'])],
            'one update' => [function ($t) {
                $t->post('/jnt/item-types/save-one', ['item_name' => 'Other', 'item_type' => 'A']);
                Cache::put(ItemTypeMappingController::unmappedKey('incepxion'), ['stale'], 600);
                $t->post('/jnt/item-types/save-one', ['item_name' => 'Other', 'item_type' => 'B']);
            }],
            'paste update' => [function ($t) {
                $t->post('/jnt/item-types/save', ['bulk_data' => "Other\tA"]);
                Cache::put(ItemTypeMappingController::unmappedKey('incepxion'), ['stale'], 600);
                $t->post('/jnt/item-types/save', ['bulk_data' => "Other\tB"]);
            }],
            'delete' => [function ($t) {
                $t->post('/jnt/item-types/save-one', ['item_name' => 'Other', 'item_type' => 'A']);
                $id = DB::table('item_type_mappings')->where('item_name', 'Other')->value('id');
                Cache::put(ItemTypeMappingController::unmappedKey('incepxion'), ['stale'], 600);
                $t->post('/jnt/item-types/delete/' . $id);
            }],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mappingWrites')]
    public function test_S_380_8_a_mapping_write_clears_the_companys_unmapped_list_only(callable $write): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $this->seedOrders();
        $this->signIn('likha');
        ItemTypeMappingController::unmapped();
        $this->signIn('incepxion');
        ItemTypeMappingController::unmapped();

        $write($this);

        $this->assertNull(Cache::get(ItemTypeMappingController::unmappedKey('incepxion')), 'the writer\'s list is cleared');
        $this->assertSame(['Soap L'], Cache::get(ItemTypeMappingController::unmappedKey('likha')), 'the other company\'s list stays');
    }
}
