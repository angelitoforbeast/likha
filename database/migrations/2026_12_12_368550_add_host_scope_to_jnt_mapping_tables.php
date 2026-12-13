<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368d amendment C1 (Q1): the J&T sender-name mappings (page_sender_mappings) and the J&T account mappings
 * (page_jnt_mappings) carry their company, the 368a way: host_scope NULL = the server's own company (every row today),
 * nothing is backfilled.
 *
 * page_jnt_mappings has UNIQUE(page). So that two companies can map the same channel name, it becomes
 * UNIQUE(page, host_key), host_key being the virtual column COALESCE(host_scope, '') (as 368200 did for the item tables:
 * a unique index treats NULLs as different, so (page, host_scope) would stop guarding today's rows).
 *
 * MySQL, one statement per change, each waiting at most 5 s for the table lock, each skipped when already done:
 *   1. page_sender_mappings ADD COLUMN host_scope, ALGORITHM=INSTANT
 *   2. page_jnt_mappings    ADD COLUMN host_scope, ALGORITHM=INSTANT
 *   3. page_jnt_mappings    ADD COLUMN host_key (virtual), ALGORITHM=INSTANT
 *   4. page_jnt_mappings    DROP the page unique, ADD UNIQUE (page, host_key), ALGORITHM=INPLACE, LOCK=NONE
 * Each fails instead of copying the table. Both tables are small (one row per page, or page and item).
 */
return new class extends Migration
{
    public const SENDER = 'page_sender_mappings';
    public const ACCOUNT = 'page_jnt_mappings';
    public const OLD_UNIQUE = 'page_jnt_mappings_page_unique';
    public const NEW_UNIQUE = 'page_jnt_mappings_page_company_unique';

    public function up(): void
    {
        $this->shortLockWait(function () {
            foreach ([self::SENDER, self::ACCOUNT] as $t) {
                if (!Schema::hasTable($t) || Schema::hasColumn($t, 'host_scope')) continue;
                if ($this->mysql()) DB::statement($this->addHostScopeSql($t));
                else Schema::table($t, fn (Blueprint $b) => $b->string('host_scope', 20)->nullable());
            }
            if (!Schema::hasTable(self::ACCOUNT)) return;
            if (!Schema::hasColumn(self::ACCOUNT, 'host_key')) {
                if ($this->mysql()) DB::statement($this->addHostKeySql());
                else Schema::table(self::ACCOUNT, fn (Blueprint $b) => $b->string('host_key', 20)->virtualAs("coalesce(host_scope, '')"));
            }
            if (!$this->hasIndex(self::ACCOUNT, self::NEW_UNIQUE)) {
                $old = $this->hasIndex(self::ACCOUNT, self::OLD_UNIQUE) ? self::OLD_UNIQUE : null;
                if ($this->mysql()) {
                    DB::statement($this->swapUniqueSql($old));
                } else {
                    Schema::table(self::ACCOUNT, function (Blueprint $b) use ($old) {
                        if ($old !== null) $b->dropUnique($old);
                        $b->unique(['page', 'host_key'], self::NEW_UNIQUE);
                    });
                }
            }
        });
    }

    public function down(): void
    {
        // MySQL: explicit online statements, so a rollback never copies the table (one statement per change, as up()).
        // Restoring UNIQUE(page) fails if two companies already map the same page name: rows to sort out by hand first.
        if ($this->mysql()) {
            $this->shortLockWait(function () {
                foreach ($this->downSql() as $sql) DB::statement($sql);
            });

            return;
        }
        $this->shortLockWait(function () {
            if (Schema::hasTable(self::ACCOUNT)) {
                if ($this->hasIndex(self::ACCOUNT, self::NEW_UNIQUE)) {
                    Schema::table(self::ACCOUNT, function (Blueprint $b) {
                        $b->dropUnique(self::NEW_UNIQUE);
                        $b->unique('page', self::OLD_UNIQUE);
                    });
                }
                if (Schema::hasColumn(self::ACCOUNT, 'host_key')) Schema::table(self::ACCOUNT, fn (Blueprint $b) => $b->dropColumn('host_key'));
            }
            foreach ([self::SENDER, self::ACCOUNT] as $t) {
                if (Schema::hasTable($t) && Schema::hasColumn($t, 'host_scope')) Schema::table($t, fn (Blueprint $b) => $b->dropColumn('host_scope'));
            }
        });
    }

    /**
     * The MySQL statements of down(), each only when its object is there: the new unique back to UNIQUE(page), then the
     * virtual host_key, then host_scope on both tables. Every one ALGORITHM=INPLACE, LOCK=NONE. Public for its test.
     *
     * @return list<string>
     */
    public function downSql(): array
    {
        $p = DB::getTablePrefix();
        $out = [];
        if (Schema::hasTable(self::ACCOUNT)) {
            if ($this->hasIndex(self::ACCOUNT, self::NEW_UNIQUE)) {
                $out[] = 'ALTER TABLE `' . $p . self::ACCOUNT . '` DROP INDEX `' . self::NEW_UNIQUE . '`, ADD UNIQUE `' . self::OLD_UNIQUE
                    . '` (`page`), ALGORITHM=INPLACE, LOCK=NONE';
            }
            if (Schema::hasColumn(self::ACCOUNT, 'host_key')) {
                $out[] = 'ALTER TABLE `' . $p . self::ACCOUNT . '` DROP COLUMN `host_key`, ALGORITHM=INPLACE, LOCK=NONE';
            }
        }
        foreach ([self::SENDER, self::ACCOUNT] as $t) {
            if (Schema::hasTable($t) && Schema::hasColumn($t, 'host_scope')) {
                $out[] = 'ALTER TABLE `' . $p . $t . '` DROP COLUMN `host_scope`, ALGORITHM=INPLACE, LOCK=NONE';
            }
        }

        return $out;
    }

    /** The MySQL statements. Public for their test. */
    public function addHostScopeSql(string $table): string
    {
        return 'ALTER TABLE `' . DB::getTablePrefix() . $table . '` ADD COLUMN `host_scope` VARCHAR(20) NULL, ALGORITHM=INSTANT';
    }

    public function addHostKeySql(): string
    {
        return 'ALTER TABLE `' . DB::getTablePrefix() . self::ACCOUNT . "` ADD COLUMN `host_key` VARCHAR(20) AS (COALESCE(`host_scope`, '')) VIRTUAL, ALGORITHM=INSTANT";
    }

    public function swapUniqueSql(?string $drop = self::OLD_UNIQUE): string
    {
        return 'ALTER TABLE `' . DB::getTablePrefix() . self::ACCOUNT . '` ' . ($drop !== null ? 'DROP INDEX `' . $drop . '`, ' : '')
            . 'ADD UNIQUE `' . self::NEW_UNIQUE . '` (`page`, `host_key`), ALGORITHM=INPLACE, LOCK=NONE';
    }

    private function mysql(): bool
    {
        return DB::getDriverName() === 'mysql';
    }

    private function hasIndex(string $t, string $name): bool
    {
        return collect(Schema::getIndexes($t))->pluck('name')->map(fn ($n) => strtolower((string) $n))->contains(strtolower($name));
    }

    private function shortLockWait(callable $work): void
    {
        $mysql = $this->mysql();
        $before = $mysql ? (int) (DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS v')->v ?? 31536000) : 0;
        if ($mysql) DB::statement('SET SESSION lock_wait_timeout = 5');
        try {
            $work();
        } finally {
            if ($mysql) DB::statement('SET SESSION lock_wait_timeout = ' . $before);
        }
    }
};
