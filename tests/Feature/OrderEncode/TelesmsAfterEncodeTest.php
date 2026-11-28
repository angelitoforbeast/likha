<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\EncodeOrder;
use App\Jobs\RunEncodeAstra;
use App\Jobs\SendOrderToTelesms;
use App\Models\MacroOutput;
use App\Models\OrderEncode;
use App\Services\OrderEncode\FlowEncode;
use App\Services\OrderEncode\Runner;
use App\Services\OrderEncode\TelesmsOrders;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 319: an order made by the encode flow is posted to TeleSMS once its encode result is final (the encode, then Astra when
 * it runs), not when its row is made, with a backstop a few minutes after the row for a result that never comes. TeleSMS keeps
 * the first copy of an order, so the first POST has to carry the address the encode wrote.
 *
 * Send jobs are run only when due (no delay, or a delay already passed), the way a worker takes them: that is what shows the
 * production race, where the job ran before the encode had written PROVINCE.
 */
class TelesmsAfterEncodeTest extends TelesmsTestCase
{
    /** @var array<int, int> the jobs already run */
    private array $done = [];

    /** Start → n2 Upload to macro → n5 Encode order → n3 End (failed ports → n4 End). */
    private function encodeGraph(bool $astra = false, array $upload = []): array
    {
        return $this->graph(['n2' => ['upload_macro', $this->uploadConfig($upload)], 'n5' => ['encode_macro', ['astra' => $astra]], 'n3' => ['end'], 'n4' => ['end']],
            [['n1', 'next', 'n2'], ['n2', 'next', 'n5'], ['n2', 'failed', 'n4'], ['n5', 'next', 'n3'], ['n5', 'failed', 'n4']]);
    }

    /** Runs the send jobs that a worker would take now. @return int how many ran */
    private function dueSends(): int
    {
        $n = 0;
        do {
            $ran = 0;
            foreach (Queue::pushed(SendOrderToTelesms::class) as $job) {
                if (in_array(spl_object_id($job), $this->done, true)) continue;
                $at = $job->delay;
                if ($at instanceof \DateTimeInterface && $at->getTimestamp() > now()->getTimestamp()) continue;
                if (is_int($at) && $at > 0) continue; // a delay in seconds counts from the push; these tests never use it
                $this->done[] = spl_object_id($job);
                $job->withFakeQueueInteractions()->handle(app(TelesmsOrders::class));
                $ran++;
            }
            $n += $ran;
        } while ($ran > 0);

        return $n;
    }

    /** Runs the queued encode jobs; Astra (the Encode order step's own job) only when $astra. */
    private function encodeJobs(bool $astra = true): void
    {
        foreach (Queue::pushed(EncodeOrder::class) as $job) {
            if (in_array(spl_object_id($job), $this->done, true)) continue;
            $this->done[] = spl_object_id($job);
            $job->handle(app(Runner::class));
        }
        if (!$astra) return;
        foreach (Queue::pushed(RunEncodeAstra::class) as $job) {
            if (in_array(spl_object_id($job), $this->done, true)) continue;
            $this->done[] = spl_object_id($job);
            $job->handle(app(FlowEncode::class));
        }
    }

    /** A fake Astra that writes $columns on the row and answers $status (the real AiCheckerRowRunner around it). */
    private function astraWrites(array $columns, string $status = 'fixed', string $code = '✅'): void
    {
        $engine = new class($columns, $status, $code) extends \App\Services\AstraEncoder {
            public function __construct(private array $columns, private string $status, private string $code)
            {
            }

            public function processRow(int $id, array $maps, ?string $host = null): array
            {
                MacroOutput::whereKey($id)->update($this->columns);

                return ['status' => $this->status, 'final_code' => $this->code, 'all_filled' => true];
            }

            public function lastError(): ?array
            {
                return null;
            }
        };
        $this->app->instance(\App\Services\AiCheckerRowRunner::class, new class($engine) extends \App\Services\AiCheckerRowRunner {
            public function __construct(private object $fake)
            {
            }

            protected function engine(string $engine)
            {
                return $this->fake;
            }
        });
    }

    /** The body TeleSMS gets for the uploaded order once the encode wrote it (CXD: Blk 5 Lot 3, Bungad, Quezon City). */
    private function encodedBody(int $id, array $over = []): array
    {
        return array_merge([
            'external_id' => 'likha-mo-' . $id,
            'source' => 'likha',
            'shop_name' => 'Page Uno',
            'customer_name' => 'Ana Cruz',
            'customer_phone' => '9171234567',
            'cod_amount' => 998,
            'province' => 'METRO-MANILA',
            'city' => 'QUEZON-CITY',
            'barangay' => 'BUNGAD',
            'address' => 'Blk 5 Lot 3',
            'details' => ['PRICE' => '₱998'],
            'ordered_at' => '2026-10-23T10:15:00+08:00',
        ], $over);
    }

    private function heldEncode(): void
    {
        $this->gpt(['verify' => ['province_ok' => true, 'city_ok' => true, 'barangay_ok' => false]]);
        $this->fields()->set('CXD', $this->details('Nowhere'));
    }

    // S-319.1: posted only once the encode result is final, with the row as the encode left it.

    public function test_s_319_1_an_uploaded_row_is_posted_after_encode_order_with_the_province_the_encode_wrote(): void
    {
        $this->go($this->encodeGraph());
        $row = MacroOutput::sole();
        $this->assertSame('', trim((string) $row->PROVINCE)); // the row is made before the encode: no address yet

        $this->dueSends(); // a worker that takes the job at once: nothing may go before the encode result

        $this->travel(20)->seconds();
        $this->encodeJobs();
        $this->assertSame('METRO-MANILA', MacroOutput::sole()->PROVINCE);
        $this->dueSends();

        $this->assertCount(1, $this->posts());
        $this->assertSame($this->encodedBody((int) $row->id), $this->posts()[0]->data());
        $this->assertSame('sent', $this->state($row));
    }

    public function test_s_319_1_a_held_row_waits_for_astra_and_is_posted_with_the_province_astra_wrote(): void
    {
        $this->heldEncode();
        $this->astraWrites(['PROVINCE' => 'RIZAL', 'CITY' => 'ANTIPOLO-CITY', 'BARANGAY' => 'SAN-ROQUE', 'STATUS' => 'PROCEED']);
        $this->go($this->encodeGraph(astra: true));
        $row = MacroOutput::sole();

        $this->encodeJobs(astra: false);
        Queue::assertPushed(RunEncodeAstra::class, 1);
        $this->dueSends();
        $this->assertSame([], $this->posts()); // the encode is done but Astra is still to run

        $this->travel(30)->seconds();
        $this->encodeJobs();
        $this->dueSends();

        $this->assertCount(1, $this->posts());
        $body = $this->posts()[0]->data();
        $this->assertSame(['RIZAL', 'ANTIPOLO-CITY', 'SAN-ROQUE'], [$body['province'], $body['city'], $body['barangay']]);
        $this->assertSame(['likha-mo-' . $row->id, '2026-10-23T10:15:00+08:00'], [$body['external_id'], $body['ordered_at']]);
    }

    public function test_s_319_1_the_encode_order_run_with_astra_on_the_spot_is_posted_after_astra(): void
    {
        $this->astraWrites(['PROVINCE' => 'RIZAL', 'STATUS' => 'PROCEED']);
        $o = $this->heldOrder();
        $row = MacroOutput::findOrFail($o->macro_output_id);
        Queue::assertPushed(\App\Jobs\RunSpotAstra::class, 1);

        $this->dueSends();
        $this->assertSame([], $this->posts());

        $this->runAstra($o);
        $this->dueSends();

        $this->assertCount(1, $this->posts());
        $this->assertSame('RIZAL', $this->posts()[0]->data()['province']);
        $this->assertSame('likha-mo-' . $row->id, $this->posts()[0]->data()['external_id']);
    }

    public function test_s_319_1_the_encode_order_run_that_proceeds_is_posted_at_once_with_the_encoded_place(): void
    {
        $o = $this->liveOrder($this->details());
        $this->dueSends();

        $this->assertCount(1, $this->posts());
        $body = $this->posts()[0]->data();
        $this->assertSame(['METRO-MANILA', 'QUEZON-CITY', 'BUNGAD', 'Blk 5 Lot 3'], [$body['province'], $body['city'], $body['barangay'], $body['address']]);
        $this->assertSame('likha-mo-' . $o->macro_output_id, $body['external_id']);
    }

    // S-319.2: the backstop.

    public function test_s_319_2_an_upload_that_is_never_encoded_is_posted_once_at_the_backstop_with_what_the_row_holds(): void
    {
        $this->go($this->uploadGraph());
        $row = MacroOutput::sole();

        $this->dueSends();
        $this->travel(TelesmsOrders::backstopSeconds() - 1)->seconds();
        $this->dueSends();
        $this->assertSame([], $this->posts());
        $this->assertSame(TelesmsOrders::WAITING, $this->state($row));

        $this->travel(1)->seconds();
        $this->dueSends();

        $this->assertCount(1, $this->posts());
        $this->assertSame([
            'external_id' => 'likha-mo-' . $row->id, 'source' => 'likha', 'shop_name' => 'Page Uno', 'customer_name' => 'Ana Cruz',
            'customer_phone' => '9181112222', 'cod_amount' => 998, 'details' => ['PRICE' => '₱998'], 'ordered_at' => '2026-10-23T10:15:00+08:00',
        ], $this->posts()[0]->data());
        $this->assertSame('sent', $this->state($row));
    }

    public function test_s_319_2_the_backstop_is_one_setting_of_about_five_minutes_from_the_row(): void
    {
        $this->assertSame(300, TelesmsOrders::backstopSeconds());
        config(['telesms.order_feed.backstop_seconds' => 120]);
        $this->assertSame(120, TelesmsOrders::backstopSeconds());

        $this->go($this->uploadGraph());
        Queue::assertPushed(SendOrderToTelesms::class, 1);
        $job = Queue::pushed(SendOrderToTelesms::class)->first();
        $this->assertTrue($job->backstop);
        $this->assertSame(now()->addSeconds(120)->getTimestamp(), $job->delay->getTimestamp());
    }

    public function test_s_319_2_astra_that_never_answers_is_covered_by_the_backstop(): void
    {
        $this->heldEncode();
        $this->go($this->encodeGraph(astra: true));
        $this->encodeJobs(astra: false); // the Astra job is lost (never runs)
        $row = MacroOutput::sole();
        $this->dueSends();
        $this->assertSame([], $this->posts());

        $this->travel(TelesmsOrders::backstopSeconds())->seconds();
        $this->dueSends();

        $this->assertCount(1, $this->posts());
        $this->assertSame('METRO-MANILA', $this->posts()[0]->data()['province']); // the encode's place, as the row holds it
        $this->assertSame('likha-mo-' . $row->id, $this->posts()[0]->data()['external_id']);
    }

    public function test_s_319_2_a_lost_backstop_job_is_released_by_the_five_minute_sweep(): void
    {
        $this->go($this->uploadGraph());
        $row = MacroOutput::sole();
        $this->done = Queue::pushed(SendOrderToTelesms::class)->map(fn ($j) => spl_object_id($j))->all(); // the backstop job is lost

        $this->travel(TelesmsOrders::backstopSeconds() + 60)->seconds();
        Artisan::call('telesms:orders-resume');
        $this->assertSame(TelesmsOrders::WAITING, $this->state($row)); // still inside the sweep's grace

        $this->travel(61)->seconds();
        Artisan::call('telesms:orders-resume');
        $this->dueSends();

        $this->assertCount(1, $this->posts());
        $this->assertSame('sent', $this->state($row));
    }

    // S-319.3: exactly once.

    public function test_s_319_3_the_result_hook_then_the_backstop_make_one_post(): void
    {
        $this->go($this->encodeGraph());
        $this->encodeJobs();
        $this->dueSends();
        $this->travel(TelesmsOrders::backstopSeconds() + 1)->seconds();
        $this->dueSends();
        Artisan::call('telesms:orders-resume');
        $this->dueSends();

        $this->assertCount(1, $this->posts());
    }

    public function test_s_319_3_the_backstop_then_a_late_result_hook_make_one_post(): void
    {
        $this->heldEncode();
        $this->astraWrites(['PROVINCE' => 'RIZAL', 'STATUS' => 'PROCEED']);
        $this->go($this->encodeGraph(astra: true));
        $this->encodeJobs(astra: false);
        $this->travel(TelesmsOrders::backstopSeconds())->seconds();
        $this->dueSends();
        $this->assertCount(1, $this->posts());

        $this->encodeJobs(); // Astra answers late
        $this->dueSends();
        $row = MacroOutput::sole();
        app(TelesmsOrders::class)->release((int) $row->id); // and any other caller
        $this->dueSends();

        $this->assertCount(1, $this->posts());
        $this->assertSame('sent', $this->state($row));
    }

    public function test_s_319_3_a_retry_after_an_outage_is_the_only_resend_and_the_backstop_adds_none(): void
    {
        $this->answers = [[503, []], [202, ['status' => 'accepted', 'id' => 7]]];
        $this->go($this->encodeGraph());
        $this->encodeJobs();
        $released = [];
        foreach (Queue::pushed(SendOrderToTelesms::class) as $job) {
            if ($job->backstop) continue;
            $this->done[] = spl_object_id($job);
            $job->withFakeQueueInteractions()->handle(app(TelesmsOrders::class));
            if ($job->job->isReleased()) $released[] = $job;
        }
        $this->assertCount(1, $released); // TeleSMS did not answer: the job comes back
        $this->travel(TelesmsOrders::backstopSeconds())->seconds();
        $this->dueSends(); // the backstop finds the order already released: no second chain
        $this->assertCount(1, $this->posts());

        $released[0]->withFakeQueueInteractions()->handle(app(TelesmsOrders::class)); // the retry
        $this->assertCount(2, $this->posts());
        $this->assertSame('sent', $this->state(MacroOutput::sole()));
    }

    // S-319.4: the open-row update path.

    public function test_s_319_4_an_order_merged_into_the_open_row_waits_for_its_encode_and_is_posted_with_its_place(): void
    {
        $this->go($this->uploadGraph(), 'order po', '2026-10-23 10:15'); // the customer's open row, never encoded
        $row = MacroOutput::sole();
        $this->travel(2)->minutes();
        $this->go($this->encodeGraph(upload: ['mode' => 'update']), "order po\nBlk 5 Lot 3 Bungad QC", '2026-10-23 10:17');
        $this->assertSame(1, MacroOutput::count());
        $this->dueSends();
        $this->assertSame([], $this->posts());

        $this->encodeJobs();
        $this->dueSends();

        $this->assertCount(1, $this->posts());
        $this->assertSame($this->encodedBody((int) $row->id), $this->posts()[0]->data());
        $this->travel(TelesmsOrders::backstopSeconds())->seconds();
        $this->dueSends();
        $this->assertCount(1, $this->posts());
    }

    public function test_s_319_4_a_merged_order_that_is_never_encoded_goes_at_the_backstop_of_the_open_row(): void
    {
        $this->go($this->uploadGraph(), 'order po', '2026-10-23 10:15');
        $this->travel(1)->minutes();
        $this->go($this->uploadGraph(['mode' => 'update']), "order po\nsa may simbahan", '2026-10-23 10:16');
        $this->dueSends();
        $this->assertSame([], $this->posts());

        $this->travel(TelesmsOrders::backstopSeconds() - 60)->seconds();
        $this->dueSends();
        $this->assertCount(1, $this->posts());
        $this->assertSame('likha-mo-' . MacroOutput::sole()->id, $this->posts()[0]->data()['external_id']);
    }

    // S-319.5: unchanged.

    public function test_s_319_5_a_page_that_is_off_sends_nothing_and_one_switched_off_while_waiting_is_finished_page_off(): void
    {
        $this->turn(self::PAGE, 'off');
        $this->go($this->encodeGraph());
        $this->encodeJobs();
        $this->travel(TelesmsOrders::backstopSeconds())->seconds();
        $this->dueSends();
        Queue::assertNotPushed(SendOrderToTelesms::class);
        $this->assertSame(0, DB::table('macro_output_telesms')->count());

        $this->turn(self::PAGE, 'on');
        $this->go($this->encodeGraph(), 'order po', '2026-10-23 10:15', null, false, self::PSID + 1);
        $row = MacroOutput::orderByDesc('id')->first();
        $this->turn(self::PAGE, 'off');
        $this->encodeJobs();
        $this->dueSends();

        $this->assertSame([], $this->posts());
        $this->assertSame('skipped:page_off', $this->state($row));
    }

    public function test_s_319_5_cannot_proceed_invalid_phone_and_no_name_are_finished_when_the_result_is_final(): void
    {
        $make = function (array $columns, int $psid) {
            $this->go($this->uploadGraph(), 'order po', '2026-10-23 10:15', null, false, $psid);
            $row = MacroOutput::orderByDesc('id')->first();
            MacroOutput::whereKey($row->id)->update($columns);
            app(TelesmsOrders::class)->release((int) $row->id);

            return $row;
        };
        $cannot = $make(['STATUS' => 'CANNOT PROCEED'], self::PSID + 1);
        $phone = $make(['PHONE NUMBER' => '12345'], self::PSID + 2);
        $name = $make(['FULL NAME' => '', 'fb_name' => '', 'PHONE NUMBER' => '9171234567'], self::PSID + 3);
        $this->dueSends();

        $this->assertSame([], $this->posts());
        $this->assertSame(['skipped:cannot_proceed', 'skipped:invalid_phone', 'skipped:no_name'], [$this->state($cannot), $this->state($phone), $this->state($name)]);
    }

    public function test_s_319_5_a_phone_that_is_invalid_at_upload_but_fixed_by_the_encode_is_sent_with_the_encoded_phone(): void
    {
        $this->fields()->set('PHONE', 'wala pa');
        $this->go($this->encodeGraph());
        $row = MacroOutput::sole();
        $this->assertSame(TelesmsOrders::WAITING, $this->state($row));

        $this->encodeJobs();
        $this->dueSends();

        $this->assertCount(1, $this->posts());
        $this->assertSame('9171234567', $this->posts()[0]->data()['customer_phone']);
    }

    public function test_s_319_5_rows_made_outside_the_encode_flow_are_still_queued_at_once(): void
    {
        $row = $this->newOrder(); // the generic queue() (since spec 320 the sheet imports wait too: TelesmsImportWaitTest)
        $this->assertSame(TelesmsOrders::QUEUED, $this->state($row));
        $job = Queue::pushed(SendOrderToTelesms::class)->sole();
        $this->assertFalse($job->backstop);
        $this->assertNull($job->delay);
        $this->dueSends();
        $this->assertCount(1, $this->posts());
    }

    public function test_s_319_5_the_go_live_and_the_retry_window_are_kept(): void
    {
        config(['telesms.order_feed.since' => '2026-10-23T10:20:01+08:00']);
        $this->go($this->encodeGraph());
        $this->encodeJobs();
        $this->dueSends();
        Queue::assertNotPushed(SendOrderToTelesms::class);
        $this->assertSame(0, DB::table('macro_output_telesms')->count());

        config(['telesms.order_feed.since' => '2026-01-01T00:00:00+08:00']);
        $this->go($this->encodeGraph(), 'order po', '2026-10-23 10:15', null, false, self::PSID + 1);
        $row = MacroOutput::orderByDesc('id')->first();
        $this->travel(40)->seconds();
        $this->encodeJobs();
        $send = Queue::pushed(SendOrderToTelesms::class)->first(fn ($j) => !$j->backstop);
        // The retry window is still 6 hours from the row's creation, not from the release.
        $this->assertSame($row->created_at->copy()->addHours(6)->getTimestamp(), $send->until);
    }

    public function test_s_319_5_a_released_order_during_a_pause_is_paused_and_resumes(): void
    {
        $this->answers = [[401, []], [202, ['status' => 'accepted', 'id' => 9]]];
        $this->go($this->encodeGraph());
        $this->encodeJobs();
        $this->dueSends();
        $row = MacroOutput::sole();
        $this->assertSame('paused', $this->state($row));

        $this->travel(TelesmsOrders::pauseMinutes() + 1)->minutes();
        Artisan::call('telesms:orders-resume');
        $this->dueSends();
        $this->assertSame('sent', $this->state($row));
        $this->assertCount(2, $this->posts());
    }

    public function test_s_319_5_a_waiting_row_shows_as_waiting_on_the_page_and_never_as_stuck_before_the_backstop(): void
    {
        $this->actingAs($this->user());
        $this->go($this->uploadGraph());
        $row = MacroOutput::sole();
        $this->travel(TelesmsOrders::backstopSeconds() - 1)->seconds();

        $res = $this->get('/order-encode/telesms')->assertOk();
        $this->assertSame([['day' => '2026-10-23', 'sent' => 0, 'skipped' => [], 'failed' => [], 'gave_up' => 0, 'waiting' => 1]], $res->viewData('byDay'));
        $this->assertSame([], $res->viewData('rows')->all());
        $this->post('/order-encode/telesms/' . $row->id . '/resend')->assertSessionHas('status', 'Order likha-mo-' . $row->id . ' is not failed or given up any more.');

        // A waiting row that nothing released for hours (the scheduler down too) shows as stuck and can be resent.
        DB::table('macro_output_telesms')->update(['updated_at' => now()->subHours(8)]);
        $this->done = Queue::pushed(SendOrderToTelesms::class)->map(fn ($j) => spl_object_id($j))->all();
        $rows = $this->get('/order-encode/telesms')->viewData('rows');
        $this->assertSame([(int) $row->id], $rows->pluck('id')->all());
        $this->post('/order-encode/telesms/' . $row->id . '/resend')->assertSessionHas('status', 'Order likha-mo-' . $row->id . ' was queued to send again.');
        $this->dueSends();
        $this->assertSame('sent', $this->state($row));
        $this->assertCount(1, $this->posts());
    }

    // S-319.6: ordered_at and external_id.

    public function test_s_319_6_a_post_minutes_after_the_order_keeps_its_ordered_at_and_external_id(): void
    {
        $this->go($this->encodeGraph(), 'order po', '2026-10-23 10:15');
        $row = MacroOutput::sole();
        $this->travel(3)->minutes();
        $this->encodeJobs();
        $this->dueSends();

        $body = $this->posts()[0]->data();
        $this->assertSame('likha-mo-' . $row->id, $body['external_id']);
        $this->assertSame('2026-10-23T10:15:00+08:00', $body['ordered_at']);
    }
}
