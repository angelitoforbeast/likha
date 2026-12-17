<?php

namespace Tests\Feature\Telesms\Waybills;

use App\Services\Telesms\WaybillFeed;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/WaybillFeedTestCase.php';

/** S-422.1: the new and changed waybills go to TeleSMS in (updated_at, id) order after the company's cursor. */
class WaybillFeedSendTest extends WaybillFeedTestCase
{
    public function test_S_422_1_sends_the_rows_after_the_cursor_in_order_per_the_contract_and_moves_the_cursor_after_a_200(): void
    {
        $this->turnOn(); // cursor: 60 days back (2026-10-18 10:00:00)
        $old = $this->jnt('WB-OLD', '2026-10-01 08:00:00');               // before the cursor: not sent
        $b = $this->jnt('WB-B', '2026-12-16 09:00:00');
        $a = $this->jnt('WB-A', '2026-12-15 09:00:00', [
            'cod' => '1,250.50', 'signingtime' => '2026-12-16 14:05:00', 'remarks' => 'Fragile', 'rts_reason' => null, 'item_weight' => 1.25,
        ]);
        $c = $this->jnt('WB-C', '2026-12-16 09:00:00');                   // same time as WB-B: by id after it

        $this->assertSame(0, $this->sendRun());

        $this->assertCount(1, $this->posts());
        $post = $this->posts()[0];
        $this->assertSame(self::POST_URL, $post->url());
        $this->assertSame('Bearer ' . self::KEY, $post->header('Authorization')[0]);
        $this->assertSame('application/json', $post->header('Content-Type')[0]);
        $this->assertSame('2026-12-17 10:00:00', $post->data()['sent_at']);
        $this->assertSame(['WB-A', 'WB-B', 'WB-C'], $this->sentWaybills());

        $row = $post->data()['rows'][0];
        $this->assertSame([
            'waybill_number', 'submission_time', 'receiver', 'receiver_cellphone', 'sender', 'sender_phone', 'item_name', 'item_weight', 'cod',
            'valuation_fee', 'total_shipping_cost', 'payment_method', 'remarks', 'province', 'city', 'barangay', 'address', 'status',
            'signingtime', 'rts_reason', 'rider_name', 'rider_phone', 'source_updated_at',
        ], array_keys($row));
        $this->assertSame('2026-12-01 09:30:00', $row['submission_time']);
        $this->assertSame('2026-12-16 14:05:00', $row['signingtime']);
        $this->assertSame(1250.5, $row['cod']);
        $this->assertSame('09171234567', $row['receiver_cellphone']);
        $this->assertSame('Fragile', $row['remarks']);
        $this->assertNull($row['rts_reason']);
        $this->assertIsString($row['item_weight']);
        $this->assertIsString($row['total_shipping_cost']);
        $this->assertSame('2026-12-15 09:00:00', $row['source_updated_at']);
        $this->assertNull($post->data()['rows'][1]['signingtime']);

        $state = $this->state();
        $this->assertSame(['2026-12-16 09:00:00', $c], [$state['cursor_at'], $state['cursor_id']]);
        $this->assertSame('2026-12-17 10:00:00', $state['last_ok_at']);
        $this->assertSame(3, $state['sent_today']);

        // Nothing new: no call. A changed row (its updated_at moves) and a new one go at the next run, nothing else.
        $this->seen = [];
        $this->sendRun();
        $this->assertSame([], $this->posts());

        $this->travel(10)->minutes();
        DB::table('from_jnts')->where('id', $a)->update(['status' => 'Delivered', 'updated_at' => '2026-12-17 10:03:00']);
        $this->jnt('WB-D', '2026-12-17 10:04:00');
        $this->sendRun();
        $this->assertSame(['WB-A', 'WB-D'], $this->sentWaybills());
        $this->assertSame('Delivered', $this->posts()[0]->data()['rows'][0]['status']);
        $this->assertSame(5, $this->state()['sent_today']);
        $this->assertNotContains('WB-OLD', $this->sentWaybills());
        unset($old, $b);
    }

    public function test_S_422_1_batches_of_500_and_at_most_20_batches_per_run_so_a_backlog_drains_over_runs(): void
    {
        $this->turnOn();
        $rows = [];
        for ($i = 1; $i <= 10_501; $i++) {
            $rows[] = ['waybill_number' => sprintf('WB%05d', $i), 'receiver' => 'R', 'status' => 'In Transit', 'cod' => '100',
                'created_at' => '2026-12-10 08:00:00', 'updated_at' => '2026-12-10 08:00:00'];
        }
        foreach (array_chunk($rows, 500) as $chunk) DB::table('from_jnts')->insert($chunk);

        $this->sendRun();
        $this->assertCount(20, $this->posts());
        foreach ($this->posts() as $p) $this->assertCount(500, $p->data()['rows']);
        $this->assertSame(10_000, $this->state()['sent_today']);

        $this->seen = [];
        $this->sendRun();
        $this->assertSame([500, 1], array_map(fn ($p) => count($p->data()['rows']), $this->posts()));
        $this->assertSame('WB10501', $this->sentWaybills()[500]);
        $this->assertSame(10_501, $this->state()['sent_today']);
    }

    public function test_S_422_1_a_row_written_in_the_last_two_minutes_waits_for_the_next_run(): void
    {
        $this->turnOn();
        $this->jnt('WB-SETTLED', '2026-12-17 09:57:59');
        $this->jnt('WB-FRESH', '2026-12-17 09:58:30'); // inside the settle window (120 s): an import may still be writing beside it

        $this->sendRun();
        $this->assertSame(['WB-SETTLED'], $this->sentWaybills());

        $this->travel(5)->minutes();
        $this->seen = [];
        $this->sendRun();
        $this->assertSame(['WB-FRESH'], $this->sentWaybills());
    }

    public function test_S_422_1_a_body_over_the_size_limit_is_sent_as_smaller_batches_each_under_2_MB(): void
    {
        $this->turnOn();
        for ($i = 1; $i <= 500; $i++) $this->jnt(sprintf('WB-BIG%03d', $i), '2026-12-10 08:00:00', ['address' => str_repeat('Purok ' . $i . ' ', 900)]);

        $this->sendRun();

        $this->assertGreaterThan(1, count($this->posts()));
        foreach ($this->posts() as $p) $this->assertLessThan(2 * 1024 * 1024, strlen($p->body()));
        $this->assertCount(500, $this->sentWaybills());
        $this->assertCount(500, array_unique($this->sentWaybills()));
    }

    public function test_S_422_1_a_row_without_a_waybill_number_is_passed_over_without_holding_the_cursor(): void
    {
        $this->turnOn();
        $blank = $this->jnt('', '2026-12-10 08:00:00');
        $this->jnt('WB-OK', '2026-12-10 08:00:01');

        $this->sendRun();
        $this->assertSame(['WB-OK'], $this->sentWaybills());
        $this->assertGreaterThan($blank, 0 + $this->state()['cursor_id']);
    }

    public function test_S_422_1_scheduled_every_5_minutes_without_overlap_in_the_background_and_per_company(): void
    {
        $find = function (string $needle) {
            \Illuminate\Support\Facades\Schedule::swap($schedule = new Schedule());
            require base_path('routes/console.php');

            return array_values(array_filter($schedule->events(), fn ($e) => str_ends_with(rtrim((string) $e->command), $needle)));
        };

        $base = $find('telesms:send-waybills');
        $this->assertCount(1, $base);
        $this->assertSame('*/5 * * * *', $base[0]->expression);
        $this->assertTrue($base[0]->withoutOverlapping);
        $this->assertTrue($base[0]->runInBackground);

        $this->twoCompanies();
        $co = $find('telesms:send-waybills --company=incepxion');
        $this->assertCount(1, $co);
        $this->assertSame('*/5 * * * *', $co[0]->expression);
        $this->assertTrue($co[0]->withoutOverlapping);
    }

    public function test_S_422_1_the_switch_off_or_no_url_or_key_sends_nothing(): void
    {
        $this->jnt('WB-1', '2026-12-10 08:00:00');
        $this->assertSame(0, $this->sendRun());
        $this->assertSame([], $this->posts(), 'off by default');

        $this->turnOn();
        config(['services.telesms.order_feed_key' => '']);
        $this->sendRun();
        $this->assertSame([], $this->posts(), 'no key');
        $this->assertFalse(WaybillFeed::configured());
    }
}
