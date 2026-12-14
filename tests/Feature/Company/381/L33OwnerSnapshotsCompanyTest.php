<?php

namespace Tests\Feature\Company\S381;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L33: the owner-private snapshots (a company's figures, saved by its CEO) are listed, opened and deleted by the
 * viewer's company only. The table has no company column; a snapshot is the company of the user who saved it (ViewerRows).
 */
class L33OwnerSnapshotsCompanyTest extends JntCompanyTestCase
{
    public function test_S_381_1_L33_owner_snapshots_are_the_viewers_company_only(): void
    {
        $this->twoCompanies();
        $users = $ids = [];
        foreach (['likha', 'incepxion'] as $co) {
            $users[$co] = $this->signIn($co);
            $ids[$co] = DB::table('owner_private_snapshots')->insertGetId(['user_id' => $users[$co]->id, 'user_email' => $co . '@x.test',
                'snapshot_at' => now(), 'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'rows_count' => 1, 'skipped_count' => 0,
                'payload' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        }

        foreach (['likha' => 'incepxion', 'incepxion' => 'likha'] as $co => $other) {
            $this->actingAs($users[$co]);
            $list = collect($this->get('/owner/private/snapshots')->assertOk()->viewData('snapshots')->items());
            $this->assertSame([$ids[$co]], $list->pluck('id')->map(fn ($v) => (int) $v)->all(), $co);
            $this->get('/owner/private/snapshots/' . $ids[$co])->assertOk();
            $this->get('/owner/private/snapshots/' . $ids[$other])->assertNotFound();
            $this->deleteJson('/owner/private/snapshots/' . $ids[$other])->assertOk()->assertJson(['deleted' => 0]);
        }
        $this->assertSame(2, DB::table('owner_private_snapshots')->count());
    }
}
