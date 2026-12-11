<?php

namespace Tests\Feature\Company\S368c;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Spec 368c merge: the migrations of the four slices run in file order on a fresh database (after every older migration
 * that runs on sqlite), each is recorded once, and each runs again without an error (rerun-safe). The MySQL statements
 * (ALGORITHM=INSTANT, INPLACE, the one-ALTER index swaps) are checked by each slice's own SQL tests.
 */
class MigrationsTest extends TestCase
{
    public const NEW = [
        '2026_12_11_368210_widen_chatblast_campaigns_kind_unique',
        '2026_12_11_368310_add_host_scope_to_notes_cards_and_download_logs',
        '2026_12_11_368320_create_macro_output_pages_table',
        '2026_12_11_368330_seed_order_channel_prefixes',
        '2026_12_11_369410_add_host_scope_to_jnt_ads_gpt_tables',
        '2026_12_11_369420_widen_jnt_track_sync_runs_kind',
        '2026_12_11_369430_add_host_scope_to_jnt_waybill_tables',
        '2026_12_11_369440_add_host_scope_index_to_jnt_waybill_tables',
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
}
