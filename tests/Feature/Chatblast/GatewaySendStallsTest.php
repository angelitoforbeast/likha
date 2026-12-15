<?php

namespace Tests\Feature\Chatblast;

use App\Models\ChatbotReply;
use App\Models\PageSetting;
use App\Services\Chatbot\BotcakeReplyPool;
use App\Services\Chatbot\BotcakeSendPool;
use App\Services\Chatbot\BotcakeSendQueue;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\Chatbot\GatewayProvider;
use App\Services\PageSettings;
use Carbon\Carbon;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;

/**
 * Spec 383: one send pool process sends the bot's replies of two companies, and a busy tick (claim, lanes, answers) left the
 * in-flight gateway handshakes undriven until they timed out with 0 bytes sent. The pool now drives the transfers between
 * claimed rows, issued tickets and handled answers (never handling an answer there), caps the rows claimed and the answers
 * handled per tick, logs a slow tick, and logs where a no-answer call stopped. The fake handler (as GatewayRepliesPoolTest:
 * promises we answer, no real HTTP) also records every light drive; the pool's clock is the frozen test clock.
 */
class GatewaySendStallsTest extends ChatblastTestCase
{
    private const GW = 'https://gw.example.test';

    /** @var object the fake handler: __invoke (a promise per call, kept in $calls) and drive() (times in $drives) */
    private object $handler;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_25_100000_create_chatbot_waits_table.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php',
            'database/migrations/2026_10_28_100000_create_chatbot_ai_requests_table.php',
            'database/migrations/2026_10_29_100000_create_botcake_send_requests_table.php',
            'database/migrations/2026_10_30_098000_add_raw_to_chatbot_replies.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
            'database/migrations/2026_11_09_100000_add_via_to_chatbot_replies.php',
            'database/migrations/2026_11_11_100000_add_real_send_to_chatbot_replies.php',
            'database/migrations/2026_11_13_100000_widen_via_on_chatbot_replies.php',
            'database/migrations/2026_11_17_100000_add_route_to_chatbot_replies.php',
        ]]);
        config(['services.chatbot.replies_enabled' => true, 'services.botcake.async_sends' => true,
            'services.gateway.url' => self::GW, 'services.gateway.key' => 'gw_test_key_7y6t5r4e', 'services.gateway.timeout' => 10,
            'services.gateway.failover.enabled' => false,
            // Room for a backlog of 100 on one page: the caps under test are the per-tick ones.
            'services.gateway.pool_in_flight' => 1000, 'services.gateway.pool_per_page' => 1000]);
        $this->travelTo(Carbon::parse('2026-12-15 10:14:00'));
        Http::fake([self::GW . '/*' => Http::response(['status' => 'queued'], 202)]);
        Queue::fake(); // the resume and the gateway watcher: not under test
        foreach (['Page Uno' => '1001', 'Page Dos' => '1002', 'Page Tres' => '1003'] as $name => $id) $this->gatewayPage($name, $id);
        $this->handler = new class {
            /** @var array<int, array{req: RequestInterface, p: Promise, at: float}> */
            public array $calls = [];
            /** @var array<int, float> */
            public array $drives = [];
            public ?\Closure $onDrive = null;

            public function __invoke(RequestInterface $req, array $options): Promise
            {
                $p = new Promise();
                $this->calls[] = ['req' => $req, 'p' => $p, 'at' => microtime(true)];

                return $p;
            }

            public function drive(): void
            {
                $this->drives[] = microtime(true);
                if ($this->onDrive) ($this->onDrive)();
            }
        };
    }

    private function gatewayPage(string $name, string $id): void
    {
        $this->page($name, $id);
        app(PageSettings::class)->set($name, 'forbeast', 'token', 'fbp_test_token_' . $id, true, null, true);
        app(PageSettings::class)->set($name, 'forbeast', 'token_status', 'ok · Forbeast connected', false, null, true);
        app(PageSettings::class)->set($name, 'chatbot', 'provider', 'gateway');
        PageSetting::where('provider', 'chatbot')->where('key', 'provider')->update(['created_at' => now()->subHours(3)]);
        $this->assertSame('gateway', ChatbotProvider::name($name));
    }

    /** @param class-string<BotcakeSendPool> $class */
    private function pool(string $class = BotcakeReplyPool::class): BotcakeSendPool
    {
        $pool = new $class($this->handler, $this->clock);
        $this->assertTrue($pool->start());

        return $pool;
    }

    /** A pending bot reply ticket, as submitChatbot writes it (no chat: UPDATE). @return string its request_id */
    private function ticket(int $n, string $page = 'Page Uno', string $pageId = '1001'): string
    {
        $id = (string) Str::uuid();
        $psid = (string) (6012345678900000 + $n);
        DB::table(BotcakeSendQueue::TABLE)->insert([
            'request_id' => $id, 'kind' => 'chatbot', 'priority' => 0, 'customer' => BotcakeSendQueue::chatbotCustomer($pageId, $psid),
            'page_id' => (int) $pageId, 'page_name' => $page, 'psid' => $psid, 'chat_id' => null, 'flow_id' => null, 'node_id' => 'n2', 'run_id' => 'r' . $n,
            'payload' => json_encode(['messages' => [['type' => 'text', 'text' => 'Reply ' . $n, 'ai' => false]]]), 'context' => json_encode([]),
            'status' => 'pending', 'deadline_at' => now()->addSeconds(BotcakeSendQueue::CHATBOT_SECONDS), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** $count pending bot replies spread over the three pages, inserted in batches (a large backlog). */
    private function backlog(int $count, int $from = 1000): void
    {
        $pages = [['Page Uno', '1001'], ['Page Dos', '1002'], ['Page Tres', '1003']];
        $rows = [];
        for ($n = $from; $n < $from + $count; $n++) {
            [$page, $pageId] = $pages[$n % 3];
            $psid = (string) (6012345678900000 + $n);
            $rows[] = ['request_id' => (string) Str::uuid(), 'kind' => 'chatbot', 'priority' => 0, 'customer' => BotcakeSendQueue::chatbotCustomer($pageId, $psid),
                'page_id' => (int) $pageId, 'page_name' => $page, 'psid' => $psid, 'chat_id' => null, 'flow_id' => null, 'node_id' => 'n2', 'run_id' => 'r' . $n,
                'payload' => json_encode(['messages' => [['type' => 'text', 'text' => 'Reply ' . $n, 'ai' => false]]]), 'context' => '[]',
                'status' => 'pending', 'deadline_at' => now()->addSeconds(BotcakeSendQueue::CHATBOT_SECONDS), 'created_at' => now(), 'updated_at' => now()];
            if (count($rows) === 200) {
                DB::table(BotcakeSendQueue::TABLE)->insert($rows);
                $rows = [];
            }
        }
        if ($rows) DB::table(BotcakeSendQueue::TABLE)->insert($rows);
    }

    /**
     * The reply pool, with the start of every pump counted as a drive too: on curl, pump() runs CurlMultiHandler::tick(),
     * which drives every transfer (the fake handler has no tick of its own).
     */
    private function pumpedPool(): BotcakeSendPool
    {
        $handler = $this->handler;
        $pool = new class($handler, $this->clock) extends BotcakeReplyPool {
            public ?\Closure $onPump = null;

            protected function pump(): void
            {
                if ($this->onPump) ($this->onPump)();
                parent::pump();
            }
        };
        $pool->onPump = fn () => $handler->drive();
        $this->assertTrue($pool->start());

        return $pool;
    }

    /**
     * The in-flight call as curl sees it (A.1): a gap of more than 250 ms between drives times its handshake out; driven for
     * 300 ms in all, the gateway's 202 is in. Installed as the fake handler's onDrive.
     */
    private function transfer(array $call, ?float $start = null): void
    {
        $call['at'] = $start ?? $call['at'];
        $last = $call['at'];
        $this->handler->onDrive = function () use ($call, &$last) {
            $now = microtime(true);
            if ($call['p']->getState() !== 'pending') return;
            if ($now - $last > 0.25) {
                $call['p']->reject(new ConnectException('cURL error 28: SSL connection timeout', $call['req'], null,
                    ['errno' => 28, 'error' => 'SSL connection timeout', 'connect_time' => 0.01, 'total_time' => $now - $call['at']]));
            } elseif ($now - $call['at'] >= 0.3) {
                $call['p']->resolve(new Response(202, ['Content-Type' => 'application/json'], json_encode(['id' => 'snd_1', 'status' => 'queued'])));
            }
            $last = $now;
        };
    }

    /** @return array{0: float, 1: int} the longest gap (ms) between consecutive drive times from $t0, and the drives */
    private static function longestGap(array $drives, float $t0, float $end): array
    {
        $points = array_merge([$t0], array_values(array_filter($drives, fn ($t) => $t >= $t0 && $t <= $end)), [$end]);
        $max = 0.0;
        for ($i = 1; $i < count($points); $i++) $max = max($max, ($points[$i] - $points[$i - 1]) * 1000);

        return [$max, count($points) - 2];
    }

    private static function ref(array $call): string
    {
        return (string) json_decode((string) $call['req']->getBody(), true)['client_ref'];
    }

    private static function psid(array $call): string
    {
        return (string) json_decode((string) $call['req']->getBody(), true)['psid'];
    }

    /**
     * Every query on the send table in order: "claim" (the claim's UPDATE to sending, slowed by $claimMs when given),
     * "candidates" (the claim's read), "called" (a lane's mark before a call), "done" (an answer's finish).
     * @return \ArrayObject<int, array{0: string, 1: float}>
     */
    private function watchQueries(int $claimMs = 0): \ArrayObject
    {
        $log = new \ArrayObject();
        DB::listen(function ($q) use ($log, $claimMs) {
            $sql = strtolower($q->sql);
            if (!str_contains($sql, BotcakeSendQueue::TABLE)) return;
            $kind = match (true) {
                str_starts_with($sql, 'update') && str_contains($sql, '"claimed_by" = ?, "claimed_at"') => 'claim',
                str_starts_with($sql, 'select') && str_contains($sql, 'not exists') => 'candidates',
                str_starts_with($sql, 'update') && str_contains($sql, 'set "called_at"') => 'called',
                str_starts_with($sql, 'update') && str_contains($sql, '"done_at"') => 'done',
                default => null,
            };
            if ($kind === null) return;
            if ($kind === 'claim' && $claimMs > 0) usleep($claimMs * 1000); // a slow database: the claim's per-row work
            $log[] = [$kind, microtime(true)];
        });

        return $log;
    }

    private function ticketStatus(string $requestId): string
    {
        return (string) DB::table(BotcakeSendQueue::TABLE)->where('request_id', $requestId)->value('status');
    }

    // ---- S-383.A Transfers keep moving ----

    public function test_S_383_A_1_an_in_flight_gateway_request_is_driven_every_few_ms_through_a_slow_100_row_claim_and_completes_within_its_timeout(): void
    {
        $pool = $this->pool();
        $first = $this->ticket(0);
        $pool->tick();
        $this->assertCount(1, $this->handler->calls, 'the first reply is in flight');
        $inFlight = $this->handler->calls[0];

        // The in-flight call, as curl sees it: it moves on only when driven. A gap of 250 ms without a drive times its
        // handshake out (as Cloudflare's TLS did at 5 s); driven for 300 ms in all, the gateway's 202 is in.
        $handler = $this->handler;
        $last = $inFlight['at'];
        $handler->onDrive = function () use ($inFlight, &$last) {
            $now = microtime(true);
            if ($inFlight['p']->getState() !== 'pending') return;
            if ($now - $last > 0.25) {
                $inFlight['p']->reject(new ConnectException('cURL error 28: SSL connection timeout', $inFlight['req'], null,
                    ['errno' => 28, 'error' => 'SSL connection timeout', 'connect_time' => 0.01, 'total_time' => $now - $inFlight['at']]));
            } elseif ($now - $inFlight['at'] >= 0.3) {
                $inFlight['p']->resolve(new Response(202, ['Content-Type' => 'application/json'], json_encode(['id' => 'snd_1', 'status' => 'queued'])));
            }
            $last = $now;
        };

        // 100 more replies, each row of the claim slowed by 10 ms (the claim of a busy tick is over a second); the tick
        // claims all 100 here to show the driving apart from the per-tick cap.
        config(['services.botcake.claim_per_tick' => 100]);
        foreach (range(1, 100) as $n) $this->ticket($n, 'Page Dos', '1002');
        $queries = $this->watchQueries(10);
        $handler->drives = [];
        $t0 = microtime(true);
        $claimed = $pool->tick();
        $this->assertSame(100, $claimed);

        $claims = array_values(array_filter((array) $queries, fn ($q) => $q[0] === 'claim'));
        $this->assertCount(100, $claims);
        $claimStart = $claims[0][1];
        $claimEnd = $claims[99][1];
        $this->assertGreaterThan(1.0, $claimEnd - $claimStart, 'the claim alone took over a second');
        // The gaps between drives while the tick worked (from the claim's start to its end), at most ~50 ms.
        $drives = array_values(array_filter($handler->drives, fn ($t) => $t >= $t0));
        $this->assertNotEmpty($drives);
        $points = array_merge([$t0], array_values(array_filter($drives, fn ($t) => $t <= $claimEnd)), [$claimEnd]);
        $gaps = [];
        for ($i = 1; $i < count($points); $i++) $gaps[] = ($points[$i] - $points[$i - 1]) * 1000;
        $this->assertLessThanOrEqual(50, max($gaps), 'the longest gap between drives was ' . round(max($gaps)) . ' ms');

        // The handshake never timed out: the 202 came in while the claim was still running, and it was handled after it.
        $this->assertSame('fulfilled', $inFlight['p']->getState());
        $this->assertSame('done', $this->ticketStatus($first));
        $reply = ChatbotReply::where('client_ref', self::ref($inFlight))->sole();
        $this->assertSame(['sent', 202], [$reply->status, $reply->http]);
    }

    public function test_S_383_A_1_the_light_driver_moves_a_real_curl_transfer_on_and_resolves_nothing(): void
    {
        // A local server that takes the connection and never answers: curl's 200 ms timeout fires only when curl is driven.
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertNotFalse($server, $error);
        $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
        $handler = new \GuzzleHttp\Handler\CurlMultiHandler(['select_timeout' => 0.01]);
        $drive = new \ReflectionMethod(\App\Services\Chatbot\TicketPool::class, 'driveCurl');
        $drive->invoke(null, $handler); // no transfer yet: nothing to drive, and no multi handle is made
        $client = new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create($handler), 'http_errors' => false]);
        $context = null;
        $p = $client->requestAsync('GET', 'http://127.0.0.1:' . $port . '/', ['timeout' => 0.2, 'connect_timeout' => 0.2])
            ->then(fn () => 'answered', function ($e) use (&$context) {
                $context = $e->getHandlerContext();

                return 'failed';
            });
        $handler->tick(); // the pump of the tick that issued it: the connect starts

        $t0 = microtime(true);
        while (microtime(true) - $t0 < 0.6) {
            $drive->invoke(null, $handler); // the light driver, as between claimed rows
            usleep(5000);
        }
        $this->assertSame('pending', $p->getState(), 'the light driver resolved nothing');
        $handler->tick();
        \GuzzleHttp\Promise\Utils::queue()->run();

        $this->assertSame('fulfilled', $p->getState(), 'one tick after the busy loop: settled (its failure handled)');
        $this->assertSame('failed', $p->wait());
        // The timeout fired at ~200 ms, while the loop was busy: curl was driven. Undriven, it would read ~600 ms.
        $this->assertLessThan(0.45, (float) $context['total_time'], 'curl timed out at ' . $context['total_time'] . ' s');
        fclose($server);
    }

    public function test_S_383_A_2_the_light_driver_never_runs_a_claim_a_lane_or_an_answer_handler_inside_the_claim(): void
    {
        $pool = $this->pool();
        $early = [$this->ticket(0), $this->ticket(1, 'Page Tres', '1003')];
        $pool->tick();
        $this->assertCount(2, $this->handler->calls);
        foreach (range(2, 21) as $n) $this->ticket($n, 'Page Dos', '1002');
        // Both answers are in at the first drive of the claim, the second one through Guzzle's own task queue run (as a sync
        // call anywhere in the process would do): neither may be handled before the claim and the lanes are over.
        $calls = $this->handler->calls;
        $this->handler->onDrive = function () use ($calls) {
            if ($calls[0]['p']->getState() === 'pending') $calls[0]['p']->resolve(new Response(202, [], '{"status":"queued"}'));
            if ($calls[1]['p']->getState() === 'pending') {
                $calls[1]['p']->resolve(new Response(202, [], '{"status":"queued"}'));
                \GuzzleHttp\Promise\Utils::queue()->run();
            }
        };
        $queries = $this->watchQueries(5);
        $pool->tick();

        $kinds = array_map(fn ($q) => $q[0], (array) $queries);
        $this->assertSame(1, count(array_keys($kinds, 'candidates')), 'one claim, never a claim inside it');
        $lastClaim = max(array_keys($kinds, 'claim'));
        $firstCalled = min(array_keys($kinds, 'called'));
        $dones = array_keys($kinds, 'done');
        $this->assertCount(2, $dones, 'both answers handled in this tick');
        $this->assertGreaterThan($lastClaim, $firstCalled, 'no lane ran inside the claim');
        foreach ($dones as $i) {
            $this->assertGreaterThan($lastClaim, $i, 'no answer handled inside the claim');
            $this->assertGreaterThan(max(array_keys($kinds, 'called')), $i, 'no answer handled inside the lanes (they come in the pump)');
        }
        $this->assertSame(['done', 'done'], [$this->ticketStatus($early[0]), $this->ticketStatus($early[1])]);
        $this->assertGreaterThan(0, count($this->handler->drives));
    }

    public function test_S_383_A_3_every_answer_is_handled_once_in_arrival_order_and_each_page_keeps_its_lane_order(): void
    {
        $pool = $this->pool();
        $n = 0;
        foreach (['Page Uno' => '1001', 'Page Dos' => '1002', 'Page Tres' => '1003'] as $page => $id) {
            foreach (range(1, 10) as $_) $this->ticket(++$n, $page, $id);
        }
        $pool->tick();
        $pool->tick(); // 30 tickets, 20 per tick
        $this->assertCount(30, $calls = $this->handler->calls);
        // Per page, the calls went out in ticket order (each page's lane order, as before).
        foreach (['1001', '1002', '1003'] as $pageId) {
            $psids = array_map(fn ($c) => self::psid($c), array_values(array_filter($calls, fn ($c) => str_contains((string) $c['req']->getUri(), '/pages/' . $pageId . '/'))));
            $sorted = $psids;
            sort($sorted);
            $this->assertSame($sorted, $psids);
        }

        // The gateway answers them interleaved across pages, page order kept within a page.
        $order = [];
        for ($i = 0; $i < 10; $i++) foreach ([0, 10, 20] as $base) $order[] = $calls[$base + $i];
        $queries = $this->watchQueries();
        foreach ($order as $c) $c['p']->resolve(new Response(202, ['Content-Type' => 'application/json'], '{"status":"queued"}'));

        $pool->tick(false);
        $this->assertSame(20, ChatbotReply::count(), 'one pump handles answers_per_pump (20) answers');
        $pool->tick(false);
        $pool->tick(false);

        $this->assertSame(30, ChatbotReply::count());
        $this->assertSame(30, count(array_filter((array) $queries, fn ($q) => $q[0] === 'done')), 'each answer finished its ticket once');
        $this->assertSame(array_map(fn ($c) => self::ref($c), $order), ChatbotReply::orderBy('id')->pluck('client_ref')->all(), 'handled in the order they arrived');
        $this->assertSame(30, DB::table(BotcakeSendQueue::TABLE)->where('status', 'done')->where('attempts', 1)->count());
        $this->assertSame(0, $pool->inflight());
    }

    public static function backlogs(): array
    {
        return ['100 rows' => [100], '1,000 rows' => [1000], '5,000 rows' => [5000]];
    }

    /**
     * Amendment 383-1 #1: the gap does not grow with the backlog. The A.1 setup (one call in flight, every claimed row 10 ms
     * slower) with 100, 1,000 and 5,000 rows to claim and room for all of them in flight: the pool ticks as its loop does
     * (pumps counted as drives) until the in-flight answer is handled and for at least 1 s.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('backlogs')]
    public function test_S_383_A_4_the_drive_gap_stays_under_50_ms_however_large_the_backlog(int $rows): void
    {
        config(['services.gateway.pool_in_flight' => 10000, 'services.gateway.pool_per_page' => 10000]);
        $pool = $this->pumpedPool();
        $first = $this->ticket(0);
        $pool->tick();
        $this->assertCount(1, $this->handler->calls);
        $inFlight = $this->handler->calls[0];
        // The backlog lands while the call is in flight (the insert itself is not the pool's time: the call starts after it).
        $this->backlog($rows);
        $this->transfer($inFlight, microtime(true));
        $this->watchQueries(10);

        $this->handler->drives = [];
        $t0 = microtime(true);
        $ticks = 0;
        $claimed = 0;
        while (($this->ticketStatus($first) === 'sending' || microtime(true) - $t0 < 1.0) && $ticks < 200) {
            $claimed += $pool->tick();
            $ticks++;
            usleep(BotcakeSendPool::pause(true)); // the loop's pause between ticks (5 ms busy)
        }
        $end = microtime(true);

        [$gap, $drives] = self::longestGap($this->handler->drives, $t0, $end);
        if (getenv('SPEC383_PRINT')) fwrite(STDERR, sprintf("A4 %d rows: %d ticks, %d claimed, %d drives, max gap %.1f ms, %.2f s\n", $rows, $ticks, $claimed, $drives, $gap, $end - $t0));
        $this->assertLessThanOrEqual(50, $gap, $rows . ' rows: the longest gap between drives was ' . round($gap) . ' ms');
        $this->assertSame('fulfilled', $inFlight['p']->getState(), 'the handshake never timed out');
        $this->assertSame('done', $this->ticketStatus($first));
        $this->assertSame('sent', ChatbotReply::where('client_ref', self::ref($inFlight))->value('status'));
        $this->assertLessThanOrEqual($ticks * BotcakeSendPool::claimPerTick(), $claimed);
        $this->assertGreaterThan(0, $claimed);
    }

    /**
     * Amendment 383-1 #2: answers are bounded per pump too. 500 answers arrive at once, each answer's finish 10 ms slower:
     * the A.4 gap rule holds for a call still in flight, and each answer is handled exactly once.
     */
    public function test_S_383_A_5_500_answers_at_once_keep_the_drive_gap_and_are_each_handled_once(): void
    {
        config(['services.gateway.pool_in_flight' => 10000, 'services.gateway.pool_per_page' => 10000]);
        $pool = $this->pumpedPool();
        $this->backlog(500);
        for ($i = 0; $i < 30 && count($this->handler->calls) < 500; $i++) $pool->tick();
        $this->assertCount(500, $answered = $this->handler->calls);
        $last = $this->ticket(0);
        $pool->tick();
        $this->assertCount(501, $this->handler->calls);
        $inFlight = $this->handler->calls[500];
        $this->transfer($inFlight);

        // The 500 answers are in at once (one curl tick would resolve them all), each finish slowed by 10 ms.
        $queries = $this->watchQueries();
        DB::listen(function ($q) {
            $sql = strtolower($q->sql);
            if (str_starts_with($sql, 'update') && str_contains($sql, BotcakeSendQueue::TABLE) && str_contains($sql, '"done_at"')) usleep(10_000);
        });
        foreach ($answered as $c) $c['p']->resolve(new Response(202, ['Content-Type' => 'application/json'], '{"status":"queued"}'));

        $this->handler->drives = [];
        $t0 = microtime(true);
        $ticks = 0;
        while ((ChatbotReply::count() < 501 || $this->ticketStatus($last) === 'sending') && $ticks < 200) {
            $pool->tick(false);
            $ticks++;
            usleep(BotcakeSendPool::pause(true));
        }
        $end = microtime(true);

        [$gap, $drives] = self::longestGap($this->handler->drives, $t0, $end);
        if (getenv('SPEC383_PRINT')) fwrite(STDERR, sprintf("A5 500 answers: %d ticks, %d drives, max gap %.1f ms, %.2f s\n", $ticks, $drives, $gap, $end - $t0));
        $this->assertLessThanOrEqual(50, $gap, 'the longest gap between drives was ' . round($gap) . ' ms');
        $this->assertGreaterThanOrEqual(25, $ticks, '500 answers at 20 per pump');
        $this->assertSame('fulfilled', $inFlight['p']->getState(), 'the in-flight handshake never timed out');
        $this->assertSame(501, ChatbotReply::count());
        $this->assertSame(501, ChatbotReply::distinct()->count('client_ref'), 'one reply row per ticket');
        $this->assertSame(501, count(array_filter((array) $queries, fn ($q) => $q[0] === 'done')), 'each answer finished its ticket once');
        $this->assertSame(501, DB::table(BotcakeSendQueue::TABLE)->where('status', 'done')->count());
        $this->assertSame(0, $pool->inflight());
    }

    // ---- S-383.B Bounded ticks ----

    public static function pools(): array
    {
        return ['botcake:reply-pool' => [BotcakeReplyPool::class], 'botcake:send-pool' => [BotcakeSendPool::class]];
    }

    /** @dataProvider pools */
    #[\PHPUnit\Framework\Attributes\DataProvider('pools')]
    public function test_S_383_B_1_one_tick_claims_at_most_claim_per_tick_and_a_backlog_of_100_is_claimed_over_the_next_ticks_once_each(string $class): void
    {
        config(['services.botcake.claim_per_tick' => 20]);
        $pool = $this->pool($class);
        foreach (range(1, 100) as $n) $this->ticket($n, $n % 2 ? 'Page Uno' : 'Page Dos', $n % 2 ? '1001' : '1002');

        $perTick = [];
        for ($i = 0; $i < 6; $i++) $perTick[] = $pool->tick();

        $this->assertSame([20, 20, 20, 20, 20, 0], $perTick);
        $this->assertSame(0, DB::table(BotcakeSendQueue::TABLE)->where('status', 'pending')->count(), 'no row left behind');
        $this->assertSame(100, DB::table(BotcakeSendQueue::TABLE)->where('status', 'sending')->where('attempts', 1)->count(), 'each claimed once');
        $this->assertCount(100, $this->handler->calls);
        $this->assertCount(100, array_unique(array_map(fn ($c) => self::psid($c), $this->handler->calls)), 'one call per ticket');
    }

    public function test_S_383_B_2_without_the_setting_the_cap_is_20(): void
    {
        $this->assertSame(20, config('services.botcake.claim_per_tick'), 'config/services.php default (no BOTCAKE_CLAIM_PER_TICK)');
        $this->assertSame(20, config('services.botcake.answers_per_pump'), 'config/services.php default (no BOTCAKE_ANSWERS_PER_PUMP)');
        config()->offsetUnset('services.botcake.claim_per_tick');
        config()->offsetUnset('services.botcake.answers_per_pump');
        $this->assertSame(20, BotcakeSendPool::claimPerTick());
        $this->assertSame(20, BotcakeSendPool::answersPerPump());

        $pool = $this->pool();
        foreach (range(1, 30) as $n) $this->ticket($n);
        $this->assertSame(20, $pool->tick());
        $this->assertSame(10, $pool->tick());
    }

    public function test_S_383_B_3_the_per_page_and_in_flight_limits_hold_as_before(): void
    {
        config(['services.gateway.pool_in_flight' => 8, 'services.gateway.pool_per_page' => 5]);
        $pool = $this->pool();
        foreach (range(1, 12) as $n) $this->ticket($n, 'Page Uno', '1001');
        foreach (range(13, 24) as $n) $this->ticket($n, 'Page Dos', '1002');

        $pool->tick();
        $pool->tick();
        $this->assertSame(8, $pool->inflight(), 'pool_in_flight');
        $perPage = array_count_values(array_map(fn ($c) => explode('/', (string) $c['req']->getUri()->getPath())[3], $this->handler->calls));
        $this->assertSame(8, array_sum($perPage));
        $this->assertLessThanOrEqual(5, max($perPage), 'pool_per_page');

        // One answer frees one place: the next tick claims one more, no more.
        $this->handler->calls[0]['p']->resolve(new Response(202, [], '{"status":"queued"}'));
        $pool->tick(false);
        $this->assertSame(1, $pool->tick());
        $this->assertSame(8, $pool->inflight());
    }

    // ---- S-383.C Logging ----

    public function test_S_383_C_1_a_tick_over_1_s_writes_one_slow_tick_warning_and_two_within_10_s_write_one_line(): void
    {
        Log::spy();
        $pool = $this->pool();
        $slow = true;
        // The first claimed row of a tick takes 1.05 s (a slow database), the rest nothing.
        DB::listen(function ($q) use (&$slow) {
            if ($slow && str_starts_with(strtolower($q->sql), 'update') && str_contains($q->sql, '"claimed_by" = ?, "claimed_at"')) {
                $slow = false;
                usleep(1_050_000);
            }
        });
        $this->ticket(1);
        $this->ticket(2, 'Page Dos', '1002');
        $pool->tick();
        Log::shouldHaveReceived('warning')->with('send pool: slow tick', \Mockery::on(function ($c) {
            return $c['pool'] === 'botcake:reply-pool' && $c['ms'] > 1000 && $c['claim_ms'] >= 1000 && isset($c['lanes_ms'], $c['pump_ms'], $c['answers'], $c['jobs'], $c['gateway_jobs'])
                && $c['claimed'] === 2 && $c['jobs'] === 2 && $c['answers'] === 0;
        }))->once();

        $this->clock->sleep(9); // a second slow tick 9 s later: no new line
        $slow = true;
        $this->ticket(3);
        $pool->tick();
        Log::shouldHaveReceived('warning')->with('send pool: slow tick', \Mockery::any())->once();

        $this->clock->sleep(2); // 11 s after the first line: one more
        $slow = true;
        $this->ticket(4);
        $pool->tick();
        Log::shouldHaveReceived('warning')->with('send pool: slow tick', \Mockery::any())->twice();

        $pool->tick(); // a fast tick writes nothing
        Log::shouldHaveReceived('warning')->with('send pool: slow tick', \Mockery::any())->twice();
    }

    public function test_S_383_C_2_a_gateway_no_answer_warning_has_the_appconnect_pretransfer_and_starttransfer_times(): void
    {
        Log::spy();
        $pool = $this->pool();
        $this->ticket(1);
        $pool->tick();
        $call = $this->handler->calls[0];
        // A read timeout (not the connect phase: no retry), with curl's transfer stats as Guzzle's handler context has them.
        $call['p']->reject(new ConnectException('cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received', $call['req'], null,
            ['errno' => 28, 'error' => 'Operation timed out after 10001 milliseconds with 0 bytes received', 'connect_time' => 0.012,
                'appconnect_time' => 0.084, 'pretransfer_time' => 0.085, 'starttransfer_time' => 0.0, 'total_time' => 10.001]));
        $pool->tick(false);

        Log::shouldHaveReceived('warning')->with('gateway send: no answer', \Mockery::on(fn ($c) => $c['curl_errno'] === 28 && $c['connect_time'] === 0.012
            && $c['appconnect_time'] === 0.084 && $c['pretransfer_time'] === 0.085 && $c['starttransfer_time'] === 0.0 && $c['total_time'] === 10.001))->once();
        // The reply's error text is unchanged (connect and total only).
        $this->assertSame('Gateway did not answer (HTTP 0) · cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received · connect 0.01 s, total 10.00 s',
            ChatbotReply::sole()->error);
        // A context without them (another handler) logs them as null, as connect and total before.
        $d = GatewayProvider::noAnswer(new \RuntimeException('cURL error 7: Failed to connect'));
        $this->assertSame([7, null, null, null], [$d['curl_errno'], $d['appconnect_time'], $d['pretransfer_time'], $d['starttransfer_time']]);
    }
}
