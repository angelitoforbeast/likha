<?php

namespace Tests\Feature\Company\S368d\M;

require_once dirname(__DIR__) . '/D/SliceDTestCase.php';

use App\Jobs\ImportCancelDetectorFromGoogleSheet;
use App\Models\AppSetting;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\ActiveCompanies;
use Tests\Feature\Company\Slice368dD\SliceDTestCase;

/**
 * Spec 368d merge (slice D with slice A items 3, 4 and 6): the imported sheet rows take their company from their page
 * (slice D). A server page that never had a company row ("Shop U") belongs to no company once a second company is
 * active (D9), so its rows drop out of the server's screens and its sheet rows are skipped by the server's import.
 * company:activate refuses while such a page is left (A3); after company:tag-own the rows come back and the import
 * takes them again, and the other company still sees none of them.
 */
class TagOwnSheetRowsTest extends SliceDTestCase
{
    private const U = 'Shop U';

    protected function setUp(): void
    {
        parent::setUp();
        // Today's server: Shop U is likha's page with no company row. Incepxion's page moved in with its row, inactive.
        $this->pageId(self::U, '1009');
        DB::table('page_settings')->insert([
            ['page_name' => self::I, 'provider' => 'botcake', 'key' => 'page_id', 'value' => '2001', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['page_name' => self::I, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'incepxion', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        Company::flush();
    }

    /** A likha user with its company row (so only the page is untagged). */
    private function likhaUser(): \App\Models\User
    {
        $u = $this->userOf('likha');
        AppSetting::set(Company::USER_PREFIX . $u->id, 'likha');
        Company::flush();

        return $u;
    }

    /** @return array{0: int, 1: array<int, string>} [inserted, written ranges] of one cancel detector import run as likha */
    private function importAsLikha(string $sheetId): array
    {
        $setting = $this->rowOf('cancel_detector_settings', 'likha', ['sheet_url' => 'u', 'sheet_id' => $sheetId, 'selected_sheet_name' => 'Tab']);
        $run = $this->rowOf('cancel_detector_runs', 'likha', ['status' => 'running']);
        DB::table('cancel_detector_run_sheets')->insert(['run_id' => $run, 'setting_id' => $setting, 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
        $row = fn (string $page, string $name) => array_pad([$page, $name, '09171234567', '', 'shop', '', '', '', '', 'Hi po'], 14, '');
        $written = $read = [];
        $job = new class($run) extends ImportCancelDetectorFromGoogleSheet {
            public $fake;

            protected function sheets(): \Google_Service_Sheets
            {
                return $this->fake;
            }
        };
        $job->fake = $this->fakeSheets([$row(self::U, 'Una ' . $sheetId)], $written, $read);
        $this->as('likha', fn () => $job->handle());
        DB::table('cancel_detector_settings')->where('id', $setting)->delete();

        return [(int) DB::table('cancel_detector_runs')->where('id', $run)->value('total_inserted'), $written];
    }

    private function listed(\App\Models\User $user): array
    {
        $res = $this->actingAs($user)->get('/conversation/cancel-detector/view')->assertOk();

        return collect($res->viewData('rows')->items())->pluck('page_name')->all();
    }

    public function test_368d_m_an_untagged_page_s_sheet_rows_come_back_after_tag_own(): void
    {
        $this->rowOf('cancel_detectors', 'likha', ['page_name' => self::U, 'name' => 'Ana']);
        $likha = $this->likhaUser();

        // One company: Shop U is likha's.
        $this->assertSame([self::U], $this->listed($likha));

        // A3: the activation refuses and names the page.
        $this->artisan('company:activate', ['company' => 'incepxion'])->expectsOutputToContain(self::U)->assertExitCode(1);
        $this->assertFalse(Company::isActive('incepxion'));

        // What the refusal protects: activated anyway (as 368c allowed), Shop U belongs to no company, so likha's screen
        // drops its rows and likha's import skips its sheet rows.
        ActiveCompanies::activate('incepxion');
        $this->assertNull(Company::ofPage(self::U));
        $this->assertSame([], $this->listed($likha));
        $this->assertSame([0, []], $this->importAsLikha('SHEET-1'));
        $this->assertSame(1, DB::table('cancel_detectors')->count());

        // company:tag-own: Shop U is likha's again; its rows are back and the import takes them.
        $this->artisan('company:tag-own')->expectsOutputToContain('Tagged 1 page(s)')->assertExitCode(0);
        $this->assertSame('likha', Company::ofPage(self::U));
        $this->assertSame([self::U], $this->listed($likha));
        $this->assertSame([1, ['Tab!N2']], $this->importAsLikha('SHEET-2'));
        $this->assertSame([self::U, self::U], $this->listed($likha));

        // The other company still sees none of them, and the activation now goes through.
        $this->assertSame([], $this->listed($this->userOf('incepxion')));
        $this->artisan('company:activate', ['company' => 'incepxion'])->assertExitCode(0);
    }
}
