<?php

namespace Tests\Feature\Company\S381;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L36: the macro import page shows the viewer's company's last attempted and last successful import, never
 * another company's (the view's fallback read every company's runs).
 */
class L36MacroImportLastRunsTest extends JntCompanyTestCase
{
    private function importRun(?string $host, string $status, string $message, string $at): void
    {
        DB::table('macro_import_runs')->insert(['status' => $status, 'total_settings' => 1, 'message' => $message,
            'started_at' => $at, 'finished_at' => $at, 'created_at' => $at, 'updated_at' => $at] + ($host ? ['host_scope' => $host] : []));
    }

    public function test_S_381_1_L36_the_import_page_shows_only_the_viewers_last_runs(): void
    {
        $this->twoCompanies();
        $this->importRun(null, 'done', 'Run L done', '2026-12-01 01:00:00');
        $this->importRun('incepxion', 'done', 'Run I done', '2026-12-02 02:00:00');
        $this->importRun(null, 'failed', 'Run L failed', '2026-12-03 03:00:00');
        $this->importRun('incepxion', 'failed', 'Run I failed', '2026-12-04 04:00:00');

        $this->signIn('likha');
        $l = $this->get('/macro/gsheet/import')->assertOk();
        $l->assertSee('Run L failed')->assertDontSee('Run I failed')->assertSee('2026-12-01 01:00:00')->assertDontSee('2026-12-02 02:00:00');

        $this->signIn('incepxion');
        $i = $this->get('/macro/gsheet/import')->assertOk();
        $i->assertSee('Run I failed')->assertDontSee('Run L failed')->assertSee('2026-12-02 02:00:00')->assertDontSee('2026-12-01 01:00:00');
    }

    public function test_S_381_3_L36_one_company_shows_its_last_runs_as_before(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->importRun(null, 'done', 'Run L done', '2026-12-01 01:00:00');
        $this->importRun(null, 'failed', 'Run L failed', '2026-12-03 03:00:00');

        $this->signIn('likha');
        $this->get('/macro/gsheet/import')->assertOk()->assertSee('Run L failed')->assertSee('2026-12-01 01:00:00');
    }
}
