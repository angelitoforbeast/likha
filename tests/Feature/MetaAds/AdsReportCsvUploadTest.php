<?php

namespace Tests\Feature\MetaAds;

use App\Http\Controllers\JntUploadV2Controller;
use App\Jobs\ProcessAdsManagerReportsUpload;
use App\Models\UploadLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Spec 374: the Ads report CSV upload failed on 2026-11-20 with "Call to undefined method
 * OpenSpout\Reader\CSV\Reader::setFieldDelimiter()": the installed OpenSpout v4 takes CSV settings through an Options
 * object. The same old calls were in the J&T upload's precheck reader.
 */
class AdsReportCsvUploadTest extends MetaAdsTestCase
{
    private const HEADER = ['Day', 'Ad ID', 'Account ID', 'Campaign ID', 'Ad set ID', 'Page name', 'Page ID', 'Campaign name', 'Ad set name',
        'Amount spent (PHP)', 'Impressions', 'Results', 'Result type', 'Link clicks', '3-second video plays', 'ThruPlays', 'Video plays at 50%', 'Headline'];

    protected function migrationPaths(): array
    {
        return array_merge(parent::migrationPaths(), ['database/migrations/2026_05_22_140000_create_ad_catalog_table.php']);
    }

    /** A CSV as Ads Manager exports it (CRLF lines, a quoted field with a comma and a quote). */
    private static function csv(array $rows): string
    {
        $f = fopen('php://temp', 'r+');
        foreach ($rows as $r) fputcsv($f, $r, ',', '"', '', "\r\n");
        rewind($f);

        return stream_get_contents($f);
    }

    public function test_374_4_a_small_csv_uploads_through_the_job(): void
    {
        Storage::fake('local');
        $path = 'uploads/ads_manager_reports/t.csv';
        Storage::disk('local')->put($path, self::csv([
            self::HEADER,
            ['2026-11-20', 'a1', '111', 'c1', 'as1', 'Page P1', 'p1', 'Eloria Cream, 299', 'Adset', '100.50', '1500', '12', 'Messaging conversations started', '33', '', '', '', 'Say "hi", get 10% off'],
            ['2026-11-20', 'a2', '111', 'c2', 'as2', 'Page P1', 'p1', 'Campaign two', 'Adset 2', '20', '300', '2', 'Messaging conversations started', '4', '', '', '', 'Plain'],
        ]));
        $log = UploadLog::create(['type' => 'ads_manager_reports', 'disk' => 'local', 'path' => $path, 'original_name' => 't.csv', 'status' => 'queued']);

        (new ProcessAdsManagerReportsUpload($path, null, $log->id))->handle();

        $log->refresh();
        $this->assertSame(['done', 2, 2], [$log->status, (int) $log->processed_rows, (int) $log->inserted]);
        $rows = DB::table('ads_manager_reports')->orderBy('ad_id')->get(['ad_id', 'campaign_name', 'amount_spent_php', 'headline']);
        $this->assertSame(['a1', 'a2'], $rows->pluck('ad_id')->all());
        $this->assertSame('Eloria Cream, 299', $rows[0]->campaign_name, 'a quoted comma stays in its field');
        $this->assertSame('Say "hi", get 10% off', $rows[0]->headline);
        $this->assertEquals(100.50, (float) $rows[0]->amount_spent_php);
    }

    public function test_374_4_the_jnt_upload_precheck_reads_a_csv_header(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'jnt') . '.csv';
        file_put_contents($file, self::csv([['Waybill Number', 'Status', 'Signing Time'], ['JT0001', 'Delivered', '2026-11-20 10:00']]));
        $precheck = new \ReflectionMethod(JntUploadV2Controller::class, 'precheckSingle');

        try {
            $res = $precheck->invoke(app(JntUploadV2Controller::class), $file, 'csv');
        } finally {
            @unlink($file);
        }

        $this->assertSame([true, []], [$res['ok'], $res['issues']]);
        $this->assertSame(['Waybill Number', 'Status', 'Signing Time'], $res['detected_headers']);
    }
}
