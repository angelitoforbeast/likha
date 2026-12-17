<?php

namespace Tests\Feature\Company415;

use App\Models\BotcakeChat;
use App\Models\ChatbotSequence;
use App\Models\PageSetting;
use App\Models\User;
use App\Services\CompanyIsolation\SharedRows;
use App\Support\Company;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\TeamPages;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../Company/368b/D/JntCompanyTestCase.php';
require_once __DIR__ . '/CompanyIsolationWalkTest.php';

/**
 * Spec 415 done-when 2: each page the 414 walk found shared, per company (Likha, Incepxion, a new company) and, where its
 * data is by page, per team with the company's "Page access follows the org chart" switch off and on.
 *
 * World: Shop L (page id 1001) is Likha's; Shop I (2001) and Shop I2 (2002) are Incepxion's. Incepxion's chart puts Shop I
 * in team A, with a Marketing person (STAFF) in it. A sequence "Seq Shared" is Likha's and shared with Incepxion (its
 * subscribers are on both companies' pages); "Msg Both" is Likha's and sent by a sequence of each company.
 */
class ClosedPagesTest extends JntCompanyTestCase
{
    private const STAFF = 9415;
    private const NEW = 'walk-clinic';

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        foreach (['Shop L' => '1001', 'Shop I' => '2001', 'Shop I2' => '2002'] as $page => $pid) {
            PageSetting::create(['page_name' => $page, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $pid, 'active' => true]);
            foreach (['token', 'flow.shipping', 'field.message'] as $k) PageSetting::create(['page_name' => $page, 'provider' => 'botcake', 'key' => $k, 'value' => 'x', 'active' => true]);
        }
        BotcakeChat::forgetPageMap();
        Company::flush();
        $now = now();

        // Boardroom.
        foreach (['L' => null, 'I' => 'incepxion'] as $k => $host) {
            $this->id["agent{$k}"] = DB::table('br_agents')->insertGetId(['handle' => "AG{$k}", 'display_name' => "Agent {$k}x", 'role_type' => 'contributor',
                'provider' => 'openai', 'model' => 'm', 'host_scope' => $host, 'created_at' => $now, 'updated_at' => $now]);
            $this->id["group{$k}"] = DB::table('br_groups')->insertGetId(['name' => "Group {$k}x", 'host_scope' => $host, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('br_credentials')->insert(['agent_id' => $this->id["agent{$k}"], 'provider' => 'openai', 'secret_encrypted' => 'x', 'created_at' => $now, 'updated_at' => $now]);
        }

        // Chatbot sequences and their subscribers.
        foreach (['SeqL' => null, 'SeqI' => 'incepxion', 'SeqShared' => null] as $name => $host) {
            $this->id[$name] = DB::table('chatbot_sequences')->insertGetId(['name' => $name . ' name', 'host_scope' => $host, 'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('app_settings')->insert(['key' => SharedRows::SEQUENCES_SHARED, 'value' => json_encode(['incepxion' => [$this->id['SeqShared']]])]);
        $sub = fn (int $seq, int $page, int $psid) => DB::table('chatbot_sequence_subscriptions')->insert(['sequence_id' => $seq, 'page_id' => $page,
            'psid' => $psid, 'status' => 'active', 'current_step' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $sub($this->id['SeqShared'], 1001, 11);
        $sub($this->id['SeqShared'], 2001, 21);
        $sub($this->id['SeqShared'], 2002, 22);
        $sub($this->id['SeqI'], 2001, 23);
        $sub($this->id['SeqI'], 2002, 24);
        foreach ([[1001, 11, 'Cust L'], [2001, 21, 'Cust I'], [2002, 22, 'Cust I2']] as [$p, $s, $n]) {
            DB::table('botcake_chats')->insert(['page_id' => (string) $p, 'psid' => (string) $s, 'name' => $n, 'received_at' => $now]);
        }

        // Chatblast messages and the sequences that send them.
        foreach (['MsgL' => null, 'MsgI' => 'incepxion', 'MsgBoth' => null] as $name => $host) {
            $this->id[$name] = DB::table('chatblast_messages')->insertGetId(['name' => $name . ' name', 'versions' => json_encode(["{$name} text"]),
                'host_scope' => $host, 'created_at' => $now, 'updated_at' => $now]);
        }
        foreach (['L' => [null, ['MsgL', 'MsgBoth']], 'I' => ['incepxion', ['MsgI', 'MsgBoth']]] as $k => [$host, $msgs]) {
            $ids = array_map(fn ($m) => $this->id[$m], $msgs);
            $this->id["camp{$k}"] = DB::table('chatblast_campaigns')->insertGetId(['kind' => "k415{$k}", 'name' => "Camp {$k}x", 'statuses' => json_encode(['Delivered']),
                'window_days' => 3, 'days' => json_encode(array_map(fn ($m) => ["{$m} text"], $msgs)), 'step_messages' => json_encode($ids),
                'mode' => 'manual', 'active' => true, 'host_scope' => $host, 'created_at' => $now, 'updated_at' => $now]);
        }
        foreach (['Shop L' => 'k415L', 'Shop I' => 'k415I', 'Shop I2' => 'k415I'] as $page => $kind) {
            DB::table('botcake_messages')->insert(['page_name' => $page, 'waybill' => 'W' . $page, 'kind' => $kind, 'day' => 1, 'version' => 'A',
                'status' => 'sent', 'sent_at' => $now, 'is_test' => false, 'created_at' => $now, 'updated_at' => $now]);
        }

        // Order-encode final.
        foreach (['Shop L', 'Shop I', 'Shop I2'] as $page) {
            DB::table('order_encodes')->insert(['page' => $page, 'spreadsheet_id' => 's', 'tab' => 't', 'mode' => 'import', 'status' => 'done',
                'input' => '{}', 'macro_output_id' => $this->macro($page), 'created_at' => $now, 'updated_at' => $now]);
        }

        CompanyIsolationWalkTest::makeCompany(self::NEW, 'Walk Clinic');
        $this->teamA();
    }

    /** Incepxion's chart: team A holds Shop I, STAFF (Marketing) in it. The identity switch on (spec 389). */
    private function teamA(): void
    {
        DB::table('users')->insert(['id' => self::STAFF, 'name' => 'Staff A', 'email' => 'staff.a@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('employee_profiles')->updateOrInsert(['user_id' => self::STAFF], ['name' => 'Staff A', 'role' => 'Marketing Staff 1', 'status' => 'Active']);
        DB::table('app_settings')->updateOrInsert(['key' => Company::USER_PREFIX . self::STAFF], ['value' => 'incepxion']);
        $box = fn (int $n) => sprintf('a%011d', $n);
        $chart = ['v' => OrgChart::VERSION, 'adds' => [], 'boxes' => [
            ['id' => $box(1), 'title' => 'CEO', 'parent_id' => null, 'user_id' => null],
            ['id' => $box(3), 'title' => 'Team A', 'parent_id' => $box(1), 'user_id' => null],
            ['id' => $box(4), 'title' => 'Staff A', 'parent_id' => $box(3), 'user_id' => self::STAFF],
        ], 'org' => ['levels' => OrgChart::DEFAULT_LEVELS, 'team_level' => OrgChart::DEFAULT_TEAM_LEVEL,
            'roles' => ['CEO' => 'ceo', 'Marketing Staff 1' => 'staff'],
            'boxes' => [$box(3) => ['level' => 'team-leader', 'team' => ['name' => 'A', 'pages' => ['Shop I']]]], 'held' => []]];
        foreach (['company.incepxion.org_chart' => json_encode($chart), 'company.incepxion.org_chart_version' => '1', 'site_identity.enabled' => '1'] as $k => $v) {
            DB::table('app_settings')->updateOrInsert(['key' => $k], ['value' => $v]);
        }
        // Marketing opens /chatblast (the page access of the menu).
        $link = DB::table('nav_links')->where('route_url', '/chatblast')->value('id')
            ?? DB::table('nav_links')->insertGetId(['key' => 'chatblast415', 'label' => 'Chatblast', 'route_url' => '/chatblast', 'sort_order' => 99, 'is_active' => true]);
        DB::table('nav_link_role_visibility')->updateOrInsert(['nav_link_id' => $link, 'role' => 'Marketing Staff 1'], ['is_visible' => true]);
        Company::flush();
    }

    private function asCompany(string $co): User
    {
        if ($co === self::NEW) {
            $u = User::where('email', 'owner.walk@example.test')->firstOrFail();
            $this->actingAs($u);

            return $u;
        }

        return $this->signIn($co);
    }

    private function asStaff(): void
    {
        $this->actingAs(User::findOrFail(self::STAFF)->fresh());
    }

    // ---- Boardroom ----

    public function test_boardroom_roles_groups_and_keys_are_per_company(): void
    {
        foreach (['likha' => ['AGL', 'AGI'], 'incepxion' => ['AGI', 'AGL'], self::NEW => [null, 'AGL']] as $co => [$own, $other]) {
            $this->asCompany($co);
            foreach (['/boardroom/api/bootstrap', '/boardroom/api/agents'] as $url) {
                $handles = array_column($this->getJson($url)->assertOk()->json('agents'), 'handle');
                if ($own) $this->assertContains($own, $handles, "{$co} {$url}");
                $this->assertNotContains($other, $handles, "{$co} {$url}");
                $this->assertNotContains($co === 'likha' ? 'Group Ix' : 'Group Lx', array_column($this->getJson($url)->json('groups'), 'name'));
            }
            $foreign = $co === 'incepxion' ? $this->id['agentL'] : $this->id['agentI'];
            $this->getJson("/boardroom/api/agents/{$foreign}/lessons")->assertNotFound();
            $this->putJson("/boardroom/api/agents/{$foreign}", [])->assertNotFound();
        }
        // The bootstrap's "has key" is the company's own credential only.
        $this->asCompany('incepxion');
        $row = collect($this->getJson('/boardroom/api/bootstrap')->json('agents'))->firstWhere('handle', 'AGI');
        $this->assertTrue($row['has_key']);
    }

    public function test_boardroom_handle_is_unique_per_company(): void
    {
        $body = ['handle' => 'AGL', 'display_name' => 'Mine', 'role_type' => 'contributor', 'provider' => 'openai'];
        $this->asCompany('incepxion');
        $this->postJson('/boardroom/api/agents', $body)->assertOk();
        $this->assertSame('incepxion', DB::table('br_agents')->where('handle', 'AGL')->where('display_name', 'Mine')->value('host_scope'));
        $this->asCompany('likha');
        $this->postJson('/boardroom/api/agents', $body)->assertStatus(422)->assertJsonValidationErrors('handle');
    }

    public function test_a_running_meeting_reads_its_roles_by_id_whatever_the_company_of_the_work(): void
    {
        $owner = $this->asCompany('incepxion');
        $project = DB::table('br_projects')->insertGetId(['user_id' => $owner->id, 'name' => 'P', 'created_at' => now(), 'updated_at' => now()]);
        $meeting = \App\Models\Boardroom\Meeting::create(['uuid' => 'u-415', 'project_id' => $project, 'user_id' => $owner->id, 'title' => 'T', 'objective' => 'O']);
        DB::table('br_meeting_agents')->insert(['meeting_id' => $meeting->id, 'agent_id' => $this->id['agentI'], 'role_type' => 'contributor', 'sort_order' => 1]);
        // Background work runs as the server's company (no one signed in).
        auth()->logout();
        Company::as('likha', function () use ($meeting) {
            $this->assertNull(\App\Models\Boardroom\Agent::find($this->id['agentI']));
            $members = \App\Boardroom\Support\Presenter::meeting($meeting->fresh())['members'] ?? [];
            $this->assertSame(['AGI'], array_column($members, 'handle'));
        });
    }

    // ---- Chatbot sequences ----

    public function test_sequences_list_and_editor_are_per_company(): void
    {
        $see = ['likha' => ['SeqL', 'SeqShared'], 'incepxion' => ['SeqI', 'SeqShared'], self::NEW => []];
        foreach ($see as $co => $own) {
            $this->asCompany($co);
            $html = $this->get('/chatbot/sequences')->assertOk()->getContent();
            foreach (['SeqL', 'SeqI', 'SeqShared'] as $s) {
                if (in_array($s, $own, true)) $this->assertStringContainsString($s . ' name', $html, "{$co} lists {$s}");
                else $this->assertStringNotContainsString($s . ' name', $html, "{$co} must not list {$s}");
                $this->get('/chatbot/sequences/' . $this->id[$s])->assertStatus(in_array($s, $own, true) ? 200 : 404);
            }
        }
    }

    public function test_sequence_names_are_unique_per_company(): void
    {
        $this->asCompany('incepxion');
        $this->post('/chatbot/sequences', ['name' => 'SeqL name'])->assertRedirect();
        $this->assertSame('incepxion', DB::table('chatbot_sequences')->where('name', 'SeqL name')->whereNotNull('host_scope')->value('host_scope'));
        $this->post('/chatbot/sequences', ['name' => 'SeqI name'])->assertSessionHasErrors('name');
        $this->asCompany('likha');
        $this->post('/chatbot/sequences', ['name' => 'SeqL name'])->assertSessionHasErrors('name');
    }

    public function test_subscribers_of_a_shared_sequence_are_each_companys_own(): void
    {
        $url = '/chatbot/sequences/' . $this->id['SeqShared'] . '/subscribers';
        $this->asCompany('likha');
        $r = $this->get($url)->assertOk();
        $this->assertSame([1001], $r->viewData('rows')->pluck('page_id')->map(fn ($p) => (int) $p)->all());
        $this->assertSame(['1001' => 'Shop L'], array_map('strval', $r->viewData('pages')));
        $this->assertStringNotContainsString('Shop I', $r->getContent());

        $this->asCompany('incepxion');
        $r = $this->get($url)->assertOk();
        $this->assertEqualsCanonicalizing([2001, 2002], $r->viewData('rows')->pluck('page_id')->map(fn ($p) => (int) $p)->all());
        $this->assertStringNotContainsString('Shop L', $r->getContent());
        $this->assertStringNotContainsString('Cust L', $r->getContent());

        $this->asCompany(self::NEW);
        $this->get($url)->assertNotFound();
    }

    public function test_subscribers_follow_the_team_when_the_switch_is_on(): void
    {
        $url = '/chatbot/sequences/' . $this->id['SeqI'] . '/subscribers';
        $this->asStaff();
        $off = $this->get($url)->assertOk();
        $this->assertEqualsCanonicalizing([2001, 2002], $off->viewData('rows')->pluck('page_id')->map(fn ($p) => (int) $p)->all());
        $this->assertEqualsCanonicalizing(['Shop I', 'Shop I2'], array_values($off->viewData('pages')));

        TeamPages::setByChart('incepxion', true);
        $on = $this->get($url)->assertOk();
        $this->assertSame([2001], $on->viewData('rows')->pluck('page_id')->map(fn ($p) => (int) $p)->all());
        $this->assertSame(['Shop I'], array_values($on->viewData('pages')));
        $this->assertStringNotContainsString('Shop I2', $on->getContent());
        // The list's counts are the team's pages too.
        $this->assertSame(1, (int) ($this->get('/chatbot/sequences')->assertOk()->viewData('counts')[$this->id['SeqI']]['active'] ?? 0));

        // The CEO still sees every page of the company.
        $this->asCompany('incepxion');
        $this->assertCount(2, $this->get($url)->assertOk()->viewData('rows'));
    }

    public function test_flow_editor_inbox_and_order_encode_list_the_companys_sequences(): void
    {
        $flow = DB::table('chatbot_flows')->insertGetId(['name' => 'Shared flow', 'graph' => json_encode(['nodes' => [], 'edges' => []]), 'created_at' => now(), 'updated_at' => now()]);
        foreach (['likha' => ['SeqL', 'SeqShared'], 'incepxion' => ['SeqI', 'SeqShared'], self::NEW => []] as $co => $own) {
            $this->asCompany($co);
            $want = array_map(fn ($s) => $this->id[$s], $own);
            $this->assertEqualsCanonicalizing($want, array_column($this->getJson("/chatbot/flows/{$flow}/graph")->assertOk()->json('sequences'), 'id'), "{$co} flow");
            $final = $this->get('/order-encode/final')->assertOk()->viewData('import')['sequences']->pluck('id')->all();
            $this->assertEqualsCanonicalizing($want, array_values(array_intersect($final, [$this->id['SeqL'], $this->id['SeqI'], $this->id['SeqShared']])), "{$co} final");
        }
        // Another company's sequence can't be the address question.
        $this->asCompany('likha');
        $this->post('/order-encode/import-settings', ['switch' => 'off', 'cap' => 0, 'address_sequence' => $this->id['SeqI']])->assertSessionHasErrors('address_sequence');
        $this->post('/order-encode/import-settings', ['switch' => 'off', 'cap' => 0, 'address_sequence' => $this->id['SeqL']])->assertSessionHasNoErrors();
    }

    public function test_sending_reads_a_sequence_and_a_message_by_id_for_any_company(): void
    {
        Company::as('incepxion', function () {
            $this->assertNotNull(\App\Services\Chatbot\BotConfigCache::sequence($this->id['SeqL']));
            $this->assertNotNull(ChatbotSequence::find($this->id['SeqL']));
            $this->assertSame([['MsgL text']], app(\App\Services\Chatblast::class)->resolve([$this->id['MsgL']]));
        });
    }

    // ---- Chatblast messages and sequences ----

    public function test_chatblast_messages_are_per_company_and_shared_by_use(): void
    {
        $see = ['likha' => ['MsgL', 'MsgBoth'], 'incepxion' => ['MsgI', 'MsgBoth'], self::NEW => []];
        foreach ($see as $co => $own) {
            $this->asCompany($co);
            foreach (['/chatblast/campaigns/data', '/chatblast/sequence/data'] as $url) {
                $names = array_column($this->getJson($url)->assertOk()->json('messages'), 'name');
                foreach (['MsgL', 'MsgI', 'MsgBoth'] as $m) {
                    if (in_array($m, $own, true)) $this->assertContains($m . ' name', $names, "{$co} {$url}");
                    else $this->assertNotContains($m . ' name', $names, "{$co} {$url}");
                }
            }
        }
        // Writes: another company's message is not found, and can't be put on a step.
        $this->asCompany('likha');
        $this->postJson('/chatblast/messages/' . $this->id['MsgI'], ['name' => 'x'])->assertNotFound();
        $this->postJson('/chatblast/sequence/' . $this->id['campL'] . '/step-message', ['day' => 1, 'message_id' => $this->id['MsgI']])->assertStatus(422);
        // A new message is the company's; the name is free per company.
        $this->asCompany('incepxion');
        $this->postJson('/chatblast/messages', ['name' => 'MsgL name', 'text' => 'Hello {name}'])->assertCreated();
        $this->assertSame('incepxion', DB::table('chatblast_messages')->where('name', 'MsgL name')->whereNotNull('host_scope')->value('host_scope'));
        $this->postJson('/chatblast/messages', ['name' => 'MsgI name', 'text' => 'Hello'])->assertStatus(422);
    }

    public function test_chatblast_counts_and_pages_follow_the_team_when_the_switch_is_on(): void
    {
        $this->asStaff();
        $sent = fn () => array_sum($this->getJson('/chatblast/campaigns/data')->assertOk()->json('messages.*.sent_total'));
        $today = fn () => collect($this->getJson('/chatblast/sequence/data')->assertOk()->json('campaigns'))->firstWhere('id', $this->id['campI'])['today']['sent'];
        $this->assertSame(2, $today());
        $this->assertEqualsCanonicalizing(['Shop I', 'Shop I2'], $this->getJson('/chatblast/sequence/data')->json('pages'));

        TeamPages::setByChart('incepxion', true);
        $this->assertSame(1, $today());
        $this->assertSame(['Shop I'], $this->getJson('/chatblast/sequence/data')->json('pages'));
        $this->assertSame(['Shop I'], $this->getJson('/chatblast/campaigns/data')->json('pages'));
        $this->assertGreaterThanOrEqual(1, $sent());
        // A page outside the team can't be added to a sequence.
        $this->postJson('/chatblast/sequence/' . $this->id['campI'], ['pages' => ['Shop I2']])->assertStatus(422);
        $this->postJson('/chatblast/sequence/' . $this->id['campI'], ['pages' => ['Shop I']])->assertOk();
    }

    public function test_order_encode_final_follows_the_team_when_the_switch_is_on(): void
    {
        $this->asCompany('likha');
        $this->assertSame(['Shop L'], $this->get('/order-encode/final?from=2020-01-01')->assertOk()->viewData('pages')->all());
        $this->asStaff();
        $this->assertEqualsCanonicalizing(['Shop I', 'Shop I2'], $this->get('/order-encode/final?from=2020-01-01')->assertOk()->viewData('pages')->all());
        TeamPages::setByChart('incepxion', true);
        $r = $this->get('/order-encode/final?from=2020-01-01')->assertOk();
        $this->assertSame(['Shop I'], $r->viewData('pages')->all());
        $this->assertSame(1, $r->viewData('tiles')['orders']);
    }
}
