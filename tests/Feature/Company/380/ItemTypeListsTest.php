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
        // Where the page name can't tell, the order's macro_output_pages row does: a channel name (no company row) with
        // an Incepxion row and a Likha one (NULL = the server's default company), a name of no company with a Likha
        // row and one with none (no company's, with two companies), and an order with an empty page (the default
        // company's).
        $row = fn (int $id, ?string $host) => DB::table('macro_output_pages')->insert(['macro_output_id' => $id, 'host_scope' => $host]);
        $row($this->macro('TELE 1', ['ITEM_NAME' => 'Cream I']), 'incepxion');
        $row($this->macro('TELE 1', ['ITEM_NAME' => 'Cream L']), null);
        $row($this->macro('Old Page', ['ITEM_NAME' => 'Cream L2']), 'likha');
        $this->macro('Old Page', ['ITEM_NAME' => 'Gone']);
        $this->macro('', ['ITEM_NAME' => 'Blank']);
        $this->signIn('likha');
        $this->assertSame(['Blank', 'Cream L', 'Cream L2', 'Soap L'], \App\Http\Controllers\ItemTypeMappingController::unmapped()->all());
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
     * One pass with no per-order lookup, grouped by page and name; macro_output_pages is read only for the pages whose
     * name can't decide, and only on those pages. Production: any per-order lookup over every order was 2.8x to 4.5x
     * slower than the statement before this spec.
     */
    public function test_S_380_8_the_unmapped_list_reads_every_order_once_without_a_per_order_lookup(): void
    {
        $this->seedOrders();
        $this->macro('TELE 1', ['ITEM_NAME' => 'Cream']);
        $this->signIn('incepxion');
        DB::flushQueryLog();
        DB::enableQueryLog();
        \App\Http\Controllers\ItemTypeMappingController::unmapped();
        $sql = collect(DB::getQueryLog())->pluck('query')->filter(fn ($s) => str_contains($s, '"macro_output" as "mo"'))->values();
        $this->assertCount(2, $sql, $sql->implode("\n"));
        $this->assertStringContainsString('group by "mo"."PAGE", "mo"."ITEM_NAME"', $sql[0]);
        $this->assertStringNotContainsString('macro_output_pages', $sql[0]);
        // The pages the name can't decide: TELE 1 only.
        $this->assertStringContainsString('"mo"."PAGE" in (?)', $sql[1]);
        $this->assertStringContainsString('macro_output_pages', $sql[1]);
    }

    /**
     * A page named with digits only goes into `PAGE IN (…)` as a string: bound as a number, MySQL compares PAGE as a
     * number ("123abc" = 123), can't use the (PAGE, fb_name) index and reads the whole table.
     */
    public function test_S_380_8_a_digit_only_page_name_is_bound_as_a_string(): void
    {
        $this->seedOrders();
        $this->macro('123', ['ITEM_NAME' => 'Cream']); // no company row: read through macro_output_pages
        $this->signIn('incepxion');
        DB::flushQueryLog();
        DB::enableQueryLog();
        \App\Http\Controllers\ItemTypeMappingController::unmapped();
        $tie = collect(DB::getQueryLog())->first(fn ($q) => str_contains($q['query'], '"mo"."PAGE" in (?)'));
        $this->assertNotNull($tie);
        $this->assertContains('123', $tie['bindings']);
        $this->assertNotContains(123, $tie['bindings'], 'an integer binding');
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
