<?php

namespace Tests\Feature\MetaAds;

require_once __DIR__ . '/../Company/368b/C/TwoCompanies.php';

use App\Models\UploadLog;
use App\Services\MetaAds\HourlySpend;
use App\Services\MetaAds\Sync;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Company\C368b\TwoCompanies;

/**
 * Spec 430 A. The scheduled meta-ads:hourly skips while a sync of the same company is queued or running, or ended less
 * than 15 minutes ago: both on Meta together tripped the app's request limit and the sync lost accounts. A dead sync
 * (older than the overlap window) and another company's sync do not block it. No real Meta call.
 */
class MetaAdsHourlyNearSyncTest extends MetaAdsTestCase
{
    use TwoCompanies;

    /** @var list<string> */
    private array $insights = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_05_13_120000_create_cpp_snapshots_table.php']]);
        if (!\Illuminate\Support\Facades\Schema::hasColumn('upload_logs', 'host_scope')) {
            \Illuminate\Support\Facades\Schema::table('upload_logs', fn (\Illuminate\Database\Schema\Blueprint $t) => $t->string('host_scope', 20)->nullable());
        }
        $this->travelTo(Carbon::parse('2026-10-21 15:10:00', 'Asia/Manila'));
        Http::fake(function (Request $req) {
            $path = trim(preg_replace('#^/v25\.0#', '', (string) parse_url($req->url(), PHP_URL_PATH)), '/');
            $this->insights[] = $path;

            return Http::response(['data' => []]);
        });
    }

    private function ready(): void
    {
        Sync::setWriteMode(true);
        Sync::setAccounts(['111']);
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
    }

    /** A sync row as Sync::startLog and the sync write it: started $ago minutes back, finished $endedAgo minutes back (or not). */
    private function sync(int $ago, ?int $endedAgo = null, string $status = 'processing'): UploadLog
    {
        $log = Sync::startLog('2026-10-14', '2026-10-21', null);
        $log->forceFill(['status' => $endedAgo === null ? $status : 'done', 'created_at' => now()->subMinutes($ago),
            'finished_at' => $endedAgo === null ? null : now()->subMinutes($endedAgo)])->save();

        return $log;
    }

    private function hourly(): UploadLog
    {
        Artisan::call('meta-ads:hourly', ['--scheduled' => true]);

        return UploadLog::withoutGlobalScopes()->where('type', HourlySpend::LOG_TYPE)->orderByDesc('id')->firstOrFail();
    }

    public function test_430_A1_a_sync_running_skips_the_hourly_with_a_log_row_and_no_meta_call(): void
    {
        $this->ready();
        $this->sync(10);
        Log::spy();

        $log = $this->hourly();

        $this->assertSame([], $this->insights, 'Meta is not asked');
        $this->assertSame(['skipped', 'Meta sync: sync running, run skipped'], [$log->status, $log->error_message]);
        $this->assertNotNull($log->finished_at);
        $this->assertStringContainsString('skipped', Artisan::output());
        Log::shouldHaveReceived('info')->withArgs(fn ($msg, $ctx = []) => $msg === 'MetaAds hourly: run skipped' && ($ctx['reason'] ?? null) === 'sync running');
    }

    public function test_430_A1_a_queued_sync_counts_as_running(): void
    {
        $this->ready();
        $this->sync(1, null, 'queued');

        $this->assertSame('Meta sync: sync running, run skipped', $this->hourly()->error_message);
        $this->assertSame([], $this->insights);
    }

    public function test_430_A2_a_sync_that_ended_less_than_15_minutes_ago_skips_the_hourly(): void
    {
        $this->ready();
        $this->sync(25, 14);

        $log = $this->hourly();

        $this->assertSame(['skipped', 'Meta sync: sync just finished, run skipped'], [$log->status, $log->error_message]);
        $this->assertSame([], $this->insights);
    }

    public function test_430_A3_no_sync_running_and_none_in_the_last_15_minutes_runs_as_today(): void
    {
        $this->ready();
        $this->sync(40, 16); // ended 16 minutes ago

        $log = $this->hourly();

        $this->assertSame(['act_111/insights'], $this->insights);
        $this->assertSame('done', $log->status);
        $this->assertNull($log->error_message);
    }

    public function test_430_A3_no_sync_at_all_runs_and_a_backfill_by_hand_is_not_held(): void
    {
        $this->ready();
        $this->assertSame('done', $this->hourly()->status);
        $this->assertSame(['act_111/insights'], $this->insights);

        // A run by hand (--date) is the owner's own ask: not held by a running sync.
        $this->sync(5);
        Artisan::call('meta-ads:hourly', ['--date' => '2026-10-20']);
        $this->assertSame(['act_111/insights', 'act_111/insights'], $this->insights);
    }

    public function test_430_A4_a_sync_of_the_other_company_does_not_hold_this_companys_hourly(): void
    {
        $this->companyPages(['Page P1' => 'likha', 'Page I1' => 'incepxion']);
        $ana = $this->user('Marketing', 'ana@example.test');
        $this->userCompany($ana->id, 'likha');
        $this->connect($ana, self::TOKEN_ANA, ['111']);
        Company::as('likha', function () {
            Sync::setWriteMode(true);
            Sync::setAccounts(['111']);
        });
        Company::as('incepxion', fn () => $this->sync(10));
        $this->assertNotNull(Company::as('incepxion', fn () => Sync::running()), 'the other company\'s sync is running');

        $log = Company::as('likha', fn () => $this->hourly());

        $this->assertSame(['act_111/insights'], $this->insights);
        $this->assertSame('done', $log->status);
    }

    public function test_430_A5_a_crashed_sync_older_than_the_overlap_window_does_not_block(): void
    {
        $this->ready();
        $this->sync(Sync::OVERLAP_MINUTES + 1); // still "processing", never finished

        $log = $this->hourly();

        $this->assertSame('done', $log->status);
        $this->assertSame(['act_111/insights'], $this->insights);
    }
}
