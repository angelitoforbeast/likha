<?php

namespace Tests\Feature\Chatblast;

use App\Models\PageSetting;
use App\Services\Chatbot\BotcakeReplyPool;
use App\Services\Chatbot\BotcakeSendPool;
use App\Services\Chatbot\BotcakeSendQueue;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\PageSettings;
use Carbon\Carbon;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;

/**
 * Spec 387: the harness of ReplyPoolShardsTest (spec 384, itself spec 383's): gateway pages, one fake handler per process
 * whose promises the test answers, the frozen clock. Every call of every handler is also written to one shared log in call
 * order ($this->callLog), so the order of a page's sends across processes can be read.
 */
trait ReplyPoolHarness
{
    private const GW = 'https://gw.example.test';

    /** @var array<string, object> label => fake handler (calls kept per process) */
    private array $handlers = [];
    /** @var array<int, array{label: string, page: string, psid: string}> every call of every handler, in call order */
    public array $callLog = [];

    /** @var array<string, string> page name => page id */
    private array $pages = [];

    private function harness(array $pages): void
    {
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
            'services.gateway.pool_in_flight' => 1000, 'services.gateway.pool_per_page' => 1000]);
        $this->travelTo(Carbon::parse('2026-12-15 10:14:00'));
        Http::fake([self::GW . '/*' => Http::response(['status' => 'queued'], 202)]);
        Queue::fake(); // the resume and the gateway watcher: not under test
        $this->pages = $pages;
        foreach ($pages as $name => $id) $this->gatewayPage($name, $id);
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

    /** A Botcake page (its own token, its lane's rate): its replies wait in the lane, not called yet, until their turn. */
    private function botcakePage(string $name, string $id): void
    {
        $this->page($name, $id);
        app(PageSettings::class)->set($name, 'botcake', 'token', 'tok-' . $id);
        $this->assertSame('botcake', ChatbotProvider::name($name));
        $this->pages[$name] = $id;
    }

    /** A fake handler: a promise per call (kept with its page and PSID), answered by the test; $answer = 202 at once. */
    private function handler(string $label, bool $answer = false): object
    {
        $log = function (string $page, string $psid) use ($label) {
            $this->callLog[] = ['label' => $label, 'page' => $page, 'psid' => $psid];
        };

        return $this->handlers[$label] = new class($answer, $log) {
            /** @var array<int, array{req: RequestInterface, p: ?Promise, page: string, psid: string}> */
            public array $calls = [];

            public function __construct(private bool $answer, private \Closure $log)
            {
            }

            public function __invoke(RequestInterface $req, array $options)
            {
                $body = json_decode((string) $req->getBody(), true) ?? [];
                $parts = explode('/', $req->getUri()->getPath());
                // Gateway: /pages/{id}/..., Botcake: /api/v1/pages/{id}/flows/send_content.
                $i = array_search('pages', $parts, true);
                $page = (string) ($i !== false ? ($parts[$i + 1] ?? '') : '');
                $psid = (string) ($body['psid'] ?? '');
                ($this->log)($page, $psid);
                if ($this->answer) {
                    $this->calls[] = ['req' => $req, 'p' => null, 'page' => $page, 'psid' => $psid];

                    return new FulfilledPromise(new Response(202, ['Content-Type' => 'application/json'], '{"status":"queued"}'));
                }
                $p = new Promise();
                $this->calls[] = ['req' => $req, 'p' => $p, 'page' => $page, 'psid' => $psid];

                return $p;
            }

            public function drive(): void
            {
            }
        };
    }

    private function sendPool(): BotcakeSendPool
    {
        $pool = new BotcakeSendPool($this->handler('send-pool'), $this->clock);
        $this->assertTrue($pool->start());

        return $pool;
    }

    /** A pending bot reply ticket (as submitChatbot writes it, no chat). @return string its request_id */
    private function ticket(int $n, string $pageId, ?string $psid = null): string
    {
        $id = (string) Str::uuid();
        $psid ??= (string) (6012345678900000 + $n);
        $page = array_search($pageId, $this->pages, true) ?: 'Page ' . $pageId;
        DB::table(BotcakeSendQueue::TABLE)->insert($this->row($id, $n, $page, $pageId, $psid));

        return $id;
    }

    private function row(string $id, int $n, string $page, string $pageId, string $psid): array
    {
        return ['request_id' => $id, 'kind' => 'chatbot', 'priority' => 0, 'customer' => BotcakeSendQueue::chatbotCustomer($pageId, $psid),
            'page_id' => (int) $pageId, 'page_name' => $page, 'psid' => $psid, 'chat_id' => null, 'flow_id' => null, 'node_id' => 'n2', 'run_id' => 'r' . $n,
            'payload' => json_encode(['messages' => [['type' => 'text', 'text' => 'Reply ' . $n, 'ai' => false]]]), 'context' => '[]',
            'status' => 'pending', 'deadline_at' => now()->addSeconds(BotcakeSendQueue::CHATBOT_SECONDS), 'created_at' => now(), 'updated_at' => now()];
    }

    /** Answer every call of every process still waiting with a 202. */
    private function answerAll(): void
    {
        foreach ($this->handlers as $h) foreach ($h->calls as $c) {
            if ($c['p'] !== null && $c['p']->getState() === 'pending') $c['p']->resolve(new Response(202, ['Content-Type' => 'application/json'], '{"status":"queued"}'));
        }
    }

    /** @return array<int, int> the page ids of the tickets $owner claimed */
    private function claimedPages(string $owner): array
    {
        return DB::table(BotcakeSendQueue::TABLE)->where('claimed_by', $owner)->pluck('page_id')->map(fn ($p) => (int) $p)->all();
    }

    private function pending(): int
    {
        return DB::table(BotcakeSendQueue::TABLE)->where('status', 'pending')->count();
    }

    /** A beat written $ago seconds ago (a process that stopped ticking). */
    private function staleBeat(int $shard, int $ago = 30): void
    {
        $beat = Cache::get(BotcakeReplyPool::beatKey($shard));
        Cache::put(BotcakeReplyPool::beatKey($shard), ['at' => now()->getTimestamp() - $ago] + (array) $beat, 60);
    }
}
