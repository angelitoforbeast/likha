<?php

namespace App\Jobs;

use App\Jobs\Concerns\RestoresMissingDefaults;
use Carbon\Carbon;
use App\Models\UploadLog;
use Illuminate\Bus\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

// OpenSpout (v3 or v4 supported)
use OpenSpout\Reader\Common\Creator\ReaderEntityFactory;
use OpenSpout\Reader\CSV\Options as CsvOptionsV4;
use OpenSpout\Reader\CSV\Reader as CsvReaderV4;
use OpenSpout\Reader\XLSX\Reader as XlsxReaderV4;

class ProcessAdsManagerReportsUpload implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RestoresMissingDefaults; // SerializesModels, at ang payload na mas luma sa klase

    public int $timeout = 3600;
    public int $tries   = 1;

    private ?int $uploadLogId = null;

    private int $processed = 0;
    private int $skipped   = 0;
    private int $inserted  = 0;
    private int $updated   = 0;

    /**
     * Per-field count of "protected" updates — situations where the new
     * upload value was LOWER than the existing row's value (or null/0) for
     * a monotonic-increasing field, so the existing value was preserved.
     * Saved as JSON sa upload_logs.protected_details at end of job.
     */
    private array $protectedByField = [];

    /**
     * Ang mga row na tinanggihan dahil may numerong bumaba: [day, ad_id, account, metrics {field: {stored, incoming}}].
     * Itinatala ng DataHealth::recordRefusals sa dulo ng upload o ng Sync run.
     */
    private array $refused = [];

    /** True while importRows runs (the Meta sync): its creative text then updates the ad's own row (spec 254). */
    private bool $fromSync = false;

    /**
     * Spec 368c amendment 4: the pages of this upload that are not in the company's page list (their rows are saved,
     * under a borrowed name or "Page <page id>"): page id ('' = none) => [page_id, page_name, rows].
     */
    private array $missingPages = [];
    private ?\App\Services\MetaAds\AdPages $adPages = null;

    /** Spec 352: whether ad_catalog has ad_created_day (read once per job). */
    private ?bool $catalogCreatedDay = null;

    /** Spec 326: ang mga araw na may binago o idinagdag na row, para ang mga araw lang na iyon ang basahin ulit ng /owner/private. */
    private array $changedDays = [];

    private const CHUNK_SIZE = 2000;

    /** ads_manager_reports.headline is varchar(1000) (spec 264): a longer headline is cut, never fails the upload. */
    private const HEADLINE_MAX = 1000;

    /** ad_catalog.ad_name (the headline as the ad's label) is varchar(500). */
    private const AD_NAME_MAX = 500;

    /** upload_logs.error_message is text: 65,535 bytes. */
    private const ERROR_MESSAGE_MAX_BYTES = 65535;

    public function __construct(
        public string $storedPath,  // storage-relative path (disk can be local OR s3)
        public ?int   $userId = null,
        ?int          $uploadLogId = null
    ) {
        $this->uploadLogId = $uploadLogId;
    }

    public function handle(): void
    {
        @set_time_limit(0);

        $log = $this->uploadLogId ? UploadLog::find($this->uploadLogId) : null;

        $reader  = null;
        $cleanup = [];

        try {
            if ($log) $log->update(['status' => 'processing', 'started_at' => now()]);

            // ✅ disk detection (offline/local vs heroku/s3)
            $diskName = $this->resolveDiskName($log);

            // ✅ S3 -> download to temp path; Local -> use real path
            $fullPath = $this->localizeToTempPath($diskName, $this->storedPath, $cleanup);

            if (!file_exists($fullPath)) {
                Log::error("[AdsMgr Import] File not found after localize: {$fullPath}", [
                    'disk' => $diskName,
                    'path' => $this->storedPath,
                ]);
                if ($log) $log->update(['status' => 'failed', 'finished_at' => now()]);
                return;
            }

            $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));

            $reader = $this->createReader($ext);
            if (!$reader) {
                Log::error("[AdsMgr Import] No compatible reader for .$ext (Install OpenSpout v3/v4).");
                if ($log) $log->update(['status' => 'failed', 'finished_at' => now()]);
                return;
            }

            $reader->open($fullPath);

            $headerIndex = null;                     // normalized header => column index
            $mapNorm     = $this->mappedHeaders();   // normalized Excel header => DB column
            $buffer      = [];

            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $cells = $row->toArray();

                    if ($headerIndex === null) {
                        $headerIndex = $this->buildHeaderIndex($cells);

                        // GUARD: validate required headers BEFORE any row is processed.
                        // If any required column is missing, abort the entire upload —
                        // walang partial import. User sees the missing list in the UI.
                        $missing = $this->missingRequiredHeaders($headerIndex);
                        if (!empty($missing)) {
                            $msg = 'Missing required column(s): ' . implode(', ', $missing);
                            Log::warning("[AdsMgr Import] $msg", ['path' => $this->storedPath]);
                            if ($log) {
                                $log->update([
                                    'status'        => 'failed',
                                    'error_message' => $msg,
                                    'finished_at'   => now(),
                                ]);
                            }
                            return; // bail out; finally{} closes reader + cleans temp
                        }
                        continue;
                    }

                    $normRow = $this->normalizeRow($cells, $headerIndex, $mapNorm, $ext);

                    // REQUIRED KEYS: day + ad_id
                    $day  = $normRow['day'] ?? null;
                    $adId = isset($normRow['ad_id']) ? trim((string)$normRow['ad_id']) : null;

                    // derive day from reporting_starts (date-only) if missing
                    if (empty($day) && !empty($normRow['reporting_starts'])) {
                        $day = substr($normRow['reporting_starts'], 0, 10);
                        $normRow['day'] = $day;
                    }

                    if (empty($day) || $adId === null || $adId === '') {
                        $this->skipped++;
                        continue;
                    }

                    $normRow['ad_id'] = $adId;

                    $buffer[] = $normRow;
                    $this->processed++;

                    if (count($buffer) >= self::CHUNK_SIZE) {
                        $this->upsertChunk($buffer);
                        $buffer = [];
                        $this->touchProgress($log);
                    }
                }
            }

            if (!empty($buffer)) {
                $this->upsertChunk($buffer);
                $this->touchProgress($log);
            }

            if ($log) {
                $log->update([
                    'status'            => 'done',
                    'processed_rows'    => $this->processed,
                    'inserted'          => $this->inserted,
                    'updated'           => $this->updated,
                    'skipped'           => $this->skipped,
                    'protected_details' => $this->details(),
                    'finished_at'       => now(),
                ]);
                \App\Services\MetaAds\DataHealth::recordRefusals($log, 'upload', $this->refused);
                $this->recordDataHealth();
            }

            // Bagong ads data → invalidate /owner/private cache so users see
            // fresh numbers on next reload. Single sentinel bump, very cheap.
            \App\Http\Controllers\OwnerPrivateController::bumpCacheVersion();
            \App\Services\OwnerPrivate\SummaryDays::adsChanged(array_keys($this->changedDays));
        } catch (\Throwable $e) {
            if ($log) {
                $log->update([
                    'status'            => 'failed',
                    'error_message'     => self::failureMessage($e),
                    'processed_rows'    => $this->processed,
                    'inserted'          => $this->inserted,
                    'updated'           => $this->updated,
                    'skipped'           => $this->skipped,
                    'protected_details' => $this->details(),
                    'finished_at'       => now(),
                ]);
                \App\Services\MetaAds\DataHealth::recordRefusals($log, 'upload', $this->refused);
            }
            throw $e;
        } finally {
            try {
                if ($reader) {
                    $reader->close();
                }
            } catch (\Throwable $e) {
                // ignore close errors
            }

            foreach ($cleanup as $p) {
                if (is_string($p) && file_exists($p)) {
                    @unlink($p);
                }
            }
        }
    }

    /**
     * upload_logs.protected_details: column => count of protected updates (as before), plus, under "missing_pages" (spec
     * 368c amendment 4), the pages of the file that are not in the company's page list, with their row counts (the rows
     * are saved). The screen counts only the numeric entries as protections.
     */
    private function details(): ?array
    {
        $out = $this->protectedByField;
        if ($this->missingPages) $out['missing_pages'] = \App\Services\MetaAds\AdPages::forLog($this->missingPages); // spec 373: ad counts, not ids

        return $out ?: null;
    }

    /**
     * The failed upload's reason in one short line for the Upload Logs (spec 264): the message is cut before
     * " (Connection:" so the SQL and the ad text are not stored, and capped to the column. failed_jobs keeps the trace.
     */
    private static function failureMessage(\Throwable $e): string
    {
        $msg = $e->getMessage();
        $cut = strpos($msg, ' (Connection:');
        if ($cut !== false) $msg = substr($msg, 0, $cut);
        $msg = trim((string) preg_replace('/\s+/u', ' ', $msg));
        if ($msg === '') $msg = class_basename($e);

        return mb_strcut('Import failed: ' . $msg, 0, self::ERROR_MESSAGE_MAX_BYTES, 'UTF-8');
    }

    /**
     * Ang data health check pagkatapos ng natapos na upload (trigger "upload"), para hindi na hintayin ang 12:00. Isang
     * beses kada natapos na upload; ang importRows ng Meta sync ay hindi dumadaan dito. Ang mali rito ay hindi nagpapabagsak
     * sa upload (tapos na ito); ang 12:00 na check ang sasalo.
     */
    private function recordDataHealth(): void
    {
        try {
            \App\Services\MetaAds\DataHealth::record(null, \App\Services\MetaAds\DataHealth::TRIGGER_UPLOAD);
        } catch (\Throwable $e) {
            Log::warning('[AdsMgr Import] Data health check after the upload failed: ' . $e->getMessage(), ['log_id' => $this->uploadLogId]);
        }
    }

    /**
     * Ang parehong upsert ng upload para sa mga row na galing na sa ibang source (Meta Ads API), para pareho ang
     * ad_campaign_creatives / ad_catalog. Ang mas mababang numero ay hindi tinatanggihan dito (spec 432: Meta ang source),
     * kaya laging walang laman ang protected at refused. Ang rows ay normalized na (gaya ng
     * normalizeRow). @return array{inserted:int, updated:int, skipped:int, protected:array, refused:list<array>}
     */
    public function importRows(array $rows): array
    {
        $this->inserted = $this->updated = $this->skipped = 0;
        $this->protectedByField = $this->refused = [];
        $this->fromSync = true;
        try {
            foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
                $this->upsertChunk($chunk);
            }
        } finally {
            $this->fromSync = false;
        }

        return ['inserted' => $this->inserted, 'updated' => $this->updated, 'skipped' => $this->skipped, 'protected' => $this->protectedByField,
            'refused' => $this->refused];
    }

    /** Buong numero bilang int (1500, hindi 1500.0), para malinis sa talaan. */
    private static function number(float $n): int|float
    {
        return floor($n) == $n ? (int) $n : $n;
    }

    private function resolveDiskName(?UploadLog $log): string
    {
        // if UploadLog has disk column, use it; else fall back to default
        $d = $log && isset($log->disk) ? (string)($log->disk ?? '') : '';
        $d = trim($d);
        return $d !== '' ? $d : (string) config('filesystems.default', 'local');
    }

    /**
     * ✅ If disk=local -> returns real local path
     * ✅ If disk=s3 (or any remote) -> downloads to temp, returns temp path
     */
    private function localizeToTempPath(string $diskName, string $relPath, array &$cleanup): string
    {
        // Local disk has a real path
        if ($diskName === 'local') {
            return Storage::disk('local')->path($relPath);
        }

        if (!Storage::disk($diskName)->exists($relPath)) {
            throw new \RuntimeException("File not found on disk={$diskName}: {$relPath}");
        }

        $tmpDir = storage_path('app/ads_tmp');
        @mkdir($tmpDir, 0777, true);

        $ext = pathinfo($relPath, PATHINFO_EXTENSION);
        $tmp = $tmpDir . '/src_' . md5($relPath . microtime(true)) . ($ext ? '.' . $ext : '');

        $in = Storage::disk($diskName)->readStream($relPath);
        if (!$in) {
            throw new \RuntimeException("Cannot read stream from disk={$diskName}: {$relPath}");
        }

        $out = fopen($tmp, 'wb');
        if (!$out) {
            if (is_resource($in)) fclose($in);
            throw new \RuntimeException("Cannot write temp file: {$tmp}");
        }

        stream_copy_to_stream($in, $out);

        if (is_resource($in)) fclose($in);
        fclose($out);

        $cleanup[] = $tmp;
        return $tmp;
    }

    private function touchProgress(?UploadLog $log): void
    {
        if (!$log) return;

        $log->update([
            'processed_rows' => $this->processed,
            'inserted'       => $this->inserted,
            'updated'        => $this->updated,
            'skipped'        => $this->skipped,
        ]);
    }

    private function createReader(string $ext)
    {
        // Prefer OpenSpout v3 factory
        if (class_exists(ReaderEntityFactory::class)) {
            if ($ext === 'xlsx') {
                return ReaderEntityFactory::createXLSXReader();
            } elseif (in_array($ext, ['csv', 'txt'])) {
                $r = ReaderEntityFactory::createCSVReader();
                $r->setFieldDelimiter(',');
                $r->setFieldEnclosure('"');
                $r->setEndOfLineCharacter("\n");
                $r->setEncoding('UTF-8');
                return $r;
            }
            return null;
        }

        // v4 fallback
        if ($ext === 'xlsx' && class_exists(XlsxReaderV4::class)) {
            return new XlsxReaderV4();
        } elseif (in_array($ext, ['csv', 'txt']) && class_exists(CsvReaderV4::class)) {
            // Spec 374: OpenSpout v4 takes the CSV settings through an Options object (the v3 setters are gone).
            $o = new CsvOptionsV4();
            $o->FIELD_DELIMITER = ',';
            $o->FIELD_ENCLOSURE = '"';
            $o->ENCODING = 'UTF-8';
            return new CsvReaderV4($o);
        }

        return null;
    }

    /** Excel header -> DB column (direct) */
    private function mappedHeaders(): array
    {
        $map = [
            'day'                             => 'day',
            'page name'                       => 'page_name',
            'campaign name'                   => 'campaign_name',
            'ad set name'                     => 'ad_set_name',
            'ad id'                           => 'ad_id',
            'page id'                         => 'page_id', // spec 368c amendment 2: optional; else found by ad id
            'delivery status'                 => 'campaign_delivery',
            'amount spent (php)'              => 'amount_spent_php',
            'purchases'                       => 'purchases',
            'attribution setting'             => 'attribution_setting',
            'result type'                     => 'result_type',
            'results'                         => 'results',
            'reach'                           => 'reach',
            'impressions'                     => 'impressions',
            'cost per result'                 => 'cost_per_result',
            'link clicks'                     => 'link_clicks',
            'ad set delivery'                 => 'ad_set_delivery',
            'messaging conversations started' => 'messaging_conversations_started',
            'campaign id'                     => 'campaign_id',
            'account id'                      => 'account_id',
            'ad set id'                       => 'ad_set_id',
            'ad set budget'                   => 'ad_set_budget',
            'ad set budget type'              => 'ad_set_budget_type',
            'reporting starts'                => 'reporting_starts',
            'reporting ends'                  => 'reporting_ends',

            // Creatives
            'body (ad settings)'              => 'body_ad_settings',
            'headline'                        => 'headline',

            // OPTIONAL: Messenger templates
            'welcome message'                 => 'welcome_message',
            'quick reply 1'                   => 'quick_reply_1',
            'quick reply 2'                   => 'quick_reply_2',
            'quick reply 3'                   => 'quick_reply_3',
        ];

        $norm = fn($s) => strtolower(trim(preg_replace('/\s+/', ' ', (string)$s)));
        $out = [];
        foreach ($map as $excelHeader => $dbCol) {
            $out[$norm($excelHeader)] = $dbCol;
        }
        return $out;
    }

    /**
     * REQUIRED Excel headers (normalized, lowercase). If ANY of these are
     * missing, the upload is rejected wholesale before any row is processed.
     *
     * Note: 'day' has a fallback (`reporting starts`) — pass kung either of
     * the two is present. Lahat ng iba dapat literal na nasa file.
     */
    private function requiredHeaders(): array
    {
        return [
            // [labelForUserMessage => [acceptedNormalizedHeaders, ...]]
            'Day'                  => ['day', 'reporting starts'],
            'Ad ID'                => ['ad id'],
            'Account ID'           => ['account id'],
            'Campaign ID'          => ['campaign id'],
            'Ad Set ID'            => ['ad set id'],
            'Page Name'            => ['page name'],
            'Campaign Name'        => ['campaign name'],
            'Ad Set Name'          => ['ad set name'],
            'Amount Spent (PHP)'   => ['amount spent (php)'],
            'Impressions'          => ['impressions'],
            'Results'              => ['results'],
            'Result Type'          => ['result type'],
            'Link Clicks'          => ['link clicks'],
        ] + array_combine(array_keys(self::VIDEO_HEADERS), array_column(self::VIDEO_HEADERS, 'accepts'));
    }

    /**
     * The three video numbers (spec 246), required so every upload carries what the Meta sync stores. Keyed by the name
     * Ads Manager's export uses (shown in the missing-column message); `accepts` lists the normalized headers read, the
     * current name first, then the older Ads Manager names that older saved report layouts still export.
     */
    private const VIDEO_HEADERS = [
        '3-second video plays' => ['column' => 'video_plays_3s',  'accepts' => ['3-second video plays', '3-second video views']],
        // Meta renamed the export column to "15-second ThruPlays" (spec 249). The export also has a separate "6-second
        // ThruPlays" column, which is a different metric and is never read as ThruPlays.
        'ThruPlays'            => ['column' => 'video_thruplays', 'accepts' => ['15-second thruplays', 'thruplays', 'thruplay']],
        'Video plays at 50%'   => ['column' => 'video_p50',       'accepts' => ['video plays at 50%', 'video watches at 50%']],
    ];

    /**
     * Returns user-facing labels of required headers absent from the file.
     * Empty array = all good, proceed.
     */
    private function missingRequiredHeaders(array $headerIndex): array
    {
        $missing = [];
        foreach ($this->requiredHeaders() as $label => $accepts) {
            $found = false;
            foreach ($accepts as $candidate) {
                if (isset($headerIndex[$candidate])) { $found = true; break; }
            }
            if (!$found) $missing[] = $label;
        }
        return $missing;
    }

    /** Build normalized header index: headerLabel(norm) => columnIndex */
    private function buildHeaderIndex(array $headers): array
    {
        $norm = fn($s) => strtolower(trim(preg_replace('/\s+/', ' ', (string)$s)));
        $idx  = [];
        foreach ($headers as $i => $label) {
            $idx[$norm($label)] = $i;
        }
        return $idx;
    }

    private function normalizeRow(array $cells, array $headerIndex, array $mapNorm, string $ext): array
    {
        $getByHeader = function (string $excelHeaderNorm) use ($cells, $headerIndex) {
            if (!isset($headerIndex[$excelHeaderNorm])) return null;
            $val = $cells[$headerIndex[$excelHeaderNorm]] ?? null;
            return is_scalar($val) ? trim((string)$val) : (is_null($val) ? null : trim((string)$val));
        };

        $row = [];
        foreach ($mapNorm as $excelHeaderNorm => $dbCol) {
            $row[$dbCol] = $getByHeader($excelHeaderNorm);
        }

        // integers
        foreach (['reach','impressions','results','purchases','messaging_conversations_started','link_clicks'] as $intCol) {
            if (array_key_exists($intCol, $row)) $row[$intCol] = $this->toInt($row[$intCol]);
        }

        // Video counts: one column can come under several header names, so the first one present is read (a plain
        // header map would let an absent alias overwrite it with null).
        foreach (self::VIDEO_HEADERS as $video) {
            $row[$video['column']] = null;
            foreach ($video['accepts'] as $header) {
                if (isset($headerIndex[$header])) { $row[$video['column']] = $this->toCount($getByHeader($header)); break; }
            }
        }

        // decimals
        foreach (['amount_spent_php','cost_per_result','ad_set_budget'] as $decCol) {
            if (array_key_exists($decCol, $row)) $row[$decCol] = $this->toDecimal($row[$decCol]);
        }

        /** Apply 12% multiplier to amount_spent_php BEFORE saving */
        // if (array_key_exists('amount_spent_php', $row) && $row['amount_spent_php'] !== null) {
        //     $row['amount_spent_php'] = round($row['amount_spent_php'] * 1.12, 2); // fits decimal(12,2)
        // }

        // datetimes (full)
        foreach (['reporting_starts','reporting_ends'] as $dtCol) {
            if (array_key_exists($dtCol, $row)) $row[$dtCol] = $this->toDateTime($row[$dtCol], $ext);
        }

        // date-only (Day)
        if (array_key_exists('day', $row)) {
            $row['day'] = $this->toDate($row['day'], $ext);
        }

        // Nullify empty strings
        foreach ($row as $k => $v) {
            if ($v === '') $row[$k] = null;
        }

        return $row;
    }

    private function toInt($v): ?int
    {
        if ($v === null) return null;
        $v = preg_replace('/[^\d\-]/', '', (string)$v);
        if ($v === '' || $v === '-') return null;
        return (int) $v;
    }

    /**
     * A view count from an uploaded cell, or null. The file is untrusted: thousands separators are allowed, anything
     * else that is not a non-negative number ("—", text, a negative) is null so it never replaces a stored count.
     */
    private function toCount($v): ?int
    {
        if ($v === null) return null;
        $s = str_replace([',', ' '], '', trim((string) $v));
        if (!is_numeric($s) || (float) $s < 0) return null;
        return (int) round((float) $s);
    }

    private function toDecimal($v): ?float
    {
        if ($v === null) return null;
        $v = str_replace([',','₱','PHP','php',' '], '', (string)$v);
        if ($v === '' || $v === '-') return null;
        return (float) $v;
    }

    private function toDateTime($v, string $ext): ?string
    {
        if ($v === null || $v === '') return null;

        if (in_array($ext, ['xlsx','xls']) && is_numeric($v) && class_exists(\PhpOffice\PhpSpreadsheet\Shared\Date::class)) {
            try {
                return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($v)->format('Y-m-d H:i:s');
            } catch (\Throwable $e) {}
        }

        // Ang '!' sa petsang walang oras: hatinggabi, hindi ang oras ng upload (spec 280: kung hindi, bawat upload
        // ng parehong file ay "nagbabago" ang reporting_starts/ends, at gumagalaw ang updated_at).
        $cands = [
            'Y-m-d H:i:s','Y-m-d H:i','d-m-Y H:i','d/m/Y H:i','m/d/Y H:i',
            '!d-m-Y','!Y-m-d','H:i d-m-Y','H:i d/m/Y',
        ];
        foreach ($cands as $fmt) {
            try {
                return Carbon::createFromFormat($fmt, (string)$v, 'Asia/Manila')->format('Y-m-d H:i:s');
            } catch (\Throwable $e) {}
        }

        try {
            return Carbon::parse((string)$v, 'Asia/Manila')->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            if (is_numeric($v)) {
                try {
                    $base = Carbon::create(1899, 12, 30, 0, 0, 0, 'Asia/Manila');
                    $days = floor((float)$v);
                    $frac = (float)$v - $days;
                    $secs = (int) round($frac * 86400);
                    return $base->copy()->addDays((int)$days)->addSeconds($secs)->format('Y-m-d H:i:s');
                } catch (\Throwable $e2) {}
            }
            return null;
        }
    }

    private function toDate($v, string $ext): ?string
    {
        if ($v === null || $v === '') return null;

        if (in_array($ext, ['xlsx','xls']) && is_numeric($v) && class_exists(\PhpOffice\PhpSpreadsheet\Shared\Date::class)) {
            try {
                return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($v)->format('Y-m-d');
            } catch (\Throwable $e) {}
        }

        $cands = ['Y-m-d','m/d/Y','d/m/Y','d-m-Y','m-d-Y'];
        foreach ($cands as $fmt) {
            try {
                return Carbon::createFromFormat($fmt, (string)$v, 'Asia/Manila')->format('Y-m-d');
            } catch (\Throwable $e) {}
        }

        try {
            return Carbon::parse((string)$v, 'Asia/Manila')->format('Y-m-d');
        } catch (\Throwable $e) {
            if (is_numeric($v)) {
                try {
                    $base = Carbon::create(1899, 12, 30, 0, 0, 0, 'Asia/Manila');
                    return $base->copy()->addDays((int)$v)->format('Y-m-d');
                } catch (\Throwable $e2) {}
            }
            return null;
        }
    }

    /**
     * Columns na monotonically increasing — Meta cumulative metrics na NEVER
     * dapat bumababa sa same (day, ad_id) pair. Kung yung new value ay LOWER
     * kaysa existing → ang buong row ay tinatanggihan (tingnan ang PROTECTION sa upsertChunk). Upload lang: ang Meta
     * API sync ay hindi tinatanggihan (spec 432, refusesLowerValues).
     *
     * Null (walang column o blangko) = walang data, hindi isinusulat; ang 0 ay numero (mas mababa kung may nakatabi).
     */
    private const MONOTONIC_FIELDS = [
        'amount_spent_php',
        'impressions',
        'reach',
        'messaging_conversations_started',
        'purchases',
        'link_clicks',
        'results',
    ];

    /**
     * Spec 432: the lower-number refusal is for the staff upload, where a wrong file must not overwrite good numbers. Through
     * the Meta API sync (importRows) Meta's numbers are the source: Meta recomputes reach and the other numbers of older
     * days and they can go down, so the sync saves the row with Meta's values and refuses nothing.
     */
    private function refusesLowerValues(): bool
    {
        return !$this->fromSync;
    }

    private function upsertChunk(array $rows): void
    {
        // Spec 368c amendments 2 and 4: every row is saved, as the run's company (the uploader's, or the company the sync
        // runs for), never by its page. An upload row gets its page id (file, stored, Meta) and its page name (the page
        // list's, else an earlier row's, else the file's Page Name when it has a page id, else "Page <page id>" or "Page (no
        // page id)"); the sync's rows come named (Sync::withPageNames). The pages not in the company's page list are
        // listed on the log.
        $co = \App\Support\Company::current();
        if (!$this->fromSync) {
            $this->adPages ??= new \App\Services\MetaAds\AdPages(app(\App\Services\MetaAds\Graph::class), app(\App\Services\MetaAds\Connections::class));
            [$rows, $missing] = $this->adPages->resolve($rows, $co);
            $this->missingPages = \App\Services\MetaAds\AdPages::addMissing($this->missingPages, $missing);
        }
        // The reads and writes below are by these rows' (day, ad_id), in this table and in ad_campaign_creatives /
        // ad_catalog; new rows carry the run's company and the row's page id.
        if (!$rows) return;
        $checkHost = !\App\Support\Company::single() && \App\Services\MetaAds\AdPages::has('ads_manager_reports', 'host_scope');

        // A headline longer than the column is cut (mb-safe), for the upload and the sync alike (spec 264).
        foreach ($rows as &$r) {
            if (isset($r['headline']) && is_string($r['headline'])) $r['headline'] = mb_substr($r['headline'], 0, self::HEADLINE_MAX);
        }
        unset($r);

        DB::beginTransaction();
        try {
            $now = now()->toDateTimeString();

            // 1) Upsert creatives in a PG-safe way (no exceptions on conflicts)
            $this->upsertCreativesForChunk($rows, $now);

            // 1b) Upsert ad_catalog (hierarchy + lifecycle dates) per chunk.
            //     Maintains the small lookup table that replaces the slow
            //     full-table-scan subqueries sa AdsManagerCampaignsController.
            //     Idempotent: re-uploads ng same day = no-op (LEAST keeps earliest).
            //     Out-of-order uploads (e.g., May then Jan) = first_started gets
            //     updated to the EARLIER date.
            $this->upsertAdCatalogForChunk($rows, $now);

            // 2) Batch-fetch existing rows for (day, ad_id) pairs sa chunk para
            //    mai-compare yung monotonic fields nang walang N+1 query.
            $existingByKey = [];
            $pairs = [];
            foreach ($rows as $r) {
                $day  = $r['day'] ?? null;
                $adId = isset($r['ad_id']) ? trim((string)$r['ad_id']) : null;
                if (empty($day) || $adId === '') continue;
                $pairs[] = ['day' => $day, 'ad_id' => $adId];
            }
            if (!empty($pairs)) {
                // Group by day, query in batches of ad_ids per day to avoid huge WHERE clauses.
                $byDay = [];
                foreach ($pairs as $p) $byDay[$p['day']][$p['ad_id']] = true;
                foreach ($byDay as $day => $adIdMap) {
                    $adIds = array_keys($adIdMap);
                    $existing = DB::table('ads_manager_reports')
                        ->where('day', $day)
                        ->whereIn('ad_id', $adIds)
                        // Naka-lock hanggang commit: ang Sync (ibang proseso) at ang upload ay hindi sabay na nagpapasya sa
                        // parehong row, kaya walang mas mababang numerong nakakalusot sa pagtanggi.
                        ->orderBy('ad_id')
                        ->lockForUpdate()
                        // Buong row (spec 280): ikinukumpara rin ang bawat isinusulat na column para malaman kung may nagbago.
                        ->get();
                    foreach ($existing as $row) {
                        $existingByKey["{$day}|{$row->ad_id}"] = (array) $row;
                    }
                }
            }
            // Ang laman ng row ngayon (spec 280), para sa parehong (day, ad_id) na dalawang beses sa chunk. Ang
            // $existingByKey ay hindi ginagalaw: doon pa rin ikinukumpara ang PROTECTION, gaya ng dati.
            $currentByKey = $existingByKey;

            // 3) Upsert facts into ads_manager_reports keyed by (day + ad_id)
            foreach ($rows as $r) {
                $day  = $r['day'] ?? null;
                $adId = isset($r['ad_id']) ? trim((string)$r['ad_id']) : null;

                if (empty($day) || $adId === null || $adId === '') {
                    $this->skipped++;
                    continue;
                }

                $updateData = ['updated_at' => $now];

                // Core fields
                $this->putIfExists($updateData, $r, 'page_name');
                $this->putIfExists($updateData, $r, 'campaign_name');
                $this->putIfExists($updateData, $r, 'ad_set_name');
                $this->putIfExists($updateData, $r, 'ad_id');
                $this->putIfExists($updateData, $r, 'campaign_delivery');
                $this->putIfExists($updateData, $r, 'amount_spent_php');
                $this->putIfExists($updateData, $r, 'purchases');
                $this->putIfExists($updateData, $r, 'attribution_setting');
                $this->putIfExists($updateData, $r, 'result_type');
                $this->putIfExists($updateData, $r, 'results');
                $this->putIfExists($updateData, $r, 'reach');
                $this->putIfExists($updateData, $r, 'impressions');
                $this->putIfExists($updateData, $r, 'cost_per_result');
                $this->putIfExists($updateData, $r, 'link_clicks');
                // Video views (spec 244, and from the upload since spec 246). Null = no data, so the stored number stays.
                // Not in MONOTONIC_FIELDS: a lower count does not refuse the row.
                $this->putIfExists($updateData, $r, 'video_plays_3s');
                $this->putIfExists($updateData, $r, 'video_thruplays');
                $this->putIfExists($updateData, $r, 'video_p50');
                $this->putIfExists($updateData, $r, 'ad_set_delivery');
                $this->putIfExists($updateData, $r, 'messaging_conversations_started');
                $this->putIfExists($updateData, $r, 'campaign_id');
                // Spec 368c amendment 2: the ad's Facebook page (fills an old row's NULL too).
                if (\App\Services\MetaAds\AdPages::has('ads_manager_reports', 'page_id')) $this->putIfExists($updateData, $r, 'page_id');
                // NOTE: account_id is intentionally NOT written to ads_manager_reports.
                // It is a campaign-level attribute and lives sa ad_campaign_creatives now
                // (see upsertCreativesForChunk below).
                $this->putIfExists($updateData, $r, 'ad_set_id');
                $this->putIfExists($updateData, $r, 'ad_set_budget');
                $this->putIfExists($updateData, $r, 'ad_set_budget_type');
                $this->putIfExists($updateData, $r, 'reporting_starts');
                $this->putIfExists($updateData, $r, 'reporting_ends');
                // Ang simula at wakas ng ad set: ang API lang ang nagbibigay (wala sa export).
                $this->putIfExists($updateData, $r, 'starts');
                $this->putIfExists($updateData, $r, 'ends');

                // Creatives mirrored here (optional)
                $this->putIfExists($updateData, $r, 'body_ad_settings');
                $this->putIfExists($updateData, $r, 'headline');
                $this->putIfExists($updateData, $r, 'welcome_message');
                $this->putIfExists($updateData, $r, 'quick_reply_1');
                $this->putIfExists($updateData, $r, 'quick_reply_2');
                $this->putIfExists($updateData, $r, 'quick_reply_3');

                // ── PROTECTION: buo ang row o wala. Kapag may monotonic field na mas mababa ang dumating kaysa
                // nakatabi (kasama ang 0), tinatanggihan ang BUONG row: walang column na ginagalaw, para hindi
                // maghalo ang luma at bagong numero. Itinatala sa $this->refused (day, ad_id, account, nakatabi vs
                // dumating) at binibilang pa rin kada column sa protectedByField. Ang 0 sa row na wala pang numero
                // ay hindi isinusulat (gaya ng dati). Pantay o mas mataas = update gaya ng dati, kahit lumang araw.
                $existingRow = $existingByKey["{$day}|{$adId}"] ?? null;
                // Spec 368c amendment 2: a stored row of another company is left alone (an ad has one page, so this is rare).
                if ($checkHost && $existingRow !== null && !\App\Services\Jnt\JntRows::owns($existingRow['host_scope'] ?? null, $co)) {
                    $this->skipped++;
                    continue;
                }
                if ($existingRow !== null) {
                    $lower = [];
                    foreach (self::MONOTONIC_FIELDS as $field) {
                        if (!array_key_exists($field, $updateData)) continue;

                        $newNum = (float) $updateData[$field];
                        $oldVal = $existingRow[$field] ?? null;
                        $oldNum = $oldVal === null ? null : (float) $oldVal;

                        if ($oldNum !== null && $newNum < $oldNum) {
                            $lower[$field] = ['stored' => self::number($oldNum), 'incoming' => self::number($newNum)];
                        } elseif ($newNum === 0.0) {
                            unset($updateData[$field]); // 0 sa wala pang numero: walang saysay isulat
                        }
                    }
                    // Spec 432: the Meta API sync is not refused (see refusesLowerValues); its row is written below, all columns.
                    if ($lower && $this->refusesLowerValues()) {
                        foreach ($lower as $field => $_) {
                            $this->protectedByField[$field] = ($this->protectedByField[$field] ?? 0) + 1;
                        }
                        $this->refused[] = [
                            'day' => $day, 'ad_id' => $adId,
                            'account' => isset($r['account_id']) && trim((string) $r['account_id']) !== '' ? trim((string) $r['account_id']) : null,
                            'metrics' => $lower,
                        ];
                        continue;
                    }
                }

                // Spec 280: kapag nakatabi na ang row at walang isinusulat na value na iba, hindi na ginagalaw ang row,
                // kaya ang updated_at ay nananatiling oras ng huling pagbabago ng numero (ang "Ads spend updated" ng CPP).
                // Binibilang pa rin itong "updated", gaya ng dati.
                $currentRow = $currentByKey["{$day}|{$adId}"] ?? null;
                if ($currentRow !== null && !self::changes($currentRow, $updateData)) {
                    $this->updated++;
                    continue;
                }

                $affected = DB::table('ads_manager_reports')
                    ->where('day', $day)
                    ->where('ad_id', $adId)
                    ->update($updateData);

                if ($affected === 0) {
                    $insertData = array_merge([
                        'day'        => $day,
                        'ad_id'      => $adId,
                        'created_at' => $now,
                    ], $updateData, \App\Services\MetaAds\AdPages::host('ads_manager_reports', $co)); // amendment 2: the company

                    DB::table('ads_manager_reports')->insert($insertData);
                    $this->inserted++;
                } else {
                    $this->updated++;
                }
                $this->changedDays[$day] = true;
                $currentByKey["{$day}|{$adId}"] = array_merge($currentRow ?? [], $updateData);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[AdsMgr Import] upsertChunk failed: '.$e->getMessage(), ['trace' => $e->getTraceAsString()]);
            throw $e;
        }
    }

    /** The creative text of an ad that the sync (Meta) keeps current in the ad's own row (spec 254). */
    private const CREATIVE_CONTENT_FIELDS = ['headline', 'body_ad_settings', 'welcome_message', 'quick_reply_1', 'quick_reply_2', 'quick_reply_3'];

    /**
     * Batch upsert creatives into ad_campaign_creatives in a Postgres-safe way, one row per ad (spec 254):
     *  - Uses insertOrIgnore to avoid unique-violation exceptions (ad_id is unique).
     *  - An ad without its own row gets one, even when its campaign already has rows.
     *  - The sync (importRows) also writes Meta's non-empty text into the ad's existing row; the upload does not.
     */
    private function upsertCreativesForChunk(array $rows, string $now): void
    {
        $payloads = [];
        $adIds = [];
        $campaignIds = [];

        foreach ($rows as $r) {
            $adId       = !empty($r['ad_id']) ? (string)$r['ad_id'] : null;
            $campaignId = !empty($r['campaign_id']) ? (string)$r['campaign_id'] : null;

            if (!$adId && !$campaignId) continue;

            $p = [
                'ad_id'            => $adId,
                'campaign_id'      => $campaignId,
                'account_id'       => $r['account_id'] ?? null,
                'campaign_name'    => $r['campaign_name'] ?? null,
                'page_name'        => $r['page_name'] ?? null,
                'ad_set_delivery'  => $r['ad_set_delivery'] ?? null,
                'headline'         => $r['headline'] ?? null,
                'body_ad_settings' => $r['body_ad_settings'] ?? null,
                'welcome_message'  => $r['welcome_message'] ?? null,
                'quick_reply_1'    => $r['quick_reply_1'] ?? null,
                'quick_reply_2'    => $r['quick_reply_2'] ?? null,
                'quick_reply_3'    => $r['quick_reply_3'] ?? null,
                'created_at'       => $now,
                'updated_at'       => $now,
            ] + \App\Services\MetaAds\AdPages::stamp('ad_campaign_creatives', \App\Services\MetaAds\AdPages::clean($r['page_id'] ?? null)); // amendment 2

            if ($adId) {
                $payloads["ad:{$adId}"] = $p;
                $adIds[] = $adId;
            } elseif ($campaignId) {
                $payloads["cmp:{$campaignId}"] = $p;
            }

            if ($campaignId) $campaignIds[] = $campaignId;
        }

        if (empty($payloads)) return;

        // Existing rows (also fetch account_id so we can backfill NULLs)
        $hasAccountIdCol = \Illuminate\Support\Facades\Schema::hasColumn('ad_campaign_creatives', 'account_id');
        $cols = $hasAccountIdCol ? ['id','ad_id','campaign_id','account_id'] : ['id','ad_id','campaign_id'];
        $hasPageIdCol = \App\Services\MetaAds\AdPages::has('ad_campaign_creatives', 'page_id');
        if ($hasPageIdCol) $cols[] = 'page_id';
        $toUpdatePageId = []; // [id => page_id] spec 368c amendment 2: fill only if current is NULL

        $existingByAdId = [];
        if (!empty($adIds)) {
            $existingByAdId = DB::table('ad_campaign_creatives')
                ->whereIn('ad_id', array_values(array_unique($adIds)))
                ->get(array_merge($cols, self::CREATIVE_CONTENT_FIELDS))
                ->keyBy('ad_id')
                ->all();
        }

        // Spec 254: only rows WITHOUT an ad (campaign-only rows of old uploads) stand for their campaign. An ad never
        // takes over such a row: it gets a row of its own, so it never shows another ad's content.
        $campaignOnlyById = [];
        if (!empty($campaignIds)) {
            $campaignOnlyById = DB::table('ad_campaign_creatives')
                ->whereIn('campaign_id', array_values(array_unique($campaignIds)))
                ->whereNull('ad_id')
                ->orderBy('id')
                ->get($cols)
                ->unique('campaign_id')
                ->keyBy('campaign_id')
                ->all();
        }

        $toInsert = [];
        $toUpdateAccountId  = []; // [id => account_id] fill only if current is NULL
        $toUpdateContent    = []; // [id => [field => value]] sync only: Meta's non-empty values

        foreach ($payloads as $p) {
            $adId       = $p['ad_id'] ?? null;
            $campaignId = $p['campaign_id'] ?? null;
            $accountId  = $p['account_id'] ?? null;

            if ($adId && isset($existingByAdId[$adId])) {
                $row = $existingByAdId[$adId];
                if ($hasAccountIdCol && $accountId && empty($row->account_id ?? null)) {
                    $toUpdateAccountId[(int)$row->id] = $accountId;
                }
                if ($hasPageIdCol && !empty($p['page_id']) && empty($row->page_id ?? null)) {
                    $toUpdatePageId[(int) $row->id] = $p['page_id'];
                }
                // Meta (the sync) is the source of truth for the ad's content; an empty value never blanks a field.
                // The upload keeps its old behaviour: it never overwrites the text of an existing row.
                if ($this->fromSync) {
                    foreach (self::CREATIVE_CONTENT_FIELDS as $field) {
                        $value = trim((string) ($p[$field] ?? ''));
                        if ($value !== '' && $value !== (string) ($row->{$field} ?? '')) {
                            $toUpdateContent[(int) $row->id][$field] = $value;
                        }
                    }
                }
                continue;
            }

            if (!$adId && $campaignId && isset($campaignOnlyById[$campaignId])) {
                $row = $campaignOnlyById[$campaignId];
                if ($hasAccountIdCol && $accountId && empty($row->account_id ?? null)) {
                    $toUpdateAccountId[(int)$row->id] = $accountId;
                }
                continue;
            }

            // Drop the account_id key from payload if column doesn't exist yet.
            if (!$hasAccountIdCol) unset($p['account_id']);
            $toInsert[] = $p;
        }

        if (!empty($toInsert)) {
            DB::table('ad_campaign_creatives')->insertOrIgnore($toInsert);
        }

        foreach ($toUpdatePageId as $id => $pageId) {
            DB::table('ad_campaign_creatives')->where('id', $id)->whereNull('page_id')->update(['page_id' => $pageId, 'updated_at' => $now]);
        }

        foreach ($toUpdateContent as $id => $values) {
            DB::table('ad_campaign_creatives')->where('id', $id)->update($values + ['updated_at' => $now]);
        }

        foreach ($toUpdateAccountId as $id => $accountId) {
            DB::table('ad_campaign_creatives')
                ->where('id', $id)
                ->whereNull('account_id')
                ->update([
                    'account_id' => $accountId,
                    'updated_at' => $now,
                ]);
        }

        // Spec 252: ang link ng post mula sa Meta sync (Insights::adLink) ang pumapalit sa ad_link ng ad, kahit may
        // tina-type na ang staff. Pagkatapos ng insert at ng pag-attach ng ad_id, kaya bago man o luma ang row ay
        // naisusulat. Ang row na walang link (lahat ng upload, at ang ad na walang post id) ay hindi ginagalaw.
        $links = [];
        foreach ($rows as $r) {
            $adId = !empty($r['ad_id']) ? (string) $r['ad_id'] : null;
            $link = trim((string) ($r['ad_link'] ?? ''));
            if ($adId && $link !== '') $links[$adId] = $link;
        }
        foreach ($links as $adId => $link) {
            DB::table('ad_campaign_creatives')
                ->where('ad_id', $adId)
                ->where(fn ($q) => $q->whereNull('ad_link')->orWhere('ad_link', '!=', $link))
                ->update(['ad_link' => $link, 'updated_at' => $now]);
        }
    }

    /** Mga numerong column na hindi pumapasok sa MONOTONIC_FIELDS; ikinukumpara bilang numero (decimal(12,2) o integer). */
    private const NUMERIC_FIELDS = ['ad_set_budget', 'cost_per_result', 'video_plays_3s', 'video_thruplays', 'video_p50'];

    /**
     * Spec 280. May isinusulat bang value na iba sa nakatabi? Ang updated_at ay hindi kasama. Ang numero ay ikinukumpara
     * sa 2 decimal (ang "100.00" ng decimal column = 100.0 na float); ang iba ay bilang string, at ang null = ''.
     * Ang column na wala sa nakatabing row ay itinuturing na nagbago.
     */
    private static function changes(array $stored, array $write): bool
    {
        foreach ($write as $col => $new) {
            if ($col === 'updated_at') continue;
            if (!array_key_exists($col, $stored)) return true;
            $old = $stored[$col];

            $oldBlank = $old === null || $old === '';
            $newBlank = $new === null || $new === '';
            if ($oldBlank || $newBlank) {
                if ($oldBlank !== $newBlank) return true;
                continue;
            }
            if ((in_array($col, self::MONOTONIC_FIELDS, true) || in_array($col, self::NUMERIC_FIELDS, true))
                && is_numeric($old) && is_numeric($new)) {
                if (round((float) $old, 2) !== round((float) $new, 2)) return true;
                continue;
            }
            if ((string) $old !== (string) $new) return true;
        }

        return false;
    }

    /**
     * Add $key => $source[$key] into $dest only if key exists AND value !== null.
     * This prevents overwriting existing DB values to NULL when the Excel column is absent/blank.
     */
    private function putIfExists(array &$dest, array $source, string $key): void
    {
        if (array_key_exists($key, $source) && $source[$key] !== null) {
            $dest[$key] = $source[$key];
        }
    }

    /**
     * Upsert `ad_catalog` (denormalized ads hierarchy + lifecycle dates) for
     * each row in the chunk. Replaces the slow per-request subqueries sa
     * AdsManagerCampaignsController.
     *
     * Behavior:
     *   - New ad_id  → INSERT with first_started = row's day
     *   - Existing   → UPDATE only kung row's day is EARLIER than current
     *                  first_started (handles out-of-order uploads)
     *   - first_spend_day → similar, plus only set kung spend > 0
     *   - Hierarchy fields (campaign/adset names, etc.) → backfill if currently null
     *
     * Uses single batched MySQL INSERT ... ON DUPLICATE KEY UPDATE para sa
     * efficiency (one DB roundtrip per chunk vs N roundtrips). Skip silently
     * kung walang ad_id (orphan row) or kung ad_catalog table doesn't exist
     * (e.g., pre-migration state).
     */
    /** Spec 352: the row's creation day (Y-m-d, from Insights::map), or null. */
    private static function createdDay(array $r): ?string
    {
        $v = $r['ad_created_day'] ?? null;

        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v) === 1 ? $v : null;
    }

    private function upsertAdCatalogForChunk(array $rows, string $now): void
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('ad_catalog')) return;

        // Collect unique (ad_id → row data) — last row wins for hierarchy fields
        // (latest upload date typically has the most current campaign/adset names).
        $byAdId = [];
        foreach ($rows as $r) {
            $adId = isset($r['ad_id']) ? trim((string)$r['ad_id']) : '';
            if ($adId === '') continue;

            $day = $r['day'] ?? null;
            if (empty($day)) continue;

            $spend = (float) ($r['amount_spent_php'] ?? 0);

            // Aggregate per ad_id sa chunk para isang upsert lang per ad.
            // Take MIN(day) sa chunk + propagate latest hierarchy values.
            if (!isset($byAdId[$adId])) {
                $byAdId[$adId] = [
                    'ad_id'           => $adId,
                    'ad_set_id'       => $r['ad_set_id']     ?? null,
                    'ad_set_name'     => $r['ad_set_name']   ?? null,
                    'campaign_id'     => $r['campaign_id']   ?? null,
                    'campaign_name'   => $r['campaign_name'] ?? null,
                    'page_name'       => $r['page_name']     ?? null,
                    'ad_name'         => $r['headline']      ?? null,
                    'first_started'   => $day,
                    'first_spend_day' => $spend > 0 ? $day : null,
                    // Spec 352: the Manila day the ad was created (Meta sync only; the export has none).
                    'ad_created_day'  => self::createdDay($r),
                    // Spec 368c amendment 2: the ad's Facebook page.
                    'page_id'         => \App\Services\MetaAds\AdPages::clean($r['page_id'] ?? null),
                ];
            } else {
                $b = &$byAdId[$adId];
                // Earliest day wins
                if ($day < $b['first_started']) $b['first_started'] = $day;
                if ($spend > 0) {
                    if ($b['first_spend_day'] === null || $day < $b['first_spend_day']) {
                        $b['first_spend_day'] = $day;
                    }
                }
                // Backfill hierarchy if missing
                foreach (['ad_set_id','ad_set_name','campaign_id','campaign_name','page_name','ad_name'] as $f) {
                    $src = $f === 'ad_name' ? ($r['headline'] ?? null) : ($r[$f] ?? null);
                    if (empty($b[$f]) && !empty($src)) $b[$f] = $src;
                }
                $b['ad_created_day'] ??= self::createdDay($r);
                $b['page_id'] ??= \App\Services\MetaAds\AdPages::clean($r['page_id'] ?? null);
                unset($b);
            }
        }

        if (empty($byAdId)) return;

        // Spec 352: the creation day is kept only once ad_catalog has its column; a stored day is never replaced.
        $this->catalogCreatedDay ??= \App\Services\MetaAds\CreatedDay::enabled();
        // Spec 368c amendment 2: the page id (kept once the column is there) and, on a new row, the run's company.
        $pageCol = \App\Services\MetaAds\AdPages::has('ad_catalog', 'page_id');
        $host = \App\Services\MetaAds\AdPages::host('ad_catalog');
        foreach ($byAdId as &$b) {
            if (is_string($b['ad_name'])) $b['ad_name'] = mb_substr($b['ad_name'], 0, self::AD_NAME_MAX);
            if (!$this->catalogCreatedDay) unset($b['ad_created_day']);
            if (!$pageCol) unset($b['page_id']);
        }
        unset($b);

        $driver = DB::getDriverName();

        // Batched MySQL: INSERT ... VALUES (?), (?), ... ON DUPLICATE KEY UPDATE
        if ($driver === 'mysql') {
            $valuesSql = [];
            $bindings  = [];
            $created = $this->catalogCreatedDay;
            $extra = ($pageCol ? 1 : 0) + count($host);
            foreach ($byAdId as $b) {
                $valuesSql[] = '(' . implode(',', array_fill(0, 11 + ($created ? 1 : 0) + $extra, '?')) . ')';
                if ($created) $bindings[] = $b['ad_created_day'];
                if ($pageCol) $bindings[] = $b['page_id'];
                foreach ($host as $v) $bindings[] = $v;
                $bindings    = array_merge($bindings, [
                    $b['ad_id'],
                    $b['ad_set_id'],
                    $b['ad_set_name'],
                    $b['campaign_id'],
                    $b['campaign_name'],
                    $b['page_name'],
                    $b['ad_name'],
                    $b['first_started'],
                    $b['first_spend_day'],
                    $now, $now, // created_at, updated_at
                ]);
            }
            $sql = "
                INSERT INTO ad_catalog (
                    " . ($created ? 'ad_created_day, ' : '') . ($pageCol ? 'page_id, ' : '') . ($host ? 'host_scope, ' : '') . "ad_id, ad_set_id, ad_set_name, campaign_id, campaign_name,
                    page_name, ad_name, first_started, first_spend_day,
                    created_at, updated_at
                ) VALUES " . implode(',', $valuesSql) . "
                ON DUPLICATE KEY UPDATE
                    ad_set_id       = COALESCE(ad_catalog.ad_set_id,     VALUES(ad_set_id)),
                    ad_set_name     = COALESCE(ad_catalog.ad_set_name,   VALUES(ad_set_name)),
                    campaign_id     = COALESCE(ad_catalog.campaign_id,   VALUES(campaign_id)),
                    campaign_name   = COALESCE(ad_catalog.campaign_name, VALUES(campaign_name)),
                    page_name       = COALESCE(ad_catalog.page_name,     VALUES(page_name)),
                    ad_name         = COALESCE(ad_catalog.ad_name,       VALUES(ad_name)),
                    first_started   = LEAST(COALESCE(ad_catalog.first_started, VALUES(first_started)), VALUES(first_started)),
                    first_spend_day = LEAST(
                                        COALESCE(ad_catalog.first_spend_day, VALUES(first_spend_day), '9999-12-31'),
                                        COALESCE(VALUES(first_spend_day),    ad_catalog.first_spend_day, '9999-12-31')
                                      ),
                    " . ($created ? 'ad_created_day  = COALESCE(ad_catalog.ad_created_day, VALUES(ad_created_day)),' : '') . "
                    " . ($pageCol ? 'page_id         = COALESCE(ad_catalog.page_id, VALUES(page_id)),' : '') . "
                    updated_at      = VALUES(updated_at)
            ";
            DB::statement($sql, $bindings);
        } else {
            // Postgres / others — fallback to per-row updateOrInsert (slower but works)
            foreach ($byAdId as $b) {
                $existing = DB::table('ad_catalog')->where('ad_id', $b['ad_id'])->first();
                if (!$existing) {
                    DB::table('ad_catalog')->insert(array_merge($b, $host, [
                        'created_at' => $now, 'updated_at' => $now,
                    ]));
                } else {
                    $updates = ['updated_at' => $now];
                    // Backfill nulls
                    foreach (['ad_set_id','ad_set_name','campaign_id','campaign_name','page_name','ad_name'] as $f) {
                        if (empty($existing->$f) && !empty($b[$f])) $updates[$f] = $b[$f];
                    }
                    // Earliest day wins
                    if ($b['first_started'] && (!$existing->first_started || $b['first_started'] < $existing->first_started)) {
                        $updates['first_started'] = $b['first_started'];
                    }
                    if ($b['first_spend_day'] && (!$existing->first_spend_day || $b['first_spend_day'] < $existing->first_spend_day)) {
                        $updates['first_spend_day'] = $b['first_spend_day'];
                    }
                    // Spec 352: only fills a missing creation day.
                    if (!empty($b['ad_created_day']) && empty($existing->ad_created_day)) {
                        $updates['ad_created_day'] = $b['ad_created_day'];
                    }
                    // Spec 368c amendment 2: only fills a missing page id.
                    if (!empty($b['page_id']) && empty($existing->page_id)) {
                        $updates['page_id'] = $b['page_id'];
                    }
                    DB::table('ad_catalog')->where('ad_id', $b['ad_id'])->update($updates);
                }
            }
        }
    }
}
