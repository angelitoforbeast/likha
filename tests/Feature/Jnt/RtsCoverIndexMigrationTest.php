<?php

namespace Tests\Feature\Jnt;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 357: the migration adds from_jnts.rts_flags and idx_from_jnts_rts_cover, does nothing when both are there,
 * and down() removes both (SQLite here; RtsPerfTest runs the same on MySQL with its online ALTERs).
 */
class RtsCoverIndexMigrationTest extends RtsTestCase
{
    protected function runsMigration(): bool
    {
        return false;
    }

    private function indexes(): array
    {
        return collect(DB::select("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'from_jnts'"))->pluck('name')->all();
    }

    public function test_up_adds_the_column_and_index_and_keeps_the_rows_and_old_index(): void
    {
        $this->row('2026-11-10 10:00:00', 'Shop', 'A', '1', 'Problematic RTS', 'x');
        $this->row('2026-11-10 10:00:01', 'Shop', 'A', '1', 'Delivered after detain');
        $this->row('2026-11-10 10:00:02', 'Shop', 'A', '1', null, 'x');

        $this->migration()->up();

        $this->assertTrue(Schema::hasColumn('from_jnts', 'rts_flags'));
        $this->assertContains('idx_from_jnts_rts_cover', $this->indexes());
        $this->assertContains('idx_from_jnts_submission_time', $this->indexes(), 'the old index stays');
        $this->assertSame([1 + 4, 2 + 8, 0], DB::table('from_jnts')->orderBy('id')->pluck('rts_flags')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(3, DB::table('from_jnts')->count());

        // A changed status is reflected without anything writing the column.
        DB::table('from_jnts')->where('id', 3)->update(['status' => 'In Transit']);
        $this->assertSame(1, (int) DB::table('from_jnts')->where('id', 3)->value('rts_flags'));
    }

    public function test_a_second_and_third_up_do_nothing(): void
    {
        $this->migration()->up();
        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(1, count(array_filter($this->indexes(), fn ($n) => $n === 'idx_from_jnts_rts_cover')));
        $this->assertTrue(Schema::hasColumn('from_jnts', 'rts_flags'));
    }

    public function test_down_removes_both_and_up_works_again(): void
    {
        $this->migration()->up();
        $this->migration()->down();

        $this->assertFalse(Schema::hasColumn('from_jnts', 'rts_flags'));
        $this->assertNotContains('idx_from_jnts_rts_cover', $this->indexes());
        $this->assertContains('idx_from_jnts_submission_time', $this->indexes());

        $this->migration()->down();   // nothing left to drop: still fine
        $this->migration()->up();
        $this->assertTrue(Schema::hasColumn('from_jnts', 'rts_flags'));
        $this->assertContains('idx_from_jnts_rts_cover', $this->indexes());
    }

    public function test_through_artisan_migrate_and_rollback(): void
    {
        $this->migrate();
        $this->assertContains('idx_from_jnts_rts_cover', $this->indexes());

        \Illuminate\Support\Facades\Artisan::call('migrate:rollback', ['--path' => self::MIGRATION, '--force' => true]);
        $this->assertFalse(Schema::hasColumn('from_jnts', 'rts_flags'));
        $this->assertNotContains('idx_from_jnts_rts_cover', $this->indexes());
    }
}
