<?php

namespace Tests\Feature\OwnerPrivate;

use App\Services\OwnerPrivate\SummaryDays;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

/**
 * Spec 326, S-326.3: while a range is not ready the endpoint says so (202 "calculating") and the page shows
 * "Calculating…" and asks again until the numbers are there, without a reload; a server error or a timeout shows an
 * error line with "Try again", never "No data for selected date"; a range with truly no orders still shows it.
 * The page's own load() runs in node (tests/js/private-load.cjs) on a real render of /owner/private.
 */
class SummaryLoadingTest extends SummaryDaysTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
    }

    /** Runs the page's load() in node against the answers; returns the state after each step. */
    private function page(array $answers, array $steps): array
    {
        $probe = new Process(['node', '--version']);
        $probe->run();
        if (!$probe->isSuccessful()) $this->markTestSkipped('node not found');

        $this->actingAs(\App\Models\User::where('email', 'ceo-view@example.test')->first() ?? $this->user('CEO', 'ceo-view@example.test'));
        $file = tempnam(sys_get_temp_dir(), 'opl');
        file_put_contents($file, $this->get('/owner/private')->assertOk()->getContent());
        try {
            $p = new Process(['node', base_path('tests/js/private-load.cjs'), $file]);
            $p->setInput(json_encode(['answers' => $answers, 'steps' => $steps], JSON_THROW_ON_ERROR));
            $p->run();
            $this->assertTrue($p->isSuccessful(), 'node: ' . trim($p->getErrorOutput()));

            return json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            @unlink($file);
        }
    }

    private function html(): string
    {
        $this->actingAs(\App\Models\User::where('email', 'ceo-view@example.test')->first() ?? $this->user('CEO', 'ceo-view@example.test'));

        return $this->get('/owner/private')->assertOk()->getContent();
    }

    public function test_S_326_3_1_a_range_not_ready_answers_calculating_and_the_warm_fills_it(): void
    {
        config(['owner_private.inline_seconds' => 0]);   // nothing is computed on the request
        $this->seedDataset();
        [$role, $query] = self::views()['ceo-7'];

        $res = $this->summary($role, $query + ['async' => 1])->assertStatus(202);
        $this->assertSame('calculating', $res->json('status'));
        $this->assertGreaterThan(0, $res->json('total'));
        $this->assertLessThan($res->json('total'), $res->json('ready'));
        $this->assertArrayHasKey('2026-11-22|2026-11-28', SummaryDays::wanted(), 'the range is asked of the background warm');

        $this->artisan('owner-private:warm')->assertSuccessful();

        $done = $this->summary($role, $query + ['async' => 1])->assertOk();
        $this->assertEquals(self::fixture('ceo-7'), self::normal($done->json()));
        // A caller that does not ask for async has the same time (since spec 334): no rows while a day is missing, and
        // the numbers in one answer when the time is enough.
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertSame(503, $this->summary('CEO', self::views()['ceo-30'][1])->getStatusCode());
        config(['owner_private.inline_seconds' => 600]);
        $this->assertEquals(self::fixture('ceo-30'), self::normal($this->summary('CEO', self::views()['ceo-30'][1])->assertOk()->json()));
    }

    public function test_S_326_3_1_the_warm_runs_every_minute_one_at_a_time_and_skips_a_range_being_computed(): void
    {
        config(['owner_private.inline_seconds' => 0]);
        $this->seedDataset();
        [$role, $query] = self::views()['ceo-7'];
        $this->summary($role, $query + ['async' => 1])->assertStatus(202);

        // A second run while one is going: it skips and computes nothing.
        $held = \Illuminate\Support\Facades\Cache::lock(\App\Console\Commands\OwnerPrivateWarm::LOCK, 60);
        $this->assertTrue($held->get());
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('owner-private:warm'));
        $this->summary($role, $query + ['async' => 1])->assertStatus(202);
        $held->release();

        // A range an open is computing (its lock held): the warm leaves it for the next run.
        $range = SummaryDays::lock('2026-11-22|2026-11-28');
        $this->assertTrue($range->get());
        \Illuminate\Support\Facades\Artisan::call('owner-private:warm');
        $this->assertStringContainsString('2026-11-22|2026-11-28: busy', \Illuminate\Support\Facades\Artisan::output());
        $range->release();
        $this->artisan('owner-private:warm')->assertSuccessful();
        $this->summary($role, $query + ['async' => 1])->assertOk();

        \Illuminate\Support\Facades\Artisan::call('schedule:list');   // loads routes/console.php
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'owner-private:warm'));
        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(15, $event->expiresAt);
        $this->assertTrue($event->onOneServer);
        $this->assertTrue($event->runInBackground);
    }

    public function test_S_326_3_1_the_page_shows_calculating_asks_again_and_fills_in_without_a_reload(): void
    {
        $row = ['page_name' => 'Pahina Alpha', 'page_key' => 'pahina alpha', 'item_name' => '1 x Zorblat Lamp', 'orders' => 3];
        $out = $this->page([
            ['status' => 202, 'body' => ['status' => 'calculating', 'ready' => 4, 'total' => 10]],
            ['status' => 202, 'body' => ['status' => 'calculating', 'ready' => 9, 'total' => 10]],
            ['status' => 200, 'body' => ['rows' => [$row], 'is_single_date' => false, 'range_days' => 30]],
        ], ['load', 'timers', 'timers']);

        [$first, , $second, , $last] = $out;
        $this->assertTrue($first['calculating']);
        $this->assertSame(0, $first['rows']);
        $this->assertSame('', $first['loadError']);
        $this->assertStringContainsString('40% ready', $first['progress']);
        $this->assertStringContainsString('async=1', $first['lastUrl']);
        $this->assertSame([3000], $first['timers'], 'it asks again in 3 s');
        $this->assertStringContainsString('90% ready', $second['progress']);
        $this->assertFalse($last['calculating']);
        $this->assertSame(1, $last['rows'], 'the numbers fill in');
        $this->assertSame(3, $last['fetches']);
        $this->assertSame([], $last['timers'], 'no more asking once ready');
        $this->assertFalse($last['reloaded'], 'without a reload');

        // The markup: "Calculating…" while calculating; "No data" only when not calculating and without an error.
        $html = $this->html();
        $this->assertStringContainsString('<template x-if="calculating">', $html);
        $this->assertStringContainsString('Calculating…', $html);
        $this->assertStringContainsString('x-text="calcProgress()"', $html);
        $this->assertStringContainsString('<template x-if="rows.length === 0 && !loading && !calculating && !loadError">', $html);
    }

    public function test_S_326_3_1_a_newer_load_stops_the_old_one_asking(): void
    {
        $out = $this->page([
            ['status' => 202, 'body' => ['status' => 'calculating', 'ready' => 1, 'total' => 10]],
            ['status' => 200, 'body' => ['rows' => []]],
        ], ['load', 'load', 'timers']);

        $this->assertSame(2, $out[1]['fetches']);
        $this->assertFalse($out[1]['calculating']);
        $this->assertSame(2, end($out)['fetches'], 'the first load\'s poll does not ask again');
    }

    public function test_S_326_3_2_a_server_error_or_a_timeout_shows_try_again_never_no_data(): void
    {
        $answers = [
            'nginx 504 (an HTML page)' => ['status' => 504, 'raw' => '<html><body>504 Gateway Time-out</body></html>'],
            'server error'             => ['status' => 500, 'body' => ['message' => 'Server Error']],
            'network'                  => ['reject' => true],
            'bad answer on 200'        => ['status' => 200, 'raw' => '<html>'],
        ];
        foreach ($answers as $what => $answer) {
            $row = ['page_name' => 'Pahina Alpha', 'page_key' => 'pahina alpha', 'orders' => 3];
            [$failed, $retried] = $this->page([$answer, ['status' => 200, 'body' => ['rows' => [$row]]]], ['load', 'retry']);
            $this->assertNotSame('', $failed['loadError'], $what);
            $this->assertFalse($failed['calculating'], $what);
            $this->assertSame(0, $failed['rows'], $what);
            $this->assertSame([], $failed['timers'], "$what: no endless asking");
            if (isset($answer['status']) && $answer['status'] >= 500) $this->assertStringContainsString((string) $answer['status'], $failed['loadError'], $what);
            $this->assertSame('', $retried['loadError'], "$what: Try again loads again");
            $this->assertSame(1, $retried['rows'], $what);
        }

        $html = $this->html();
        $this->assertStringContainsString('<template x-if="loadError">', $html);
        $this->assertStringContainsString('@click="retryLoad()"', $html);
        $this->assertStringContainsString('Try again', $html);
        $this->assertStringContainsString('!calculating && !loadError">', $html, 'the No data row is not the error row');
    }

    public function test_S_326_3_2_a_failing_day_is_a_server_error_not_an_empty_answer(): void
    {
        $this->seedDataset();
        Schema::drop('ads_manager_reports');   // the ad spend read fails, as a timeout or a lost table would

        $this->withoutExceptionHandling();
        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->summary('CEO', self::views()['ceo-7'][1] + ['async' => 1]);
    }

    public function test_S_326_3_3_a_range_with_truly_no_orders_still_shows_no_data(): void
    {
        // No orders anywhere: the answer is ready at once (not "calculating") and has no rows.
        $res = $this->summary('CEO', ['start_date' => '2026-11-01', 'end_date' => '2026-11-07', 'async' => 1])->assertOk();
        $this->assertSame([], $res->json('rows'));

        [$state] = $this->page([['status' => 200, 'body' => ['rows' => [], 'is_single_date' => false, 'range_days' => 7]]], ['load']);
        $this->assertFalse($state['calculating']);
        $this->assertSame('', $state['loadError']);
        $this->assertSame(0, $state['rows']);
        $this->assertFalse($state['loading']);
        $this->assertStringContainsString('No data for selected date.', $this->html());
    }
}
