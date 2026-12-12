<?php

namespace Tests\Feature\Company\S368h;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Models\BotcakePsid;
use App\Models\BotcakePsidSetting;
use App\Models\PageSetting;
use App\Services\BotcakeCustomerMatcher;
use App\Services\BotcakePsidMatcher;
use App\Services\NavBadgeService;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368h: with one company on the server every read and write 368h changed sends the statements (SQL and bindings) it
 * sent before. The fixture was recorded on 21f40950 (live 368e, before 368g and 368h; run without the branch bootstrap,
 * S368H_RECORD_FIXTURE=1), with the company rows switch off and on, time frozen. One step per changed place: the nav
 * badges (no cache with one company), the PSID sheet row (exact and case-insensitive match, its UPDATE), the PSID reorder
 * copy, the Botcake customer match (PSID and ad fill), the customers' order counts, /owner/private data, daily data, page
 * range breakdown and breakdown matrix, /jnt/supply and /summary/overall. The screens that stop on sqlite (MySQL temporary
 * tables) are compared up to where they stop, which is the same place on both.
 */
class OneCompanySqlTest extends SliceCTestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/one-company-sql.json';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_368h_one_company_every_changed_place_sends_the_base_sql(): void
    {
        $this->mysqlFunctions();
        $out = [];
        foreach ([false, true] as $rows) {
            Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'Asia/Manila'));
            config(['company.default' => 'likha', 'company.rows' => $rows]);
            if ($rows) {
                foreach (['Shop L', 'TELE 1'] as $page) {
                    PageSetting::create(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'likha', 'active' => true]);
                }
            }
            Company::flush();
            Cache::flush();
            $this->assertTrue(Company::single());
            $out[$rows ? 'rows' : 'no_rows'] = $this->measured($rows ? 'r' : 'n');
            $this->assertFalse(Cache::has('nav_badges:counts'), 'one company: the nav badges are not cached');
        }

        if (getenv('S368H_RECORD_FIXTURE') === '1') {
            @mkdir(dirname(self::FIXTURE));
            file_put_contents(self::FIXTURE, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $this->markTestSkipped('fixture recorded');
        }
        $this->assertSame(json_decode((string) file_get_contents(self::FIXTURE), true), $out);
    }

    /** @return array<string, array<int, array{0: string, 1: array}>> step => [SQL, bindings] */
    private function measured(string $run): array
    {
        foreach (['macro_output', 'from_jnts', 'fee_settings', 'ads_manager_reports', 'botcake_psids', 'botcake_psid_settings'] as $t) DB::table($t)->delete();
        $orders = ['L' => ['Shop L', 'Buyer T'], 'T' => ['TELE 1', 'Buyer T'], 'T2' => ['TELE 1', 'Buyer T'],
            'U' => ['Shop L', 'Buyer U'], 'V' => ['Shop L', 'Buyer V'], 'W' => ['Shop L', 'Buyer W']];
        foreach ($orders as $x => [$page, $name]) {
            $this->macro($page, ['ITEM_NAME' => 'Item ' . $x, 'ts_date' => '2026-12-01', 'waybill' => 'W' . $x, 'fb_name' => $name,
                'COD' => '100', 'botcake_psid' => $x === 'T2' ? 'PS1' : null]);
            if ($x !== 'T') {
                DB::table('from_jnts')->insert(['waybill_number' => 'W' . $x, 'sender' => 'S' . $x, 'item_name' => 'Item ' . $x,
                    'status' => 'Delivering', 'cod' => '100', 'submission_time' => '2026-12-01 12:00:00', 'receiver' => 'Buyer',
                    'created_at' => now(), 'updated_at' => now()]);
            }
        }
        foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
            DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01',
                'host_scope' => 'likha', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('ads_manager_reports')->insert(['day' => '2026-12-01', 'page_name' => 'Shop L', 'amount_spent_php' => 50]);
        BotcakePsid::create(['page' => 'Shop L', 'fb_name' => 'Buyer W', 'psid' => 'API-W', 'status' => 'available', 'source' => 'api',
            'phone_numbers' => [], 'ad_id' => '120250000000000009', 'ad_ids' => ['120250000000000009']]);
        $setting = BotcakePsidSetting::create(['gsheet_name' => 'T', 'sheet_url' => 'https://docs.google.com/spreadsheets/d/T1/edit', 'sheet_range' => 'PSID!A:J']);
        // A CEO of the server's company with a fixed email (the email is a binding).
        $user = \App\Models\User::create(['name' => 'One CEO ' . $run, 'email' => 'one.h.' . $run . '@example.test', 'password' => 'secret-password']);
        $user->employeeProfile()->update(['role' => 'CEO']);
        $this->actingAs($user->fresh());
        Company::flush();
        Cache::flush();
        // The company rows and page map are read once per process (memo, then cache) by whichever helper asks first; a
        // request or an import job has read them before any of these places runs. Read them here, outside the steps, so a
        // step's statements do not depend on which helper it calls first.
        Company::single();

        $day = ['start_date' => '2026-12-01', 'end_date' => '2026-12-01'];
        $matcher = app(BotcakePsidMatcher::class);
        $steps = [
            'nav_counts' => fn () => NavBadgeService::counts(),
            'psid_sheet_row' => fn () => $matcher->recordSheetRow($setting, 'Shop L', 'Buyer U', 'PS-U', '2026-12-01'),
            'psid_sheet_row_ci' => fn () => $matcher->recordSheetRow($setting, 'shop l', 'buyer v', 'PS-V', '2026-12-01'),
            'psid_reorders' => fn () => $matcher->copyReorders(),
            'customer_match' => fn () => app(BotcakeCustomerMatcher::class)->matchPage('Shop L'),
            'customers_counts' => fn () => app(\App\Http\Controllers\BotcakeCustomersController::class)->orderCountsQuery('TELE 1', ['PS1'])->get(),
            'owner_data' => fn () => $this->getJson('/owner/private/data?' . http_build_query($day + ['page_name' => 'all', 'refresh' => 1])),
            'owner_daily' => fn () => $this->getJson('/owner/private/daily/data?' . http_build_query($day)),
            'owner_range' => fn () => $this->getJson('/owner/private/page-range-breakdown?' . http_build_query($day + ['page_key' => 'tele 1'])),
            'owner_breakdown' => fn () => $this->get('/owner/private/breakdown?' . http_build_query($day)),
            'jnt_supply' => fn () => $this->get('/jnt/supply?' . http_build_query(['as_of_date' => '2026-12-01'])),
            'summary_overall' => fn () => $this->getJson('/summary/overall/data?' . http_build_query($day + ['page_name' => 'all'])),
        ];
        $out = [];
        foreach ($steps as $name => $step) {
            (new \ReflectionProperty(NavBadgeService::class, 'cache'))->setValue(null, null);
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $step();
            } catch (\Throwable) {
            } finally {
                DB::disableQueryLog();
            }
            // Schema reads (hasColumn, hasTable) are left out: some classes keep them per process, so they depend on the tests run
            // before this one, not on the code.
            $log = array_values(array_filter(DB::getQueryLog(), fn ($l) => !preg_match('/pragma_table_xinfo|sqlite_master/', $l['query'])));
            $out[$name] = array_map(fn ($l) => [$l['query'], array_map(fn ($b) => is_object($b) ? (string) $b : $b, $l['bindings'])], $log);
        }
        $this->assertSame('PS-U', DB::table('macro_output')->where('fb_name', 'Buyer U')->value('botcake_psid'));
        $this->assertSame('PS-V', DB::table('macro_output')->where('fb_name', 'Buyer V')->value('botcake_psid'));
        $this->assertSame('API-W', DB::table('macro_output')->where('fb_name', 'Buyer W')->value('botcake_psid'));

        return $out;
    }
}
