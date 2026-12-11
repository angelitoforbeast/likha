<?php

namespace Tests\Feature\Company\S368c4;

use App\Console\Commands\AutoChatblast;
use App\Jobs\LoadStagingV2;
use App\Models\SenderAddress;
use App\Services\Jnt\JntRows;
use App\Support\Company;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../../368b/D/JntCompanyTestCase.php';

/**
 * Spec 368c slice 4: the J&T waybill rows carry their company (amendment 1), the sender address, GPT history and campaign
 * assignments are per company (#10, #8, #9), and the track sync starts once per active company (#13). Shop L is likha's
 * (the server's default company), Shop I incepxion's.
 */
class JntCompanyRowsTest extends JntCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    public function test_A1_the_row_company_is_its_host_scope_not_its_sender(): void
    {
        $this->jnt('Sender I', ['waybill_number' => 'OLD1', 'host_scope' => null]);        // an old row: the server's own company
        $this->jnt('Sender L', ['waybill_number' => 'NEW1', 'host_scope' => 'incepxion']); // written by an incepxion upload

        $this->signIn('incepxion');
        $wbs = collect($this->get('/jnt/dashboard')->assertOk()->viewData('data')->items())->pluck('waybill_number')->all();
        $this->assertSame(['NEW1'], $wbs);

        $this->signIn('likha');
        $wbs = collect($this->get('/jnt/dashboard')->assertOk()->viewData('data')->items())->pluck('waybill_number')->all();
        $this->assertSame(['OLD1'], $wbs);
    }

    public function test_A1_an_upload_stamps_the_uploaders_company_and_never_overwrites_another_companys_row(): void
    {
        $this->jnt('Sender I', ['waybill_number' => 'WBI', 'host_scope' => 'incepxion', 'status' => 'In Transit']);

        $this->signIn('likha');
        $this->post('/jnt_update', ['jsonData' => json_encode([
            ['Waybill Number' => 'WBI', 'Sender' => 'Sender I', 'Status' => 'Delivered'], // incepxion's: left alone
            ['Waybill Number' => 'WBN', 'Sender' => 'Unmapped shop', 'Status' => 'In Transit'], // new: likha's (NULL)
        ])])->assertRedirect();

        $this->assertSame('In Transit', DB::table('from_jnts')->where('waybill_number', 'WBI')->value('status'));
        $this->assertTrue(DB::table('from_jnts')->where('waybill_number', 'WBN')->whereNull('host_scope')->exists());
    }

    public function test_A1_the_v2_load_stamps_another_companys_run_and_not_the_default(): void
    {
        $job = new LoadStagingV2(1);
        $load = fn (?string $co) => DB::pretend(fn () => (fn () => $this->loadCsv('/tmp/x.csv', $co))->call($job));

        $sql = implode("\n", array_column($load('incepxion'), 'query'));
        $this->assertStringContainsString("host_scope          = 'incepxion'", $sql);
        $this->assertStringNotContainsString('host_scope', implode("\n", array_column($load(null), 'query')));
    }

    public function test_A1_owns_reads_null_as_the_servers_own_company(): void
    {
        $this->assertTrue(JntRows::owns(null, 'likha'));
        $this->assertTrue(JntRows::owns(' ', 'likha'));
        $this->assertFalse(JntRows::owns(null, 'incepxion'));
        $this->assertTrue(JntRows::owns('incepxion', 'incepxion'));
        $this->assertFalse(JntRows::owns('incepxion', 'likha'));
        $this->assertSame([], JntRows::stamp('likha'));
        $this->assertSame(['host_scope' => 'incepxion'], JntRows::stamp('incepxion'));
    }

    public function test_A1_migrations_add_the_column_instant_and_the_index_online_and_rerun_safely(): void
    {
        $col = require base_path('database/migrations/2026_12_11_369430_add_host_scope_to_jnt_waybill_tables.php');
        $this->assertSame('ALTER TABLE `from_jnts` ADD COLUMN `host_scope` VARCHAR(20) NULL, ALGORITHM=INSTANT', $col->addSql('from_jnts'));
        $idx = require base_path('database/migrations/later/2026_12_11_369440_add_host_scope_index_to_jnt_waybill_tables.php');
        $this->assertSame('CREATE INDEX `idx_from_jnts_host_submission` ON `from_jnts` (`host_scope`, `submission_time`) ALGORITHM=INPLACE LOCK=NONE',
            $idx->createSql('from_jnts', 'idx_from_jnts_host_submission'));

        $col->up();
        $idx->up(); // 369440 is in migrations/later (not run by migrate): this builds the index; 369430 ran in setUp
        foreach ($col::TABLES as $t) $this->assertTrue(Schema::hasColumn($t, 'host_scope'), $t);
        foreach ($idx::INDEXES as $t => $name) {
            $this->assertContains($name, collect(Schema::getIndexes($t))->pluck('name')->all(), $t);
        }
    }

    public function test_A4_one_company_the_jnt_reads_and_upload_add_no_company_sql(): void
    {
        config(['company.rows' => false]);
        Company::flush();
        $this->jnt('Sender L', ['waybill_number' => 'WBL1']);
        $this->signIn('likha');
        DB::enableQueryLog();
        $this->get('/jnt/dashboard')->assertOk();
        $this->get('/jnt/status-summary?date=2026-12-01')->assertOk();
        $this->get('/jnt/sales-declaration?month=2026-12')->assertOk();
        $this->post('/jnt_update', ['jsonData' => json_encode([['Waybill Number' => 'WBL1', 'Sender' => 'Sender L', 'Status' => 'Delivering'],
            ['Waybill Number' => 'WBL2', 'Sender' => 'Sender L', 'Status' => 'In Transit']])]);
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        $this->assertStringNotContainsString('host_scope', $sql);
        $this->assertSame('Delivering', DB::table('from_jnts')->where('waybill_number', 'WBL1')->value('status'));
    }

    public function test_13_the_track_sync_starts_once_per_active_company(): void
    {
        Process::fake();
        config(['services.jnt.track_sync_auto' => true]);
        $this->travelTo(Carbon::parse('2026-12-11 10:25:00', 'Asia/Manila'));

        // Each company has its own switch (a per-company setting): both on.
        foreach (['likha', 'incepxion'] as $co) Company::as($co, fn () => \App\Models\AppSetting::set(\App\Services\Jnt\JntAutoTrackSync::SETTING, '1'));
        app(AutoChatblast::class)->startTrackSyncs();
        $runs = [];
        Process::assertRanTimes(function (PendingProcess $p) use (&$runs) {
            $runs[] = (string) $p->command;

            return str_contains((string) $p->command, 'jnt:track-sync-auto');
        }, 2);
        $this->assertStringNotContainsString('--company', $runs[0]);                   // the default company: today's line
        $this->assertMatchesRegularExpression('/jnt:track-sync-auto --company=.incepxion./', $runs[1]);
    }

    public function test_13_one_company_starts_the_track_sync_once_as_before(): void
    {
        config(['company.rows' => false, 'services.jnt.track_sync_auto' => true]);
        Company::flush();
        Process::fake();
        $this->travelTo(Carbon::parse('2026-12-11 10:25:00', 'Asia/Manila'));

        app(AutoChatblast::class)->startTrackSyncs();
        Process::assertRanTimes(fn (PendingProcess $p) => str_ends_with(trim((string) $p->command), 'artisan jnt:track-sync-auto > /dev/null 2>&1 &'), 1);
    }

    public function test_10_each_company_books_with_its_own_latest_sender_address(): void
    {
        $l1 = DB::table('sender_addresses')->insertGetId(['jnt_sender_address' => 'Likha old', 'created_at' => now(), 'updated_at' => now()]);
        $i1 = DB::table('sender_addresses')->insertGetId(['jnt_sender_address' => 'Incepxion', 'host_scope' => 'incepxion', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertGreaterThan($l1, $i1);

        $this->assertSame('Incepxion', SenderAddress::latestForPage('Shop I')->jnt_sender_address);
        $this->assertSame('Likha old', SenderAddress::latestForPage('Shop L')->jnt_sender_address);
        $this->assertSame('Likha old', Company::as('likha', fn () => SenderAddress::latestFor())->jnt_sender_address);
    }

    public function test_8_gpt_history_lists_only_the_companys_generations(): void
    {
        foreach (['likha' => null, 'incepxion' => 'incepxion'] as $name => $host) {
            DB::table('gpt_ad_generations')->insert(['product_name' => 'P ' . $name, 'product_description' => 'd', 'output_variants' => '[]',
                'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->signIn('incepxion');
        $rows = $this->get('/gpt-ad-generator/history')->assertOk()->viewData('rows');
        $this->assertSame(['P incepxion'], collect($rows->items())->pluck('product_name')->all());
    }

    public function test_9_a_campaign_assignment_of_another_company_is_neither_listed_nor_written(): void
    {
        DB::table('campaign_assignments')->insert(['campaign_id' => 'c1', 'note' => 'theirs', 'host_scope' => 'incepxion', 'created_at' => now(), 'updated_at' => now()]);

        $this->signIn('likha');
        $this->assertEquals(new \stdClass(), (object) $this->getJson('/ads_manager/campaigns/assignments?campaign_ids=c1')->assertOk()->json('assignments'));
        $this->postJson('/ads_manager/campaigns/assignments', ['campaign_id' => 'c1', 'note' => 'mine'])->assertNotFound();
        $this->assertSame('theirs', DB::table('campaign_assignments')->where('campaign_id', 'c1')->value('note'));

        $this->signIn('incepxion');
        $this->assertSame('theirs', $this->getJson('/ads_manager/campaigns/assignments?campaign_ids=c1')->assertOk()->json('assignments.c1.note'));
    }
}
