<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 381: the index for the company's AI usage counts on /chatbot/ai-keys (COUNT(*) per gateway and status of the
 * rows with a usage status, kept to the company's page ids), (usage_status, usage_gateway, page_id). The count reads the
 * index alone (it covers the page id filter); the older (usage_status, usage_gateway, id) index has no page id, so with
 * the company filter and without this index the count would read every row of the table.
 *
 * Release: on its own, off-peak, BEFORE the code that scopes the count (spec 381 L38). It lives in
 * database/migrations/later/, which a plain `php artisan migrate` does not scan:
 * `php artisan migrate --path=database/migrations/later/2026_12_15_381000_add_usage_page_index_to_chatbot_ai_requests.php`.
 * The table grows by about 4.7M rows when the Likha history copy reaches it: build it before that copy if possible.
 *
 * MySQL builds it INPLACE with LOCK=NONE: inserts and updates go on while it builds (one read of the whole table). If
 * MySQL cannot build it online the statement fails instead of locking. It waits at most 5 s for the table's metadata
 * lock, and an index that is there is skipped (rerun-safe).
 */
return new class extends Migration
{
    public const TABLE = 'chatbot_ai_requests';
    public const INDEX = 'chatbot_ai_usage_page_idx';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE) || !Schema::hasColumn(self::TABLE, 'usage_status') || $this->hasIndex()) return;
        match (DB::getDriverName()) {
            'mysql' => $this->shortLockWait(fn () => DB::statement($this->createSql())),
            'sqlite', 'pgsql' => DB::statement('CREATE INDEX IF NOT EXISTS ' . self::INDEX . ' ON ' . self::TABLE . ' (usage_status, usage_gateway, page_id)'),
            default => null,
        };
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE) || !$this->hasIndex()) return;
        match (DB::getDriverName()) {
            'mysql' => $this->shortLockWait(fn () => DB::statement('ALTER TABLE `' . self::TABLE . '` DROP INDEX `' . self::INDEX . '`, ALGORITHM=INPLACE, LOCK=NONE')),
            'sqlite', 'pgsql' => DB::statement('DROP INDEX IF EXISTS ' . self::INDEX),
            default => null,
        };
    }

    /** The one MySQL statement. Public for its test. */
    public function createSql(): string
    {
        return 'CREATE INDEX `' . self::INDEX . '` ON `' . self::TABLE . '` (`usage_status`, `usage_gateway`, `page_id`) ALGORITHM=INPLACE LOCK=NONE';
    }

    private function hasIndex(): bool
    {
        return collect(Schema::getIndexes(self::TABLE))->pluck('name')->map(fn ($n) => strtolower((string) $n))->contains(strtolower(self::INDEX));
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
