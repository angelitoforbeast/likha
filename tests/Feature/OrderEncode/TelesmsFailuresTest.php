<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\SendOrderToTelesms;
use App\Models\MacroOutput;
use App\Services\OrderEncode\TelesmsOrders;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec 314: ang mga pagpalya ng TeleSMS (retry, pause, pagtanggi) nang walang nawawalang order at walang pinapabagal na order. */
class TelesmsFailuresTest extends TelesmsTestCase
{
    public static function outages(): array
    {
        return ['408' => [408], '429' => [429], '500' => [500], '503' => [503], 'timeout' => [0], '404 (endpoint not live yet)' => [404]];
    }

    #[DataProvider('outages')]
    public function test_s_314_3_1_an_outage_retries_with_backoff_and_lands_later(int $status): void
    {
        $this->answers = [[$status, ['message' => 'down']], [202, ['status' => 'accepted']]];
        $row = $this->newOrder();
        $job = Queue::pushed(SendOrderToTelesms::class)->first();

        $job->withFakeQueueInteractions()->handle(app(TelesmsOrders::class));

        $job->assertReleased(30);
        $this->assertSame('queued', $this->state($row));
        $this->assertSame([30, 60, 120, 300, 600, 900, 1800], $job->backoff());
        // 6 oras mula sa pagkagawa ng row (10:20:00), hindi mula sa subok
        $this->assertSame('2026-10-23 16:20:00', Carbon::instance($job->retryUntil())->setTimezone('Asia/Manila')->format('Y-m-d H:i:s'));

        $job->withFakeQueueInteractions()->handle(app(TelesmsOrders::class)); // ang retry
        $this->assertSame('sent', $this->state($row));
        $this->assertCount(2, $this->posts());
    }

    public function test_s_314_3_1_the_backoff_grows_to_30_minutes_and_a_send_that_never_lands_gives_up(): void
    {
        $this->answers = [[503, []]];
        $row = $this->newOrder();
        $job = Queue::pushed(SendOrderToTelesms::class)->first();
        foreach ([1 => 30, 2 => 60, 3 => 120, 4 => 300, 5 => 600, 6 => 900, 7 => 1800, 12 => 1800] as $attempt => $delay) {
            $fake = new \Illuminate\Queue\Jobs\FakeJob();
            $fake->attempts = $attempt;
            $job->setJob($fake)->handle(app(TelesmsOrders::class));
            $this->assertSame($delay, $fake->releaseDelay, 'attempt ' . $attempt);
        }

        $job->failed(new \RuntimeException('retry window passed'));

        $this->assertSame('gave_up', $this->state($row));
    }

    /** A1: ang worker na nag-restart sa gitna ng backoff ay parehong oras pa rin ng retry ang binabasa (nasa payload), at gave_up pagkalampas. */
    public function test_s_314_3_1_a_worker_restart_mid_backoff_keeps_the_retry_window_and_still_gives_up(): void
    {
        Artisan::call('migrate', ['--path' => ['database/migrations/0001_01_01_000002_create_jobs_table.php']]);
        // Ang tunay na database queue (walang fake) para sa padalang ito.
        $this->app->forgetInstance('queue');
        Queue::clearResolvedInstance('queue');
        $this->answers = [[503, []]];
        $row = $this->newOrder();
        $this->assertSame(1, DB::table('jobs')->where('queue', 'default')->count());
        $payload = json_decode((string) DB::table('jobs')->value('payload'), true);
        $this->assertSame(Carbon::parse('2026-10-23 16:20:00', 'Asia/Manila')->getTimestamp(), $payload['retryUntil']);

        $work = fn () => Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'default', '--once' => true, '--sleep' => 0, '--tries' => 1]);
        $work(); // subok 1: 503, ibinalik nang may 30 segundo
        $this->assertCount(1, $this->posts());
        $this->assertSame('queued', $this->state($row));
        $this->assertSame(1, DB::table('jobs')->count());

        // Isang bagong worker (restart) pagkalipas ng 2 oras: subok pa rin (nasa oras), kahit --tries=1.
        $this->travel(2)->hours();
        $work();
        $this->assertCount(2, $this->posts());
        $this->assertSame('queued', $this->state($row));

        // Isa pang restart pagkalampas ng 16:20: walang tawag, failed() = gave_up.
        $this->travelTo(Carbon::parse('2026-10-23 16:21:00', 'Asia/Manila'));
        $work();
        $this->assertCount(2, $this->posts());
        $this->assertSame('gave_up', $this->state($row));
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_s_314_3_2_a_401_pauses_sending_queued_orders_wait_and_a_good_probe_resumes_them(): void
    {
        $this->answers = [[401, ['message' => 'bad key']]];
        $a = $this->newOrder();
        $this->sendJobs();
        $b = $this->newOrder(['FULL NAME' => 'Ben Reyes', 'PHONE NUMBER' => '9170000002']);

        $this->assertSame([], $this->sendJobs()); // walang throw, walang retry
        $this->assertCount(1, $this->posts()); // ang ikalawa ay naka-pause na, walang tawag
        $this->assertSame(['paused', 'paused'], [$this->state($a), $this->state($b)]);

        // Habang naka-pause: ang bantay ay walang ipinapadala.
        Artisan::call('telesms:orders-resume');
        $this->assertSame([], $this->sendJobs());
        $this->assertCount(1, $this->posts());

        // Naayos ang key at lumipas ang pause: isang probe (ang pinakaluma), saka ang lahat ng naka-pause.
        $this->answers = [[202, ['status' => 'accepted']]];
        $this->travel(TelesmsOrders::pauseMinutes() + 1)->minutes();
        Artisan::call('telesms:orders-resume');
        Queue::assertPushed(SendOrderToTelesms::class, fn (SendOrderToTelesms $j) => $j->probe && $j->rowId === (int) $a->id);
        $this->sendJobs();
        $this->sendJobs();

        $this->assertSame(['sent', 'sent'], [$this->state($a), $this->state($b)]);
        $this->assertCount(3, $this->posts());
        $this->assertSame(['likha-mo-' . $a->id, 'likha-mo-' . $b->id], [$this->posts()[1]->data()['external_id'], $this->posts()[2]->data()['external_id']]);
    }

    public function test_s_314_3_2_a_403_pause_that_outlasts_the_retry_window_gives_up_and_none_is_dropped_before(): void
    {
        $this->answers = [[403, []]];
        $row = $this->newOrder();
        $this->sendJobs();
        $this->assertSame('paused', $this->state($row));

        $this->travelTo(Carbon::parse('2026-10-23 16:19:00', 'Asia/Manila')); // 5 h 59 min: buhay pa
        $this->answers = [[403, []]];
        Artisan::call('telesms:orders-resume'); // probe: tinanggihan pa rin
        $this->sendJobs();
        $this->assertSame('paused', $this->state($row));

        $this->travelTo(Carbon::parse('2026-10-23 16:21:00', 'Asia/Manila'));
        Artisan::call('telesms:orders-resume');
        $this->assertSame('gave_up', $this->state($row));
    }

    public function test_s_314_3_2_a_long_pause_resumes_in_batches_until_none_is_left(): void
    {
        config(['telesms.order_feed.resume_batch' => 1]);
        $this->answers = [[401, []]];
        $rows = [$this->newOrder()];
        $this->sendJobs();
        foreach (['9170000002', '9170000003'] as $i => $phone) $rows[] = $this->newOrder(['FULL NAME' => 'Buyer ' . $i, 'PHONE NUMBER' => $phone]);
        $this->sendJobs();
        $this->assertSame(['paused', 'paused', 'paused'], array_map(fn ($r) => $this->state($r), $rows));

        $this->answers = [[202, ['status' => 'accepted']]];
        $this->travel(TelesmsOrders::pauseMinutes() + 1)->minutes();
        Artisan::call('telesms:orders-resume');
        for ($i = 0; $i < 4; $i++) $this->sendJobs(); // ang bawat tinanggap ay nagpapadala ng susunod na batch

        $this->assertSame(['sent', 'sent', 'sent'], array_map(fn ($r) => $this->state($r), $rows));
        $this->assertCount(4, $this->posts());
    }

    public function test_s_314_3_2_a_paused_send_from_days_ago_still_gives_up(): void
    {
        DB::table('macro_output_telesms')->insert(['macro_output_id' => 99, 'state' => 'paused', 'ts_date' => '2026-10-19', 'created_at' => '2026-10-19 09:00:00', 'updated_at' => '2026-10-19 09:30:00']);

        Artisan::call('telesms:orders-resume');

        $this->assertSame('gave_up', TelesmsOrders::state(99));
    }

    public static function refusals(): array
    {
        return [
            '422 with Laravel errors' => [422, ['message' => 'invalid', 'errors' => ['customer_phone' => ['bad'], 'ordered_at' => ['bad']]], 'failed:422:customer_phone,ordered_at'],
            '422 with a field list' => [422, ['fields' => ['shop_name', '<b>x</b>']], 'failed:422:shop_name,bxb'],
            '422 without fields' => [422, ['message' => 'nope'], 'failed:422'],
            '413' => [413, [], 'failed:413'],
            '400' => [400, [], 'failed:400'],
            'ignored: disabled' => [202, ['status' => 'ignored', 'reason' => 'disabled'], 'skipped:telesms_disabled'],
            '200 that is not the contract (e.g. an HTML page at a wrong URL)' => [200, ['ok' => true], 'failed:200_unexpected'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_s_314_3_3_a_refusal_is_not_retried_and_keeps_the_status_and_field_list(int $status, array $body, string $state): void
    {
        $this->answers = [[$status, $body]];
        $row = $this->newOrder();

        $this->assertSame([], $this->sendJobs()); // walang retry
        $this->assertSame($state, $this->state($row));
        $this->assertNull(DB::table('macro_output_telesms')->where('macro_output_id', $row->id)->value('sent_at'));
        $this->assertCount(1, $this->posts());
    }
}
