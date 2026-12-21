<?php

namespace Tests\Feature\Company\S368m;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Models\PageSetting;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368m: with one company on the server every screen and service 368m changed sends the statements (SQL and bindings)
 * it sent before and writes the same cache keys. The fixture was recorded on the 2d0c8c6b app code (S368M_RECORD_FIXTURE=1),
 * with the company rows switch off and on, time frozen. Steps: the page-day notes (save, logs, Claude and CEO notes),
 * the owner private summary and breakdown, the CPP snapshot save and the timeline reads, the supply excluded pages and
 * J&T supply, the conversation flows, the Pancake list and chat page id, page settings (read, preload, write, cell save)
 * and the page checks (ensurePage, pageNameTaken). A step that stops on sqlite is compared up to where it stops.
 * Spec 457: re-recorded for the owner private summary's one new statement (the Pricing (AI) read of page_settings, once
 * per request, with the switch off and on); nothing else in the fixture changed.
 */
class OneCompanySqlTest extends SliceCTestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/one-company-sql.json';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_368m_one_company_every_changed_screen_sends_the_base_sql_and_cache_keys(): void
    {
        $this->mysqlFunctions();
        $out = [];
        foreach ([false, true] as $rows) {
            Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'Asia/Manila'));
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

        if (getenv('S368M_RECORD_FIXTURE') === '1') {
            file_put_contents(self::FIXTURE, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $this->markTestSkipped('fixture recorded');
        }
        $this->assertSame(json_decode((string) file_get_contents(self::FIXTURE), true),
            json_decode(json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), true));
    }

    /** @return array<string, array{sql: array<int, array{0: string, 1: array}>, cache: list<string>}> */
    private function measured(string $run): array
    {
        foreach (['macro_output', 'fee_settings', 'ads_manager_reports', 'page_day_actions', 'page_day_action_logs', 'page_day_claude_actions',
            'page_day_claude_action_logs', 'page_day_ceo_actions', 'page_day_ceo_action_logs', 'cpp_snapshots', 'supply_excluded_pages',
            'conversation_flow_contents', 'pancake_id', 'daily_page_primary_item'] as $t) DB::table($t)->delete();
        DB::table('page_settings')->where('provider', '<>', Company::PROVIDER)->delete();
        foreach (['L' => 'Shop L', 'T' => 'TELE 1'] as $x => $page) {
            foreach (['2026-11-30', '2026-12-01'] as $day) {
                $this->macro($page, ['ITEM_NAME' => 'Item ' . $x, 'ts_date' => $day, 'waybill' => 'W' . $x . $day, 'fb_name' => 'Buyer ' . $x, 'COD' => '100']);
            }
        }
        foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
            DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01',
                'host_scope' => 'likha', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('ads_manager_reports')->insert(['day' => '2026-12-01', 'page_name' => 'Shop L', 'amount_spent_php' => 50, 'ad_id' => 'ad-l',
            'ad_set_id' => 's-l', 'ad_set_name' => 'Set L', 'campaign_id' => 'c-l', 'campaign_name' => 'Camp L | Item L', 'results' => 0]);
        foreach (['2026-11-30', '2026-12-01'] as $day) {
            foreach (['Shop L' => 'Item L', 'TELE 1' => 'Item T'] as $page => $item) {
                DB::table('daily_page_primary_item')->insert(['ts_date' => $day, 'page_label' => $page, 'page_key' => mb_strtolower($page),
                    'primary_item' => $item, 'primary_item_key' => mb_strtolower(str_replace(' ', '', $item)), 'primary_orders' => 2,
                    'primary_mode_cod' => 100, 'total_orders_all' => 2, 'computed_at' => $day . ' 12:00:00']);
            }
        }
        DB::table('page_day_actions')->insert(['page_key' => 'tele 1', 'ts_date' => '2026-12-01', 'comment' => 'old', 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00']);
        DB::table('cpp_snapshots')->insert(['snapshot_date' => '2026-12-01', 'snapshot_bucket' => '10AM', 'snapshot_at' => '2026-12-01 10:00:00',
            'page_name' => 'TELE 1', 'page_key' => 'tele1', 'amount_spent' => 10, 'orders' => 1, 'proceed_orders' => 1, 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']);
        $excluded = (int) DB::table('supply_excluded_pages')->insertGetId(['page_name' => 'TELE 1', 'reason' => 'r', 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00']);
        DB::table('conversation_flow_contents')->insert(['page_name' => 'TELE 1', 'flow_name' => 'Flow A', 'bubbles' => '[]', 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00']);
        DB::table('pancake_id')->insert(['pancake_page_id' => 'pc-1', 'pancake_page_name' => 'Shop L', 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00']);
        PageSetting::create(['page_name' => 'TELE 1', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '111', 'active' => true]);

        $user = \App\Models\User::create(['name' => 'One CEO ' . $run, 'email' => 'one.m.' . $run . '@example.test', 'password' => 'secret-password']);
        $user->employeeProfile()->update(['role' => 'CEO']);
        $this->actingAs($user->fresh());
        Company::flush();
        Cache::flush();
        Company::single();
        Cache::forever('owner_private:cache_version', '1700000000');
        $settings = fn () => app(\App\Services\PageSettings::class);
        $claude = new \App\Services\PageDayClaudeActionService();
        $ceo = new \App\Services\PageDayCeoActionService();

        $steps = [
            'action_save' => fn () => $this->postJson('/owner/private/action', ['page_key' => 'tele 1', 'ts_date' => '2026-12-01', 'comment' => 'note']),
            'action_new' => fn () => $this->postJson('/owner/private/action', ['page_key' => 'shop l', 'ts_date' => '2026-12-01', 'comment' => 'new']),
            'action_clear' => fn () => $this->postJson('/owner/private/action', ['page_key' => 'shop l', 'ts_date' => '2026-12-01', 'comment' => '']),
            'action_logs' => fn () => $this->getJson('/owner/private/action/logs?page_key=tele%201&ts_date=2026-12-01'),
            'claude_save' => fn () => $claude->save('tele 1', '2026-12-01', 'act', 'why', 'test'),
            'claude_update' => fn () => $claude->save('tele 1', '2026-12-01', 'act 2', null, null),
            'claude_for_date' => fn () => $claude->forDate('2026-12-01'),
            'claude_for_page' => fn () => $claude->forPage('tele 1', '2026-11-30', '2026-12-01'),
            'claude_clear' => fn () => $claude->clear('tele 1', '2026-12-01'),
            'ceo_save' => fn () => $ceo->save('tele 1', '2026-12-01', 'ceo act', 'ceo why', 'ceo'),
            'ceo_for_date' => fn () => $ceo->forDate('2026-12-01'),
            'item_summary' => fn () => $this->getJson('/owner/private/item-summary?start_date=2026-12-01&end_date=2026-12-01'),
            'breakdown' => fn () => $this->getJson('/owner/private/breakdown?page_key=tele%201&start_date=2026-11-30&end_date=2026-12-01'),
            'cpp_snapshot' => fn () => $this->postJson('/ads_manager/cpp/snapshot'),
            'cpp_timeline' => fn () => $this->getJson('/ads_manager/cpp/timeline/data?start=2026-12-01&end=2026-12-01'),
            'cpp_detail' => fn () => $this->getJson('/ads_manager/cpp/timeline/detail?date=2026-12-01&bucket=10AM'),
            'cpp_hourly' => fn () => $this->getJson('/ads_manager/cpp/timeline/hourly?date=2026-12-01'),
            'excluded_index' => fn () => $this->get('/jnt/supply/excluded-pages'),
            'excluded_store' => fn () => $this->postJson('/jnt/supply/excluded-pages', ['page_name' => 'Shop L', 'reason' => 'x']),
            'excluded_destroy' => fn () => $this->deleteJson('/jnt/supply/excluded-pages/' . $excluded),
            'jnt_supply' => fn () => $this->get('/jnt/supply?as_of_date=2026-12-01'),
            'flows_index' => fn () => $this->get('/conversation/tracker/flows?page=TELE%201'),
            'flows_save' => fn () => $this->postJson('/conversation/tracker/flows/save', ['page_name' => 'TELE 1', 'flow_name' => 'Flow A',
                'bubbles' => [['type' => 'text', 'text' => 'Hi']]]),
            'pancake_index' => fn () => $this->get('/pancake/index'),
            'pancake_chat' => fn () => (new \ReflectionMethod(\App\Services\PancakeChat::class, 'pageId'))->invoke(app(\App\Services\PancakeChat::class), 'Shop L'),
            'settings_get' => fn () => [$settings()->get('TELE 1', 'botcake', 'page_id'), $settings()->all('TELE 1', 'botcake')],
            'settings_preload' => fn () => $settings()->preload(['TELE 1', 'Shop L']),
            'settings_set' => fn () => $settings()->set('TELE 1', 'botcake', 'page_id', '222', false, $user->id),
            'settings_cell' => fn () => $this->postJson('/chatblast/page-settings/cell', ['page_name' => 'TELE 1', 'provider' => 'chatbot', 'key' => 'note', 'value' => 'v']),
            'ensure_page' => fn () => [Company::ensurePage('TELE 1'), Company::pageNameTaken('TELE 1')],
        ];
        $out = [];
        foreach ($steps as $name => $step) {
            $before = $this->cacheKeys();
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $r = $step();
                if (getenv('S368M_DEBUG') && $r instanceof \Illuminate\Testing\TestResponse) fwrite(STDERR, "$name: " . $r->getStatusCode() . "\n");
            } catch (\Throwable $e) {
                if (getenv('S368M_DEBUG')) fwrite(STDERR, "$name: " . get_class($e) . ' ' . substr($e->getMessage(), 0, 300) . "\n");
            } finally {
                DB::disableQueryLog();
            }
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
