<?php

namespace Tests\Feature\Company\S368e\E1;

require_once dirname(__DIR__, 2) . '/368d/C/SliceCTestCase.php';

use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368e item 2 (E2): with two active companies, a page name that already exists on the server (page settings in any
 * state, or orders that are not the company's) can be tagged to a company only by the owner. The review's proof (368d
 * review 2, ClaimUnownedPageTest): the second company's CEO claimed an old page name of the server company with one
 * Page Settings cell save, and then read its old orders.
 */
class PageNameClaimTest extends SliceCTestCase
{
    private function cell(string $page, string $value)
    {
        return $this->postJson('/chatblast/page-settings/cell', ['page_name' => $page, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $value]);
    }

    private function seesOrder(int $id): bool
    {
        return collect($this->get('/macro/gsheet/index')->assertOk()->viewData('records')->items())->pluck('id')->contains($id);
    }

    /** The review's proof: failed before (the cell save tagged the name and the old order showed up). */
    public function test_368e_2_the_second_company_cannot_claim_an_old_order_page_name(): void
    {
        $this->twoCompanies();
        $old = $this->macro('Old Shop', ['FULL NAME' => 'Server Co Buyer']); // historical order, no macro_output_pages row
        $this->signIn('incepxion');
        $this->assertFalse($this->seesOrder($old));

        $this->cell('Old Shop', '9009')->assertStatus(422)->assertJson(['error' => Company::PAGE_NAME_TAKEN]);
        $this->cell('  old  shop ', '9009')->assertStatus(422)->assertJson(['error' => Company::PAGE_NAME_TAKEN]);
        $this->from('/chatblast/page-settings')->post('/chatblast/page-settings', ['page_name' => 'Old Shop', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '9009'])
            ->assertRedirect('/chatblast/page-settings')->assertSessionHasErrors(['page_name' => Company::PAGE_NAME_TAKEN]);
        $this->postJson('/chatbot/pages', ['page_name' => 'Old Shop', 'page_id' => '9009', 'token' => 'tok-claim-1'])
            ->assertStatus(422)->assertJson(['error' => Company::PAGE_NAME_TAKEN]);

        Company::flush();
        $this->assertNull(Company::tagOf('Old Shop'));
        $this->assertSame(0, DB::table('page_settings')->whereRaw('LOWER(page_name) = ?', ['old shop'])->count());
        $this->assertFalse($this->seesOrder($old));
    }

    public function test_368e_2_a_page_settings_name_in_any_state_is_refused_too(): void
    {
        $this->twoCompanies();
        DB::table('page_settings')->insert(['page_name' => 'Retired Shop', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '1009',
            'active' => false, 'created_at' => now(), 'updated_at' => now()]);
        Company::flush();
        $this->signIn('incepxion');
        $this->cell('retired shop', '9010')->assertStatus(422)->assertJson(['error' => Company::PAGE_NAME_TAKEN]);
        // A likha admin (not the owner) may not tag it either: unowned rows are owner-only.
        $this->signIn('likha', 'Admin');
        $this->assertTrue(Company::pageNameTaken('Retired Shop'));
        $this->assertNull(Company::tagOf('Retired Shop'));
    }

    public function test_368e_2_the_owner_may_tag_it(): void
    {
        $this->twoCompanies();
        $old = $this->macro('Old Shop');
        $this->signIn('likha'); // a CEO of the server's company: the owner
        $this->cell('Old Shop', '1009')->assertOk();
        Company::flush();
        $this->assertSame('likha', Company::tagOf('Old Shop'));
        $this->assertTrue($this->seesOrder($old));
    }

    public function test_368e_2_a_new_name_and_the_company_s_own_unlisted_orders_are_not_refused(): void
    {
        $this->twoCompanies();
        // Incepxion's own orders saved before it added the page ("Page not in your page list"): its rows say incepxion.
        $mine = $this->macro('Shop New');
        $this->stamp($mine, 'incepxion');
        $this->signIn('incepxion');
        $this->assertFalse(Company::pageNameTaken('Shop New'));
        $this->cell('Shop New', '2009')->assertOk();
        $this->cell('Brand New Shop', '2010')->assertOk();
        Company::flush();
        $this->assertSame('incepxion', Company::tagOf('Shop New'));
        $this->assertSame('incepxion', Company::tagOf('Brand New Shop'));

        // A name whose orders are the server's (rows written by company:tag-own) stays refused for incepxion.
        $theirs = $this->macro('Server Old');
        $this->stamp($theirs, 'likha');
        $this->assertTrue(Company::pageNameTaken('Server Old'));
        // But the server company's admin may tag it: its orders are its own.
        $this->signIn('likha', 'Admin');
        $this->assertFalse(Company::pageNameTaken('Server Old'));
    }

    public function test_368e_2_one_company_no_read_and_no_refusal(): void
    {
        config(['company.rows' => false]);
        Company::flush();
        $this->macro('Old Shop');
        $sql = $this->sqlOf(fn () => $this->assertFalse(Company::pageNameTaken('Old Shop')));
        $this->assertSame([], $sql);
    }
}
