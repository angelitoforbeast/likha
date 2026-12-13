<?php

namespace Tests\Feature\Company\C368b;

require_once __DIR__ . '/TwoCompanies.php';

use App\Http\Controllers\CPPReportController;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Chatblast\ChatblastTestCase;

/**
 * Spec 368b slice C: /ads_manager/cpp (table, Copy snapshot, timeline) and the old /cpp report show and save the signed-in
 * company's pages only (S-368b.1); a one-company server reads them with no company SQL (S-368b.4).
 * Shop L is likha (the default company), Shop I incepxion.
 */
class CppCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    private const DAY = '2026-11-09';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('macro_output', function (Blueprint $t) {
            $t->string('TIMESTAMP')->nullable();
            $t->string('STATUS')->nullable();
        });
        Schema::create('ads_manager_reports', function (Blueprint $t) {
            $t->id();
            $t->date('day')->nullable();
            $t->string('page_name');
            $t->string('ad_id')->nullable();
            $t->decimal('amount_spent_php', 12, 2)->nullable();
            $t->bigInteger('messaging_conversations_started')->nullable();
            $t->bigInteger('impressions')->nullable();
            $t->timestamps();
        });
        Schema::create('upload_logs', function (Blueprint $t) {
            $t->id();
            $t->string('type');
            $t->string('host_scope', 20)->nullable(); // spec 368c (#7)
            $t->timestamps();
        });
        Schema::create('ads_managers', function (Blueprint $t) {
            $t->id();
            $t->string('reporting_starts')->nullable();
            $t->string('page')->nullable();
            $t->decimal('amount_spent', 12, 2)->nullable();
            $t->decimal('cpm', 12, 2)->nullable();
            $t->decimal('cpi', 12, 2)->nullable();
            $t->timestamps();
        });
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_05_13_120000_create_cpp_snapshots_table.php']]);
        $this->travelTo(Carbon::parse(self::DAY . ' 20:00:00', 'Asia/Manila'));
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('HOUR', fn ($v) => $v === null ? null : (int) substr((string) $v, 11, 2), 1);
        $pdo->sqliteCreateFunction('MINUTE', fn ($v) => $v === null ? null : (int) substr((string) $v, 14, 2), 1);

        foreach (['Shop L' => 300, 'Shop I' => 200] as $page => $spend) {
            DB::table('ads_manager_reports')->insert(['day' => self::DAY, 'page_name' => $page, 'ad_id' => 'ad-' . $page,
                'amount_spent_php' => $spend, 'messaging_conversations_started' => 10, 'impressions' => 1000,
                'created_at' => self::DAY . ' 18:00:00', 'updated_at' => self::DAY . ' 18:00:00']);
            DB::table('macro_output')->insert(['PAGE' => $page, 'TIMESTAMP' => '10:15 09-11-2026', 'ts_date' => self::DAY,
                'STATUS' => 'PROCEED', 'ITEM_NAME' => 'Tripod', 'COD' => '499']);
            DB::table('cpp_snapshots')->insert(['snapshot_date' => self::DAY, 'snapshot_bucket' => '7PM', 'snapshot_at' => self::DAY . ' 19:10:00',
                'page_name' => $page, 'page_key' => strtolower(str_replace(' ', '', $page)), 'amount_spent' => $spend, 'orders' => 2,
                'proceed_orders' => 2, 'cpp' => $spend / 2, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('ads_managers')->insert(['reporting_starts' => '2026-11-09', 'page' => $page, 'amount_spent' => $spend, 'cpm' => 10, 'cpi' => 5]);
        }
    }

    private function signIn(?string $co): void
    {
        $u = $this->user('CEO', ($co ?? 'one') . '@example.test');
        if ($co !== null) $this->userCompany($u->id, $co);
        $this->actingAs($u);
    }

    private function matrixPages(): array
    {
        return array_map('strval', array_keys($this->get('/ads_manager/cpp?start=' . self::DAY . '&end=' . self::DAY)->assertOk()->viewData('matrix')));
    }

    public function test_S_368b_1_cpp_table_timeline_and_report_show_only_the_companys_pages(): void
    {
        $this->companyPages(['Shop L' => 'likha', 'Shop I' => 'incepxion']);

        $this->signIn('incepxion');
        $this->assertSame(['Shop I'], $this->matrixPages());
        // (The 11:59PM cell needs the MySQL orders query; sqlite reads no orders there.)
        $j = $this->getJson('/ads_manager/cpp/timeline/data?start=' . self::DAY . '&end=' . self::DAY)->assertOk()->json();
        $this->assertEquals(200, $j['cells']['7PM'][self::DAY]['spent']);
        $this->assertSame(['Shop I'], array_column($this->getJson('/ads_manager/cpp/timeline/detail?date=' . self::DAY . '&bucket=7PM')->json('rows'), 'page_name'));
        $this->assertSame(['Shop I'], array_keys(app(CPPReportController::class)->index()->getData()['matrix']));

        $this->signIn('likha');
        $this->assertSame(['Shop L'], $this->matrixPages());
        $this->assertSame(['Shop L'], array_keys(app(CPPReportController::class)->index()->getData()['matrix']));
    }

    public function test_S_368b_1_copy_snapshot_saves_only_the_companys_pages(): void
    {
        $this->companyPages(['Shop L' => 'likha', 'Shop I' => 'incepxion']);
        DB::table('cpp_snapshots')->delete();

        $this->signIn('incepxion');
        $this->postJson('/ads_manager/cpp/snapshot')->assertOk()->assertJson(['pages_saved' => 1]);
        $this->assertSame(['Shop I'], DB::table('cpp_snapshots')->pluck('page_name')->all());
    }

    public function test_S_368b_4_one_company_reads_both_pages_with_no_company_sql(): void
    {
        $this->signIn(null);
        Company::flush();
        $pages = null;
        $sql = $this->sqlOf(function () use (&$pages) {
            $pages = $this->matrixPages();
            $this->getJson('/ads_manager/cpp/timeline/data?start=' . self::DAY . '&end=' . self::DAY)->assertOk();
            $this->getJson('/ads_manager/cpp/timeline/detail?date=' . self::DAY . '&bucket=7PM')->assertOk();
            app(CPPReportController::class)->index();
        });
        $this->assertSame(['Shop I', 'Shop L'], $pages);
        $this->assertNoCompanySql($sql);
    }
}
