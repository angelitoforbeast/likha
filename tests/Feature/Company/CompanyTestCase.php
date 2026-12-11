<?php

namespace Tests\Feature\Company;

use App\Models\AppSetting;
use App\Models\PageSetting;
use App\Support\Company;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Spec 368: a database with the company rows (page_settings, app_settings, page_sender_mappings). */
abstract class CompanyTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['company.default' => 'likha', 'company.rows' => true]);
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_04_10_000003_create_app_settings_table.php',
            'database/migrations/2026_10_17_100000_create_page_settings_table.php',
            'database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php',
            'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
            'database/migrations/2026_12_10_368000_seed_company_rows.php',
        ]]);
        if (!Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $t) {
                $t->id();
                $t->string('name')->nullable();
                $t->string('email')->nullable();
                $t->string('password')->nullable();
                $t->string('role')->nullable();
                $t->rememberToken();
                $t->timestamps();
            });
        }
        if (!Schema::hasTable('page_sender_mappings')) {
            Schema::create('page_sender_mappings', function (Blueprint $t) {
                $t->id();
                $t->string('PAGE');
                $t->string('SENDER_NAME');
                $t->string('item_name')->nullable();
                $t->string('host_scope', 20)->nullable(); // spec 368d amendment C1 (migration 368550)
                $t->timestamps();
            });
        }
        Company::flush();
    }

    protected function pageOf(string $page, string $co): void
    {
        \Tests\Feature\Company\ActiveCompanies::activate($co);
        PageSetting::create(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => $co, 'active' => true]);
    }

    protected function pageId(string $page, string $id): void
    {
        PageSetting::create(['page_name' => $page, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $id, 'active' => true]);
    }

    protected function userOf(int $id, string $co): void
    {
        \Tests\Feature\Company\ActiveCompanies::activate($co);
        AppSetting::set(Company::USER_PREFIX . $id, $co);
    }

    /** A company row (spec 368-1): company.<slug>.<field>, e.g. a third company by rows only. */
    protected function companyRow(string $slug, string $field, string $value): void
    {
        \Illuminate\Support\Facades\DB::table('app_settings')->updateOrInsert(['key' => "company.{$slug}.{$field}"], ['value' => $value]);
        Company::flush();
    }

    /** A company's own config value (secrets encrypted, as company:import-env writes them). */
    protected function credential(string $co, string $key, string $value): void
    {
        $stored = \App\Support\CompanyConfig::secret($key) ? \Illuminate\Support\Facades\Crypt::encryptString($value) : $value;
        \Illuminate\Support\Facades\DB::table('app_settings')->updateOrInsert(['key' => \App\Support\CompanyConfig::rowKey($key, $co)], ['value' => $stored]);
        Company::flush();
    }

    /** Two companies in one database: the server's default is likha; Shop I and Shop I2 are incepxion pages. */
    protected function twoCompanies(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->pageOf('Shop I', 'incepxion');
        $this->pageOf('Shop I2', 'incepxion');
    }
}
