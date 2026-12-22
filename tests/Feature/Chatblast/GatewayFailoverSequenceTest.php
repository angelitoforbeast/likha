<?php

namespace Tests\Feature\Chatblast;

use App\Jobs\DecidePageBlock;
use App\Jobs\HandleGatewayEvent;
use App\Jobs\SendOnBotcake;
use App\Models\ChatbotReply;
use App\Models\ChatbotSequence;
use App\Models\PageSetting;
use App\Services\Chatbot\ChatbotSequences;
use App\Services\Chatbot\GatewayFailover;
use App\Services\Chatbot\SendStatus;
use App\Services\PageSettings;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 353: a sequence step that finally fails on the gateway is sent once on Botcake, like a reply: after the 202 (the
 * gateway's send_status) and when the gateway refused it or did not answer (the chatbot:sequence-pool). The sequence goes
 * on exactly as after a sent step. Customer and content classes and a last message older than 24 h are not tried.
 */
class GatewayFailoverSequenceTest extends SequenceHandoffTestCase
{
    private const READ_TIMEOUT = 'cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received';

    /** Botcake's answer to send_content: [body, status]. */
    private array $botcake = [['success' => true], 200];
    private ChatbotSequence $seq;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_11_17_100000_add_route_to_chatbot_replies.php']]);
        config(['services.gateway.url' => 'https://gw.example.test', 'services.gateway.key' => 'gw_test_key_1q2w3e4r', 'services.gateway.timeout' => 10,
            'services.gateway.failover.enabled' => true]);
        Http::fake(['botcake.io/*' => fn () => Http::response(...$this->botcake)]);
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'gateway');
        app(PageSettings::class)->set('Page Uno', 'forbeast', 'token', 'fbp_test_token_1001', true, null, true);
        PageSetting::where('page_name', 'Page Uno')->where('provider', 'chatbot')->where('key', 'provider')->update(['created_at' => now()->subHours(3)]);
        // Step 1 now, step 2 ten minutes after it.
        $this->seq = $this->sequence('Follow-up', [$this->stepFlow(['Hi, still interested?'])->id, [$this->stepFlow(['Last call'], [], 'Two')->id, 10, 'minutes']]);
    }

    /** The customer joins and step 1 goes to the gateway; $answer: the gateway's answer to that call. @return string the gateway row's client_ref */
    private function stepOne(string $psid, callable $answer, ?string $lastMessageAt = null): string
    {
        if ($lastMessageAt !== null) {
            $this->chat($psid, '1001', $lastMessageAt);
            app(ChatbotSequences::class)->subscribe($this->seq->id, 1001, (int) $psid, 'other');
        } else {
            $this->join($this->seq, $psid);
        }
        $this->steps();
        $before = count($this->calls);
        $this->round();
        $this->assertCount($before + 1, $this->calls, 'step 1 went out once');
        $call = $this->calls[$before];
        $this->assertSame(['gw.example.test', $psid], [self::req($call)['host'], (string) self::req($call)['psid']]);
        $answer($call);
        $this->pool->tick(false);
        $this->pool->tick(false);
        $this->resumes();

        return (string) ChatbotReply::where('psid', (int) $psid)->where('via', 'forbeast')->orderByDesc('id')->value('client_ref');
    }

    private function accepted(): callable
    {
        return fn (array $call) => $this->answer($call, 202, ['status' => 'queued']);
    }

    /** The gateway's send_status for $ref. */
    private function sendStatus(string $ref, string $psid, string $status, ?int $code = null, ?int $sub = null, ?string $error = null): void
    {
        app(SendStatus::class)->receive(HandleGatewayEvent::fields(['kind' => 'event', 'event_id' => random_int(1, 1_000_000), 'type' => 'send_status',
            'page_id' => '1001', 'psid' => $psid, 'send' => ['public_id' => 'snd_' . $ref, 'client_ref' => $ref, 'status' => $status,
                'accepted_at' => now()->toIso8601String(), 'sent_at' => $status === 'failed' ? null : now()->toIso8601String(), 'message_count' => 1,
                'sent_count' => $status === 'failed' ? 0 : 1, 'error_code' => $code, 'error_subcode' => $sub,
                'error' => $error ?? ($code !== null ? 'sendMessage failed (code ' . $code . ($sub !== null ? ', subcode ' . $sub : '') . ')' : null)]]));
    }

    /** @return array<int, HttpRequest> the Botcake send_content calls (the fallback; the pool's own calls are not Http) */
    private function botcakeSends(?string $psid = null): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])
            ->filter(fn (HttpRequest $r) => str_contains($r->url(), 'botcake.io') && str_contains($r->url(), 'send_content') && ($psid === null || (string) $r['psid'] === $psid))
            ->values()->all();
    }

    /** The gateway row of $ref and its Botcake attempts: [via, status, client_ref]. */
    private function attempts(string $ref): array
    {
        $id = ChatbotReply::where('client_ref', $ref)->value('id');

        return ChatbotReply::where('client_ref', $ref)->orWhere('client_ref', 'like', 'likha-fb-' . $id . '-%')->orderBy('id')->get()
            ->map(fn ($r) => [$r->via, $r->status, $r->client_ref === $ref ? 'gateway' : $r->client_ref])->all();
    }

    /** The subscription's step and due time. */
    private function state(string $psid): array
    {
        $s = $this->sub($this->seq, $psid);

        return [$s->status, (int) $s->current_step, (string) $s->next_send_at];
    }

    /** The next $minutes, minute by minute: the steps that come due go out, each gateway call accepted (202). */
    private function minutes(int $minutes): void
    {
        for ($m = 0; $m < $minutes; $m++) {
            $this->travel(1)->minutes();
            $this->pool->beat(); // the live pools beat all the time; the test's clock jumps
            $this->replyPool->beat();
            $this->steps();
            for ($i = 0; $i < 3; $i++) {
                $this->round();
                foreach ($this->calls as $c) if ($c['p']->getState() === 'pending') $this->answer($c, 202, ['status' => 'queued']);
                $this->pool->tick(false);
                $this->resumes();
            }
        }
    }

    /** The texts of every gateway call to this customer, in order. */
    private function gatewayTexts(string $psid): array
    {
        return collect($this->calls)->filter(fn ($c) => (string) self::req($c)['psid'] === $psid)->map(fn ($c) => self::req($c)['text'])->values()->all();
    }

    public function test_S_353_3_1_a_sequence_step_failing_at_meta_after_the_202_is_sent_once_on_botcake_and_the_sequence_goes_on_as_after_a_sent_step(): void
    {
        $cases = ['8001' => [2022, 1404132, null], '8002' => [null, null, 'held: page_restricted'], '8003' => [4567, 9876543, null]];
        foreach ($cases as $psid => [$code, $sub, $error]) {
            $ref = $this->stepOne((string) $psid, $this->accepted());
            $after = $this->state((string) $psid);
            $this->assertSame(['active', 2], array_slice($after, 0, 2), 'step 1 done, step 2 next');

            $this->sendStatus($ref, (string) $psid, 'failed', $code, $sub, $error);
            $this->work(SendOnBotcake::class);

            $sends = $this->botcakeSends((string) $psid);
            $this->assertCount(1, $sends, $psid . ': sent once on Botcake');
            $this->assertSame('Hi, still interested?', $sends[0]['data']['content']['messages'][0]['text'], 'the same content');
            $id = (int) ChatbotReply::where('client_ref', $ref)->value('id');
            $this->assertSame([['forbeast', 'failed', 'gateway'], ['botcake', 'sent', 'likha-fb-' . $id . '-1']], $this->attempts($ref));
            $this->assertSame($after, $this->state((string) $psid), 'the fallback does not touch the sequence');

            // The same send_status again, and the job again: nothing more.
            $this->sendStatus($ref, (string) $psid, 'failed', $code, $sub, $error);
            (new SendOnBotcake($id, 1))->handle();
            $this->work(SendOnBotcake::class);
            $this->assertCount(1, $this->botcakeSends((string) $psid));
            $this->minutes(1); // the next customer a minute later
        }

        $this->minutes(10);
        foreach (array_keys($cases) as $psid) {
            $this->assertSame(['Hi, still interested?', 'Last call'], $this->gatewayTexts((string) $psid), $psid . ': step 2 once, step 1 never again');
            $this->assertSame('completed', $this->state((string) $psid)[0]);
        }
        $this->assertCount(3, $this->botcakeSends(), 'step 2 went through the gateway');
    }

    public function test_S_353_3_2_a_sequence_step_the_gateway_refused_is_sent_on_botcake_from_the_pool(): void
    {
        $ref = $this->stepOne('8001', fn (array $call) => $this->answer($call, 500, ['error' => 'internal']));
        $this->assertSame(['active', 2], array_slice($this->state('8001'), 0, 2), 'a failed step goes on as today');

        $this->work(SendOnBotcake::class);

        $sends = $this->botcakeSends('8001');
        $this->assertCount(1, $sends);
        $this->assertSame('Hi, still interested?', $sends[0]['data']['content']['messages'][0]['text']);
        $id = (int) ChatbotReply::where('client_ref', $ref)->value('id');
        $this->assertSame([['forbeast', 'failed', 'gateway'], ['botcake', 'sent', 'likha-fb-' . $id . '-1']], $this->attempts($ref));
        $this->minutes(10);
        $this->assertSame(['Hi, still interested?', 'Last call'], $this->gatewayTexts('8001'));
        $this->assertSame('completed', $this->state('8001')[0]);
    }

    public function test_S_353_3_3_a_botcake_failure_leaves_the_step_failed_as_today(): void
    {
        $this->botcake = [['success' => false, 'message' => 'Customer not found in Botcake'], 400];
        $ref = $this->stepOne('8001', $this->accepted());
        $this->sendStatus($ref, '8001', 'failed', 2022, 1404132);
        $this->work(SendOnBotcake::class); // attempt 1, which queues the retry
        $this->travel(61)->seconds();
        $this->work(SendOnBotcake::class); // attempt 2

        $id = (int) ChatbotReply::where('client_ref', $ref)->value('id');
        $this->assertSame([['forbeast', 'failed', 'gateway'], ['botcake', 'failed', 'likha-fb-' . $id . '-1'], ['botcake', 'failed', 'likha-fb-' . $id . '-2']], $this->attempts($ref));
        $this->assertSame(['active', 2], array_slice($this->state('8001'), 0, 2));
        $alerts = PageSetting::where('provider', 'chatbot')->where('key', GatewayFailover::ALERT_KEY)->get()->map(fn ($s) => json_decode((string) $s->plainValue(), true)['alert'])->all();
        $this->assertContains('failed_both', $alerts);
    }

    public function test_S_353_3_4_customer_and_content_classes_and_a_last_message_older_than_24_hours_are_not_tried(): void
    {
        $this->stepOne('8001', $this->accepted());
        $this->stepOne('8002', $this->accepted());
        // The customer wrote 23 h 59 min 30 s ago: inside the sequence's 24 h, outside the fallback's minute of slack.
        $this->stepOne('8003', $this->accepted(), now()->subDay()->addSeconds(30)->format('Y-m-d H:i:s'));
        $this->stepOne('8004', $this->accepted());
        $refs = ChatbotReply::where('via', 'forbeast')->orderBy('id')->pluck('client_ref', 'psid');

        $this->sendStatus($refs[8001], '8001', 'failed', 551, 1545041);
        $this->sendStatus($refs[8002], '8002', 'failed', 100, 2018047);
        $this->sendStatus($refs[8003], '8003', 'failed', 2022, 1404132);
        $this->sendStatus($refs[8004], '8004', 'failed', 2022, 1404132); // the control: tried
        $this->work(SendOnBotcake::class);

        $this->assertSame(['8004'], array_map(fn (HttpRequest $r) => (string) $r['psid'], $this->botcakeSends()));
        $alerts = PageSetting::where('provider', 'chatbot')->where('key', GatewayFailover::ALERT_KEY)->get()->map(fn ($s) => json_decode((string) $s->plainValue(), true)['alert'])->all();
        $this->assertContains('upload_failure', $alerts, 'the content class still raises the image alert');
    }

    public function test_S_353_3_5_a_read_timeout_on_a_sequence_step_is_sent_on_botcake_even_if_it_doubles(): void
    {
        $ref = $this->stepOne('8001', fn (array $call) => $call['p']->reject(new ConnectException(self::READ_TIMEOUT, new PsrRequest('POST', (string) $call['req']->getUri()))));
        $this->assertCount(1, $this->calls, 'no gateway retry: the request may have left');
        $this->assertSame(['active', 2], array_slice($this->state('8001'), 0, 2));

        $this->work(SendOnBotcake::class);
        $this->assertCount(1, $this->botcakeSends('8001'));

        // If the gateway did send it, the customer has it twice (the reply timeout rule). Its later send_status sends nothing more.
        $this->sendStatus($ref, '8001', 'failed', 2022, 1404132);
        $this->work(SendOnBotcake::class);
        $this->assertCount(1, $this->botcakeSends('8001'));
        $id = (int) ChatbotReply::where('client_ref', $ref)->value('id');
        $this->assertSame([['forbeast', 'failed', 'gateway'], ['botcake', 'sent', 'likha-fb-' . $id . '-1']], $this->attempts($ref));
        $this->assertSame(1, DB::table('chatbot_replies')->where('psid', 8001)->where('via', 'forbeast')->count(), 'one gateway try of step 1');
    }

    public function test_S_353_3_6_without_the_sequence_pool_a_step_the_gateway_refused_is_sent_on_botcake_in_the_run(): void
    {
        // The step's own run sends (no pool): the gateway refuses, Botcake sends in the same run, the step runs once.
        config(['services.chatbot.sequence_handoff' => false]);
        Http::fake(['gw.example.test/*' => Http::response(['error' => 'internal'], 500)]);
        $this->join($this->seq, '8001');

        $this->steps();

        $gateway = collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'gw.example.test'))->count();
        $this->assertSame(1, $gateway);
        $this->assertCount(1, $this->botcakeSends('8001'));
        $this->assertSame(['failed: Hi, still interested? (Gateway refused it (HTTP 500))', 'sent: Hi, still interested?'], $this->replies('8001'));
        $this->assertSame(['active', 2], array_slice($this->state('8001'), 0, 2));
        $this->assertSame([], $this->calls, 'nothing went through the pool');
    }

    public function test_S_460_the_next_follow_up_goes_out_when_the_gateway_delivered_the_slow_step_and_is_held_when_it_did_not(): void
    {
        foreach (['8001' => true, '8002' => false] as $psid => $delivered) {
            $psid = (string) $psid;
            $this->botcake = [['success' => false, 'message' => '(#2022) Permission Error'], 200];
            $ref = $this->stepOne($psid, fn (array $call) => $call['p']->reject(new ConnectException(self::READ_TIMEOUT, new PsrRequest('POST', (string) $call['req']->getUri()))));
            $this->work(SendOnBotcake::class);
            $this->assertCount(1, $this->botcakeSends($psid));
            if ($delivered) $this->sendStatus($ref, $psid, 'sent');
            $this->minutes(1);
            $before = Queue::pushed(DecidePageBlock::class)->count();
            $this->work(DecidePageBlock::class);
            $this->assertSame($delivered ? 1 : 2, $before, 'one decision per refused step');

            $this->minutes(12);
            $this->assertSame($delivered ? ['Hi, still interested?', 'Last call'] : ['Hi, still interested?'], $this->gatewayTexts($psid), $delivered ? 'not held' : 'held');
        }
    }
}
