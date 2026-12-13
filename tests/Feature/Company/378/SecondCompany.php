<?php

namespace Tests\Feature\Company\S378;

use App\Models\PageSetting;
use App\Support\Company;
use App\Support\CompanyConfig;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Company\ActiveCompanies;

/**
 * Spec 378: the Incepxion server after the move. Incepxion is the server's default company (APP_COMPANY, APP_URL
 * https://incepxion.pro, today's env secrets); Likha is the second company, active, with its own address row
 * (https://likhaaitech.com, from the seed) and its own Forbeast site key and secret rows on both gateways.
 *
 *   require_once __DIR__ . '/SecondCompany.php';
 *   class XTest extends <the family's base case> { use SecondCompany; ... $this->likhaOnIncepxion(); }
 */
trait SecondCompany
{
    /** Test-only secrets, never used in an environment. */
    protected static string $likhaSecret = 'likha-own-site-secret-378-test';
    protected static string $likhaIxbSecret = 'likha-own-incepxionbot-secret-378-test';

    protected function likhaOnIncepxion(): void
    {
        config(['company.default' => 'incepxion', 'company.rows' => true, 'app.url' => 'https://incepxion.pro']);
        $paths = [];
        if (!Schema::hasTable('app_settings')) $paths[] = 'database/migrations/2026_04_10_000003_create_app_settings_table.php';
        $paths[] = 'database/migrations/2026_12_10_368000_seed_company_rows.php';
        Artisan::call('migrate', ['--path' => $paths]);
        Company::flush();
        ActiveCompanies::activate('likha');
        foreach (['services.forbeast_site.key' => 'fbs_likha', 'services.forbeast_site.secret' => self::$likhaSecret,
            'services.incepxionbot.site_key' => 'ibs_likha', 'services.incepxionbot.site_secret' => self::$likhaIxbSecret] as $key => $value) {
            DB::table('app_settings')->updateOrInsert(['key' => CompanyConfig::rowKey($key, 'likha')],
                ['value' => CompanyConfig::secret($key) ? Crypt::encryptString($value) : $value]);
        }
        Company::flush();
        $this->assertSame(['incepxion', 'likha'], Company::active());
    }

    /** Spec 378 (likhaaitech.com dropped): Likha's company url is the server's own address, https://incepxion.pro. */
    protected function oneAddress(): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => 'company.likha.url'], ['value' => 'https://incepxion.pro']);
        Company::flush();
        $this->assertSame('https://incepxion.pro', Company::url('likha'));
    }

    protected function tagPage(string $page, string $co): void
    {
        PageSetting::create(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => $co, 'active' => true]);
        Company::flush();
        \App\Models\BotcakeChat::forgetPageMap();
    }
}
