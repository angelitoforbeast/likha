<?php

namespace Tests\Feature\Company\Slice368dD;

require_once __DIR__ . '/SliceDTestCase.php';
require_once dirname(__DIR__, 3) . '/Botcake/FakeBotcakePsidSheet.php';

use App\Jobs\ImportBotcakePsidFromGoogleSheet;
use App\Services\BotcakePsidSheet;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Botcake\FakeBotcakePsidSheet;

/**
 * Spec 368d slice D, items 2 and 4: the Botcake PSID sheet import runs as one company: its own settings and runs, its
 * own lock, the waiting PSIDs and sheet rows of its own pages only.
 */
class PsidSheetImportCompanyTest extends SliceDTestCase
{
    private FakeBotcakePsidSheet $sheet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->sheet = new FakeBotcakePsidSheet();
        $this->app->instance(BotcakePsidSheet::class, $this->sheet);
    }

    private function setting(string $co, string $sheetId): int
    {
        return $this->rowOf('botcake_psid_settings', $co, ['gsheet_name' => $sheetId, 'sheet_url' => "https://docs.google.com/spreadsheets/d/{$sheetId}/edit", 'sheet_range' => 'PSID!A:J']);
    }

    private function waiting(string $page): int
    {
        return (int) DB::table('botcake_psids')->insertGetId(['setting_id' => 0, 'page' => $page, 'fb_name' => 'Ana ' . $page, 'psid' => 'P' . crc32($page),
            'sheet_date' => '', 'status' => 'waiting', 'first_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function sheetRun(string $co): int
    {
        return $this->as($co, fn () => \App\Models\BotcakePsidImportRun::create(['status' => 'running'] + ImportBotcakePsidFromGoogleSheet::runCompany())->id);
    }

    public function test_368d_D4_the_import_reads_its_companys_settings_and_writes_only_rows_of_its_pages(): void
    {
        $this->setting('likha', 'SHEETL');
        $this->setting('incepxion', 'SHEETI');
        $this->sheet->put('SHEETL', 'PSID', [[self::L, 'Ana', 'P1', '']]);
        $this->sheet->put('SHEETI', 'PSID', [[self::I, 'Ben', 'P2', ''], [self::L, 'Cara', 'P3', '']]);
        $l = $this->waiting(self::L);
        $i = $this->waiting(self::I);

        $run = $this->sheetRun('incepxion');
        $this->as('incepxion', fn () => (new ImportBotcakePsidFromGoogleSheet(null, $run))->handle());

        $this->assertNotSame('', $this->sheet->rows('SHEETI', 'PSID')[2][9]);   // Shop I's row recorded
        $this->assertSame('', $this->sheet->rows('SHEETI', 'PSID')[3][9]);      // Shop L's row left alone
        $this->assertSame('', $this->sheet->rows('SHEETL', 'PSID')[2][9]);      // likha's sheet not touched
        $this->assertSame([self::I], DB::table('botcake_psids')->where('psid', '<>', '')->where('setting_id', '>', 0)->pluck('page')->all());
        // Only incepxion's waiting PSIDs were retried.
        $this->assertNull(DB::table('botcake_psids')->where('id', $l)->value('last_checked_at'));
        $this->assertNotNull(DB::table('botcake_psids')->where('id', $i)->value('last_checked_at'));
    }

    public function test_368d_D4_each_company_has_its_own_import_lock_and_the_server_keeps_todays_name(): void
    {
        $this->setting('incepxion', 'SHEETI');
        $this->sheet->put('SHEETI', 'PSID', [[self::I, 'Ben', 'P2', '']]);

        // likha's import running (today's lock name) does not stop incepxion's.
        $held = Cache::lock(ImportBotcakePsidFromGoogleSheet::LOCK_KEY, 60);
        $this->assertTrue($held->get());
        $run = $this->sheetRun('incepxion');
        $this->as('incepxion', fn () => (new ImportBotcakePsidFromGoogleSheet(null, $run))->handle());
        $this->assertNotSame('', $this->sheet->rows('SHEETI', 'PSID')[2][9]);
        $held->release();

        // incepxion's own lock held: its next import is skipped.
        $own = Cache::lock(ImportBotcakePsidFromGoogleSheet::LOCK_KEY . ':incepxion', 60);
        $this->assertTrue($own->get());
        $run2 = $this->sheetRun('incepxion');
        $this->as('incepxion', fn () => (new ImportBotcakePsidFromGoogleSheet(null, $run2))->handle());
        $this->assertStringStartsWith('Skipped', (string) DB::table('botcake_psid_import_runs')->where('id', $run2)->value('last_message'));
        $own->release();
    }

    public function test_368d_D2_the_import_screen_and_run_status_show_only_the_users_company_runs(): void
    {
        $theirs = $this->sheetRun('likha');
        $user = $this->userOf('incepxion');

        $this->actingAs($user)->post('/botcake/psid/import')->assertRedirect();
        $mine = (int) DB::table('botcake_psid_import_runs')->max('id');
        $this->assertSame('incepxion', json_decode((string) DB::table('botcake_psid_import_runs')->where('id', $mine)->value('sync_state'), true)['company'] ?? null);
        Bus::assertDispatched(ImportBotcakePsidFromGoogleSheet::class);

        $this->actingAs($user)->getJson("/botcake/psid/import/status/{$theirs}")->assertNotFound();
        $this->actingAs($user)->getJson("/botcake/psid/import/status/{$mine}")->assertOk();
        $this->assertSame($mine, $this->actingAs($user)->get('/botcake/psid/import')->assertOk()->viewData('latestRun')->id);

        // The server's company (the owner) keeps its runs and today's run rows (no company written).
        $likha = $this->userOf('likha');
        $this->assertSame($theirs, $this->actingAs($likha)->get('/botcake/psid/import')->assertOk()->viewData('latestRun')->id);
        $this->assertNull(DB::table('botcake_psid_import_runs')->where('id', $theirs)->value('sync_state'));
        $this->actingAs($likha)->getJson("/botcake/psid/import/status/{$mine}")->assertNotFound();
    }

    public function test_368d_D4_the_import_command_takes_the_company_option(): void
    {
        $this->artisan('botcake:psid-import --company=incepxion')->assertSuccessful();
        $run = DB::table('botcake_psid_import_runs')->orderByDesc('id')->first();
        $this->assertSame('incepxion', json_decode((string) $run->sync_state, true)['company'] ?? null);

        $this->artisan('botcake:psid-import')->assertSuccessful();
        $this->assertNull(DB::table('botcake_psid_import_runs')->orderByDesc('id')->value('sync_state'));
        $this->artisan('botcake:psid-backfill --company=incepxion')->assertSuccessful();
    }
}
