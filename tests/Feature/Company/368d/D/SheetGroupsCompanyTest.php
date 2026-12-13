<?php

namespace Tests\Feature\Company\Slice368dD;

require_once __DIR__ . '/SliceDTestCase.php';

use App\Jobs\DeleteGsheetRowsJob;
use App\Models\GsheetDeletionRun;
use App\Models\GsheetGroup;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/** Spec 368d slice D, item 1: /gsheet_groups lists, changes, reads and deletes rows of the user's company's groups only. */
class SheetGroupsCompanyTest extends SliceDTestCase
{
    private const URL = 'https://docs.google.com/spreadsheets/d/';

    private int $mine;
    private int $theirs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->theirs = $this->rowOf('gsheet_groups', 'likha', ['name' => 'Likha group', 'likha_url' => self::URL . 'L1/edit']);
        $this->mine = $this->rowOf('gsheet_groups', 'incepxion', ['name' => 'Incepxion group', 'likha_url' => self::URL . 'I1/edit']);
    }

    public function test_368d_D1_the_list_shows_only_the_users_company_groups(): void
    {
        $res = $this->actingAs($this->userOf('incepxion'))->get('/gsheet_groups')->assertOk();
        $this->assertSame([$this->mine], $res->viewData('groups')->pluck('id')->all());

        $res = $this->actingAs($this->userOf('likha'))->get('/gsheet_groups')->assertOk();
        $this->assertSame([$this->theirs], $res->viewData('groups')->pluck('id')->all());
    }

    public function test_368d_D1_another_companys_group_is_404_for_update_destroy_values_and_delete_rows(): void
    {
        $user = $this->userOf('incepxion');
        $id = $this->theirs;

        $this->actingAs($user)->put("/gsheet_groups/{$id}", ['name' => 'Taken'])->assertNotFound();
        $this->actingAs($user)->delete("/gsheet_groups/{$id}")->assertNotFound();
        $this->actingAs($user)->get("/gsheet_groups/{$id}/values")->assertNotFound();
        $this->actingAs($user)->postJson("/gsheet_groups/{$id}/delete-rows", ['end_row' => 10])->assertNotFound();
        $this->actingAs($user)->post("/gsheet_groups/{$id}/stop")->assertNotFound();
        $this->actingAs($user)->post("/gsheet_groups/{$id}/resume")->assertNotFound();
        $this->actingAs($user)->post("/gsheet_groups/{$id}/clear-logs")->assertNotFound();

        $this->assertSame('Likha group', DB::table('gsheet_groups')->where('id', $id)->value('name'));
        $this->assertSame(0, DB::table('gsheet_deletion_runs')->count());
        Bus::assertNotDispatched(DeleteGsheetRowsJob::class);
    }

    public function test_368d_D1_the_users_own_group_is_changed_and_a_new_group_gets_the_users_company(): void
    {
        $user = $this->userOf('incepxion');

        $this->actingAs($user)->put("/gsheet_groups/{$this->mine}", ['name' => 'Renamed'])->assertRedirect();
        $this->assertSame('Renamed', DB::table('gsheet_groups')->where('id', $this->mine)->value('name'));

        $this->actingAs($user)->post('/gsheet_groups', ['name' => 'New I'])->assertRedirect();
        $this->assertSame('incepxion', DB::table('gsheet_groups')->where('name', 'New I')->value('host_scope'));

        // The server's company writes today's row (host_scope NULL).
        $this->actingAs($this->userOf('likha'))->post('/gsheet_groups', ['name' => 'New L'])->assertRedirect();
        $this->assertNull(DB::table('gsheet_groups')->where('name', 'New L')->value('host_scope'));
    }

    public function test_368d_D1_delete_rows_runs_the_history_and_the_run_status_are_per_company(): void
    {
        $user = $this->userOf('incepxion');
        $runId = $this->actingAs($user)->postJson("/gsheet_groups/{$this->mine}/delete-rows", ['end_row' => 10])->assertOk()->json('run_id');
        $this->assertSame('incepxion', DB::table('gsheet_deletion_runs')->where('id', $runId)->value('host_scope'));
        Bus::assertDispatched(DeleteGsheetRowsJob::class);

        $other = $this->rowOf('gsheet_deletion_runs', 'likha', ['group_id' => $this->theirs, 'group_name' => 'Likha group', 'end_row' => 5]);

        $res = $this->actingAs($user)->get('/gsheet_groups/history')->assertOk();
        $this->assertSame([$runId], collect($res->viewData('runs')->items())->pluck('id')->all());
        $this->actingAs($user)->getJson("/gsheet_groups/deletion/{$other}/status")->assertNotFound();
        $this->actingAs($user)->getJson("/gsheet_groups/deletion/{$runId}/status")->assertOk();

        $res = $this->actingAs($this->userOf('likha'))->get('/gsheet_groups/history')->assertOk();
        $this->assertSame([$other], collect($res->viewData('runs')->items())->pluck('id')->all());
    }

    public function test_368d_D1_the_delete_rows_job_reads_only_its_companys_run_and_group(): void
    {
        $other = $this->rowOf('gsheet_deletion_runs', 'likha', ['group_id' => $this->theirs, 'group_name' => 'Likha group', 'end_row' => 5]);

        // Run as incepxion (the queue restores the dispatcher's company): another company's run is not touched.
        $this->as('incepxion', fn () => (new DeleteGsheetRowsJob($other))->handle());
        $this->assertSame('queued', DB::table('gsheet_deletion_runs')->where('id', $other)->value('status'));
        $this->assertNull($this->as('incepxion', fn () => GsheetGroup::find($this->theirs)));
        $this->assertNull($this->as('incepxion', fn () => GsheetDeletionRun::find($other)));
    }
}
