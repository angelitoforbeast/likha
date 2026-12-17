<?php

namespace Tests\Feature\Scope419;

use App\Models\BotcakeChat;
use App\Models\User;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/Scope419TestCase.php';

/**
 * Spec 419: the chat inbox (/chatbot/inbox and its calls), the chats (/chatblast/chats) and the customers
 * (/chatblast/page-settings/customers) keep to the team's pages while the switch is on; switch off: as before.
 */
class ChatsTeamScopeTest extends Scope419TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-19 12:00:00');
        foreach (['2001' => self::I, '2002' => self::I2] as $id => $name) {
            $id = (string) $id;
            BotcakeChat::create(['page_id' => $id, 'page_name' => $name, 'psid' => '700' . $id[3], 'name' => 'Ana ' . $name, 'message' => 'Hi', 'payload' => [], 'received_at' => '2026-10-19 10:00:00']);
            DB::table('chatbot_customer_values')->insert(['page_id' => (int) $id, 'psid' => (int) ('700' . $id[3]), 'key' => 'color_' . $id, 'value' => 'red', 'updated_at' => now()]);
            DB::table('botcake_psids')->insert(['source' => 'api', 'status' => 'available', 'page' => $name, 'fb_name' => 'Buyer ' . $id,
                'psid' => '800' . $id[3], 'created_at' => now(), 'updated_at' => now()]);
        }
        BotcakeChat::forgetPageMap();
        // Marketing may reply in the inbox (the reply roles setting).
        DB::table('app_settings')->updateOrInsert(['key' => \App\Http\Controllers\ChatbotInboxController::ROLES_SETTING], ['value' => json_encode(['Marketing Staff 1', 'Marketing - OIC'])]);
    }

    /** @return list<string> the page names the inbox offers $user */
    private function inboxPages(User $user): array
    {
        return array_keys($this->signedAs($user)->get('/chatbot/inbox')->assertOk()->viewData('pages'));
    }

    public function test_inbox_lists_the_teams_pages_only_while_the_switch_is_on(): void
    {
        foreach ([$this->staff, $this->oic, $this->ceo] as $u) $this->assertSame([self::I, self::I2], $this->inboxPages($u));
        $this->switchOn();
        $this->assertSame([self::I], $this->inboxPages($this->staff));
        $this->assertSame([], $this->inboxPages($this->oic));
        $this->assertSame([self::I, self::I2], $this->inboxPages($this->ceo));
    }

    public function test_inbox_calls_on_another_page_answer_404_while_the_switch_is_on(): void
    {
        // Switch off: the staff reads Shop I2's chats, as before.
        $this->signedAs($this->staff)->getJson('/chatbot/inbox/conversations?page_id=2002')->assertOk()->assertJsonPath('rows.0.psid', '7002');
        $this->signedAs($this->staff)->getJson('/chatbot/inbox/field-keys?page_id=2002')->assertOk()->assertJsonPath('keys.0.key', 'color_2002');

        $this->switchOn();
        $this->signedAs($this->staff);
        $this->getJson('/chatbot/inbox/conversations?page_id=2001')->assertOk()->assertJsonPath('rows.0.psid', '7001');
        $this->getJson('/chatbot/inbox/conversations?page_id=2002')->assertNotFound();
        $this->getJson('/chatbot/inbox/field-keys?page_id=2002')->assertNotFound();
        $this->getJson('/chatbot/inbox/thread?page_id=2002&psid=7002')->assertNotFound();
        $this->getJson('/chatbot/inbox/panel?page_id=2002&psid=7002')->assertNotFound();
        $this->postJson('/chatbot/inbox/pause', ['page_id' => '2002', 'psid' => '7002', 'paused' => false])->assertNotFound();
        $this->postJson('/chatbot/inbox/send', ['page_id' => '2002', 'psid' => '7002', 'text' => 'x'])->assertNotFound();
        $this->postJson('/chatbot/inbox/sequence', ['page_id' => '2002', 'psid' => '7002', 'action' => 'subscribe', 'sequence_id' => '1'])->assertNotFound();
        $this->assertSame(0, DB::table('chatbot_replies')->count());
        // The team's page still answers.
        $this->getJson('/chatbot/inbox/thread?page_id=2001&psid=7001')->assertOk();
        $this->postJson('/chatbot/inbox/pause', ['page_id' => '2001', 'psid' => '7001', 'paused' => false])->assertOk();

        // Not placed: none. The CEO: every page.
        $this->signedAs($this->oic)->getJson('/chatbot/inbox/conversations?page_id=2001')->assertNotFound();
        $this->signedAs($this->ceo)->getJson('/chatbot/inbox/conversations?page_id=2002')->assertOk()->assertJsonPath('rows.0.psid', '7002');
    }

    public function test_chats_follow_the_team_while_the_switch_is_on(): void
    {
        $chats = function (User $u, string $query = '') {
            $r = $this->signedAs($u)->get('/chatblast/chats' . $query)->assertOk();

            return [collect($r->viewData('chats')->items())->pluck('page_id')->map(fn ($p) => (string) $p)->sort()->values()->all(),
                $r->viewData('pages')->pluck('page_id')->map(fn ($p) => (string) $p)->sort()->values()->all()];
        };
        $both = [['2001', '2002'], ['2001', '2002']];
        foreach ([$this->staff, $this->oic, $this->ceo] as $u) $this->assertSame($both, $chats($u));
        $this->signedAs($this->staff)->get('/chatblast/chats/customer?page_id=2002&psid=7002')->assertOk();

        $this->switchOn();
        $this->assertSame([['2001'], ['2001']], $chats($this->staff));
        $this->assertSame([[], ['2001']], $chats($this->staff, '?page_id=2002'));
        $this->assertSame([[], []], $chats($this->oic));
        $this->assertSame($both, $chats($this->ceo));
        $this->signedAs($this->staff)->get('/chatblast/chats/customer?page_id=2001&psid=7001')->assertOk();
        $this->signedAs($this->staff)->get('/chatblast/chats/customer?page_id=2002&psid=7002')->assertNotFound();
        $this->signedAs($this->oic)->get('/chatblast/chats/customer?page_id=2001&psid=7001')->assertNotFound();
        $this->signedAs($this->ceo)->get('/chatblast/chats/customer?page_id=2002&psid=7002')->assertOk();
        // The Setup box lists the team's pages too.
        $setup = $this->signedAs($this->staff)->get('/chatblast/chats')->viewData('setup');
        $this->assertSame([self::I], array_column($setup['pages'], 'name'));
    }

    public function test_customers_follow_the_team_while_the_switch_is_on(): void
    {
        $listed = fn (User $u, string $query = '') => collect($this->signedAs($u)->get('/chatblast/page-settings/customers' . $query)->assertOk()
            ->viewData('customers')->items())->pluck('psid')->all();
        foreach ([$this->staff, $this->oic, $this->ceo] as $u) {
            $this->assertSame(['8002'], $listed($u, '?page=' . urlencode(self::I2)));
            $this->assertSame([], $listed($u)); // no page chosen: the blank-page rows (another company's), as before
        }

        $this->switchOn();
        $this->assertSame(['8001'], $listed($this->staff, '?page=' . urlencode(self::I)));
        $this->signedAs($this->staff)->get('/chatblast/page-settings/customers?page=' . urlencode(self::I2))->assertNotFound();
        $this->signedAs($this->oic)->get('/chatblast/page-settings/customers?page=' . urlencode(self::I))->assertNotFound();
        $this->assertSame([], $listed($this->staff));
        $this->assertSame(['8002'], $listed($this->ceo, '?page=' . urlencode(self::I2)));
    }
}
