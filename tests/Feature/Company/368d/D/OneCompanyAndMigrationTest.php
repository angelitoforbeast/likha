<?php

namespace Tests\Feature\Company\Slice368dD;

require_once __DIR__ . '/SliceDTestCase.php';

use App\Jobs\ImportBotcakePsidFromGoogleSheet;
use App\Jobs\ImportCancelDetectorFromGoogleSheet;
use App\Models;
use App\Support\Company;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368d slice D: with one company on the server nothing changes (the same SQL, cache keys and lock names; new rows
 * keep host_scope NULL), and the migration adds a nullable column and its index to every table, rerun-safe.
 */
class OneCompanyAndMigrationTest extends SliceDTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_12_368440_add_host_scope_to_sheet_import_tables.php';

    private const MODELS = [
        Models\GsheetGroup::class, Models\GsheetDeletionRun::class, Models\Checker2Setting::class, Models\BotcakePsidSetting::class,
        Models\JntChatblastGsheetSetting::class, Models\CancelDetectorSetting::class, Models\CancelDetectorRun::class,
        Models\ConversationTrackerSetting::class, Models\ConversationTrackerRun::class,
        Models\CancelDetector::class, Models\ConversationTracker::class, Models\ConversationFlowContent::class,
    ];

    /** The statements of $work that read or write a company column (host_scope, a page scope, a run's company). */
    private function companySql(callable $work): array
    {
        return array_values(array_filter($this->sqlOf($work), fn ($s) => preg_match('/host_scope|LOWER\(TRIM\(COALESCE|sync_state/i', $s)));
    }

    public function test_368d_D_one_company_every_model_reads_with_todays_sql(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertSame($model::withoutGlobalScopes()->where('id', '>', 0)->toSql(), $model::query()->where('id', '>', 0)->toSql(), $model);
        }
        // Also with a second company listed but not active, and inside a job of the server's company.
        $this->as('likha', function () {
            foreach (self::MODELS as $model) $this->assertSame($model::withoutGlobalScopes()->toSql(), $model::query()->toSql(), $model);
        });
    }

    public function test_368d_D_one_company_the_screens_add_no_company_sql_and_new_rows_keep_host_scope_null(): void
    {
        $user = $this->userOf('likha');
        $this->rowOf('gsheet_groups', 'likha', ['name' => 'G']);
        $this->rowOf('cancel_detectors', 'likha', ['page_name' => self::L]);
        $this->rowOf('conversation_trackers', 'likha', ['page_name' => self::L, 'response_tracker' => '[MAIN FLOW] x']);

        $sql = $this->companySql(function () use ($user) {
            $this->actingAs($user)->get('/gsheet_groups')->assertOk();
            $this->actingAs($user)->post('/gsheet_groups', ['name' => 'New'])->assertRedirect();
            $this->actingAs($user)->get('/checker_2/gsheet/settings')->assertOk();
            $this->actingAs($user)->get('/botcake/psid/settings')->assertOk();
            $this->actingAs($user)->get('/botcake/psid/import')->assertOk();
            $this->actingAs($user)->post('/botcake/psid/import')->assertRedirect();
            $this->actingAs($user)->get('/jnt/chatblast/gsheet/settings')->assertOk();
            $this->actingAs($user)->get('/conversation/tracker/settings')->assertOk();
            $this->actingAs($user)->get('/conversation/cancel-detector/settings')->assertOk();
            $this->actingAs($user)->post('/conversation/cancel-detector/settings', ['sheet_url' => 'https://docs.google.com/spreadsheets/d/X/edit', 'selected_sheet_name' => 'T'])->assertRedirect();
            $this->actingAs($user)->get('/conversation/cancel-detector/view')->assertOk();
            $this->actingAs($user)->get('/conversation/tracker/view')->assertOk();
            $this->actingAs($user)->get('/conversation/tracker/stats')->assertOk();
            $this->actingAs($user)->get('/conversation/tracker/compare')->assertOk();
            $this->actingAs($user)->postJson('/conversation/tracker/flows/save', ['page_name' => self::L, 'flow_name' => 'F', 'bubbles' => []])->assertOk();
        });
        $this->assertSame([], $sql);

        $this->assertSame([null, null], DB::table('gsheet_groups')->pluck('host_scope')->all());
        $this->assertSame([null], DB::table('cancel_detector_settings')->pluck('host_scope')->all());
        $this->assertNull(DB::table('botcake_psid_import_runs')->value('sync_state'));
    }

    public function test_368d_D_one_company_keeps_todays_cache_keys_and_lock_name_and_imports_every_row(): void
    {
        $this->actingAs($this->userOf('likha'))->get('/conversation/tracker/compare')->assertOk();
        $this->assertTrue(Cache::has('ct_compare_flow_names:' . md5('|||CUSTOMER_REPLY|CUSTOMER ORDERED')));
        $this->assertTrue(Cache::has('ct_compare_flows_by_page:' . md5('||CUSTOMER_REPLY|CUSTOMER ORDERED')));
        $this->assertSame('', Company::cacheSuffix());
        $this->assertSame('botcake-psid-import', ImportBotcakePsidFromGoogleSheet::LOCK_KEY . Company::cacheSuffix());

        // The cancel detector import: every row is the server's (a page with or without a company row, no page at all).
        $setting = $this->rowOf('cancel_detector_settings', 'likha', ['sheet_url' => 'u', 'sheet_id' => 'S', 'selected_sheet_name' => 'Tab']);
        $run = $this->rowOf('cancel_detector_runs', 'likha', ['status' => 'running']);
        DB::table('cancel_detector_run_sheets')->insert(['run_id' => $run, 'setting_id' => $setting, 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
        $written = $read = [];
        $job = new class($run) extends ImportCancelDetectorFromGoogleSheet {
            public $fake;

            protected function sheets(): \Google_Service_Sheets
            {
                return $this->fake;
            }
        };
        $job->fake = $this->fakeSheets([array_pad([self::L, 'Ana', '0917'], 14, ''), array_pad(['Any Page', 'Ben', '0918'], 14, ''), array_pad(['', 'Cara', '0919'], 14, '')], $written, $read);
        $sql = $this->companySql(fn () => $job->handle());

        $this->assertSame([], $sql);
        $this->assertSame([self::L, 'Any Page', null], DB::table('cancel_detectors')->orderBy('id')->pluck('page_name')->all());
        $this->assertSame(['Tab!N2', 'Tab!N3', 'Tab!N4'], $written);
    }

    public function test_368d_D_the_migration_adds_a_nullable_indexed_host_scope_rerun_safe(): void
    {
        $migration = require base_path(self::MIGRATION);
        foreach ($migration::TABLES as $t) {
            $this->assertTrue(Schema::hasColumn($t, 'host_scope'), $t);
            $this->assertContains($t . '_host_scope_index', collect(Schema::getIndexes($t))->pluck('name')->all(), $t);
        }
        $migration->up(); // rerun: nothing left to do, no error

        $migration->down();
        foreach ($migration::TABLES as $t) $this->assertFalse(Schema::hasColumn($t, 'host_scope'), $t);
        $migration->up();
        foreach ($migration::TABLES as $t) $this->assertTrue(Schema::hasColumn($t, 'host_scope'), $t);

        // MySQL: one statement per change, the column INSTANT (never a table copy), the index in place without a lock.
        $this->assertSame('ALTER TABLE `gsheet_groups` ADD COLUMN `host_scope` VARCHAR(20) NULL, ALGORITHM=INSTANT', $migration->columnSql('gsheet_groups'));
        $this->assertSame('ALTER TABLE `gsheet_groups` ADD INDEX `gsheet_groups_host_scope_index` (`host_scope`), ALGORITHM=INPLACE, LOCK=NONE', $migration->indexSql('gsheet_groups'));
        $this->assertStringNotContainsString('UPDATE', file_get_contents(base_path(self::MIGRATION)));
    }
}
