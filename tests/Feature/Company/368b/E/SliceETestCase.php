<?php

namespace Tests\Feature\Company\SliceE;

use App\Models\AppSetting;
use App\Models\PageSetting;
use App\Models\User;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Item\ItemTestCase;

/**
 * Spec 368b slice E: the /item test database (macro_output, from_jnts, supply, quote, image, category, Nexus tables)
 * plus the company rows. The server's default company is likha; Shop L is a likha page, Shop I and Shop I2 are
 * incepxion pages. The tables get host_scope from the 368 migration.
 */
abstract class SliceETestCase extends ItemTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['company.default' => 'likha', 'company.rows' => true]);
        Artisan::call('migrate', ['--force' => true, '--path' => array_merge([
            'database/migrations/2026_10_17_100000_create_page_settings_table.php',
            'database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php',
            'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
            'database/migrations/2026_12_10_368000_seed_company_rows.php',
            'database/migrations/2025_09_08_134839_create_cogs_table.php',
            'database/migrations/2026_05_04_000001_create_page_item_settings_log_table.php',
            'database/migrations/2026_05_15_140000_add_cogs_ceo_columns_to_page_item_settings_log.php',
            'database/migrations/2026_11_01_100000_add_source_to_page_item_settings_log.php',
            'database/migrations/2026_12_11_368320_create_macro_output_pages_table.php', // spec 368c-5: the orders' company rows
        ], $this->moreMigrations())]);
        // cogs_ceo: its migration copies rows with MySQL SQL; the same columns here.
        Schema::create('cogs_ceo', function (\Illuminate\Database\Schema\Blueprint $t) {
            $t->id();
            $t->date('date');
            $t->string('item_name');
            $t->decimal('unit_cost', 12, 2)->nullable();
            $t->json('history_logs')->nullable();
            $t->timestamps();
            $t->unique(['item_name', 'date'], 'cogs_ceo_item_date_unique');
        });
        $this->moreTables();
        Artisan::call('migrate', ['--force' => true, '--path' => ['database/migrations/2026_12_10_368200_add_host_scope_to_item_and_supply_tables.php']]);
        Company::flush();
    }

    /** Migrations of a test's own tables (they run before the host_scope migration). */
    protected function moreMigrations(): array
    {
        return [];
    }

    /** A test's own tables made by hand (before the host_scope migration). */
    protected function moreTables(): void
    {
    }

    protected function twoCompanies(): void
    {
        foreach (['Shop L' => 'likha', 'Shop I' => 'incepxion', 'Shop I2' => 'incepxion'] as $page => $co) {
            PageSetting::create(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => $co, 'active' => true]);
            \Tests\Feature\Company\ActiveCompanies::activate($co);
        }
        Company::flush();
    }

    /** A user of $co with the role. */
    protected function userOf(string $co, string $role = 'CEO'): User
    {
        $u = $this->user($role, $role . '.' . $co . '.' . uniqid() . '@example.test');
        if ($co !== Company::default()) AppSetting::set(Company::USER_PREFIX . $u->id, $co);
        \Tests\Feature\Company\ActiveCompanies::activate($co);
        Company::flush();

        return $u;
    }

    /** Runs $work as $co (a command, job or service run). */
    protected function as(string $co, callable $work): mixed
    {
        return Company::as($co, $work);
    }

    /** The SQL statements $work sends. */
    protected function sqlOf(callable $work): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $work();
        } finally {
            DB::disableQueryLog();
        }

        return array_map(fn ($q) => $q['query'], DB::getQueryLog());
    }

    protected function hasTable(string $t): bool
    {
        return Schema::hasTable($t);
    }
}
