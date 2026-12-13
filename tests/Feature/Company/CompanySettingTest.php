<?php

namespace Tests\Feature\Company;

use App\Models\AppSetting;
use App\Services\MetaAds\Sync;
use App\Services\RtsProjection;
use App\Support\Company;
use App\Support\CompanySetting;
use Illuminate\Support\Facades\DB;

/** S-368.D: company.<co>.<key> wins over <key> for the listed keys; saving writes the company's row. */
class CompanySettingTest extends CompanyTestCase
{
    public function test_S_368_D_meta_ads_accounts_are_per_company(): void
    {
        $this->twoCompanies();
        AppSetting::set(Sync::ACCOUNTS, '{"selected":["1"]}');                                   // the default company (likha)
        Company::as('incepxion', fn () => AppSetting::set(Sync::ACCOUNTS, '{"selected":["2"]}'));

        $this->assertSame('{"selected":["1"]}', AppSetting::get(Sync::ACCOUNTS));
        $this->assertSame('{"selected":["2"]}', Company::as('incepxion', fn () => AppSetting::get(Sync::ACCOUNTS)));
        $this->assertSame('{"selected":["2"]}', DB::table('app_settings')->where('key', 'company.incepxion.meta_ads.accounts')->value('value'));
        $this->assertSame('{"selected":["1"]}', DB::table('app_settings')->where('key', 'meta_ads.accounts')->value('value'));
    }

    public function test_S_368_D_rts_projection_rates_are_per_company(): void
    {
        $this->twoCompanies();
        AppSetting::set(RtsProjection::KEY, '{"pooled":{"a":1}}');
        $this->assertSame('{"pooled":{"a":1}}', Company::as('incepxion', fn () => AppSetting::get(RtsProjection::KEY)), 'no company row yet: the plain key');
        Company::as('incepxion', fn () => AppSetting::set(RtsProjection::KEY, '{"pooled":{"a":2}}'));
        $this->assertSame('{"pooled":{"a":2}}', Company::as('incepxion', fn () => AppSetting::get(RtsProjection::KEY)));
        $this->assertSame('{"pooled":{"a":1}}', AppSetting::get(RtsProjection::KEY));
    }

    public function test_S_368_D_jnt_pickup_days_offset_company_row_wins(): void
    {
        $this->twoCompanies();
        AppSetting::set('jnt_pickup_days_offset', '1');
        DB::table('app_settings')->insert(['key' => 'company.likha.jnt_pickup_days_offset', 'value' => '3']);
        DB::table('app_settings')->insert(['key' => 'company.incepxion.jnt_pickup_days_offset', 'value' => '0']);

        $this->assertSame('3', AppSetting::get('jnt_pickup_days_offset'), 'the company row wins over the plain key');
        $this->assertSame('0', Company::as('incepxion', fn () => AppSetting::get('jnt_pickup_days_offset')));
        AppSetting::set('jnt_pickup_days_offset', '4');
        $this->assertSame('4', DB::table('app_settings')->where('key', 'company.likha.jnt_pickup_days_offset')->value('value'));
        $this->assertSame('1', DB::table('app_settings')->where('key', 'jnt_pickup_days_offset')->value('value'));
    }

    public function test_S_368_I_one_company_server_reads_and_writes_the_plain_key_only(): void
    {
        AppSetting::set('hold_snapshot_time', '05:30');
        $keys = array_values(array_filter(DB::table('app_settings')->pluck('key')->all(), fn ($k) => !preg_match('/^company\.[a-z]+\.(name|url|ref_prefix)$/', $k))); // not the seeded company rows
        $this->assertSame(['hold_snapshot_time'], $keys);
        $this->assertSame('hold_snapshot_time', CompanySetting::readKey('hold_snapshot_time'));
        $this->assertSame('05:30', AppSetting::get('hold_snapshot_time'));
    }

    /**
     * Spec 372 (Q2, 2026-12-13): a company with the own-only row (moved in from its own server) reads its own row or, with
     * none, the code's default, never the server company's plain value. The server's own company and a one-company
     * server read exactly as before, even with such a row for them.
     */
    public function test_a_company_with_the_own_only_row_never_falls_back_to_the_plain_key(): void
    {
        AppSetting::set('hold_snapshot_time', '05:30');                                   // the server company's (likha)
        DB::table('app_settings')->insert(['key' => 'company.likha.settings.own_only', 'value' => '1']); // ignored for the server's own
        $this->assertSame('hold_snapshot_time', CompanySetting::readKey('hold_snapshot_time'), 'one company: the plain key');
        $this->assertSame('05:30', AppSetting::get('hold_snapshot_time', 'default'));

        $this->twoCompanies();
        $this->assertSame('05:30', AppSetting::get('hold_snapshot_time', 'default'), 'the server company: the plain key');
        $this->assertSame('05:30', Company::as('incepxion', fn () => AppSetting::get('hold_snapshot_time', 'default')), 'no own-only row: the fallback stays');

        DB::table('app_settings')->insert(['key' => 'company.incepxion.settings.own_only', 'value' => '1']);
        $this->assertSame('company.incepxion.hold_snapshot_time', CompanySetting::readKey('hold_snapshot_time', 'incepxion'));
        $this->assertSame('default', Company::as('incepxion', fn () => AppSetting::get('hold_snapshot_time', 'default')), 'its code default');
        $this->assertSame([], CompanySetting::many(['hold_snapshot_time'], 'incepxion'));
        Company::as('incepxion', fn () => AppSetting::set('hold_snapshot_time', '07:00'));
        $this->assertSame('07:00', Company::as('incepxion', fn () => AppSetting::get('hold_snapshot_time', 'default')));
        $this->assertSame('05:30', AppSetting::get('hold_snapshot_time', 'default'));
        $this->assertSame('05:30', DB::table('app_settings')->where('key', 'hold_snapshot_time')->value('value'));
    }

    public function test_keys_not_listed_stay_shared(): void
    {
        $this->twoCompanies();
        Company::as('incepxion', fn () => AppSetting::set('chatbot.ai_default_model', 'x'));
        $this->assertSame('x', AppSetting::get('chatbot.ai_default_model'));
        $this->assertSame('nav.299_chat_before', CompanySetting::writeKey('nav.299_chat_before', 'incepxion'));
        $this->assertSame('company.incepxion.meta_ads.app.app_id', CompanySetting::writeKey('meta_ads.app.app_id', 'incepxion'));
    }

    public function test_the_all_pages_settings_are_per_company(): void
    {
        $this->twoCompanies();
        $s = app(\App\Services\PageSettings::class);
        $s->set(Company::allPage(), 'botcake', 'utility_tries', '2', false, null, true);
        Company::as('incepxion', fn () => $s->set(Company::allPage(), 'botcake', 'utility_tries', '5', false, null, true));

        $this->assertSame('_all', Company::allPage());
        $this->assertSame('2', app(\App\Services\PageSettings::class)->get('_all', 'botcake', 'utility_tries'));
        $this->assertSame('5', app(\App\Services\PageSettings::class)->get('_all@incepxion', 'botcake', 'utility_tries'));
        $this->assertNotNull($s->validate('_all@incepxion', 'botcake', 'x', '1'), 'the reserved page of either company is refused in the grid');
    }

    public function test_many_reads_each_key_through_the_company(): void
    {
        $this->twoCompanies();
        DB::table('app_settings')->insert([['key' => 'night_astra_time', 'value' => '03:00'], ['key' => 'company.incepxion.night_astra_time', 'value' => '04:00'],
            ['key' => 'night_import_time_1', 'value' => '01:00']]);
        $this->assertSame(['night_astra_time' => '04:00', 'night_import_time_1' => '01:00'],
            Company::as('incepxion', fn () => CompanySetting::many(['night_astra_time', 'night_import_time_1', 'night_astra_stop_time'])));
    }
}
