<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\EncodeOrder;
use App\Jobs\RunEncodeAstra;
use App\Jobs\RunNightAstraRow;
use App\Jobs\RunSpotAstra;
use App\Models\OrderEncode;
use App\Services\Chatbot\BotHealth;
use App\Services\Chatbot\FlowRun;
use App\Services\OrderEncode\EncodeScaling;
use App\Services\OrderEncode\FlowEncode;
use App\Services\OrderEncode\FlowHook;
use App\Services\OrderEncode\ImportShadow;
use App\Services\OrderEncode\RowLock;
use App\Services\OrderEncode\Runner;
use App\Services\OrderEncode\Upload;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Horizon\AutoScaler;
use Laravel\Horizon\Contracts\HorizonCommandQueue;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\ProcessPool;
use Laravel\Horizon\ProvisioningPlan;
use Laravel\Horizon\Supervisor;
use Laravel\Horizon\SupervisorOptions;
use Laravel\Horizon\WorkerProcess;

/**
 * Spec 329: ang order encode at ang Astra nito sa mga worker na dumadami at kumokonti (Horizon, Redis), naka-off hanggang
 * kailanganin. Walang Redis server sa test: ang config, ang connection ng bawat job, ang tunay na AutoScaler ng Horizon na may
 * pekeng mga process, at ang tunay na queue worker sa sqlite (ang "redis-encode" ay pinapalitan ng sariling table).
 */
class EncodeScalingTest extends UploadEncodeTestCase
{
    use EncodeScalingHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keepEnv();
    }

    protected function tearDown(): void
    {
        $this->restoreEnv();
        parent::tearDown();
    }

    /** @return array<string, array{0: object, 1: string}> ang bawat job at ang queue nito */
    private static function jobs(): array
    {
        return [
            'live encode' => [new EncodeOrder(1, true), 'encode-live'], 'bulk encode' => [new EncodeOrder(1), 'encode'],
            'Encode order Astra' => [new RunEncodeAstra(1), 'astra-live'], 'spot Astra' => [new RunSpotAstra(1), 'astra-live'],
            'night Astra' => [new RunNightAstraRow(1), 'astra'],
        ];
    }

    /** Ang mga supervisor na sisimulan ng `horizon --environment=$environment` (gaya ng ProvisioningPlan::deploy). @return array<string, SupervisorOptions> */
    private function deployed(string $environment): array
    {
        $plan = ProvisioningPlan::get('host-abcd')->parsed;
        $found = collect($plan)->first(fn ($_, $name) => \Illuminate\Support\Str::is($name, $environment)) ?? [];

        return collect($found)->filter(fn (SupervisorOptions $o) => $o->maxProcesses > 0)->all();
    }

    // ── S-329.1 Off ───────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: ?string}> */
    public static function offValues(): array
    {
        return ['not set' => [null], 'off' => ['off'], 'OFF' => ['OFF'], 'empty' => [''], 'a typo' => ['onn'], 'true' => ['true'], 'a connection name' => ['redis']];
    }

    /** @dataProvider offValues */
    public function test_S_329_1_1_off_each_job_keeps_its_connection_and_queue(?string $value): void
    {
        $this->scaling($value);

        $this->assertSame([
            'live encode' => ['database', 'encode-live'], 'bulk encode' => ['database', 'encode'],
            'Encode order Astra' => [null, 'astra-live'], 'spot Astra' => [null, 'astra-live'], 'night Astra' => [null, 'astra'],
        ], array_map(fn ($j) => [$j[0]->connection, $j[0]->queue], self::jobs()), 'null = the default connection, as before');
    }

    /** @dataProvider offValues */
    public function test_S_329_1_2_off_the_horizon_config_is_exactly_as_before(?string $value): void
    {
        $this->scaling($value);

        $pool = ['connection' => 'redis', 'balance' => 'auto', 'autoScalingStrategy' => 'time', 'maxTime' => 3600, 'maxJobs' => 0, 'memory' => 256, 'tries' => 1, 'nice' => 0, 'sleep' => 0];
        $chatbot = $pool + ['queue' => ['chatbot-high', 'chatbot'], 'minProcesses' => 4, 'maxProcesses' => 40, 'balanceMaxShift' => 5, 'balanceCooldown' => 1, 'timeout' => 300];
        $chatblast = $pool + ['queue' => ['chatblast-high', 'chatblast'], 'minProcesses' => 2, 'maxProcesses' => 8, 'balanceMaxShift' => 1, 'balanceCooldown' => 3, 'timeout' => 320];
        $horizon = config('horizon');
        $this->assertEquals(['chatbot' => $chatbot, 'chatblast' => $chatblast], $horizon['defaults']);
        $this->assertSame(['*' => ['chatbot' => [], 'chatblast' => []]], $horizon['environments']);
        $this->assertSame([false, 64, 'default', ['redis:default' => 60]], [$horizon['fast_termination'], $horizon['memory_limit'], $horizon['use'], $horizon['waits']]);
        $this->assertSame(['name', 'domain', 'path', 'use', 'prefix', 'middleware', 'waits', 'trim', 'silenced', 'silenced_tags', 'metrics', 'fast_termination', 'memory_limit',
            'defaults', 'environments', 'watch'], array_keys($horizon));
        $this->assertSame(['chatbot', 'chatblast'], array_keys($this->deployed('production')));
    }

    /** @dataProvider states */
    public function test_S_329_1_3_every_dispatch_path_keeps_its_queue(?string $state): void
    {
        $this->scaling($state);
        Queue::fake([EncodeOrder::class, RunEncodeAstra::class, RunSpotAstra::class, RunNightAstraRow::class, \App\Jobs\ResumeChatbotAi::class]);
        [$encode, $astra] = $state === 'on' ? ['redis-encode', 'redis-encode'] : ['database', null];
        $hook = app(FlowHook::class);
        $last = fn (string $job) => [Queue::pushed($job)->last()->connection, Queue::pushed($job)->last()->queue];

        // The legacy Encode order step, and a live and a shadow Sheet step.
        $this->go($this->graph(['n2' => ['encode_order', $this->uploadConfig(['on_failure' => 'continue'])], 'n3' => ['end']], [['n1', 'next', 'n2'], ['n2', 'next', 'n3']]));
        $this->assertSame([$encode, 'encode-live'], $last(EncodeOrder::class), 'the legacy Encode order step');
        $this->configurePage('live');
        $run = new FlowRun(5, $this->uploadGraph(), self::PAGE, self::PAGE_ID, [], $this->fields(), 13, 'order po', 'Ana Cruz', '2026-10-23 10:15');
        $hook->live($run, self::ORDERS, 'All Orders', $this->orderRow());
        $this->assertSame([$encode, 'encode-live'], $last(EncodeOrder::class), 'the live Sheet step');
        $hook->shadow($run, self::ORDERS, 'All Orders', $this->orderRow(), "'All Orders'!A5:I5");
        $this->assertSame([$encode, 'encode'], $last(EncodeOrder::class), 'the shadow Sheet step');

        // The import.
        \App\Models\AppSetting::set(ImportShadow::SWITCH, 'on');
        $made = $this->existing();
        app(ImportShadow::class)->created($this->orderRow(), $made, self::ORDERS, 77);
        $this->assertSame([$encode, 'encode'], $last(EncodeOrder::class), 'the import');
        $this->assertSame('import', OrderEncode::find(Queue::pushed(EncodeOrder::class)->last()->orderEncodeId)->mode);

        // The Encode order box on an uploaded row, then its Astra.
        $this->astra();
        $o = $this->uploaded();
        EncodeOrder::dispatch($o->id, true); // as FlowEncode::start does
        $this->assertSame([$encode, 'encode-live'], $last(EncodeOrder::class), 'the Encode order box');
        $o->update(['status' => 'done', 'outputs' => ['final' => 'Barangay', 'proceed' => false]]);
        app(FlowEncode::class)->afterEncode($o->fresh());
        $this->assertSame([$astra, 'astra-live'], $last(RunEncodeAstra::class), 'the Astra of the Encode order box');

        // Astra on the spot, and the night run.
        $this->heldOrder([], 7002);
        $this->assertSame([$astra, 'astra-live'], $last(RunSpotAstra::class), 'Astra on the spot');
        RunNightAstraRow::dispatch(1);
        $this->assertSame([$astra, 'astra'], $last(RunNightAstraRow::class), 'the night run');
    }

    // ── S-329.2 On ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_S_329_2_1_on_the_four_jobs_move_together_to_the_new_connection_each_on_its_own_queue(): void
    {
        $this->scaling('on');

        foreach (self::jobs() as $what => [$job, $queue]) $this->assertSame(['redis-encode', $queue], [$job->connection, $job->queue], $what);
        // " On " from a hand-edited env is on too, and on is never without its workers.
        $this->scaling(' On ');
        $this->assertSame('redis-encode', (new RunNightAstraRow(1))->connection);
        $this->assertServed();
        $this->assertSame(['driver' => 'redis', 'connection' => 'default', 'queue' => 'encode', 'block_for' => 5, 'after_commit' => true],
            array_diff_key(config('queue.connections.redis-encode'), ['retry_after' => 1]), 'the existing Redis server; a push waits for the open transaction, as a database job does');
        // The check before switching on: standby has the same workers while new jobs still go to the database queue.
        $on = $this->deployed('order-encode');
        $this->scaling('standby');
        $this->assertEquals($on, $this->deployed('order-encode'));
        $this->assertSame('database', (new EncodeOrder(1, true))->connection);
        // config:cache writes the config with var_export.
        foreach (['horizon', 'queue'] as $file) $this->assertEquals(config($file), eval('return ' . var_export(config($file), true) . ';'), $file);
    }

    /** Every job's connection and queue has exactly one pool with at least one worker. */
    private function assertServed(): void
    {
        $pools = $this->deployed('order-encode');
        foreach (self::jobs() as $what => [$job]) {
            $serving = collect($pools)->filter(fn ($o) => $o->connection === $job->connection && in_array($job->queue, explode(',', $o->queue), true));
            $this->assertCount(1, $serving, $what);
            $this->assertGreaterThanOrEqual(1, $serving->first()->minProcesses, $what);
        }
    }

    public function test_S_329_2_2_live_and_bulk_have_their_own_pools_live_scales_and_bulk_stays_fixed(): void
    {
        $this->scaling('on');
        $pools = $this->deployed('order-encode');
        $this->assertSame(['encode-live' => ['encode-live', 2, 6], 'encode-bulk' => ['encode', 1, 1], 'astra-live' => ['astra-live', 2, 4], 'astra-bulk' => ['astra', 2, 2]],
            array_map(fn ($o) => [$o->queue, $o->minProcesses, $o->maxProcesses], $pools), 'one queue per pool: no pool can take another pool\'s jobs');
        // Horizon counts a pool's running workers by its name ("supervisor=host:encode"): no name may start another one.
        foreach (array_keys($pools) as $a) foreach (array_keys($pools) as $b) $this->assertFalse($a !== $b && str_starts_with($b, $a), "{$a} / {$b}");

        // Horizon's own scaler, with workers that the test controls.
        foreach ($pools as $name => $options) {
            [$min, $max] = [$options->minProcesses, $options->maxProcesses];
            $sim = $this->simulate($options);
            $seen = $sim(200, 12);
            $this->assertSame($max, $sim->active(), "{$name}: a backlog grows it to its maximum");
            $this->assertLessThanOrEqual($max, $seen, "{$name}: and never past it");
            $sim(0, 12);
            if ($min === $max) {
                $this->assertSame([$max, $max], [$sim->active(), $sim->running()], "{$name}: fixed, whatever the backlog");
                continue;
            }
            // A worker that was told to stop finishes its job first. Horizon counts it, but a new backlog may still pass the
            // maximum by as many as are finishing: at most one step (balanceMaxShift). A seeded search of bursts, quiet
            // seconds and workers that end at any moment finds the most that ran at one time.
            mt_srand(329);
            $most = 0;
            for ($i = 0; $i < 3000; $i++) {
                $most = max($most, $sim(mt_rand(0, 2) === 0 ? 20 : 0, mt_rand(1, 3)));
                for ($n = mt_rand(0, 2); $n > 0; $n--) $sim->finish(1);
            }
            $this->assertGreaterThan($max, $most, "{$name}: it does pass the maximum for a moment");
            $this->assertLessThanOrEqual($max + $options->balanceMaxShift, $most, "{$name}: by one step at most");
            for ($i = 0; $i < 12; $i++) {
                $sim(0, 1);
                $sim->finish();
            }
            $this->assertSame([$min, $min], [$sim->active(), $sim->running()], "{$name}: back to its minimum when idle");
        }
    }

    /** Horizon's Supervisor and AutoScaler for the pool; its workers are fakes that keep "running" their job until finish(). */
    private function simulate(SupervisorOptions $options): object
    {
        $this->mock(HorizonCommandQueue::class)->shouldIgnoreMissing();
        $ready = new \ArrayObject([0]);
        $queue = new class($ready) {
            public function __construct(private \ArrayObject $ready) {}
            public function connection($name = null) { return $this; }
            public function readyNow($queue) { return $this->ready[0]; }
        };
        $factory = \Mockery::mock(QueueFactory::class);
        $factory->shouldReceive('connection')->andReturn($queue);
        $metrics = \Mockery::mock(MetricsRepository::class);
        $metrics->shouldReceive('runtimeForQueue')->andReturn(4700);

        return new class(new Supervisor($options), new AutoScaler($factory, $metrics), $ready, $options) {
            private ProcessPool $pool;

            public function __construct(private Supervisor $supervisor, private AutoScaler $scaler, private \ArrayObject $ready, SupervisorOptions $options)
            {
                $this->pool = new class($options) extends ProcessPool {
                    protected function createProcess()
                    {
                        return new class(new \stdClass()) extends WorkerProcess {
                            public bool $alive = true;
                            public function terminate() {}
                            public function stop() { $this->alive = false; }
                            public function isRunning() { return $this->alive; }
                        };
                    }
                };
                $this->supervisor->processPools = collect([$this->pool]);
                $this->supervisor->scale((int) floor(($options->minProcesses + $options->maxProcesses) / 2)); // as horizon:supervisor starts
            }

            /** $ready waiting jobs for $ticks scalings; returns the most workers that ran at one time (the ones finishing included). */
            public function __invoke(int $ready, int $ticks): int
            {
                $this->ready[0] = $ready;
                $most = $this->running();
                for ($i = 0; $i < $ticks; $i++) {
                    $this->scaler->scale($this->supervisor);
                    $most = max($most, $this->running());
                }

                return $most;
            }

            public function active(): int { return $this->pool->count(); }

            public function running(): int { return $this->pool->count() + count($this->pool->terminatingProcesses); }

            /** The workers that were told to stop finish their job and exit. */
            public function finish(int $count = PHP_INT_MAX): void
            {
                foreach (array_slice($this->pool->terminatingProcesses, 0, $count) as $p) $p['process']->stop();
                $this->pool->pruneTerminatingProcesses();
            }
        };
    }

    public function test_S_329_2_3_job_timeout_below_worker_timeout_below_retry_after(): void
    {
        $this->scaling('on');
        $pools = $this->deployed('order-encode');
        $retry = (int) config('queue.connections.redis-encode.retry_after');

        foreach (self::jobs() as $what => [$job, $queue]) {
            $pool = collect($pools)->first(fn ($o) => $o->queue === $queue);
            $this->assertLessThan($pool->timeout, $job->timeout, "{$what}: the pool stops a worker only after the job's own timeout");
            $this->assertLessThan($retry, $pool->timeout, "{$what}: a running job is never given to a second worker");
            $this->assertGreaterThanOrEqual($job->tries, $pool->maxTries, "{$what}: the job's own tries decide");
        }
        // Room to spare, and a job that comes back after its worker was killed finds the dead worker's locks expired.
        $this->assertGreaterThanOrEqual(max(array_map(fn ($o) => $o->timeout, $pools)) + 120, $retry);
        $this->assertGreaterThan(Runner::CUSTOMER_LOCK_SECONDS, $retry);
        $this->assertGreaterThan(RowLock::SECONDS, $retry);
        $this->assertGreaterThan((int) config('queue.connections.redis-encode.block_for'), (int) config('database.redis.default.read_write_timeout'));
        // As today, on every connection: the jobs' own timeout, tries and backoff.
        $this->assertSame([[600, 2, 60], [600, 2, 60], [540, 1, null], [540, 3, null], [540, 3, null]],
            array_values(array_map(fn ($j) => [$j[0]->timeout, $j[0]->tries, method_exists($j[0], 'backoff') ? $j[0]->backoff() : ($j[0]->backoff ?? null)], self::jobs())));
        // The reference conf of this master waits longer than its longest pool before Supervisor may kill it.
        $conf = file_get_contents(base_path('deploy/supervisor/likha-horizon-encode.conf'));
        $this->assertMatchesRegularExpression('/^command=php \S+artisan encode:horizon$/m', $conf);
        $this->assertSame(1, preg_match('/^stopwaitsecs=(\d+)$/m', $conf, $m));
        $this->assertGreaterThan(max(array_map(fn ($o) => $o->timeout, $pools)), (int) $m[1]);
        $this->assertDoesNotMatchRegularExpression('/^(stop|kill)asgroup/m', $conf, 'a stop signals the master, which lets its workers finish');
    }

    /** @return array<string, array{0: array<string, string>, 1: array<string, array{0: int, 1: int}>}> */
    public static function limits(): array
    {
        $default = ['encode-live' => [2, 6], 'encode-bulk' => [1, 1], 'astra-live' => [2, 4], 'astra-bulk' => [2, 2]];

        return [
            'valid' => [['ENCODE_LIVE_MIN' => '3', 'ENCODE_LIVE_MAX' => '9', 'ENCODE_BULK_WORKERS' => '2', 'ASTRA_LIVE_MIN' => '1', 'ASTRA_LIVE_MAX' => '5', 'ASTRA_BULK_WORKERS' => '3'],
                ['encode-live' => [3, 9], 'encode-bulk' => [2, 2], 'astra-live' => [1, 5], 'astra-bulk' => [3, 3]]],
            'only a maximum' => [['ENCODE_LIVE_MAX' => '8'], ['encode-live' => [2, 8]] + $default],
            'equal' => [['ASTRA_LIVE_MIN' => '3', 'ASTRA_LIVE_MAX' => '3'], ['astra-live' => [3, 3]] + $default],
            'not a number' => [['ENCODE_LIVE_MIN' => 'two', 'ENCODE_LIVE_MAX' => '6x', 'ENCODE_BULK_WORKERS' => 'abc', 'ASTRA_BULK_WORKERS' => '2.5'], $default],
            'zero' => [['ENCODE_LIVE_MIN' => '0', 'ENCODE_LIVE_MAX' => '0', 'ENCODE_BULK_WORKERS' => '0', 'ASTRA_LIVE_MIN' => '0', 'ASTRA_LIVE_MAX' => '0', 'ASTRA_BULK_WORKERS' => '0'], $default],
            'below zero' => [['ENCODE_LIVE_MAX' => '-4', 'ASTRA_LIVE_MIN' => '-1', 'ASTRA_BULK_WORKERS' => '-2'], $default],
            'empty' => [['ENCODE_LIVE_MAX' => '', 'ASTRA_BULK_WORKERS' => ' '], $default],
            'a maximum below the minimum' => [['ENCODE_LIVE_MIN' => '5', 'ENCODE_LIVE_MAX' => '3'], $default],
            'a minimum above the default maximum' => [['ASTRA_LIVE_MIN' => '7'], $default],
            'past the hard limit' => [['ENCODE_LIVE_MIN' => '500', 'ENCODE_LIVE_MAX' => '1000', 'ENCODE_BULK_WORKERS' => '1000', 'ASTRA_LIVE_MAX' => '1000', 'ASTRA_BULK_WORKERS' => '1000'],
                ['encode-live' => [12, 12], 'encode-bulk' => [4, 4], 'astra-live' => [2, 8], 'astra-bulk' => [4, 4]]],
            'too big for a number' => [['ENCODE_LIVE_MAX' => '99999999999999999999'], $default],
        ];
    }

    /** @dataProvider limits */
    public function test_S_329_2_4_invalid_limits_fall_back_and_the_total_is_capped(array $env, array $expected): void
    {
        $this->scaling('on', $env);

        $pools = $this->deployed('order-encode');
        $this->assertEquals($expected, array_map(fn ($o) => [$o->minProcesses, $o->maxProcesses], $pools));
        $this->assertLessThanOrEqual(28, array_sum(array_map(fn ($o) => $o->maxProcesses, $pools)), 'the hard limit of all four pools together');
        $this->assertServed();
    }

    public function test_S_329_2_5_the_chatbot_and_chatblast_are_the_same_on_and_off(): void
    {
        $read = function (?string $state) {
            $this->scaling($state);
            $queue = require base_path('config/queue.php');
            $horizon = config('horizon');

            return ['defaults' => $horizon['defaults'], '*' => $horizon['environments']['*'], 'rest' => array_diff_key($horizon, ['environments' => 1]),
                'deployed' => $this->deployed('production'), 'connection' => $queue['connections']['redis'], 'database' => $queue['connections']['database'],
                'chatbot' => $queue['chatbot_connection'], 'chatblast' => $queue['chatblast_connection'], 'default' => $queue['default']];
        };
        $off = $read(null);
        $this->assertSame(['chatbot', 'chatblast'], array_keys($off['deployed']));
        $this->assertSame(400, $off['connection']['retry_after']);

        foreach (['standby', 'on'] as $state) {
            $this->assertEquals($off, $read($state), $state);
            // The second master starts only its own four pools: no second set of chatbot or chatblast workers.
            $this->assertSame(['encode-live', 'encode-bulk', 'astra-live', 'astra-bulk'], array_keys($this->deployed('order-encode')), $state);
        }
    }

    // ── S-329.4 Changing over ─────────────────────────────────────────────────────────────────────────────────────

    /** The real queue worker on sqlite. "redis-encode" is stood in for by its own table: no Redis server in the test. */
    private function realQueues(): void
    {
        if (!Schema::hasTable('jobs')) Artisan::call('migrate', ['--path' => ['database/migrations/0001_01_01_000002_create_jobs_table.php']]);
        if (!Schema::hasTable('redis_jobs')) {
            Schema::create('redis_jobs', function ($t) {
                $t->bigIncrements('id');
                $t->string('queue')->index();
                $t->longText('payload');
                $t->unsignedTinyInteger('attempts');
                $t->unsignedInteger('reserved_at')->nullable();
                $t->unsignedInteger('available_at');
                $t->unsignedInteger('created_at');
            });
        }
        Queue::swap(app()->make('queue')); // the fake of setUp is not used here
        $this->app->forgetInstance('queue');
        Queue::clearResolvedInstance('queue');
        config(['queue.default' => 'database']);
    }

    private function standIn(): void
    {
        config(['queue.connections.redis-encode' => ['driver' => 'database', 'table' => 'redis_jobs', 'queue' => 'encode', 'retry_after' => 900, 'after_commit' => true]]);
    }

    private function work(string $connection, string $queues): void
    {
        Artisan::call('queue:work', ['connection' => $connection, '--queue' => $queues, '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);
    }

    /** @return array<string, array{0: ?string, 1: ?string, 2: string, 3: string}> */
    public static function switches(): array
    {
        return ['off to on' => [null, 'on', 'jobs', 'database'], 'on to off' => ['on', null, 'redis_jobs', 'redis-encode'], 'on to standby (the drain)' => ['on', 'standby', 'redis_jobs', 'redis-encode']];
    }

    /** @dataProvider switches */
    public function test_S_329_4_1_a_job_queued_before_the_switch_still_runs_after_it(?string $before, ?string $after, string $table, string $connection): void
    {
        $this->realQueues();
        $this->astra(fix: true);
        $this->scaling($before);
        $this->standIn();
        $live = OrderEncode::create(['page' => self::PAGE, 'psid' => 7010, 'flow_id' => 5, 'run_id' => 'aa11bb22', 'spreadsheet_id' => 'flow-node', 'tab' => 'All Orders', 'row_number' => null,
            'mode' => 'live', 'status' => 'queued', 'input' => ['row' => $this->withCxd($this->details()), 'node' => 'n2', 'page_id' => self::PAGE_ID]]);
        $bulk = OrderEncode::create(['page' => self::PAGE, 'spreadsheet_id' => self::ORDERS, 'tab' => 'All Orders', 'row_number' => 901, 'mode' => 'import', 'status' => 'queued',
            'input' => ['source' => 'import', 'row' => $this->withCxd($this->details())]]);
        $box = $this->uploaded();
        $box->update(['status' => 'done', 'input' => array_merge($box->input, ['encode' => ['node' => 'n5', 'astra' => true, 'astra_queued' => now()->toDateTimeString()]])]);
        EncodeOrder::dispatch($live->id, true);
        EncodeOrder::dispatch($bulk->id);
        RunEncodeAstra::dispatch($box->id);
        $this->assertSame(['astra-live' => 1, 'encode' => 1, 'encode-live' => 1], DB::table($table)->selectRaw('queue, count(*) as n')->groupBy('queue')->pluck('n', 'queue')->map(fn ($n) => (int) $n)->sortKeys()->all());

        $this->scaling($after);
        $this->standIn();
        $this->work($connection, 'encode-live,encode');
        $this->work($connection, 'astra-live,astra');

        $this->assertSame(['done', 'done', 'fixed'], [$live->fresh()->status, $bulk->fresh()->status, $box->fresh()->input['astra']['status']]);
        $this->assertSame([0, 0, 0], [DB::table('jobs')->count(), DB::table('redis_jobs')->count(), DB::table('failed_jobs')->count()]);
        // A job queued after the switch goes to the new side only.
        EncodeOrder::dispatch($live->id, true);
        $this->assertSame($after === 'on' ? [0, 1] : [1, 0], [DB::table('jobs')->count(), DB::table('redis_jobs')->count()]);
    }

    public function test_S_329_4_1_a_released_or_repeated_job_stays_on_its_own_connection(): void
    {
        $this->realQueues();
        $this->scaling(null);
        $this->standIn();
        $this->astra(fix: true);
        $o = $this->heldOrder([], 7011); // queues its Astra on the database
        $this->assertSame(1, DB::table('jobs')->where('queue', 'astra-live')->count());
        $this->scaling('on');
        $this->standIn();
        $lock = \Illuminate\Support\Facades\Cache::lock(RowLock::key((int) $o->macro_output_id), 60);
        $this->assertTrue($lock->get()); // the row is busy: the job releases itself for 60 s
        $this->work('database', 'astra-live,astra');

        $this->assertSame([1, 0], [DB::table('jobs')->where('queue', 'astra-live')->count(), DB::table('redis_jobs')->count()], 'the old worker keeps its own job');
        $lock->release();
    }

    /** @return array<string, array{0: ?string, 1: string}> */
    public static function healthStates(): array
    {
        return ['off' => [null, 'database'], 'standby' => ['standby', 'database'], 'on' => ['on', 'redis-encode']];
    }

    /** @dataProvider healthStates */
    public function test_S_329_4_2_the_health_page_reads_the_connection_the_encode_jobs_use(?string $state, string $connection): void
    {
        $this->scaling($state);
        config(['queue.default' => 'database', 'queue.chatbot_connection' => 'redis']);
        $health = new class extends BotHealth {
            public array $read = [];
            protected function queueSize(string $connection, string $queue): int { $this->read[$queue] = $connection; return 3; }
            public function sizes(): array { return $this->queue(); }
        };

        $this->assertSame(['chatbot-high' => 3, 'chatbot' => 3, 'encode' => 3], $health->sizes()['queues']);
        $this->assertSame(['chatbot-high' => 'redis', 'chatbot' => 'redis', 'encode' => $connection], $health->read);
    }

    /** @return array<string, array{0: ?string, 1: bool}> */
    public static function snapshotStates(): array
    {
        return ['off' => [null, false], 'standby' => ['standby', true], 'on' => ['on', true]];
    }

    /** @dataProvider snapshotStates */
    public function test_S_329_4_2_the_horizon_metrics_snapshot_also_runs_while_the_pools_do(?string $state, bool $runs): void
    {
        $this->scaling($state);
        config(['queue.chatbot_connection' => 'database', 'queue.chatblast_connection' => 'database']);
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'horizon:snapshot'));

        $this->assertNotNull($event);
        $this->assertSame($runs, $event->filtersPass($this->app));
    }

    public function test_S_329_4_2_the_encode_horizon_starts_only_its_own_environment_and_never_when_off(): void
    {
        $started = new \ArrayObject();
        app(\Illuminate\Contracts\Console\Kernel::class)->registerCommand(new class($started) extends Command {
            protected $signature = 'horizon {--environment=}';
            public function __construct(private \ArrayObject $started) { parent::__construct(); }
            public function handle(): int { $this->started[] = $this->option('environment'); return 0; }
        });

        $this->scaling(null);
        $this->assertSame(1, Artisan::call('encode:horizon'));
        $this->assertStringContainsString('ENCODE_SCALING is off', Artisan::output());
        $this->assertCount(0, $started, 'with the switch off the environment would match "*" and start a second set of chatbot workers');

        foreach (['standby', 'on'] as $state) {
            $this->scaling($state);
            $this->assertSame(0, Artisan::call('encode:horizon'), $state);
        }
        $this->assertSame(['order-encode', 'order-encode'], $started->getArrayCopy());
        $this->assertSame(EncodeScaling::ENVIRONMENT, 'order-encode');
    }
}
