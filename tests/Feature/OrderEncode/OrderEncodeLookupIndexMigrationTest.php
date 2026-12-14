<?php

namespace Tests\Feature\OrderEncode;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 372t's migration on SQLite: up adds the two per-order lookup indexes on order_encodes, a second up does
 * nothing, down removes only them, and up works again. An index of another name on the same columns is kept and not
 * duplicated.
 */
class OrderEncodeLookupIndexMigrationTest extends OrderEncodeTestCase
{
    public const MIGRATION = 'database/migrations/2026_12_14_372300_index_order_encodes_lookups.php';

    private const NAMES = ['order_encodes_macro_mode_id', 'order_encodes_psid_mode_id'];

    private function indexes(): array
    {
        return collect(DB::select("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'order_encodes'"))->pluck('name')->sort()->values()->all();
    }

    private function columnsOf(string $index): array
    {
        return collect(DB::select("PRAGMA index_info('$index')"))->sortBy('seqno')->pluck('name')->all();
    }

    public function test_up_adds_the_indexes_a_rerun_is_a_no_op_and_down_removes_only_them(): void
    {
        $m = require base_path(self::MIGRATION);
        $before = $this->indexes();
        foreach (self::NAMES as $name) $this->assertNotContains($name, $before);

        $m->up();
        $this->assertSame(['macro_output_id', 'mode', 'id'], $this->columnsOf(self::NAMES[0]));
        $this->assertSame(['psid', 'mode', 'id'], $this->columnsOf(self::NAMES[1]));
        $after = $this->indexes();
        $this->assertSame($before, array_values(array_diff($after, self::NAMES)), 'no other index changes');

        $m->up();
        $this->assertSame($after, $this->indexes(), 'a second up does nothing');

        $m->down();
        $this->assertSame($before, $this->indexes(), 'down drops the two indexes and nothing else');
        $m->down();
        $this->assertSame($before, $this->indexes(), 'a second down is fine');

        $m->up();
        $this->assertSame($after, $this->indexes());
    }

    public function test_an_index_on_the_same_columns_under_another_name_is_not_duplicated(): void
    {
        DB::statement('CREATE INDEX hand_made_macro ON order_encodes (macro_output_id, mode, id)');
        $m = require base_path(self::MIGRATION);
        $m->up();
        $this->assertNotContains(self::NAMES[0], $this->indexes());
        $this->assertContains(self::NAMES[1], $this->indexes());

        $m->down();
        $this->assertContains('hand_made_macro', $this->indexes(), 'down leaves an index it did not add');
        $this->assertNotContains(self::NAMES[1], $this->indexes());
    }

    public function test_without_the_table_it_does_nothing(): void
    {
        Schema::drop('order_encodes');
        $m = require base_path(self::MIGRATION);
        $m->up();
        $m->down();
        $this->assertFalse(Schema::hasTable('order_encodes'));
    }
}
