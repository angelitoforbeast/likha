<?php

namespace Tests\Feature\Company\S400;

use App\Models\JntAccount;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 400: /jnt/accounts/mapping lists every page with the company's orders (OrderPages::scope), so the save accepts a
 * page that is the company's by name or has orders of the company; any other page is skipped and the rest saves.
 */
class MappingSaveTest extends JntCompanyTestCase
{
    private const UNTAGGED = 'Old Spray Page'; // a name tagged to no company and no order channel

    private function stamp(int $order, ?string $host): void
    {
        DB::table('macro_output_pages')->insert(['macro_output_id' => $order, 'host_scope' => $host]);
    }

    /** Two companies; the untagged page's orders are incepxion's by their rows; likha maps Shop L. [likha, incepxion account] */
    private function seedPages(): array
    {
        $this->twoCompanies();
        $this->macro('Shop L');
        $this->macro('Shop I');
        $this->stamp($this->macro(self::UNTAGGED), 'incepxion');
        $this->stamp($this->macro(self::UNTAGGED), 'incepxion');
        $this->stamp($this->macro('Likha Only'), null); // a name of no company whose orders are likha's

        $this->signIn('likha');
        $al = JntAccount::create(['label' => 'Acct L', 'eccompanyid' => 'EC-L', 'customerid' => 'C']);
        DB::table('page_jnt_mappings')->insert(['page' => 'Shop L', 'jnt_account_id' => $al->id, 'host_scope' => null,
            'created_at' => now(), 'updated_at' => now()]);
        $this->signIn('incepxion');
        $ai = JntAccount::create(['label' => 'Acct I', 'eccompanyid' => 'EC-I', 'customerid' => 'C']);

        return [$al, $ai];
    }

    /** @return array<string, array{0: int, 1: ?string}> page => [account, host_scope] */
    private function mappings(): array
    {
        return DB::table('page_jnt_mappings')->orderBy('page')->orderBy('id')->get()
            ->mapWithKeys(fn ($r) => [$r->page . '|' . ($r->host_scope ?? '') => (int) $r->jnt_account_id])->all();
    }

    public function test_S_400_1_a_page_of_no_company_with_the_companys_orders_is_listed_and_its_mapping_saves(): void
    {
        [, $ai] = $this->seedPages();

        $r = $this->get('/jnt/accounts/mapping')->assertOk();
        $this->assertSame(['Old Spray Page', 'Shop I'], $r->viewData('pages')->all());

        $this->post('/jnt/accounts/mapping', ['mappings' => [self::UNTAGGED => $ai->id]])
            ->assertRedirect()->assertSessionHas('success', 'Page mappings saved.');
        $this->assertSame($ai->id, $this->mappings()[self::UNTAGGED . '|incepxion'] ?? null);
        $r = $this->get('/jnt/accounts/mapping')->assertOk();
        $this->assertSame($ai->id, (int) $r->viewData('mappings')->get(self::UNTAGGED)?->jnt_account_id);

        // Clearing it removes the company's own row only.
        $this->post('/jnt/accounts/mapping', ['mappings' => [self::UNTAGGED => null]])->assertRedirect();
        $this->assertArrayNotHasKey(self::UNTAGGED . '|incepxion', $this->mappings());
    }

    public function test_S_400_2_the_whole_form_with_such_a_page_saves_every_page(): void
    {
        [$al, $ai] = $this->seedPages();
        $pages =$this->get('/jnt/accounts/mapping')->assertOk()->viewData('pages')->all();

        // The form posts mappings[page] for every listed page.
        $form = array_fill_keys($pages, $ai->id);
        $this->post('/jnt/accounts/mapping', ['mappings' => $form])
            ->assertRedirect()->assertSessionHas('success', 'Page mappings saved.');
        $this->assertSame([
            'Old Spray Page|incepxion' => $ai->id,
            'Shop I|incepxion' => $ai->id,
            'Shop L|' => $al->id,
        ], $this->mappings());
    }

    public function test_S_400_3_another_companys_page_posted_by_hand_is_skipped_and_the_rest_saves(): void
    {
        [$al, $ai] = $this->seedPages();

        $this->post('/jnt/accounts/mapping', ['mappings' => ['Shop L' => $ai->id, 'Shop I' => $ai->id]])
            ->assertRedirect()->assertSessionHas('success', "Page mappings saved. 1 page was skipped (not this company's).");
        $this->assertSame(['Shop I|incepxion' => $ai->id, 'Shop L|' => $al->id], $this->mappings());

        // Clearing another company's page, a name of no company whose orders are another company's, and a name with no
        // orders at all: all skipped; likha's mapping stays.
        $this->post('/jnt/accounts/mapping', ['mappings' => ['Shop L' => null, 'Likha Only' => $ai->id, 'No Orders' => $ai->id,
            self::UNTAGGED => $ai->id]])
            ->assertRedirect()->assertSessionHas('success', "Page mappings saved. 3 pages were skipped (not this company's).");
        $this->assertSame(['Old Spray Page|incepxion' => $ai->id, 'Shop I|incepxion' => $ai->id, 'Shop L|' => $al->id],
            $this->mappings());

        // likha still lists and reads its own mapping.
        $this->signIn('likha');
        $r = $this->get('/jnt/accounts/mapping')->assertOk();
        $this->assertSame(['Likha Only', 'Shop L'], $r->viewData('pages')->all());
        $this->assertSame(['Shop L'], $r->viewData('mappings')->keys()->all());
    }

    public function test_S_400_4_one_company_saves_as_before_with_no_order_lookup(): void
    {
        $this->macro('Shop L');
        $this->macro(self::UNTAGGED);
        $this->signIn('likha');
        $this->assertTrue(Company::single());
        $acct = JntAccount::create(['label' => 'Acct L', 'eccompanyid' => 'E', 'customerid' => 'C']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->post('/jnt/accounts/mapping', ['mappings' => ['Shop L' => $acct->id, self::UNTAGGED => $acct->id, 'Any Name' => null]])
            ->assertRedirect()->assertSessionHas('success', 'Page mappings saved.');
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        $this->assertStringNotContainsString('macro_output', $sql);
        $this->assertStringNotContainsString('host_scope', $sql);
        $this->assertSame(['Old Spray Page|' => $acct->id, 'Shop L|' => $acct->id], $this->mappings());
    }

    public function test_S_400_5_an_account_of_another_company_is_refused_and_nothing_saves(): void
    {
        [$al, $ai] = $this->seedPages();
        $before = $this->mappings();

        $this->post('/jnt/accounts/mapping', ['mappings' => [self::UNTAGGED => $ai->id, 'Shop I' => $al->id]])->assertNotFound();
        $this->post('/jnt/accounts/mapping', ['mappings' => ['Shop I' => $ai->id, self::UNTAGGED => $al->id]])->assertNotFound();
        $this->assertSame($before, $this->mappings());
    }

    /**
     * Amendment 400-1 (the production case): Shop L is tagged to likha but has a few old orders tagged incepxion. It is
     * likha's page: not listed for incepxion, and a hand-posted mapping for it is skipped while incepxion's pages save.
     */
    public function test_S_400_6_a_page_tagged_to_another_company_with_old_orders_of_this_company_is_not_listed_or_saved(): void
    {
        [$al, $ai] = $this->seedPages();
        $this->stamp($this->macro('Shop L', ['ts_date' => '2025-12-01 10:00:00']), 'incepxion');
        $this->stamp($this->macro('Shop L', ['ts_date' => '2025-12-03 10:00:00']), 'incepxion');

        $r = $this->get('/jnt/accounts/mapping')->assertOk();
        $this->assertSame(['Old Spray Page', 'Shop I'], $r->viewData('pages')->all());

        $this->post('/jnt/accounts/mapping', ['mappings' => ['Shop L' => $ai->id, 'Shop I' => $ai->id, self::UNTAGGED => $ai->id]])
            ->assertRedirect()->assertSessionHas('success', "Page mappings saved. 1 page was skipped (not this company's).");
        $this->post('/jnt/accounts/mapping', ['mappings' => ['Shop L' => null]])
            ->assertRedirect()->assertSessionHas('success', "Page mappings saved. 1 page was skipped (not this company's).");
        $this->assertSame(['Old Spray Page|incepxion' => $ai->id, 'Shop I|incepxion' => $ai->id, 'Shop L|' => $al->id],
            $this->mappings());

        // likha still lists Shop L with its mapping.
        $this->signIn('likha');
        $r = $this->get('/jnt/accounts/mapping')->assertOk();
        $this->assertContains('Shop L', $r->viewData('pages')->all());
        $this->assertSame($al->id, (int) $r->viewData('mappings')->get('Shop L')?->jnt_account_id);
    }
}
