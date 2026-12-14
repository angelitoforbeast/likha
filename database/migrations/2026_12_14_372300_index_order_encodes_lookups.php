<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 372t: order_encodes had no index for its per-order lookups, so each one scanned the whole table (about 525k rows,
 * the top CPU consumer on production at peak). Two indexes:
 *
 * - order_encodes_macro_mode_id (macro_output_id, mode, id): the lookups of one macro_output row's encodes
 *   (AstraEncoder::lineInput, FlowEncode::orderFor / inFlight, AddressQuestion::ask, Conversation::base). With mode
 *   given, the entries are in id order, so ORDER BY id DESC LIMIT n reads the newest ones backwards, with no sort.
 * - order_encodes_psid_mode_id (psid, mode, id): one customer's encodes (FlowHook::hasNode, FlowHook::sheetDone,
 *   Conversation::prior, LiveFeed::encodes). psid is one customer of one page, so it narrows to a few rows; the only
 *   other index these could use, (page, created_at), still reads every order of the page.
 *
 * On MySQL both are added in one ALTER (one pass over the table), INPLACE with LOCK=NONE, so inserts and updates go on
 * while it builds; if MySQL cannot build it online it fails instead of locking. lock_wait_timeout is 5 s on this
 * session, so the ALTER gives up (the migration fails, to be run again) instead of queueing every order_encodes query
 * behind it while a long query holds the table's metadata lock. An index of this name, or of any name with the same
 * columns in the same order, is skipped. The live column types are checked first: a TEXT column stops the migration
 * with the reason. On SQLite (tests) the Schema builder adds them. down() drops only the indexes of these names.
 */
return new class extends Migration
{
    private const TABLE = 'order_encodes';

    /** index name => columns */
    private const INDEXES = [
        'order_encodes_macro_mode_id' => ['macro_output_id', 'mode', 'id'],
        'order_encodes_psid_mode_id' => ['psid', 'mode', 'id'],
    ];

    private const KEY_LIMIT = 3072;

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) return;

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->withShortLockWait(function () {
                $add = [];
                foreach (self::INDEXES as $name => $cols) {
                    if ($this->mysqlIndexExists($name) || $this->mysqlIndexWithColumns($cols)) continue;
                    $this->assertKeyFits($name, $cols);
                    $add[] = "ADD INDEX $name (" . implode(', ', $cols) . ')';
                }
                if ($add) DB::statement('ALTER TABLE ' . self::TABLE . ' ' . implode(', ', $add) . ', ALGORITHM=INPLACE, LOCK=NONE');
            });

            return;
        }

        foreach (self::INDEXES as $name => $cols) {
            if (Schema::hasIndex(self::TABLE, $name) || Schema::hasIndex(self::TABLE, $cols)) continue;
            Schema::table(self::TABLE, fn (Blueprint $t) => $t->index($cols, $name));
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) return;

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->withShortLockWait(function () {
                $drop = array_values(array_filter(array_keys(self::INDEXES), fn ($name) => $this->mysqlIndexExists($name)));
                if ($drop) DB::statement('ALTER TABLE ' . self::TABLE . ' ' . implode(', ', array_map(fn ($n) => "DROP INDEX $n", $drop)) . ', ALGORITHM=INPLACE, LOCK=NONE');
            });

            return;
        }

        foreach (array_keys(self::INDEXES) as $name) {
            if (Schema::hasIndex(self::TABLE, $name)) Schema::table(self::TABLE, fn (Blueprint $t) => $t->dropIndex($name));
        }
    }

    private function mysqlIndexExists(string $name): bool
    {
        return (bool) DB::selectOne(
            'SELECT 1 AS x FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [self::TABLE, $name]
        );
    }

    /** True when some index (any name) has exactly $cols, in order, each whole (no prefix). */
    private function mysqlIndexWithColumns(array $cols): bool
    {
        $rows = DB::select(
            'SELECT INDEX_NAME AS name, SEQ_IN_INDEX AS seq, COLUMN_NAME AS col, SUB_PART AS sub
               FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [self::TABLE]
        );
        $byIndex = [];
        foreach ($rows as $r) $byIndex[$r->name][(int) $r->seq] = $r->sub === null ? strtolower((string) $r->col) : null;
        foreach ($byIndex as $parts) {
            ksort($parts);
            if (array_values($parts) === $cols) return true;
        }

        return false;
    }

    /** The live column types, not the ones in the migrations: a TEXT column or a key over 3072 bytes stops with the reason. */
    private function assertKeyFits(string $name, array $cols): void
    {
        $info = collect(DB::select(
            'SELECT COLUMN_NAME AS name, DATA_TYPE AS type, CHARACTER_OCTET_LENGTH AS bytes
               FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [self::TABLE]
        ))->keyBy(fn ($c) => strtolower($c->name));

        $total = 0;
        foreach ($cols as $col) {
            $c = $info[$col] ?? null;
            $type = strtolower((string) ($c->type ?? ''));
            $total += match (true) {
                in_array($type, ['varchar', 'char'], true) => (int) $c->bytes + 2,
                $type === 'bigint' => 8,
                $type === 'int' => 4,
                default => throw new RuntimeException(self::TABLE . ".$col is '$type'; $name needs its whole value: not added."),
            };
        }
        if ($total > self::KEY_LIMIT) {
            throw new RuntimeException("$name would be $total bytes, over InnoDB's " . self::KEY_LIMIT . '-byte key limit: not added.');
        }
    }

    /** Runs $fn with lock_wait_timeout = 5 s on this session, then puts the old value back. */
    private function withShortLockWait(callable $fn): void
    {
        $old = (int) (DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS v')->v ?? 31536000);
        DB::statement('SET SESSION lock_wait_timeout = 5');
        try {
            $fn();
        } finally {
            DB::statement('SET SESSION lock_wait_timeout = ' . $old);
        }
    }
};
