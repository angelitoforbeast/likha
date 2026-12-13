<?php

use App\Support\Company;
use App\Support\PageRows;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368m: the page-level tables carry their company (host_scope VARCHAR(20) NULL; NULL = the server's own company), so
 * two companies that keep the same channel name (a shared channel) keep their own rows for it. Read and written through
 * App\Support\PageRows.
 *
 * A unique key that must allow the same page in two companies gets host_key, the virtual column COALESCE(host_scope, '')
 * (the 368550 / 368630 pattern: a unique index treats NULLs as different, so a plain host_scope in the key would stop
 * guarding today's rows, all NULL).
 *
 * MySQL, per table, one statement per change, each waiting at most 5 s for the table lock, each skipped when done:
 *   1. ADD COLUMN host_scope, ALGORITHM=INSTANT
 *   2. ADD COLUMN host_key (virtual), ALGORITHM=INSTANT (tables with a unique key only)
 *   3. DROP the old unique, ADD the widened unique, ALGORITHM=INPLACE, LOCK=NONE: one ALTER, so the table always has a
 *      unique key. An index build cannot be INSTANT; INPLACE with LOCK=NONE builds it online without copying the table,
 *      and fails instead of copying. The tables are small (notes, snapshots, exclusions, flows).
 *
 * With more than one company on the server (!Company::single()) the NULL rows of a page whose company row names another
 * company (Company::tagOf) are tagged with that company, as spec 368l did for page_item_settings: every company keeps
 * the rows it read by page name before. One company: no row is read or written. The tag runs even when the columns are
 * there and only writes NULL rows, so a run that stopped part way is finished by the next `migrate`, except on a shared
 * channel name (Company::sharedChannel): there a NULL row written after the column came is the server's company's own,
 * so those names are tagged only in the run that adds the column.
 *
 * down() refuses while any row carries a company (dropping the column would give it to the server's company).
 */
return new class extends Migration
{
    /** table => [the page column the tag reads, [old unique, its columns, widened unique] or null] */
    public const TABLES = [
        'page_day_actions' => ['page_key', ['page_day_actions_page_key_ts_date_unique', ['page_key', 'ts_date'], 'page_day_actions_page_day_company_unique']],
        'page_day_action_logs' => ['page_key', null],
        'page_day_claude_actions' => ['page_key', ['page_day_claude_actions_page_key_ts_date_unique', ['page_key', 'ts_date'], 'page_day_claude_actions_page_day_company_unique']],
        'page_day_claude_action_logs' => ['page_key', null],
        'page_day_ceo_actions' => ['page_key', ['page_day_ceo_actions_page_key_ts_date_unique', ['page_key', 'ts_date'], 'page_day_ceo_actions_page_day_company_unique']],
        'page_day_ceo_action_logs' => ['page_key', null],
        'cpp_snapshots' => ['page_name', ['cpp_snap_date_bucket_page_unique', ['snapshot_date', 'snapshot_bucket', 'page_name'], 'cpp_snap_date_bucket_page_company_unique']],
        'supply_excluded_pages' => ['page_name', ['supply_excluded_pages_page_name_unique', ['page_name'], 'supply_excluded_pages_page_company_unique']],
        'conversation_flow_contents' => ['page_name', ['cfc_page_flow_uniq', ['page_name', 'flow_name'], 'cfc_page_flow_company_uniq']],
        'page_settings' => ['page_name', null],
    ];

    /** The id range of one tag UPDATE (tagOtherCompanies). */
    public const ID_STEP = 5000;

    public function up(): void
    {
        $added = [];
        foreach (self::TABLES as $table => [, $unique]) {
            if (!Schema::hasTable($table)) continue;
            $this->shortLockWait(function () use ($table, $unique, &$added) {
                if (!Schema::hasColumn($table, 'host_scope')) {
                    $added[$table] = true;
                    if ($this->mysql()) DB::statement($this->addHostScopeSql($table));
                    else Schema::table($table, fn (Blueprint $b) => $b->string('host_scope', 20)->nullable());
                }
                if ($unique === null) return;
                if (!Schema::hasColumn($table, 'host_key')) {
                    if ($this->mysql()) DB::statement($this->addHostKeySql($table));
                    else Schema::table($table, fn (Blueprint $b) => $b->string('host_key', 20)->virtualAs("coalesce(host_scope, '')"));
                }
                [$old, $cols, $new] = $unique;
                if (!$this->hasIndex($table, $new)) {
                    $drop = $this->hasIndex($table, $old) ? $old : null;
                    if ($this->mysql()) {
                        DB::statement($this->swapUniqueSql($table, $drop, $cols, $new));
                    } else {
                        Schema::table($table, function (Blueprint $b) use ($drop, $cols, $new) {
                            if ($drop !== null) $b->dropUnique($drop);
                            $b->unique([...$cols, 'host_key'], $new);
                        });
                    }
                }
            });
        }
        PageRows::forgetColumns();
        $this->tagOtherCompanies($added);
    }

    /**
     * The NULL rows of another company's page get that company (see the class note). $added: the tables whose column
     * this run added (only there are a shared channel's rows tagged).
     */
    private function tagOtherCompanies(array $added): void
    {
        if (Company::single()) return;
        $default = Company::default();
        foreach (self::TABLES as $table => [$page]) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'host_scope')) continue;
            $byCompany = [];
            foreach (DB::table($table)->whereNull('host_scope')->distinct()->pluck($page) as $name) {
                $co = Company::tagOf((string) $name);
                if ($co === null || $co === $default) continue;
                if (!isset($added[$table]) && Company::sharedChannel((string) $name)) continue;
                $byCompany[$co][] = (string) $name;
            }
            if (!$byCompany) continue;
            // Review fix 6: by primary key ranges of ID_STEP ids, so no UPDATE scans or locks the whole table (cpp_snapshots
            // grows every hour); each statement locks at most ID_STEP rows of the range.
            $maxId = fn () => DB::table($table)->selectRaw('min(id) as lo, max(id) as hi')->first(); // the primary key only
            $ids = $maxId();
            if ($ids === null || $ids->lo === null) continue;
            $lo = (int) $ids->lo;
            $tag = function (int $hi) use ($table, $page, $byCompany, &$lo) {
                for (; $lo <= $hi; $lo += self::ID_STEP) {
                    foreach ($byCompany as $co => $names) {
                        foreach (array_chunk($names, 200) as $chunk) {
                            DB::table($table)->whereBetween('id', [$lo, $lo + self::ID_STEP - 1])->whereNull('host_scope')->whereIn($page, $chunk)
                                ->update(['host_scope' => Company::hostValue($co)]);
                        }
                    }
                }
            };
            $tag((int) $ids->hi);
            // Re-review fix 2: rows an old process inserted while the loop ran (past the max id read first): one more pass.
            $tag((int) ($maxId()->hi ?? 0));
        }
    }

    public function down(): void
    {
        $tagged = [];
        foreach (array_keys(self::TABLES) as $table) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'host_scope')) continue;
            $n = DB::table($table)->whereNotNull('host_scope')->count();
            if ($n > 0) $tagged[] = "{$table} {$n}";
        }
        if ($tagged) {
            throw new \RuntimeException('Rows carry a company in host_scope (' . implode(', ', $tagged) . ' row(s)). Rolling back would drop the column '
                . 'and give them to the server\'s company. Move or remove those rows first; nothing was changed.');
        }
        foreach (self::TABLES as $table => [, $unique]) {
            if (!Schema::hasTable($table)) continue;
            $this->shortLockWait(function () use ($table, $unique) {
                if ($unique !== null) {
                    [$old, $cols, $new] = $unique;
                    if ($this->hasIndex($table, $new)) {
                        if ($this->mysql()) {
                            DB::statement('ALTER TABLE ' . $this->wrap($table) . ' DROP INDEX `' . $new . '`, ADD UNIQUE `' . $old . '` ('
                                . $this->columns($cols) . '), ALGORITHM=INPLACE, LOCK=NONE');
                        } else {
                            Schema::table($table, function (Blueprint $b) use ($old, $cols, $new) {
                                $b->dropUnique($new);
                                $b->unique($cols, $old);
                            });
                        }
                    }
                    if (Schema::hasColumn($table, 'host_key')) {
                        if ($this->mysql()) DB::statement('ALTER TABLE ' . $this->wrap($table) . ' DROP COLUMN `host_key`, ALGORITHM=INPLACE, LOCK=NONE');
                        else Schema::table($table, fn (Blueprint $b) => $b->dropColumn('host_key'));
                    }
                }
                if (Schema::hasColumn($table, 'host_scope')) {
                    if ($this->mysql()) DB::statement('ALTER TABLE ' . $this->wrap($table) . ' DROP COLUMN `host_scope`, ALGORITHM=INSTANT');
                    else Schema::table($table, fn (Blueprint $b) => $b->dropColumn('host_scope'));
                }
            });
        }
        PageRows::forgetColumns();
    }

    /** The MySQL statements. Public for their test. */
    public function addHostScopeSql(string $table): string
    {
        return 'ALTER TABLE ' . $this->wrap($table) . ' ADD COLUMN `host_scope` VARCHAR(20) NULL, ALGORITHM=INSTANT';
    }

    public function addHostKeySql(string $table): string
    {
        return 'ALTER TABLE ' . $this->wrap($table) . " ADD COLUMN `host_key` VARCHAR(20) AS (COALESCE(`host_scope`, '')) VIRTUAL, ALGORITHM=INSTANT";
    }

    public function swapUniqueSql(string $table, ?string $drop, array $cols, string $new): string
    {
        return 'ALTER TABLE ' . $this->wrap($table) . ' ' . ($drop !== null ? 'DROP INDEX `' . $drop . '`, ' : '')
            . 'ADD UNIQUE `' . $new . '` (' . $this->columns([...$cols, 'host_key']) . '), ALGORITHM=INPLACE, LOCK=NONE';
    }

    private function wrap(string $table): string
    {
        return '`' . DB::getTablePrefix() . $table . '`';
    }

    private function columns(array $cols): string
    {
        return implode(', ', array_map(fn ($c) => '`' . $c . '`', $cols));
    }

    private function mysql(): bool
    {
        return DB::getDriverName() === 'mysql';
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))->pluck('name')->map(fn ($n) => strtolower((string) $n))->contains(strtolower($name));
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
