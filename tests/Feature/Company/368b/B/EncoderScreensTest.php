<?php

namespace Tests\Feature\Company\Slice368bB;

require_once __DIR__ . '/SliceBTestCase.php';

use Illuminate\Support\Facades\DB;

/** Spec 368b slice B: the encoder screens (checker 1 summaries, the AI tool's examples) keep to the user's company. */
class EncoderScreensTest extends SliceBTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    public function test_S_368b_1_checker_1_summaries_count_only_the_users_company(): void
    {
        $log = "2026-12-10 09:00:00|Ana|PROCEED";
        $this->order(self::L, ['status_logs' => $log]);
        $this->order(self::I, ['status_logs' => $log]);
        $this->order(self::I, ['status_logs' => "2026-12-10 09:05:00|Ana|PROCEED"]);

        $url = '/encoder/checker_1/summary?start=2026-12-10&end=2026-12-10';
        $this->assertSame(1, $this->actingAs($this->userOf('likha'))->get($url)->assertOk()->viewData('matrix')[0]['counts']['2026-12-10']);
        $this->assertSame(2, $this->actingAs($this->userOf('incepxion'))->get($url)->assertOk()->viewData('matrix')[0]['counts']['2026-12-10']);

        $url = '/encoder/checker_1/idle-summary?start=2026-12-10&end=2026-12-10';
        $this->assertCount(1, $this->actingAs($this->userOf('likha'))->get($url)->assertOk()->viewData('byUserDate')['Ana']['2026-12-10']);
        $this->assertCount(2, $this->actingAs($this->userOf('incepxion'))->get($url)->assertOk()->viewData('byUserDate')['Ana']['2026-12-10']);
    }

    public function test_S_368b_1_timetable_shows_only_the_users_company(): void
    {
        \Carbon\Carbon::setTestNow('2026-12-11 12:00:00');
        $ana = $this->userOf('likha', 'Data Encoder');
        $ivy = $this->userOf('incepxion', 'Data Encoder');
        $l = $this->order(self::L);
        $i = $this->order(self::I);
        foreach ([[$l, $ana, '2026-12-11 08:00:00'], [$i, $ivy, '2026-12-11 09:00:00']] as [$id, $u, $at]) {
            DB::table('staff_events')->insert(['user_id' => $u->id, 'role' => 'Data Encoder', 'kind' => 'checker.validate', 'source' => 'checker_1', 'method' => 'POST', 'status' => 200, 'ref' => (string) $id, 'created_at' => $at]);
        }
        foreach ([[self::L, $ana, '2026-12-11 10:00:00'], [self::I, $ivy, '2026-12-11 11:00:00']] as [$page, $u, $at]) {
            DB::table('jnt_batch_runs')->insert(['filters' => json_encode(['date' => '2026-12-10', 'page' => $page]), 'total' => 1, 'processed' => 1, 'success_count' => 1, 'fail_count' => 0, 'status' => 'finished', 'started_at' => $at, 'finished_at' => $at, 'created_by' => $u->id, 'created_at' => $at, 'updated_at' => $at]);
            DB::table('jnt_waybill_print_runs')->insert(['created_by' => $u->id, 'date' => '2026-12-10', 'mode' => 'all', 'filter_by' => 'item', 'filter_value' => 'ITEM ' . $page, 'status' => 'finished', 'started_at' => $at, 'finished_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
        }

        $row = collect($this->actingAs($this->userOf('likha'))->get('/encoder/timetable?date_from=2026-12-10&date_to=2026-12-10')->assertOk()->viewData('rows'))->firstWhere('date', '2026-12-10');
        $this->assertSame('2026-12-11 08:00:00', $row['encoding']['finish']);
        $this->assertSame(1, $row['encoding']['orders']);
        $this->assertSame(1, $row['jnt']['runs']);
        $this->assertSame('2026-12-11 10:00:00', $row['jnt']['finish']);
        $this->assertSame(['ITEM ' . self::L], array_column($row['waybill']['items'], 'label'));

        $row = collect($this->actingAs($this->userOf('incepxion'))->get('/encoder/timetable?date_from=2026-12-10&date_to=2026-12-10')->assertOk()->viewData('rows'))->firstWhere('date', '2026-12-10');
        $this->assertSame('2026-12-11 09:00:00', $row['encoding']['finish']);
        $this->assertSame('2026-12-11 11:00:00', $row['jnt']['finish']);
        $this->assertSame(['ITEM ' . self::I], array_column($row['waybill']['items'], 'label'));
        \Carbon\Carbon::setTestNow();
    }

    public function test_S_368b_1_the_ai_tool_learns_only_from_the_users_company(): void
    {
        $this->order(self::L, ['all_user_input' => 'zone 1 mabini lahug cebu likha', 'PROVINCE' => 'CEBU L']);
        $this->order(self::I, ['all_user_input' => 'zone 1 mabini lahug cebu other', 'PROVINCE' => 'CEBU I']);
        $this->actingAs($this->userOf('incepxion'));
        $m = new \ReflectionMethod(\App\Http\Controllers\Encoder\Tools\AiController::class, 'fetchSimilarExamples');
        $found = $m->invoke(app(\App\Http\Controllers\Encoder\Tools\AiController::class), 'mabini lahug');
        $this->assertSame(['CEBU I'], array_column($found, 'PROVINCE'));
    }
}
