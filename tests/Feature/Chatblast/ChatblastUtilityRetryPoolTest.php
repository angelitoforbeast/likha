<?php

namespace Tests\Feature\Chatblast;

use App\Models\BotcakeMessage;
use App\Services\Chatbot\BotcakeSendPool;
use App\Services\Chatbot\BotcakeSendQueue;
use App\Services\ChatblastSender;
use App\Services\PageSettings;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Psr\Http\Message\RequestInterface;

/**
 * Spec 359, S-359.5: the botcake:send-pool path calls send_flow again on the pages_utility_messaging refusal, and the
 * retry waits its turn in the page's lane like any step, so other rows keep going. Fake Botcake (a handler the test
 * holds) and clock, as in BotcakeAsyncSendTest.
 */
class ChatblastUtilityRetryPoolTest extends ChatblastTestCase
{
    private const REFUSED = ['message' => 'Requires pages_utility_messaging permission to manage the object', 'success' => false];

    /** @var array<int, array{req: RequestInterface, p: Promise}> */
    private array $calls = [];
    private BotcakeSendPool $pool;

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
        ]]);
        config(['services.botcake.async_sends' => true, 'services.botcake.rate_per_page' => 2]);
        $this->page('Page Uno', '1001');
        $this->pool = new BotcakeSendPool(function (RequestInterface $req, array $options) {
            $p = new Promise();
            $this->calls[] = ['req' => $req, 'p' => $p];

            return $p;
        }, $this->clock);
        $this->assertTrue($this->pool->start());
    }

    /** A test row handed to the pool by the job (the job is free at once). */
    private function blast(string $psid): BotcakeMessage
    {
        $m = BotcakeMessage::create(['page_name' => 'Page Uno', 'waybill' => 'JT' . uniqid(), 'kind' => 'in_transit', 'psid' => $psid,
            'text' => 'Hello ' . $psid, 'status' => 'queued', 'is_test' => true, 'queued_at' => now()]);
        app(ChatblastSender::class)->process($m->id);

        return $m;
    }

    private static function psid(array $c): string
    {
        $path = $c['req']->getUri()->getPath();
        if (str_ends_with($path, '/send_flow')) return (string) (json_decode((string) $c['req']->getBody(), true)['psid'] ?? '');

        return (string) preg_replace('#.*/customer/([^/]+)/.*#', '$1', $path);
    }

    private static function step(array $c): string
    {
        return str_ends_with($c['req']->getUri()->getPath(), '/send_flow') ? 'flow' : ($c['req']->getMethod() === 'POST' ? 'write' : 'read');
    }

    private function answer(array $c, array $body, int $status = 200): void
    {
        $c['p']->resolve(new Response($status, ['Content-Type' => 'application/json'], json_encode($body)));
    }

    public function test_S_359_5_the_pool_retries_the_refusal_and_never_blocks_another_row_while_it_waits(): void
    {
        $a = $this->blast('7001');
        $b = $this->blast('7002');
        $this->assertSame(['sending', 'sending'], [$a->fresh()->status, $b->fresh()->status], 'both handed to the pool');
        $this->assertSame(2, DB::table(BotcakeSendQueue::TABLE)->where('kind', 'chatblast')->count());

        $aFlows = 0;
        $held = null; // 7001's second send_flow: not answered until 7002 is done
        for ($n = 0; $n < 40 && ($b->fresh()->status === 'sending' || $held === null); $n++) {
            $this->pool->tick();
            foreach ($this->calls as $i => $c) {
                if ($c['p']->getState() !== 'pending' || $i === $held) continue;
                $who = self::psid($c);
                $step = self::step($c);
                if ($step === 'read') $this->answer($c, ['success' => true, 'data' => [['custom_field_id' => 7701, 'value' => 'Hello ' . $who]]]);
                elseif ($step === 'write') $this->answer($c, ['success' => true]);
                elseif ($who === '7002') $this->answer($c, ['success' => true]);
                elseif (++$aFlows === 1) $this->answer($c, self::REFUSED);
                else $held = $i;
            }
            $this->pool->tick(false);
            $this->clock->time += 0.5;
        }

        $this->assertNotNull($held, '7001 called send_flow a second time');
        $this->assertSame('sent', $b->fresh()->status, '7002 went through while 7001\'s retry was waiting');
        $this->assertSame('sending', $a->fresh()->status);
        $this->assertNotNull(DB::table(BotcakeSendQueue::TABLE)->where('message_id', $a->id)->value('called_at'), 'send_flow counted as called');

        $this->answer($this->calls[$held], ['success' => true]);
        $this->pool->tick(false);

        $a->refresh();
        $this->assertSame('sent', $a->status);
        $this->assertNotNull($a->sent_at);
        $this->assertSame(['write', 'read', 'flow', 'flow'], array_column((array) $a->steps, 'step'));
        $this->assertSame(2, collect($this->calls)->filter(fn ($c) => self::psid($c) === '7001' && self::step($c) === 'flow')->count());
        $this->assertSame(1, collect($this->calls)->filter(fn ($c) => self::psid($c) === '7001' && self::step($c) === 'write')->count(), 'no new write');
        $key = ChatblastSender::customerLockKey('Page Uno', '7001');
        $this->assertTrue(Cache::has($key . ':gap'), 'the customer gap is set after the message');
        $this->assertTrue(Cache::lock($key, 10)->get(), 'and the customer lock is released');
    }

    public function test_S_359_5_the_pool_stops_after_the_set_number_of_tries(): void
    {
        app(PageSettings::class)->set('_all', 'botcake', ChatblastSender::UTILITY_TRIES_KEY, '2', false, null, true);
        $a = $this->blast('7001');

        for ($n = 0; $n < 20 && $a->fresh()->status === 'sending'; $n++) {
            $this->pool->tick();
            foreach ($this->calls as $c) {
                if ($c['p']->getState() !== 'pending') continue;
                $step = self::step($c);
                if ($step === 'read') $this->answer($c, ['success' => true, 'data' => [['custom_field_id' => 7701, 'value' => 'Hello 7001']]]);
                elseif ($step === 'write') $this->answer($c, ['success' => true]);
                else $this->answer($c, self::REFUSED);
            }
            $this->pool->tick(false);
            $this->clock->time += 0.5;
        }

        $a->refresh();
        $this->assertSame(['failed', 'The flow was not sent (HTTP 200)'], [$a->status, $a->reason]);
        $this->assertSame(['write', 'read', 'flow', 'flow'], array_column((array) $a->steps, 'step'));
        $this->assertSame(2, collect($this->calls)->filter(fn ($c) => self::step($c) === 'flow')->count());
    }
}
