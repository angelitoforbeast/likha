<?php

namespace Tests\Feature\Chatblast;

use App\Jobs\DecidePageBlock;
use App\Jobs\HandleGatewayEvent;
use App\Jobs\SendOnBotcake;
use App\Models\BotcakeChat;
use App\Models\ChatbotReply;
use App\Models\PageSetting;
use App\Services\Chatbot\BotcakeOutbox;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowRun;
use App\Services\Chatbot\ForbeastWatch;
use App\Services\Chatbot\GatewayFailover;
use App\Services\Chatbot\GatewayProvider;
use App\Services\Chatbot\PageRestriction;
use App\Services\Chatbot\SendStatus;
use App\Services\PageSettings;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 324: a gateway send that finally fails is sent once on Botcake at once; the page moves to Botcake only after N
 * same-error failures in a row over M minutes; it comes back after gateway probes work; #2022 is decided by Botcake; the
 * rules are a screen. Faked HTTP (gateway and Botcake), frozen clock, failover on.
 */
class GatewayFailoverTest extends ChatblastTestCase
{
    private const GW = 'https://gw.example.test';
    private const GW_SEND = self::GW . '/v1/pages/*/messages';
    private const PSID = '6012345678901234';
    private const START = '2026-11-28 21:23:00';
    private const READ_TIMEOUT = 'cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received';

    /** Botcake's answer to send_content: [body, status]. */
    private array $botcake = [['success' => true], 200];
    /** The gateway's answer to a send: [body, status], or a string = throw a ConnectionException with it. */
    private array|string $gateway = [['status' => 'queued'], 202];
    /** Every gateway message send, also those that threw (Http::recorded() keeps only the answered ones). */
    private int $gatewayCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_22_100000_widen_source_on_botcake_psids.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_inbox_indexes.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_29_100000_create_botcake_send_requests_table.php',
            'database/migrations/2026_10_30_098000_add_raw_to_chatbot_replies.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
            'database/migrations/2026_11_09_100000_add_via_to_chatbot_replies.php',
            'database/migrations/2026_11_11_100000_add_real_send_to_chatbot_replies.php',
            'database/migrations/2026_11_13_100000_widen_via_on_chatbot_replies.php',
            'database/migrations/2026_11_17_100000_add_route_to_chatbot_replies.php',
        ]]);
        config([
            'services.chatbot.replies_enabled' => true,
            'services.gateway.url' => self::GW, 'services.gateway.key' => 'gw_test_key_1q2w3e4r', 'services.gateway.timeout' => 10,
            'services.gateway.failover.enabled' => true,
        ]);
        $this->travelTo(Carbon::parse(self::START));
        Http::fake([
            'botcake.io/*' => fn () => Http::response(...$this->botcake),
            self::GW_SEND => function () {
                $this->gatewayCalls++;
                if (is_string($this->gateway)) throw new ConnectionException($this->gateway);
                return Http::response(...$this->gateway);
            },
            self::GW . '/v1/pages/*' => Http::response(['connected' => true, 'can_send' => true], 200),
        ]);
        $this->onGateway('Page Uno', '1001');
    }

    private function onGateway(string $page, string $id): void
    {
        $this->page($page, $id);
        app(PageSettings::class)->set($page, 'chatbot', 'provider', 'gateway');
        app(PageSettings::class)->set($page, 'forbeast', 'token', 'fbp_test_token_' . $id, true, null, true);
        app(PageSettings::class)->set($page, 'forbeast', 'token_status', 'ok · Forbeast connected', false, null, true);
        // Long on the gateway (a new move has its own settle rules).
        PageSetting::where('page_name', $page)->where('provider', 'chatbot')->where('key', 'provider')->update(['created_at' => now()->subHours(3)]);
    }

    /** A customer message on the page now (the 24 h window of the fallback). */
    private function chat(int $pageId = 1001, string $psid = self::PSID): BotcakeChat
    {
        return BotcakeChat::create(['page_id' => (string) $pageId, 'page_name' => BotcakeChat::pageMap()[(string) $pageId] ?? 'Page Uno', 'psid' => $psid,
            'message' => 'hm', 'message_id' => 'm_' . uniqid(), 'payload' => ['source' => 'gateway'], 'received_at' => now()]);
    }

    /** A reply the gateway accepted (202): the row before its send_status. @return string client_ref */
    private function accepted(int $pageId = 1001, ?int $chatId = null, array $extra = []): string
    {
        $chatId ??= $this->chat($pageId)->id;
        $ref = 'likha-' . uniqid('', true);
        DB::table('chatbot_replies')->insert([
            'page_id' => $pageId, 'psid' => (int) self::PSID, 'chat_id' => $chatId, 'node_id' => 'n2', 'kind' => 'send',
            'content' => json_encode([['type' => 'text', 'text' => 'Your order is ready']]), 'status' => 'sent', 'http' => 202,
            'sent_at' => now()->toDateTimeString(), 'via' => 'forbeast', 'client_ref' => $ref,
        ] + $extra);

        return $ref;
    }

    /** The gateway's send_status for $ref. */
    private function sendStatus(string $ref, string $status, ?int $code = null, ?int $sub = null, int $pageId = 1001, ?string $error = null, ?string $message = null): string
    {
        return app(SendStatus::class)->receive(HandleGatewayEvent::fields(['kind' => 'event', 'event_id' => random_int(1, 1_000_000), 'type' => 'send_status',
            'page_id' => (string) $pageId, 'psid' => self::PSID, 'send' => ['public_id' => 'snd_' . $ref, 'client_ref' => $ref, 'status' => $status,
                'accepted_at' => now()->toIso8601String(), 'sent_at' => $status === 'failed' ? null : now()->toIso8601String(), 'message_count' => 1,
                'sent_count' => $status === 'failed' ? 0 : 1, 'error_code' => $code, 'error_subcode' => $sub,
                'error' => $error ?? ($code !== null ? 'sendMessage failed (code ' . $code . ($sub !== null ? ', subcode ' . $sub : '') . ')' : null)]
                + ($message !== null ? ['message' => $message] : [])]));
    }

    /** A reply accepted then failed at Meta. @return string client_ref */
    private function metaFail(?int $code, ?int $sub = null, int $pageId = 1001, ?string $message = null): string
    {
        $ref = $this->accepted($pageId);
        $this->sendStatus($ref, 'failed', $code, $sub, $pageId, null, $message);

        return $ref;
    }

    /** A reply of the bot through the outbox (the flow's send), on whatever the page uses now. */
    private function reply(string $page = 'Page Uno', int $pageId = 1001): array
    {
        $chat = $this->chat($pageId);
        $run = new FlowRun(1, [], $page, (string) $pageId, [], new CustomerFields($pageId, (int) self::PSID), $chat->id, 'hm', 'Ana Cruz', now('Asia/Manila')->format('Y-m-d H:i'));

        return app(BotcakeOutbox::class)->send($run, 'n2', [['type' => 'text', 'text' => 'Your order is ready']]);
    }

    /** @return array<int, HttpRequest> the Botcake send_content calls */
    private function botcakeSends(?string $pageId = null): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])
            ->filter(fn (HttpRequest $r) => str_contains($r->url(), 'botcake.io') && str_contains($r->url(), 'send_content') && ($pageId === null || str_contains($r->url(), '/pages/' . $pageId . '/')))
            ->values()->all();
    }

    /** @return array<int, HttpRequest> the gateway message sends */
    private function gatewaySends(): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (HttpRequest $r) => str_starts_with($r->url(), self::GW) && str_ends_with($r->url(), '/messages'))->values()->all();
    }

    /** @return array<int, array> the auto-switch events of a page (or all), oldest first */
    private function events(?string $page = null): array
    {
        return PageSetting::where('provider', 'chatbot')->where('key', ForbeastWatch::KEY)->when($page, fn ($q) => $q->where('page_name', $page))->orderBy('id')->get()
            ->map(fn ($s) => json_decode((string) $s->plainValue(), true) + ['page' => $s->page_name])->all();
    }

    /** @return array<int, array> the failover alerts, oldest first */
    private function alerts(?string $kind = null): array
    {
        return collect(PageSetting::where('provider', 'chatbot')->where('key', GatewayFailover::ALERT_KEY)->orderBy('id')->get())
            ->map(fn ($s) => json_decode((string) $s->plainValue(), true) + ['page' => $s->page_name])
            ->filter(fn ($a) => $kind === null || ($a['alert'] ?? null) === $kind)->values()->all();
    }

    private function provider(string $page = 'Page Uno'): string
    {
        return ChatbotProvider::name($page);
    }

    /** The page moved to Botcake for send failures (the watcher's own switch). */
    private function switched(string $page = 'Page Uno'): void
    {
        app(ForbeastWatch::class)->switch($page, 'send_failures', 'Meta #2022 subcode 1404132: 5 failed in a row over 3 min', [], [], 'forbeast');
        $this->assertSame('botcake', $this->provider($page));
    }

    /** A Botcake known block on the page (as Botcake's #2022 writes it). */
    private function block(string $until = '2026-12-11 03:10:00', string $page = 'Page Uno'): void
    {
        app(PageSettings::class)->set($page, 'chatbot', PageRestriction::UNTIL_KEY, $until, false, null, true);
        app(PageSettings::class)->set($page, 'chatbot', PageRestriction::BY_KEY, PageRestriction::BY_DATE, false, null, true);
    }

    /** The rows of one gateway reply and its Botcake attempts: [via, status, client_ref]. */
    private function attempts(string $ref): array
    {
        $id = ChatbotReply::where('client_ref', $ref)->value('id');

        return ChatbotReply::where('client_ref', $ref)->orWhere('client_ref', 'like', 'likha-fb-' . $id . '-%')->orderBy('id')->get()
            ->map(fn ($r) => [$r->via, $r->status, $r->client_ref === $ref ? 'gateway' : $r->client_ref])->all();
    }

    // ---- S-324.1 A failed gateway send is sent on Botcake ----

    public function test_S_324_1_1_a_final_2022_1404132_after_the_202_is_sent_once_on_botcake_and_both_attempts_are_recorded(): void
    {
        $ref = $this->metaFail(2022, 1404132);

        $sends = $this->botcakeSends('1001');
        $this->assertCount(1, $sends);
        $this->assertSame(self::PSID, (string) $sends[0]['psid']);
        $this->assertSame('Your order is ready', $sends[0]['data']['content']['messages'][0]['text']);
        $id = ChatbotReply::where('client_ref', $ref)->value('id');
        $this->assertSame([['forbeast', 'failed', 'gateway'], ['botcake', 'sent', 'likha-fb-' . $id . '-1']], $this->attempts($ref));
        $this->assertSame(ChatbotReply::where('client_ref', $ref)->value('chat_id'), ChatbotReply::where('client_ref', 'likha-fb-' . $id . '-1')->value('chat_id'));
    }

    public function test_S_324_1_2_190_613_and_an_unknown_code_each_go_to_botcake(): void
    {
        foreach ([[190, null], [613, null], [4567, 9876543]] as [$code, $sub]) $this->metaFail($code, $sub);

        $this->assertCount(3, $this->botcakeSends('1001'));
        $this->assertSame(3, ChatbotReply::where('via', 'botcake')->where('status', 'sent')->count());
    }

    public function test_S_324_1_3_customer_side_and_content_errors_are_not_sent_on_botcake(): void
    {
        $this->metaFail(551, 1545041);
        $this->metaFail(10, 2018278);
        $this->metaFail(100, 2018047);

        $this->assertSame([], $this->botcakeSends());
        // The flow image that Meta cannot upload has its own alert, so it gets fixed.
        $this->assertCount(1, $this->alerts('upload_failure'));
    }

    public function test_S_324_1_4_a_page_with_an_active_known_block_is_not_tried_on_botcake(): void
    {
        $this->block('2026-12-11 03:10:00');

        $this->metaFail(2022, 1404132);

        $this->assertSame([], $this->botcakeSends());
    }

    public function test_S_324_1_5_a_read_timeout_after_the_request_may_have_left_is_sent_on_botcake_anyway(): void
    {
        $this->gateway = self::READ_TIMEOUT;

        $o = $this->reply();

        $this->assertSame('sent', $o['status'], 'the flow sees the Botcake send');
        $this->assertSame(1, $this->gatewayCalls, 'one gateway try, no retry (the request may have left)');
        $this->assertCount(1, $this->botcakeSends('1001'));
        $this->assertSame([['forbeast', 'failed'], ['botcake', 'sent']], ChatbotReply::orderBy('id')->get()->map(fn ($r) => [$r->via, $r->status])->all());
    }

    public function test_S_324_1_6_the_same_message_is_never_sent_on_botcake_twice(): void
    {
        $ref = $this->metaFail(2022, 1404132);
        $id = (int) ChatbotReply::where('client_ref', $ref)->value('id');

        // The job retried, and the same send_status again.
        (new SendOnBotcake($id, 1))->handle();
        (new SendOnBotcake($id, 1))->handle();
        $this->sendStatus($ref, 'failed', 2022, 1404132);
        app(GatewayFailover::class)->afterFailure(ChatbotReply::find($id), ['code' => 2022, 'sub' => 1404132]);

        $this->assertCount(1, $this->botcakeSends());
    }

    public function test_S_324_1_7_a_page_without_a_botcake_token_is_not_tried_and_is_recorded_cannot_fall_back(): void
    {
        PageSetting::where('page_name', 'Page Uno')->where('provider', 'botcake')->where('key', 'token')->update(['active' => false]);
        PageSettings::forget('Page Uno');

        $this->metaFail(2022, 1404132);

        $this->assertSame([], $this->botcakeSends());
        $this->assertCount(1, $this->alerts('cannot_fall_back'));
    }

    // ---- S-324.2 The page moves after failures in a row ----

    public function test_S_324_2_1_five_final_2022_failures_in_a_row_over_3_minutes_switch_the_page_to_botcake(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->metaFail(2022, 1404132);
            $this->travel(45)->seconds();
        }
        $this->assertSame('gateway', $this->provider(), 'four failures are not enough');
        $this->metaFail(2022, 1404132); // the fifth, 3 min after the first

        $this->assertSame('botcake', $this->provider());
        $e = $this->events()[0];
        $this->assertSame(['switched', 'botcake', 'send_failures'], [$e['result'], $e['to'], $e['condition']]);
        $this->assertStringContainsString('#2022 subcode 1404132', $e['error']);
        $this->assertSame(5, $e['failures']);
    }

    public function test_S_324_2_2_four_failures_then_a_success_then_four_do_not_switch(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->metaFail(2022, 1404132);
            $this->travel(30)->seconds();
        }
        $this->sendStatus($this->accepted(), 'sent');
        for ($i = 0; $i < 4; $i++) {
            $this->travel(60)->seconds();
            $this->metaFail(2022, 1404132);
        }

        $this->assertSame('gateway', $this->provider());
        $this->assertSame([], $this->events());
    }

    public function test_S_324_2_3_five_failures_within_60_seconds_wait_until_3_minutes_have_passed_and_failures_continue(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->metaFail(2022, 1404132);
            $this->travel(12)->seconds();
        }
        $this->assertSame('gateway', $this->provider(), 'five in 60 s are not 3 min');

        $this->travelTo(Carbon::parse(self::START)->addSeconds(185));
        $this->metaFail(2022, 1404132);

        $this->assertSame('botcake', $this->provider());
        $this->assertSame(6, $this->events()[0]['failures']);
    }

    public function test_S_324_2_4_a_new_error_restarts_the_run_so_mixed_errors_do_not_switch(): void
    {
        // The real no-answer rules (strikes 15 s apart, 180 s span), so the timeouts do not switch on their own here.
        config(['services.gateway.auto_switch.burst_window_seconds' => 15, 'services.gateway.auto_switch.no_answer_min_seconds' => 180]);
        $this->metaFail(2022, 1404132);
        $this->travel(40)->seconds();
        $this->metaFail(2022, 1404132);
        $this->gateway = self::READ_TIMEOUT;
        for ($i = 0; $i < 3; $i++) {
            $this->travel(40)->seconds();
            $this->reply();
        }
        $this->travel(40)->seconds();
        $this->gateway = [['status' => 'queued'], 202];
        $this->metaFail(2022, 1404132);

        $this->assertSame('gateway', $this->provider());
        $this->assertSame([], $this->events());
        $this->assertSame(['key' => '2022-1404132', 'count' => 1], array_intersect_key(app(GatewayFailover::class)->run('Page Uno', 'forbeast'), ['key' => 1, 'count' => 1]));
    }

    public function test_S_324_2_5_fifteen_pages_on_the_same_code_each_switch_and_one_alert_names_the_burst(): void
    {
        $pages = [];
        for ($p = 1; $p <= 15; $p++) {
            $pages[$p] = sprintf('Page %02d', $p);
            $this->onGateway($pages[$p], (string) (2000 + $p));
        }
        for ($i = 0; $i < 5; $i++) {
            foreach ($pages as $p => $name) $this->metaFail(2022, 1404132, 2000 + $p);
            $this->travel(46)->seconds();
        }

        foreach ($pages as $name) $this->assertSame('botcake', $this->provider($name), $name . ' switched (no burst hold)');
        $burst = $this->alerts('burst');
        $this->assertCount(1, $burst);
        // Raised when burst_pages pages have switched on the same error; the later ones join without a second alert.
        $this->assertGreaterThanOrEqual(5, $burst[0]['page_count']);
        $this->assertCount($burst[0]['page_count'], $burst[0]['pages']);
        $this->assertStringContainsString('#2022 subcode 1404132', $burst[0]['error']);
    }

    public function test_S_324_2_5_the_no_answer_burst_hold_of_the_gateway_still_holds(): void
    {
        config(['services.gateway.auto_switch.burst_pages' => 3]);
        $this->gateway = self::READ_TIMEOUT;
        $pages = ['Page A' => '3001', 'Page B' => '3002', 'Page C' => '3003'];
        foreach ($pages as $name => $id) $this->onGateway($name, $id);
        for ($i = 0; $i < 3; $i++) {
            foreach ($pages as $name => $id) (new GatewayProvider())->send($name, $id, self::PSID, [['type' => 'text', 'text' => 'x']], ChatbotProvider::ref());
        }

        foreach (array_keys($pages) as $name) $this->assertSame('gateway', $this->provider($name), 'a network outage of the gateway is held, not switched');
        $this->assertContains('held', array_column($this->events(), 'result'));
    }

    public function test_S_324_2_6_customer_side_and_content_errors_neither_count_nor_break_the_run(): void
    {
        foreach ([[2022, 1404132], [551, 1545041], [2022, 1404132], [100, 2018047], [2022, 1404132], [10, 2018278], [2022, 1404132]] as [$code, $sub]) {
            $this->metaFail($code, $sub);
            $this->travel(30)->seconds();
        }
        $this->assertSame('gateway', $this->provider());
        $this->assertSame(4, app(GatewayFailover::class)->run('Page Uno', 'forbeast')['count']);

        $this->metaFail(2022, 1404132);

        $this->assertSame('botcake', $this->provider());
        $this->assertSame(5, $this->events()[0]['failures']);
    }

    public function test_S_324_2_7_the_202_sent_does_not_reset_the_run_only_a_final_sent_does(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->metaFail(2022, 1404132);
            $this->travel(50)->seconds();
        }
        // The gateway accepts a new reply (202): not a success at Meta yet.
        (new GatewayProvider())->send('Page Uno', '1001', self::PSID, [['type' => 'text', 'text' => 'x']], ChatbotProvider::ref());
        $this->assertSame(3, app(GatewayFailover::class)->run('Page Uno', 'forbeast')['count']);
        $this->metaFail(2022, 1404132);
        $this->travel(50)->seconds();
        $this->metaFail(2022, 1404132);

        $this->assertSame('botcake', $this->provider());
    }

    // ---- S-324.3 #2022 decides by Botcake ----

    public function test_S_324_3_1_the_first_2022_is_tried_once_on_botcake_and_a_botcake_send_makes_it_a_gateway_only_block(): void
    {
        $this->metaFail(2022, 1404078);

        $this->assertCount(1, $this->botcakeSends());
        $this->assertNull(app(PageRestriction::class)->until('1001'), 'no known block: Botcake sent');
        $this->assertSame(['key' => '2022-1404078', 'count' => 1], array_intersect_key(app(GatewayFailover::class)->run('Page Uno', 'forbeast'), ['key' => 1, 'count' => 1]));
        $this->assertSame([], $this->alerts('page_block'));
    }

    public function test_S_324_3_2_botcake_restricted_until_dec_11_is_a_known_block_with_that_date_follow_ups_held_no_more_tries_owner_alerted(): void
    {
        $this->botcake = [['success' => false, 'message' => "(#2022) You're temporarily restricted from messaging users until December 11 at 3:10 AM."], 200];

        $this->metaFail(2022, 1404078);

        $this->assertSame('2026-12-11 03:10', app(PageRestriction::class)->until('1001')?->format('Y-m-d H:i'));
        $alerts = $this->alerts('page_block');
        $this->assertCount(1, $alerts);
        $this->assertStringContainsString('2026-12-11 03:10', $alerts[0]['error']);
        $this->assertSame(0, app(GatewayFailover::class)->run('Page Uno', 'forbeast')['count'] ?? 0, 'a known block is never counted');

        $this->travel(5)->minutes();
        $this->metaFail(2022, 1404078);
        $this->assertCount(1, $this->botcakeSends(), 'no further Botcake tries until the date');
        $this->assertCount(1, $this->alerts('page_block'));
    }

    public function test_S_324_3_3_botcake_2022_permission_error_without_a_date_is_a_known_block_retried_after_30_minutes(): void
    {
        $this->botcake = [['success' => false, 'message' => '(#2022) Permission Error'], 200];

        $this->metaFail(2022, 1404078);
        $this->assertSame(now()->addMinutes(30)->format('Y-m-d H:i'), app(PageRestriction::class)->until('1001')?->format('Y-m-d H:i'));
        $this->travel(10)->minutes();
        $this->metaFail(2022, 1404078);
        $this->assertCount(1, $this->botcakeSends());

        $this->travel(21)->minutes();
        $this->botcake = [['success' => true], 200];
        $this->metaFail(2022, 1404078);
        $this->assertCount(2, $this->botcakeSends(), 'tried again after 30 min');
    }

    public function test_S_324_3_4_10_1893063_behaves_like_2022(): void
    {
        $this->metaFail(10, 1893063);
        $this->assertCount(1, $this->botcakeSends());
        $this->assertSame(1, app(GatewayFailover::class)->run('Page Uno', 'forbeast')['count']);

        $this->botcake = [['success' => false, 'message' => '(#10) You are temporarily blocked from sending messages'], 200];
        $this->metaFail(10, 1893063);
        $this->assertNotNull(app(PageRestriction::class)->until('1001'), 'Botcake also refused: a known block');
        $this->assertCount(1, $this->alerts('page_block'));
    }

    // ---- S-324.4 The page comes back when the gateway works ----

    /** The probe reply that went through the gateway last. */
    private function lastProbe(): ChatbotReply
    {
        return ChatbotReply::where('via', 'forbeast')->where('client_ref', 'like', GatewayFailover::PROBE_REF . '%')->orderByDesc('id')->firstOrFail();
    }

    public function test_S_324_4_1_one_reply_every_30_minutes_goes_through_the_gateway_and_3_successes_move_the_page_back(): void
    {
        $this->switched();
        $this->travel(5)->minutes();
        $this->reply();
        $this->assertCount(0, $this->gatewaySends(), 'no probe before 30 min');

        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $this->travel(31)->minutes();
            $this->reply();
            $this->assertCount($i + 1, $this->gatewaySends(), 'one probe per 30 min');
            $this->reply(); // the next reply in the same half hour stays on Botcake
            $this->assertCount($i + 1, $this->gatewaySends());
            if ($i < 2) $this->assertSame('botcake', $this->provider());
            $ids[] = $this->lastProbe()->id;
            $this->sendStatus($this->lastProbe()->client_ref, 'sent');
        }

        $this->assertSame('gateway', $this->provider());
        $back = collect($this->events())->firstWhere('result', 'switched_back');
        $this->assertSame(['gateway', 'probe'], [$back['to'], $back['condition']]);
        $this->assertSame($ids, $back['probes']);
    }

    public function test_S_324_4_2_a_failed_probe_is_sent_by_botcake_and_the_page_stays(): void
    {
        $this->switched();
        $this->travel(31)->minutes();
        $this->reply();
        $this->sendStatus($this->lastProbe()->client_ref, 'sent');
        $this->assertSame(1, app(GatewayFailover::class)->probes('Page Uno')['ok']);
        $this->travel(31)->minutes();
        $this->reply();
        $probe = $this->lastProbe();

        $this->sendStatus($probe->client_ref, 'failed', 2022, 1404132);

        $this->assertSame('botcake', $this->provider());
        $this->assertSame([['forbeast', 'failed', 'gateway'], ['botcake', 'sent', 'likha-fb-' . $probe->id . '-1']], $this->attempts($probe->client_ref));
        $this->assertSame(0, app(GatewayFailover::class)->probes('Page Uno')['ok']);
    }

    public function test_S_324_4_3_a_healthy_health_check_alone_never_returns_a_page_switched_for_send_failures(): void
    {
        $this->switched();
        for ($m = 0; $m < 70; $m++) {
            $this->travel(1)->minutes();
            app(ForbeastWatch::class)->switchBack('Page Uno');
        }

        $this->assertSame('botcake', $this->provider());
        $this->assertNotContains('switched_back', array_column($this->events(), 'result'));
    }

    public function test_S_324_4_4_a_persons_provider_change_after_the_switch_wins(): void
    {
        $this->switched();
        $this->travel(2)->minutes();
        $user = $this->user('CEO');
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'gateway', false, $user->id);
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'botcake', false, $user->id);

        for ($i = 0; $i < 4; $i++) {
            $this->travel(31)->minutes();
            $this->reply();
        }

        $this->assertSame([], $this->gatewaySends(), 'no probe once a person chose');
        $this->assertSame('botcake', $this->provider());
    }

    // ---- S-324.5 Botcake fails too ----

    public function test_S_324_5_1_a_failed_botcake_try_is_retried_once_after_1_minute_then_failed_on_both(): void
    {
        $this->botcake = [['success' => false, 'message' => 'Customer not found in Botcake'], 400];
        Queue::fake([SendOnBotcake::class]);
        $ref = $this->accepted();
        $this->sendStatus($ref, 'failed', 2022, 1404132);
        $id = (int) ChatbotReply::where('client_ref', $ref)->value('id');
        Queue::assertPushed(SendOnBotcake::class, fn ($j) => $j->replyId === $id && $j->attempt === 1);
        (new SendOnBotcake($id, 1))->handle();

        Queue::assertPushed(SendOnBotcake::class, fn ($j) => $j->replyId === $id && $j->attempt === 2 && (int) $j->delay === 60);
        $this->travel(61)->seconds();
        (new SendOnBotcake($id, 2))->handle();

        $this->assertCount(2, $this->botcakeSends());
        Queue::assertPushed(SendOnBotcake::class, 2);
        $both = $this->alerts('failed_both');
        $this->assertCount(1, $both);
        $this->assertSame([['forbeast', 'failed', 'gateway'], ['botcake', 'failed', 'likha-fb-' . $id . '-1'], ['botcake', 'failed', 'likha-fb-' . $id . '-2']], $this->attempts($ref));
    }

    public function test_S_324_5_2_five_same_error_botcake_failures_with_a_working_last_probe_move_the_page_back_to_the_gateway(): void
    {
        $this->switched();
        $this->travel(31)->minutes();
        $this->reply();
        $this->sendStatus($this->lastProbe()->client_ref, 'sent');
        $this->botcake = [['success' => false, 'message' => '(#200) Requires pages_messaging permission'], 400];

        for ($i = 0; $i < 5; $i++) {
            $this->travel(20)->seconds();
            $this->reply();
        }

        $this->assertSame('gateway', $this->provider());
        $back = collect($this->events())->firstWhere('result', 'switched_back');
        $this->assertSame('botcake_failures', $back['condition']);
    }

    public function test_S_324_5_3_the_same_without_a_working_gateway_alerts_no_working_bot_and_does_not_move(): void
    {
        $this->switched();
        $this->botcake = [['success' => false, 'message' => '(#200) Requires pages_messaging permission'], 400];

        for ($i = 0; $i < 6; $i++) {
            $this->travel(20)->seconds();
            $this->reply();
        }

        $this->assertSame('botcake', $this->provider());
        $alerts = $this->alerts('no_working_bot');
        $this->assertCount(1, $alerts);
        $this->assertSame('Page Uno', $alerts[0]['page']);
        $this->assertStringContainsString('#200', $alerts[0]['error']);
    }

    // ---- S-324.6 Known blocks are shown before a move ----

    public function test_S_324_6_1_a_batch_or_watcher_return_never_moves_a_page_with_an_active_known_block(): void
    {
        // A returnable switch (health), healthy for long, but Botcake said the page is restricted until Dec 11.
        app(ForbeastWatch::class)->switch('Page Uno', 'health', 'Forbeast health check failed', [], [], 'forbeast');
        $this->block('2026-12-11 03:10:00');
        for ($m = 0; $m < 40; $m++) {
            $this->travel(1)->minutes();
            app(ForbeastWatch::class)->switchBack('Page Uno');
        }
        $this->assertSame('botcake', $this->provider(), 'the watcher does not return a blocked page');

        $this->actingAs($this->user('CEO'));
        $this->postJson(route('chatbot.provider'), ['page_names' => ['Page Uno'], 'provider' => 'gateway'])->assertStatus(409);
        $this->assertSame('botcake', $this->provider(), 'the batch does not move it without a confirm');
    }

    public function test_S_324_6_2_the_provider_switch_on_chatbot_pages_shows_the_block_and_its_date_and_needs_a_confirm(): void
    {
        app(ForbeastWatch::class)->switch('Page Uno', 'health', 'Forbeast health check failed', [], [], 'forbeast');
        $this->block('2026-12-11 03:10:00');
        $this->actingAs($this->user('CEO'));

        $res = $this->postJson(route('chatbot.provider'), ['page_name' => 'Page Uno', 'provider' => 'gateway'])->assertStatus(409);
        $this->assertTrue($res->json('needs_confirm'));
        $this->assertSame([['page' => 'Page Uno', 'until' => '2026-12-11 03:10']], $res->json('blocks'));
        $this->assertStringContainsString('2026-12-11 03:10', $res->json('error'));

        $this->postJson(route('chatbot.provider'), ['page_name' => 'Page Uno', 'provider' => 'gateway', 'confirm_block' => 1])->assertOk();
        $this->assertSame('gateway', $this->provider());
        // The page asks the person, then sends the confirm.
        $this->assertStringContainsString('confirm_block', file_get_contents(resource_path('views/chatbot/index.blade.php')));
    }

    // ---- S-324.7 The rules screen ----

    public function test_S_324_7_1_the_screen_lists_the_seeded_classes_and_numbers_the_ceo_edits_and_the_next_send_follows(): void
    {
        $this->actingAs($this->user('CEO'));
        $page = $this->get(route('chatbot.failover'))->assertOk();
        foreach (['1404132', '1893063', '1545041', '2018278', '2018047', 'Upload attachment failure', 'page_restricted', 'reconnect_needed', 'window_closed'] as $text) $page->assertSee($text);
        $this->assertSame(['switch_after' => 5, 'switch_minutes' => 3, 'probe_minutes' => 30, 'return_after' => 3], array_intersect_key(app(GatewayFailover::class)->numbers(), array_flip(['switch_after', 'switch_minutes', 'probe_minutes', 'return_after'])));

        $this->post(route('chatbot.failover.save'), ['numbers' => ['switch_after' => 2, 'switch_minutes' => 1, 'probe_minutes' => 30, 'return_after' => 3],
            'rules' => ['551.any' => ['meaning' => 'Person unavailable', 'class' => 'customer', 'botcake' => '1', 'counts' => '0']]])->assertRedirect();
        $this->assertSame(2, app(GatewayFailover::class)->numbers()['switch_after']);

        $this->metaFail(551, 1545041); // now tried on Botcake (the rule says so)
        $this->assertCount(1, $this->botcakeSends());
        $this->metaFail(2022, 1404132);
        $this->travel(61)->seconds();
        $this->metaFail(2022, 1404132);
        $this->assertSame('botcake', $this->provider(), 'two failures over a minute, as edited');

        $this->actingAs($this->user('Admin', 'admin@example.test'));
        $this->post(route('chatbot.failover.save'), ['numbers' => ['switch_after' => 9]])->assertForbidden();
    }

    public function test_S_324_7_2_an_invalid_n_or_m_is_refused_and_the_old_value_kept(): void
    {
        $this->actingAs($this->user('CEO'));
        foreach (['abc', '0', '-2', '2.5', ''] as $bad) {
            $this->post(route('chatbot.failover.save'), ['numbers' => ['switch_after' => $bad, 'switch_minutes' => 3, 'probe_minutes' => 30, 'return_after' => 3]])->assertSessionHasErrors();
            $this->post(route('chatbot.failover.save'), ['numbers' => ['switch_after' => 5, 'switch_minutes' => $bad, 'probe_minutes' => 30, 'return_after' => 3]])->assertSessionHasErrors();
        }

        $n = app(GatewayFailover::class)->numbers();
        $this->assertSame([5, 3], [$n['switch_after'], $n['switch_minutes']]);
    }

    public function test_S_324_7_3_a_code_seen_for_the_first_time_shows_as_new_with_its_count_and_first_page_and_alerts_once(): void
    {
        $this->metaFail(4567, 9876543, 1001, 'Message failed for recipient 61234567890123 at page 100012345678');
        $this->travel(1)->minutes();
        $this->metaFail(4567, 9876543);

        $alerts = $this->alerts('new_code');
        $this->assertCount(1, $alerts);
        $this->assertStringContainsString('#4567 subcode 9876543', $alerts[0]['error']);
        $new = collect(app(GatewayFailover::class)->newCodes())->firstWhere('id', '4567.9876543');
        $this->assertSame(['count' => 2, 'page' => 'Page Uno'], ['count' => $new['count'], 'page' => $new['page']]);
        // Meta's text is kept, cut and with the ids masked.
        $this->assertSame('Message failed for recipient [id] at page [id]', $new['message']);

        $this->actingAs($this->user('CEO'));
        $this->get(route('chatbot.failover'))->assertOk()->assertSee('New')->assertSee('9876543')->assertSee('Page Uno');
    }

    // ---- Done when 4: the Nov 28 21:23 replay ----

    public function test_S_324_replay_nov_28_2123_fifteen_pages_2022_1404132_every_send_failing_move_within_3_to_4_minutes_and_every_reply_is_resent(): void
    {
        $pages = [];
        for ($p = 1; $p <= 15; $p++) {
            $pages[$p] = sprintf('Incepxion %02d', $p);
            $this->onGateway($pages[$p], (string) (5000 + $p));
        }
        $start = now()->copy();
        $moved = [];
        $failed = 0;
        // Every page answers a customer every 20 s; every gateway reply is accepted (202) and fails at Meta.
        for ($t = 0; $t <= 300; $t += 20) {
            $this->travelTo($start->copy()->addSeconds($t));
            foreach ($pages as $p => $name) {
                if ($this->provider($name) !== 'gateway') continue;
                $this->metaFail(2022, 1404132, 5000 + $p);
                $failed++;
                if ($this->provider($name) === 'botcake') $moved[$name] = $t;
            }
        }

        $this->assertCount(15, $moved, 'every page on Botcake');
        foreach ($moved as $name => $t) $this->assertTrue($t >= 180 && $t <= 240, $name . ' moved at ' . $t . ' s');
        $this->assertCount($failed, $this->botcakeSends(), 'every failed reply re-sent on Botcake');
        $this->assertSame($failed, ChatbotReply::where('via', 'botcake')->where('status', 'sent')->where('client_ref', 'like', 'likha-fb-%')->count());
        $this->assertCount(1, $this->alerts('burst'));
    }

    // ---- Spec 353: the gateway's "held: page_restricted" is decided by Botcake ----

    private const HELD = 'held: page_restricted';

    /** A reply accepted, then the gateway's send_status "held: page_restricted" (no Meta code: its own 60-minute page hold). @return string client_ref */
    private function held(int $pageId = 1001): string
    {
        $ref = $this->accepted($pageId);
        $this->sendStatus($ref, 'failed', null, null, $pageId, self::HELD);

        return $ref;
    }

    /** The restricted_until / restricted_by rows ever written (active or not). */
    private function restrictionRows(): int
    {
        return PageSetting::where('provider', 'chatbot')->whereIn('key', [PageRestriction::UNTIL_KEY, PageRestriction::BY_KEY])->count();
    }

    /** Runs the queued SendOnBotcake jobs not run yet, in order, as the chatbot worker does. */
    private function runBotcakeJobs(int &$ran): void
    {
        $jobs = Queue::pushed(SendOnBotcake::class)->values();
        for (; $ran < $jobs->count(); $ran++) $jobs[$ran]->handle();
    }

    public function test_S_353_1_1_a_held_reply_is_sent_once_on_botcake_and_no_known_block_is_written(): void
    {
        $ref = $this->held();

        $id = (int) ChatbotReply::where('client_ref', $ref)->value('id');
        $this->assertSame([['forbeast', 'failed', 'gateway'], ['botcake', 'sent', 'likha-fb-' . $id . '-1']], $this->attempts($ref));
        $sends = $this->botcakeSends('1001');
        $this->assertCount(1, $sends);
        $this->assertSame('Your order is ready', $sends[0]['data']['content']['messages'][0]['text']);
        $this->assertNull(app(PageRestriction::class)->until('1001'));
        $this->assertSame(0, $this->restrictionRows(), 'no restricted_until for the held answer');
        $this->assertSame([], $this->alerts('page_block'));
        // Counted (Botcake sent: the hold was the gateway's only).
        $this->assertSame(['key' => 'held-page_restricted', 'count' => 1], array_intersect_key(app(GatewayFailover::class)->run('Page Uno', 'forbeast'), ['key' => 1, 'count' => 1]));

        // Botcake failing for another reason does not make it a block either.
        $this->botcake = [['success' => false, 'message' => 'Customer not found in Botcake'], 400];
        $this->held();
        $this->assertSame(0, $this->restrictionRows());
    }

    public function test_S_353_1_2_botcake_refusing_a_held_reply_with_a_block_sets_the_known_block_as_today(): void
    {
        $cases = [
            ['Page Uno', 1001, "(#2022) You're temporarily restricted from messaging users until December 11 at 3:10 AM.", '2026-12-11 03:10'],
            ['Page Dos', 1002, '(#10) You are temporarily blocked from sending messages', '2026-11-28 21:53'],
            ['Page Tres', 1003, '(#2022) Permission Error', '2026-11-28 21:53'],
        ];
        foreach ($cases as [$page, $id, $text, $until]) {
            if ($id !== 1001) $this->onGateway($page, (string) $id);
            $this->botcake = [['success' => false, 'message' => $text], 200];

            $this->held($id);

            $this->assertCount(1, $this->botcakeSends((string) $id), $page . ': tried once on Botcake');
            $this->assertSame($until, app(PageRestriction::class)->until((string) $id)?->format('Y-m-d H:i'), $page);
        }
        $this->assertSame(['Page Uno', 'Page Dos', 'Page Tres'], array_column($this->alerts('page_block'), 'page'));
    }

    public function test_S_353_1_3_replay_super_saver_depot_dec_4_one_10_1893063_then_held_answers_all_go_to_botcake_with_no_known_block_and_the_page_switches(): void
    {
        Queue::fake([SendOnBotcake::class]);
        $ran = 0;
        $this->travelTo(Carbon::parse('2026-12-04 16:45:30'));
        $this->onGateway('Super Saver Depot', '7001');

        // 16:45:30 Meta refuses one reply; 16:45:32 the gateway answers "held" to the next ones (its 60-minute page hold).
        $first = $this->metaFail(10, 1893063, 7001);
        $this->travel(2)->seconds();
        $held = [$this->held(7001), $this->held(7001)];
        $this->assertNull(app(PageRestriction::class)->until('7001'), 'the held answers set no known block');
        $this->assertSame(0, $this->restrictionRows());

        // 16:45:35 the chatbot worker sends them on Botcake: all sent.
        $this->travel(3)->seconds();
        $this->runBotcakeJobs($ran);
        $this->assertCount(3, $this->botcakeSends('7001'));
        foreach ([$first, ...$held] as $ref) {
            $id = (int) ChatbotReply::where('client_ref', $ref)->value('id');
            $this->assertSame(['botcake', 'sent', 'likha-fb-' . $id . '-1'], $this->attempts($ref)[1]);
        }

        // The flow replies after it keep failing "held" for the gateway's hour: each goes to Botcake, and the page moves.
        $moved = null;
        for ($t = 30; $t <= 300 && $moved === null; $t += 30) {
            $this->travelTo(Carbon::parse('2026-12-04 16:45:35')->addSeconds($t));
            $held[] = $this->held(7001);
            $this->runBotcakeJobs($ran);
            if ($this->provider('Super Saver Depot') === 'botcake') $moved = $t;
        }

        $this->assertCount(count($held) + 1, $this->botcakeSends('7001'), 'every failed reply sent on Botcake');
        $this->assertSame(0, $this->restrictionRows(), 'no known block before or after Botcake\'s success');
        $this->assertSame([], $this->alerts('page_block'));
        $this->assertNotNull($moved, 'the page switched by itself');
        $e = $this->events('Super Saver Depot')[0];
        $this->assertSame(['switched', 'botcake', 'send_failures', 'held-page_restricted'], [$e['result'], $e['to'], $e['condition'], $e['failure_key']]);
        $this->assertGreaterThanOrEqual(5, $e['failures']);
        $this->assertTrue($moved >= 180 && $moved <= 210, 'moved ' . $moved . ' s after Botcake\'s first send (3 min of held failures)');
    }

    public function test_S_353_2_1_five_held_failures_in_a_row_over_3_minutes_switch_the_page_to_botcake(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->held();
            $this->travel(45)->seconds();
        }
        $this->assertSame('gateway', $this->provider(), 'four failures are not enough');
        $this->held();

        $this->assertSame('botcake', $this->provider());
        $e = $this->events()[0];
        $this->assertSame(['switched', 'botcake', 'send_failures', 5], [$e['result'], $e['to'], $e['condition'], $e['failures']]);
        $this->assertSame('held-page_restricted', $e['failure_key']);
    }

    public function test_S_353_2_2_a_page_switched_on_held_failures_comes_back_by_the_probes_and_a_held_probe_restarts_the_count(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->held();
            $this->travel(45)->seconds();
        }
        $this->assertSame('botcake', $this->provider());

        $this->travel(31)->minutes();
        $this->reply();
        $this->sendStatus($this->lastProbe()->client_ref, 'sent');
        $this->assertSame(1, app(GatewayFailover::class)->probes('Page Uno')['ok']);
        $this->travel(31)->minutes();
        $this->reply();
        $probe = $this->lastProbe();
        $this->sendStatus($probe->client_ref, 'failed', null, null, 1001, self::HELD);

        $this->assertSame(0, app(GatewayFailover::class)->probes('Page Uno')['ok'], 'the held probe restarts the count');
        $this->assertSame([['forbeast', 'failed', 'gateway'], ['botcake', 'sent', 'likha-fb-' . $probe->id . '-1']], $this->attempts($probe->client_ref));
        $this->assertNull(app(PageRestriction::class)->until('1001'), 'no known block, so the probes go on');

        for ($i = 0; $i < 3; $i++) {
            $this->travel(31)->minutes();
            $this->reply();
            $this->sendStatus($this->lastProbe()->client_ref, 'sent');
        }
        $this->assertSame('gateway', $this->provider());
        $this->assertSame('probe', collect($this->events())->firstWhere('result', 'switched_back')['condition']);
    }

    public function test_S_353_2_3_a_gateway_success_between_held_failures_resets_the_run(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->held();
            $this->travel(30)->seconds();
        }
        $this->sendStatus($this->accepted(), 'sent');
        for ($i = 0; $i < 4; $i++) {
            $this->travel(60)->seconds();
            $this->held();
        }

        $this->assertSame('gateway', $this->provider());
        $this->assertSame([], $this->events());
        $run = app(GatewayFailover::class)->run('Page Uno', 'forbeast');
        $this->assertSame(['held-page_restricted', 4], [$run['key'] ?? null, $run['count'] ?? null], 'the run started over after the success');
    }

    public function test_S_353_4_the_rules_screen_shows_held_page_restricted_as_botcake_decides_and_a_saved_row_still_overrides_the_seed(): void
    {
        $this->actingAs($this->user('CEO'));
        $html = $this->get(route('chatbot.failover'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<tr data-class="held\.page_restricted">(.*?)<\/tr>/s', $html, $m));
        $selected = fn (string $name) => preg_match('/name="rules\[held\.page_restricted\]\[' . $name . '\]".*?<option value="([^"]*)" selected/s', $m[1], $s) ? $s[1] : null;
        $this->assertSame(['page_block_check', '1', '1'], [$selected('class'), $selected('botcake'), $selected('counts')]);
        $this->assertStringContainsString('<option value="page_block_check" selected>Botcake decides (#2022)</option>', $m[1]);

        // A saved row wins over the seed: here no try and no count. The held answer still writes no known block.
        $this->post(route('chatbot.failover.save'), ['numbers' => ['switch_after' => 5, 'switch_minutes' => 3, 'probe_minutes' => 30, 'return_after' => 3],
            'rules' => ['held.page_restricted' => ['meaning' => 'Held by the gateway', 'class' => 'page_block', 'botcake' => '0', 'counts' => '0']]])->assertRedirect();
        $this->held();

        $this->assertSame([], $this->botcakeSends());
        $this->assertSame([], app(GatewayFailover::class)->run('Page Uno', 'forbeast'));
        $this->assertSame(0, $this->restrictionRows());
    }

    public function test_S_353_5_inbox_sends_and_test_runs_are_still_not_resent_on_botcake(): void
    {
        // An Inbox (manual) send that fails at Meta or is held: a person sees the error.
        $manual = function (): string {
            $ref = $this->accepted();
            DB::table('chatbot_replies')->where('client_ref', $ref)->update(['kind' => 'manual']);

            return $ref;
        };
        $this->sendStatus($manual(), 'failed', 2022, 1404132);
        $this->sendStatus($manual(), 'failed', null, null, 1001, self::HELD);
        $this->assertSame(2, ChatbotReply::where('kind', 'manual')->where('status', 'failed')->count());
        // A flow test run that the gateway refuses.
        $this->gateway = [['error' => 'internal'], 500];
        $chat = $this->chat();
        $run = new FlowRun(1, [], 'Page Uno', '1001', [], new CustomerFields(1001, (int) self::PSID), $chat->id, 'hm', 'Ana Cruz', now('Asia/Manila')->format('Y-m-d H:i'), true);
        $o = app(BotcakeOutbox::class)->send($run, 'n2', [['type' => 'text', 'text' => 'Test']]);

        $this->assertSame('failed', $o['status']);
        $this->assertSame([], $this->botcakeSends());
    }

    // ---- Spec 460: a slow gateway answer is not a page block ----

    private const BLOCK = '(#2022) Permission Error';
    private int $decided = 0;

    /** Decisions are queued, not run; the watcher's own no-answer rules (strikes, 180 s) never switch the page here. */
    private function slowGateway(string|array $gateway = self::READ_TIMEOUT, string $botcake = self::BLOCK): void
    {
        Queue::fake([DecidePageBlock::class]);
        config(['services.gateway.auto_switch.burst_window_seconds' => 15, 'services.gateway.auto_switch.no_answer_min_seconds' => 180]);
        $this->gateway = $gateway;
        $this->botcake = [['success' => false, 'message' => $botcake], 200];
    }

    /** One reply the gateway did not answer, with its Botcake copy refused. @return string the gateway row's client_ref */
    private function slowReply(string $page = 'Page Uno', int $pageId = 1001): string
    {
        $before = count($this->botcakeSends());
        $o = $this->reply($page, $pageId);
        $this->assertSame('failed', $o['status']);
        $this->assertCount($before + 1, $this->botcakeSends(), 'the Botcake copy goes out as before');

        return (string) ChatbotReply::where('page_id', $pageId)->where('via', 'forbeast')->orderByDesc('id')->value('client_ref');
    }

    /** The queued decisions not run yet, run $after seconds from now. @return int how many ran */
    private function decide(int $after = 60): int
    {
        $this->travel($after)->seconds();
        $jobs = Queue::pushed(DecidePageBlock::class)->values()->slice($this->decided);
        $this->decided += $jobs->count();
        foreach ($jobs as $job) {
            $this->assertSame(['chatbot', 60], [$job->queue, $job->delay], 'on the queue of the Botcake retry, after the wait');
            app()->call([$job, 'handle']);
        }

        return $jobs->count();
    }

    private function until(int $pageId = 1001): ?string
    {
        return app(PageRestriction::class)->until((string) $pageId)?->format('Y-m-d H:i');
    }

    private function assertNotHeld(string $why = ''): void
    {
        $this->assertNull($this->until(), 'follow-ups not held: ' . $why);
        $this->assertSame(0, $this->restrictionRows(), 'no block was ever written: ' . $why);
        $this->assertSame([], $this->alerts('page_block'), $why);
    }

    private function assertHeldAsToday(): void
    {
        $this->assertSame(now()->addMinutes(30)->format('Y-m-d H:i'), $this->until());
        $alerts = $this->alerts('page_block');
        $this->assertCount(1, $alerts);
        $this->assertSame('Known page block (Gateway did not answer (timeout)): Meta restricted the page; tried again after 30 min. Follow-ups are held.', $alerts[0]['error']);
    }

    /** A bot send of the page that the gateway delivered now, except for what $over says. */
    private function deliveredRow(array $over = []): void
    {
        DB::table('chatbot_replies')->insert(array_merge([
            'page_id' => 1001, 'psid' => 6012345678905555, 'chat_id' => null, 'node_id' => 'n2', 'kind' => 'send', 'content' => '[]', 'status' => 'sent', 'http' => 202,
            'sent_at' => now()->toDateTimeString(), 'via' => 'forbeast', 'client_ref' => 'likha-' . uniqid('', true), 'confirmed_status' => 'sent', 'confirmed_at' => now()->toDateTimeString(),
        ], $over));
    }

    public function test_S_460_1_the_timed_out_reply_itself_was_sent_after_all_no_block_no_alert_follow_ups_not_held(): void
    {
        $this->slowGateway();
        $ref = $this->slowReply();
        $this->assertNotHeld('nothing is recorded before the decision');

        $this->travel(20)->seconds();
        $this->sendStatus($ref, 'sent');
        $this->assertSame(1, $this->decide(40));

        $this->assertNotHeld('the reply reached the customer through the gateway');
    }

    public function test_S_460_1_a_final_sent_that_meta_took_just_before_the_site_gave_up_still_clears_the_reply_itself(): void
    {
        $this->slowGateway();
        $ref = $this->slowReply();
        $this->sendStatus($ref, 'sent');
        ChatbotReply::where('client_ref', $ref)->update(['confirmed_at' => now()->subSeconds(2)]);

        $this->assertSame(1, $this->decide());

        $this->assertNotHeld();
    }

    public function test_S_460_2_another_bot_send_of_the_page_through_the_gateway_was_delivered_since_no_block(): void
    {
        $this->slowGateway();
        $other = $this->accepted(); // accepted just before the failure, delivered after it
        $this->travel(5)->seconds();
        $this->slowReply();
        $this->travel(10)->seconds();
        $this->sendStatus($other, 'sent');

        $this->assertSame(1, $this->decide(50));

        $this->assertNotHeld('the page delivers');
    }

    public function test_S_460_2_the_echo_of_a_sent_reply_since_the_failure_is_proof_too(): void
    {
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_12_09_366000_add_life_to_chatbot_replies.php']]);
        (new \ReflectionProperty(ChatbotReply::class, 'hasLife'))->setValue(null, null);
        $this->slowGateway();
        $this->slowReply();
        $this->deliveredRow(['sent_at' => now()->subSeconds(4)->toDateTimeString(), 'confirmed_at' => now()->subSeconds(3)->toDateTimeString(), 'echoed_at' => now()->addSecond()->toDateTimeString()]);

        $this->assertSame(1, $this->decide());

        $this->assertNotHeld();
    }

    public function test_S_460_3_no_gateway_delivery_since_the_failure_records_the_block_and_the_alert_after_the_wait(): void
    {
        $this->slowGateway();
        $this->slowReply();
        $this->assertNotHeld('not at once');

        $this->assertSame(1, $this->decide());

        $this->assertHeldAsToday();
    }

    public function test_S_460_3_the_date_in_any_refusal_of_the_window_is_kept(): void
    {
        $this->slowGateway();
        $this->slowReply();
        foreach (["(#2022) You're temporarily restricted from messaging users until December 11 at 3:10 AM.", self::BLOCK] as $message) {
            $this->travel(5)->seconds();
            $this->botcake = [['success' => false, 'message' => $message], 200];
            $this->slowReply();
        }

        $this->assertSame(1, $this->decide(50));

        $this->assertSame('2026-12-11 03:10', $this->until());
        $this->assertCount(1, $this->alerts('page_block'));
    }

    public function test_S_460_4_a_meta_2022_of_another_reply_whose_botcake_copy_is_refused_records_the_block_at_once(): void
    {
        $this->slowGateway();
        $this->slowReply();
        $this->travel(10)->seconds();
        $this->metaFail(2022, 1404078);
        $until = now()->addMinutes(30)->format('Y-m-d H:i');
        $this->assertSame($until, $this->until(), 'Meta\'s own words: not after the wait');

        $this->assertSame(1, $this->decide(50));

        $this->assertSame($until, $this->until());
        $this->assertCount(1, $this->alerts('page_block'));
    }

    public function test_S_460_4_the_timed_out_reply_itself_ends_in_a_meta_2022_and_the_decision_records_the_block(): void
    {
        $this->slowGateway();
        $ref = $this->slowReply();
        $this->travel(10)->seconds();
        $this->sendStatus($ref, 'failed', 2022, 1404078);
        $this->assertCount(1, $this->botcakeSends(), 'its Botcake copy was already tried');
        $this->assertNotHeld('not before the decision');

        $this->assertSame(1, $this->decide(50));

        $this->assertHeldAsToday();
    }

    public function test_S_460_4_a_page_that_really_gets_blocked_after_a_delivery_is_still_held_at_once(): void
    {
        $this->slowGateway();
        $ref = $this->slowReply();
        $this->travel(5)->seconds();
        $this->sendStatus($ref, 'sent');
        $this->travel(5)->seconds();
        $this->metaFail(2022, 1404078);
        $until = now()->addMinutes(30)->format('Y-m-d H:i');
        $this->assertSame($until, $this->until(), 'the #2022 is decided by its own Botcake try, not by the wait');

        $this->assertSame(1, $this->decide(50));

        $this->assertSame($until, $this->until(), 'the decision never clears a block');
        $this->assertCount(1, $this->alerts('page_block'));
    }

    public function test_S_460_5_deliveries_that_say_nothing_about_this_page_on_this_gateway_since_the_failure_are_not_proof(): void
    {
        $this->slowGateway();
        $this->page('Page Dos', '1002');
        $this->slowReply();
        foreach ([
            'before the failure' => ['sent_at' => now()->subSeconds(20)->toDateTimeString(), 'confirmed_at' => now()->subSecond()->toDateTimeString()],
            'another page' => ['page_id' => 1002],
            'another gateway' => ['via' => 'incepxionbot'],
            'a Botcake send' => ['via' => 'botcake', 'http' => 200],
            'the fallback copy of the site' => ['via' => 'botcake', 'http' => 200, 'client_ref' => 'likha-fb-999-1'],
            'a person (Inbox)' => ['kind' => 'manual'],
            'an echo of another sender' => ['kind' => 'echo', 'via' => null],
            'only accepted' => ['confirmed_status' => null, 'confirmed_at' => null],
            'failed at Meta' => ['status' => 'failed', 'confirmed_status' => 'failed'],
        ] as $over) $this->deliveredRow($over);

        $this->assertSame(1, $this->decide());

        $this->assertHeldAsToday();
    }

    public function test_S_460_6_2022_10_1893063_and_held_from_the_gateway_are_recorded_at_once_as_before(): void
    {
        $this->slowGateway();
        $cases = ['Page Uno' => [1001, fn () => $this->metaFail(2022, 1404078)], 'Page Dos' => [1002, fn () => $this->metaFail(10, 1893063, 1002)], 'Page Tres' => [1003, fn () => $this->held(1003)]];
        foreach ($cases as $page => [$id, $fail]) {
            if ($id !== 1001) $this->onGateway($page, (string) $id);
            $this->deliveredRow(['page_id' => $id]); // a delivery a moment ago changes nothing
            $fail();
            $this->assertSame(now()->addMinutes(30)->format('Y-m-d H:i'), $this->until($id), $page);
        }
        $this->assertSame(array_keys($cases), array_column($this->alerts('page_block'), 'page'));
        Queue::assertNotPushed(DecidePageBlock::class);
    }

    public function test_S_460_7_a_timeout_that_botcake_sends_or_fails_for_another_reason_is_unchanged(): void
    {
        $this->slowGateway();
        Queue::fake([DecidePageBlock::class, SendOnBotcake::class]);
        $this->botcake = [['success' => true], 200];
        $this->assertSame('sent', $this->reply()['status']);

        $this->botcake = [['success' => false, 'message' => 'Customer not found in Botcake'], 400];
        $id = (int) ChatbotReply::where('client_ref', $this->slowReply())->value('id');
        Queue::assertPushed(SendOnBotcake::class, fn ($j) => $j->replyId === $id && $j->attempt === 2 && (int) $j->delay === 60);
        $this->travel(60)->seconds();
        Queue::pushed(SendOnBotcake::class)->first()->handle();

        $this->assertCount(1, $this->alerts('failed_both'));
        Queue::assertPushed(SendOnBotcake::class, 1);
        Queue::assertNotPushed(DecidePageBlock::class);
        $this->assertNotHeld();
    }

    public function test_S_460_7_the_second_botcake_try_refused_with_a_block_waits_for_the_decision_too(): void
    {
        $this->slowGateway();
        Queue::fake([DecidePageBlock::class, SendOnBotcake::class]);
        $this->botcake = [['success' => false, 'message' => 'Customer not found in Botcake'], 400];
        $ref = $this->slowReply();
        $this->travel(60)->seconds();
        $this->botcake = [['success' => false, 'message' => self::BLOCK], 200];
        Queue::pushed(SendOnBotcake::class)->first()->handle();
        $this->assertNotHeld();
        $this->sendStatus($ref, 'sent');

        $this->assertSame(1, $this->decide());

        $this->assertNotHeld();
    }

    public function test_S_460_8_connect_and_http_5xx_behave_like_a_timeout(): void
    {
        $cases = ['Page Dos' => [1002, 'cURL error 7: Failed to connect to gw.example.test port 443', 'Could not reach the gateway'], 'Page Tres' => [1003, [['error' => 'internal'], 503], 'HTTP 503']];
        foreach ($cases as $page => [$id, $gateway, $label]) {
            $this->decided = 0;
            $this->slowGateway($gateway);
            $this->onGateway($page, (string) $id);

            $this->slowReply($page, $id);
            $this->assertNull($this->until($id), $page . ': not at once');
            $this->deliveredRow(['page_id' => $id]);
            $this->assertSame(1, $this->decide());
            $this->assertNull($this->until($id), $page . ': delivered since');

            $this->slowReply($page, $id);
            $this->assertSame(1, $this->decide());
            $this->assertNotNull($this->until($id), $page . ': no delivery since');
            $alerts = collect($this->alerts('page_block'))->where('page', $page)->values();
            $this->assertCount(1, $alerts);
            $this->assertStringContainsString('(' . $label . ')', $alerts[0]['error']);
        }
    }

    public function test_S_460_9_many_timed_out_replies_of_one_page_make_one_decision_per_window_and_one_alert(): void
    {
        $this->slowGateway();
        for ($i = 0; $i < 12; $i++) {
            $this->slowReply();
            $this->travel(3)->seconds();
        }
        Queue::assertPushed(DecidePageBlock::class, 1);
        $this->deliveredRow();
        $this->assertSame(1, $this->decide(24));
        $this->assertNotHeld();
        Queue::assertPushed(DecidePageBlock::class, 1);

        // The next window gets its own decision.
        for ($i = 0; $i < 12; $i++) $this->slowReply();
        Queue::assertPushed(DecidePageBlock::class, 2);
        $this->assertSame(1, $this->decide());
        $this->assertHeldAsToday();
        Queue::assertPushed(DecidePageBlock::class, 2);
    }

    public function test_S_460_9_a_later_refusal_in_the_window_that_no_delivery_followed_gets_one_more_decision(): void
    {
        $this->slowGateway();
        $this->slowReply();
        $this->travel(5)->seconds();
        $this->deliveredRow(); // says something about the first reply only
        $this->travel(40)->seconds();
        $this->slowReply();

        $this->assertSame(1, $this->decide(15));
        $this->assertNotHeld('the first reply');
        Queue::assertPushed(DecidePageBlock::class, 2);

        $this->assertSame(1, $this->decide());
        $this->assertHeldAsToday();
        Queue::assertPushed(DecidePageBlock::class, 2);
    }

    public function test_S_460_9_each_page_has_its_own_decision(): void
    {
        $this->slowGateway();
        $this->onGateway('Page Dos', '1002');
        $this->slowReply();
        $this->slowReply('Page Dos', 1002);
        $this->deliveredRow();

        $this->assertSame(2, $this->decide());

        $this->assertNull($this->until(1001));
        $this->assertNotNull($this->until(1002));
        $this->assertSame(['Page Dos'], array_column($this->alerts('page_block'), 'page'));
    }

    public function test_S_460_10_a_page_already_under_a_block_when_the_decision_runs_is_left_as_it_is(): void
    {
        $this->slowGateway();
        $this->slowReply();
        $this->travel(10)->seconds();
        $this->assertSame(0, $this->restrictionRows());
        $this->block('2026-12-11 03:10:00');
        $rows = $this->restrictionRows();

        $this->assertSame(1, $this->decide(50));

        $this->assertSame('2026-12-11 03:10', $this->until());
        $this->assertSame($rows, $this->restrictionRows());
        $this->assertSame([], $this->alerts('page_block'), 'no second alert');
    }

    public function test_S_460_11_the_decision_run_twice_or_late_on_the_same_deliveries_gives_the_same_result(): void
    {
        // Nothing delivered: a block, once.
        $this->slowGateway();
        $this->slowReply();
        $this->assertSame(1, $this->decide(7200));
        $this->assertHeldAsToday();
        app()->call([Queue::pushed(DecidePageBlock::class)->last(), 'handle']);
        $this->assertHeldAsToday();

        // Delivered: no block, each time.
        $this->onGateway('Page Dos', '1002');
        $this->slowReply('Page Dos', 1002);
        $this->deliveredRow(['page_id' => 1002]);
        $this->assertSame(1, $this->decide(7200));
        app()->call([Queue::pushed(DecidePageBlock::class)->last(), 'handle']);
        $this->assertNull($this->until(1002));
        $this->assertCount(1, $this->alerts('page_block'));
        Queue::assertPushed(DecidePageBlock::class, 2);
    }

    public function test_S_460_11_a_page_or_a_reply_that_no_longer_exists_is_no_error(): void
    {
        $this->slowGateway();
        $this->slowReply();
        $job = Queue::pushed(DecidePageBlock::class)->sole();
        PageSetting::query()->delete();
        \Illuminate\Support\Facades\Cache::flush();
        PageSettings::forget('Page Uno');
        $this->travel(60)->seconds();
        app()->call([$job, 'handle']);
        ChatbotReply::query()->delete();
        app()->call([$job, 'handle']);

        $this->assertSame(0, PageSetting::count());
    }

    public function test_S_460_13_the_proof_lookup_is_one_query_bound_to_the_page_and_the_time_on_an_index(): void
    {
        $q = GatewayFailover::deliveredSince(1001, 'forbeast', now());
        $plan = collect(DB::select('explain query plan ' . $q->toSql(), $q->getBindings()))->pluck('detail')->implode(' | ');
        $this->assertStringContainsString('SEARCH chatbot_replies USING INDEX', $plan);
        $this->assertStringNotContainsString('SCAN', $plan);
        // MySQL is told the page's time index by name.
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasIndex('chatbot_replies', GatewayFailover::PAGE_TIME_INDEX));
        $mysql = (new \Illuminate\Database\Query\Grammars\MySqlGrammar(DB::connection()))->compileSelect($q);
        $this->assertStringContainsString('use index (' . GatewayFailover::PAGE_TIME_INDEX . ')', $mysql);
        $this->assertStringContainsString('`page_id` = ?', $mysql);
        $this->assertStringContainsString('`sent_at` between ? and ?', $mysql);

        // The sends and the refusals never run it: only the decision does, once.
        $this->slowGateway();
        $seen = 0;
        DB::listen(function ($e) use (&$seen) {
            if (str_contains($e->sql, 'chatbot_replies') && preg_match('/^select.*confirmed_status/s', $e->sql)) $seen++;
        });
        for ($i = 0; $i < 5; $i++) $this->slowReply();
        $this->assertSame(0, $seen);
        $this->deliveredRow();
        $this->assertSame(1, $this->decide());
        $this->assertSame(2, $seen, 'once for the first refused reply, once for the last one');
    }

    public function test_S_460_14_a_saved_page_block_rule_for_a_no_answer_class_still_blocks_at_once_without_a_botcake_try(): void
    {
        $this->slowGateway();
        app(PageSettings::class)->set(GatewayFailover::SITE_PAGE, 'chatbot', GatewayFailover::PREFIX . 'rule.timeout',
            json_encode(['meaning' => 'Timeout', 'class' => 'page_block', 'botcake' => false, 'counts' => false]), false, null, true);

        $this->reply();

        $this->assertSame([], $this->botcakeSends());
        $this->assertHeldAsToday();
        Queue::assertNotPushed(DecidePageBlock::class);
    }

    // ---- Amendment 460-1 ----

    public function test_S_460_a1_meta_refusing_the_same_reply_on_the_gateway_too_is_a_block_even_when_another_send_was_delivered(): void
    {
        $this->slowGateway();
        $ref = $this->slowReply();
        $this->travel(5)->seconds();
        $this->deliveredRow();
        $this->travel(5)->seconds();
        $this->sendStatus($ref, 'failed', 2022, 1404078);
        $this->assertCount(1, $this->botcakeSends(), 'its own Botcake try is already used: only the decision can hold the page');
        $this->assertNotHeld('not before the decision');

        $this->assertSame(1, $this->decide(50));

        $this->assertHeldAsToday();
    }

    public function test_S_460_a1_the_same_for_the_later_reply_of_the_window(): void
    {
        $this->slowGateway();
        $first = $this->slowReply();
        $this->travel(10)->seconds();
        $later = $this->slowReply();
        $this->travel(5)->seconds();
        $this->sendStatus($first, 'sent');
        $this->deliveredRow();
        $this->sendStatus($later, 'failed', 10, 1893063);

        $this->assertSame(1, $this->decide(45));

        $this->assertHeldAsToday();
        Queue::assertPushed(DecidePageBlock::class, 1);
    }

    public function test_S_460_a1_a_customer_side_refusal_of_the_reply_is_not_a_block_when_the_page_delivers(): void
    {
        $this->slowGateway();
        $ref = $this->slowReply();
        $this->sendStatus($ref, 'failed', 551, 1545041);
        $this->deliveredRow();

        $this->assertSame(1, $this->decide());

        $this->assertNotHeld();
    }

    /** The next proof lookup fails once, after $before ran. */
    private function failNextLookup(?\Closure $before = null): void
    {
        $armed = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$armed, $before) {
            if (!$armed || !preg_match('/^select.*chatbot_replies.*confirmed_status/s', $sql)) return;
            $armed = false;
            if ($before !== null) $before();
            throw new \RuntimeException('database gone');
        });
    }

    public function test_S_460_a2_a_decision_tried_again_after_an_error_still_follows_the_later_refusal_with_its_date(): void
    {
        $this->slowGateway();
        $this->slowReply();
        $this->travel(5)->seconds();
        $this->deliveredRow(); // clears the first reply only
        $this->travel(10)->seconds();
        $this->botcake = [['success' => false, 'message' => "(#2022) You're temporarily restricted from messaging users until December 11 at 3:10 AM."], 200];
        $this->slowReply();
        $this->travel(45)->seconds();
        $job = Queue::pushed(DecidePageBlock::class)->sole();
        $this->failNextLookup();
        try {
            app()->call([$job, 'handle']);
            $this->fail('the first try fails');
        } catch (\RuntimeException $e) {
            $this->assertSame('database gone', $e->getMessage());
        }
        $this->assertNotHeld('nothing decided yet');

        $this->travel(5)->seconds();
        app()->call([$job, 'handle']);
        $this->assertNotHeld('the first reply');
        Queue::assertPushed(DecidePageBlock::class, 2);
        $this->travel(60)->seconds();
        app()->call([Queue::pushed(DecidePageBlock::class)->last(), 'handle']);

        $this->assertSame('2026-12-11 03:10', $this->until());
        $this->assertCount(1, $this->alerts('page_block'));
    }

    /** $lookup: the lookup of the running decision after which the new window starts; the second is the one of a later refusal it knows of. */
    #[\PHPUnit\Framework\Attributes\TestWith([1])]
    #[\PHPUnit\Framework\Attributes\TestWith([2])]
    public function test_S_460_a2_a_refusal_that_comes_while_a_decision_runs_keeps_its_note(int $lookup): void
    {
        $this->slowGateway();
        $this->slowReply();
        $this->travel(5)->seconds();
        $this->deliveredRow();
        $this->travel(5)->seconds();
        if ($lookup === 2) $this->slowReply();
        $this->travel(50)->seconds();
        // Right after that lookup a new window starts: a refusal, a delivery, then a refusal with a date.
        $n = 0;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $q) use (&$n, $lookup) {
            if (!preg_match('/^select.*chatbot_replies.*confirmed_status/s', $q->sql) || ++$n !== $lookup) return;
            $this->slowReply();
            $this->travel(5)->seconds();
            $this->deliveredRow();
            $this->travel(5)->seconds();
            $this->botcake = [['success' => false, 'message' => "(#2022) You're temporarily restricted from messaging users until December 11 at 3:10 AM."], 200];
            $this->slowReply();
        });
        app()->call([Queue::pushed(DecidePageBlock::class)->sole(), 'handle']);
        $this->assertNotHeld();
        Queue::assertPushed(DecidePageBlock::class, 2);

        $this->travel(50)->seconds();
        app()->call([Queue::pushed(DecidePageBlock::class)->last(), 'handle']);
        $this->assertNotHeld('the delivery came after the first refusal of the new window');
        Queue::assertPushed(DecidePageBlock::class, 3);
        $this->travel(60)->seconds();
        app()->call([Queue::pushed(DecidePageBlock::class)->last(), 'handle']);

        $this->assertSame('2026-12-11 03:10', $this->until(), 'the note of the new window was not lost to the old decision');
        $this->assertCount(1, $this->alerts('page_block'));
    }

    public function test_S_460_a3_a_decision_that_cannot_be_queued_records_the_block_at_once_and_lets_go_of_the_window(): void
    {
        \Illuminate\Support\Facades\Exceptions::fake();
        config(['queue.chatbot_connection' => 'not-there']);
        $this->gateway = self::READ_TIMEOUT;
        $this->botcake = [['success' => false, 'message' => self::BLOCK], 200];

        $this->slowReply();

        $this->assertHeldAsToday();
        $this->assertSame([['forbeast', 'failed'], ['botcake', 'failed']], ChatbotReply::orderBy('id')->get()->map(fn ($r) => [$r->via, $r->status])->all(), 'both rows recorded');
        \Illuminate\Support\Facades\Exceptions::assertReported(fn (\InvalidArgumentException $e) => str_contains($e->getMessage(), 'not-there'));

        // The claim is free again: the next refusal in the same minute queues its decision.
        PageSetting::whereIn('key', [PageRestriction::UNTIL_KEY, PageRestriction::BY_KEY])->delete();
        PageSettings::forget('Page Uno');
        config(['queue.chatbot_connection' => 'sync']);
        $this->slowGateway();
        $this->slowReply();
        Queue::assertPushed(DecidePageBlock::class, 1);
    }

    public function test_S_460_a4_two_pages_with_one_name_have_their_own_decisions(): void
    {
        $this->slowGateway();
        // The same page name with a second page id (another company's page).
        $row = PageSetting::where('page_name', 'Page Uno')->where('provider', 'botcake')->where('key', 'page_id')->where('active', true)->firstOrFail()->replicate();
        $row->value = '1002';
        $row->save();
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertSame(['Page Uno', 'Page Uno'], [BotcakeChat::pageMap()['1001'] ?? null, BotcakeChat::pageMap()['1002'] ?? null]);

        $a = $this->slowReply();
        $b = $this->slowReply('Page Uno', 1002);

        $ids = ChatbotReply::whereIn('client_ref', [$a, $b])->orderBy('id')->pluck('id')->all();
        $this->assertSame($ids, Queue::pushed(DecidePageBlock::class)->pluck('replyId')->all());
        $this->deliveredRow(); // the first page delivers, the second does not
        $this->travel(60)->seconds();
        $jobs = Queue::pushed(DecidePageBlock::class)->values();
        app()->call([$jobs[0], 'handle']);
        $this->assertNotHeld('the first page');
        Queue::assertPushed(DecidePageBlock::class, 2);
        app()->call([$jobs[1], 'handle']);
        $this->assertCount(1, $this->alerts('page_block'));
    }

    public function test_S_460_a5_a_late_decision_counts_a_delivery_made_minutes_after_the_failure(): void
    {
        $this->slowGateway();
        $this->slowReply();
        $this->travel(5)->minutes();
        $this->deliveredRow();

        $this->assertSame(1, $this->decide(600));

        $this->assertNotHeld('the page delivers');
    }

    public function test_S_460_a5_a_delivery_of_a_send_more_than_an_hour_after_the_failure_is_not_read(): void
    {
        $this->slowGateway();
        $this->slowReply();
        $this->travel(3601)->seconds();
        $this->deliveredRow();

        $this->assertSame(1, $this->decide(60));

        $this->assertHeldAsToday();
    }

    public function test_S_460_a5_the_window_ends_after_60_seconds_also_when_its_decision_has_not_run(): void
    {
        $this->slowGateway();
        $this->slowReply();
        $this->travel(59)->seconds();
        $this->slowReply();
        Queue::assertPushed(DecidePageBlock::class, 1);
        $this->travel(2)->seconds();
        $this->slowReply();

        Queue::assertPushed(DecidePageBlock::class, 2);
    }

    public function test_S_460_a5_a_decision_ends_its_window(): void
    {
        $this->slowGateway();
        $this->slowReply();
        $this->deliveredRow();
        $this->assertSame(1, $this->decide(10));
        $this->slowReply();

        Queue::assertPushed(DecidePageBlock::class, 2);
    }

    public function test_S_460_a5_each_gateway_of_a_page_has_its_own_decision(): void
    {
        $this->slowGateway();
        $this->slowReply();
        $other = $this->accepted();
        ChatbotReply::where('client_ref', $other)->update(['via' => 'incepxionbot', 'status' => 'failed', 'http' => null, 'error' => 'Gateway did not answer (HTTP 0)']);
        app(GatewayFailover::class)->attempt(ChatbotReply::where('client_ref', $other)->firstOrFail(), 1, GatewayFailover::failureOf(null, null, self::READ_TIMEOUT, 0, null, null, false));

        $jobs = Queue::pushed(DecidePageBlock::class)->values();
        $this->assertCount(2, $jobs);
        $this->deliveredRow(); // on the first gateway only
        $this->travel(60)->seconds();
        app()->call([$jobs[0], 'handle']);
        $this->assertNotHeld('the first gateway delivers');
        app()->call([$jobs[1], 'handle']);
        $this->assertHeldAsToday();
    }
}
