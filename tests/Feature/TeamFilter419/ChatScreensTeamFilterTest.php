<?php

namespace Tests\Feature\TeamFilter419;

use App\Models\BotcakeChat;
use App\Models\User;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/TeamFilter419TestCase.php';

/**
 * Spec 419 amendment 2: the Team filter on the chat inbox (/chatbot/inbox and its per-page calls), the chats
 * (/chatblast/chats, /chatbot/chats), Chatblast (its sequences' and messages' counts) and the chatbot sequences. Picking
 * teams narrows to their pages; a team the person does not reach, or a forged id, never widens; "All teams" (or no pick)
 * is today's result, switch on or off.
 */
class ChatScreensTeamFilterTest extends TeamFilter419TestCase
{
    private array $seq = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-19 12:00:00');
        foreach (['2001' => self::I, '2002' => self::I2] as $id => $name) {
            $id = (string) $id;
            BotcakeChat::create(['page_id' => $id, 'page_name' => $name, 'psid' => '700' . $id[3], 'name' => 'Ana ' . $name, 'message' => 'Hi', 'payload' => [], 'received_at' => '2026-10-19 10:00:00']);
        }
        BotcakeChat::forgetPageMap();
        $now = now();
        $this->seq['I'] = DB::table('chatbot_sequences')->insertGetId(['name' => 'Seq I name', 'host_scope' => 'incepxion', 'created_at' => $now, 'updated_at' => $now]);
        foreach ([[2001, 21], [2002, 22], [2002, 23]] as [$page, $psid]) {
            DB::table('chatbot_sequence_subscriptions')->insert(['sequence_id' => $this->seq['I'], 'page_id' => $page, 'psid' => $psid, 'status' => 'active',
                'current_step' => 0, 'created_at' => $now, 'updated_at' => $now]);
        }
        $msg = DB::table('chatblast_messages')->insertGetId(['name' => 'Msg I name', 'versions' => json_encode(['Hello']), 'host_scope' => 'incepxion', 'created_at' => $now, 'updated_at' => $now]);
        $this->seq['camp'] = DB::table('chatblast_campaigns')->insertGetId(['kind' => 'k419tf', 'name' => 'Camp I', 'statuses' => json_encode(['Delivered']),
            'window_days' => 3, 'days' => json_encode([['Hello']]), 'step_messages' => json_encode([$msg]),
            'mode' => 'manual', 'active' => true, 'host_scope' => 'incepxion', 'created_at' => $now, 'updated_at' => $now]);
        foreach ([self::I => 1, self::I2 => 2] as $page => $n) {
            for ($i = 0; $i < $n; $i++) {
                DB::table('botcake_messages')->insert(['page_name' => $page, 'waybill' => "W{$page}{$i}", 'kind' => 'k419tf', 'day' => 1, 'version' => 'A',
                    'status' => 'sent', 'sent_at' => $now, 'is_test' => false, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    /** @return list<string> the page names the inbox offers */
    private function inboxPages(User $user, string $query = ''): array
    {
        return array_keys($this->signedAs($user)->get('/chatbot/inbox' . $query)->assertOk()->viewData('pages'));
    }

    public function test_the_inbox_shows_the_filter_only_to_people_spanning_two_teams(): void
    {
        $this->switchOn();
        foreach ([[$this->ceo, true], [$this->manager, true], [$this->staff, false], [$this->staffB, false]] as [$u, $shows]) {
            $html = (string) $this->signedAs($u)->get('/chatbot/inbox')->assertOk()->getContent();
            $this->assertSame($shows, str_contains($html, 'data-team-filter'), $u->name);
            if ($shows) {
                $this->assertStringContainsString('All teams', $html);
                $this->assertStringContainsString('value="' . self::A . '"', $html);
                $this->assertStringContainsString('>Beta</span>', $html);
                $this->assertStringContainsString('team-filter:', $html);
            }
        }
        // Switch off: every page of the company for everyone, so everyone spans both teams.
        \App\Support\OrgChart\TeamPages::setByChart('incepxion', false);
        $this->assertStringContainsString('data-team-filter', (string) $this->signedAs($this->staff)->get('/chatbot/inbox')->getContent());
    }

    public function test_the_inbox_narrows_to_the_picked_teams(): void
    {
        $this->switchOn();
        $this->assertSame([self::I, self::I2], $this->inboxPages($this->manager));
        $this->assertSame([self::I2], $this->inboxPages($this->manager, self::teams(self::B)));
        $this->assertSame([self::I], $this->inboxPages($this->manager, self::teams(self::A)));
        $this->assertSame([self::I, self::I2], $this->inboxPages($this->manager, self::teams(self::A, self::B)));
        $this->assertSame([self::I2], $this->inboxPages($this->ceo, self::teams(self::B)));
        // The picked teams show as picked.
        $html = (string) $this->signedAs($this->manager)->get('/chatbot/inbox' . self::teams(self::B))->getContent();
        $this->assertMatchesRegularExpression('/value="' . self::B . '"\s+checked/', $html);
        $this->assertMatchesRegularExpression('/<span class="tf-text truncate">Beta<\/span>/', $html);

        // The page calls: a page outside the picked teams is not found; the picked team's page answers.
        $this->signedAs($this->manager);
        $this->getJson('/chatbot/inbox/conversations?page_id=2001', self::header(self::B))->assertNotFound();
        $this->getJson('/chatbot/inbox/conversations?page_id=2002', self::header(self::B))->assertOk()->assertJsonPath('rows.0.psid', '7002');
        $this->getJson('/chatbot/inbox/conversations?page_id=2001')->assertOk();
    }

    public function test_the_inbox_never_widens(): void
    {
        $this->switchOn();
        // Team A's staff asking for team B: team A's pages, never Shop I2.
        $this->assertSame([self::I], $this->inboxPages($this->staff, self::teams(self::B)));
        $this->assertSame([self::I], $this->inboxPages($this->staff, self::teams('b99999999999')));
        $this->signedAs($this->staff)->getJson('/chatbot/inbox/conversations?page_id=2002', self::header(self::B))->assertNotFound();
        $this->signedAs($this->staff)->getJson('/chatbot/inbox/conversations?page_id=2001', self::header(self::B))->assertOk();
        // Not placed: none, whatever is picked.
        $this->assertSame([], $this->inboxPages($this->oic, self::teams(self::A, self::B)));
        // A forged id is "All teams".
        $this->assertSame([self::I, self::I2], $this->inboxPages($this->ceo, self::teams('forged')));
    }

    public function test_the_inbox_with_all_teams_is_as_before_switch_on_and_off(): void
    {
        foreach ([$this->staff, $this->staffB, $this->manager, $this->oic, $this->ceo] as $u) $this->assertSame([self::I, self::I2], $this->inboxPages($u));
        // Switch off, a pick still narrows (the person sees every page).
        $this->assertSame([self::I], $this->inboxPages($this->staffB, self::teams(self::A)));
        $this->switchOn();
        $want = [[$this->staff, [self::I]], [$this->staffB, [self::I2]], [$this->manager, [self::I, self::I2]], [$this->oic, []], [$this->ceo, [self::I, self::I2]]];
        foreach ($want as [$u, $pages]) $this->assertSame($pages, $this->inboxPages($u), $u->name);
    }

    public function test_the_chats_narrow_to_the_picked_teams_and_never_widen(): void
    {
        $chats = function (User $u, string $query = '') {
            $r = $this->signedAs($u)->get('/chatblast/chats' . $query)->assertOk();

            return [collect($r->viewData('chats')->items())->pluck('page_id')->map(fn ($p) => (string) $p)->sort()->values()->all(),
                $r->viewData('pages')->pluck('page_id')->map(fn ($p) => (string) $p)->sort()->values()->all()];
        };
        $both = [['2001', '2002'], ['2001', '2002']];
        // Switch off, All teams: as before.
        foreach ([$this->staff, $this->manager, $this->ceo] as $u) $this->assertSame($both, $chats($u));
        $this->assertSame([['2002'], ['2002']], $chats($this->ceo, self::teams(self::B)));

        $this->switchOn();
        $this->assertSame($both, $chats($this->manager));
        $this->assertSame([['2001'], ['2001']], $chats($this->manager, self::teams(self::A)));
        $this->assertSame([['2002'], ['2002']], $this->chatsOn('/chatbot/chats', $this->manager, self::teams(self::B)));
        // Never wider: team A's staff asking for team B, a forged id.
        $this->assertSame([['2001'], ['2001']], $chats($this->staff, self::teams(self::B)));
        $this->assertSame([[], []], $chats($this->oic, self::teams(self::B)));
        $this->assertSame($both, $chats($this->ceo, self::teams('forged')));
    }

    private function chatsOn(string $url, User $u, string $query): array
    {
        $r = $this->signedAs($u)->get($url . $query)->assertOk();

        return [collect($r->viewData('chats')->items())->pluck('page_id')->map(fn ($p) => (string) $p)->sort()->values()->all(),
            $r->viewData('pages')->pluck('page_id')->map(fn ($p) => (string) $p)->sort()->values()->all()];
    }

    public function test_sequences_count_the_picked_teams_subscribers(): void
    {
        $active = fn (User $u, string $query = '') => (int) ($this->signedAs($u)->get('/chatbot/sequences' . $query)->assertOk()->viewData('counts')[$this->seq['I']]['active'] ?? 0);
        $subs = fn (User $u, string $query = '') => $this->signedAs($u)->get('/chatbot/sequences/' . $this->seq['I'] . '/subscribers' . $query)->assertOk()->viewData('rows')->pluck('page_id')->map(fn ($p) => (int) $p)->sort()->values()->all();
        $this->assertSame(3, $active($this->ceo));
        $this->assertSame(2, $active($this->ceo, self::teams(self::B)));
        $this->switchOn();
        $this->assertSame(3, $active($this->manager));
        $this->assertSame(1, $active($this->manager, self::teams(self::A)));
        $this->assertSame([2002, 2002], $subs($this->manager, self::teams(self::B)));
        $this->assertSame([2001, 2002, 2002], $subs($this->manager));
        $this->assertSame(1, $active($this->staff, self::teams(self::B)));
        $this->assertSame([2001], $subs($this->staff, self::teams(self::B)));
    }

    public function test_chatblast_counts_the_picked_teams_messages(): void
    {
        $this->switchOn();
        $sent = fn (User $u, array $h = []) => collect($this->signedAs($u)->getJson('/chatblast/sequence/data', $h)->assertOk()->json('campaigns'))->firstWhere('id', $this->seq['camp'])['today']['sent'];
        $total = fn (User $u, array $h = []) => array_sum($this->signedAs($u)->getJson('/chatblast/campaigns/data', $h)->assertOk()->json('messages.*.sent_total'));
        $this->assertSame(3, $sent($this->manager));
        $this->assertSame(2, $sent($this->manager, self::header(self::B)));
        $this->assertSame(1, $sent($this->manager, self::header(self::A)));
        $this->assertSame(3, $total($this->ceo));
        $this->assertSame(2, $total($this->ceo, self::header(self::B)));
        // The page list (what a sequence may name) stays the person's.
        $this->assertSame([self::I, self::I2], $this->signedAs($this->manager)->getJson('/chatblast/sequence/data', self::header(self::A))->json('pages'));
        // Never wider.
        $this->assertSame(1, $sent($this->staff, self::header(self::B)));
        $this->assertSame(0, $sent($this->oic, self::header(self::A, self::B)));
    }
}

