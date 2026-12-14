<?php

namespace Tests\Feature\Company\S381;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L32: the J&T track-sync screens show the viewer's company's runs only. A run carries its company in kind
 * ('auto' / NULL for the server's default company, 'auto@<co>' / 'manual@<co>' for another); the status read filters by
 * it in SQL.
 */
class L32JntTrackSyncRunsCompanyTest extends JntCompanyTestCase
{
    private function syncRun(?string $kind, ?string $from = '2026-12-01'): int
    {
        return DB::table('jnt_track_sync_runs')->insertGetId(['kind' => $kind, 'date_from' => $from, 'date_to' => $from, 'dry_run' => 1,
            'status' => 'done', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_S_381_1_L32_track_sync_runs_are_the_viewers_company_only(): void
    {
        $this->twoCompanies();
        $ids = ['likha' => [$this->syncRun(null), $this->syncRun('auto', null)], 'incepxion' => [$this->syncRun('manual@incepxion'), $this->syncRun('auto@incepxion', null)]];

        foreach (['likha' => 'incepxion', 'incepxion' => 'likha'] as $co => $other) {
            $this->signIn($co);
            $this->assertSame([$ids[$co][1]], $this->get('/jnt/track-sync')->assertOk()->viewData('autoRuns')->pluck('id')->map(fn ($v) => (int) $v)->all(), $co);
            $this->assertSame([$ids[$co][0]], array_column($this->getJson('/jnt/track-sync/history')->assertOk()->json('runs'), 'id'), $co);
            $this->getJson('/jnt/track-sync/status/' . $ids[$co][0])->assertOk();
            $this->getJson('/jnt/track-sync/status/' . $ids[$other][0])->assertNotFound();
        }

        // The status read names the company in SQL (kind), not only in PHP after reading another company's row.
        $this->signIn('incepxion');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/jnt/track-sync/status/' . $ids['likha'][0])->assertNotFound();
        $reads = array_values(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'from "jnt_track_sync_runs"')));
        $this->assertNotEmpty($reads);
        foreach ($reads as $q) $this->assertStringContainsString('"kind"', $q['query']);
    }
}
