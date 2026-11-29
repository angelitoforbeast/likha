<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\EncodeOrder;
use App\Jobs\ResumeChatbotAi;
use App\Jobs\RunEncodeAstra;
use App\Jobs\RunNightAstraRow;
use App\Jobs\RunSpotAstra;
use App\Jobs\SendOrderToForbeast;
use App\Jobs\SendOrderToTelesms;
use App\Models\ChatbotSequenceSubscription;
use App\Models\MacroOutput;
use App\Models\NightAstraRow;
use App\Models\NightRunStep;
use App\Models\OrderEncode;
use App\Services\AstraEncoder;
use App\Services\Chatbot\ChatbotAiPool;
use App\Services\Chatbot\ChatbotAiQueue;
use App\Services\Chatbot\ChatbotRunner;
use App\Services\Chatbot\FlowRun;
use App\Services\OrderEncode\EncodeWait;
use App\Services\OrderEncode\FlowEncode;
use App\Services\OrderEncode\ForbeastOrders;
use App\Services\OrderEncode\RowLock;
use App\Services\OrderEncode\Runner;
use App\Services\OrderEncode\TelesmsOrders;
use App\Services\PageSettings;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * Spec 329: ligtas kahit mas maraming worker. Walang tunay na sabay na process sa test: ang ikalawang job ay pinapatakbo sa
 * loob ng tawag ng una sa OpenAI (o kay Astra), kaya hawak pa ng una ang mga lock nito. Hindi nito napapatunayan ang lock ng
 * Redis sa pagitan ng mga process, ang oras ng tunay na worker at ang dalawang hakbang na magkasabay talaga sa database.
 */
class EncodeScalingSafetyTest extends TelesmsTestCase
{
    use EncodeScalingHelpers;

    /** @var array<int, string> ang mga tawag sa OpenAI (url) */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->keepEnv();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_11_15_100000_add_forbeast_to_order_encodes_table.php',
            'database/migrations/2026_10_04_100000_create_night_run_steps_table.php',
            'database/migrations/2026_10_04_100100_create_night_astra_rows_table.php',
        ]]);
        Queue::fake([EncodeOrder::class, ResumeChatbotAi::class, RunSpotAstra::class, RunEncodeAstra::class, RunNightAstraRow::class, SendOrderToTelesms::class, SendOrderToForbeast::class]);
        config([
            'services.gateway.url' => 'https://fb.example.test/api', 'services.forbeast_site.key' => 'fbs_test_likha_key_000000000000', 'services.forbeast_site.secret' => 'fb-site-secret',
            'order_encode.forbeast.since' => '2026-01-01T00:00:00+08:00', 'order_encode.row_lock_wait' => 0, 'order_encode.night_row_lock_wait' => 0,
        ]);
        app(PageSettings::class)->set(self::PAGE, 'chatbot', 'provider', 'gateway');
        app(PageSettings::class)->set(self::PAGE, 'chatbot', 'gateway', 'forbeast', false, null, true);
        Cache::put(ChatbotAiPool::BEAT, ['at' => now()->getTimestamp(), 'owner' => 'test-pool'], 3600);
        $this->gpt();
    }

    protected function tearDown(): void
    {
        $this->restoreEnv();
        parent::tearDown();
    }

    /** Binibilang ang mga tawag sa OpenAI, at sa una ay pinapatakbo ang $during (ang "ibang worker"). */
    private function openAi(?callable $during = null, array $answers = []): void
    {
        $this->gpt($answers);
        $this->calls = [];
        Http::fake(['api.openai.com/*' => function ($r) use (&$during) {
            $this->calls[] = $r->url();
            if ($during !== null) {
                [$run, $during] = [$during, null];
                $run();
            }

            return null; // ang fake ng gpt() ang sumasagot
        }]);
        Http::fake(['fb.example.test/*' => fn () => Http::response(['order_id' => 812], 201)]);
    }

    /** Pekeng Astra na pinapatakbo ang $during habang hawak ang row; "partial" ang sagot, kaya blangko pa rin ang STATUS. */
    private function astraDuring(?callable $during = null): \ArrayObject
    {
        $calls = new \ArrayObject();
        $engine = new class($calls, $during) extends AstraEncoder {
            public function __construct(private \ArrayObject $calls, private $during) {}

            public function processRow(int $id, array $maps, ?string $host = null): array
            {
                $this->calls[] = $id;
                [$run, $this->during] = [$this->during, null];
                if ($run) $run();
                MacroOutput::whereKey($id)->update(['AI ANALYZE' => 'Astra run ' . count($this->calls)]);

                return ['status' => 'partial', 'final_code' => 'Barangay', 'all_filled' => false];
            }

            public function lastError(): ?array { return null; }
        };
        $this->app->bind(\App\Services\AiCheckerRowRunner::class, fn () => new class($engine) extends \App\Services\AiCheckerRowRunner {
            public function __construct(private object $fake) {}
            protected function engine(string $engine) { return $this->fake; }
        });

        return $calls;
    }

    private const HELD = ['verify' => ['province_ok' => true, 'city_ok' => true, 'barangay_ok' => false]];

    private function encodeJob(OrderEncode $o, bool $live = true): void
    {
        (new EncodeOrder($o->id, $live))->handle(app(Runner::class));
    }

    private function encodeFor(string $mode, int $psid = 7001): OrderEncode
    {
        if ($mode === 'upload') return $this->uploaded($psid, 'Nowhere');
        $live = $mode === 'live';

        return OrderEncode::create([
            'page' => self::PAGE, 'psid' => $live ? $psid : null, 'chat_id' => null, 'flow_id' => 5, 'run_id' => $live ? 'ab' . $psid . 'cd' : null,
            'spreadsheet_id' => $live ? 'flow-node' : self::ORDERS, 'tab' => 'All Orders', 'row_number' => $live ? null : 9000 + $psid, 'mode' => $mode, 'status' => 'queued',
            'input' => ['row' => $this->withCxd($this->details('Nowhere'), [1 => self::PAGE, 2 => 'Ana ' . $psid]), 'page_id' => self::PAGE_ID] + ($live ? ['node' => 'n2'] : ['source' => 'import']),
        ]);
    }

    /** Ang lahat ng maaaring mabago o maipadala ng ulit na job. */
    private function everything(): array
    {
        $rows = fn (string $t) => DB::table($t)->orderBy($t === 'macro_output_telesms' ? 'macro_output_id' : 'id')->get()->map(fn ($r) => (array) $r)->all();

        return ['macro_output' => $rows('macro_output'), 'order_encodes' => $rows('order_encodes'), 'telesms' => $rows('macro_output_telesms'), 'ai_checker_logs' => $rows('ai_checker_logs'),
            'subscriptions' => ChatbotSequenceSubscription::count(), 'posts' => count($this->posts()),
            'jobs' => array_map(fn ($j) => Queue::pushed($j)->count(), [EncodeOrder::class, RunEncodeAstra::class, RunSpotAstra::class, SendOrderToTelesms::class, SendOrderToForbeast::class, ResumeChatbotAi::class])];
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function modesAndStates(): array
    {
        $out = [];
        foreach (['live', 'upload', 'shadow', 'import'] as $mode) foreach (self::states() as $name => [$state]) $out["{$mode}, {$name}"] = [$mode, $state];

        return $out;
    }

    // ── S-329.3 ───────────────────────────────────────────────────────────────────────────────────────────────────

    /** @dataProvider modesAndStates */
    public function test_S_329_3_1_two_jobs_for_the_same_order_do_the_work_once(string $mode, ?string $state): void
    {
        $this->scaling($state);
        // One job alone: how many calls an encode of this order makes.
        $alone = $this->encodeFor($mode, 7050);
        $this->openAi(null, self::HELD);
        $this->encodeJob($alone, $mode !== 'shadow' && $mode !== 'import');
        $once = count($this->calls);
        $this->assertGreaterThan(0, $once);
        $astra = Queue::pushed(RunEncodeAstra::class)->count() + Queue::pushed(RunSpotAstra::class)->count();
        $rows = MacroOutput::count();

        // The same kind of order with a second job that starts while the first one waits for OpenAI.
        $o = $this->encodeFor($mode, 7051);
        $this->openAi(function () use ($o, $mode) {
            try {
                $this->encodeJob($o, $mode !== 'shadow' && $mode !== 'import');
            } catch (LockTimeoutException) {
                // also once: the job would be tried again later, and finds the order done
            }
        }, self::HELD);
        $this->encodeJob($o, $mode !== 'shadow' && $mode !== 'import');

        $this->assertSame('done', $o->fresh()->status);
        $this->assertCount($once, $this->calls, 'the second job called nothing');
        $this->assertSame(2 * $astra, Queue::pushed(RunEncodeAstra::class)->count() + Queue::pushed(RunSpotAstra::class)->count(), 'one Astra per order');
        $this->assertSame(in_array($mode, ['live', 'upload'], true) ? $rows + 1 : 0, MacroOutput::count());

        // One after the other: the second one finds the order done.
        $before = $this->everything();
        $this->encodeJob($o, true);
        $this->assertCount($once, $this->calls);
        $this->assertEquals($before, $this->everything());
    }

    /** @dataProvider states */
    public function test_S_329_3_1_a_job_that_fails_lets_its_retry_run(?string $state): void
    {
        $this->scaling($state);
        $o = $this->uploaded(7052);
        $lock = Cache::lock(RowLock::key((int) $o->macro_output_id), 60);
        $lock->get(); // Astra or staff work holds the row: the encode cannot write it
        $this->openAi();
        $thrown = null;
        try {
            $this->encodeJob($o);
        } catch (Throwable $e) {
            $thrown = $e;
        }
        $this->assertInstanceOf(LockTimeoutException::class, $thrown, 'the queue tries the job again (60 s later)');
        $lock->release();

        $this->encodeJob($o); // the retry: the order\'s own lock was freed
        $this->assertSame('done', $o->fresh()->status);
    }

    /** @dataProvider states */
    public function test_S_329_3_2_one_customer_takes_turns_and_another_customer_runs_at_the_same_time(?string $state): void
    {
        $this->scaling($state);
        $first = $this->encodeFor('live', 7060);
        $same = $this->encodeFor('live', 7060);
        $other = $this->encodeFor('live', 7061);
        $seen = [];
        $this->openAi(function () use ($same, $other, &$seen) {
            $before = count($this->calls);
            try {
                $this->encodeJob($same);
                $seen['same'] = 'ran';
            } catch (LockTimeoutException) {
                $seen['same'] = 'waited';
            }
            $seen['same calls'] = count($this->calls) - $before;
            $this->encodeJob($other);
            $seen['other'] = $other->fresh()->status;
        }, self::HELD);

        $this->encodeJob($first);

        $this->assertSame(['same' => 'waited', 'same calls' => 0, 'other' => 'done'], $seen);
        $this->assertSame(['done', 'queued'], [$first->fresh()->status, $same->fresh()->status]);
        $this->encodeJob($same); // its turn: it updates the customer's open row, not a second one
        $this->assertSame('done', $same->fresh()->status);
        $this->assertSame((int) $first->fresh()->macro_output_id, (int) $same->fresh()->macro_output_id);
        $this->assertSame(2, MacroOutput::count(), 'one row per customer');
    }

    /** @dataProvider states */
    public function test_S_329_3_3_astra_astra_and_encode_never_work_on_one_row_together(?string $state): void
    {
        $this->scaling($state);
        AstraEncoder::storeApiKey('test-key-not-real');
        $o = $this->uploaded(7070, 'Nowhere');
        $row = (int) $o->macro_output_id;
        $o->update(['status' => 'done', 'input' => array_merge($o->input, ['encode' => ['node' => 'n5', 'astra' => true, 'astra_queued' => now()->toDateTimeString()]])]);
        MacroOutput::whereKey($row)->update(['all_user_input' => 'order po']);
        $second = $this->uploaded(7071);
        $second->update(['macro_output_id' => $row]); // another encode of the same row
        $step = NightRunStep::create(['night_date' => '2026-10-23', 'kind' => 'astra', 'state' => 'running', 'trigger' => 'schedule', 'started_at' => now(), 'stop_at' => now()->addHour(), 'rows_found' => 1]);
        $night = NightAstraRow::create(['step_id' => $step->id, 'macro_output_id' => $row, 'state' => 'queued', 'dispatched_at' => now()]);
        $this->openAi();
        $seen = [];
        $calls = null;
        $calls = $this->astraDuring(function () use ($o, $second, $night, $row, &$seen, &$calls) {
            $before = $this->columns(MacroOutput::find($row));
            $spot = (new RunSpotAstra($second->id))->withFakeQueueInteractions();
            $spot->job->attempts = 1;
            $spot->handle();
            $seen['spot'] = $spot->job->isReleased();
            (new RunNightAstraRow($night->id))->handle();
            $seen['night'] = $night->fresh()->reason;
            try {
                $this->encodeJob($second);
                $seen['encode'] = 'wrote';
            } catch (LockTimeoutException) {
                $seen['encode'] = 'waited';
            }
            $seen['row unchanged'] = $before === $this->columns(MacroOutput::find($row));
            $seen['astra calls'] = count($calls);
        });

        (new RunEncodeAstra($o->id))->handle(app(FlowEncode::class));

        $this->assertSame(['spot' => true, 'night' => 'Row busy', 'encode' => 'waited', 'row unchanged' => true, 'astra calls' => 1], $seen);
        $this->assertSame('partial', $o->fresh()->input['astra']['status']);

        // The other way: while an encode writes the row, Astra does not start.
        $third = $this->uploaded(7072);
        $third->update(['macro_output_id' => $row, 'status' => 'done']);
        RowLock::hold($row, 0, fn () => (new RunEncodeAstra($third->id))->handle(app(FlowEncode::class)));
        $this->assertSame('busy', $third->fresh()->input['astra']['status']);
        $this->assertCount(1, $calls);
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function reruns(): array
    {
        $out = [];
        foreach (['live', 'live held', 'upload', 'Encode order Astra', 'Encode order Astra failed()', 'spot Astra', 'spot Astra failed()', 'night Astra'] as $what) {
            foreach (self::states() as $name => [$state]) $out["{$what}, {$name}"] = [$what, $state];
        }

        return $out;
    }

    /** @dataProvider reruns */
    public function test_S_329_3_4_a_job_that_runs_again_after_the_end_changes_and_sends_nothing(string $what, ?string $state): void
    {
        $this->scaling($state);
        $this->addressSequence();
        AstraEncoder::storeApiKey('test-key-not-real');
        $calls = $this->astraDuring();
        $this->openAi(null, str_contains($what, 'held') || str_contains($what, 'Astra') ? self::HELD : []);

        if (str_starts_with($what, 'live') || str_starts_with($what, 'spot')) {
            $o = $this->encodeFor('live', 7080);
            if ($what === 'live') $o->update(['input' => array_merge($o->input, ['row' => $this->withCxd($this->details(), [1 => self::PAGE, 2 => 'Ana Cruz'])])]);
            $this->encodeJob($o);
        } elseif ($what !== 'night Astra') {
            $o = $this->uploaded(7080, $what === 'upload' ? 'Bungad' : 'Nowhere');
            app(TelesmsOrders::class)->queueAfterEncode(MacroOutput::find($o->macro_output_id));
            $this->encodeJob($o);
        }
        $again = match (true) {
            $what === 'live', $what === 'live held', $what === 'upload' => function () use ($o) {
                $this->encodeJob($o);
                (new EncodeOrder($o->id, true))->failed(new \RuntimeException('has been attempted too many times'));
            },
            $what === 'night Astra' => (function () {
                $row = $this->existing(['all_user_input' => 'order po']);
                $step = NightRunStep::create(['night_date' => '2026-10-23', 'kind' => 'astra', 'state' => 'running', 'trigger' => 'schedule', 'started_at' => now(), 'stop_at' => now()->addHour(), 'rows_found' => 1]);
                $n = NightAstraRow::create(['step_id' => $step->id, 'macro_output_id' => $row->id, 'state' => 'queued', 'dispatched_at' => now()]);

                return fn () => (new RunNightAstraRow($n->id))->handle();
            })(),
            str_starts_with($what, 'spot') => function () use ($o) {
                $job = (new RunSpotAstra($o->id))->withFakeQueueInteractions();
                $job->job->attempts = 1;
                $job->handle();
            },
            default => fn () => (new RunEncodeAstra($o->id))->handle(app(FlowEncode::class)),
        };
        if (str_contains($what, 'Astra')) {
            $again();
            $this->assertCount(1, $calls, 'Astra ran');
        }
        // Everything the order sends was sent, and the customer finished the address question.
        $this->sendJobs();
        foreach (Queue::pushed(SendOrderToForbeast::class) as $job) $job->withFakeQueueInteractions()->handle(app(ForbeastOrders::class));
        ChatbotSequenceSubscription::query()->update(['status' => 'completed']);
        if ($what !== 'night Astra') {
            $this->assertSame('sent', TelesmsOrders::state((int) $o->fresh()->macro_output_id));
            $this->assertSame('sent', $o->fresh()->forbeast_state);
        }
        $before = $this->everything();
        $before['calls'] = [count($this->calls), count($calls)];
        $this->travel(15)->minutes(); // the 900 s of retry_after

        if (str_ends_with($what, 'failed()')) {
            $job = str_starts_with($what, 'spot') ? new RunSpotAstra($o->id) : new RunEncodeAstra($o->id);
            $job->failed(new \RuntimeException('has been attempted too many times'));
        } else {
            $again();
        }

        $this->assertEquals($before, $this->everything() + ['calls' => [count($this->calls), count($calls)]]);
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function waitEnds(): array
    {
        $out = [];
        foreach (['encode', 'astra', 'failure', 'sweep (late)', 'sweep (finished, no wake)'] as $end) foreach (self::states() as $name => [$state]) $out["{$end}, {$name}"] = [$end, $state];

        return $out;
    }

    /** @dataProvider waitEnds */
    public function test_S_329_3_5_the_waiting_flow_is_resumed_once(string $end, ?string $state): void
    {
        $this->scaling($state);
        $this->astraDuring();
        $o = $this->uploaded(7090, $end === 'astra' ? 'Nowhere' : 'Bungad', $end === 'astra');
        $run = new FlowRun(5, $this->uploadGraph(), self::PAGE, self::PAGE_ID, [], $this->fields(7090), null, 'order po', 'Ben Cruz', '2026-10-23 10:15');
        if ($end === 'failure') {
            @unlink($this->addressFile);
            $this->app->instance(\App\Services\OrderEncode\LocationList::class, new \App\Services\OrderEncode\LocationList($this->addressFile));
        }
        $this->openAi(null, $end === 'astra' ? self::HELD : []);
        $begin = fn () => EncodeWait::begin($run, 'n5', $o, 180, ['port' => 'next', 'note' => 'queued']);
        if ($end !== 'sweep (finished, no wake)') $this->assertTrue($begin()['suspend'] ?? false);

        if ($end === 'sweep (late)') $this->travel(181)->seconds();
        else $this->encodeJob($o);
        if ($end === 'sweep (finished, no wake)') $this->assertTrue($begin()['suspend'] ?? false); // a fast worker finished before the ticket
        if ($end === 'astra') {
            Queue::assertNotPushed(ResumeChatbotAi::class); // Astra is still queued
            Queue::pushed(RunEncodeAstra::class)->sole()->handle(app(FlowEncode::class));
        }
        if (str_starts_with($end, 'sweep')) {
            Queue::assertNotPushed(ResumeChatbotAi::class);
            ChatbotAiQueue::sweep();
        }

        Queue::assertPushed(ResumeChatbotAi::class, 1);
        $ticket = DB::table(ChatbotAiQueue::TABLE)->where('model', FlowEncode::MODEL)->sole();
        $this->assertSame(match ($end) {
            'failure' => ['answered', 'failed'],
            'sweep (late)' => ['failed', null],
            default => ['answered', 'done'],
        }, [$ticket->status, $ticket->answer]);

        // Every other end comes later (the late encode, a second wake, the sweep): no second resume.
        if ($end === 'sweep (late)') $this->encodeJob($o);
        EncodeWait::wake((int) $o->macro_output_id);
        EncodeWait::settle();
        ChatbotAiQueue::sweep();
        Queue::assertPushed(ResumeChatbotAi::class, 1);
        // The resume itself claims the ticket: a second one does nothing.
        $resume = Queue::pushed(ResumeChatbotAi::class)->sole();
        $this->assertNotSame('gone', app(ChatbotRunner::class)->resumeAi($resume->ticket));
        $this->assertSame('gone', app(ChatbotRunner::class)->resumeAi($resume->ticket));
    }
}
