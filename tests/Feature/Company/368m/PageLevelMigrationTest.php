<?php

namespace Tests\Feature\Company\S368m;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Support\Company;
use App\Support\PageRows;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368m: the page-level tables' host_scope migration. Two companies: up() tags the NULL rows of another company's
 * page (as 368l) and widens the unique keys with host_key; one company: only the columns; down() refuses tagged rows.
 */
class PageLevelMigrationTest extends SliceCTestCase
{
    private const FILE = 'migrations/2026_12_13_368810_add_host_scope_to_page_level_tables.php';

    private function migration(): object
    {
        return require database_path(self::FILE);
    }

    private function note(string $key, array $extra = []): int
    {
        return (int) DB::table('page_day_actions')->insertGetId(['page_key' => $key, 'ts_date' => '2026-12-01', 'comment' => 'c',
            'created_at' => now(), 'updated_at' => now()] + $extra);
    }

    private function snapshot(string $page, array $extra = []): int
    {
        return (int) DB::table('cpp_snapshots')->insertGetId(['snapshot_date' => '2026-12-01', 'snapshot_bucket' => '10AM', 'snapshot_at' => now(),
            'page_name' => $page, 'page_key' => strtolower(str_replace(' ', '', $page)), 'created_at' => now(), 'updated_at' => now()] + $extra);
    }

    public function test_m8_up_on_two_companies_tags_the_other_company_s_pages_and_widens_the_unique_keys(): void
    {
        $this->twoCompanies();
        $m = $this->migration();
        $m->down();
        foreach (array_keys($m::TABLES) as $t) $this->assertFalse(Schema::hasColumn($t, 'host_scope'), $t);
        $l = $this->note('shop l');
        $i = $this->note('shop i');
        $loose = $this->note('unmapped');
        $si = $this->snapshot('Shop I');
        $ex = (int) DB::table('supply_excluded_pages')->insertGetId(['page_name' => 'Shop I2', 'created_at' => now(), 'updated_at' => now()]);
        $ps = (int) DB::table('page_settings')->insertGetId(['page_name' => 'Shop I', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '1',
            'active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $m->up();

        $this->assertSame([$l => null, $i => 'incepxion', $loose => null], DB::table('page_day_actions')->orderBy('id')->pluck('host_scope', 'id')->all());
        $this->assertSame('incepxion', DB::table('cpp_snapshots')->where('id', $si)->value('host_scope'));
        $this->assertSame('incepxion', DB::table('supply_excluded_pages')->where('id', $ex)->value('host_scope'));
        $this->assertSame('incepxion', DB::table('page_settings')->where('id', $ps)->value('host_scope'));
        $this->assertSame([$i], PageRows::table('page_day_actions', 'incepxion')->pluck('id')->all());

        // The widened keys: one row per company, still one per company.
        $this->note('shop l', ['host_scope' => 'incepxion']);
        $this->snapshot('Shop L', ['host_scope' => 'incepxion']);
        $this->snapshot('Shop L');
        try {
            $this->note('shop l');
            $this->fail('a second likha note of the same page and day');
        } catch (\Illuminate\Database\QueryException) {
        }

        // A shared channel tagged to incepxion: its rows from before were incepxion's (tagged in the run that adds the column);
        // a NULL row written after it is likha's own and a later run leaves it.
        $this->pageOf('TELE', 'incepxion');
        \App\Models\AppSetting::set(\App\Services\OrderEncode\OrderChannels::settingKey('likha'), 'tele');
        \App\Models\AppSetting::set(\App\Services\OrderEncode\OrderChannels::settingKey('incepxion'), 'tele');
        Company::flush();
        $this->assertTrue(Company::sharedChannel('TELE'));
        $mine = $this->note('tele');
        $m->up(); // done already: nothing changes
        $this->assertSame('incepxion', DB::table('page_day_actions')->where('id', $i)->value('host_scope'));
        $this->assertNull(DB::table('page_day_actions')->where('id', $mine)->value('host_scope'));
    }

    public function test_m9_up_on_one_company_only_adds_the_columns(): void
    {
        $this->assertTrue(Company::single());
        $m = $this->migration();
        $m->down();
        $a = $this->note('shop l');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $m->up();
        $sql = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $this->assertSame([], array_values(array_filter($sql, fn ($q) => stripos($q, 'update') === 0)), 'no row is written');
        $this->assertNull(DB::table('page_day_actions')->where('id', $a)->value('host_scope'));
        $this->assertTrue(Schema::hasColumn('conversation_flow_contents', 'host_key'));
    }

    public function test_m10_down_refuses_while_a_row_carries_a_company_and_restores_the_old_keys(): void
    {
        $m = $this->migration();
        $i = $this->note('tele', ['host_scope' => 'incepxion']);
        $refused = null;
        try {
            $m->down();
        } catch (\RuntimeException $e) {
            $refused = $e->getMessage();
        }
        $this->assertNotNull($refused);
        $this->assertStringContainsString('page_day_actions 1', $refused);
        $this->assertTrue(Schema::hasColumn('page_day_actions', 'host_scope'));

        DB::table('page_day_actions')->where('id', $i)->delete();
        $m->down();
        $this->assertFalse(Schema::hasColumn('page_day_actions', 'host_scope'));
        $this->note('tele');
        try {
            $this->note('tele');
            $this->fail('the old unique key is back');
        } catch (\Illuminate\Database\QueryException) {
        }
        DB::table('page_day_actions')->delete();
        $m->up();
    }

    public function test_m11_the_mysql_statements(): void
    {
        $m = $this->migration();
        $this->assertSame('ALTER TABLE `cpp_snapshots` ADD COLUMN `host_scope` VARCHAR(20) NULL, ALGORITHM=INSTANT', $m->addHostScopeSql('cpp_snapshots'));
        $this->assertSame("ALTER TABLE `cpp_snapshots` ADD COLUMN `host_key` VARCHAR(20) AS (COALESCE(`host_scope`, '')) VIRTUAL, ALGORITHM=INSTANT", $m->addHostKeySql('cpp_snapshots'));
        $this->assertSame('ALTER TABLE `cpp_snapshots` DROP INDEX `cpp_snap_date_bucket_page_unique`, ADD UNIQUE `cpp_snap_date_bucket_page_company_unique` '
            . '(`snapshot_date`, `snapshot_bucket`, `page_name`, `host_key`), ALGORITHM=INPLACE, LOCK=NONE',
            $m->swapUniqueSql('cpp_snapshots', 'cpp_snap_date_bucket_page_unique', ['snapshot_date', 'snapshot_bucket', 'page_name'], 'cpp_snap_date_bucket_page_company_unique'));
        // Every unique key named is the one the table has (the tests' schema is the migrations').
        foreach ($m::TABLES as $t => [, $unique]) {
            if ($unique === null) continue;
            $this->assertContains(strtolower($unique[2]), collect(Schema::getIndexes($t))->pluck('name')->map(fn ($n) => strtolower($n))->all(), $t);
        }
    }

    /** Review fix 6: the tag UPDATEs go by id ranges (no statement scans and locks the whole table). */
    public function test_m12_the_tag_updates_go_by_id_ranges(): void
    {
        $this->twoCompanies();
        $m = $this->migration();
        $m->down();
        $a = $this->snapshot('Shop I');
        $far = $this->snapshot('Shop I2', ['id' => 50000]);
        $l = $this->snapshot('Shop L', ['snapshot_bucket' => '11AM']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $m->up();
        $updates = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => stripos($q, 'update') === 0));
        DB::disableQueryLog();
        $this->assertNotSame([], $updates);
        foreach ($updates as $q) $this->assertMatchesRegularExpression('/"id" between \? and \?/i', $q);
        $this->assertSame([$a => 'incepxion', $far => 'incepxion', $l => null], DB::table('cpp_snapshots')->orderBy('id')->pluck('host_scope', 'id')->all());
    }

    /** Re-review fix 2: a row inserted while the tag loop runs (past the max id it read) is tagged by one more pass. */
    public function test_m13_rows_inserted_during_the_tag_loop_are_tagged(): void
    {
        $this->twoCompanies();
        $m = $this->migration();
        $m->down();
        $a = $this->snapshot('Shop I');
        $late = null;
        DB::listen(function ($q) use (&$late) {
            if ($late !== null || stripos($q->sql, 'update "cpp_snapshots"') !== 0) return;
            $late = 0;
            $late = (int) DB::table('cpp_snapshots')->insertGetId(['id' => 90000, 'snapshot_date' => '2026-12-02', 'snapshot_bucket' => '10AM',
                'snapshot_at' => now(), 'page_name' => 'Shop I', 'page_key' => 'shopi', 'created_at' => now(), 'updated_at' => now()]);
        });
        $m->up();
        $this->assertSame(90000, $late);
        $this->assertSame([$a => 'incepxion', 90000 => 'incepxion'], DB::table('cpp_snapshots')->orderBy('id')->pluck('host_scope', 'id')->all());
    }
}
