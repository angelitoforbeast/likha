<?php

namespace Tests\Feature\Jnt\Legacy;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Copy of statusSummary, statusSummaryRtsDetails and statusSummaryDetails of App\Http\Controllers\FromJntController
 * from before spec 350 (commit 2de0d30e, lines 16-948). Only the namespace, the class name and this note differ.
 * The spec 350 tests compare the controller with this copy.
 */
class StatusSummaryBefore350 extends Controller
{
   
    public function statusSummary(Request $request)
{
    // Selected date, default = today (Asia/Manila)
    $date = $request->input('date');
    if (empty($date)) {
        $date = Carbon::now('Asia/Manila')->toDateString();
    }

    $rtsGroup = $request->input('rts_group', 'sender_item'); // sender_item | sender | item

    $day      = Carbon::parse($date, 'Asia/Manila');
    $dayStart = $day->copy()->startOfDay();
    $dayEnd   = $day->copy()->endOfDay();

    // 60-day window based on submission_time (including selected date)
    $windowStart = $day->copy()->subDays(60)->startOfDay();
    $windowEnd   = $dayEnd;

    // ---------- Helpers ----------
    $norm = function ($s) {
        $s = mb_strtolower((string)$s);
        return preg_replace('/\s+/u', ' ', trim($s));
    };

    $isReturnedStatus = function (string $s) use ($norm): bool {
        return str_contains($norm($s), 'returned'); // Returned is NOT For Return
    };

    $isForReturnStatus = function (string $s) use ($norm): bool {
    $s = $norm($s);

    // ✅ iwas false-positive: "Returned is NOT For Return"
    if (str_contains($s, 'not for return')) return false;
    if (str_contains($s, 'returned')) return false;

    if (str_contains($s, 'for return')) return true;
    if (preg_match('/\brts\b/i', $s)) return true;

    return false;
};


    $isDeliveringStatus = function (string $s) use ($norm): bool {
        $s = $norm($s);
        return str_contains($s, 'delivering')
            || (str_contains($s, 'deliver') && !str_contains($s, 'delivered'));
    };

    $makeGroupKey = function ($sender, $item) use ($rtsGroup) {
        $sender = trim((string)$sender);
        $item   = trim((string)$item);

        if ($rtsGroup === 'sender') return $sender;
        if ($rtsGroup === 'item')   return $item;

        return $sender . ' | ' . $item; // sender_item
    };

    // ✅ FIX: Delivering scenario 1 vs 2
    // Count Delivering ONLY if there is NO "For Return/RTS" log BEFORE that batch_at (any date).
    $hasForReturnBefore = function (array $allLogs, string $batchAt) use ($isForReturnStatus): bool {
        foreach ($allLogs as $e) {
            if (!is_array($e)) continue;
            $ba = (string)($e['batch_at'] ?? '');
            if ($ba === '') continue;

            // lexicographic compare OK if format is Y-m-d H:i:s consistently
            if ($ba < $batchAt) {
                $to = (string)($e['to'] ?? '');
                if ($to !== '' && $isForReturnStatus($to)) {
                    return true;
                }
            }
        }
        return false;
    };

    // Province normalization + Region grouping
    $normalizeProvince = function ($raw) {
        if (!$raw) return '';
        $s = strtoupper(trim((string)$raw));
        $s = str_replace('.', '', $s);
        $s = preg_replace('/[\s_]+/', '-', $s);

        $map = [
            'NCR'                      => 'METRO-MANILA',
            'NATIONAL-CAPITAL-REGION'  => 'METRO-MANILA',
        ];

        return $map[$s] ?? $s;
    };

    $luzon = array_flip([
        "ABRA","ALBAY","APAYAO","AURORA","BATAAN","BATANES","BATANGAS","BENGUET",
        "BULACAN","CAGAYAN","CAMARINES-NORTE","CAMARINES-SUR","CATANDUANES","CAVITE",
        "IFUGAO","ILOCOS-NORTE","ILOCOS-SUR","ISABELA","KALINGA","LA-UNION","LAGUNA",
        "MARINDUQUE","MASBATE","METRO-MANILA","MOUNTAIN-PROVINCE","NUEVA-ECIJA",
        "NUEVA-VIZCAYA","OCCIDENTAL-MINDORO","ORIENTAL-MINDORO","PALAWAN","PAMPANGA",
        "PANGASINAN","QUEZON","QUIRINO","RIZAL","ROMBLON","SORSOGON","TARLAC","ZAMBALES"
    ]);

    $visayas = array_flip([
        "AKLAN","ANTIQUE","BILIRAN","BOHOL","CAPIZ","CEBU","EASTERN-SAMAR","GUIMARAS",
        "ILOILO","LEYTE","NEGROS-OCCIDENTAL","NEGROS-ORIENTAL","NORTHERN-SAMAR",
        "SIQUIJOR","SOUTHERN-LEYTE","WESTERN-SAMAR"
    ]);

    $mindanao = array_flip([
        "AGUSAN-DEL-NORTE","AGUSAN-DEL-SUR","BASILAN","BUKIDNON","CAMIGUIN","COTABATO",
        "DAVAO-DE-ORO","DAVAO-DEL-NORTE","DAVAO-DEL-SUR","DAVAO-OCCIDENTAL","DAVAO-ORIENTAL",
        "DINAGAT-ISLANDS","LANAO-DEL-NORTE","LANAO-DEL-SUR","MAGUINDANAO","MISAMIS-OCCIDENTAL",
        "MISAMIS-ORIENTAL","SARANGANI","SOUTH-COTABATO","SULTAN-KUDARAT","SULU",
        "SURIGAO-DEL-NORTE","SURIGAO-DEL-SUR","TAWI-TAWI","ZAMBOANGA-DEL-NORTE",
        "ZAMBOANGA-DEL-SUR","ZAMBOANGA-SIBUGAY"
    ]);

    $regionOf = function ($prov) use ($luzon, $visayas, $mindanao) {
        $p = strtoupper(trim((string)$prov));
        if ($p === '') return null;
        if (isset($luzon[$p])) return 'LUZON';
        if (isset($visayas[$p])) return 'VISAYAS';
        if (isset($mindanao[$p])) return 'MINDANAO';
        return null;
    };

    // ==============================
    // LEFT TABLE: Status Summary per batch_at
    // ==============================
    $batches = [];

    $inTransitTodayWaybills = [];
    $fallbackProvinceByWb   = [];

    $ensureBatch = function ($batchAt) use (&$batches) {
        if (!isset($batches[$batchAt])) {
            $batches[$batchAt] = [
                'batch_at'        => $batchAt,
                'delivering_set'  => [],
                'in_transit_set'  => [],
                'for_return_set'  => [],
                'delivering'      => 0,
                'in_transit'      => 0,
                'delivered'       => 0,
                'for_return'      => 0,
            ];
        }
    };

    DB::table('from_jnts')
        ->whereNotNull('status_logs')
        ->whereBetween('submission_time', [$windowStart, $windowEnd])
        ->where('status_logs', 'like', "%{$date}%")
        ->select('id', 'waybill_number', 'status', 'status_logs', 'province')
        ->chunkById(1000, function ($rows) use (
            &$batches,
            $date,
            $ensureBatch,
            $isForReturnStatus,
            $isDeliveringStatus,
            $isReturnedStatus,
            $hasForReturnBefore,
            &$inTransitTodayWaybills,
            &$fallbackProvinceByWb,
            $normalizeProvince
        ) {
            foreach ($rows as $row) {
                $waybill = trim((string)($row->waybill_number ?? ''));
                if ($waybill === '') continue;

                if (!isset($fallbackProvinceByWb[$waybill])) {
                    $fallbackProvinceByWb[$waybill] = $normalizeProvince($row->province ?? '');
                }

                $logs = json_decode((string)$row->status_logs, true);
                if (!is_array($logs) || empty($logs)) continue;

                $dayLogs = [];
                foreach ($logs as $entry) {
                    $batchAt = $entry['batch_at'] ?? null;
                    if (!$batchAt) continue;
                    if (substr((string)$batchAt, 0, 10) !== $date) continue;
                    $dayLogs[] = $entry;
                }
                if (empty($dayLogs)) continue;

                usort($dayLogs, fn($a,$b) => strcmp((string)($a['batch_at'] ?? ''), (string)($b['batch_at'] ?? '')));

                $currentStatus = (string)($row->status ?? '');
                $wasDeliveringToday = false;
                $forReturnCounted   = false;

                foreach ($dayLogs as $entry) {
                    $batchAt = (string)($entry['batch_at'] ?? '');
                    if ($batchAt === '') continue;

                    $ensureBatch($batchAt);

                    $toRaw   = (string)($entry['to'] ?? '');
                    $fromRaw = (string)($entry['from'] ?? '');

                    $toLc = strtolower(trim($toRaw));

                    // ✅ Delivering scenario fix
                    $deliverOk = (str_contains($toLc, 'delivering') && !$hasForReturnBefore($logs, $batchAt));
                    if ($deliverOk) {
                        $batches[$batchAt]['delivering_set'][$waybill] = true;
                        $wasDeliveringToday = true;
                    }

                    if (str_contains($toLc, 'transit')) {
                        $batches[$batchAt]['in_transit_set'][$waybill] = true;
                        $inTransitTodayWaybills[$waybill] = true;
                    }

                    // ✅ For Return OCCURRED today (counts even if later became Returned)
// Count only if this is the FIRST time it became For Return/RTS (no earlier For Return log before this batch_at)
if (!$forReturnCounted && $isForReturnStatus($toRaw)) {
    if (!$hasForReturnBefore($logs, $batchAt)) {
        $batches[$batchAt]['for_return_set'][$waybill] = true;
    }
    $forReturnCounted = true; // stop after first For Return log of the day
}

                }
            }
        }, 'id');

    foreach ($batches as $k => $b) {
        $batches[$k]['delivering'] = count($b['delivering_set'] ?? []);
        $batches[$k]['in_transit'] = count($b['in_transit_set'] ?? []);
        $batches[$k]['for_return'] = count($b['for_return_set'] ?? []);
        unset($batches[$k]['delivering_set'], $batches[$k]['in_transit_set'], $batches[$k]['for_return_set']);
    }

    // ==============================
    // Delivered per batch range (ONE QUERY + bucket)
    // ==============================
    ksort($batches);

    if (!empty($batches)) {
        $keys  = array_keys($batches);
        $times = array_map(fn($k) => Carbon::parse($k, 'Asia/Manila'), $keys);
        $n     = count($keys);

        for ($i=0; $i<$n; $i++) {
            $rangeStart = ($i === 0) ? $dayStart : $times[$i-1];
            $rangeEnd   = ($i === $n-1) ? $dayEnd   : $times[$i];

            $batches[$keys[$i]]['delivered']   = 0;
            $batches[$keys[$i]]['range_start'] = $rangeStart->toDateTimeString();
            $batches[$keys[$i]]['range_end']   = $rangeEnd->toDateTimeString();
        }

        $deliveredTimes = DB::table('from_jnts')
            ->whereNotNull('signingtime')
            ->whereBetween('signingtime', [$dayStart, $dayEnd])
            ->whereBetween('submission_time', [$windowStart, $windowEnd])
            ->whereRaw("LOWER(status) LIKE '%delivered%'")
            ->orderBy('signingtime')
            ->pluck('signingtime');

        $idx = 0;
        foreach ($deliveredTimes as $st) {
            $t = Carbon::parse($st, 'Asia/Manila');
            while ($idx < $n - 1 && $t >= $times[$idx]) $idx++;
            $batches[$keys[$idx]]['delivered']++;
        }
    }

    // Totals
    $totals = ['delivering'=>0,'in_transit'=>0,'delivered'=>0,'for_return'=>0];
    foreach ($batches as $b) {
        $totals['delivering'] += (int)$b['delivering'];
        $totals['in_transit'] += (int)$b['in_transit'];
        $totals['delivered']  += (int)$b['delivered'];
        $totals['for_return'] += (int)$b['for_return'];
    }

    // ==============================
    // In Transit breakdown
    // ==============================
    $inTransitBreakdown = ['luzon'=>0,'visayas'=>0,'mindanao'=>0,'total'=>0];

    $wbList = array_keys($inTransitTodayWaybills);
    $inTransitBreakdown['total'] = count($wbList);

    $provinceByWb = [];
    $macroTable = 'macro_output';

    $macroWaybillCol = null;
    $macroProvinceCol = null;

    if (Schema::hasTable($macroTable)) {
        // ✅ case-insensitive column lookup (safer)
        $cols = Schema::getColumnListing($macroTable);
        $colMap = [];
        foreach ($cols as $col) $colMap[strtolower($col)] = $col;

        $candidatesWaybill = ['jnt_mailno', 'jt_mailno', 'mailno', 'waybill_number', 'tracking_no'];
        foreach ($candidatesWaybill as $c) {
            $k = strtolower($c);
            if (isset($colMap[$k])) { $macroWaybillCol = $colMap[$k]; break; }
        }

        $candidatesProvince = ['province', 'PROVINCE', 'prov'];
        foreach ($candidatesProvince as $c) {
            $k = strtolower($c);
            if (isset($colMap[$k])) { $macroProvinceCol = $colMap[$k]; break; }
        }

        if ($macroWaybillCol && $macroProvinceCol && !empty($wbList)) {
            foreach (array_chunk($wbList, 1000) as $chunk) {
                $rows = DB::table($macroTable)
                    ->whereIn($macroWaybillCol, $chunk)
                    ->select($macroWaybillCol, $macroProvinceCol)
                    ->get();

                foreach ($rows as $r) {
                    $wb = trim((string)($r->{$macroWaybillCol} ?? ''));
                    if ($wb === '') continue;

                    $prov = $normalizeProvince($r->{$macroProvinceCol} ?? '');
                    if ($prov === '') continue;

                    if (!isset($provinceByWb[$wb]) || $provinceByWb[$wb] === '') {
                        $provinceByWb[$wb] = $prov;
                    }
                }
            }
        }
    }

    foreach ($wbList as $wb) {
        if (!isset($provinceByWb[$wb]) || $provinceByWb[$wb] === '') {
            $provinceByWb[$wb] = $fallbackProvinceByWb[$wb] ?? '';
        }
    }

    foreach ($wbList as $wb) {
        $prov = $provinceByWb[$wb] ?? '';
        $grp = $regionOf($prov);
        if ($grp === 'LUZON') $inTransitBreakdown['luzon']++;
        elseif ($grp === 'VISAYAS') $inTransitBreakdown['visayas']++;
        elseif ($grp === 'MINDANAO') $inTransitBreakdown['mindanao']++;
    }

    // ==============================
    // RIGHT TABLE: RTS Summary (grouped within day)
    // ==============================
    $rtsAgg = [];

    $deliveredRows = DB::table('from_jnts')
        ->whereNotNull('signingtime')
        ->whereBetween('signingtime', [$dayStart, $dayEnd])
        ->whereBetween('submission_time', [$windowStart, $windowEnd])
        ->whereRaw("LOWER(status) LIKE '%delivered%'")
        ->select('sender','item_name')
        ->get();

    foreach ($deliveredRows as $r) {
        $key = $makeGroupKey($r->sender, $r->item_name);
        if (!isset($rtsAgg[$key])) {
            $rtsAgg[$key] = [
                'label'     => $key,
                'sender'    => trim((string)$r->sender),
                'item_name' => trim((string)$r->item_name),
                'delivered' => 0,
                'for_return'=> 0,
            ];
        }
        $rtsAgg[$key]['delivered']++;
    }

    DB::table('from_jnts')
        ->whereNotNull('status_logs')
        ->whereBetween('submission_time', [$windowStart, $windowEnd])
        ->where('status_logs', 'like', "%{$date}%")
        ->where(function($q){
            $q->where('status_logs','like','%For Return%')
              ->orWhere('status_logs','like','%for return%')
              ->orWhere('status_logs','like','%RTS%')
              ->orWhere('status_logs','like','%rts%');
        })
        ->select('id','waybill_number','status','status_logs','sender','item_name')
        ->chunkById(1000, function($rows) use (
            &$rtsAgg,
            $date,
            $makeGroupKey,
            $isForReturnStatus,
            $isDeliveringStatus,
            $isReturnedStatus,
            $hasForReturnBefore
        ){
            foreach ($rows as $row) {
                $waybill = trim((string)($row->waybill_number ?? ''));
                if ($waybill === '') continue;

                

                $decoded = json_decode((string)($row->status_logs ?? ''), true);
                if (!is_array($decoded) || empty($decoded)) continue;

                $dayLogs = [];
                foreach ($decoded as $e) {
                    $ba = $e['batch_at'] ?? null;
                    if (!$ba) continue;
                    if (substr((string)$ba, 0, 10) !== $date) continue;
                    $dayLogs[] = $e;
                }
                if (empty($dayLogs)) continue;

                usort($dayLogs, fn($a,$b) => strcmp((string)($a['batch_at'] ?? ''), (string)($b['batch_at'] ?? '')));

                $wasDeliveringToday = false;
                $hit = false;

                foreach ($dayLogs as $e) {
                    $ba      = (string)($e['batch_at'] ?? '');
                    $toRaw   = (string)($e['to'] ?? '');
                    $fromRaw = (string)($e['from'] ?? '');

                    $toLc = strtolower(trim($toRaw));
                    if ($ba !== '' && str_contains($toLc, 'delivering') && !$hasForReturnBefore($decoded, $ba)) {
                        $wasDeliveringToday = true;
                    }

                    // ✅ HIT if For Return happened on selected date AND it's the first ever For Return
if ($isForReturnStatus($toRaw) && !$hasForReturnBefore($decoded, $ba)) {
    $hit = true;
    break;
}

                }

                if (!$hit) continue;

                $key = $makeGroupKey($row->sender, $row->item_name);
                if (!isset($rtsAgg[$key])) {
                    $rtsAgg[$key] = [
                        'label'     => $key,
                        'sender'    => trim((string)$row->sender),
                        'item_name' => trim((string)$row->item_name),
                        'delivered' => 0,
                        'for_return'=> 0,
                    ];
                }
                $rtsAgg[$key]['for_return']++;
            }
        }, 'id');

    $rtsRows = [];
    $rtsTotals = ['delivered'=>0,'for_return'=>0,'rts_rate'=>0];

    foreach ($rtsAgg as $v) {
        $del = (int)$v['delivered'];
        $fr  = (int)$v['for_return'];
        $vol = $del + $fr;
        $rate = $vol > 0 ? ($fr / $vol) * 100 : 0;

        $rtsRows[] = [
            'label'     => $v['label'],
            'sender'    => $v['sender'],
            'item_name' => $v['item_name'],
            'delivered' => $del,
            'for_return'=> $fr,
            'volume'    => $vol,
            'rts_rate'  => $rate,
        ];

        $rtsTotals['delivered']  += $del;
        $rtsTotals['for_return'] += $fr;
    }

    $totalVol = $rtsTotals['delivered'] + $rtsTotals['for_return'];
    $rtsTotals['rts_rate'] = $totalVol > 0 ? ($rtsTotals['for_return'] / $totalVol) * 100 : 0;

    usort($rtsRows, fn($a,$b) => ($b['volume'] <=> $a['volume']));

    return view('jnt_status_summary', [
        'date'              => $date,
        'batches'           => $batches,
        'totals'            => $totals,
        'rtsGroup'          => $rtsGroup,
        'rtsRows'           => $rtsRows,
        'rtsTotals'         => $rtsTotals,
        'inTransitBreakdown'=> $inTransitBreakdown,
    ]);
}





public function statusSummaryRtsDetails(Request $request)
{
    $date     = $request->input('date');
    $rtsGroup = $request->input('rts_group', 'sender_item'); // sender_item | sender | item
    $metric   = $request->input('metric'); // delivered | for_return

    if (!$date || !$metric) {
        return response("Missing params (date/metric).", 422);
    }

    if (!in_array($rtsGroup, ['sender_item','sender','item'], true)) {
        return response("Invalid rts_group.", 422);
    }
    if (!in_array($metric, ['delivered','for_return'], true)) {
        return response("Invalid metric.", 422);
    }

    $sender   = trim((string)$request->input('sender', ''));
    $itemName = trim((string)$request->input('item_name', ''));
    $grp      = trim((string)$request->input('grp', ''));

    if ($rtsGroup === 'sender_item' && ($sender === '' || $itemName === '')) {
        return response("Missing sender/item_name for sender_item.", 422);
    }
    if ($rtsGroup !== 'sender_item' && $grp === '') {
        return response("Missing grp for sender/item.", 422);
    }

    $day      = Carbon::parse($date, 'Asia/Manila');
    $dayStart = $day->copy()->startOfDay();
    $dayEnd   = $day->copy()->endOfDay();

    // same window as main page
    $windowStart = $day->copy()->subDays(60)->startOfDay();
    $windowEnd   = $dayEnd;

    // -------- helpers --------
    $norm = function ($s) {
        $s = mb_strtolower((string)$s);
        return preg_replace('/\s+/u', ' ', trim($s));
    };

    // ✅ STRICT: For Return / RTS only (exclude "Returned" and "Not for return")
    $isForReturnStatus = function (string $s) use ($norm): bool {
        $s = $norm($s);

        if (str_contains($s, 'not for return')) return false;
        if (str_contains($s, 'returned')) return false;

        if (str_contains($s, 'for return')) return true;
        if (preg_match('/\brts\b/i', $s)) return true;

        return false;
    };

    // ✅ same as main: Delivering counts excluded when may For Return BEFORE this batch_at (any date)
    $hasForReturnBefore = function (array $allLogs, string $batchAt) use ($isForReturnStatus): bool {
        // robust compare using Carbon if possible
        try {
            $target = Carbon::parse($batchAt, 'Asia/Manila');
        } catch (\Throwable $e) {
            $target = null;
        }

        foreach ($allLogs as $e) {
            if (!is_array($e)) continue;

            $baStr = (string)($e['batch_at'] ?? '');
            if ($baStr === '') continue;

            $isBefore = false;

            if ($target) {
                try {
                    $ba = Carbon::parse($baStr, 'Asia/Manila');
                    $isBefore = $ba->lt($target);
                } catch (\Throwable $e) {
                    // fallback: string compare
                    $isBefore = ($baStr < $batchAt);
                }
            } else {
                $isBefore = ($baStr < $batchAt);
            }

            if ($isBefore) {
                $to = (string)($e['to'] ?? '');
                if ($to !== '' && $isForReturnStatus($to)) {
                    return true;
                }
            }
        }

        return false;
    };

    // group matcher (case-insensitive)
    $matchGroup = function ($row) use ($rtsGroup, $sender, $itemName, $grp) {
        $rowSender = trim((string)($row->sender ?? ''));
        $rowItem   = trim((string)($row->item_name ?? ''));

        if ($rtsGroup === 'sender_item') {
            return mb_strtolower($rowSender) === mb_strtolower($sender)
                && mb_strtolower($rowItem)   === mb_strtolower($itemName);
        }

        if ($rtsGroup === 'sender') {
            return mb_strtolower($rowSender) === mb_strtolower($grp);
        }

        // item
        return mb_strtolower($rowItem) === mb_strtolower($grp);
    };

    // =========================
    // ✅ DELIVERED DETAILS
    // =========================
    if ($metric === 'delivered') {
        $rows = DB::table('from_jnts')
            ->whereNotNull('signingtime')
            ->whereBetween('signingtime', [$dayStart->toDateTimeString(), $dayEnd->toDateTimeString()])
            ->whereBetween('submission_time', [$windowStart->toDateTimeString(), $windowEnd->toDateTimeString()])
            ->whereRaw("LOWER(status) LIKE '%delivered%'")
            ->select('waybill_number','status','province','submission_time','signingtime','status_logs','sender','item_name')
            ->orderBy('signingtime')
            ->get();

        $items = [];
        foreach ($rows as $r) {
            if (!$matchGroup($r)) continue;

            $logs = [];
            if (!empty($r->status_logs)) {
                $d = json_decode($r->status_logs, true);
                if (is_array($d)) $logs = $d; // FULL logs
            }

            $items[] = [
                'waybill'         => (string)$r->waybill_number,
                'status'          => (string)$r->status,
                'province'        => (string)($r->province ?? ''),
                'submission_time' => (string)($r->submission_time ?? ''),
                'signingtime'     => (string)($r->signingtime ?? ''),
                'logs'            => $logs,
            ];
        }

        return view('jnt_status_summary_details', [
            'title'   => "DELIVERED • " . ($rtsGroup === 'sender_item' ? "{$sender} | {$itemName}" : $grp),
            'date'    => $date,
            'batchAt' => null,
            'metric'  => 'delivered',
            'items'   => $items,
        ]);
    }

    // =========================
    // ✅ FOR_RETURN DETAILS
    // Match main summary:
    // - For Return happened on selected date
    // - and it's the FIRST EVER For Return/RTS (no earlier For Return log before that batch_at)
    // =========================
    $itemsByWaybill = [];

    DB::table('from_jnts')
        ->whereNotNull('status_logs')
        ->whereBetween('submission_time', [$windowStart->toDateTimeString(), $windowEnd->toDateTimeString()])
        ->where('status_logs', 'like', "%{$date}%")
        ->where(function($q){
            $q->where('status_logs','like','%For Return%')
              ->orWhere('status_logs','like','%for return%')
              ->orWhere('status_logs','like','%RTS%')
              ->orWhere('status_logs','like','%rts%');
        })
        ->select('id','waybill_number','status','province','submission_time','signingtime','status_logs','sender','item_name')
        ->orderBy('id')
        ->chunkById(1000, function($rows) use (
            &$itemsByWaybill,
            $matchGroup,
            $date,
            $isForReturnStatus,
            $hasForReturnBefore
        ) {
            foreach ($rows as $row) {
                $waybill = trim((string)($row->waybill_number ?? ''));
                if ($waybill === '' || isset($itemsByWaybill[$waybill])) continue;
                if (!$matchGroup($row)) continue;

                $decoded = json_decode((string)($row->status_logs ?? ''), true);
                if (!is_array($decoded) || empty($decoded)) continue;

                // ✅ find ANY log on selected date that is:
                // For Return/RTS AND first-ever For Return (no earlier)
                $hit = false;

                foreach ($decoded as $e) {
                    $ba = (string)($e['batch_at'] ?? '');
                    if ($ba === '' || substr($ba, 0, 10) !== $date) continue;

                    $toRaw = (string)($e['to'] ?? '');
                    if ($toRaw === '') continue;

                    if ($isForReturnStatus($toRaw) && !$hasForReturnBefore($decoded, $ba)) {
                        $hit = true;
                        break;
                    }
                }

                if (!$hit) continue;

                $itemsByWaybill[$waybill] = [
                    'waybill'         => $waybill,
                    'status'          => (string)($row->status ?? ''),
                    'province'        => (string)($row->province ?? ''),
                    'submission_time' => (string)($row->submission_time ?? ''),
                    'signingtime'     => (string)($row->signingtime ?? ''),
                    'logs'            => $decoded, // FULL logs
                ];
            }
        }, 'id');

    return view('jnt_status_summary_details', [
        'title'   => "FOR_RETURN • " . ($rtsGroup === 'sender_item' ? "{$sender} | {$itemName}" : $grp),
        'date'    => $date,
        'batchAt' => null,
        'metric'  => 'for_return',
        'items'   => array_values($itemsByWaybill),
    ]);
}



public function statusSummaryDetails(Request $request)
{
    $date    = $request->input('date');
    $batchAt = $request->input('batch_at');
    $metric  = $request->input('metric'); // delivering | in_transit | for_return | delivered

    if (!$date || !$batchAt || !$metric) return response("Missing params.", 422);

    $allowed = ['delivering', 'in_transit', 'for_return', 'delivered'];
    if (!in_array($metric, $allowed, true)) return response("Invalid metric.", 422);

    $day      = Carbon::parse($date, 'Asia/Manila');
    $dayStart = $day->copy()->startOfDay();
    $dayEnd   = $day->copy()->endOfDay();

    $windowStart = $day->copy()->subDays(60)->startOfDay();
    $windowEnd   = $dayEnd;

    $norm = function ($s) {
        $s = mb_strtolower((string)$s);
        return preg_replace('/\s+/u', ' ', trim($s));
    };

    $isReturnedStatus = function (string $s) use ($norm): bool {
        return str_contains($norm($s), 'returned');
    };

    $isForReturnStatus = function (string $s) use ($norm): bool {
    $s = $norm($s);

    // ✅ iwas false-positive: "Returned is NOT For Return"
    if (str_contains($s, 'not for return')) return false;
    if (str_contains($s, 'returned')) return false;

    if (str_contains($s, 'for return')) return true;
    if (preg_match('/\brts\b/i', $s)) return true;

    return false;
};


    $isDeliveringStatus = function (string $s) use ($norm): bool {
        $s = $norm($s);
        return str_contains($s, 'delivering')
            || (str_contains($s, 'deliver') && !str_contains($s, 'delivered'));
    };

    // ✅ Delivering scenario fix helper
    $hasForReturnBefore = function (array $allLogs, string $batchAt) use ($isForReturnStatus): bool {
        foreach ($allLogs as $e) {
            if (!is_array($e)) continue;
            $ba = (string)($e['batch_at'] ?? '');
            if ($ba === '') continue;

            if ($ba < $batchAt) {
                $to = (string)($e['to'] ?? '');
                if ($to !== '' && $isForReturnStatus($to)) {
                    return true;
                }
            }
        }
        return false;
    };

    // ✅ DELIVERED: via signingtime range (range passed from UI)
    if ($metric === 'delivered') {
        $rangeStart = $request->input('range_start');
        $rangeEnd   = $request->input('range_end');
        if (!$rangeStart || !$rangeEnd) return response("Missing range_start/range_end for delivered.", 422);

        $rows = DB::table('from_jnts')
            ->whereNotNull('signingtime')
            ->whereBetween('submission_time', [$windowStart->toDateTimeString(), $windowEnd->toDateTimeString()])
            ->whereRaw("LOWER(status) LIKE '%delivered%'")
            ->where('signingtime', '>=', $rangeStart)
            ->where('signingtime', '<=', $rangeEnd)
            ->select('waybill_number', 'status', 'province', 'signingtime', 'submission_time', 'status_logs')
            ->orderBy('signingtime')
            ->get();

        $items = [];
        foreach ($rows as $r) {
            $logs = [];
            if (!empty($r->status_logs)) {
                $decoded = json_decode($r->status_logs, true);
                if (is_array($decoded)) $logs = $decoded;
            }

            $items[] = [
                'waybill'         => (string)$r->waybill_number,
                'status'          => (string)$r->status,
                'province'        => (string)($r->province ?? ''),
                'submission_time' => (string)($r->submission_time ?? ''),
                'signingtime'     => (string)($r->signingtime ?? ''),
                'logs'            => $logs,
            ];
        }

        return view('jnt_status_summary_details', [
            'title'   => "DELIVERED list for {$batchAt}",
            'date'    => $date,
            'batchAt' => $batchAt,
            'metric'  => $metric,
            'items'   => $items,
        ]);
    }

    // delivering / in_transit / for_return: parse status_logs, match exact batchAt
    $candidates = DB::table('from_jnts')
        ->whereNotNull('status_logs')
        ->whereBetween('submission_time', [$windowStart->toDateTimeString(), $windowEnd->toDateTimeString()])
        ->where('status_logs', 'like', '%' . $batchAt . '%')
        ->select('waybill_number', 'status_logs', 'status', 'province', 'signingtime', 'submission_time')
        ->get();

    $items = [];
    foreach ($candidates as $row) {
        $waybill = trim((string)($row->waybill_number ?? ''));
        if ($waybill === '') continue;

        $decoded = json_decode((string)($row->status_logs ?? ''), true);
        if (!is_array($decoded) || empty($decoded)) continue;

        // logs on selected date only
        $dayLogs = [];
        foreach ($decoded as $e) {
            $ba = $e['batch_at'] ?? null;
            if (!$ba) continue;
            if (substr((string)$ba, 0, 10) !== $date) continue;
            $dayLogs[] = $e;
        }
        if (empty($dayLogs)) continue;

        usort($dayLogs, fn($a,$b) => strcmp((string)($a['batch_at'] ?? ''), (string)($b['batch_at'] ?? '')));

        $currentStatus = (string)($row->status ?? '');

        // ✅ Precompute:
        // - whether we were "Delivering to customer" earlier today (scenario 1)
        // - FIRST qualifying For Return batch_at today (to match summary behavior)
        $wasDeliveringToday = false;
        $firstForReturnBa   = null;

        foreach ($dayLogs as $e) {
            $ba      = (string)($e['batch_at'] ?? '');
            $toRaw   = (string)($e['to'] ?? '');
            $fromRaw = (string)($e['from'] ?? '');
            if ($ba === '') continue;

            $toLc = strtolower(trim($toRaw));

            $deliverOk = (str_contains($toLc, 'delivering') && !$hasForReturnBefore($decoded, $ba));
            if ($deliverOk) {
                $wasDeliveringToday = true;
            }

            // FIRST For Return (same as summary: first hit only)
            // ✅ first For Return event (ever) that occurs on selected date
if ($firstForReturnBa === null && $isForReturnStatus($toRaw) && !$hasForReturnBefore($decoded, $ba)) {
    $firstForReturnBa = $ba;
}

        }

        $matched = false;

        foreach ($dayLogs as $e) {
            $ba      = (string)($e['batch_at'] ?? '');
            $toRaw   = (string)($e['to'] ?? '');
            if ($ba === '' || $ba !== $batchAt) continue;

            $toLc = strtolower(trim($toRaw));

            if ($metric === 'delivering') {
                $deliverOk = (str_contains($toLc, 'delivering') && !$hasForReturnBefore($decoded, $ba));
                if ($deliverOk) { $matched = true; break; }

            } elseif ($metric === 'in_transit') {
                if (str_contains($toLc, 'transit')) { $matched = true; break; }

            } elseif ($metric === 'for_return') {
                // ✅ MUST match the FIRST for_return batch_at today (to match summary counts)
                if ($firstForReturnBa !== null && $firstForReturnBa === $batchAt) {
                    $matched = true;
                    break;
                }
            }
        }

        if (!$matched) continue;

        $items[] = [
            'waybill'         => $waybill,
            'status'          => $currentStatus,
            'province'        => (string)($row->province ?? ''),
            'submission_time' => (string)($row->submission_time ?? ''),
            'signingtime'     => (string)($row->signingtime ?? ''),
            'logs'            => $decoded, // FULL logs
        ];
    }

    return view('jnt_status_summary_details', [
        'title'   => strtoupper($metric) . " list for {$batchAt}",
        'date'    => $date,
        'batchAt' => $batchAt,
        'metric'  => $metric,
        'items'   => $items,
    ]);
}
}
