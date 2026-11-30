<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 335: the two lookups of order_encodes that had no index and read the whole table (small in rows, large in size
 * because of its JSON columns), some of them while a chatbot reply waits: the encodes of a macro_output row and the
 * encodes of a customer, newest first. An InnoDB index ends with the primary key, so one macro_output_id or one psid is
 * already in id order; run_id is not in the second index because it would come before the id. A customer has few rows,
 * so the rows of one flow run are found among them. This alone does not rule out a sort: for a query that also has
 * id < ?, MySQL can combine the index with the primary key and sort whole rows with their JSON (error 1038 when one does
 * not fit the sort buffer).
 *
 * On MySQL each index is built by its own statement, INPLACE with LOCK=NONE, so reads and writes go on while it builds.
 * A short lock_wait_timeout makes a build give up (and the migration fail, to be run again) instead of queueing every
 * order_encodes query behind it while a long transaction holds the table. An index is looked up by its columns, so an
 * equal one is not built twice, and a second run builds only what is missing. The code works without the indexes.
 */
return new class extends Migration
{
    /** Index name => its columns. */
    private const INDEXES = [
        'order_encodes_macro_output_id' => ['macro_output_id'],
        'order_encodes_psid' => ['psid'],
    ];

    public function up(): void
    {
        if (!Schema::hasTable('order_encodes')) return;

        if ($this->mysql()) {
            $this->withShortLockWait(function () {
                foreach (self::INDEXES as $name => $columns) {
                    if (in_array($columns, $this->mysqlIndexes(), true)) continue;
                    DB::statement("CREATE INDEX $name ON order_encodes (" . implode(', ', $columns) . ') ALGORITHM=INPLACE LOCK=NONE');
                }
            });

            return;
        }
        foreach (self::INDEXES as $name => $columns) {
            if (!Schema::hasIndex('order_encodes', $columns)) Schema::table('order_encodes', fn (Blueprint $table) => $table->index($columns, $name));
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('order_encodes')) return;

        if ($this->mysql()) {
            $this->withShortLockWait(function () {
                foreach (array_keys(self::INDEXES) as $name) {
                    if (array_key_exists($name, $this->mysqlIndexes(false))) DB::statement("ALTER TABLE order_encodes DROP INDEX $name, ALGORITHM=INPLACE, LOCK=NONE");
                }
            });

            return;
        }
        foreach (array_keys(self::INDEXES) as $name) {
            if (in_array($name, Schema::getIndexListing('order_encodes'), true)) Schema::table('order_encodes', fn (Blueprint $table) => $table->dropIndex($name));
        }
    }

    private function mysql(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * The indexes of the table, name => columns in order. $usable: only those that can stand in for ours, so not one on
     * a prefix of a column, one the optimizer does not see (MySQL: Visible, MariaDB: Ignored) or a full-text one.
     * @return array<string, array<int, ?string>>
     */
    private function mysqlIndexes(bool $usable = true): array
    {
        $indexes = $skip = [];
        foreach (DB::select('SHOW INDEX FROM order_encodes') as $part) {
            $indexes[$part->Key_name][(int) $part->Seq_in_index - 1] = $part->Column_name;
            if ($part->Sub_part !== null || ($part->Visible ?? 'YES') !== 'YES' || ($part->Ignored ?? 'NO') !== 'NO' || $part->Index_type !== 'BTREE') {
                $skip[$part->Key_name] = true;
            }
        }

        return $usable ? array_diff_key($indexes, $skip) : $indexes;
    }

    /** Runs $fn with lock_wait_timeout = 10 s on this session, then puts the old value back. */
    private function withShortLockWait(callable $fn): void
    {
        $old = (int) (DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS v')->v ?? 31536000);
        DB::statement('SET SESSION lock_wait_timeout = 10');
        try {
            $fn();
        } finally {
            DB::statement('SET SESSION lock_wait_timeout = ' . $old);
        }
    }
};
