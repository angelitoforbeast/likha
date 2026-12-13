<?php

namespace Tests\Feature\Company\S368d\A;

require_once __DIR__ . '/../../368b/D/JntCompanyTestCase.php';

use App\Models\BotcakeMessage;
use App\Models\User;
use App\Services\Chatbot\PageCompany;
use App\Support\Company;
use App\Support\CompanyOwnTags;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

/**
 * Spec 368d slice A item 3: company:activate refuses while a page or user of the server's own company has no company row
 * and lists them; company:tag-own [--dry-run] tags them in logged batches; after it the activation goes through and the
 * server's company keeps all its pages, orders and sends.
 *
 * The server today: likha (default) with pages and users that never had a company row. Incepxion's pages and users moved
 * in (data move, spec 372) with their rows, inactive.
 */
class ActivationTagOwnTest extends JntCompanyTestCase
{
    private User $own;
    private User $moved;

    protected function setUp(): void
    {
        parent::setUp();
        // Today's server: pages and users with no company row.
        foreach (['Shop L' => '1001', 'shop  l2' => '1002'] as $page => $id) {
            DB::table('page_settings')->insert(['page_name' => $page, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $id, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->own = User::create(['name' => 'Own', 'email' => 'own@example.test', 'password' => Hash::make('x')]);
        // Moved in, inactive: their rows say incepxion (written as the data move does, past the tag guard).
        DB::table('page_settings')->insert([
            ['page_name' => 'Shop I', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '2001', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['page_name' => 'Shop I', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'incepxion', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->moved = User::create(['name' => 'Moved', 'email' => 'moved@example.test', 'password' => Hash::make('x')]);
        DB::table('app_settings')->insert(['key' => Company::USER_PREFIX . $this->moved->id, 'value' => 'incepxion']);
        // The reserved "all pages" row is not a page.
        DB::table('page_settings')->insert(['page_name' => Company::ALL_PAGE, 'provider' => 'botcake', 'key' => 'flow_name', 'value' => 'Shipping', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        Company::flush();
    }

    public function test_item3_activation_refuses_and_lists_the_untagged_pages_and_users(): void
    {
        $this->artisan('company:activate', ['company' => 'incepxion'])
            ->expectsOutputToContain('2 page(s) and 1 user(s)')
            ->expectsOutputToContain('Shop L')
            ->expectsOutputToContain('own@example.test')
            ->expectsOutputToContain('php artisan company:tag-own')
            ->assertExitCode(1);
        $this->assertFalse(Company::isActive('incepxion'));
        $this->assertNull(DB::table('app_settings')->where('key', Company::activeKey('incepxion'))->value('value'));
    }

    public function test_item3_the_dry_run_writes_nothing(): void
    {
        $before = [DB::table('page_settings')->count(), DB::table('app_settings')->count()];
        $this->artisan('company:tag-own', ['--dry-run' => true])
            ->expectsOutputToContain('Would tag 2 page(s) as likha: Shop L, shop  l2')
            ->expectsOutputToContain('#' . $this->own->id . ' own@example.test')
            ->expectsOutputToContain('Dry run: would tag 2 page(s) and 1 user(s) as likha.')
            ->assertExitCode(0);
        $this->assertSame($before, [DB::table('page_settings')->count(), DB::table('app_settings')->count()]);
    }

    public function test_item3_after_tag_own_the_activation_succeeds_and_likha_keeps_its_pages_orders_and_sends(): void
    {
        Log::spy();
        $order = $this->macro('Shop L');
        BotcakeMessage::create(['page_name' => 'Shop L', 'waybill' => 'WB1', 'kind' => 'in_transit', 'day' => 1, 'psid' => 'p1',
            'text' => 'Hi', 'status' => 'ready', 'is_test' => false, 'dedupe_key' => 'WB1|in_transit|1']);

        $this->artisan('company:tag-own')->expectsOutputToContain('Tagged 2 page(s) and 1 user(s) as likha.')->assertExitCode(0);
        Log::shouldHaveReceived('notice')->with(CompanyOwnTags::LOG, \Mockery::on(fn ($c) => $c['kind'] === 'pages' && $c['count'] === 2))->once();
        Log::shouldHaveReceived('notice')->with(CompanyOwnTags::LOG, \Mockery::on(fn ($c) => $c['kind'] === 'users' && $c['count'] === 1 && $c['first'] === $this->own->id))->once();
        // The moved company's rows are untouched; a second run has nothing to do.
        $this->assertSame('incepxion', DB::table('app_settings')->where('key', Company::USER_PREFIX . $this->moved->id)->value('value'));
        $this->artisan('company:tag-own')->expectsOutputToContain('nothing to tag')->assertExitCode(0);

        $this->artisan('company:activate', ['company' => 'incepxion'])->expectsOutputToContain('incepxion is active on this server. Active: likha, incepxion.')->assertExitCode(0);
        $this->assertTrue(Company::hidesUnowned());

        // Pages: each spelling of the server's pages is still likha's (D9 would have left them with no company).
        $this->assertSame('likha', Company::ofPage('Shop L'));
        $this->assertSame('likha', Company::ofPage('SHOP L2'));
        $this->assertSame('likha', Company::ofPageId('1002'));
        $this->assertSame('incepxion', Company::ofPage('Shop I'));
        $this->assertSame('likha', Company::ofUser($this->own));
        // Orders: likha's staff still read the order.
        $this->assertSame([$order], Company::as('likha', fn () => Company::scope(DB::table('macro_output'), 'PAGE')->pluck('id')->map(fn ($v) => (int) $v)->all()));
        $this->assertSame([], Company::as('incepxion', fn () => Company::scope(DB::table('macro_output'), 'PAGE')->pluck('id')->all()));
        // Sends: the send path still serves the page as likha's.
        $this->assertSame('likha', PageCompany::of('Shop L'));
        $this->assertSame(1, Company::as('likha', fn () => Company::scope(BotcakeMessage::query(), 'page_name')->count()));
    }

    public function test_item3_without_tag_own_the_server_s_pages_would_have_no_company(): void
    {
        // What the refusal protects: activated directly (as 368c allowed), likha's own pages belong to no company (D9).
        \Tests\Feature\Company\ActiveCompanies::activate('incepxion');
        $this->assertNull(Company::ofPage('Shop L'));
    }

    public function test_item3_an_unknown_company_and_the_server_s_own_are_answered_as_before(): void
    {
        $this->artisan('company:activate', ['company' => 'acme'])->expectsOutputToContain('Unknown company: acme')->assertExitCode(1);
        $this->artisan('company:activate', ['company' => 'likha'])->assertExitCode(0);
    }
}
