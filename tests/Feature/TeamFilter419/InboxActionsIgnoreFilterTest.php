<?php

namespace Tests\Feature\TeamFilter419;

use App\Models\BotcakeChat;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/TeamFilter419TestCase.php';

/**
 * Spec 419-5 item 3: the Team filter only narrows lists, never permissions. A person who picked one team in the filter
 * still opens, answers, pauses and subscribes on a page of their other team (the checks on one conversation follow the
 * org chart, TeamScope::byChart); the conversation list of a page outside the picked teams stays narrowed, and a page
 * outside the person's teams stays not found whatever is picked.
 */
class InboxActionsIgnoreFilterTest extends TeamFilter419TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-19 12:00:00');
        foreach (['2001' => self::I, '2002' => self::I2] as $id => $name) {
            $id = (string) $id;
            BotcakeChat::create(['page_id' => $id, 'page_name' => $name, 'psid' => '700' . $id[3], 'name' => 'Ana ' . $name, 'message' => 'Hi', 'payload' => [], 'received_at' => '2026-10-19 10:00:00']);
        }
        BotcakeChat::forgetPageMap();
        DB::table('app_settings')->updateOrInsert(['key' => \App\Http\Controllers\ChatbotInboxController::ROLES_SETTING], ['value' => json_encode(['Marketing Staff 1', 'Marketing - OIC'])]);
    }

    public function test_a_page_of_the_other_team_answers_with_one_team_picked(): void
    {
        $this->switchOn();
        $this->signedAs($this->manager);
        $beta = self::header(self::B);

        // Shop I (page 2001) is team Alpha's; the manager reaches both teams and picked Beta.
        $this->getJson('/chatbot/inbox/thread?page_id=2001&psid=7001', $beta)->assertOk();
        $this->getJson('/chatbot/inbox/panel?page_id=2001&psid=7001', $beta)->assertOk();
        $this->postJson('/chatbot/inbox/pause', ['page_id' => '2001', 'psid' => '7001', 'paused' => false], $beta)->assertOk();
        // Send and sequence get past the page check to their own answer (nothing is sent: no text, no sequence).
        $this->postJson('/chatbot/inbox/send', ['page_id' => '2001', 'psid' => '7001', 'text' => ''], $beta)->assertStatus(422)->assertJsonPath('error', 'Type a message or attach an image link.');
        $this->postJson('/chatbot/inbox/sequence', ['page_id' => '2001', 'psid' => '7001', 'action' => 'none', 'sequence_id' => '1'], $beta)->assertStatus(422)->assertJsonPath('error', 'Pick a sequence.');
        $this->assertSame(0, DB::table('chatbot_replies')->count());

        // The list of a page outside the picked teams stays narrowed.
        $this->getJson('/chatbot/inbox/conversations?page_id=2001', $beta)->assertNotFound();
    }

    public function test_picking_never_widens(): void
    {
        $this->switchOn();
        // Team Alpha's staff picking Beta: Shop I2 (page 2002) is still not theirs.
        $this->signedAs($this->staff);
        $beta = self::header(self::B);
        $this->postJson('/chatbot/inbox/pause', ['page_id' => '2002', 'psid' => '7002', 'paused' => false], $beta)->assertNotFound();
        $this->getJson('/chatbot/inbox/thread?page_id=2002&psid=7002', $beta)->assertNotFound();
        $this->postJson('/chatbot/inbox/pause', ['page_id' => '2001', 'psid' => '7001', 'paused' => false], $beta)->assertOk();
    }
}
