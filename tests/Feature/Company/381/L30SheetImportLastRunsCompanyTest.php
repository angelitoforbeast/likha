<?php

namespace Tests\Feature\Company\S381;

use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L30: the "last imported" times per sheet on the cancel detector and conversation tracker pages are read
 * from the viewer's company's sheet settings only (run sheets have no company; their setting has host_scope).
 */
class L30SheetImportLastRunsCompanyTest extends JntCompanyTestCase
{
    /** @return array<string, int> company => setting id */
    private function seedRuns(string $tool): array
    {
        $ids = [];
        foreach (['likha', 'incepxion'] as $co) {
            $setting = DB::table("{$tool}_settings")->insertGetId(['sheet_url' => "https://docs.google.com/{$co}", 'sheet_id' => 'sheet-' . $co, 'created_at' => now(), 'updated_at' => now()]
                + Company::hostColumns($co));
            $run = DB::table("{$tool}_runs")->insertGetId(['status' => 'done', 'created_at' => now(), 'updated_at' => now()] + Company::hostColumns($co));
            DB::table("{$tool}_run_sheets")->insert(['run_id' => $run, 'setting_id' => $setting, 'status' => 'done', 'processed_count' => 3,
                'finished_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $ids[$co] = $setting;
        }

        return $ids;
    }

    public function test_S_381_1_L30_last_imported_times_are_the_viewers_sheets_only(): void
    {
        $this->twoCompanies();
        foreach (['cancel_detector' => '/conversation/cancel-detector', 'conversation_tracker' => '/conversation/tracker'] as $tool => $url) {
            $ids = $this->seedRuns($tool);
            foreach (['likha', 'incepxion'] as $co) {
                $this->signIn($co);
                $map = $this->get($url)->assertOk()->viewData('lastImportedMap');
                $this->assertSame([$ids[$co]], array_map('intval', array_keys($map)), "{$url} {$co}");
            }
        }
    }
}
