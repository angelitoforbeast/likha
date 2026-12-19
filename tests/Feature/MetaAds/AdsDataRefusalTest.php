<?php

namespace Tests\Feature\MetaAds;

use App\Jobs\ProcessAdsManagerReportsUpload;
use App\Models\UploadLog;
use App\Services\MetaAds\DataHealth;
use App\Services\MetaAds\Sync;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Ang mas mababang numero (spend, impressions, reach, …) para sa nakatabing (day, ad_id) ay tinatanggihan para sa buong
 * row mula sa upload, at itinatala (sino, anong row, anong numero: nakatabi vs dumating). Spec 434: ang Meta API sync ay
 * hindi tinatanggihan (Meta ang source), isinusulat ang buong row.
 */
class AdsDataRefusalTest extends MetaAdsTestCase
{
    private const DAY = '2026-10-20';

    private function stored(array $extra = []): void
    {
        DB::table('ads_manager_reports')->insert($extra + [
            'day' => self::DAY, 'ad_id' => 'a1', 'page_name' => 'Page P1', 'campaign_name' => 'Old camp', 'amount_spent_php' => 100,
            'impressions' => 1500, 'reach' => 900, 'results' => 12, 'link_clicks' => 33, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function upload(string $spend, string $impressions, ?int $userId = null, string $clicks = '33'): UploadLog
    {
        Storage::fake('local');
        $path = 'uploads/ads_manager_reports/t.xlsx';
        Storage::disk('local')->makeDirectory('uploads/ads_manager_reports');
        $writer = new \OpenSpout\Writer\XLSX\Writer();
        $writer->openToFile(Storage::disk('local')->path($path));
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues(['Day', 'Ad ID', 'Account ID', 'Campaign ID', 'Ad set ID', 'Page name', 'Page ID', 'Campaign name',
            'Ad set name', 'Amount spent (PHP)', 'Impressions', 'Reach', 'Results', 'Result type', 'Link clicks', '3-second video plays', 'ThruPlays', 'Video plays at 50%']));
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([self::DAY, 'a1', '111', 'c1', 'as1', 'Page P1', 'p1', 'New camp', 'Adset', $spend,
            $impressions, '900', '12', 'Messaging conversations started', $clicks, '', '', '']));
        $writer->close();
        $log = UploadLog::create(['type' => 'ads_manager_reports', 'disk' => 'local', 'path' => $path, 'original_name' => 't.xlsx',
            'status' => 'queued', 'user_id' => $userId]);
        (new ProcessAdsManagerReportsUpload($path, $userId, $log->id))->handle();

        return $log->fresh();
    }

    private function row(): array
    {
        $r = DB::table('ads_manager_reports')->where('ad_id', 'a1')->first();

        return [(float) $r->amount_spent_php, (int) $r->impressions, $r->campaign_name];
    }

    public function test_S_178_3_an_upload_with_lower_impressions_keeps_the_whole_row_and_records_the_refusal(): void
    {
        $this->stored();
        $staff = $this->user('Marketing', 'staff@example.test');

        $log = $this->upload('120', '1400', $staff->id);

        $this->assertSame([100.0, 1500, 'Old camp'], $this->row(), 'walang kalahating update: luma pa rin ang spend at pangalan');
        $this->assertSame(['done', 0, 0], [$log->status, (int) $log->inserted, (int) $log->updated]);
        $this->assertSame([[
            'day' => self::DAY, 'ad_id' => 'a1', 'account' => '111', 'metrics' => ['impressions' => ['stored' => 1500, 'incoming' => 1400]],
        ]], DataHealth::refusals([$log->id])[$log->id]['rows']);
        $ref = UploadLog::where('type', DataHealth::REFUSED_TYPE)->first();
        $this->assertSame([1, $staff->id, 'upload', $log->id], [(int) $ref->error_rows, (int) $ref->user_id, $ref->protected_details['source'], $ref->protected_details['log_id']]);

        $this->actingAs($this->user('CEO'))->get('/ads_manager/report')->assertSee('1 row refused (lower values)')->assertSee('impressions 1,500 → 1,400');
    }

    public static function notLower(): array
    {
        return ['equal' => ['100', '1500', 100.0, 1500], 'higher' => ['120', '1600', 120.0, 1600]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notLower')]
    public function test_S_178_3_an_upload_with_equal_or_higher_values_updates_the_row(string $spend, string $impr, float $wantSpend, int $wantImpr): void
    {
        $this->stored();

        $log = $this->upload($spend, $impr);

        $this->assertSame([$wantSpend, $wantImpr, 'New camp'], $this->row());
        $this->assertSame(1, (int) $log->updated);
        $this->assertSame([], DataHealth::refusals([$log->id]));
    }

    public function test_S_178_3_a_zero_against_a_stored_value_refuses_the_row(): void
    {
        $this->stored();

        $log = $this->upload('120', '1600', null, '0');

        $this->assertSame([100.0, 1500, 'Old camp'], $this->row());
        $this->assertSame(['link_clicks' => ['stored' => 33, 'incoming' => 0]], DataHealth::refusals([$log->id])[$log->id]['rows'][0]['metrics']);
    }

    public function test_S_178_3_a_blank_metric_cell_keeps_that_column_and_updates_the_rest_without_a_refusal(): void
    {
        $this->stored();

        $log = $this->upload('120', '1600', null, '');

        $this->assertSame([120.0, 1600, 'New camp'], $this->row());
        $this->assertSame(33, (int) DB::table('ads_manager_reports')->where('ad_id', 'a1')->value('link_clicks'));
        $this->assertSame([], DataHealth::refusals([$log->id]));
    }

    /**
     * Spec 434 (was S_178_3 "a sync row with lower impressions keeps the whole row"): through the Meta API Meta's numbers
     * are the source, so a lower number is saved with the rest of the row and nothing is refused.
     */
    public function test_S_434_1_a_sync_now_row_with_lower_impressions_is_saved_and_nothing_is_refused(): void
    {
        $this->stored();
        $ana = $this->syncSetup(['impressions' => '1200']);
        $this->actingAs($ana);

        $this->post('/ads_manager/meta/sync', ['from' => self::DAY, 'to' => self::DAY])->assertRedirect('/ads_manager/report');

        $this->assertSame([130.0, 1200, 'Campaign a1'], $this->row());
        $log = UploadLog::where('type', Sync::LOG_TYPE)->first();
        $this->assertSame(1, (int) $log->updated);
        $this->assertSame([], DataHealth::refusals([$log->id]));
        $this->assertSame(0, UploadLog::where('type', DataHealth::REFUSED_TYPE)->count());
        $this->get('/ads_manager/report')->assertDontSee('refused (lower values)');
    }

    /** Spec 434: one connection with account 111 and Meta answering ad a1 on DAY with these insight values. */
    private function syncSetup(array $insight, float $spend = 130.00): \App\Models\User
    {
        Sync::setWriteMode(true);
        Sync::setAccounts(['111']);
        $ana = $this->user('Marketing', 'ana@example.test');
        $this->connect($ana, self::TOKEN_ANA, ['111']);
        $this->fakeGraph(
            insights: ['111' => [self::insight('111', 'a1', self::DAY, $spend, $insight)]],
            ads: ['111' => [self::adDetail('a1')]],
        );

        return $ana;
    }

    private function full(): array
    {
        $r = DB::table('ads_manager_reports')->where('ad_id', 'a1')->first();

        return ['spend' => (float) $r->amount_spent_php, 'impressions' => (int) $r->impressions, 'reach' => (int) $r->reach,
            'results' => (int) $r->results, 'link_clicks' => (int) $r->link_clicks, 'purchases' => (int) $r->purchases,
            'messaging' => (int) $r->messaging_conversations_started, 'campaign' => $r->campaign_name];
    }

    /**
     * Spec 434-1 and 434-5: the manual meta-ads:sync --from/--to (the same path as the scheduled run) with Meta's reach and
     * spend gone down and its late messaging and purchases gone up saves every column; the run's log counts the row as
     * updated, with no protected or refused count.
     */
    public function test_S_434_1_the_command_saves_lower_reach_and_spend_with_the_late_results_and_the_log_counts_it_updated(): void
    {
        $this->stored(['purchases' => 1, 'messaging_conversations_started' => 10]);
        $this->syncSetup([
            'reach' => '700',
            'actions' => [
                ['action_type' => 'link_click', 'value' => '33'],
                ['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '15'],
                ['action_type' => 'omni_purchase', 'value' => '3'],
            ],
            'results' => [['indicator' => 'actions:onsite_conversion.messaging_conversation_started_7d', 'values' => [['value' => '15']]]],
        ], 90.00);

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('meta-ads:sync', ['--from' => self::DAY, '--to' => self::DAY]));

        $this->assertSame(['spend' => 90.0, 'impressions' => 1500, 'reach' => 700, 'results' => 15, 'link_clicks' => 33,
            'purchases' => 3, 'messaging' => 15, 'campaign' => 'Campaign a1'], $this->full());
        $log = UploadLog::where('type', Sync::LOG_TYPE)->first();
        $this->assertSame(['done', 1, 0, 1, 0, null], [$log->status, (int) $log->processed_rows, (int) $log->inserted, (int) $log->updated,
            (int) $log->skipped, $log->protected_details]);
        $this->assertSame([], DataHealth::refusals([$log->id]));
        $this->assertSame(0, UploadLog::where('type', DataHealth::REFUSED_TYPE)->count());
    }

    /** Spec 434-2: the file upload still refuses a lower reach, with the same log and the same line on the report page. */
    public function test_S_434_2_an_upload_with_a_lower_reach_is_refused_as_before(): void
    {
        $this->stored(['reach' => 950]);
        $staff = $this->user('Marketing', 'staff@example.test');

        $log = $this->upload('120', '1600', $staff->id);

        $this->assertSame([100.0, 1500, 'Old camp'], $this->row());
        $this->assertSame(['done', 0, 0, ['reach' => 1]], [$log->status, (int) $log->inserted, (int) $log->updated, $log->protected_details]);
        $this->assertSame(['reach' => ['stored' => 950, 'incoming' => 900]], DataHealth::refusals([$log->id])[$log->id]['rows'][0]['metrics']);
        $this->assertSame(['upload', 1], [UploadLog::where('type', DataHealth::REFUSED_TYPE)->first()->protected_details['source'],
            (int) UploadLog::where('type', DataHealth::REFUSED_TYPE)->value('error_rows')]);
        $this->actingAs($this->user('CEO'))->get('/ads_manager/report')->assertSee('1 row refused (lower values)')->assertSee('reach 950 → 900');
    }

    /** Spec 434-3: the hourly job (meta_ads_hourly) only reads ads_manager_reports; it writes cpp_snapshots, never through the importer. */
    public function test_S_434_3_the_hourly_job_does_not_write_through_the_guarded_path(): void
    {
        $src = file_get_contents(app_path('Services/MetaAds/HourlySpend.php'));

        $this->assertStringNotContainsString('ProcessAdsManagerReportsUpload', $src);
        $this->assertStringNotContainsString('importRows', $src);
        $this->assertDoesNotMatchRegularExpression("/ads_manager_reports'\\)\\s*->\\s*(insert|update|upsert)/", $src);
        $this->assertStringContainsString("DB::table('cpp_snapshots')->insert", $src);
    }

    /**
     * Spec 434-4: the importer that holds the guard is used by two writers only: the file upload (dispatched by the report
     * page, refuses lower values) and the Meta API sync (importRows, saves Meta's values).
     */
    public function test_S_434_4_the_guarded_writer_has_only_the_upload_and_the_meta_sync_as_callers(): void
    {
        $users = $imports = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->getExtension() !== 'php') continue;
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen(app_path()) + 1));
            if ($rel === 'Jobs/ProcessAdsManagerReportsUpload.php') continue;
            $src = file_get_contents($f->getPathname());
            if (preg_match('/new ProcessAdsManagerReportsUpload\(|ProcessAdsManagerReportsUpload::dispatch/', $src)) $users[] = $rel;
            if (str_contains($src, '->importRows(')) $imports[] = $rel;
        }
        sort($users);

        $this->assertSame(['Http/Controllers/AdsManagerReportController.php', 'Services/MetaAds/Sync.php'], $users);
        $this->assertSame(['Services/MetaAds/Sync.php'], $imports);
    }
}
