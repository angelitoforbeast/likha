<?php

namespace Tests\Feature\Company\C368b;

require_once __DIR__ . '/TwoCompanies.php';

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\OwnerPrivate\OwnerPrivateTestCase;

/**
 * Spec 368b slice C: /ads_manager/ad_account lists, adds, changes and deletes the signed-in company's ad accounts only.
 * AdAccountController reads through the AdAccount model, whose BelongsToCompany scope (spec 368a) keeps the company's
 * rows; this test is the proof for its allow-list reasons. S-368b.1, S-368b.2, S-368b.4.
 */
class AdAccountCompanyTest extends OwnerPrivateTestCase
{
    use TwoCompanies;

    protected function migrationPaths(): array
    {
        return array_merge(parent::migrationPaths(), [
            'database/migrations/2025_10_19_154416_create_ad_accounts_table.php',
            'database/migrations/2026_10_31_100000_add_history_to_ad_accounts_table.php',
            'database/migrations/2026_05_18_140000_create_nav_links_and_visibility_tables.php',
            'database/migrations/2026_10_17_100000_create_page_settings_table.php',
            'database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php',
            'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::table('ad_accounts', function (Blueprint $t) {
            $t->string('host_scope', 20)->nullable(); // 2026_12_10_368200 (MySQL-only migration)
        });
        Carbon::setTestNow('2026-12-10 09:00:00');
        DB::table('ad_accounts')->insert([
            ['ad_account_id' => '111', 'name' => 'Likha Main', 'active' => true, 'action' => 'added', 'host_scope' => null],
            ['ad_account_id' => '222', 'name' => 'Incepxion Main', 'active' => true, 'action' => 'added', 'host_scope' => 'incepxion'],
        ]);
    }

    private function signIn(?string $co)
    {
        $u = $this->user('CEO', ($co ?? 'one') . '@example.test');
        if ($co !== null) $this->userCompany($u->id, $co);

        return $this->actingAs($u);
    }

    private function listed(): array
    {
        return collect($this->get('/ads_manager/ad_account')->assertOk()->viewData('rows'))->pluck('name')->all();
    }

    public function test_S_368b_1_and_2_ad_accounts_are_the_companys_own(): void
    {
        $this->companyPages(['Shop L' => 'likha', 'Shop I' => 'incepxion']);

        $this->signIn('incepxion');
        $this->assertSame(['Incepxion Main'], $this->listed());
        $this->assertNull($this->get('/ads_manager/ad_account/111')->assertOk()->viewData('editing'));
        $this->delete('/ads_manager/ad_account/111');
        $this->assertTrue((bool) DB::table('ad_accounts')->where('ad_account_id', '111')->value('active'));
        $this->post('/ads_manager/ad_account', ['ad_account_id' => '333', 'name' => 'Incepxion Two']);
        $this->assertSame('incepxion', DB::table('ad_accounts')->where('ad_account_id', '333')->value('host_scope'));

        $this->signIn('likha');
        $this->assertSame(['Likha Main'], $this->listed());
    }

    public function test_S_368b_4_one_company_lists_every_account_with_no_company_sql(): void
    {
        config(['company.rows' => false]);
        $this->signIn(null);
        $names = null;
        $sql = $this->sqlOf(function () use (&$names) { $names = $this->listed(); });
        $this->assertSame(['Incepxion Main', 'Likha Main'], $names);
        $this->assertNoCompanySql($sql);
    }
}
