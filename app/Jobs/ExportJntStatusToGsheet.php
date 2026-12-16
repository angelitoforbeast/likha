<?php

namespace App\Jobs;

use App\Jobs\Concerns\RestoresMissingDefaults;
use App\Models\JntChatblastGsheetSetting;
use App\Services\Jnt\JntPsids;
use Carbon\Carbon;
use Google\Client as GoogleClient;
use Google\Service\Sheets;
use Google\Service\Sheets\ValueRange;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ExportJntStatusToGsheet implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RestoresMissingDefaults; // SerializesModels, at ang payload na mas luma sa klase

    public int $timeout = 1200; // 20 mins

    public function __construct(
        public string $status = 'All',
        public string $dateRangeRaw = ''
    ) {}

    public function handle(): void
    {
        $setting = JntChatblastGsheetSetting::latest('id')->first();
        if (!$setting) {
            Log::warning('ExportJntStatusToGsheet: no settings found.');
            return;
        }

        $spreadsheetId = $this->extractSpreadsheetId($setting->sheet_url);
        if (!$spreadsheetId) {
            Log::error('ExportJntStatusToGsheet: invalid sheet URL in settings.');
            return;
        }

        $q = $this->rowsQuery();

        // ===== Google Sheets service =====
        $client = new GoogleClient();
        $client->setApplicationName('Laravel JNT Export');
        $client->setScopes([Sheets::SPREADSHEETS]);
        \App\Support\GoogleSheetsAuth::configure($client); // spec 416: the company's own credential, else the server's
        $client->setAccessType('offline');

        $service = new Sheets($client);

        $range = $setting->sheet_range; // ex: Export!A:K

        // ===== append in chunks using cursor (memory safe) =====
        $chunk = [];
        $chunkSize = 500;
        $written = 0;

        foreach ($q->cursor() as $r) {
            $chunk[] = $r;

            if (count($chunk) >= $chunkSize) {
                $written += $this->appendChunk($service, $spreadsheetId, $range, $this->sheetRows($chunk));
                $chunk = [];
            }
        }

        if (!empty($chunk)) {
            $written += $this->appendChunk($service, $spreadsheetId, $range, $this->sheetRows($chunk));
        }

        Log::info("ExportJntStatusToGsheet: done. rows={$written}");
    }

    /**
     * Spec 405: the sheet cells of a chunk of rowsQuery() rows, with each row's botcake_psid (MAX per waybill in
     * macro_output) looked up for this chunk's waybills only.
     *
     * @param array<int, object> $rows
     * @return array<int, array<int, string>>
     */
    public function sheetRows(array $rows): array
    {
        JntPsids::attach($rows);

        return array_map(fn ($r) => [
            (string)($r->submission_time ?? ''),
            (string)($r->waybill_number ?? ''),
            (string)($r->receiver ?? ''),
            (string)($r->sender ?? ''),
            (string)($r->page ?? ''),
            (string)($r->cod ?? ''),
            (string)($r->status ?? ''),
            (string)($r->rts_reason ?? ''),
            (string)($r->signingtime ?? ''),
            (string)($r->item_name ?? ''),
            (string)($r->botcake_psid ?? ''),
        ], $rows);
    }

    /** The rows the export writes (status and date filters), sorted newest first; botcake_psid comes from sheetRows(). */
    public function rowsQuery(): \Illuminate\Database\Query\Builder
    {
        // ===== filters (same logic as your controller) =====
        $allowed = ['All','Delivered','For Return','Returned','In Transit','Delivering','In Transit + Delivering'];
        $status = in_array($this->status, $allowed, true) ? $this->status : 'All';

        $defaultStart = Carbon::now('Asia/Manila')->startOfMonth()->subMonth()->startOfDay();
        $defaultEnd   = Carbon::now('Asia/Manila')->endOfMonth()->endOfDay();

        [$startAt, $endAt] = $this->parseDateRange(trim($this->dateRangeRaw), $defaultStart, $defaultEnd);

        $driver = DB::getDriverName();

        $q = DB::table('from_jnts as j')
            ->select([
                'j.submission_time',
                'j.waybill_number',
                'j.receiver',
                'j.sender',
                'j.cod',
                'j.status',
                'j.rts_reason',
                'j.signingtime',
                'j.item_name',
                'psm.page as page',
            ]);

        // Spec 381 L12: the exporting company's sender mappings only (host_scope; one company: no clause), so a sender both
        // companies map prints this company's page.
        if ($driver === 'mysql') {
            $q->leftJoinSub(\App\Support\Company::table('page_sender_mappings')
                ->selectRaw('sender_name, MAX(page) AS page')->groupBy('sender_name'), 'psm', function ($join) {
                $join->on(DB::raw('BINARY psm.sender_name'), '=', DB::raw('BINARY j.sender'));
            });
        } else {
            $q->leftJoinSub(\App\Support\Company::table('page_sender_mappings')
                ->selectRaw('"SENDER_NAME" AS sender_name, MAX("PAGE") AS page')->groupBy('SENDER_NAME'), 'psm', function ($join) {
                $join->on('psm.sender_name', '=', 'j.sender');
            });
        }

        $q->whereBetween('j.submission_time', [$startAt->toDateTimeString(), $endAt->toDateTimeString()]);
        // Spec 368b, 368c amendment 1: the company's parcels, by host_scope (the job runs as the company that asked for the export).
        \App\Support\Company::scopeHost($q, 'j.host_scope');

        // Status rules (same as yours)
        if ($status !== 'All') {
            if ($status === 'In Transit + Delivering') {
                $q->where(function ($w) {
                    $w->where('j.status', 'In Transit')
                      ->orWhere(function ($d) {
                          $d->where('j.status', 'Delivering')
                            ->where(function ($rr) {
                                $rr->whereNull('j.rts_reason')
                                   ->orWhere(DB::raw("TRIM(COALESCE(j.rts_reason,''))"), '=', '');
                            });
                      });
                });
            } elseif ($status === 'Delivering') {
                $q->where('j.status', 'Delivering')
                  ->where(function ($rr) {
                      $rr->whereNull('j.rts_reason')
                         ->orWhere(DB::raw("TRIM(COALESCE(j.rts_reason,''))"), '=', '');
                  });
            } else {
                $q->where('j.status', '=', $status);
            }
        }

        $q->orderByDesc('j.submission_time');

        return $q;
    }

    private function appendChunk(Sheets $service, string $spreadsheetId, string $range, array $rows): int
    {
        $body = new ValueRange(['values' => $rows]);

        $service->spreadsheets_values->append(
            $spreadsheetId,
            $range,
            $body,
            [
                'valueInputOption' => 'USER_ENTERED',
                'insertDataOption' => 'INSERT_ROWS',
            ]
        );

        return count($rows);
    }

    private function extractSpreadsheetId(string $url): ?string
    {
        if (preg_match('/\/d\/([a-zA-Z0-9-_]+)/', $url, $m)) return $m[1];
        return null;
    }

    private function parseDateRange(string $raw, Carbon $fallbackStart, Carbon $fallbackEnd): array
    {
        if ($raw === '') return [$fallbackStart, $fallbackEnd];

        $parts = preg_split('/\s+to\s+/i', $raw);
        if (!$parts || count($parts) !== 2) return [$fallbackStart, $fallbackEnd];

        try {
            $start = Carbon::parse(trim($parts[0]), 'Asia/Manila')->startOfDay();
            $end   = Carbon::parse(trim($parts[1]), 'Asia/Manila')->endOfDay();

            if ($end->lessThan($start)) {
                [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
            }

            return [$start, $end];
        } catch (\Throwable $e) {
            return [$fallbackStart, $fallbackEnd];
        }
    }
}
