<?php

namespace Tests\Feature\Company\S368l;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Models\PageItemSetting;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368l review fix 1 and 4: the page_item_settings.host_scope migration. Before it, a company read its settings by
 * page name (spec 368b); after it, a NULL row is the server's company's. A server where another company's page already
 * has settings would hand them to the server's company, so up() tags those rows with the page's company. down() refuses
 * while a row carries a company (dropping the column would merge them into the server's company).
 */
class ItemSettingsMigrationTest extends SliceCTestCase
{
    private const FILE = 'migrations/2026_12_13_368710_add_host_scope_to_page_item_settings.php';

    private function migration(): object
    {
        return require database_path(self::FILE);
    }

    private function row(string $page, string $item, array $extra = []): int
    {
        return (int) DB::table('page_item_settings')->insertGetId(['page_name' => $page, 'item_name' => $item, 'effective_date' => '2026-11-01',
            'rts_pct' => 10, 'created_at' => now(), 'updated_at' => now()] + $extra);
    }

    /** host_scope of each row, by id */
    private function hosts(): array
    {
        return DB::table('page_item_settings')->orderBy('id')->pluck('host_scope', 'id')->all();
    }

    public function test_l_i5_up_on_two_companies_tags_the_other_company_s_pages_and_keeps_the_rest_null(): void
    {
        $this->twoCompanies();
        $m = $this->migration();
        $m->down();
        $this->assertFalse(Schema::hasColumn('page_item_settings', 'host_scope'));
        // Before the migration each company reads its rows by page name (368b).
        $l = $this->row('Shop L', 'Item A');
        $i = $this->row('Shop I', 'Item B');
        $i2 = $this->row(' shop i2 ', 'Item C'); // another spelling of an incepxion page
        $loose = $this->row('Unmapped Page', 'Item D');
        $seen = fn (string $co) => PageItemSetting::table($co)->orderBy('id')->pluck('id')->all();
        $before = ['likha' => $seen('likha'), 'incepxion' => $seen('incepxion')];
        $this->assertSame([$i, $i2], $before['incepxion']);

        $m->up();

        $this->assertSame([$l => null, $i => 'incepxion', $i2 => 'incepxion', $loose => null], $this->hosts());
        $this->assertSame($before['incepxion'], $seen('incepxion'), 'incepxion keeps its rows');
        $this->assertNotContains($i, $seen('likha'));
        $this->assertContains($l, $seen('likha'));

        $m->up(); // done already: nothing changes
        $this->assertSame([$l => null, $i => 'incepxion', $i2 => 'incepxion', $loose => null], $this->hosts());
    }

    public function test_l_i6_up_on_one_company_only_adds_the_column(): void
    {
        $this->assertTrue(Company::single());
        $m = $this->migration();
        $m->down();
        $a = $this->row('Shop L', 'Item A');
        $b = $this->row('Shop I', 'Item B');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $m->up();
        $sql = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $this->assertSame([], array_values(array_filter($sql, fn ($q) => stripos($q, 'update') === 0)), 'no row is written');
        $this->assertSame([$a => null, $b => null], $this->hosts());
    }

    public function test_l_i7_down_refuses_while_a_row_carries_a_company(): void
    {
        $this->twoCompanies();
        $m = $this->migration();
        $this->row('Shop L', 'Item A');
        $i = $this->row('Shop I', 'Item B', ['host_scope' => 'incepxion']);
        $refused = null;
        try {
            $m->down();
        } catch (\RuntimeException $e) {
            $refused = $e->getMessage();
        }
        $this->assertNotNull($refused, 'down() dropped the column');
        $this->assertStringContainsString('1 row', $refused);
        $this->assertTrue(Schema::hasColumn('page_item_settings', 'host_scope'));
        $this->assertSame('incepxion', DB::table('page_item_settings')->where('id', $i)->value('host_scope'));

        DB::table('page_item_settings')->where('id', $i)->delete();
        $m->down(); // every row is the server's company's: the column goes
        $this->assertFalse(Schema::hasColumn('page_item_settings', 'host_scope'));
        $m->up();
    }

    /** Review fix 2: whether the column is there is read once, not on every table() / hostColumns() call. */
    public function test_l_i8_the_column_check_is_read_once(): void
    {
        $this->twoCompanies();
        $this->row('Shop I', 'Item B', ['host_scope' => 'incepxion']);
        PageItemSetting::table('incepxion')->count(); // warm the page map
        DB::flushQueryLog();
        DB::enableQueryLog();
        for ($i = 0; $i < 5; $i++) {
            PageItemSetting::table('incepxion')->count();
            PageItemSetting::hostColumns('incepxion');
        }
        $sql = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $schema = array_values(array_filter($sql, fn ($q) => stripos($q, 'pragma') !== false || stripos($q, 'information_schema') !== false));
        $this->assertSame([], $schema, 'no schema query after the first');
        $this->assertCount(5, $sql);
    }
}
