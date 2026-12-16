<?php

namespace Tests\Feature\Company\Slice368bD;

use App\Models\JntAccount;
use App\Support\Company;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/JntCompanyTestCase.php';

/** 368b slice D: sender mappings (page, page + item), J&T accounts and page mappings keep to the user's company. */
class JntMappingScreensTest extends JntCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->senderOf('Shop L', 'Item Sender L', 'Item Shop L');
        $this->senderOf('Shop I', 'Item Sender I', 'Item Shop I');
        $this->macro('Shop L', ['ts_date' => '2026-12-01 10:00:00']);
        $this->macro('Shop I', ['ts_date' => '2026-12-01 10:00:00']);
    }

    private function idOf(string $sender): int
    {
        return (int) DB::table('page_sender_mappings')->where('SENDER_NAME', $sender)->value('id');
    }

    public function test_S_368b_1_sender_mappings_list_only_the_users_company_pages(): void
    {
        $this->signIn('incepxion');
        $r = $this->get('/jnt/sender-name')->assertOk();
        $this->assertSame(['Shop I'], collect($r->viewData('mappings')->items())->pluck('PAGE')->unique()->values()->all());
        $this->assertSame(['Shop I'], $r->viewData('shopPageMap')->unique()->values()->all());

        $r = $this->get('/jnt/item-sender-name?date_from=2026-12-01&date_to=2026-12-01')->assertOk();
        $this->assertSame([['Shop I', 'Item Shop I', 'Item Sender I']],
            $r->viewData('rows')->map(fn ($x) => [$x->page, $x->item_name, $x->sender_name])->all());
    }

    public function test_S_368b_2_sender_mappings_of_another_company_cannot_be_written_or_deleted(): void
    {
        $this->signIn('incepxion');
        $this->post('/jnt/sender-name', ['bulk_data' => "Shop L\tNew L\nShop I\tNew I"])->assertRedirect();
        $this->assertFalse(DB::table('page_sender_mappings')->where('SENDER_NAME', 'New L')->exists());
        $this->assertTrue(DB::table('page_sender_mappings')->where('SENDER_NAME', 'New I')->exists());
        // Spec 368c D10: the shop-name check compares within the saving user's company only, so another company may map the
        // same shop name to its own page (whose waybill it is comes from its host_scope, amendment 1).
        $this->post('/jnt/sender-name', ['bulk_data' => "Shop I2\tSender L"])->assertRedirect();
        $this->assertSame(['Shop I2', 'Shop L'], DB::table('page_sender_mappings')->where('SENDER_NAME', 'Sender L')->orderBy('PAGE')->pluck('PAGE')->all());

        $this->post('/jnt/sender-name/delete/' . $this->idOf('Sender L'))->assertNotFound();
        $this->assertTrue(DB::table('page_sender_mappings')->where('SENDER_NAME', 'Sender L')->exists());
        $this->post('/jnt/sender-name/delete/' . $this->idOf('New I'))->assertRedirect();
        $this->assertFalse(DB::table('page_sender_mappings')->where('SENDER_NAME', 'New I')->exists());

        $this->post('/jnt/item-sender-name/save', ['page' => 'Shop L', 'item_name' => 'Item Shop L', 'sender_name' => 'X'])->assertNotFound();
        $this->assertSame('Item Sender L', DB::table('page_sender_mappings')->where('PAGE', 'Shop L')->whereNotNull('item_name')->value('SENDER_NAME'));
        $this->post('/jnt/item-sender-name/delete/' . $this->idOf('Item Sender L'))->assertNotFound();
        $this->assertTrue(DB::table('page_sender_mappings')->where('SENDER_NAME', 'Item Sender L')->exists());
        $this->post('/jnt/item-sender-name/save', ['page' => 'Shop I', 'item_name' => 'Item Shop I', 'sender_name' => 'Y'])->assertRedirect();
        $this->assertSame('Y', DB::table('page_sender_mappings')->where('PAGE', 'Shop I')->whereNotNull('item_name')->value('SENDER_NAME'));
    }

    public function test_S_368b_1_and_2_jnt_accounts_and_page_mappings_are_per_company(): void
    {
        $this->signIn('likha');
        $l = JntAccount::create(['label' => 'Acct L', 'eccompanyid' => 'E', 'customerid' => 'C']);
        $this->signIn('incepxion');
        $i = JntAccount::create(['label' => 'Acct I', 'eccompanyid' => 'E', 'customerid' => 'C']);
        DB::table('page_jnt_mappings')->insert([
            ['page' => 'Shop L', 'jnt_account_id' => $l->id, 'host_scope' => null, 'created_at' => now(), 'updated_at' => now()],
            ['page' => 'Shop I', 'jnt_account_id' => $i->id, 'host_scope' => 'incepxion', 'created_at' => now(), 'updated_at' => now()], // incepxion's own row (368d-C1)
        ]);

        $r = $this->get('/jnt/accounts')->assertOk();
        $this->assertSame(['Acct I'], $r->viewData('accounts')->pluck('label')->all());
        $r = $this->get('/jnt/accounts/mapping')->assertOk();
        $this->assertSame(['Shop I'], $r->viewData('pages')->all());
        $this->assertSame(['Shop I'], $r->viewData('mappings')->keys()->all());

        // Spec 400: another company's page is skipped (not saved), no longer a 404 for the whole form.
        $this->post('/jnt/accounts/mapping', ['mappings' => ['Shop L' => $i->id]])->assertRedirect();
        $this->post('/jnt/accounts/mapping', ['mappings' => ['Shop I' => $l->id]])->assertNotFound();
        $this->assertSame($l->id, (int) DB::table('page_jnt_mappings')->where('page', 'Shop L')->value('jnt_account_id'));
        $this->assertSame($i->id, (int) DB::table('page_jnt_mappings')->where('page', 'Shop I')->value('jnt_account_id'));
        $this->post('/jnt/accounts/mapping', ['mappings' => ['Shop I2' => $i->id]])->assertRedirect();
        $this->assertSame($i->id, (int) DB::table('page_jnt_mappings')->where('page', 'Shop I2')->value('jnt_account_id'));
    }

    public function test_S_368b_4_one_company_adds_no_sql(): void
    {
        config(['company.rows' => false]);
        Company::flush();
        $this->signIn('likha');
        DB::enableQueryLog();
        $this->get('/jnt/sender-name')->assertOk();
        $this->get('/jnt/item-sender-name?date_from=2026-12-01&date_to=2026-12-01')->assertOk();
        $this->get('/jnt/accounts/mapping')->assertOk();
        $this->post('/jnt/sender-name/delete/' . $this->idOf('Sender I'))->assertRedirect();
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        $this->assertStringNotContainsString('not in', $sql);
        $this->assertStringNotContainsString('select "PAGE" from "page_sender_mappings"', $sql);
    }
}
