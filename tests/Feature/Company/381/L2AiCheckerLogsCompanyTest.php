<?php

namespace Tests\Feature\Company\S381;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/** Spec 381 L2: the AI checker answers and logs pages list only the viewer's company's rows (the page column). */
class L2AiCheckerLogsCompanyTest extends JntCompanyTestCase
{
    private function log(string $page, ?string $batch, string $user): void
    {
        DB::table('ai_checker_logs')->insert(['user_name' => $user, 'source' => $batch ? 'batch' : 'single', 'batch_id' => $batch,
            'page' => $page, 'outcome' => 'fixed', 'duration_ms' => 100, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function seedLogs(): void
    {
        $this->log('Shop L', 'b-l', 'User L');
        $this->log('Shop L', null, 'User L');
        $this->log('Shop I', 'b-i', 'User I');
        $this->log('Shop I', null, 'User I');
        $this->log('Shop I', null, 'User I');
    }

    public function test_S_381_1_L2_answers_and_logs_show_only_own_company_rows(): void
    {
        $this->twoCompanies();
        $this->seedLogs();
        $today = now('Asia/Manila')->format('Y-m-d');

        foreach (['likha' => ['Shop L', 2, ['b-l'], 1], 'incepxion' => ['Shop I', 3, ['b-i'], 2]] as $co => [$page, $count, $batches, $singles]) {
            $this->signIn($co);
            $r = $this->get('/encoder/checker_1/ai-checker/answers?date=' . $today)->assertOk();
            $this->assertSame([$page], $r->viewData('logs')->pluck('page')->unique()->values()->all(), $co);
            $this->assertSame($count, $r->viewData('totals')['count'], $co);

            $r = $this->get('/encoder/checker_1/ai-checker/logs')->assertOk();
            $this->assertSame($batches, $r->viewData('batches')->pluck('batch_id')->all(), $co);
            $this->assertSame([[$page]], $r->viewData('batches')->pluck('pages')->all(), $co);
            $this->assertSame($singles, $r->viewData('singles')->count(), $co);
        }
    }

    public function test_S_381_3_L2_one_company_sees_every_row(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->seedLogs();
        $this->signIn('likha');
        $r = $this->get('/encoder/checker_1/ai-checker/answers?date=' . now('Asia/Manila')->format('Y-m-d'))->assertOk();
        $this->assertSame(5, $r->viewData('totals')['count']);
        $this->assertSame(3, $this->get('/encoder/checker_1/ai-checker/logs')->assertOk()->viewData('singles')->count());
    }
}
