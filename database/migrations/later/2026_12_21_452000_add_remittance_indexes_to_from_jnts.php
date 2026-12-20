<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 452: /jnt/remittance reads its company's rows of the range from an index, with no row lookups.
 *
 * Today the "delivered" read walks idx_from_jnts_signingtime by date for every company's rows of the range and looks up
 * each full row for host_scope, status, cod and total_shipping_cost; "picked" and the shipping-fee check walk
 * idx_from_jnts_rts_cover by date and look up each row for host_scope and total_shipping_cost. Two indexes hold exactly
 * what the three reads use, company first, so each read is a range of the company's rows of the range:
 *
 * - idx_from_jnts_remit_signed (host_scope, signingtime, status, cod, total_shipping_cost): the delivered read.
 *   Key limit check: host_scope VARCHAR(20) utf8mb4 80 + DATETIME 5 + status and cod VARCHAR(255) utf8mb4 1020 each +
 *   DECIMAL(10,2) 5 = 2130 bytes, under InnoDB's 3072. The 1020 bytes are the most a value may take; an index entry
 *   stores each VARCHAR at its real length (a status like "Delivered", a COD like "1,250.00"), so an entry is about
 *   50-60 bytes with the primary key and the record header.
 * - idx_from_jnts_remit_picked (host_scope, submission_time, total_shipping_cost): picked and the shipping-fee groups.
 *   90 bytes at most; about 35-40 bytes an entry.
 *
 * The server's default company's scope (host_scope IN (co, '') OR host_scope IS NULL) is three equality ranges on the
 * first column, each with the date range on the second (MySQL 8.0 EXPLAIN: "Covering index range scan ... over
 * (host_scope = NULL AND signingtime range) OR (host_scope = '' AND ...) OR (host_scope = '<co>' AND ...)"), so spec
 * 409's host_default column is not needed. host_default = 0 would also mix the default company's own-token rows with
 * another company's rows in one range; host_scope keeps each company to its own rows.
 *
 * Release: it lives in database/migrations/later/, which a plain `php artisan migrate` does not scan:
 * `php artisan migrate --path=database/migrations/later/2026_12_21_452000_add_remittance_indexes_to_from_jnts.php`.
 * The page works without it: it reads as before (JntRemittanceController names an index only when it is there).
 *
 * On MySQL each index is built INPLACE with LOCK=NONE (one read of the table; uploads and track syncs write meanwhile).
 * If MySQL can't build it online it fails instead of locking. It waits at most 10 s for the table's metadata lock. Each
 * index is checked in information_schema by name first, so a second run finishes what the first did not and a third
 * does nothing. Before each build the live column types are checked: a column that is not the expected kind, or a key
 * over 3072 bytes, stops the migration with the reason instead of a bare MySQL error or a quiet prefix index.
 */
return new class extends Migration
{
    public const TABLE = 'from_jnts';

    /** index => its columns, in order. */
    public const INDEXES = [
        'idx_from_jnts_remit_signed' => ['host_scope', 'signingtime', 'status', 'cod', 'total_shipping_cost'],
        'idx_from_jnts_remit_picked' => ['host_scope', 'submission_time', 'total_shipping_cost'],
    ];

    public const KEY_LIMIT = 3072;

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) return;
        foreach (array_unique(array_merge(...array_values(self::INDEXES))) as $c) {
            if (!Schema::hasColumn(self::TABLE, $c)) return;
        }

        match (DB::getDriverName()) {
            'mysql', 'mariadb' => $this->withShortLockWait(function () {
                foreach (self::INDEXES as $name => $columns) {
                    if ($this->mysqlIndexExists($name)) continue;
                    self::keyBytes($name, $this->liveColumns($columns));
                    DB::statement($this->createSql($name));
                }
            }),
            'sqlite' => array_map(
                fn ($name) => DB::statement('CREATE INDEX IF NOT EXISTS ' . $name . ' ON ' . self::TABLE . ' (' . implode(', ', self::INDEXES[$name]) . ')'),
                array_keys(self::INDEXES)
            ),
            // Other drivers: no index; the page reads as before.
            default => null,
        };
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) return;

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->withShortLockWait(function () {
                foreach (array_keys(self::INDEXES) as $name) {
                    if ($this->mysqlIndexExists($name)) DB::statement('ALTER TABLE `' . self::TABLE . '` DROP INDEX `' . $name . '`, ALGORITHM=INPLACE, LOCK=NONE');
                }
            });

            return;
        }
        if (DB::getDriverName() === 'sqlite') {
            foreach (array_keys(self::INDEXES) as $name) DB::statement('DROP INDEX IF EXISTS ' . $name);
        }
    }

    /** The MySQL statement that builds $name. Public for its test. */
    public function createSql(string $name): string
    {
        return 'CREATE INDEX `' . $name . '` ON `' . self::TABLE . '` (`' . implode('`, `', self::INDEXES[$name]) . '`) ALGORITHM=INPLACE LOCK=NONE';
    }

    /**
     * The most bytes a key of $name takes, from the live column types ($cols: name => {type, bytes, fsp, precision,
     * scale}, as information_schema.COLUMNS gives them). Throws with the reason when a column is missing, is not the kind
     * the index can hold whole (VARCHAR/CHAR, DATETIME, DECIMAL), or the key is over 3072 bytes. Public for its test.
     *
     * @param array<string, object|null> $cols
     */
    public static function keyBytes(string $name, array $cols): int
    {
        $total = 0;
        foreach (self::INDEXES[$name] as $column) {
            $c = $cols[$column] ?? null;
            if ($c === null) throw new RuntimeException("from_jnts.$column is missing: $name not added.");
            $type = strtolower((string) ($c->type ?? ''));
            $total += match ($type) {
                'varchar', 'char' => (int) $c->bytes,
                'datetime' => 5 + intdiv((int) ($c->fsp ?? 0) + 1, 2),
                'decimal' => self::decimalBytes((int) ($c->precision ?? 0), (int) ($c->scale ?? 0)),
                default => throw new RuntimeException("from_jnts.$column is '$type'; the index needs its whole value: $name not added."),
            };
        }
        if ($total > self::KEY_LIMIT) {
            throw new RuntimeException("$name would be $total bytes, over InnoDB's " . self::KEY_LIMIT . '-byte key limit: not added.');
        }

        return $total;
    }

    /** MySQL's stored size of DECIMAL(p, s): 4 bytes per 9 digits on each side of the point, fewer for the rest. */
    private static function decimalBytes(int $precision, int $scale): int
    {
        $part = fn (int $digits) => intdiv($digits, 9) * 4 + [0, 1, 1, 2, 2, 3, 3, 4, 4, 4][$digits % 9];

        return $part($precision - $scale) + $part($scale);
    }

    /** @param list<string> $columns @return array<string, object> the live types of $columns, by lower-case name */
    private function liveColumns(array $columns): array
    {
        return collect(DB::select(
            'SELECT COLUMN_NAME AS name, DATA_TYPE AS type, CHARACTER_OCTET_LENGTH AS bytes, DATETIME_PRECISION AS fsp,
                    NUMERIC_PRECISION AS `precision`, NUMERIC_SCALE AS scale
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN (' . implode(', ', array_fill(0, count($columns), '?')) . ')',
            [self::TABLE, ...$columns]
        ))->keyBy(fn ($c) => strtolower($c->name))->all();
    }

    private function mysqlIndexExists(string $name): bool
    {
        return (bool) DB::selectOne(
            'SELECT 1 AS x FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [self::TABLE, $name]
        );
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
