<?php

namespace Tests\Feature\Company\S381;

use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/SweepPeopleTestCase.php';

/** Spec 381 L26: the queue manager history lists the actions of the viewer's company's users only. */
class L26QueueManagerHistoryTest extends SweepPeopleTestCase
{
    public function test_S_381_1_L26_queue_history_is_the_viewers_company(): void
    {
        $this->twoCompaniesWithStaff();
        foreach ([$this->lina, $this->ivo] as $u) {
            DB::table('queue_manager_logs')->insert(['action' => 'restart_workers', 'user_id' => $u->id, 'user_name' => $u->name,
                'user_email' => $u->email, 'created_at' => now(), 'updated_at' => now()]);
        }
        $bad = [];
        foreach (['likha', 'incepxion'] as $co) {
            [$own, $other] = $this->names($co);
            $this->signIn($co);
            $html = $this->get('/queue-manager/history')->assertOk()->getContent();
            if (!str_contains($html, $own) || str_contains($html, $other)) $bad[] = "{$co} history";
            $names = array_column($this->getJson('/queue-manager/history/data')->assertOk()->json('rows') ?? $this->getJson('/queue-manager/history/data')->json(), 'user_name');
            if ($names !== [$own]) $bad[] = "{$co} history/data: " . implode(', ', $names);
        }
        $this->assertSame([], $bad);
    }
}
