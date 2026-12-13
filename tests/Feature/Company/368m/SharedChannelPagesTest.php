<?php

namespace Tests\Feature\Company\S368m;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Models\AppSetting;
use App\Models\PageSetting;
use App\Services\OrderEncode\OrderChannels;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368m: a shared channel name. "TELE" is tagged to likha (the server's company) and is a channel in both companies'
 * lists (`tele`), so incepxion keeps the name too. "Shop L" is likha's and no channel; "TCP X" is likha's and a channel
 * in likha's list only. Each company sees only its own page-level rows of TELE (notes, Claude and CEO notes, exclusions,
 * CPP snapshots, flows, page settings), and its writes go to its own rows.
 */
class SharedChannelPagesTest extends SliceCTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->pageOf('TELE', 'likha');
        $this->pageOf('TCP X', 'likha');
        AppSetting::set(OrderChannels::settingKey('likha'), 'tele,tcp');
        AppSetting::set(OrderChannels::settingKey('incepxion'), 'tele');
        Company::flush();
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function actAs(string $co): void
    {
        $this->signIn($co);
        Company::flush();
        Cache::flush();
    }

    public function test_m1_a_shared_channel_is_each_company_s_page_and_other_shared_names_are_still_refused(): void
    {
        $this->actAs('incepxion');
        $this->assertTrue(Company::ownsPageRows('TELE'));
        $this->assertTrue(Company::ownsPageRows(' tele '));
        $this->assertFalse(Company::pageNameTaken('TELE'));
        $this->assertFalse(Company::ownsPageRows('Shop L'), 'not a channel');
        $this->assertTrue(Company::pageNameTaken('Shop L'));
        $this->assertFalse(Company::ownsPageRows('TCP X'), 'a channel of likha only');
        $this->assertTrue(Company::pageNameTaken('TCP X'));
        $this->assertSame('likha', Company::ofPage('TELE'), 'the page row is unchanged');
        $this->postJson('/owner/private/action', ['page_key' => 'shop l', 'ts_date' => '2026-12-01', 'comment' => 'x'])->assertNotFound();
        $this->actAs('likha');
        $this->assertTrue(Company::ownsPageRows('TELE'));
        $this->assertFalse(Company::ownsPageRows('Shop I'));
    }

    public function test_m2_page_day_notes_are_each_company_s_own(): void
    {
        $this->actAs('likha');
        $this->postJson('/owner/private/action', ['page_key' => 'tele', 'ts_date' => '2026-12-01', 'comment' => 'likha note'])->assertOk();
        $this->actAs('incepxion');
        $this->postJson('/owner/private/action', ['page_key' => 'tele', 'ts_date' => '2026-12-01', 'comment' => 'incepxion note'])->assertOk();
        $this->assertSame([[null, 'likha note'], ['incepxion', 'incepxion note']],
            DB::table('page_day_actions')->orderBy('id')->get(['host_scope', 'comment'])->map(fn ($r) => [$r->host_scope, $r->comment])->all());
        $logs = fn () => $this->getJson('/owner/private/action/logs?page_key=tele&ts_date=2026-12-01')->assertOk()->json('logs.*.new');
        $this->assertSame(['incepxion note'], $logs());
        // incepxion clears its note: likha's stays.
        $this->postJson('/owner/private/action', ['page_key' => 'tele', 'ts_date' => '2026-12-01', 'comment' => ''])->assertOk();
        $this->assertSame(['likha note'], DB::table('page_day_actions')->pluck('comment')->all());
        $this->actAs('likha');
        $this->assertSame(['likha note'], $logs());

        // Claude and CEO notes.
        foreach ([new \App\Services\PageDayClaudeActionService(), new \App\Services\PageDayCeoActionService()] as $notes) {
            Company::as('likha', fn () => $notes->save('tele', '2026-12-01', 'likha act', 'r', 's'));
            Company::as('incepxion', fn () => $notes->save('tele', '2026-12-01', 'incepxion act', 'r', 's'));
            $this->assertSame('likha act', Company::as('likha', fn () => $notes->forDate('2026-12-01'))['tele']['action'] ?? null);
            $this->assertSame('incepxion act', Company::as('incepxion', fn () => $notes->forPage('tele', '2026-12-01', '2026-12-01'))['2026-12-01']['action'] ?? null);
            Company::as('incepxion', fn () => $notes->clear('tele', '2026-12-01'));
            $this->assertSame('likha act', Company::as('likha', fn () => $notes->forDate('2026-12-01'))['tele']['action'] ?? null);
            $this->assertSame([], Company::as('incepxion', fn () => $notes->forDate('2026-12-01')));
        }
    }

    public function test_m3_supply_exclusions_are_each_company_s_own(): void
    {
        $likha = (int) DB::table('supply_excluded_pages')->insertGetId(['page_name' => 'TELE', 'reason' => 'likha', 'created_at' => now(), 'updated_at' => now()]);
        $this->actAs('incepxion');
        $this->assertSame([], Company::as('incepxion', fn () => \App\Models\SupplyExcludedPage::excludedSet()));
        $this->deleteJson('/jnt/supply/excluded-pages/' . $likha)->assertNotFound();
        $this->postJson('/jnt/supply/excluded-pages', ['page_name' => 'TELE', 'reason' => 'incepxion'])->assertOk();
        $this->assertSame([[null, 'likha'], ['incepxion', 'incepxion']],
            DB::table('supply_excluded_pages')->orderBy('id')->get(['host_scope', 'reason'])->map(fn ($r) => [$r->host_scope, $r->reason])->all());
        $this->assertSame(['tele'], Company::as('incepxion', fn () => \App\Models\SupplyExcludedPage::excludedSet()));
        $this->get('/jnt/supply/excluded-pages')->assertOk()->assertSee('incepxion')->assertDontSee('>likha<', false);
        $this->postJson('/jnt/supply/excluded-pages', ['page_name' => 'Shop L', 'reason' => 'x'])->assertNotFound();
    }

    public function test_m4_cpp_snapshots_are_each_company_s_own(): void
    {
        $row = ['snapshot_date' => '2026-12-01', 'snapshot_bucket' => '10AM', 'snapshot_at' => '2026-12-01 10:00:00', 'page_name' => 'TELE',
            'page_key' => 'tele', 'orders' => 1, 'proceed_orders' => 1, 'created_at' => now(), 'updated_at' => now()];
        DB::table('cpp_snapshots')->insert($row + ['amount_spent' => 10]);
        DB::table('cpp_snapshots')->insert($row + ['amount_spent' => 30, 'host_scope' => 'incepxion']); // the widened unique key
        $spent = fn () => $this->getJson('/ads_manager/cpp/timeline/detail?date=2026-12-01&bucket=10AM')->assertOk()->json('totals.amount_spent');
        $this->actAs('incepxion');
        $this->assertEquals(30, $spent());
        $this->actAs('likha');
        $this->assertEquals(10, $spent());
    }

    public function test_m5_conversation_flows_are_each_company_s_own(): void
    {
        DB::table('conversation_flow_contents')->insert(['page_name' => 'TELE', 'flow_name' => 'Flow A', 'bubbles' => '[{"type":"text","text":"likha"}]',
            'created_at' => now(), 'updated_at' => now()]);
        $this->actAs('incepxion');
        $this->assertSame(0, Company::as('incepxion', fn () => \App\Models\ConversationFlowContent::where('page_name', 'TELE')->count()));
        $this->postJson('/conversation/tracker/flows/save', ['page_name' => 'TELE', 'flow_name' => 'Flow A',
            'bubbles' => [['type' => 'text', 'text' => 'incepxion']]])->assertOk();
        $this->assertSame([[null, 'likha'], ['incepxion', 'incepxion']], DB::table('conversation_flow_contents')->orderBy('id')->get(['host_scope', 'bubbles'])
            ->map(fn ($r) => [$r->host_scope, json_decode($r->bubbles, true)[0]['text']])->all());
        $this->assertSame(['incepxion'], Company::as('incepxion', fn () => \App\Models\ConversationFlowContent::where('page_name', 'TELE')->get()
            ->map(fn ($r) => $r->bubbles[0]['text'])->all()));
    }

    public function test_m6_page_settings_of_a_shared_channel_are_each_company_s_own(): void
    {
        PageSetting::create(['page_name' => 'TELE', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '111', 'active' => true]);
        $settings = fn () => app(\App\Services\PageSettings::class);
        $this->assertSame('111', Company::as('likha', fn () => $settings()->get('TELE', 'botcake', 'page_id')));
        $this->assertNull(Company::as('incepxion', fn () => $settings()->get('TELE', 'botcake', 'page_id')));
        Company::as('incepxion', fn () => $settings()->set('TELE', 'botcake', 'page_id', '222'));
        $this->assertSame([['111', true, null], ['222', true, 'incepxion']], PageSetting::where('page_name', 'TELE')->where('provider', 'botcake')->orderBy('id')
            ->get()->map(fn ($s) => [$s->value, (bool) $s->active, $s->host_scope])->all(), "likha's row stays active");
        $this->assertSame('111', Company::as('likha', fn () => $settings()->get('TELE', 'botcake', 'page_id')));
        $this->assertSame('222', Company::as('incepxion', fn () => $settings()->get('TELE', 'botcake', 'page_id')));
        $this->assertSame(['page_id' => '222'], Company::as('incepxion', fn () => $settings()->all('TELE', 'botcake')));
        // The cell save of the page settings screen.
        $this->actAs('incepxion');
        $this->postJson('/chatblast/page-settings/cell', ['page_name' => 'TELE', 'provider' => 'chatbot', 'key' => 'note', 'value' => 'i'])->assertOk();
        $this->assertSame('incepxion', PageSetting::where('page_name', 'TELE')->where('provider', 'chatbot')->value('host_scope'));
        $this->assertNull(Company::as('likha', fn () => $settings()->get('TELE', 'chatbot', 'note')));
        // A page that is not a shared channel reads as before.
        PageSetting::create(['page_name' => 'Shop I', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '333', 'active' => true]);
        $this->assertSame('333', Company::as('incepxion', fn () => $settings()->get('Shop I', 'botcake', 'page_id')));
    }

    public function test_m7_the_pancake_list_and_chat_id_keep_to_the_company_s_pages(): void
    {
        DB::table('pancake_id')->insert(['pancake_page_id' => 'pc-l', 'pancake_page_name' => 'Shop L', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pancake_id')->insert(['pancake_page_id' => 'pc-i', 'pancake_page_name' => 'Shop I', 'created_at' => now(), 'updated_at' => now()]);
        $this->actAs('incepxion');
        $this->get('/pancake/index')->assertOk()->assertSee('Shop I')->assertDontSee('Shop L');
        $id = fn (string $page) => (new \ReflectionMethod(\App\Services\PancakeChat::class, 'pageId'))->invoke(app(\App\Services\PancakeChat::class), $page);
        $this->assertNull(Company::as('incepxion', fn () => $id('Shop L')));
        $this->assertSame('pc-i', Company::as('incepxion', fn () => $id('Shop I')));
    }
}
