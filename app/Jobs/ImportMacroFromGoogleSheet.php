<?php

namespace App\Jobs;

use App\Jobs\Concerns\RestoresMissingDefaults;
use App\Models\MacroGsheetSetting;
use App\Models\MacroOutput;
use App\Models\MacroImportRun;
use App\Models\MacroImportRunItem;
use App\Services\OrderIdentity;
use App\Services\OrderEncode\TelesmsOrders;
use App\Services\PlaceholderName;
use App\Services\OrderPhone;
use Google_Client;
use Google\Service\Sheets;
use Google\Service\Sheets\ValueRange;
use Google\Service\Sheets\BatchUpdateValuesRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;

class ImportMacroFromGoogleSheet implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RestoresMissingDefaults; // SerializesModels, at ang payload na mas luma sa klase

    public int $timeout = 3600;
    public int $tries   = 1;

    public function __construct(
        public int $runId,
        public ?int $userId = null
    ) {
        // Sariling worker ang mga import ng orders (Likha at Macro): sunud-sunod, hindi kasabay ng ibang trabaho.
        $this->onConnection('database')->onQueue('orders');
    }

    public function handle()
    {
        set_time_limit(0);

        $run = MacroImportRun::find($this->runId);
        if (!$run) {
            Log::error("MacroImportRun not found: {$this->runId}");
            return;
        }

        // Sarado na ang run (hal. stale na isinara, o force-stopped) bago pa ito nakuha ng worker
        // → huwag nang buhayin o mag-import.
        if (!in_array($run->status, ['queued', 'running'], true)) {
            return;
        }

        // Conditional: kung may nagsara ng run sa pagitan ng pagbasa at ng sulat na ito, walang row na magbabago → hinto.
        $started = MacroImportRun::where('id', $run->id)->whereIn('status', ['queued', 'running'])->update([
            'status'     => 'running',
            'started_at' => $run->started_at ?: now(),
            'message'    => null,
        ]);
        if ($started === 0) {
            return;
        }
        $run->refresh();

        $settings = MacroGsheetSetting::all()->keyBy('id');

        $service = $this->sheets();

        $items = MacroImportRunItem::where('run_id', $run->id)->orderBy('id')->get();

        $runProcessedSettings = 0;
        $runProcessed = 0;
        $runInserted  = 0;
        $runUpdated   = 0;
        $runSkipped   = 0;

        // Collect distinct ts_dates touched by this run → for primary-item recompute hook
        $touchedDates = [];

        foreach ($items as $item) {
            // ✅ Graceful cancel — bago ang bawat sheet, tingnan kung nag-request ang website.
            // Basahin LANG ang cancel_requested (di ini-o-overwrite ng job, kaya persistent).
            if (MacroImportRun::where('id', $run->id)->value('cancel_requested')) {
                // Naka-failed na (isinara ng iba, hal. "Stale: ...") → hinto lang, huwag palitan ang status/message.
                if (MacroImportRun::where('id', $run->id)->value('status') === 'failed') {
                    return;
                }

                $run->update([
                    'status'      => 'failed',
                    'message'     => '🛑 Cancelled by user.',
                    'finished_at' => now(),
                ]);
                MacroImportRunItem::where('run_id', $run->id)
                    ->whereIn('status', ['queued', 'running', 'processing'])
                    ->update(['status' => 'failed', 'message' => 'Cancelled by user.']);
                Log::info("MacroImportRun {$run->id} cancelled by user.");
                return;
            }

            $setting = $item->setting_id ? ($settings[$item->setting_id] ?? null) : null;

            if (!$setting) {
                $item->update([
                    'status'  => 'skipped',
                    'message' => 'Setting not found (deleted?).',
                    'finished_at' => now(),
                ]);

                $runProcessedSettings++;
                $runSkipped++;
                $this->updateRunTotals($run, $runProcessedSettings, $runProcessed, $runInserted, $runUpdated, $runSkipped);
                continue;
            }

            $item->update([
                'status'     => 'running',
                'started_at' => now(),
                'message'    => null,
                'processed'  => 0,
                'inserted'   => 0,
                'updated'    => 0,
                'skipped'    => 0,
            ]);

            $processed = 0;
            $inserted  = 0;
            $updated   = 0;
            $skipped   = 0;
            $noKey     = 0;
            $unlisted  = []; // spec 368c-5: page name => orders saved with no page id
            $missing   = []; // spec 368c-6: page name => no page id and not a channel

            try {
                $spreadsheetId = $this->extractSpreadsheetId($setting->sheet_url);
                if (!$spreadsheetId) {
                    throw new \RuntimeException("Invalid sheet_url");
                }

                $range = trim((string) $setting->sheet_range);
                if ($range === '') {
                    throw new \RuntimeException("Empty sheet_range");
                }

                $parsed = $this->parseA1Range($range);

                $sheetName = $parsed['sheetName'];
                $startRow  = $parsed['startRow'];
                $startCol  = $parsed['startCol'];
                $endCol    = $parsed['endCol'];

                if ($startCol !== 'A') {
                    throw new \RuntimeException("sheet_range must start at A. Given: {$range}");
                }

                $totalCols   = $this->colCount($startCol, $endCol);
                $statusIndex = $totalCols - 1;
                $markCol     = $endCol;

                $response = $service->spreadsheets_values->get($spreadsheetId, $range);
                $values   = $response->getValues();

                if (empty($values)) {
                    $item->update([
                        'status' => 'done',
                        'message' => 'No rows found in range.',
                        'finished_at' => now(),
                    ]);
                    $runProcessedSettings++;
                    $this->updateRunTotals($run, $runProcessedSettings, $runProcessed, $runInserted, $runUpdated, $runSkipped);
                    continue;
                }

                $columnMap = [
                    'TIMESTAMP', 'FULL NAME', 'PHONE NUMBER', 'ADDRESS',
                    'PROVINCE', 'CITY', 'BARANGAY', 'ITEM_NAME',
                    'COD', 'PAGE', 'all_user_input', 'SHOP DETAILS',
                    'CXD', 'AI ANALYZE', 'APP SCRIPT CHECKER', 'STATUS',
                ];

                $updates     = [];
                $maxImport   = 5000;
                $importCount = 0;

                for ($i = 0; $i < count($values); $i++) {
                    $row = array_pad($values[$i], $totalCols, null);

                    $status = trim((string)($row[$statusIndex] ?? ''));

                    // hasData A–P (first 16 cols)
                    $hasData = false;
                    for ($j = 0; $j <= 15; $j++) {
                        if (!empty(trim((string)($row[$j] ?? '')))) {
                            $hasData = true;
                            break;
                        }
                    }

                    // Column O index 14 must have value
                    $hasColumnO = !empty(trim((string)($row[14] ?? '')));

                    if ($status === '' && $hasData && $hasColumnO) {
                        $data = [];

                        foreach ($columnMap as $index => $column) {
                            $data[$column] = $row[$index] ?? null;
                        }

                        $data['PHONE NUMBER'] = Str::limit((string)($data['PHONE NUMBER'] ?? ''), 50);

                        $fbName = OrderIdentity::fbNameFromInput((string)($data['all_user_input'] ?? ''));
                        $data['fb_name'] = $fbName;

                        if (empty($data['PAGE']) && !empty($data['all_user_input'])) {
                            preg_match('/PAGE:\s*(.*?)(?:\r?\n|$)/i', (string)$data['all_user_input'], $pm);
                            $extractedPage = $pm[1] ?? null;
                            if ($extractedPage) {
                                $data['PAGE'] = $extractedPage;
                            }
                        }

                        // normalize timestamp
                        $rawTimestamp = trim((string)($row[0] ?? ''));
                        $timestamp    = null;

                        if ($rawTimestamp !== '') {
                            if (preg_match('/^\d{2}:\d{2} \d{2}-\d{2}-\d{4}$/', $rawTimestamp)) {
                                $timestamp = $rawTimestamp;
                            } elseif ($parsedDt = \DateTime::createFromFormat('Y-m-d H:i:s', $rawTimestamp)) {
                                $timestamp = $parsedDt->format('H:i d-m-Y');
                            } elseif ($parsedDt = \DateTime::createFromFormat('Y-m-d H:i', $rawTimestamp)) {
                                $timestamp = $parsedDt->format('H:i d-m-Y');
                            } elseif ($parsedDt = \DateTime::createFromFormat('G:i d-m-Y', $rawTimestamp)) {
                                $timestamp = $parsedDt->format('H:i d-m-Y');
                            } elseif ($parsedDt = \DateTime::createFromFormat('H:i:s d-m-Y', $rawTimestamp)) {
                                $timestamp = $parsedDt->format('H:i d-m-Y');
                            }

                            if ($timestamp) {
                                $data['TIMESTAMP'] = $timestamp;
                            }
                        }

                        // Walang fb_name: TIMESTAMP + PAGE + phone; walang phone din: kapareho lang ang all_user_input.
                        // Kapag walang tugma, bagong row ang papasok at walang umiiral na order na ginagalaw.
                        // Ang placeholder na pangalan ("Facebook User") ay parang walang pangalan (spec 307).
                        $namePhone = PlaceholderName::is($fbName)
                            ? OrderPhone::forOrder($data['PHONE NUMBER'] ?? null, $data['all_user_input'] ?? null, null)
                            : '';
                        $existing = OrderIdentity::find($timestamp, $data['PAGE'], $fbName, $namePhone, (string)($data['all_user_input'] ?? ''));
                        if (!$existing && PlaceholderName::is($fbName) && $namePhone === '') {
                            $noKey++;
                        }

                        // Track ts_date for primary-item recompute hook.
                        // TIMESTAMP format: "H:i d-m-Y" → extract Y-m-d.
                        if (!empty($timestamp) && preg_match('/^\d{2}:\d{2} (\d{2})-(\d{2})-(\d{4})$/', $timestamp, $dm)) {
                            $touchedDates[$dm[3] . '-' . $dm[2] . '-' . $dm[1]] = true;
                        }

                        if (!$existing) {
                            // Spec 368c-5: the order and its macro_output_pages row (page id through the page settings, the page's
                            // company or the importer's), in one transaction. Never refused: a page with no page id is listed.
                            $made = \App\Services\OrderEncode\OrderPages::create($data);
                            $pg = (string) ($data['PAGE'] ?? '');
                            $missing[$pg] ??= \App\Services\OrderEncode\OrderPages::missing($pg); // 368c-6: a channel (OrderChannels) is not missing
                            if ($missing[$pg]) $unlisted[$pg] = ($unlisted[$pg] ?? 0) + 1;
                            // Bagong order lang (hindi ang update sa ibaba): ang confirmation call ng TeleSMS (spec 314), pagkatapos ng commit.
                            // Spec 320: naghihintay muna ilang segundo, at ang phone ay hinuhusgahan sa padala (napupunan o
                            // naaayos ito pagkatapos ng insert).
                            app(TelesmsOrders::class)->queueAfterImport($made);
                            $inserted++;
                        } else {
                            $protectedFields = [
                                'FULL NAME',
                                'PHONE NUMBER',
                                'ADDRESS',
                                'PROVINCE',
                                'CITY',
                                'BARANGAY',
                                'STATUS',
                            ];

                            foreach ($protectedFields as $field) {
                                if (!empty($existing[$field])) {
                                    unset($data[$field]);
                                }
                            }

                            $existing->update($data);
                            $updated++;
                        }

                        $processed++;

                        $updates[] = new ValueRange([
                            'range'  => "{$sheetName}!{$markCol}" . ($startRow + $i),
                            'values' => [['IMPORTED']],
                        ]);

                        $importCount++;
                        if ($importCount >= $maxImport) {
                            break;
                        }
                    } else {
                        // skipped row (either already imported or no data)
                        // We don't count this as skipped per-row to avoid huge counts.
                    }
                }

                if (!empty($updates)) {
                    $batchBody = new BatchUpdateValuesRequest([
                        'valueInputOption' => 'RAW',
                        'data'             => $updates,
                    ]);

                    $service->spreadsheets_values->batchUpdate($spreadsheetId, $batchBody);
                }

                $item->update([
                    'status'     => 'done',
                    'processed'  => $processed,
                    'inserted'   => $inserted,
                    'updated'    => $updated,
                    'skipped'    => $skipped,
                    'message'    => ($processed > 0 ? 'Imported successfully.' : 'No eligible rows (blank status + valid data).')
                        . ($noKey > 0 ? " {$noKey} row(s) walang pangalan at phone: bagong row, walang ginalaw na umiiral na order." : '')
                        . ($unlisted !== [] ? ' ' . \App\Services\OrderEncode\OrderPages::unlistedText($unlisted) : ''),
                    'finished_at'=> now(),
                ]);

                $runProcessedSettings++;
                $runProcessed += $processed;
                $runInserted  += $inserted;
                $runUpdated   += $updated;
                $runSkipped   += $skipped;

                $this->updateRunTotals($run, $runProcessedSettings, $runProcessed, $runInserted, $runUpdated, $runSkipped);

            } catch (\Throwable $e) {
                \App\Support\GoogleSheetsAuth::logIfDenied($e, $setting->id, 'macro'); // spec 416: 403 = not shared with the company's account
                Log::error("❌ Macro GSheet Import Failed (setting {$setting->id}): " . $e->getMessage(), [
                    'setting_id' => $setting->id,
                    'sheet_url'  => $setting->sheet_url,
                    'sheet_range'=> $setting->sheet_range,
                ]);

                $item->update([
                    'status'      => 'failed',
                    'message'     => $e->getMessage(),
                    'finished_at' => now(),
                ]);

                $runProcessedSettings++;
                $this->updateRunTotals($run, $runProcessedSettings, $runProcessed, $runInserted, $runUpdated, $runSkipped);
            }
        }

        // finalize run
        $finalStatus = 'done';

        // if any failed
        $failedCount = MacroImportRunItem::where('run_id', $run->id)->where('status', 'failed')->count();
        if ($failedCount > 0) $finalStatus = 'failed';

        // Conditional update: habang queued/running pa lang ang run, anuman ang cancel_requested
        // (Cancel na na-click sa huling sheet → tapos pa rin sa totoong resulta). Ang run na isinara na
        // (force-stop o stale close) ay iniiwan kung ano ito; hindi ginagawang done.
        MacroImportRun::where('id', $run->id)
            ->whereIn('status', ['queued', 'running'])
            ->update([
                'status'      => $finalStatus,
                'finished_at' => now(),
                'message'     => $finalStatus === 'failed'
                    ? "May {$failedCount} sheet(s) na failed."
                    : 'Import completed.',
            ]);

        // === Recompute daily_page_primary_item for touched dates ===
        // Wrapped in try/catch so any failure here never marks the import as failed.
        if (!empty($touchedDates)) {
            try {
                $svc = app(\App\Services\DailyPrimaryItemService::class);
                // Spec 368b: the recompute keeps to one company's pages, so it runs for each company the server serves
                // (one call, as before, with one company).
                $summary = [];
                foreach (\App\Support\Company::served() as $co) {
                    $summary[$co] = \App\Support\Company::as($co, fn () => $svc->recomputeDates(array_keys($touchedDates)));
                }
                if (count($summary) === 1) $summary = reset($summary);
                Log::info('daily_page_primary_item recompute after macro import', [
                    'run_id'  => $run->id,
                    'dates'   => array_keys($touchedDates),
                    'summary' => $summary,
                ]);
            } catch (\Throwable $e) {
                Log::warning('daily_page_primary_item recompute failed (non-fatal): ' . $e->getMessage(), [
                    'run_id' => $run->id,
                ]);
            }
        }

        // Bagong orders sa macro → invalidate /owner/private cache so next
        // reload fetches fresh per-page summary. Cheap sentinel bump.
        \App\Http\Controllers\OwnerPrivateController::bumpCacheVersion();
        // Spec 326: ang mga petsang ginalaw lang ang babasahin ulit ng item-summary.
        \App\Services\OwnerPrivate\SummaryDays::ordersChanged(array_keys($touchedDates));
    }

    /** Ang Google Sheets client ng import (ang credentials ng app); hiwalay para ang test ay makapagbigay ng fake na sheet. */
    protected function sheets(): Sheets
    {
        $client = new Google_Client();
        $client->setApplicationName('Laravel GSheet');
        $client->setScopes([Sheets::SPREADSHEETS]);
        \App\Support\GoogleSheetsAuth::configure($client); // spec 416: the company's own credential, else the server's
        $client->setAccessType('offline');

        return new Sheets($client);
    }

    private function updateRunTotals(MacroImportRun $run, int $processedSettings, int $processed, int $inserted, int $updated, int $skipped): void
    {
        $run->update([
            'processed_settings' => $processedSettings,
            'total_processed'    => $processed,
            'total_inserted'     => $inserted,
            'total_updated'      => $updated,
            'total_skipped'      => $skipped,
        ]);
    }

    private function extractSpreadsheetId($url)
    {
        preg_match('/\/d\/([a-zA-Z0-9-_]+)/', (string)$url, $matches);
        return $matches[1] ?? null;
    }

    private function parseA1Range(string $range): array
    {
        $range = trim($range);

        if (!preg_match('/^([^!]+)!([A-Z]+)(\d+):([A-Z]+)(\d+)?$/i', $range, $m)) {
            throw new \InvalidArgumentException("Invalid sheet_range format: {$range}");
        }

        return [
            'sheetName' => $m[1],
            'startCol'  => strtoupper($m[2]),
            'startRow'  => (int) $m[3],
            'endCol'    => strtoupper($m[4]),
            'endRow'    => isset($m[5]) ? (int) $m[5] : null,
        ];
    }

    private function colToNumber(string $col): int
    {
        $col = strtoupper($col);
        $n = 0;

        for ($i = 0; $i < strlen($col); $i++) {
            $n = $n * 26 + (ord($col[$i]) - ord('A') + 1);
        }

        return $n;
    }

    private function colCount(string $startCol, string $endCol): int
    {
        return $this->colToNumber($endCol) - $this->colToNumber($startCol) + 1;
    }
}
