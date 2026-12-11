<?php

namespace Tests\Feature\Company\Slice368dD;

require_once __DIR__ . '/SliceDTestCase.php';

use App\Jobs\ImportCancelDetectorFromGoogleSheet;
use App\Jobs\ImportConversationTrackerFromGoogleSheet;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368d slice D, item 3: the cancel detector and conversation tracker screens list and delete only the rows of the
 * user's company's pages; their runs are per company; the flow contents of another company's page are not written.
 */
class ImportRowsCompanyTest extends SliceDTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    public function test_368d_D3_cancel_detector_lists_and_deletes_only_the_users_company_rows(): void
    {
        $l = $this->rowOf('cancel_detectors', 'likha', ['page_name' => self::L, 'name' => 'Ana']);
        $i = $this->rowOf('cancel_detectors', 'likha', ['page_name' => self::I, 'name' => 'Ben']);
        $user = $this->userOf('incepxion');

        $res = $this->actingAs($user)->get('/conversation/cancel-detector/view')->assertOk();
        $this->assertSame([$i], collect($res->viewData('rows')->items())->pluck('id')->all());
        $this->assertSame([self::I], $res->viewData('pages')->all());
        // A page filter naming another company's page finds nothing.
        $res = $this->actingAs($user)->get('/conversation/cancel-detector/view?page_name=' . urlencode(self::L))->assertOk();
        $this->assertSame([], collect($res->viewData('rows')->items())->all());

        $this->actingAs($user)->delete("/conversation/cancel-detector/view/{$l}")->assertNotFound();
        $this->assertTrue(DB::table('cancel_detectors')->where('id', $l)->exists());
        $this->actingAs($user)->delete("/conversation/cancel-detector/view/{$i}")->assertRedirect();
        $this->assertSame([$l], DB::table('cancel_detectors')->pluck('id')->all());

        $res = $this->actingAs($this->userOf('likha'))->get('/conversation/cancel-detector/view')->assertOk();
        $this->assertSame([$l], collect($res->viewData('rows')->items())->pluck('id')->all());
    }

    public function test_368d_D3_conversation_tracker_lists_counts_and_deletes_only_the_users_company_rows(): void
    {
        $l = $this->rowOf('conversation_trackers', 'likha', ['page_name' => self::L, 'name' => 'Ana', 'response_tracker' => '[MAIN FLOW] CUSTOMER_REPLY']);
        $i = $this->rowOf('conversation_trackers', 'likha', ['page_name' => self::I, 'name' => 'Ben', 'response_tracker' => '[LOOP 1] CUSTOMER_REPLY']);
        $user = $this->userOf('incepxion');

        $res = $this->actingAs($user)->get('/conversation/tracker/view')->assertOk();
        $this->assertSame([$i], collect($res->viewData('rows')->items())->pluck('id')->all());
        $this->assertSame([self::I], $res->viewData('pages')->all());

        $res = $this->actingAs($user)->get('/conversation/tracker/stats')->assertOk();
        $this->assertSame(1, $res->viewData('totalRows'));
        $this->assertSame(['LOOP 1'], array_column($res->viewData('statsRows'), 'flow'));
        $this->assertSame([self::I], $res->viewData('pages')->all());

        $res = $this->actingAs($user)->get('/conversation/tracker/flows')->assertOk();
        $this->assertSame([self::I], $res->viewData('pages')->all());

        $this->actingAs($user)->delete("/conversation/tracker/view/{$l}")->assertNotFound();
        $this->assertTrue(DB::table('conversation_trackers')->where('id', $l)->exists());
    }

    public function test_368d_D3_the_compare_screen_caches_its_flow_lists_per_company(): void
    {
        $this->rowOf('conversation_trackers', 'likha', ['page_name' => self::L, 'response_tracker' => '[MAIN FLOW] CUSTOMER_REPLY']);
        $this->rowOf('conversation_trackers', 'likha', ['page_name' => self::I, 'response_tracker' => '[LOOP 1] CUSTOMER_REPLY']);

        $res = $this->actingAs($this->userOf('likha'))->get('/conversation/tracker/compare')->assertOk();
        $this->assertSame(['MAIN FLOW'], $res->viewData('allFlowNames'));
        $this->assertSame([self::L], array_keys($res->viewData('flowsByPage')));

        // Right after, inside the cache minute: incepxion gets its own lists, not likha's cached ones.
        $res = $this->actingAs($this->userOf('incepxion'))->get('/conversation/tracker/compare')->assertOk();
        $this->assertSame(['LOOP 1'], $res->viewData('allFlowNames'));
        $this->assertSame([self::I], array_keys($res->viewData('flowsByPage')));
    }

    public function test_368d_D3_flow_contents_of_another_companys_page_are_neither_read_nor_written(): void
    {
        $this->rowOf('conversation_flow_contents', 'likha', ['page_name' => self::L, 'flow_name' => 'MAIN FLOW', 'bubbles' => '[]']);
        $user = $this->userOf('incepxion');

        $this->actingAs($user)->postJson('/conversation/tracker/flows/save', ['page_name' => self::L, 'flow_name' => 'MAIN FLOW', 'bubbles' => [['type' => 'text', 'text' => 'Hi']]])->assertNotFound();
        $this->assertSame('[]', DB::table('conversation_flow_contents')->where('page_name', self::L)->value('bubbles'));

        $this->actingAs($user)->postJson('/conversation/tracker/flows/save', ['page_name' => self::I, 'flow_name' => 'MAIN FLOW', 'bubbles' => [['type' => 'text', 'text' => 'Hi']]])->assertOk();
        $this->assertSame(1, DB::table('conversation_flow_contents')->where('page_name', self::I)->count());

        $res = $this->actingAs($user)->get('/conversation/tracker/flows?page=' . urlencode(self::L))->assertOk();
        $this->assertSame([], $res->viewData('contentsByFlow') ?? []);
    }

    public function test_368d_D3_import_runs_and_their_status_are_per_company(): void
    {
        $this->rowOf('cancel_detector_settings', 'likha', ['sheet_url' => 'u', 'sheet_id' => 'L', 'selected_sheet_name' => 'Tab']);
        $mineSetting = $this->rowOf('cancel_detector_settings', 'incepxion', ['sheet_url' => 'u', 'sheet_id' => 'I', 'selected_sheet_name' => 'Tab']);
        $other = $this->rowOf('cancel_detector_runs', 'likha', ['status' => 'done']);
        $user = $this->userOf('incepxion');

        $runId = $this->actingAs($user)->postJson('/conversation/cancel-detector/start')->assertOk()->json('run_id');
        $this->assertSame(['incepxion', 1], [DB::table('cancel_detector_runs')->where('id', $runId)->value('host_scope'), (int) DB::table('cancel_detector_runs')->where('id', $runId)->value('total_settings')]);
        $this->assertSame([$mineSetting], DB::table('cancel_detector_run_sheets')->where('run_id', $runId)->pluck('setting_id')->map(fn ($v) => (int) $v)->all());

        $this->actingAs($user)->getJson("/conversation/cancel-detector/status?run_id={$other}")->assertNotFound();
        $this->actingAs($user)->getJson("/conversation/cancel-detector/status?run_id={$runId}")->assertOk();
        $res = $this->actingAs($user)->get('/conversation/cancel-detector')->assertOk();
        $this->assertSame($runId, $res->viewData('lastAttemptRun')->id);

        // Conversation tracker: the same.
        $this->rowOf('conversation_tracker_settings', 'likha', ['sheet_url' => 'u', 'sheet_id' => 'L', 'selected_sheet_name' => 'Tab']);
        $otherT = $this->rowOf('conversation_tracker_runs', 'likha', ['status' => 'done']);
        $this->actingAs($user)->postJson('/conversation/tracker/start')->assertStatus(422); // incepxion has no setting
        $this->actingAs($user)->getJson("/conversation/tracker/status?run_id={$otherT}")->assertNotFound();
        $this->assertNull($this->actingAs($user)->get('/conversation/tracker')->assertOk()->viewData('lastAttemptRun'));
    }

    public function test_368d_D4_the_cancel_detector_import_reads_the_companys_settings_and_imports_only_its_pages(): void
    {
        $this->rowOf('cancel_detector_settings', 'likha', ['sheet_url' => 'u', 'sheet_id' => 'SHEET-L', 'selected_sheet_name' => 'Tab']);
        $setting = $this->rowOf('cancel_detector_settings', 'incepxion', ['sheet_url' => 'u', 'sheet_id' => 'SHEET-I', 'selected_sheet_name' => 'Tab']);
        $run = $this->rowOf('cancel_detector_runs', 'incepxion', ['status' => 'running']);
        DB::table('cancel_detector_run_sheets')->insert(['run_id' => $run, 'setting_id' => $setting, 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]);

        $row = fn (string $page, string $name) => array_pad([$page, $name, '09171234567', '', 'shop', '', '', '', '', 'Hi po'], 14, '');
        $written = $read = [];
        $sheets = $this->fakeSheets([$row(self::I, 'Ben'), $row(self::L, 'Ana')], $written, $read);
        $job = new class($run) extends ImportCancelDetectorFromGoogleSheet {
            public $fake;

            protected function sheets(): \Google_Service_Sheets
            {
                return $this->fake;
            }
        };
        $job->fake = $sheets;
        $this->as('incepxion', fn () => $job->handle());

        $this->assertSame(['SHEET-I|Tab!A2:N'], $read);                        // only incepxion's setting
        $this->assertSame([self::I], DB::table('cancel_detectors')->pluck('page_name')->all()); // Shop L's row left alone
        $this->assertSame(['Tab!N2'], $written);                                 // only the imported row marked DONE
        $this->assertSame([1, 1], [(int) DB::table('cancel_detector_runs')->where('id', $run)->value('total_inserted'), (int) DB::table('cancel_detector_runs')->where('id', $run)->value('total_skipped')]);

        // Another company's run id: nothing is read.
        $read = [];
        $otherRun = $this->rowOf('cancel_detector_runs', 'likha', ['status' => 'running']);
        $job2 = new class($otherRun) extends ImportCancelDetectorFromGoogleSheet {
            public $fake;

            protected function sheets(): \Google_Service_Sheets
            {
                return $this->fake;
            }
        };
        $job2->fake = $sheets;
        $this->as('incepxion', fn () => $job2->handle());
        $this->assertSame([], $read);
        $this->assertSame('running', DB::table('cancel_detector_runs')->where('id', $otherRun)->value('status'));
    }

    public function test_368d_D4_the_conversation_tracker_import_imports_only_its_companys_pages(): void
    {
        $setting = $this->rowOf('conversation_tracker_settings', 'incepxion', ['sheet_url' => 'u', 'sheet_id' => 'SHEET-I', 'selected_sheet_name' => 'Tab']);
        $run = $this->rowOf('conversation_tracker_runs', 'incepxion', ['status' => 'running']);
        DB::table('conversation_tracker_run_sheets')->insert(['run_id' => $run, 'setting_id' => $setting, 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
        // Shop L already has a row with the same contact id: an incepxion import must not change it.
        $l = $this->rowOf('conversation_trackers', 'likha', ['page_name' => self::L, 'name' => 'Ana', 'contact_id' => 'C1', 'response_tracker' => 'old']);

        $row = fn (string $page, string $name) => ['', '', $page, $name, '09171234567', 'cx', '[MAIN FLOW] new', 'C1', '', ''];
        $written = $read = [];
        $sheets = $this->fakeSheets([$row(self::L, 'Ana'), $row(self::I, 'Ben')], $written, $read);
        $job = new class($run) extends ImportConversationTrackerFromGoogleSheet {
            public $fake;

            protected function sheets(): \Google_Service_Sheets
            {
                return $this->fake;
            }
        };
        $job->fake = $sheets;
        $this->as('incepxion', fn () => $job->handle());

        $this->assertSame('old', DB::table('conversation_trackers')->where('id', $l)->value('response_tracker'));
        $this->assertSame([self::L, self::I], DB::table('conversation_trackers')->orderBy('id')->pluck('page_name')->all());
        $this->assertSame(['Tab!J3'], $written);
    }
}
