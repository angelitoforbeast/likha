<?php

namespace Tests\Feature\Company\S368l;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Services\DailyPrimaryItemService;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368l (i): item settings (page_item_settings: RTS%, promo, comments) are per company (host_scope; NULL = the
 * server's company). "TELE 1" is a channel name likha tagged; incepxion sells on it too (its orders told apart by order
 * id, 368k). likha sells Item A at 100 on it every day Nov 30 to Dec 3; incepxion sells Item B at 150 twice a day Dec 1 to
 * Dec 3. Both companies have a TELE 1 / Item B / 150 setting: likha's RTS 60, incepxion's RTS 40.
 */
class ItemSettingsPerCompanyTest extends SliceCTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->pageOf('TELE 1', 'likha');
        $this->mysqlFunctions();
        Carbon::setTestNow(Carbon::parse('2026-12-04 12:00:00', 'Asia/Manila'));
        $n = 0;
        foreach (['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03'] as $d) {
            for ($i = 0; $i < 4; $i++) $this->macro('TELE 1', ['ITEM_NAME' => 'Item A', 'ts_date' => $d, 'COD' => '100', 'waybill' => 'W' . (++$n), 'fb_name' => 'B' . $n]);
            if ($d === '2026-11-30') continue;
            for ($i = 0; $i < 2; $i++) {
                $id = $this->macro('TELE 1', ['ITEM_NAME' => 'Item B', 'ts_date' => $d, 'COD' => '150', 'waybill' => 'W' . (++$n), 'fb_name' => 'B' . $n, 'STATUS' => 'PROCEED']);
                $this->stamp($id, 'incepxion');
            }
        }
        foreach (['likha', 'incepxion'] as $host) {
            foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
                DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01',
                    'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $this->setting('likha', 'Item A', 100, 10, 'Promo A likha');
        $this->setting('likha', 'Item B', 150, 60, 'Promo B likha');
        $this->setting('incepxion', 'Item B', 150, 40, 'Promo B incepxion');
        Company::as('likha', fn () => (new DailyPrimaryItemService())->recomputeRange('2026-11-30', '2026-12-03'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function setting(string $co, string $item, ?int $cod, float $rts, string $promo, string $page = 'TELE 1', string $eff = '2026-11-01'): int
    {
        return (int) DB::table('page_item_settings')->insertGetId(['page_name' => $page, 'item_name' => $item, 'effective_date' => $eff,
            'rts_pct' => $rts, 'promo' => $promo, 'mode_cod_int' => $cod, 'comment' => 'c', 'created_at' => now(), 'updated_at' => now()]
            + Company::hostColumns($co));
    }

    private function actAs(string $co): void
    {
        $this->signIn($co);
        Company::flush();
        Cache::flush();
    }

    /** [host_scope, rts_pct] of the TELE 1 / Item B / 150 rows effective $eff, by id */
    private function itemBRows(string $eff): array
    {
        return DB::table('page_item_settings')->where('page_name', 'TELE 1')->where('item_name', 'Item B')->where('effective_date', $eff)
            ->orderBy('id')->get(['host_scope', 'rts_pct'])->map(fn ($r) => [$r->host_scope, $r->rts_pct === null ? null : (float) $r->rts_pct])->all();
    }

    public function test_l_i1_a_save_and_a_clear_on_a_shared_page_name_touch_only_the_saver_s_company_row(): void
    {
        $save = ['page_name' => 'TELE 1', 'item_name' => 'Item B', 'effective_date' => '2026-12-02', 'mode_cod_int' => 150];
        $this->actAs('incepxion');
        $this->postJson('/owner/private/item-setting', $save + ['scope' => 'rts', 'rts_pct' => 30, 'rts_basis' => 'updated', 'comment' => 'i'])->assertOk();
        $this->actAs('likha');
        $this->postJson('/owner/private/item-setting', $save + ['scope' => 'rts', 'rts_pct' => 12, 'rts_basis' => 'updated', 'comment' => 'l'])->assertOk();
        $this->assertSame([['incepxion', 30.0], [null, 12.0]], $this->itemBRows('2026-12-02'), 'one row per company');

        // The carried promo is each company's own.
        $promo = fn (string $co) => DB::table('page_item_settings')->where('effective_date', '2026-12-02')->where('item_name', 'Item B')
            ->where(fn ($w) => $co === 'likha' ? $w->whereNull('host_scope') : $w->where('host_scope', $co))->value('promo');
        $this->assertSame(['Promo B incepxion', 'Promo B likha'], [$promo('incepxion'), $promo('likha')]);

        // likha clears its RTS: incepxion's row stays.
        $this->postJson('/owner/private/item-setting', $save + ['scope' => 'rts', 'rts_pct' => 0, 'comment' => 'gone'])->assertOk();
        $this->assertSame([['incepxion', 30.0]], $this->itemBRows('2026-12-02'));
        // incepxion removes its Nov 1 promo: likha's Nov 1 row keeps its promo.
        $this->actAs('incepxion');
        $this->postJson('/owner/private/item-setting/delete', ['effective_date' => '2026-11-01', 'field' => 'promo'] + $save)->assertOk();
        $this->assertSame('Promo B likha', DB::table('page_item_settings')->whereNull('host_scope')->where('item_name', 'Item B')->where('effective_date', '2026-11-01')->value('promo'));
        $this->assertSame('NONE', DB::table('page_item_settings')->where('host_scope', 'incepxion')->where('item_name', 'Item B')->where('effective_date', '2026-11-01')->value('promo'));
    }

    public function test_l_i2_the_rts_projection_the_chat_check_and_the_analyst_read_the_company_s_own_settings(): void
    {
        // Spec 376: Set RTS needs the row's price (the latest, ₱150, as /owner/rts-check asks).
        $setRts = fn (string $co) => Company::as($co, fn () => collect((new \App\Services\RtsProjection())->rows('2026-12-01', '2026-12-03', null, 'latest'))
            ->first(fn ($r) => $r['page'] === 'TELE 1' && $r['item'] === 'Item B')['set_rts'] ?? 'no row');
        $this->assertSame(40.0, $setRts('incepxion'), "incepxion's RTS projection: its own set RTS");

        // The chat check of a page with no orders or ads: the latest setting of the page's company.
        $this->setting('likha', 'Item Q', 300, 10, 'q', 'Shop Q', '2026-11-20');
        $this->setting('incepxion', 'Item R', 400, 10, 'r', 'Shop Q', '2026-11-10');
        $expected = fn (string $co) => Company::as($co, fn () => app(\App\Services\Chatbot\PageExpectedItem::class)->for('Shop Q'));
        $this->assertSame(['ITEM R', 400], [$expected('incepxion')['item'] ?? null, $expected('incepxion')['price'] ?? null]);
        $this->assertSame(['ITEM Q', 300], [$expected('likha')['item'] ?? null, $expected('likha')['price'] ?? null]);

        // The analyst saves an RTS for a page and item its company has a setting for (incepxion: TELE 1 / Item B), never
        // for one only another company has (Item A is likha's).
        $analyst = fn (string $item) => Company::as('incepxion', fn () => (new \App\Services\AnalystRts())->save('TELE 1', $item, 33, 'why'));
        $this->assertNull($analyst('Item B'));
        $this->assertNotNull($analyst('Item A'));
    }

    public function test_l_i3_jnt_supply_and_the_ads_daily_output_read_the_company_s_own_rts_and_promo(): void
    {
        $this->actAs('incepxion');
        $debug = $this->getJson('/jnt/supply?' . http_build_query(['as_of_date' => '2026-12-03', 'debug_item' => 'item b']))->assertOk()->json();
        $this->assertSame(40.0, (float) $debug['fallback_rts_pct'], "incepxion's item-wide RTS: its own (likha's 60 is not)");

        $promo = (new \ReflectionMethod(\App\Http\Controllers\AdsDailyOutputController::class, 'itemSettings'))
            ->invoke(app(\App\Http\Controllers\AdsDailyOutputController::class), '2026-12-03', ['tele 1']);
        $this->assertSame([['2026-11-01', 'Promo B incepxion']], $promo['tele 1']['Item B'] ?? null, "incepxion's promo only");
        $this->assertArrayNotHasKey('Item A', $promo['tele 1'] ?? []);
    }

    public function test_l_i4_the_price_backfill_fills_a_company_s_rows_from_its_own_roster(): void
    {
        $i = $this->setting('incepxion', 'Item B', null, 20, 'x', 'TELE 1', '2026-12-02');
        $l = $this->setting('likha', 'Item B', null, 20, 'x', 'TELE 1', '2026-12-02');
        $la = $this->setting('likha', 'Item A', null, 20, 'x', 'TELE 1', '2026-12-02');
        Company::as('incepxion', fn () => (new DailyPrimaryItemService())->recomputeRange('2026-12-02', '2026-12-02'));
        $cod = fn (int $id) => DB::table('page_item_settings')->where('id', $id)->value('mode_cod_int');
        $this->assertSame([150, null, null], [$cod($i) === null ? null : (int) $cod($i), $cod($l), $cod($la)],
            "incepxion's row takes its own Dec 2 price; likha's rows are not touched by incepxion's run");
    }
}
