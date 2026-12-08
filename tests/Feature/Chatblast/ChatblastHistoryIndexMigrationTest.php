<?php

namespace Tests\Feature\Chatblast;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 362's migration on SQLite: up adds the two History indexes, a second up does nothing, down removes only
 * them, and up works again. The MySQL path (online ALTER, lock wait, an index of another name on the same columns)
 * runs in ChatblastHistoryPerfTest.
 */
class ChatblastHistoryIndexMigrationTest extends ChatblastTestCase
{
    public const MIGRATION = 'database/migrations/2026_12_08_362000_add_status_date_indexes_to_botcake_messages.php';

    private const NAMES = ['botcake_messages_history_sent_index', 'botcake_messages_history_updated_index'];

    private function indexes(): array
    {
        return collect(DB::select("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'botcake_messages'"))->pluck('name')->sort()->values()->all();
    }

    private function columnsOf(string $index): array
    {
        return collect(DB::select("PRAGMA index_info('$index')"))->sortBy('seqno')->pluck('name')->all();
    }

    public function test_up_is_idempotent_and_down_removes_only_its_indexes(): void
    {
        $m = require base_path(self::MIGRATION);
        $before = $this->indexes();
        foreach (self::NAMES as $name) $this->assertNotContains($name, $before);

        $m->up();
        $this->assertSame(['status', 'sent_at', 'id', 'kind', 'page_name'], $this->columnsOf(self::NAMES[0]));
        $this->assertSame(['status', 'updated_at', 'id', 'kind', 'page_name'], $this->columnsOf(self::NAMES[1]));
        $after = $this->indexes();
        $this->assertSame(array_values(array_diff($after, self::NAMES)), $before, 'no other index changes');

        $m->up();
        $this->assertSame($after, $this->indexes(), 'a second up does nothing');

        $m->down();
        $this->assertSame($before, $this->indexes(), 'down drops the two indexes and nothing else');
        $m->down();
        $this->assertSame($before, $this->indexes(), 'a second down is fine');

        $m->up();
        $this->assertSame($after, $this->indexes());
    }

    public function test_without_the_table_it_does_nothing(): void
    {
        Schema::drop('botcake_messages');
        $m = require base_path(self::MIGRATION);
        $m->up();
        $m->down();
        $this->assertFalse(Schema::hasTable('botcake_messages'));
    }
}
