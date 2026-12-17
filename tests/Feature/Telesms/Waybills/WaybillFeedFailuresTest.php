<?php

namespace Tests\Feature\Telesms\Waybills;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

require_once __DIR__ . '/WaybillFeedTestCase.php';

/** S-422.2: a refused or failed send keeps the cursor; rejected rows are recorded without holding it. */
class WaybillFeedFailuresTest extends WaybillFeedTestCase
{
    /** 1,000 rows: two batches of 500. */
    private function backlog(): void
    {
        $rows = [];
        for ($i = 1; $i <= 1000; $i++) {
            $rows[] = ['waybill_number' => sprintf('WB%04d', $i), 'receiver_cellphone' => '0917' . sprintf('%07d', $i), 'status' => 'In Transit',
                'created_at' => '2026-12-10 08:00:00', 'updated_at' => '2026-12-10 08:00:00'];
        }
        foreach (array_chunk($rows, 500) as $chunk) DB::table('from_jnts')->insert($chunk);
    }

    /** Every log line written while $fn runs, as one string. */
    private function logged(callable $fn): string
    {
        $lines = [];
        Log::listen(function ($e) use (&$lines) {
            $lines[] = $e->level . ' ' . $e->message . ' ' . json_encode($e->context);
        });
        $fn();

        return implode("\n", $lines);
    }

    public function test_S_422_2_a_401_stops_the_run_keeps_the_cursor_and_records_the_error_without_the_key(): void
    {
        $this->turnOn();
        $this->backlog();
        $before = $this->state();
        $this->answers = [[401, ['message' => 'Invalid key ' . self::KEY]]];

        $log = $this->logged(fn () => $this->sendRun());

        $this->assertCount(1, $this->posts(), 'no second batch after a 401');
        $state = $this->state();
        $this->assertSame([$before['cursor_at'], $before['cursor_id']], [$state['cursor_at'], $state['cursor_id']]);
        $this->assertSame(401, $state['last_error']['status']);
        $this->assertSame('2026-12-17 10:00:00', $state['last_error']['at']);
        $this->assertStringContainsString('key', $state['last_error']['reason']);
        $this->assertStringNotContainsString(self::KEY, json_encode($state));
        $this->assertStringNotContainsString(self::KEY, $log);
        $this->assertNull($state['last_ok_at']);

        // The next run tries the same rows again; a 200 moves on.
        $this->answers = [[200, []]];
        $this->seen = [];
        $this->travel(5)->minutes();
        $this->sendRun();
        $this->assertCount(1000, $this->sentWaybills());
        $this->assertSame('WB0001', $this->sentWaybills()[0]);
    }

    public function test_S_422_2_a_422_stops_the_run_keeps_the_cursor_and_records_a_short_reason_without_phone_numbers(): void
    {
        $this->turnOn();
        $this->backlog();
        $this->answers = [[422, ['message' => 'rows.3.receiver_cellphone 09170000004 is not valid ' . str_repeat('x', 400)]]];

        $log = $this->logged(fn () => $this->sendRun());

        $this->assertCount(1, $this->posts());
        $state = $this->state();
        $this->assertSame(0, (int) $state['cursor_id']);
        $this->assertSame(422, $state['last_error']['status']);
        $this->assertStringContainsString('receiver_cellphone', $state['last_error']['reason']);
        $this->assertStringNotContainsString('09170000004', json_encode($state));
        $this->assertStringNotContainsString('09170000004', $log);
        $this->assertLessThanOrEqual(200, mb_strlen($state['last_error']['reason']));
    }

    public function test_S_422_2_a_429_a_5xx_or_a_timeout_keeps_the_cursor_and_the_next_run_tries_again(): void
    {
        $this->turnOn();
        $this->backlog();

        foreach ([[429, []], [503, ['message' => 'down']], [0, []]] as [$status, $body]) {
            $this->answers = [[$status, $body]];
            $this->seen = [];
            $this->sendRun();
            $this->assertCount(1, $this->posts(), "one try per run on {$status}");
            $state = $this->state();
            $this->assertSame(0, (int) $state['cursor_id']);
            $this->assertSame($status === 0 ? null : $status, $state['last_error']['status']);
            $this->assertStringContainsString('next run', $state['last_error']['reason']);
            $this->travel(5)->minutes();
        }

        // The first batch succeeds, the second times out: the cursor stays after the first.
        $this->answers = [[200, []], [0, []]];
        $this->seen = [];
        $this->sendRun();
        $this->assertCount(2, $this->posts());
        $this->assertSame('WB0500', DB::table('from_jnts')->where('id', $this->state()['cursor_id'])->value('waybill_number'));
        $this->assertSame(500, $this->state()['sent_today']);
    }

    public function test_S_422_2_rejected_rows_are_recorded_with_count_and_first_reasons_and_do_not_hold_the_cursor(): void
    {
        $this->turnOn();
        $this->backlog();
        $rejected = [];
        for ($i = 1; $i <= 7; $i++) $rejected[] = ['waybill_number' => sprintf('WB%04d', $i), 'reason' => 'receiver_cellphone 0917' . sprintf('%07d', $i) . ' invalid'];
        $this->answers = [[200, ['created' => 493, 'updated' => 0, 'unchanged' => 0, 'rejected' => $rejected]], [200, []]];

        $this->sendRun();

        $this->assertCount(2, $this->posts());
        $state = $this->state();
        $this->assertSame('WB1000', DB::table('from_jnts')->where('id', $state['cursor_id'])->value('waybill_number'));
        $this->assertSame(7, $state['rejected']['count']);
        $this->assertCount(5, $state['rejected']['first']);
        $this->assertSame('WB0001', $state['rejected']['first'][0]['waybill_number']);
        $this->assertStringContainsString('receiver_cellphone', $state['rejected']['first'][0]['reason']);
        $this->assertStringNotContainsString('09170000001', json_encode($state));
        $this->assertNull($state['last_error']);
    }
}
