<?php

namespace Tests\Feature\Company;

use App\Http\Controllers\OwnerPrivateController;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Review fix 4: saving an item's COGS copies only that company's missing COGS days to cogs_ceo, as that company's rows. */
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

    private function mirror(string $item): void
    {
        $m = new \ReflectionMethod(OwnerPrivateController::class, 'mirrorMissingCogsToCogsCeo');
        $m->invoke(new OwnerPrivateController(), $item);
    }

    private function ceoRows(): array
    {
        return DB::table('cogs_ceo')->orderBy('id')->get(['date', 'unit_cost', 'host_scope'])
            ->map(fn ($r) => [substr((string) $r->date, 0, 10), (float) $r->unit_cost, $r->host_scope])->all();
    }

    public function test_one_company_copies_as_today(): void
    {
        DB::table('cogs')->insert([['item_name' => 'SOAP', 'date' => '2026-12-01', 'unit_cost' => 50], ['item_name' => 'SOAP', 'date' => '2026-12-02', 'unit_cost' => 55]]);
        DB::table('cogs_ceo')->insert(['item_name' => 'SOAP', 'date' => '2026-12-02', 'unit_cost' => 40]);

        $this->mirror('SOAP');

        $this->assertSame([['2026-12-02', 40.0, null], ['2026-12-01', 50.0, null]], $this->ceoRows(), 'only the missing day; the CEO value is kept');
    }

    public function test_another_company_copies_only_its_own_cogs_as_its_rows(): void
    {
        $this->twoCompanies();
        DB::table('cogs')->insert([
            ['item_name' => 'SOAP', 'date' => '2026-12-01', 'unit_cost' => 50, 'host_scope' => null],
            ['item_name' => 'SOAP', 'date' => '2026-12-01', 'unit_cost' => 80, 'host_scope' => 'incepxion'],
        ]);
        DB::table('cogs_ceo')->insert(['item_name' => 'SOAP', 'date' => '2026-12-01', 'unit_cost' => 45]);

        Company::as('incepxion', fn () => $this->mirror('SOAP'));

        $this->assertSame([['2026-12-01', 45.0, null], ['2026-12-01', 80.0, 'incepxion']], $this->ceoRows(),
            "the default company's CEO row does not block incepxion's day, and likha's cost is not copied");
    }

    public function test_the_default_company_does_not_copy_another_companys_cogs(): void
    {
        $this->twoCompanies();
        DB::table('cogs')->insert(['item_name' => 'SOAP', 'date' => '2026-12-01', 'unit_cost' => 80, 'host_scope' => 'incepxion']);

        $this->mirror('SOAP');

        $this->assertSame([], $this->ceoRows());
    }

    public function test_postgres_conflicts_on_the_company_key(): void
    {
        $m = new \ReflectionMethod(OwnerPrivateController::class, 'mirrorCogsSql');
        $sql = $m->invoke(null, 'pgsql', 'select 1', ['item_name']);
        $this->assertStringContainsString('ON CONFLICT (item_name, date, host_key) DO NOTHING', $sql);
    }
}
