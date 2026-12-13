<?php

use App\Support\Company;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368l (i): an item setting (RTS%, promo, comments per page, item, price and date) carries its company (the 368a
 * host_scope pattern: NULL = the server's own company), so two companies with the same page name (a shared channel) keep
 * their own settings. Old rows keep NULL (the server's company).
 *
 * Review fix 1: before this column a company read its settings by page name (spec 368b). On a server with more than one
 * company, a NULL row of another company's page would become the server's company's, so up() tags those rows with the
 * page's company (Company::tagOf, the map the page-name reads used): every company keeps the rows it read before. Rows of
 * the server's pages and of pages without a company row stay NULL. With one company on the server (Company::single(),
 * every production server today) no row is read or written: only the column is added. Tagging was chosen over refusing:
 * a refusal stops `migrate` on the deploy and leaves a hand-written UPDATE on a live table to someone, while the tag is
 * the same rule the reads already applied. The tag runs even when the column is there, so a run that stopped part way
 * is finished by the next `migrate`; it only writes NULL rows, so a second run changes nothing.
 *
 * Review fix 4: down() refuses while a row carries a company (dropping the column would give it to the server's company).
 *
 * MySQL: one `ALTER TABLE page_item_settings ADD COLUMN host_scope VARCHAR(20) NULL, ALGORITHM=INSTANT` (metadata only;
 * it fails instead of copying the table), waiting at most 5 s for the table lock. Skipped when the column is there. The
 * table holds a few thousand rows and is read by page name and date, so no index is added.
 */
return new class extends Migration
{
    public const TABLE = 'page_item_settings';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) return;
        if (!Schema::hasColumn(self::TABLE, 'host_scope')) {
            $this->shortLockWait(function () {
                if (DB::getDriverName() === 'mysql') {
                    DB::statement($this->addSql());
                } else {
                    Schema::table(self::TABLE, fn (Blueprint $t) => $t->string('host_scope', 20)->nullable());
                }
            });
        }
        \App\Models\PageItemSetting::forgetHostColumn();
        $this->tagOtherCompanies();
    }

    /** Review fix 1: the NULL rows of another company's page get that company (see the class note). */
    private function tagOtherCompanies(): void
    {
        if (Company::single()) return;
        $default = Company::default();
        $byCompany = [];
        foreach (DB::table(self::TABLE)->whereNull('host_scope')->distinct()->pluck('page_name') as $name) {
            $co = Company::tagOf((string) $name);
            if ($co === null || $co === $default) continue;
            $byCompany[$co][] = (string) $name;
        }
        foreach ($byCompany as $co => $names) {
            foreach (array_chunk($names, 200) as $chunk) {
                DB::table(self::TABLE)->whereNull('host_scope')->whereIn('page_name', $chunk)->update(['host_scope' => Company::hostValue($co)]);
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE) || !Schema::hasColumn(self::TABLE, 'host_scope')) return;
        $tagged = DB::table(self::TABLE)->whereNotNull('host_scope')->count();
        if ($tagged > 0) {
            throw new \RuntimeException(self::TABLE . ": {$tagged} row(s) carry a company in host_scope. Rolling back would drop the "
                . 'column and give them to the server\'s company. Move or remove those rows first; nothing was changed.');
        }
        $this->shortLockWait(function () {
            if (DB::getDriverName() === 'mysql') {
                DB::statement('ALTER TABLE `' . DB::getTablePrefix() . self::TABLE . '` DROP COLUMN `host_scope`, ALGORITHM=INSTANT');
            } else {
                Schema::table(self::TABLE, fn (Blueprint $t) => $t->dropColumn('host_scope'));
            }
        });
        \App\Models\PageItemSetting::forgetHostColumn();
    }

    /** The MySQL statement. Public for its test. */
    public function addSql(): string
    {
        return 'ALTER TABLE `' . DB::getTablePrefix() . self::TABLE . '` ADD COLUMN `host_scope` VARCHAR(20) NULL, ALGORITHM=INSTANT';
    }

    private function shortLockWait(callable $work): void
    {
        $mysql = DB::getDriverName() === 'mysql';
        $before = $mysql ? (int) (DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS v')->v ?? 31536000) : 0;
        if ($mysql) DB::statement('SET SESSION lock_wait_timeout = 5');
        try {
            $work();
        } finally {
            if ($mysql) DB::statement('SET SESSION lock_wait_timeout = ' . $before);
        }
    }
};
