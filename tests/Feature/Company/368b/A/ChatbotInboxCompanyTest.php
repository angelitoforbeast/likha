<?php

namespace Tests\Feature\Company\S368b\A;

use App\Models\BotcakeChat;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, /chatbot/inbox: a user sees only the company's pages (S-368b.1), and every inbox call on another
 * company's page answers 404 (S-368b.2). One company: every page as today (S-368b.4).
 */
class ChatbotInboxCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_22_100000_widen_source_on_botcake_psids.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_inbox_indexes.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
        ]]);
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        $this->travelTo('2026-10-19 12:00:00');
        foreach (['1001' => 'Shop L', '2001' => 'Shop I'] as $id => $name) {
            $id = (string) $id;
            BotcakeChat::create(['page_id' => $id, 'page_name' => $name, 'psid' => '700' . $id[0], 'name' => 'Ana ' . $name, 'message' => 'Hi', 'payload' => [], 'received_at' => '2026-10-19 10:00:00']);
            DB::table('chatbot_customer_values')->insert(['page_id' => (int) $id, 'psid' => (int) ('700' . $id[0]), 'key' => 'color_' . $id, 'value' => 'red', 'updated_at' => now()]);
        }
        BotcakeChat::forgetPageMap();
    }

    private function signIn(string $co): void
    {
        $user = $this->user('CEO', $co . '-' . uniqid() . '@example.test');
        $this->userOf((int) $user->id, $co);
        $this->actingAs($user);
    }

    public function test_S_368b_1_the_inbox_lists_only_the_company_pages(): void
    {
        $this->twoCompanies();
        $this->signIn('likha');
        $this->get('/chatbot/inbox')->assertOk()->assertViewHas('pages', fn ($p) => array_keys($p) === ['Shop L']);

        $this->signIn('incepxion');
        $this->get('/chatbot/inbox')->assertOk()->assertViewHas('pages', fn ($p) => array_keys($p) === ['Shop I']);
    }

    public function test_S_368b_2_another_company_page_answers_404(): void
    {
        $this->twoCompanies();
        $this->signIn('likha');
        $this->getJson('/chatbot/inbox/conversations?page_id=1001')->assertOk()->assertJsonPath('rows.0.psid', '7001');
        $this->getJson('/chatbot/inbox/conversations?page_id=2001')->assertNotFound();
        $this->getJson('/chatbot/inbox/field-keys?page_id=2001')->assertNotFound();
        $this->getJson('/chatbot/inbox/thread?page_id=2001&psid=7002')->assertNotFound();
        $this->getJson('/chatbot/inbox/panel?page_id=2001&psid=7002')->assertNotFound();
        $this->postJson('/chatbot/inbox/pause', ['page_id' => '2001', 'psid' => '7002', 'paused' => true])->assertNotFound();
        $this->postJson('/chatbot/inbox/send', ['page_id' => '2001', 'psid' => '7002', 'text' => 'x'])->assertNotFound();

        $this->signIn('incepxion');
        $this->getJson('/chatbot/inbox/field-keys?page_id=2001')->assertOk()->assertJsonPath('keys.0.key', 'color_2001');
        $this->getJson('/chatbot/inbox/conversations?page_id=1001')->assertNotFound();
    }

    public function test_S_368b_4_one_company_sees_every_page(): void
    {
        $this->signIn('likha');
        $this->get('/chatbot/inbox')->assertOk()->assertViewHas('pages', fn ($p) => array_keys($p) === ['Shop I', 'Shop L']);
        $this->getJson('/chatbot/inbox/conversations?page_id=2001')->assertOk();
        $this->getJson('/chatbot/inbox/field-keys?page_id=1001')->assertOk();
    }
}
