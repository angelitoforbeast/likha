<?php

namespace Tests\Feature\Company\S368l;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Models\PageSetting;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368l: with one company on the server every screen and command 368l changed sends the statements (SQL and bindings)
 * it sent before and writes the same cache keys. The fixture was recorded on the ff01012b app code (S368L_RECORD_FIXTURE=1),
 * with the company rows switch off and on, time frozen. Steps: the users list, the item setting save (all, rts with apply
 * through), the field clear, the edit logs, the analyst RTS save, the RTS projection, the chat's expected item, the JNT
 * supply, the ads daily output, CPP and the primary item recompute. A step that stops on sqlite (MySQL
 * only SQL) is compared up to where it stops, which is the same place on both.
 */
class OneCompanySqlTest extends SliceCTestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/one-company-sql.json';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_368l_one_company_every_changed_screen_sends_the_base_sql_and_cache_keys(): void
    {
        $this->mysqlFunctions();
        config(['services.analyst_rts.key' => 'analyst-key']);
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
        }

        if (getenv('S368L_RECORD_FIXTURE') === '1') {
            @mkdir(dirname(self::FIXTURE));
            file_put_contents(self::FIXTURE, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $this->markTestSkipped('fixture recorded');
        }
        // Compared after a JSON round trip, as the fixture was written (a float binding 25.0 reads back as 25).
        $this->assertSame(json_decode((string) file_get_contents(self::FIXTURE), true),
            json_decode(json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), true));
    }

    /** @return array<string, array{sql: array<int, array{0: string, 1: array}>, cache: list<string>}> */
    private function measured(string $run): array
    {
        foreach (['macro_output', 'fee_settings', 'ads_manager_reports', 'ad_catalog', 'page_item_settings', 'page_item_settings_log',
            'daily_page_primary_item'] as $t) DB::table($t)->delete();
        foreach (['L' => 'Shop L', 'T' => 'TELE 1', 'T2' => 'TELE 1'] as $x => $page) {
            foreach (['2026-11-30', '2026-12-01'] as $day) {
                $this->macro($page, ['ITEM_NAME' => 'Item ' . $x, 'ts_date' => $day, 'waybill' => 'W' . $x . $day, 'fb_name' => 'Buyer ' . $x,
                    'COD' => '100', 'botcake_ad_id' => $x === 'L' ? 'ad-l' : null]);
            }
        }
        foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
            DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01',
                'host_scope' => 'likha', 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (['2026-11-30' => 0, '2026-12-01' => 50] as $day => $spend) {
            DB::table('ads_manager_reports')->insert(['day' => $day, 'page_name' => 'Shop L', 'amount_spent_php' => $spend, 'ad_id' => 'ad-l',
                'ad_set_id' => 's-l', 'ad_set_name' => 'Set L', 'campaign_id' => 'c-l', 'campaign_name' => 'Camp L | Item L', 'results' => 0]);
        }
        DB::table('ad_catalog')->insert(['ad_id' => 'ad-l', 'first_started' => '2026-12-01', 'page_name' => 'Shop L', 'campaign_id' => 'c-l',
            'campaign_name' => 'Camp L | Item L', 'ad_set_id' => 's-l', 'ad_set_name' => 'Set L', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['Shop L' => 'Item L', 'TELE 1' => 'Item T', 'Shop Z' => 'Item Z'] as $page => $item) {
            DB::table('page_item_settings')->insert(['page_name' => $page, 'item_name' => $item, 'rts_pct' => 20, 'promo' => 'P ' . $item,
                'mode_cod_int' => $page === 'TELE 1' ? null : 100, 'comment' => 'c', 'effective_date' => '2026-11-30',
                'created_at' => '2026-11-30 10:00:00', 'updated_at' => '2026-11-30 10:00:00']);
        }
        DB::table('page_item_settings_log')->insert(['user_email' => 'x@example.test', 'action' => 'update', 'page_name' => 'Shop L',
            'item_name' => 'Item L', 'effective_date' => '2026-11-30', 'old_rts_pct' => 10, 'new_rts_pct' => 20,
            'created_at' => '2026-11-30 10:00:00', 'updated_at' => '2026-11-30 10:00:00']);
        foreach (['2026-11-30', '2026-12-01'] as $day) {
            foreach (['Shop L' => 'Item L', 'TELE 1' => 'Item T'] as $page => $item) {
                DB::table('daily_page_primary_item')->insert(['ts_date' => $day, 'page_label' => $page, 'page_key' => mb_strtolower($page),
                    'primary_item' => $item, 'primary_item_key' => mb_strtolower(str_replace(' ', '', $item)), 'primary_orders' => 2,
                    'primary_mode_cod' => 100, 'total_orders_all' => 2, 'computed_at' => $day . ' 12:00:00']);
            }
        }
        $user = \App\Models\User::create(['name' => 'One CEO ' . $run, 'email' => 'one.l.' . $run . '@example.test', 'password' => 'secret-password']);
        $user->employeeProfile()->update(['role' => 'CEO']);
        $this->actingAs($user->fresh());
        Company::flush();
        Cache::flush();
        Company::single();
        Cache::forever('owner_private:cache_version', '1700000000');

        $save = ['page_name' => 'Shop L', 'item_name' => 'Item L', 'effective_date' => '2026-12-01', 'mode_cod_int' => 100];
        $steps = [
            'owner_users' => fn () => $this->get('/owner/users'),
            'item_save_all' => fn () => $this->postJson('/owner/private/item-setting', $save + ['scope' => 'all', 'rts_pct' => 25,
                'rts_basis' => 'updated', 'comment' => 'why', 'promo' => 'P2', 'item_value' => 40]),
            'item_save_rts' => fn () => $this->postJson('/owner/private/item-setting', ['effective_date' => '2026-11-30', 'apply_through' => '2026-12-01']
                + $save + ['scope' => 'rts', 'rts_pct' => 30, 'rts_basis' => 'updated', 'comment' => 'again']),
            'item_save_clear' => fn () => $this->postJson('/owner/private/item-setting', $save + ['scope' => 'rts', 'rts_pct' => 0, 'comment' => 'gone']),
            'item_delete_promo' => fn () => $this->postJson('/owner/private/item-setting/delete', ['effective_date' => '2026-11-30', 'field' => 'promo'] + $save),
            'edit_logs' => fn () => $this->getJson('/owner/private/edit-logs'),
            'analyst_rts' => fn () => $this->withHeaders(['X-ANALYST-RTS-KEY' => 'analyst-key'])->postJson('/api/owner/analyst-rts',
                [['page' => 'Shop L', 'item' => 'Item L', 'rts_pct' => 22, 'reason' => 'r']]),
            'rts_projection' => fn () => (new \App\Services\RtsProjection())->rows('2026-11-30', '2026-12-01'),
            'expected_item' => fn () => app(\App\Services\Chatbot\PageExpectedItem::class)->for('Shop Z'),
            'jnt_supply' => fn () => $this->get('/jnt/supply?as_of_date=2026-12-01'),
            'daily_output' => fn () => $this->get('/ads_manager/daily-output?day=2026-12-01'),
            'cpp' => fn () => $this->get('/ads_manager/cpp?start=2026-12-01&end=2026-12-01'),
            'recompute' => fn () => app(\App\Services\DailyPrimaryItemService::class)->recomputeRange('2026-11-30', '2026-12-01'),
        ];
        $out = [];
        foreach ($steps as $name => $step) {
            $before = $this->cacheKeys();
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $step();
            } catch (\Throwable $e) {
                if (getenv("S368L_DEBUG")) fwrite(STDERR, "$name: " . get_class($e) . " " . substr($e->getMessage(), 0, 300) . "\n");
            } finally {
                DB::disableQueryLog();
            }
            // Schema reads are left out (kept per process by some classes); created/updated times are bindings of the clock,
            // frozen here.
            $log = array_values(array_filter(DB::getQueryLog(), fn ($l) => !preg_match('/pragma_table_xinfo|sqlite_master/', $l['query'])));
            $out[$name] = [
                'sql' => array_map(fn ($l) => [$l['query'], array_map(fn ($b) => is_object($b) ? (string) $b : $b, $l['bindings'])], $log),
                'cache' => array_values(array_diff($this->cacheKeys(), $before)),
            ];
        }

        return $out;
    }

    /** @return list<string> the keys in the array cache now (values hold random tokens and times: not compared) */
    private function cacheKeys(): array
    {
        $store = Cache::store()->getStore();
        $keys = array_keys((new \ReflectionProperty($store, 'storage'))->getValue($store));
        $keys = array_values(array_filter($keys, fn ($k) => !preg_match('/^(laravel_cache_)?(illuminate:|.*throttle)/', $k)));
        sort($keys);

        return $keys;
    }
}
