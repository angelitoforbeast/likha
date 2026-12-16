<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 405: the index for the saved field keys of the page Check (ChatbotPageCheck::storedKeys), (page_id, key). The
 * check reads DISTINCT page_id, key of the company's pages; with this index that is a loose index scan (one dive per
 * page and key). The only other index, the unique (page_id, psid, key), has every customer between page and key, so
 * DISTINCT key walked all of it (~14.6M rows, up to 434 s).
 *
 * Release: it lives in database/migrations/later/, which a plain `php artisan migrate` does not scan:
 * `php artisan migrate --path=database/migrations/later/2026_12_16_405000_add_page_key_index_to_chatbot_customer_values.php`.
 * The code works without it (the read is then as slow as before, no slower).
 *
 * MySQL builds it INPLACE with LOCK=NONE: inserts and updates go on while it builds (one read of the whole table). If
 * MySQL cannot build it online the statement fails instead of locking. It waits at most 5 s for the table's metadata
 * lock, and an index of this name or with these columns is skipped (rerun-safe).
 */
return new class extends Migration
{
    public const TABLE = 'chatbot_customer_values';
    public const INDEX = 'chatbot_customer_values_page_key_idx';
    public const COLUMNS = ['page_id', 'key'];

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE) || $this->hasIndex()) return;
        match (DB::getDriverName()) {
            'mysql', 'mariadb' => $this->shortLockWait(fn () => DB::statement($this->createSql())),
            'sqlite', 'pgsql' => DB::statement('CREATE INDEX IF NOT EXISTS ' . self::INDEX . ' ON ' . self::TABLE . ' (page_id, "key")'),
            default => null,
        };
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE) || !$this->hasIndex(false)) return;
        match (DB::getDriverName()) {
            'mysql', 'mariadb' => $this->shortLockWait(fn () => DB::statement('ALTER TABLE `' . self::TABLE . '` DROP INDEX `' . self::INDEX . '`, ALGORITHM=INPLACE, LOCK=NONE')),
            'sqlite', 'pgsql' => DB::statement('DROP INDEX IF EXISTS ' . self::INDEX),
            default => null,
        };
    }

    /** The one MySQL statement. Public for its test. */
    public function createSql(): string
    {
        return 'CREATE INDEX `' . self::INDEX . '` ON `' . self::TABLE . '` (`page_id`, `key`) ALGORITHM=INPLACE LOCK=NONE';
    }

    /** An index of this name; with $sameColumns, also one of any name on exactly these columns. */
    private function hasIndex(bool $sameColumns = true): bool
    {
        return collect(Schema::getIndexes(self::TABLE))->contains(fn ($i) => strtolower((string) $i['name']) === strtolower(self::INDEX)
            || ($sameColumns && array_map('strtolower', $i['columns']) === self::COLUMNS));
    }

    private function shortLockWait(callable $work): void
    {
        $before = (int) (DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS v')->v ?? 31536000);
        DB::statement('SET SESSION lock_wait_timeout = 5');
        try {
            $work();
        } finally {
            DB::statement('SET SESSION lock_wait_timeout = ' . $before);
        }
    }
};
