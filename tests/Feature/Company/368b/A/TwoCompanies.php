<?php

namespace Tests\Feature\Company\S368b\A;

use App\Models\AppSetting;
use App\Models\PageSetting;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368b slice A: two companies in the test database of a family's own test case (its tables stay as that case builds
 * them). The server's default is likha; Shop L is likha, Shop I is incepxion (page ids 1001 / 2001 when $ids).
 * Use from a test class that extends the family's base case:
 *
 *   require_once __DIR__ . '/TwoCompanies.php';
 *   class XTest extends \Tests\Feature\Chatblast\ChatblastTestCase { use TwoCompanies; ... $this->twoCompanies(); }
 */
trait TwoCompanies
{
    protected function twoCompanies(bool $ids = true): void
    {
        config(['company.default' => 'likha', 'company.rows' => true]);
        $paths = [];
        if (!Schema::hasTable('app_settings')) $paths[] = 'database/migrations/2026_04_10_000003_create_app_settings_table.php';
        if (!Schema::hasTable('page_settings')) {
            $paths[] = 'database/migrations/2026_10_17_100000_create_page_settings_table.php';
            $paths[] = 'database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php';
            $paths[] = 'database/migrations/2026_11_12_100000_add_source_to_page_settings.php';
        }
        $paths[] = 'database/migrations/2026_12_10_368000_seed_company_rows.php';
        Artisan::call('migrate', ['--path' => $paths]);
        $this->pageOf('Shop L', 'likha');
        $this->pageOf('Shop I', 'incepxion');
        if ($ids) {
            $this->pageIdOf('Shop L', '1001');
            $this->pageIdOf('Shop I', '2001');
        }
        Company::flush();
    }

    /**
     * Spec 368c D6: $co (default incepxion) is no longer active on this server; its page rows stay. Then only the default
     * company is served: its pages are not hidden (D9 is off), and a page of $co gets no background work.
     */
    protected function deactivate(string $co = 'incepxion'): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => Company::activeKey($co)], ['value' => '0']);
        Company::flush();
        \App\Models\BotcakeChat::forgetPageMap();
        $this->assertFalse(Company::isActive($co));
    }

    /** Spec 368c D6: today's skips of pages of an inactive company (PageCompany), 0 when none. */
    protected function inactiveSkips(): int
    {
        return \App\Services\Chatbot\PageCompany::counts()[\App\Services\Chatbot\PageCompany::INACTIVE];
    }

    protected function pageOf(string $page, string $co): void
    {
        PageSetting::create(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => $co, 'active' => true]);
        \Tests\Feature\Company\ActiveCompanies::activate($co);
        Company::flush();
    }

    protected function pageIdOf(string $page, string $id): void
    {
        if (!PageSetting::where('page_name', $page)->where('provider', 'botcake')->where('key', 'page_id')->exists()) {
            PageSetting::create(['page_name' => $page, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $id, 'active' => true]);
        }
        Company::flush();
        \App\Models\BotcakeChat::forgetPageMap();
    }

    protected function userOf(int $id, string $co): void
    {
        AppSetting::set(Company::USER_PREFIX . $id, $co);
        \Tests\Feature\Company\ActiveCompanies::activate($co);
        Company::flush();
    }

    /** Signs in a user of $co (a fresh users row when the table has one, else a plain model). */
    protected function actingAsCompany(string $co, array $attrs = []): \App\Models\User
    {
        $base = ['name' => ucfirst($co) . ' user', 'email' => $co . uniqid() . '@test.local', 'password' => 'x']
            + (Schema::hasTable('users') && Schema::hasColumn('users', 'role') ? ['role' => 'CEO'] : []);
        $user = Schema::hasTable('users')
            ? \App\Models\User::forceCreate(array_merge($base, $attrs))
            : new \App\Models\User(array_merge(['id' => $co === 'likha' ? 901 : 902, 'name' => ucfirst($co) . ' user', 'role' => 'CEO'], $attrs));
        $this->userOf((int) $user->id, $co);
        $this->actingAs($user);

        return $user;
    }
}
