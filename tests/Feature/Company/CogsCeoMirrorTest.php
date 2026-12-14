<?php

namespace Tests\Feature\Company;

use App\Http\Controllers\OwnerPrivateController;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Review fix 4: saving an item's COGS copies only that company's missing COGS days to cogs_ceo, as that company's rows.
 * The statement is MySQL/postgres SQL (on the tests' sqlite it fails and is logged, as before 368), so the tests read
 * the statement the copy sends.
 */
class CogsCeoMirrorTest extends CompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // cogs_ceo first: its create migration copies cogs with MySQL-only SQL when cogs exists.
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_05_15_130000_create_cogs_ceo_table.php']]);
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2025_09_08_134839_create_cogs_table.php',
            'database/migrations/2026_12_10_368200_add_host_scope_to_item_and_supply_tables.php',
        ]]);
    }

    /** The one statement the copy sends for $item (pretend writes the bindings into it). */
    private function mirror(string $item): string
    {
        Company::single(); // the company map is read before, not inside, the pretend
        $m = new \ReflectionMethod(OwnerPrivateController::class, 'mirrorMissingCogsToCogsCeo');
        $log = DB::pretend(fn () => $m->invoke(new OwnerPrivateController(), $item));
        $this->assertCount(1, $log);

        return $log[0]['query'];
    }

    private const INTO = 'INSERT IGNORE INTO cogs_ceo (item_name, date, unit_cost, ';

    public function test_one_company_sends_todays_statement(): void
    {
        $this->assertSame(self::INTO . 'created_at, updated_at) select item_name, date, unit_cost, CURRENT_TIMESTAMP, '
            . "CURRENT_TIMESTAMP from \"cogs\" where \"item_name\" = 'SOAP'", $this->mirror('SOAP'));
    }

    public function test_another_company_copies_only_its_own_cogs_as_its_rows(): void
    {
        $this->twoCompanies();

        $this->assertSame(self::INTO . "host_scope, created_at, updated_at) select item_name, date, unit_cost, 'incepxion', "
            . "CURRENT_TIMESTAMP, CURRENT_TIMESTAMP from \"cogs\" where \"cogs\".\"host_scope\" = 'incepxion' and \"item_name\" = 'SOAP'",
            Company::as('incepxion', fn () => $this->mirror('SOAP')));
    }

    public function test_the_default_company_does_not_copy_another_companys_cogs(): void
    {
        $this->twoCompanies();

        $this->assertSame(self::INTO . 'created_at, updated_at) select item_name, date, unit_cost, CURRENT_TIMESTAMP, '
            . "CURRENT_TIMESTAMP from \"cogs\" where (\"cogs\".\"host_scope\" in ('likha', '') or \"cogs\".\"host_scope\" is null) and \"item_name\" = 'SOAP'",
            $this->mirror('SOAP'), 'its rows keep host_scope NULL');
    }

    public function test_postgres_conflicts_on_the_company_key(): void
    {
        $m = new \ReflectionMethod(OwnerPrivateController::class, 'mirrorCogsSql');
        $sql = $m->invoke(null, 'pgsql', 'select 1', ['item_name']);
        $this->assertStringContainsString('ON CONFLICT (item_name, date, host_key) DO NOTHING', $sql);
    }
}
