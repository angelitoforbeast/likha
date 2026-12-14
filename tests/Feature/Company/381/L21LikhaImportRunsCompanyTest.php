<?php

namespace Tests\Feature\Company\S381;

use App\Services\Imports\LikhaImportStarter;
use App\Services\NightAstraRun;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L19 and L21: a Likha import run has no company column; it is the company of its sheets' settings
 * (likha_order_settings.host_scope). One company's running Likha import neither blocks nor shows on the other's.
 */
class L21LikhaImportRunsCompanyTest extends JntCompanyTestCase
{
    /** @return int the id of a running run of $co's one sheet */
    private function runningRunOf(string $co): int
    {
        $setting = DB::table('likha_order_settings')->insertGetId(['sheet_id' => 'sheet-' . $co, 'range' => 'A:Z',
            'created_at' => now(), 'updated_at' => now()] + Company::hostColumns($co));
        $run = DB::table('likha_import_runs')->insertGetId(['status' => 'running', 'total_settings' => 1, 'started_at' => now(),
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('likha_import_run_sheets')->insert(['run_id' => $run, 'setting_id' => $setting, 'status' => 'processing',
            'created_at' => now(), 'updated_at' => now()]);

        return $run;
    }

    private function ownSetting(string $co): void
    {
        DB::table('likha_order_settings')->insert(['sheet_id' => 'own-' . $co, 'range' => 'A:Z', 'created_at' => now(), 'updated_at' => now()]
            + Company::hostColumns($co));
    }

    public function test_S_381_1_L21_a_company_with_no_likha_sheet_starts_no_run(): void
    {
        $this->twoCompanies();
        $this->ownSetting('likha');
        $this->signIn('incepxion');

        $starter = app(LikhaImportStarter::class);
        $starter->lockWait = 0;
        $result = Company::as('incepxion', fn () => $starter->start());
        $this->assertFalse($result['started']);
        $this->assertNull($result['run']);
        $this->assertSame(0, DB::table('likha_import_runs')->count(), 'no empty run is left running');

        $this->postJson('/likha_order_import/start')->assertStatus(422)->assertJson(['ok' => false, 'message' => 'No sheet to import.']);
        $this->assertSame(0, DB::table('likha_import_runs')->count());
    }

    public function test_S_381_1_L21_a_likha_import_of_one_company_neither_blocks_nor_shows_on_the_other(): void
    {
        $this->twoCompanies();
        $theirs = $this->runningRunOf('incepxion');
        $this->ownSetting('likha');
        $this->signIn('likha');

        $this->assertNull($this->get('/likha_order_import')->assertOk()->viewData('lastAttemptRun'));
        $this->get('/likha_order_import/status?run_id=' . $theirs)->assertNotFound();

        $starter = app(LikhaImportStarter::class);
        $starter->lockWait = 0;
        $result = Company::as('likha', fn () => $starter->start());
        $this->assertTrue($result['started']);
        $this->assertNotSame($theirs, $result['run']->id);
        $this->assertSame('running', DB::table('likha_import_runs')->where('id', $theirs)->value('status'), 'their run is untouched');

        // incepxion still sees its own run as the running one.
        $again = Company::as('incepxion', fn () => $starter->start());
        $this->assertFalse($again['started']);
        $this->assertSame($theirs, $again['run']->id);
    }

    public function test_S_381_1_L19_the_night_astra_check_waits_only_for_its_own_company_likha_import(): void
    {
        $this->twoCompanies();
        $this->runningRunOf('incepxion');

        $likha = Company::as('likha', fn () => app(NightAstraRun::class)->importCondition());
        $this->assertNotSame('an import was still running (Likha)', $likha['reason']);
        $incepxion = Company::as('incepxion', fn () => app(NightAstraRun::class)->importCondition());
        $this->assertSame('an import was still running (Likha)', $incepxion['reason']);
    }

    public function test_S_381_3_L21_one_company_still_waits_for_its_running_import(): void
    {
        $this->pageOf('Shop L', 'likha');
        $run = $this->runningRunOf('likha');
        $starter = app(LikhaImportStarter::class);
        $starter->lockWait = 0;
        $this->assertSame($run, $starter->start()['run']->id);
        $this->assertSame('an import was still running (Likha)', app(NightAstraRun::class)->importCondition()['reason']);
    }
}
