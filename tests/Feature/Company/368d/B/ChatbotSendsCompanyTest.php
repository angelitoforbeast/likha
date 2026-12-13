<?php

namespace Tests\Feature\Company\S368d\B;

require_once __DIR__ . '/../../368b/D/JntCompanyTestCase.php';

use App\Models\BotcakeChat;
use App\Models\ChatblastBroadcast;
use App\Services\BotcakeAccounts;
use App\Services\Broadcast;
use App\Services\Chatblast;
use App\Services\ChatblastSender;
use App\Services\Chatbot\AdGroups;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

/**
 * Spec 368d slice B, items 1 and 3 to 6, with two active companies: Shop L is likha (the server's company, page id
 * 1001), Shop I is incepxion (2001). Each item also has its one-company check (the SQL of today, or the same result).
 */
class ChatbotSendsCompanyTest extends JntCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $s = app(PageSettings::class);
        foreach (['Shop L' => '1001', 'Shop I' => '2001'] as $page => $id) {
            $s->set($page, 'botcake', 'page_id', $id);
            $s->set($page, 'botcake', 'token', 'tok-' . $id);
            $s->set($page, 'botcake', 'flow.shipping', '11');
            $s->set($page, 'botcake', 'field.message', '22');
        }
        BotcakeChat::forgetPageMap();
        Company::flush();
    }

    private function oneCompany(): void
    {
        config(['company.rows' => false]);
        Company::flush();
        $this->assertTrue(Company::single());
    }

    /** @return array<int, string> the SQL run by $fn */
    private function sql(callable $fn): array
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $fn();
        $out = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return $out;
    }

    // ---- 1. Broadcast::pages() and validate() ----

    public function test_368d_b1_a_broadcast_cannot_be_made_on_another_company_s_page(): void
    {
        $this->signIn('incepxion');
        $this->postJson('/chatblast/broadcast/preview', ['pages' => ['Shop L'], 'text' => 'Hello', 'orders' => 'any', 'phone' => 'any'])
            ->assertStatus(422)->assertJson(['error' => 'Unknown page: Shop L.']);
        $this->assertSame(0, ChatblastBroadcast::withoutGlobalScope('company')->count(), 'nothing saved');

        $this->assertSame(['Shop I'], app(Broadcast::class)->pages());
        $this->postJson('/chatblast/broadcast/preview', ['pages' => ['Shop I'], 'text' => 'Hello', 'orders' => 'any', 'phone' => 'any'])->assertOk();
        $this->assertSame(['Shop I'], ChatblastBroadcast::withoutGlobalScope('company')->sole()->pages);
        $this->assertSame(['Shop L'], Company::as('likha', fn () => app(Broadcast::class)->pages()));
    }

    public function test_368d_b1_one_company_the_page_list_is_today_s_query_and_every_page(): void
    {
        $this->oneCompany();
        $settings = app(PageSettings::class);
        $today = $this->sql(fn () => $settings->pagesWith('botcake', Chatblast::REQUIRED));
        $now = $this->sql(fn () => $this->assertSame(['Shop I', 'Shop L'], app(Broadcast::class)->pages()));
        $this->assertSame($today, $now);
    }

    // ---- 3. AutoChatblast ----

    public function test_368d_b3_one_company_s_failing_pass_does_not_stop_the_next_company_s(): void
    {
        Process::fake();
        $passes = new \ArrayObject();
        $this->mock(Chatblast::class, fn ($m) => $m->shouldReceive('refreshIfDue')->andReturn(null));
        $this->mock(ChatblastSender::class, fn ($m) => $m->shouldReceive('paused')->andReturnUsing(function () use ($passes) {
            $passes[] = Company::current();
            if (Company::current() === 'likha') throw new \RuntimeException('likha pass failed');

            return true; // paused: the pass ends here
        }));

        $this->artisan('chatblast:auto')->assertSuccessful();
        $this->assertSame(['likha', 'incepxion'], $passes->getArrayCopy());
        $this->assertSame('likha', Company::current());

        $passes->exchangeArray([]);
        $this->oneCompany();
        $this->artisan('chatblast:auto')->assertSuccessful();
        $this->assertSame(['likha'], $passes->getArrayCopy(), 'one company: one pass, as before');
    }

    // ---- 4. AdGroups::storeParents ----

    public function test_368d_b4_ad_catalog_rows_carry_the_company_they_were_found_for(): void
    {
        Company::as('incepxion', fn () => AdGroups::storeParents('9001', '8001', '7001'));
        Company::as('likha', fn () => AdGroups::storeParents('9002', '8002', '7002'));

        $this->assertSame('incepxion', DB::table('ad_catalog')->where('ad_id', '9001')->value('host_scope'));
        $this->assertNull(DB::table('ad_catalog')->where('ad_id', '9002')->value('host_scope'));
    }

    public function test_368d_b4_one_company_the_ad_catalog_insert_is_today_s(): void
    {
        $this->oneCompany();
        $sql = $this->sql(fn () => AdGroups::storeParents('9003', '8003', '7003'));
        $this->assertCount(1, $sql);
        $this->assertStringNotContainsString('host_scope', $sql[0]);
        $this->assertStringContainsString('"ad_catalog" ("ad_id", "ad_set_id", "campaign_id", "created_at", "updated_at")', $sql[0]);
    }

    // ---- 5. BotcakeAccounts "Update tokens" ----

    private function fakeBotcake(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory()); // the base case's catch-all fake would answer first
        Http::fake(function (HttpRequest $r) {
            if (str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/integration_page/list_access_token')) {
                return Http::response([['page_id' => '1001', 'public_token' => 'new-1001-botcake'], ['page_id' => '2001', 'public_token' => 'new-2001-botcake']]);
            }

            return Http::response(['data' => [], 'meta' => ['next_cursor' => null], 'success' => true]);
        });
    }

    public function test_368d_b5_update_tokens_writes_only_the_company_s_own_pages(): void
    {
        $this->fakeBotcake();
        $updated = Company::as('incepxion', function () {
            $accounts = app(BotcakeAccounts::class);
            $added = $accounts->add('Account I', str_repeat('a', 24) . '.account-i-token', null);
            $this->assertNull($added['error']);

            return $accounts->updateTokens($added['id'], null);
        });

        $this->assertSame(['error' => null, 'updated' => ['Shop I']], $updated);
        $s = app(PageSettings::class);
        PageSettings::forget('Shop L');
        PageSettings::forget('Shop I');
        $this->assertSame('tok-1001', $s->get('Shop L', 'botcake', 'token'), 'likha\'s page keeps its token');
        $this->assertSame('new-2001-botcake', $s->get('Shop I', 'botcake', 'token'));
    }

    public function test_368d_b5_one_company_update_tokens_writes_every_page_as_before(): void
    {
        $this->oneCompany();
        $this->fakeBotcake();
        $accounts = app(BotcakeAccounts::class);
        $added = $accounts->add('Account', str_repeat('a', 24) . '.account-token', null);
        $this->assertSame(['error' => null, 'updated' => ['Shop I', 'Shop L']], $accounts->updateTokens($added['id'], null));
    }

    // ---- 6. /order-encode/telesms resend ----

    private function telesmsOrder(string $page): int
    {
        $id = $this->macro($page);
        DB::table('macro_output_telesms')->insert(['macro_output_id' => $id, 'state' => 'failed:500', 'ts_date' => '2026-12-01', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_368d_b6_resend_of_another_company_s_order_is_404(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $l = $this->telesmsOrder('Shop L');
        $i = $this->telesmsOrder('Shop I');

        $this->signIn('incepxion');
        $this->post('/order-encode/telesms/' . $l . '/resend')->assertNotFound();
        $this->assertSame('failed:500', DB::table('macro_output_telesms')->where('macro_output_id', $l)->value('state'), 'untouched');
        $this->post('/order-encode/telesms/' . $i . '/resend')->assertRedirect('/order-encode/telesms');

        $this->signIn('likha');
        $this->post('/order-encode/telesms/' . $i . '/resend')->assertNotFound();
        $this->post('/order-encode/telesms/' . $l . '/resend')->assertRedirect('/order-encode/telesms');
    }

    public function test_368d_b6_one_company_resend_reads_no_order_company(): void
    {
        $l = $this->telesmsOrder('Shop L');
        $this->oneCompany();
        $this->signIn('likha');
        $sql = $this->sql(fn () => $this->post('/order-encode/telesms/' . $l . '/resend')->assertRedirect('/order-encode/telesms'));
        foreach ($sql as $q) {
            $this->assertStringNotContainsString('macro_output_pages', $q);
            $this->assertStringNotContainsString('select "PAGE" from "macro_output"', $q);
        }
    }
}
