<?php

namespace Tests\Feature\Company\S368e\E1;

require_once dirname(__DIR__, 2) . '/368d/C/SliceCTestCase.php';

use App\Models\MacroGsheetSetting;
use App\Models\MacroImportRun;
use App\Services\Imports\MacroImportStarter;
use App\Services\NightAstraRun;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368e item 3: a macro import run carries its company (host_scope, NULL = the server's), stamped at its start: the
 * button user's company, or the company a night or n8n run runs as. List, status, cancel, the "already running" check
 * and the night stale close keep to it. The review's proof (368d review 2, Review2HelpersLeakTest): a night run of the
 * second company (no user) counted as the server company's: the server's staff read its sheet URLs and cancelled it.
 */
class MacroRunsCompanyTest extends SliceCTestCase
{
    private MacroImportStarter $starter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->starter = app(MacroImportStarter::class);
        $this->starter->lockWait = 0;
    }

    private function nightRunOf(string $co): MacroImportRun
    {
        Company::runAs($co, fn () => MacroGsheetSetting::create(['gsheet_name' => "{$co} sheet", 'sheet_url' => 'https://docs.google.com/spreadsheets/d/' . strtoupper($co) . '-SECRET',
            'sheet_range' => 'A:Z', 'is_archived' => false]));
        $result = Company::runAs($co, fn () => $this->starter->start(null, 'Night run'));
        $this->assertTrue($result['started']);

        return $result['run'];
    }

    /** The review's proof: failed before (likha read and cancelled incepxion's night run, and its own start was blocked). */
    public function test_368e_3_a_night_run_is_its_company_s(): void
    {
        $this->twoCompanies();
        $run = $this->nightRunOf('incepxion');
        $this->assertSame('incepxion', DB::table('macro_import_runs')->where('id', $run->id)->value('host_scope'));

        $this->signIn('incepxion');
        $this->getJson('/macro/gsheet/import/status?run_id=' . $run->id)->assertOk()->assertSee('INCEPXION-SECRET');
        $this->assertSame($run->id, $this->get('/macro/gsheet/import')->assertOk()->viewData('running')?->id);

        $this->signIn('likha', 'Admin');
        $this->getJson('/macro/gsheet/import/status?run_id=' . $run->id)->assertNotFound();
        $this->assertNull($this->get('/macro/gsheet/import')->assertOk()->viewData('running'));
        $this->postJson('/macro/gsheet/import/cancel');
        $this->assertFalse((bool) MacroImportRun::find($run->id)->cancel_requested, 'the server company cancelled the other company\'s run');

        // It does not block the server company's own start, and the server's run is the server's.
        MacroImportRun::whereKey($run->id)->update(['status' => 'running']);
        $likha = Company::runAs('likha', fn () => $this->starter->start(null, 'Night run'));
        $this->assertTrue($likha['started']);
        $this->assertNull(DB::table('macro_import_runs')->where('id', $likha['run']->id)->value('host_scope'));
        // And incepxion's own "already running" check sees its own run.
        $again = Company::runAs('incepxion', fn () => $this->starter->start(null, 'Night run'));
        $this->assertFalse($again['started']);
        $this->assertSame($run->id, $again['run']->id);
    }

    public function test_368e_3_the_button_and_n8n_stamp_the_company_they_run_as(): void
    {
        $this->twoCompanies();
        $this->signIn('incepxion');
        $this->post('/macro/gsheet/import')->assertRedirect();
        $this->assertSame('incepxion', DB::table('macro_import_runs')->latest('id')->value('host_scope'));

        // n8n: no user, the server's company (the automation key is the server's).
        auth()->logout();
        $n8n = $this->starter->start(null, 'Triggered via n8n');
        $this->assertTrue($n8n['started']);
        $this->assertNull(DB::table('macro_import_runs')->where('id', $n8n['run']->id)->value('host_scope'));
    }

    public function test_368e_3_the_night_stale_close_is_per_company(): void
    {
        $this->twoCompanies();
        $old = now()->subMinutes(MacroImportStarter::STALE_MINUTES + 5);
        $i = DB::table('macro_import_runs')->insertGetId(['status' => 'running', 'started_at' => $old, 'host_scope' => 'incepxion', 'created_at' => $old, 'updated_at' => $old]);
        $l = DB::table('macro_import_runs')->insertGetId(['status' => 'running', 'started_at' => $old, 'host_scope' => null, 'created_at' => $old, 'updated_at' => $old]);

        Company::runAs('likha', fn () => $this->starter->closeStaleRuns('Stale: closed by the night run'));
        $this->assertSame(['failed', 'running'], [DB::table('macro_import_runs')->where('id', $l)->value('status'), DB::table('macro_import_runs')->where('id', $i)->value('status')]);
        Company::runAs('incepxion', fn () => $this->starter->closeStaleRuns('Stale: closed by the night run'));
        $this->assertSame('failed', DB::table('macro_import_runs')->where('id', $i)->value('status'));
    }

    public function test_368e_3_astra_waits_only_for_its_company_s_import(): void
    {
        $this->twoCompanies();
        DB::table('macro_import_runs')->insert(['status' => 'running', 'started_at' => now(), 'host_scope' => 'incepxion', 'created_at' => now(), 'updated_at' => now()]);
        $cond = fn (string $co) => Company::runAs($co, fn () => app(NightAstraRun::class)->importCondition()['reason']);
        $this->assertSame('an import was still running (macro)', $cond('incepxion'));
        $this->assertSame('no finished macro import since midnight', $cond('likha'));
    }

    public function test_368e_3_one_company_today_s_sql(): void
    {
        config(['company.rows' => false]);
        Company::flush();
        MacroGsheetSetting::create(['gsheet_name' => 'S', 'sheet_url' => 'https://docs.google.com/spreadsheets/d/X', 'sheet_range' => 'A:Z', 'is_archived' => false]);
        $sql = $this->sqlOf(function () {
            $this->starter->closeStaleRuns('Stale');
            $this->starter->start(null, 'Night run');
        });
        $text = implode("\n", $sql);
        $this->assertStringNotContainsString('host_scope', $text);
        $this->assertStringContainsString('insert into "macro_import_runs" ("started_by", "status", "started_at", "total_settings", "processed_settings", "total_processed", "total_inserted", "total_updated", "total_skipped", "message", "updated_at", "created_at")', $text);
        $this->assertNull(DB::table('macro_import_runs')->value('host_scope'));
    }
}
