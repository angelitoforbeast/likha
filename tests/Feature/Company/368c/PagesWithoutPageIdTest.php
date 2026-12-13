<?php

namespace Tests\Feature\Company\S368c;

use App\Http\Controllers\PagesWithoutPageIdController as Screen;
use App\Models\BotcakeChat;
use App\Services\OrderEncode\OrderChannels;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\ActiveCompanies;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 368c merge, integration item 7: "Pages without a page ID" (/chatblast/page-settings/without-page-id). Two active
 * companies in one database: likha (the server's own) and incepxion. Each company sees only its own order and ad names
 * with no active page id, with why; a name can be marked as an order channel; Page Settings access only.
 */
class PagesWithoutPageIdTest extends JntCompanyTestCase
{
    private const URL = '/chatblast/page-settings/without-page-id';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-11 10:00', 'Asia/Manila'));
        $this->twoCompanies();
        OrderChannels::set('tele', 'likha');
        $this->pageId('Shop L', '9001');
        $this->pageId('Shop I', '9002');
        $this->pageId('Trueherb Essentials', '9100', false);              // its page id row is turned off
        app(\App\Services\PageSettings::class)->set('Shop L2', 'botcake', 'token', 'not-real', true); // in page settings, no page id
        BotcakeChat::forgetPageMap();

        // likha's orders with no page id
        $this->order('Shop Gone', null, '2026-12-09 08:00:00');
        $this->order('Shop Gone', null, '2026-12-10 08:00:00');
        $this->order('Trueherb Essentials', null);
        $this->order('Shop L2', null);
        $this->order('TELE Ana', null);                                    // an order channel of likha: not listed
        $this->order('FF Juan', null);
        $this->order('Shop L', null);                                      // got its page id since: not listed
        $this->order('Old Page', null, '2026-09-01 08:00:00');             // older than 60 days
        // incepxion's
        $this->order('Shop Far', 'incepxion');
        $this->order('TELE Ben', 'incepxion');                             // not a channel of incepxion: listed for it
        // ad rows of pages not in the page list
        $this->ad('7777', 'Page 7777', null, '2026-12-08');
        $this->ad('8888', 'Page 8888', 'incepxion', '2026-12-07');
        $this->ad('9001', 'Shop L', null, '2026-12-08');                  // listed page: not shown
    }

    private function pageId(string $page, string $id, bool $active = true): void
    {
        DB::table('page_settings')->insert(['page_name' => $page, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $id,
            'is_secret' => false, 'active' => $active, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function order(string $page, ?string $co, ?string $at = null): void
    {
        $id = DB::table('macro_output')->insertGetId(['PAGE' => $page, 'TIMESTAMP' => '10:15 10-12-2026', 'ts_date' => '2026-12-10']);
        DB::table('macro_output_pages')->insert(['macro_output_id' => $id, 'page_id' => null, 'host_scope' => $co, 'created_at' => $at ?? '2026-12-10 09:00:00']);
    }

    private function ad(string $pageId, string $name, ?string $co, string $day): void
    {
        DB::table('ads_manager_reports')->insert(['day' => $day, 'ad_id' => 'a' . $pageId . $day, 'campaign_id' => 'c' . $pageId, 'ad_set_id' => 's' . $pageId,
            'page_name' => $name, 'page_id' => $pageId, 'host_scope' => $co, 'amount_spent_php' => 10, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<string, array> name => row */
    private function rowsOf(string $co): array
    {
        $this->signIn($co);

        return collect($this->get(self::URL)->assertOk()->viewData('rows'))->keyBy('name')->all();
    }

    public function test_each_company_sees_only_its_own_names(): void
    {
        $likha = $this->rowsOf('likha');
        $this->assertEqualsCanonicalizing(['Shop Gone', 'Trueherb Essentials', 'Shop L2', 'FF Juan', 'Page 7777'], array_keys($likha));
        $this->assertSame([2, '2026-12-10', 0, null], [$likha['Shop Gone']['orders'], substr($likha['Shop Gone']['last_order'], 0, 10),
            $likha['Shop Gone']['ad_rows'], $likha['Shop Gone']['last_ad_day']]);
        $this->assertSame([0, 1, '2026-12-08', '7777'], [$likha['Page 7777']['orders'], $likha['Page 7777']['ad_rows'], $likha['Page 7777']['last_ad_day'], $likha['Page 7777']['page_id']]);

        $incepxion = $this->rowsOf('incepxion');
        $this->assertEqualsCanonicalizing(['Shop Far', 'TELE Ben', 'Page 8888'], array_keys($incepxion));
        $this->get(self::URL)->assertSee('Page Settings')->assertSee('/chatblast/page-settings?q=Shop%20Far', false)->assertDontSee('Shop Gone');
    }

    public function test_the_status_of_each_name(): void
    {
        $likha = $this->rowsOf('likha');
        $this->assertSame(Screen::TURNED_OFF, $likha['Trueherb Essentials']['status']);
        $this->assertSame(Screen::NO_PAGE_ID, $likha['Shop L2']['status']);
        $this->assertSame(Screen::NOT_IN_SETTINGS, $likha['Shop Gone']['status']);
        $this->assertSame(Screen::NOT_IN_SETTINGS, $likha['Page 7777']['status']);
        $this->get(self::URL)->assertSee('page id turned off');
    }

    public function test_marking_a_name_as_an_order_channel(): void
    {
        $this->signIn('likha');
        $this->post(self::URL . '/channel', ['name' => 'FF Juan', 'prefix' => 'FF'])->assertRedirect(self::URL);
        $this->assertSame('tele,ff', OrderChannels::text('likha'));
        $this->assertSame('', OrderChannels::text('incepxion'), 'another company\'s list is untouched');
        $this->assertArrayNotHasKey('FF Juan', $this->rowsOf('likha'));

        // A prefix that is not the start of the name (a whole word) is refused.
        $this->post(self::URL . '/channel', ['name' => 'Shop Gone', 'prefix' => 'sho'])->assertRedirect(self::URL)->assertSessionHasErrors('prefix');
        $this->assertSame('tele,ff', OrderChannels::text('likha'));

        // The whole list, as on the order import settings.
        $this->get(self::URL)->assertSee('value="tele,ff"', false);
        $this->post(self::URL . '/channels', ['channels' => 'tele, ff , Shop Gone'])->assertRedirect(self::URL);
        $this->assertSame('tele,ff,shop gone', OrderChannels::text('likha'));
        $this->assertArrayNotHasKey('Shop Gone', $this->rowsOf('likha'));
    }

    public function test_only_the_page_settings_roles_open_it(): void
    {
        $this->signIn('likha', 'Marketing');
        $this->get(self::URL)->assertNotFound();
        $this->post(self::URL . '/channel', ['name' => 'FF Juan', 'prefix' => 'ff'])->assertNotFound();
        $this->post(self::URL . '/channels', ['channels' => 'x'])->assertNotFound();
        $this->assertSame('tele', OrderChannels::text('likha'));
        auth()->logout();
        $this->get(self::URL)->assertRedirect();
    }

    public function test_one_company_lists_the_server_company_s_names_with_no_company_clause(): void
    {
        DB::table('page_settings')->where('provider', Company::PROVIDER)->delete(); // no page names another company
        ActiveCompanies::onlyDefault();
        $this->signIn('likha');
        $this->assertTrue(Company::single());
        DB::enableQueryLog();
        $rows = collect($this->get(self::URL)->assertOk()->viewData('rows'))->pluck('name')->all();
        $this->assertContains('Shop Gone', $rows);
        $this->assertContains('Shop Far', $rows, 'one company: every order is the server company\'s');
        foreach (array_column(DB::getQueryLog(), 'query') as $q) {
            if (str_contains($q, 'macro_output_pages') || str_contains($q, 'ads_manager_reports')) $this->assertStringNotContainsString('host_scope" =', $q, $q);
        }
    }
}
