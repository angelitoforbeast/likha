<?php

namespace Tests\Feature\Org411;

use App\Support\OrgChart\TeamPages;

/**
 * Spec 411 item 1 and done-when 1: the company's pages for teams include its order pages without a Facebook page id
 * (junk left out), the /org-chart picker lists them, and a team given one makes it visible to that team only.
 */
class PagesWithoutFacebookIdTest extends Org411TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
    }

    public function test_S_411_1_the_company_pages_add_the_order_pages_without_a_facebook_id_and_leave_junk_out(): void
    {
        $this->pages();

        $this->assertSame(['alpha fb' => 'Alpha FB', 'beta fb' => 'Beta FB', 'shop walang id' => 'Shop Walang ID', 'testosterone plus' => 'Testosterone Plus'],
            TeamPages::companyPages('likha'));
        $this->assertSame(['incepxion shop' => 'Incepxion Shop', 'their fb' => 'Their FB'], TeamPages::companyPages('incepxion'));
        // The Facebook ids stay the pages with one.
        $this->assertSame(['alpha fb' => ['1002', '1001'], 'beta fb' => ['1003']], TeamPages::companyPageIds('likha'));
    }

    public function test_S_411_1_the_junk_rule(): void
    {
        foreach (['Shop Walang ID', 'Testosterone Plus', 'Contest Winners', 'Ñ Shop', '7-Eleven Deals', 'Latest Deals'] as $ok) $this->assertTrue(TeamPages::orderPage($ok), $ok);
        foreach (['', '   ', '--', '...', 'TEST', 'Test Page', 'test2', 'my-test', 'Dummy', 'Page 123', 'Page (no page id)', '_all', "Tab\tName", str_repeat('a', 256)] as $junk) {
            $this->assertFalse(TeamPages::orderPage($junk), $junk);
        }
    }

    public function test_S_411_1_the_org_chart_picker_lists_them_and_a_team_given_one_makes_it_visible_to_that_team_only(): void
    {
        $this->pages();
        [$ceo, , $staffA, $staffB, $a, $b] = $this->teams();
        $owner = $this->person('likha', 'Owner');

        $this->actingAs($ceo);
        $res = $this->get('/org-chart')->assertOk();
        $org = $res->viewData('org');
        $this->assertSame(['Alpha FB', 'Beta FB', 'Shop Walang ID', 'Testosterone Plus'], array_column($org['pages'], 'name'));
        $this->assertSame(['Alpha FB' => ['1002', '1001'], 'Beta FB' => ['1003'], 'Shop Walang ID' => [], 'Testosterone Plus' => []], array_column($org['pages'], 'page_ids', 'name'));
        $html = $res->getContent();
        $this->assertStringContainsString('Shop Walang ID', $html);
        $this->assertStringContainsString('no Facebook id', $html); // spec 413: the canvas picker's words, as the bot's
        foreach (['TEST PAGE', 'Rare Typo', 'Old Shop', 'Incepxion Shop', 'Dummy Shop', 'Page 12345'] as $junk) $this->assertStringNotContainsString($junk, $html, $junk);

        // The page's own save, by name.
        $this->patchJson("/org-chart/boxes/{$a}", ['team' => ['name' => 'A', 'pages' => ['Shop Walang ID']], 'version' => $this->ver()])->assertOk();
        $this->patchJson("/org-chart/boxes/{$b}", ['team' => ['name' => 'B', 'pages' => ['Alpha FB', 'Testosterone Plus']], 'version' => $this->ver()])->assertOk();
        $this->assertSame(['Shop Walang ID'], $this->stored()['org']['boxes'][$a]['team']['pages']);

        $this->assertSame(['Shop Walang ID'], $this->sees($staffA));
        $this->assertSame(['Alpha FB', 'Testosterone Plus'], $this->sees($staffB));
        $this->assertNull($this->sees($ceo));
        $this->assertNull($this->sees($owner));
        // Facebook ids only: team A's page has none; team B's has Alpha's two.
        $this->assertSame([], TeamPages::visibleIds((int) $staffA->id, 'likha'));
        $this->assertSame(['1001', '1002'], TeamPages::visibleIds((int) $staffB->id, 'likha'));

        // Narrowing a page-name read keeps only team A's page, whatever its spelling in the rows.
        $rows = \App\Services\SiteReads\Pages\SiteUser::narrow(\Illuminate\Support\Facades\DB::table('macro_output'), 'PAGE', $this->sees($staffA))->pluck('PAGE')->unique()->values()->all();
        $this->assertSame(['Shop Walang ID', '  shop walang id '], $rows);

        // The picker shows who holds it.
        $org = $this->get('/org-chart')->viewData('org');
        $this->assertSame($a, array_column($org['pages'], 'team_box_id', 'name')['Shop Walang ID']);
    }

    public function test_S_411_1_without_orders_the_list_is_the_facebook_pages_as_before(): void
    {
        \Illuminate\Support\Facades\Schema::drop('macro_output');
        $this->fbPage('Alpha FB', '1001');
        $this->assertSame(['alpha fb' => 'Alpha FB'], TeamPages::companyPages('likha'));
    }
}
