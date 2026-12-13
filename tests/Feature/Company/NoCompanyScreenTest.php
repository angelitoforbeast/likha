<?php

namespace Tests\Feature\Company;

use App\Support\Company;
use App\Support\CompanyNoOwner;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/368b/D/JntCompanyTestCase.php';

/**
 * Spec 368c D9: the owner's "No company" screen lists the Pancake page ids and J&T senders whose rows belong to no
 * company (rows, last seen), from bounded reads; only the owner (a CEO of the server's own company) opens it.
 */
class NoCompanyScreenTest extends JntCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->jnt('Sender L', ['created_at' => '2026-12-01 10:00:00']);
        $this->jnt('Sender I');
        $this->jnt('Nobody', ['created_at' => '2026-12-02 08:00:00']);
        $this->jnt(' nobody ', ['created_at' => '2026-12-03 09:00:00']);
        $this->jnt('', []);
        $this->senderOf('Page Without Company', 'Orphan Sender');
        $this->jnt('Orphan Sender');
        foreach ([['111', 'Ana'], ['111', 'Ben'], ['222', 'Cy'], ['333', 'Di']] as [$id, $name]) {
            DB::table('pancake_conversations')->insert(['pancake_page_id' => $id, 'full_name' => $name, 'created_at' => '2026-12-01 10:00:00',
                'updated_at' => '2026-12-0' . ($name === 'Ben' ? '5' : '1') . ' 10:00:00']);
        }
        DB::table('pancake_id')->insert([['pancake_page_id' => '222', 'pancake_page_name' => 'Shop L'], ['pancake_page_id' => '333', 'pancake_page_name' => 'Old Page']]);
    }

    public function test_D9_the_owner_sees_the_rows_with_no_company(): void
    {
        $this->signIn('likha');
        $r = $this->get('/owner/no-company')->assertOk()->assertSee('Two or more companies are active on this server')
            ->assertSee('J&amp;T senders with no page mapping (rows still belong to the uploading company)', false);

        $this->assertSame([
            ['page_id' => '111', 'page' => null, 'why' => 'No page mapping', 'rows' => 2, 'last_seen' => '2026-12-05 10:00:00'],
            ['page_id' => '333', 'page' => 'Old Page', 'why' => 'The page has no company', 'rows' => 1, 'last_seen' => '2026-12-01 10:00:00'],
        ], $r->viewData('pancake'));

        $senders = $r->viewData('senders');
        // Spec 368e merge: a mapped sender always has a company (its host_scope, NULL = the server's), so 'Orphan Sender'
        // (mapped to a page with no company row) is no longer listed; only senders with no mapping are.
        $this->assertSame(['nobody'], array_column($senders, 'sender'), 'mapped senders and an empty sender are not listed; spellings are one sender');
        $this->assertSame([2, 'No sender mapping', '2026-12-03 09:00:00'], [$senders[0]['rows'], $senders[0]['why'], $senders[0]['last_seen']]);
    }

    public function test_D9_only_the_owner_opens_it(): void
    {
        $this->signIn('incepxion');
        $this->get('/owner/no-company')->assertNotFound();
        $this->signIn('likha', 'Marketing');
        $this->get('/owner/no-company')->assertNotFound();
        auth()->logout();
        $this->get('/owner/no-company')->assertRedirect();
    }

    public function test_D9_the_reads_are_bounded_by_id(): void
    {
        $this->signIn('likha');
        DB::enableQueryLog();
        $this->get('/owner/no-company')->assertOk();
        $reads = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_contains($q, 'group by')));
        $this->assertCount(2, $reads);
        foreach ($reads as $q) $this->assertStringContainsString('where id >= ?', $q);
    }

    public function test_D9_with_one_active_company_the_list_says_the_rows_are_the_server_company_s(): void
    {
        \Tests\Feature\Company\ActiveCompanies::onlyDefault();
        $this->signIn('likha');
        $this->assertFalse(Company::hidesUnowned());
        $this->get('/owner/no-company')->assertOk()->assertSee('One company is active on this server (likha)');
    }
}
