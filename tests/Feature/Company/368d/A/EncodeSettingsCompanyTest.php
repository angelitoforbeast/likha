<?php

namespace Tests\Feature\Company\S368d\A;

require_once __DIR__ . '/../../368b/D/JntCompanyTestCase.php';

use App\Models\AppSetting;
use App\Services\OrderEncode\ImportShadow;
use App\Services\OrderEncode\Settings;
use App\Support\Company;
use App\Support\CompanySetting;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

/**
 * Spec 368d slice A item 5: the order-encode settings saved on /order-encode/final are per company; the server's company
 * keeps today's key names.
 */
class EncodeSettingsCompanyTest extends JntCompanyTestCase
{
    private const KEYS = [ImportShadow::SWITCH, ImportShadow::CAP, ImportShadow::SKIP_PAGES, ImportShadow::SKIPPED, Settings::RULES,
        Settings::DUPLICATE_HOLD, Settings::SPOT_ASTRA, Settings::ADDRESS_SEQUENCE];

    public function test_item5_every_key_the_screen_saves_is_per_company(): void
    {
        foreach (self::KEYS as $key) $this->assertTrue(CompanySetting::scoped($key), $key);
    }

    public function test_item5_each_company_saves_and_reads_its_own_values(): void
    {
        $this->twoCompanies();
        $this->signIn('likha');
        $this->post('/order-encode/import-settings', ['switch' => 'on', 'cap' => 50, 'skip_pages' => 'Shop L', 'rules' => 'improved',
            'duplicate_hold' => 'on', 'spot_astra' => 'on'])->assertRedirect();
        $this->signIn('incepxion');
        $this->post('/order-encode/import-settings', ['switch' => 'off', 'cap' => 7, 'skip_pages' => 'Shop I', 'rules' => 'sheet',
            'duplicate_hold' => 'off', 'spot_astra' => 'off'])->assertRedirect();

        // likha (the server's company) keeps today's key names; incepxion's values are its own rows.
        $this->assertSame('on', DB::table('app_settings')->where('key', ImportShadow::SWITCH)->value('value'));
        $this->assertSame('50', DB::table('app_settings')->where('key', ImportShadow::CAP)->value('value'));
        $this->assertSame('off', DB::table('app_settings')->where('key', 'company.incepxion.' . ImportShadow::SWITCH)->value('value'));
        $this->assertSame('sheet', DB::table('app_settings')->where('key', 'company.incepxion.' . Settings::RULES)->value('value'));
        $this->assertNull(DB::table('app_settings')->where('key', 'company.likha.' . ImportShadow::SWITCH)->value('value'));

        $read = fn () => [(new ImportShadow())->on(), (new ImportShadow())->cap(), (new ImportShadow())->skipPagesText(),
            app(Settings::class)->rules(), app(Settings::class)->duplicateHold(), app(Settings::class)->spotAstra()];
        $this->assertSame([true, 50, 'Shop L', 'improved', true, true], Company::as('likha', $read));
        $this->assertSame([false, 7, 'Shop I', 'sheet', false, false], Company::as('incepxion', $read));
    }

    public function test_item5_one_company_writes_today_s_keys(): void
    {
        $this->signIn('likha');
        $this->post('/order-encode/import-settings', ['switch' => 'on', 'cap' => 9, 'rules' => 'improved'])->assertRedirect();
        $this->assertSame('9', AppSetting::where('key', ImportShadow::CAP)->value('value'));
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', 'company.likha.order_encode%')->count());
    }
}
