<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\SendOrderToTelesms;
use App\Models\MacroOutput;
use App\Services\OrderEncode\TelesmsOrders;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 320: telesms:orders-recheck-skipped puts a skipped:invalid_phone order back on the normal send when its phone is valid
 * now and the order is still fresh (go-live, age, page switch on). It is a dry run unless --apply, prints counts only, and
 * never touches any other state.
 */
class TelesmsRecheckSkippedTest extends TelesmsTestCase
{
    /** An order that was marked skipped:invalid_phone at its insert (the old import path), with the phone it holds now. */
    private function skipped(string $phoneNow, array $over = [], ?string $state = TelesmsOrders::INVALID_PHONE): MacroOutput
    {
        $row = MacroOutput::create($over + ['TIMESTAMP' => '10:15 23-10-2026', 'ts_date' => '2026-10-23', 'PAGE' => self::PAGE, 'fb_name' => 'Ana FB',
            'FULL NAME' => 'Ana Cruz', 'PHONE NUMBER' => $phoneNow, 'ITEM_NAME' => 'Slim Tea', 'COD' => '998', 'STATUS' => null]);
        if ($state !== null) {
            DB::table('macro_output_telesms')->insert(['macro_output_id' => $row->id, 'state' => $state, 'ts_date' => '2026-10-23',
                'created_at' => $row->created_at, 'updated_at' => $row->created_at]);
        }

        return $row;
    }

    private function recheck(array $options = []): string
    {
        $this->assertSame(0, Artisan::call('telesms:orders-recheck-skipped', $options + ['--hours' => 24]));

        return trim(str_replace("\r\n", "\n", Artisan::output()));
    }

    private function runSends(): void
    {
        foreach (Queue::pushed(SendOrderToTelesms::class) as $job) $job->withFakeQueueInteractions()->handle(app(TelesmsOrders::class));
    }

    public function test_s_320_3_1_it_is_a_dry_run_by_default_and_changes_nothing(): void
    {
        $fixed = $this->skipped('0917 123 4567');
        $bad = $this->skipped('12345');

        $out = $this->recheck();

        $this->assertSame("Dry run (add --apply to re-queue).\nfound 2, valid now 1, re-queued 0, still invalid 1, not fresh or page off 0", $out);
        $this->assertSame([TelesmsOrders::INVALID_PHONE, TelesmsOrders::INVALID_PHONE], [$this->state($fixed), $this->state($bad)]);
        Queue::assertNotPushed(SendOrderToTelesms::class);
    }

    public function test_s_320_3_2_apply_requeues_a_fresh_order_whose_phone_is_valid_now_and_sends_it_with_that_phone(): void
    {
        $fixed = $this->skipped('0917 123 4567');
        $bad = $this->skipped('12345');

        $out = $this->recheck(['--apply' => true]);

        $this->assertSame('found 2, valid now 1, re-queued 1, still invalid 1, not fresh or page off 0', $out);
        $this->assertSame([TelesmsOrders::QUEUED, TelesmsOrders::INVALID_PHONE], [$this->state($fixed), $this->state($bad)]);
        $job = Queue::pushed(SendOrderToTelesms::class)->sole();
        $this->assertSame([(int) $fixed->id, false, false], [$job->rowId, $job->backstop, $job->probe]);
        $this->assertNull($job->delay);
        // A fresh retry window from now, as Resend: the row's own 6 hours may be nearly over.
        $this->assertSame(now()->addHours(TelesmsOrders::retryHours())->getTimestamp(), $job->until);

        $this->runSends();
        $this->assertCount(1, $this->posts());
        $this->assertSame(['likha-mo-' . $fixed->id, '9171234567'], [$this->posts()[0]->data()['external_id'], $this->posts()[0]->data()['customer_phone']]);
        $this->assertSame('sent', $this->state($fixed));
    }

    public function test_s_320_3_3_it_never_touches_any_other_state_or_an_order_that_is_not_fresh(): void
    {
        $others = [];
        foreach (['sent', 'queued', 'waiting', 'paused', 'gave_up', 'failed:422', 'skipped:cannot_proceed', 'skipped:page_off', 'skipped:no_name', 'skipped:telesms_duplicate'] as $s) {
            $others[$s] = $this->skipped('09171234567', [], $s);
        }
        $old = $this->skipped('09171234567', ['TIMESTAMP' => '09:00 22-10-2026']); // past the 24 hours of fresh()
        $other = $this->skipped('09171234567', ['PAGE' => 'Page Dos']); // its page switch is off
        $preLive = $this->skipped('09171234567');
        DB::table('macro_output')->where('id', $preLive->id)->update(['created_at' => '2025-12-31 23:00:00']); // made before the go-live
        $outside = $this->skipped('09171234567');
        DB::table('macro_output_telesms')->where('macro_output_id', $outside->id)->update(['created_at' => now()->subHours(25)]); // outside --hours
        $fresh = $this->skipped('09171234567');

        $before = DB::table('macro_output_telesms')->orderBy('macro_output_id')->get()->keyBy('macro_output_id');
        $out = $this->recheck(['--apply' => true]);

        $this->assertSame('found 4, valid now 1, re-queued 1, still invalid 0, not fresh or page off 3', $out);
        $after = DB::table('macro_output_telesms')->orderBy('macro_output_id')->get()->keyBy('macro_output_id');
        foreach ($after as $id => $r) {
            if ($id === (int) $fresh->id) continue;
            $this->assertEquals($before[$id], $r, 'row ' . $id . ' (' . $r->state . ') was changed');
        }
        $this->assertSame(TelesmsOrders::QUEUED, $this->state($fresh));
        $this->assertSame([(int) $fresh->id], Queue::pushed(SendOrderToTelesms::class)->pluck('rowId')->all());
    }

    public function test_s_320_3_4_a_second_run_requeues_nothing(): void
    {
        $fixed = $this->skipped('0917 123 4567');
        $this->recheck(['--apply' => true]);
        $this->runSends();
        $this->assertSame('sent', $this->state($fixed));

        $this->assertSame('found 0, valid now 0, re-queued 0, still invalid 0, not fresh or page off 0', $this->recheck(['--apply' => true]));
        $this->assertCount(1, Queue::pushed(SendOrderToTelesms::class));
        $this->assertCount(1, $this->posts());
    }

    public function test_s_320_3_5_it_prints_counts_only(): void
    {
        $this->skipped('0917 123 4567');
        $this->skipped('12345', ['FULL NAME' => 'Ben Reyes']);

        $out = $this->recheck(['--apply' => true]);

        foreach (['Ana', 'Ben', '917', '12345', self::PAGE, 'likha-mo'] as $secret) $this->assertStringNotContainsString($secret, $out);
        $this->assertMatchesRegularExpression('/^found \d+, valid now \d+, re-queued \d+, still invalid \d+, not fresh or page off \d+$/', $out);
    }

    public function test_s_320_3_6_apply_without_the_telesms_url_or_key_requeues_nothing(): void
    {
        $fixed = $this->skipped('0917 123 4567');
        config(['services.telesms.order_feed_key' => '']);

        $this->assertSame(1, Artisan::call('telesms:orders-recheck-skipped', ['--apply' => true]));
        $this->assertSame(TelesmsOrders::INVALID_PHONE, $this->state($fixed));
        Queue::assertNotPushed(SendOrderToTelesms::class);
    }
}
