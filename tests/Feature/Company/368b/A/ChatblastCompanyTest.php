<?php

namespace Tests\Feature\Company\S368b\A;

use App\Models\BotcakeMessage;
use App\Models\ChatblastCampaign;
use App\Models\ChatblastMessage;
use App\Services\Chatblast;
use App\Services\ChatblastNeedsSetup;
use App\Services\ChatblastSender;
use App\Support\Company;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, the /chatblast family: To send, History, Chats, sequences, messages, the build, chatblast:auto and the
 * sender. Shop L is likha (page id 1001), Shop I is incepxion (2001); a campaign belongs to the company that made it.
 */
class ChatblastCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_12_10_368200_add_host_scope_to_item_and_supply_tables.php',
        ]]);
        // Spec 368c D9: with two active companies the J&T status list is read by sender for the default company too.
        if (!Schema::hasColumn('from_jnts', 'sender')) Schema::table('from_jnts', fn (Blueprint $t) => $t->string('sender')->nullable());
        $this->travelTo('2026-10-18 09:00:00');
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
    }

    private function campaign(string $co, string $kind, array $over = []): ChatblastCampaign
    {
        return Company::as($co, fn () => ChatblastCampaign::create($over + [
            'kind' => $kind, 'name' => 'Seq ' . $kind, 'statuses' => ['In Transit'], 'pages' => null, 'window_days' => 10,
            'days' => [['Hi {name}']], 'requires_on_delivery' => false, 'mode' => 'manual', 'active' => true,
        ]));
    }

    private function message(string $page, string $waybill, string $kind, string $status = 'ready', array $over = []): BotcakeMessage
    {
        return BotcakeMessage::create($over + ['page_name' => $page, 'waybill' => $waybill, 'kind' => $kind, 'day' => 1, 'psid' => 'p-' . $waybill,
            'text' => 'Hi', 'status' => $status, 'is_test' => false, 'dedupe_key' => $waybill . '|' . $kind . '|1']);
    }

    private function signIn(string $co, string $email): void
    {
        $user = $this->user('CEO', $email);
        $this->userOf((int) $user->id, $co);
        $this->actingAs($user);
    }

    public function test_S_368b_1_to_send_and_history_show_only_the_company_s_pages(): void
    {
        $this->twoCompanies();
        $this->message('Shop L', 'WB-L', 'c1');
        $this->message('Shop I', 'WB-I', 'c2');
        $this->message('Shop L', 'WB-LS', 'c1', 'sent', ['sent_at' => now()]);
        $this->message('Shop I', 'WB-IS', 'c2', 'sent', ['sent_at' => now()]);
        $this->message('Shop I', 'WB-IQ', 'c2', 'queued');

        $this->signIn('likha', 'l@example.test');
        $list = $this->getJson('/chatblast/list')->assertOk()->json();
        $this->assertSame(['WB-L'], array_column($list['rows'], 'waybill'));
        $this->assertSame(['ready' => 1], $list['counts']);
        $this->assertSame(1, $list['sendable']);
        $this->assertSame(0, $list['state']['queued']); // Shop I's queued row is not counted
        $history = $this->getJson('/chatblast/list?view=history')->assertOk()->json();
        $this->assertSame(['WB-LS'], array_column($history['rows'], 'waybill'));

        $this->signIn('incepxion', 'i@example.test');
        $this->assertSame(['WB-IQ', 'WB-I'], array_column($this->getJson('/chatblast/list')->assertOk()->json('rows'), 'waybill'));
        $this->assertSame(['WB-IS'], array_column($this->getJson('/chatblast/list?view=history')->assertOk()->json('rows'), 'waybill'));
    }

    public function test_S_368b_2_another_company_s_row_or_sequence_is_not_found(): void
    {
        $this->twoCompanies();
        $other = $this->message('Shop I', 'WB-I', 'c2');
        $own = $this->message('Shop L', 'WB-L', 'c1');
        $seq = $this->campaign('incepxion', 'ci');
        app(\App\Services\PageSettings::class)->set('Shop I', 'botcake', 'test_psid', '9001');

        $this->signIn('likha', 'l@example.test');
        $this->getJson('/chatblast/messages/' . $other->id)->assertNotFound();
        $this->getJson('/chatblast/messages/' . $own->id)->assertOk();
        $this->postJson('/chatblast/test', ['id' => $other->id])->assertNotFound();
        $this->postJson('/chatblast/sequence/' . $seq->id, ['name' => 'Taken'])->assertNotFound();
        $this->deleteJson('/chatblast/sequence/' . $seq->id)->assertNotFound();
        $this->getJson('/chatblast/campaigns/flow?page=Shop%20I')->assertNotFound();
        $this->getJson('/chatblast/chats/customer?page_id=2001&psid=7001')->assertNotFound();

        // "Send" with another company's ids queues nothing of theirs.
        Queue::fake();
        $this->postJson('/chatblast/send', ['ids' => [$other->id, $own->id]])->assertOk()->assertJson(['queued' => 1]);
        $this->assertSame('ready', $other->fresh()->status);
        $this->assertSame('Seq ci', ChatblastCampaign::withoutGlobalScopes()->find($seq->id)->name);
    }

    public function test_S_368b_1_sequences_messages_and_chats_list_the_company_s_own(): void
    {
        $this->twoCompanies();
        $this->campaign('likha', 'cl');
        $this->campaign('incepxion', 'ci');
        DB::table('botcake_chats')->insert([
            ['page_id' => '1001', 'page_name' => 'Shop L', 'psid' => '7001', 'name' => 'Lia', 'message' => 'hi L', 'received_at' => now()],
            ['page_id' => '2001', 'page_name' => 'Shop I', 'psid' => '7002', 'name' => 'Ian', 'message' => 'hi I', 'received_at' => now()],
            // No page id: the default company's chat (as a page without a company row).
            ['page_id' => null, 'page_name' => null, 'psid' => '7003', 'name' => 'Noa', 'message' => 'hi none', 'received_at' => now()],
        ]);

        $this->signIn('likha', 'l@example.test');
        $data = $this->getJson('/chatblast/sequence/data')->assertOk()->json();
        $this->assertSame(['in_transit', 'delivering', 'cl'], array_column($data['campaigns'], 'kind')); // the two seeded sequences are the default company's
        $this->assertSame(['Shop L'], $data['pages']);
        $this->assertSame(['Shop L'], $this->getJson('/chatblast/campaigns/data')->assertOk()->json('pages'));
        $chats = $this->get('/chatblast/chats')->assertOk();
        $chats->assertSee('hi L')->assertSee('hi none')->assertDontSee('hi I');
        // A sequence can only take the company's own pages.
        $this->postJson('/chatblast/sequence', ['name' => 'New', 'statuses' => ['In Transit'], 'pages' => ['Shop I'], 'window_days' => 3, 'text' => 'Hi'])
            ->assertStatus(422);

        $this->signIn('incepxion', 'i@example.test');
        $this->assertSame(['ci'], array_column($this->getJson('/chatblast/sequence/data')->assertOk()->json('campaigns'), 'kind'));
        $this->get('/chatblast/chats')->assertOk()->assertSee('hi I')->assertDontSee('hi L')->assertDontSee('hi none');
    }

    public function test_S_368b_1_the_problems_box_counts_the_company_s_pages_in_its_own_cache(): void
    {
        $this->twoCompanies();
        foreach (['Shop L', 'Shop I'] as $p) {
            for ($i = 0; $i < 3; $i++) $this->message($p, $p . '-' . $i, 'c1', 'no_config', ['reason' => 'missing token', 'dedupe_key' => null]);
        }
        $pages = fn () => array_values(array_unique(array_column(app(ChatblastNeedsSetup::class)->list(), 'page')));

        $this->assertSame(['Shop L'], Company::as('likha', $pages));
        $this->assertSame(['Shop I'], Company::as('incepxion', $pages));
        $this->assertNotNull(Cache::get(ChatblastNeedsSetup::CACHE));
        $this->assertNotNull(Cache::get(ChatblastNeedsSetup::CACHE . ':incepxion'));
    }

    public function test_S_368b_3_auto_builds_and_sends_each_company_s_sequence_on_its_own_pages(): void
    {
        $this->twoCompanies();
        Queue::fake();
        $auto = ['mode' => 'auto', 'send_times' => ['09:00']];
        $this->campaign('likha', 'cl', $auto);
        $this->campaign('incepxion', 'ci', $auto);
        $this->travelTo('2026-10-18 08:00:00');
        $this->shipped('Shop L', 'Lia', 'WB-L', 'psid-l', 'In Transit');
        $this->shipped('Shop I', 'Ian', 'WB-I', 'psid-i', 'In Transit');

        $this->travelTo('2026-10-18 09:01:00');
        Artisan::call('chatblast:auto');

        $rows = BotcakeMessage::orderBy('kind')->get()->map(fn ($m) => [$m->kind, $m->waybill, $m->status])->all();
        $this->assertSame([['ci', 'WB-I', 'queued'], ['cl', 'WB-L', 'queued']], $rows);
    }

    public function test_S_368b_3_a_row_is_sent_as_its_page_s_company(): void
    {
        $this->twoCompanies();
        $this->campaign('incepxion', 'ci');
        $row = $this->message('Shop I', 'WB-I', 'ci', 'queued');

        app(ChatblastSender::class)->process($row->id); // no company context: the default company's worker

        $this->assertNotSame(ChatblastSender::NO_CAMPAIGN, $row->fresh()->reason);
    }

    public function test_S_368b_3_the_setup_check_pages_are_each_company_s_pages_of_its_own_sequences(): void
    {
        $this->twoCompanies();
        ChatblastCampaign::withoutGlobalScopes()->update(['active' => false]); // the two seeded sequences (default company)
        $this->campaign('likha', 'cl');
        $this->assertSame(['Shop L'], app(Chatblast::class)->sendingPages(), 'a likha sequence for all pages never reaches Shop I');

        $this->campaign('incepxion', 'ci');
        $pages = app(Chatblast::class)->sendingPages();
        sort($pages);
        $this->assertSame(['Shop I', 'Shop L'], $pages);
    }

    public function test_S_368b_3_a_shared_message_change_reaches_every_company_s_sequence(): void
    {
        $this->twoCompanies();
        $m = ChatblastMessage::create(['name' => 'Shared', 'versions' => ['Hello {name}']]);
        $l = $this->campaign('likha', 'cl', ['step_messages' => [$m->id], 'days' => [['Hello {name}']]]);
        $i = $this->campaign('incepxion', 'ci', ['step_messages' => [$m->id], 'days' => [['Hello {name}']]]);

        Company::as('likha', fn () => app(Chatblast::class)->editMessage($m->id, fn () => ['Bye {name}'], null, ['what' => 'text']));

        $days = fn ($id) => ChatblastCampaign::withoutGlobalScopes()->find($id)->days;
        $this->assertSame([['Bye {name}']], $days($l->id));
        $this->assertSame([['Bye {name}']], $days($i->id));
    }

    public function test_S_368b_4_one_company_reads_with_today_s_sql_and_keys(): void
    {
        $this->message('Shop L', 'WB-L', 'c1');
        $this->message('Shop I', 'WB-I', 'c2');
        $this->signIn('likha', 'l@example.test');
        DB::enableQueryLog();
        $rows = $this->getJson('/chatblast/list')->assertOk()->json('rows');
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));

        $this->assertSame(['WB-I', 'WB-L'], collect($rows)->pluck('waybill')->sort()->values()->all());
        $this->assertStringNotContainsString(' not in ', $sql);
        $this->assertStringNotContainsString('host_scope', $sql);
        $this->assertStringNotContainsString("'site'", $sql);
        app(ChatblastNeedsSetup::class)->list();
        $this->assertNotNull(Cache::get('chatblast:problems'));
    }

    public function test_368c_D6_a_row_of_an_inactive_company_page_is_not_sent(): void
    {
        $this->twoCompanies();
        $this->campaign('incepxion', 'ci');
        $row = $this->message('Shop I', 'WB-I', 'ci', 'queued');
        $this->deactivate();

        app(ChatblastSender::class)->process($row->id);

        $this->assertSame(ChatblastSender::NO_COMPANY, $row->fresh()->reason);
        $this->assertSame([], Http::recorded()->all(), 'nothing called');
        $this->assertSame(1, $this->inactiveSkips());
    }

    public function test_368c_D6_an_inactive_company_page_is_not_a_sending_page(): void
    {
        $this->twoCompanies();
        ChatblastCampaign::withoutGlobalScopes()->update(['active' => false]);
        $this->campaign('likha', 'cl');
        $this->campaign('incepxion', 'ci');
        $this->deactivate();

        $this->assertSame(['Shop L'], app(Chatblast::class)->sendingPages());
        $this->assertSame(1, $this->inactiveSkips());
    }
}
