<?php

namespace Tests\Feature\Company\S368c;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Spec 368c merge: the migrations of the four slices run in file order on a fresh database (after every older migration
 * that runs on sqlite), each is recorded once, and each runs again without an error (rerun-safe). The MySQL statements
 * (ALGORITHM=INSTANT, INPLACE, the index swaps) are checked by each slice's own SQL tests and, for 369410, here.
 */
class MigrationsTest extends TestCase
{
    /** Release review: the from_jnts index is not in this release (database/migrations/later/, run when a second company starts). */
    public const LATER = '2026_12_11_369440_add_host_scope_index_to_jnt_waybill_tables';

    public const NEW = [
        '2026_12_11_368210_widen_chatblast_campaigns_kind_unique',
        '2026_12_11_368310_add_host_scope_to_notes_cards_and_download_logs',
        '2026_12_11_368320_create_macro_output_pages_table',
        '2026_12_11_368330_seed_order_channel_prefixes',
        '2026_12_11_369410_add_host_scope_to_jnt_ads_gpt_tables',
        '2026_12_11_369420_widen_jnt_track_sync_runs_kind',
        '2026_12_11_369430_add_host_scope_to_jnt_waybill_tables',
        '2026_12_11_369450_add_page_id_and_host_scope_to_ad_tables',
        '2026_12_11_372100_add_host_scope_to_night_run_steps',
    ];

    public function test_the_368c_migrations_run_in_order_once_and_again(): void
    {
        config(['company.default' => 'likha', 'company.rows' => true]);
        $migrator = app('migrator');
        if (!$migrator->repositoryExists()) $migrator->getRepository()->createRepository();
        $files = glob(base_path('database/migrations/*.php'));
        sort($files);
        $failed = [];
        foreach ($files as $file) {
            try {
                $migrator->run([$file]);
            } catch (\Throwable $e) {
                // An older MySQL-only migration (data fixes, MODIFY, information_schema) is not run on sqlite; a 368c one must run.
                if (in_array(basename($file, '.php'), self::NEW, true)) $failed[basename($file)] = $e->getMessage();
            }
        }
        $this->assertSame([], $failed);

        $ran = DB::table('migrations')->whereIn('migration', self::NEW)->orderBy('id')->pluck('migration')->all();
        $this->assertSame(self::NEW, $ran, 'each once, in file order');

        foreach (self::NEW as $name) {
            $m = require base_path('database/migrations/' . $name . '.php');
            $m->up(); // again: every step checks what it makes first
        }
        $this->assertArrayNotHasKey(self::LATER, $migrator->getMigrationFiles([database_path('migrations')]), 'plain migrate does not scan migrations/later');
        $this->assertFileExists(database_path('migrations/later/' . self::LATER . '.php'));
        $this->assertFalse(DB::table('migrations')->where('migration', self::LATER)->exists());
        $this->assertNotContains('idx_from_jnts_host_submission', collect(Schema::getIndexes('from_jnts'))->pluck('name')->all());
        foreach (['from_jnts', 'from_jnts_2', 'address_notes', 'card_statements', 'night_run_steps', 'sender_addresses', 'upload_logs'] as $t) {
            $this->assertTrue(Schema::hasColumn($t, 'host_scope'), $t);
        }
        $this->assertTrue(Schema::hasColumns('ads_manager_reports', ['page_id', 'host_scope']));
        $this->assertTrue(Schema::hasTable('macro_output_pages'));
        $this->assertFalse(Schema::hasColumn('macro_output', 'host_scope'), 'macro_output is not altered');
        $this->assertFalse(Schema::hasColumn('macro_output', 'page_id'), 'macro_output is not altered');
    }

    /** Reviewer's answer 1: 369410 writes nothing into existing rows; they keep NULL (= the server's company). */
    public function test_369410_leaves_existing_rows_null(): void
    {
        config(['company.default' => 'likha', 'company.rows' => true]);
        $migrator = app('migrator');
        if (!$migrator->repositoryExists()) $migrator->getRepository()->createRepository();
        foreach (['2026_02_03_235405_create_sender_addresses_table', '2026_05_04_000001_create_page_item_settings_log_table'] as $name) {
            $migrator->run([base_path('database/migrations/' . $name . '.php')]);
        }
        $id = DB::table('sender_addresses')->insertGetId(['jnt_sender_phone' => '0917', 'created_at' => now(), 'updated_at' => now()]);

        $m = require base_path('database/migrations/2026_12_11_369410_add_host_scope_to_jnt_ads_gpt_tables.php');
        $m->up();
        $m->up();

        $this->assertTrue(Schema::hasColumn('sender_addresses', 'host_scope'));
        $this->assertNull(DB::table('sender_addresses')->where('id', $id)->value('host_scope'));
    }

    /** Release review: 369410 on MySQL is one statement per part, each INPLACE with LOCK=NONE (never a table copy). */
    public function test_369410_mysql_statements_are_separate_and_online(): void
    {
        $m = require base_path('database/migrations/2026_12_11_369410_add_host_scope_to_jnt_ads_gpt_tables.php');
        $online = ', ALGORITHM=INPLACE, LOCK=NONE';

        $this->assertSame('ALTER TABLE `upload_logs` ADD COLUMN `host_scope` VARCHAR(20) NULL' . $online, $m->stepSql('upload_logs', 'column'));
        $this->assertSame('ALTER TABLE `upload_logs` ADD INDEX `upload_logs_host_scope_index` (`host_scope`)' . $online, $m->stepSql('upload_logs', 'index'));
        $this->assertSame("ALTER TABLE `gpt_video_analyses` ADD COLUMN `host_key` VARCHAR(20) GENERATED ALWAYS AS (COALESCE(`host_scope`, '')) VIRTUAL" . $online,
            $m->stepSql('gpt_video_analyses', 'key'));
        $this->assertSame('ALTER TABLE `gpt_video_analyses` DROP INDEX `gpt_video_analyses_file_sha256_unique`, '
            . 'ADD UNIQUE `gpt_video_analyses_sha_company_unique` (`file_sha256`, `host_key`)' . $online,
            $m->stepSql('gpt_video_analyses', 'unique', 'gpt_video_analyses_file_sha256_unique'));
        $this->assertSame('ALTER TABLE `gpt_video_analyses` ADD UNIQUE `gpt_video_analyses_sha_company_unique` (`file_sha256`, `host_key`)' . $online,
            $m->stepSql('gpt_video_analyses', 'unique'));
    }
}
