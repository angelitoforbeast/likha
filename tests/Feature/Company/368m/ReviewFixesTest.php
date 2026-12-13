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
 * Spec 368m review fixes. The setup of SharedChannelPagesTest: "TELE" is likha's page and a channel in both companies'
 * lists (a shared channel), "Shop I" incepxion's. Company::ensurePage and BelongsToCompanyPage::ownsPage stay strict (the
 * tagged company only); a shared channel is each company's only for its own page-level rows (ensurePageRows, ownsPageRows).
 */
class ReviewFixesTest extends SliceCTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->pageOf('TELE', 'likha');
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

    private function aborts(callable $work): bool
    {
        try {
            $work();
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return $e->getStatusCode() === 404;
        }

        return false;
    }

    public function test_r1_ensure_page_stays_strict_and_the_rows_helper_takes_a_shared_channel(): void
    {
        $this->actAs('incepxion');
        $this->assertTrue($this->aborts(fn () => Company::ensurePage('TELE')), 'the tagged company only');
        $this->assertFalse($this->aborts(fn () => Company::ensurePageRows('TELE')));
        $this->assertTrue($this->aborts(fn () => Company::ensurePageRows('Shop L')));
        $this->assertFalse($this->aborts(fn () => Company::ensurePage('Shop I')));
        $this->actAs('likha');
        $this->assertFalse($this->aborts(fn () => Company::ensurePage('TELE')));
        $this->assertTrue(Company::ownsPageRows('TELE'));
    }

    public function test_r1_the_company_page_models_stay_strict_so_the_sheet_imports_skip_a_shared_channel(): void
    {
        $this->actAs('incepxion');
        foreach ([\App\Models\CancelDetector::class, \App\Models\ConversationTracker::class] as $model) {
            $this->assertFalse(Company::as('incepxion', fn () => $model::ownsPage('TELE')), $model);
            $this->assertTrue(Company::as('likha', fn () => $model::ownsPage('TELE')), $model);
            $this->assertTrue(Company::as('incepxion', fn () => $model::ownsPage('Shop I')), $model);
        }
        $this->assertTrue(Company::as('incepxion', fn () => \App\Models\ConversationFlowContent::ownsPage('TELE')), 'page-level rows');
    }

    public function test_r2_forbeast_resend_checks_the_order_s_recorded_company(): void
    {
        $encode = function (string $co) {
            $order = $this->macro('TELE');
            $this->stamp($order, $co);

            return (int) DB::table('order_encodes')->insertGetId(['page' => 'TELE', 'psid' => 1, 'spreadsheet_id' => 'S', 'tab' => 'T',
                'row_number' => $order, 'input' => '{}', 'mode' => 'shadow', 'status' => 'done', 'macro_output_id' => $order,
                'forbeast_state' => 'failed', 'forbeast' => json_encode(['ref' => 'R' . $order]), 'created_at' => now(), 'updated_at' => now()]);
        };
        $ofIncepxion = $encode('incepxion');
        $ofLikha = $encode('likha');
        $this->actAs('likha');
        $this->post("/order-encode/forbeast/{$ofIncepxion}/resend")->assertNotFound();
        $this->actAs('incepxion');
        $this->post("/order-encode/forbeast/{$ofLikha}/resend")->assertNotFound();
        $this->assertSame(['failed', 'failed'], DB::table('order_encodes')->orderBy('id')->pluck('forbeast_state')->all());
        $this->post("/order-encode/forbeast/{$ofIncepxion}/resend")->assertRedirect();
    }

    public function test_r3_page_settings_deactivate_keeps_to_the_company_s_own_rows(): void
    {
        $likhas = PageSetting::create(['page_name' => 'TELE', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '111', 'active' => true]);
        $mine = PageSetting::create(['page_name' => 'TELE', 'provider' => 'botcake', 'key' => 'token', 'value' => 'x', 'active' => true, 'host_scope' => 'incepxion']);
        $tag = PageSetting::where('page_name', 'TELE')->where('provider', Company::PROVIDER)->where('key', Company::KEY)->firstOrFail();
        $this->actAs('incepxion');
        $this->post("/chatblast/page-settings/{$likhas->id}/deactivate")->assertNotFound();
        $this->post("/chatblast/page-settings/{$tag->id}/deactivate")->assertNotFound();
        $this->assertTrue((bool) $likhas->fresh()->active);
        $this->assertTrue((bool) $tag->fresh()->active);
        $this->post("/chatblast/page-settings/{$mine->id}/deactivate")->assertRedirect();
        $this->assertFalse((bool) $mine->fresh()->active);

        $this->actAs('likha');
        $theirs = PageSetting::create(['page_name' => 'TELE', 'provider' => 'botcake', 'key' => 'token', 'value' => 'y', 'active' => true, 'host_scope' => 'incepxion']);
        $this->post("/chatblast/page-settings/{$theirs->id}/deactivate")->assertNotFound();
        $this->assertTrue((bool) $theirs->fresh()->active);
    }

    public function test_r3_chatbot_restore_takes_no_other_company_s_row(): void
    {
        // /chatbot lists the tagged company's pages only (strict), so likha is the one that could reach incepxion's rows.
        $theirs = PageSetting::create(['page_name' => 'TELE', 'provider' => 'chatbot', 'key' => 'price', 'value' => '399', 'active' => false, 'host_scope' => 'incepxion']);
        $mine = PageSetting::create(['page_name' => 'TELE', 'provider' => 'chatbot', 'key' => 'price', 'value' => '499', 'active' => false]);
        foreach (['page_id' => '2002', 'token' => 'tok-chatblast-test-9w2e'] as $key => $value) Company::as('likha', fn () => app(\App\Services\PageSettings::class)->set('TELE', 'botcake', $key, $value));
        $this->actAs('likha');
        $this->postJson('/chatbot/restore', ['id' => $theirs->id])->assertStatus(422);
        $this->assertSame(0, PageSetting::where('provider', 'chatbot')->where('active', true)->count());
        $this->postJson('/chatbot/restore', ['id' => $mine->id])->assertOk()->assertJson(['value' => '499']);
    }

    public function test_r3_pancake_mappings_of_a_shared_channel_are_the_tagged_company_s(): void
    {
        $id = (int) DB::table('pancake_id')->insertGetId(['pancake_page_id' => 'pc-t', 'pancake_page_name' => 'TELE', 'created_at' => now(), 'updated_at' => now()]);
        $this->actAs('incepxion');
        $this->put("/pancake/page-id-mapping/{$id}", ['pancake_page_id' => 'pc-x', 'pancake_page_name' => 'Shop I'])->assertNotFound();
        $this->delete("/pancake/page-id-mapping/{$id}")->assertNotFound();
        $this->assertSame('pc-t', DB::table('pancake_id')->where('id', $id)->value('pancake_page_id'));
    }

    public function test_r4_a_300_page_preload_reads_each_company_s_channel_list_once(): void
    {
        $pages = [];
        for ($n = 1; $n <= 300; $n++) $pages[] = 'Tele Page ' . $n;
        // Each a page of likha (its company row) whose name is a channel of both companies: a shared channel.
        foreach (array_chunk($pages, 100) as $chunk) DB::table('page_settings')->insert(array_map(fn ($p) => ['page_name' => $p,
            'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'likha', 'active' => true, 'created_at' => now(), 'updated_at' => now()], $chunk));
        Company::flush();
        $this->actAs('incepxion');
        app(\App\Services\PageSettings::class)->preload(['TELE']); // warm: the company map and both lists
        DB::flushQueryLog();
        DB::enableQueryLog();
        Company::as('incepxion', fn () => app(\App\Services\PageSettings::class)->preload($pages));
        foreach ($pages as $p) $this->assertTrue(Company::sharedChannel($p), $p);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertLessThan(20, $count, 'a query or two per page is not allowed');

        // A new list is read at once.
        OrderChannels::set('', 'incepxion');
        $this->assertFalse(Company::sharedChannel('TELE', 'incepxion'));
    }

    public function test_r5_the_grid_neither_shows_nor_opens_another_company_s_rows_of_a_shared_channel(): void
    {
        PageSetting::create(['page_name' => 'TELE', 'provider' => 'chatbot', 'key' => 'note', 'value' => 'likha only', 'active' => true]);
        PageSetting::create(['page_name' => 'TELE', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '111', 'active' => true]);
        PageSetting::create(['page_name' => 'TELE', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '222', 'active' => true, 'host_scope' => 'incepxion']);
        $this->actAs('incepxion');
        $grid = app(\App\Services\PageSettingsGrid::class);
        $row = collect(Company::as('incepxion', fn () => $grid->build())['rows'] ?? [])->firstWhere('key', 'tele');
        $this->assertNotNull($row);
        $this->assertSame('222', $row['cells']['botcake.page_id']['value'] ?? null);
        $this->assertArrayNotHasKey('chatbot.note', $row['cells']);
        $values = Company::as('incepxion', fn () => $grid->values('TELE'));
        $this->assertArrayNotHasKey('chatbot.note', $values['cells'] ?? []);

        $this->actAs('likha');
        $values = Company::as('likha', fn () => $grid->values('TELE'));
        $this->assertSame('likha only', $values['cells']['chatbot.note']['value'] ?? null);
    }

    /**
     * Re-review fix 1: with two companies every page_settings row carries its company, not only while the name is shared.
     * TELE 2 is incepxion's page and a channel in its list only; incepxion saves a token. When likha adds the name to its
     * list (now a shared channel), likha does not read incepxion's token as its own (NULL = the server's company, likha).
     */
    public function test_r6_a_row_saved_before_the_name_is_shared_stays_its_company_s(): void
    {
        $this->pageOf('TELE 2', 'incepxion');
        AppSetting::set(OrderChannels::settingKey('incepxion'), 'tele');
        AppSetting::set(OrderChannels::settingKey('likha'), 'tcp');
        Company::flush();
        $settings = fn () => app(\App\Services\PageSettings::class);
        $this->assertFalse(Company::sharedChannel('TELE 2'));
        Company::as('incepxion', fn () => $settings()->set('TELE 2', 'botcake', 'token', 'incepxion-token'));
        $this->assertSame('incepxion', PageSetting::where('page_name', 'TELE 2')->where('key', 'token')->value('host_scope'));
        $this->assertNull(PageSetting::where('page_name', 'TELE 2')->where('provider', Company::PROVIDER)->value('host_scope'), 'the company row as before');

        OrderChannels::set('tele,tcp', 'likha');
        Company::flush();
        Cache::flush();
        $this->assertTrue(Company::sharedChannel('TELE 2'));
        $this->assertNull(Company::as('likha', fn () => $settings()->get('TELE 2', 'botcake', 'token')));
        $this->assertSame('incepxion-token', Company::as('incepxion', fn () => $settings()->get('TELE 2', 'botcake', 'token')));
    }
}
