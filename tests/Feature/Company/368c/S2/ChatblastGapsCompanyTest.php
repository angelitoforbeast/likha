<?php

namespace Tests\Feature\Company\S368c\S2;

require_once __DIR__ . '/../../368b/A/TwoCompanies.php';

use App\Models\BotcakeMessage;
use App\Models\ChatblastBroadcast;
use App\Models\ChatblastCampaign;
use App\Models\ChatblastMessage;
use App\Models\PageSetting;
use App\Services\Broadcast;
use App\Services\Chatblast;
use App\Services\Chatbot\PageCompany;
use App\Support\Company;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Chatblast\ChatblastTestCase;
use Tests\Feature\Company\S368b\A\TwoCompanies;

/**
 * Spec 368c slice 2, the four gaps slice 1's scan found ("gap for slice 2" in scan-allow.php): the re-render after a
 * sequence edit, the broadcast list and actions, the broadcast feed, and the per-page Page Settings actions. Shop L is
 * likha (the server's default, page id 1001), Shop I is incepxion (2001). One company: the SQL equals the base (fixture
 * recorded at the commit before these fixes).
 */
class ChatblastGapsCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    private const FIXTURE = __DIR__ . '/fixtures/chatblast-gaps-one-company.json';

    /** @var array<int, ?string> the company of each job run, in order */
    private array $jobs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_11_19_100000_add_broadcast_to_chatblast_campaigns.php',
            'database/migrations/2026_12_10_368200_add_host_scope_to_item_and_supply_tables.php',
            'database/migrations/2026_12_11_368210_widen_chatblast_campaigns_kind_unique.php',
        ]]);
        $this->travelTo('2026-10-18 09:00:00');
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        Event::listen(JobProcessing::class, fn (JobProcessing $e) => $this->jobs[] = $e->job->payload()['company'] ?? null);
    }

    private function signIn(string $co, string $email): void
    {
        $user = $this->user('CEO', $email);
        $this->userOf((int) $user->id, $co);
        $this->actingAs($user);
    }

    private function message(string $page, string $waybill, string $kind): BotcakeMessage
    {
        return BotcakeMessage::create(['page_name' => $page, 'waybill' => $waybill, 'kind' => $kind, 'day' => 1, 'psid' => 'p-' . $waybill,
            'text' => 'Hi', 'status' => 'ready', 'is_test' => false, 'dedupe_key' => $waybill . '|' . $kind . '|1']);
    }

    /** A broadcast of $co on $page, in $state, with one waiting row when it is sending. */
    private function broadcast(string $co, string $page, string $pageId, string $state = Broadcast::DRAFT): ChatblastBroadcast
    {
        $b = Company::as($co, fn () => ChatblastBroadcast::create(['kind' => 'broadcast-' . uniqid(), 'name' => 'Sale ' . $co, 'pages' => [$page],
            'days' => [['Sale today']], 'broadcast' => ['state' => $state, 'cap' => 300, 'queued_all' => true, 'filters' => [], 'flow' => null,
                'pages' => [$page => ['page_id' => $pageId, 'count' => 1, 'flow_id' => '5501', 'flow_name' => 'Shipping', 'error' => null, 'paused' => null, 'hash' => null]]]]));
        if ($state === Broadcast::SENDING) {
            BotcakeMessage::create(['page_name' => $page, 'waybill' => Broadcast::WAYBILL, 'kind' => Broadcast::KIND, 'campaign_id' => $b->id, 'day' => 1,
                'psid' => 'b-' . $pageId, 'text' => 'Sale today', 'vars' => ['flow_id' => '5501', 'flow_name' => 'Shipping'], 'status' => Broadcast::WAITING,
                'is_test' => false, 'dedupe_key' => Broadcast::dedupeKey($b->id, $pageId, 'b-' . $pageId)]);
        }

        return $b;
    }

    private function waiting(ChatblastBroadcast $b): int
    {
        return BotcakeMessage::where('campaign_id', $b->id)->where('status', Broadcast::WAITING)->count();
    }

    // ---- 1. Chatblast::rerender ----

    public function test_368c_gap1_a_sequence_edit_re_renders_only_the_editing_company_s_rows(): void
    {
        $this->twoCompanies();
        $m = ChatblastMessage::create(['name' => 'New', 'versions' => ['New text']]);
        $mine = Company::as('incepxion', fn () => ChatblastCampaign::create(['kind' => 'in_transit', 'name' => 'Seq I', 'statuses' => ['In Transit'],
            'pages' => null, 'window_days' => 10, 'days' => [['Hi']], 'step_messages' => [$m->id], 'requires_on_delivery' => false, 'mode' => 'manual', 'active' => true]));
        $theirs = $this->message('Shop L', 'WB-L', 'in_transit'); // likha's seeded in_transit, same kind
        $own = $this->message('Shop I', 'WB-I', 'in_transit');

        $changed = Company::as('incepxion', fn () => app(Chatblast::class)->editSteps($mine->id, fn () => [[$m->id], [null]], null, ['what' => 'days']));

        $this->assertSame(1, $changed);
        $this->assertSame('New text', $own->fresh()->text);
        $this->assertSame('Hi', $theirs->fresh()->text, 'likha\'s row of the same kind is left as it was');
    }

    // ---- 2. Broadcast list and actions ----

    public function test_368c_gap2_the_list_shows_the_company_s_broadcasts_and_another_company_s_id_is_404(): void
    {
        $this->twoCompanies();
        $l = $this->broadcast('likha', 'Shop L', '1001');
        $i = $this->broadcast('incepxion', 'Shop I', '2001');
        $this->assertNull(ChatblastBroadcast::withoutGlobalScopes()->find($l->id)->host_scope);
        $this->assertSame('incepxion', ChatblastBroadcast::withoutGlobalScopes()->find($i->id)->host_scope);

        $this->signIn('likha', 'l@example.test');
        $this->assertSame([$l->id], array_column($this->getJson('/chatblast/broadcast/data')->assertOk()->json('broadcasts'), 'id'));
        foreach (['count', 'test', 'start', 'pause', 'resume', 'stop', 'cap'] as $action) {
            $this->postJson('/chatblast/broadcast/' . $i->id . '/' . $action, ['page' => 'Shop I', 'total' => 1, 'cap' => 5])->assertNotFound();
        }
        $this->getJson('/chatblast/broadcast/' . $i->id . '/progress')->assertNotFound();
        $this->postJson('/chatblast/broadcast/preview', ['id' => $i->id, 'pages' => ['Shop L'], 'text' => 'x'])->assertNotFound();
        $this->assertSame(Broadcast::DRAFT, ChatblastBroadcast::withoutGlobalScopes()->find($i->id)->state(), 'nothing changed');
        $this->assertSame(300, ChatblastBroadcast::withoutGlobalScopes()->find($i->id)->broadcast['cap']);

        $this->getJson('/chatblast/broadcast/' . $l->id . '/progress')->assertOk();
        $this->postJson('/chatblast/broadcast/' . $l->id . '/pause')->assertStatus(422); // its own: found (a draft cannot be paused)

        $this->signIn('incepxion', 'i@example.test');
        $this->assertSame([$i->id], array_column($this->getJson('/chatblast/broadcast/data')->assertOk()->json('broadcasts'), 'id'));
        $this->postJson('/chatblast/broadcast/' . $l->id . '/cap', ['cap' => 5])->assertNotFound();
        $this->postJson('/chatblast/broadcast/' . $i->id . '/cap', ['cap' => 5])->assertOk();
    }

    // ---- 3. Broadcast::feed ----

    public function test_368c_gap3_the_feed_hands_each_broadcast_s_rows_as_its_company(): void
    {
        $this->twoCompanies();
        $l = $this->broadcast('likha', 'Shop L', '1001', Broadcast::SENDING);
        $i = $this->broadcast('incepxion', 'Shop I', '2001', Broadcast::SENDING);

        $this->artisan('chatblast:broadcast-feed', ['--loops' => 1])->assertSuccessful(); // no company context: the server's

        $this->assertSame([0, 0], [$this->waiting($l), $this->waiting($i)]);
        $this->assertSame(['likha', 'incepxion'], $this->jobs, 'each row\'s job carries its broadcast\'s company');
        $this->assertSame('likha', Company::current());
    }

    public function test_368c_gap3_only_incepxion_has_a_sending_broadcast_and_it_is_fed(): void
    {
        $this->twoCompanies();
        $i = $this->broadcast('incepxion', 'Shop I', '2001', Broadcast::SENDING);

        $this->artisan('chatblast:broadcast-feed', ['--loops' => 1])->assertSuccessful();

        $this->assertSame(0, $this->waiting($i));
        $this->assertSame(['incepxion'], $this->jobs);
    }

    public function test_368c_gap3_a_broadcast_of_an_inactive_company_waits(): void
    {
        $this->twoCompanies();
        $l = $this->broadcast('likha', 'Shop L', '1001', Broadcast::SENDING);
        $i = $this->broadcast('incepxion', 'Shop I', '2001', Broadcast::SENDING);
        $this->deactivate();

        $this->artisan('chatblast:broadcast-feed', ['--loops' => 1])->assertSuccessful();

        $this->assertSame([0, 1], [$this->waiting($l), $this->waiting($i)]);
        // Spec 368c merge: the waiting broadcast is counted as the page skips are.
        $this->assertSame([PageCompany::NO_COMPANY => 0, PageCompany::INACTIVE => 1], PageCompany::counts());
        $this->assertSame(['likha'], $this->jobs);
    }

    // ---- 4. Page Settings per-page actions ----

    public function test_368c_gap4_a_per_page_action_on_another_company_s_page_is_404(): void
    {
        $this->twoCompanies();
        app(\App\Services\PageSettings::class)->set('Shop I', 'botcake', 'test_psid', '9001');
        $setting = PageSetting::where('page_name', 'Shop I')->where('provider', 'botcake')->where('key', 'flow.shipping')->firstOrFail();
        $this->signIn('likha', 'l@example.test');
        $p = '/chatblast/page-settings';

        $this->postJson($p . '/send-test', ['page_name' => 'Shop I'])->assertNotFound();
        $this->postJson($p . '/mark-tested', ['page_name' => 'Shop I'])->assertNotFound();
        $this->postJson($p . '/sync', ['page_name' => 'Shop I'])->assertNotFound();
        $this->postJson($p . '/test-token/one', ['page_name' => 'Shop I'])->assertNotFound();
        $this->post($p . '/test-token', ['page_name' => 'Shop I'])->assertNotFound();
        $this->postJson($p . '/forbeast-test', ['page_name' => 'Shop I'])->assertNotFound();
        $this->postJson($p . '/image-check', ['page_name' => 'Shop I'])->assertNotFound();
        $this->getJson($p . '/history?page_name=Shop%20I&provider=botcake&key=token')->assertNotFound();
        $this->getJson($p . '/values?page_name=Shop%20I')->assertNotFound();
        // Spec 368d item 6: a save under another company's page name is refused with the reason (404 in 368c).
        $this->postJson($p . '/cell', ['page_name' => 'Shop I', 'provider' => 'botcake', 'key' => 'flow.shipping', 'value' => '9999'])
            ->assertStatus(422)->assertJson(['error' => Company::PAGE_NAME_TAKEN]);
        $this->post($p, ['page_name' => 'Shop I', 'provider' => 'botcake', 'key' => 'flow.shipping', 'value' => '9999'])
            ->assertSessionHasErrors(['page_name' => Company::PAGE_NAME_TAKEN]);
        $this->post($p . '/' . $setting->id . '/deactivate')->assertNotFound();
        $this->postJson($p . '/cell', ['page_name' => Company::allPage('incepxion'), 'provider' => 'botcake', 'key' => 'flow.shipping', 'value' => '9999'])->assertNotFound();

        $this->assertSame('5501', $setting->fresh()->value);
        $this->assertTrue($setting->fresh()->active);
        $this->assertSame(0, BotcakeMessage::where('is_test', true)->count(), 'no test sent');

        // Its own page, and a new page with no company yet ("+ Page"), are not 404.
        $this->postJson($p . '/send-test', ['page_name' => 'Shop L'])->assertStatus(422); // no Test PSID yet
        $this->postJson($p . '/cell', ['page_name' => 'Shop N', 'provider' => 'botcake', 'key' => 'flow.shipping', 'value' => '5501'])->assertOk();
    }

    public function test_368c_D9_a_new_page_saved_by_staff_gets_their_company(): void
    {
        $this->twoCompanies();
        $p = '/chatblast/page-settings';
        $tag = fn (string $page) => PageSetting::where('page_name', $page)->where('provider', Company::PROVIDER)->where('key', Company::KEY)->where('active', true)->value('value');

        // Staff (here incepxion's CEO, not the server company's owner). A save that fails its input check tags nothing.
        $this->signIn('incepxion', 'i@example.test');
        $this->postJson($p . '/cell', ['page_name' => 'Shop M', 'provider' => '', 'key' => 'flow.shipping', 'value' => '5501'])->assertStatus(422);
        $this->assertFalse(PageSetting::where('page_name', 'Shop M')->exists());

        // Reviewer's answer 2: the first save of a page with no company tags it with the saving user's company, as "+ Page" does.
        $this->postJson($p . '/cell', ['page_name' => 'Shop M', 'provider' => 'botcake', 'key' => 'flow.shipping', 'value' => '5501'])->assertOk();
        $this->assertSame('incepxion', $tag('Shop M'));
        $this->post($p, ['page_name' => 'Shop N', 'provider' => 'botcake', 'key' => 'flow.shipping', 'value' => '5503'])->assertRedirect();
        $this->assertSame('incepxion', $tag('Shop N'));
        $this->postJson($p . '/cell', ['page_name' => 'Shop I', 'provider' => 'botcake', 'key' => 'flow.shipping', 'value' => '5502'])->assertOk();
        // Another company's page name is refused (spec 368d item 6; 404 in 368c), and nothing is written.
        $this->postJson($p . '/cell', ['page_name' => 'Shop L', 'provider' => 'botcake', 'key' => 'flow.shipping', 'value' => '5504'])
            ->assertStatus(422)->assertJson(['error' => Company::PAGE_NAME_TAKEN]);
        $this->assertFalse(PageSetting::where('page_name', 'Shop L')->where('value', '5504')->exists());

        // The owner (a CEO of the server's own company): since 368d (reviewer's ruling on slice A's open point 1) the
        // first save on a page with no company tags it with the owner's company, as a staff save does (368c: no row).
        $this->signIn('likha', 'l@example.test');
        $this->postJson($p . '/cell', ['page_name' => 'Shop O', 'provider' => 'botcake', 'key' => 'flow.shipping', 'value' => '5505'])->assertOk();
        $this->assertTrue(PageSetting::where('page_name', 'Shop O')->exists());
        $this->assertSame('likha', $tag('Shop O'));
        // The page staff tagged is now incepxion's: refused for likha (spec 368d item 6; 404 in 368c).
        $this->postJson($p . '/cell', ['page_name' => 'Shop M', 'provider' => 'botcake', 'key' => 'flow.shipping', 'value' => '5506'])
            ->assertStatus(422)->assertJson(['error' => Company::PAGE_NAME_TAKEN]);
    }

    // ---- One company ----

    /**
     * One company, without company rows and with them: the re-render, the broadcast list, a broadcast action, the feed
     * and the per-page Page Settings actions run the same SQL as the base.
     */
    public function test_one_company_the_sql_equals_the_base(): void
    {
        $out = [];
        foreach ([false, true] as $rows) {
            config(['company.default' => 'likha', 'company.rows' => $rows]);
            if ($rows) {
                $paths = \Illuminate\Support\Facades\Schema::hasTable('app_settings') ? [] : ['database/migrations/2026_04_10_000003_create_app_settings_table.php'];
                Artisan::call('migrate', ['--path' => [...$paths, 'database/migrations/2026_12_10_368000_seed_company_rows.php']]);
                foreach (['Shop L', 'Shop I'] as $page) PageSetting::create(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'likha', 'active' => true]);
            }
            Company::flush();
            $out[$rows ? 'rows' : 'no_rows'] = $this->measured($rows ? 'r' : 'n');
        }

        if (getenv('S2_RECORD_FIXTURE') === '1') {
            if (!is_dir(dirname(self::FIXTURE))) mkdir(dirname(self::FIXTURE), 0777, true);
            file_put_contents(self::FIXTURE, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            $this->markTestSkipped('fixture recorded');
        }
        $this->assertSame(json_decode((string) file_get_contents(self::FIXTURE), true), $out);
        $this->assertStringNotContainsString('host_scope', json_encode($out));
    }

    /** @return array<string, array<int, string>> step => SQL */
    private function measured(string $tag): array
    {
        $this->travel(1)->hours(); // the Botcake pace of a page: its next send is not due at the same frozen time
        $m = ChatblastMessage::create(['name' => 'New ' . $tag, 'versions' => ['New text ' . $tag]]);
        $seq = ChatblastCampaign::where('kind', 'in_transit')->firstOrFail();
        $this->message('Shop L', 'WB-L' . $tag, 'in_transit');
        $draft = $this->broadcast('likha', 'Shop L', '1001');
        $this->broadcast('likha', 'Shop I', '2001', Broadcast::SENDING);
        $this->signIn('likha', $tag . '@example.test');
        // Warm what a running server has cached (company rows, page map, settings).
        $this->getJson('/chatblast/broadcast/data')->assertOk();
        $this->getJson('/chatblast/page-settings/history?page_name=Shop%20L&provider=botcake&key=token')->assertOk();

        $steps = [
            'rerender' => fn () => app(Chatblast::class)->editSteps($seq->id, fn () => [[$m->id], [null]], null, ['what' => 'days']),
            'list' => fn () => $this->getJson('/chatblast/broadcast/data')->assertOk(),
            'cap' => fn () => $this->postJson('/chatblast/broadcast/' . $draft->id . '/cap', ['cap' => 5])->assertOk(),
            'feed' => fn () => $this->artisan('chatblast:broadcast-feed', ['--loops' => 1])->assertSuccessful(),
            'history' => fn () => $this->getJson('/chatblast/page-settings/history?page_name=Shop%20L&provider=botcake&key=token')->assertOk(),
            'send_test' => fn () => $this->postJson('/chatblast/page-settings/send-test', ['page_name' => 'Shop L'])->assertStatus(422),
            'mark_tested' => fn () => $this->postJson('/chatblast/page-settings/mark-tested', ['page_name' => 'Shop L'])->assertOk(),
        ];
        $out = [];
        foreach ($steps as $name => $fn) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $fn();
            $out[$name] = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();
        }

        return $out;
    }
}
