<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368e amendment 1 (choice 3, confirmed): two companies may list the same allowed IP (a shared office), and spec 372
 * moves a company's IPs in. allowed_ips has UNIQUE(ip_address); it becomes UNIQUE(ip_address, host_key), host_key being
 * the virtual column COALESCE(host_scope, '') (the 368550 pattern: a unique index treats NULLs as different, so
 * (ip_address, host_scope) would stop guarding today's rows, all NULL). The login gate reads by that index.
 *
 * MySQL, one statement per change, each waiting at most 5 s for the table lock, each skipped when already done:
 *   1. ADD COLUMN host_key (virtual), ALGORITHM=INSTANT
 *   2. DROP the ip_address unique, ADD UNIQUE (ip_address, host_key), ALGORITHM=INPLACE, LOCK=NONE: one ALTER, so the
 *      table always has a unique key
 * Each fails instead of copying the table. The table is small (a few rows). Needs 368620 (host_scope) first.
 */
return new class extends Migration
{
    public const TABLE = 'allowed_ips';
    public const OLD_UNIQUE = 'allowed_ips_ip_address_unique';
    public const NEW_UNIQUE = 'allowed_ips_ip_company_unique';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE) || !Schema::hasColumn(self::TABLE, 'host_scope')) return;
        $this->shortLockWait(function () {
            if (!Schema::hasColumn(self::TABLE, 'host_key')) {
                if ($this->mysql()) DB::statement($this->addHostKeySql());
                else Schema::table(self::TABLE, fn (Blueprint $b) => $b->string('host_key', 20)->virtualAs("coalesce(host_scope, '')"));
            }
            if (!$this->hasIndex(self::NEW_UNIQUE)) {
                $old = $this->hasIndex(self::OLD_UNIQUE) ? self::OLD_UNIQUE : null;
                if ($this->mysql()) {
                    DB::statement($this->swapUniqueSql($old));
                } else {
                    Schema::table(self::TABLE, function (Blueprint $b) use ($old) {
                        if ($old !== null) $b->dropUnique($old);
                        $b->unique(['ip_address', 'host_key'], self::NEW_UNIQUE);
                    });
                }
            }
        });
    }

    public function down(): void
    {
        // MySQL: explicit online statements, so a rollback never copies the table. Restoring UNIQUE(ip_address) fails if
        // two companies already list the same IP: rows to sort out by hand first.
        if ($this->mysql()) {
            $this->shortLockWait(function () {
                foreach ($this->downSql() as $sql) DB::statement($sql);
            });

            return;
        }
        if (!Schema::hasTable(self::TABLE)) return;
        $this->shortLockWait(function () {
            if ($this->hasIndex(self::NEW_UNIQUE)) {
                Schema::table(self::TABLE, function (Blueprint $b) {
                    $b->dropUnique(self::NEW_UNIQUE);
                    $b->unique('ip_address', self::OLD_UNIQUE);
                });
            }
            if (Schema::hasColumn(self::TABLE, 'host_key')) Schema::table(self::TABLE, fn (Blueprint $b) => $b->dropColumn('host_key'));
        });
    }

    /**
     * The MySQL statements of down(), each only when its object is there: the new unique back to UNIQUE(ip_address) in one
     * ALTER, then the virtual host_key. Both ALGORITHM=INPLACE, LOCK=NONE. Public for its test.
     *
     * @return list<string>
     */
    public function downSql(): array
    {
        if (!Schema::hasTable(self::TABLE)) return [];
        $t = '`' . DB::getTablePrefix() . self::TABLE . '`';
        $out = [];
        if ($this->hasIndex(self::NEW_UNIQUE)) {
            $out[] = 'ALTER TABLE ' . $t . ' DROP INDEX `' . self::NEW_UNIQUE . '`, ADD UNIQUE `' . self::OLD_UNIQUE
                . '` (`ip_address`), ALGORITHM=INPLACE, LOCK=NONE';
        }
        if (Schema::hasColumn(self::TABLE, 'host_key')) {
            $out[] = 'ALTER TABLE ' . $t . ' DROP COLUMN `host_key`, ALGORITHM=INPLACE, LOCK=NONE';
        }

        return $out;
    }

    /** The MySQL statements. Public for their test. */
    public function addHostKeySql(): string
    {
        return 'ALTER TABLE `' . DB::getTablePrefix() . self::TABLE . "` ADD COLUMN `host_key` VARCHAR(20) AS (COALESCE(`host_scope`, '')) VIRTUAL, ALGORITHM=INSTANT";
    }

    public function swapUniqueSql(?string $drop = self::OLD_UNIQUE): string
    {
        return 'ALTER TABLE `' . DB::getTablePrefix() . self::TABLE . '` ' . ($drop !== null ? 'DROP INDEX `' . $drop . '`, ' : '')
            . 'ADD UNIQUE `' . self::NEW_UNIQUE . '` (`ip_address`, `host_key`), ALGORITHM=INPLACE, LOCK=NONE';
    }

    private function mysql(): bool
    {
        return DB::getDriverName() === 'mysql';
    }

    private function hasIndex(string $name): bool
    {
        return collect(Schema::getIndexes(self::TABLE))->pluck('name')->map(fn ($n) => strtolower((string) $n))->contains(strtolower($name));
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
