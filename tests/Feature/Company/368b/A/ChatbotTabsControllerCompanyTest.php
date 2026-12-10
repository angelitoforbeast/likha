<?php

namespace Tests\Feature\Company\S368b\A;

use App\Services\Chatbot\ChatbotSheet;
use App\Services\Chatbot\CustomerFields;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, the /chatbot Replies and Test tabs: the replies and comments of the day and the page pickers show
 * the company's pages only (S-368b.1); a reply, a test run or a customer field of another company's page is not found
 * (S-368b.2). One company: as today (S-368b.4).
 */
class ChatbotTabsControllerCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_11_08_100000_create_chatbot_comment_events_table.php',
        ]]);
        $this->app->instance(ChatbotSheet::class, new class extends ChatbotSheet {
            public function append(string $spreadsheetId, string $tab, array $row): ?string { throw new \LogicException('No sheet write in this test'); }
        });
        $this->travelTo('2026-10-19 12:00:00');
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        foreach ([1001, 2001] as $id) {
            DB::table('chatbot_replies')->insert(['page_id' => $id, 'psid' => 7001, 'node_id' => 'n2', 'kind' => 'send', 'content' => json_encode([['type' => 'text', 'text' => 'Hi ' . $id]]),
                'status' => 'sent', 'sent_at' => '2026-10-19 10:00:00']);
            DB::table('chatbot_comment_events')->insert(['page_id' => $id, 'comment_id' => 'c' . $id, 'from_id' => '7001', 'status' => 'sent', 'received_at' => '2026-10-19 10:00:00']);
            DB::table('chatbot_customer_values')->insert(['page_id' => $id, 'psid' => CustomerFields::TEST_PSID, 'key' => 'x', 'value' => '1', 'updated_at' => now()]);
        }
        \App\Models\BotcakeChat::forgetPageMap();
    }

    private function signIn(string $co): void
    {
        $user = $this->user('CEO', $co . '-' . uniqid() . '@example.test');
        $this->userOf((int) $user->id, $co);
        $this->actingAs($user);
    }

    private function replyId(int $pageId): int
    {
        return (int) DB::table('chatbot_replies')->where('page_id', $pageId)->value('id');
    }

    public function test_S_368b_1_replies_comments_and_pickers_are_the_company_pages(): void
    {
        $this->twoCompanies();
        $this->signIn('likha');
        $this->assertSame(['Shop L'], array_column($this->getJson('/chatbot/replies/data?date=2026-10-19')->assertOk()->json('rows'), 'page'));
        $this->assertSame(['Shop L'], array_column($this->getJson('/chatbot/replies/data?date=2026-10-19&kind=comments')->assertOk()->json('rows'), 'page'));
        $this->get('/chatbot/replies')->assertOk()->assertViewHas('pages', fn ($p) => array_keys($p) === ['Shop L']);
        $this->get('/chatbot/test')->assertOk()->assertViewHas('pages', fn ($p) => array_keys($p) === ['Shop L']);

        $this->signIn('incepxion');
        $this->assertSame(['Shop I'], array_column($this->getJson('/chatbot/replies/data?date=2026-10-19')->assertOk()->json('rows'), 'page'));
    }

    public function test_S_368b_2_another_company_row_or_page_is_not_found(): void
    {
        $this->twoCompanies();
        $this->signIn('likha');
        $this->getJson('/chatbot/replies/' . $this->replyId(1001))->assertOk();
        $this->getJson('/chatbot/replies/' . $this->replyId(2001))->assertNotFound();
        $this->postJson('/chatbot/test/reset', ['page_name' => 'Shop I'])->assertNotFound();
        $this->postJson('/chatbot/test/send', ['page_name' => 'Shop I', 'message' => 'hi'])->assertNotFound();
        $this->postJson('/chatbot/customer-fields', ['page_id' => '2001', 'psid' => '7001', 'key' => 'color', 'value' => 'red'])->assertNotFound();
        $this->assertSame(1, DB::table('chatbot_customer_values')->where('page_id', 2001)->count());

        $this->postJson('/chatbot/test/reset', ['page_name' => 'Shop L'])->assertOk();
        $this->assertSame(0, DB::table('chatbot_customer_values')->where('page_id', 1001)->count());
    }

    public function test_S_368b_4_one_company_sees_every_page(): void
    {
        $this->signIn('likha');
        $this->assertSame(['Shop I', 'Shop L'], array_column($this->getJson('/chatbot/replies/data?date=2026-10-19')->assertOk()->json('rows'), 'page'));
        $this->getJson('/chatbot/replies/' . $this->replyId(2001))->assertOk();
        $this->postJson('/chatbot/test/reset', ['page_name' => 'Shop I'])->assertOk();
    }
}
