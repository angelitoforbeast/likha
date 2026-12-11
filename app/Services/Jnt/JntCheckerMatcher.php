<?php

namespace App\Services\Jnt;

use App\Models\FeeSetting;
use App\Models\MacroOutput;
use App\Models\PageSenderMapping;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Ang pagtutugma ng J&T Order Checker (/jnt/checker): Excel/ZIP ng J&T laban sa macro_output.
 *
 * Inilipat nang buo mula sa JntCheckerController@upload (spec 283) para tumakbo sa queue job sa halip
 * na sa web request, dahil lumalampas ito sa 60 s ng nginx sa malalaking upload. Pareho ang mga patakaran
 * ng pagtutugma; ang binago lang ay kung saan ito tumatakbo. Ang regression test sa
 * tests/Feature/Jnt/JntCheckerTest.php ay nagpapatunay na pareho ang resulta sa lumang code.
 *
 * Spec 344: the rule above ("today's rule") runs first, and its matches are final. After it, senders, pages,
 * items and names are compared with Ñ, É and other letters in capitals or small letters as the same (anyCase),
 * but only for rows and orders that are left over, and only when the choice is clear (matchAnyCase).
 */
class JntCheckerMatcher
{
    /**
     * @return array{error: ?string, success: ?string, data: array}
     *   data: ang mga variable ng view (results, counts, notInExcelRows bilang plain arrays, ...) at
     *   'updatable' (list ng ['id' => macro_output id, 'waybill' => ...]).
     */
    public function run(
        string $path,
        string $ext,
        string $originalName,
        ?string $start,
        ?string $end,
        string $host,
        string $workDir
    ): array {
        // Spec 368b: the company of the upload (the host it was made on); only its pages' orders and sender mappings are read.
        $co = \App\Support\Company::ofHost($host);

        // Preload Sender -> Page mapping (NO N+1)
        // Spec 368d-C1: the upload company's own mapping rows (host_scope NULL = the server's own; one company: no clause).
        $mappings = (\App\Support\Company::single()
            ? PageSenderMapping::select('SENDER_NAME', 'PAGE')
            : \App\Support\Company::scopeHost(PageSenderMapping::select('SENDER_NAME', 'PAGE'), 'host_scope', $co))->get();
        $senderToPage = $mappings
            ->mapWithKeys(function ($m) {
                $sender = strtolower($this->normText($m->SENDER_NAME));
                $page   = $this->normText($m->PAGE);
                return [$sender => $page];
            })
            ->all();
        $anyCaseSenderToPage = $this->anyCaseSenderToPage($mappings);

        // =========================
        // Step A: Read Excel(s)
        // =========================
        $allResults = [];
        $skippedCancelCount = 0;
        $processedFilesCount = 0;

        if ($ext === 'zip') {
            $tmpDir = rtrim($workDir, '/\\') . DIRECTORY_SEPARATOR . 'extracted';
            if (!is_dir($tmpDir)) @mkdir($tmpDir, 0775, true);

            // finally: laging buburahin ang na-extract na folder, kahit may error o exception sa gitna.
            try {
                $zip = new \ZipArchive();
                if ($zip->open($path) !== true) {
                    return $this->error('Failed to open ZIP file.');
                }

                $zip->extractTo($tmpDir);
                $zip->close();

                $excelFiles = $this->findExcelFilesRecursive($tmpDir);

                if (empty($excelFiles)) {
                    return $this->error('ZIP contains no .xlsx or .xls files.');
                }

                foreach ($excelFiles as $filePath) {
                    $processedFilesCount++;
                    $label = basename($filePath);

                    $parsed = $this->parseExcelFileToResults($filePath, $senderToPage, $anyCaseSenderToPage, $label);
                    if ($parsed['error']) {
                        return $this->error("File {$label}: " . $parsed['error']);
                    }

                    $skippedCancelCount += $parsed['skippedCancelCount'];
                    $allResults = array_merge($allResults, $parsed['results']);
                }
            } finally {
                $this->rrmdir($tmpDir);
            }
        } else {
            $processedFilesCount = 1;

            $label = $originalName;

            $parsed = $this->parseExcelFileToResults($path, $senderToPage, $anyCaseSenderToPage, $label);
            if ($parsed['error']) {
                return $this->error($parsed['error']);
            }

            $skippedCancelCount = $parsed['skippedCancelCount'];
            $allResults = $parsed['results'];
        }

        // If everything got skipped (e.g., all Cancel Order)
        if (empty($allResults)) {
            return [
                'error'   => null,
                'success' => 'Uploaded successfully, but all rows were filtered out (Cancel Order).',
                'data'    => [
                    'results'             => [],
                    'matchedCount'        => 0,
                    'notMatchedCount'     => 0,
                    'notInExcelCount'     => 0,
                    'notInExcelRows'      => [],
                    'filter_date_start'   => $start,
                    'filter_date_end'     => $end,
                    'updatableCount'      => 0,
                    'mappingMissingCount' => 0,
                    'skippedCancelCount'  => $skippedCancelCount,
                    'processedFilesCount' => $processedFilesCount,
                    'perfectMatch'        => false,
                    'sfMismatchCount'     => 0,
                    'sfCorrectCount'      => 0,
                    'sfNoDataCount'       => 0,
                    'expectedShippingFee' => null,
                    'updatable'           => [],
                ],
            ];
        }

        // =========================
        // Step SF: Get expected shipping fee from Fee Settings
        // =========================
        $host = strtolower($host);
        // SF lookup uses filter_date_start + 1 day (e.g. checking May 5 orders → look up May 6 rate)
        $refDate = Carbon::parse($start)->addDay()->toDateString();
        $expectedSF = FeeSetting::getRate('shipping_fee_per_order', $host, $refDate);

        // Compare shipping fee for each row
        $sfMismatchCount = 0;
        $sfCorrectCount  = 0;
        $sfNoDataCount   = 0;

        foreach ($allResults as &$row) {
            if (!isset($row['shipping_fee']) || $row['shipping_fee'] === null || $row['shipping_fee'] === '') {
                $row['sf_status'] = 'no_data';
                $sfNoDataCount++;
            } elseif ($expectedSF === null) {
                // No shipping fee setting configured yet
                $row['sf_status'] = 'no_setting';
                $sfNoDataCount++;
            } else {
                $actualSF = (float) $row['shipping_fee'];
                $diff = abs($actualSF - $expectedSF);
                if ($diff < 0.01) {
                    $row['sf_status'] = 'correct';
                    $sfCorrectCount++;
                } else {
                    $row['sf_status'] = 'mismatch';
                    $row['sf_expected'] = $expectedSF;
                    $sfMismatchCount++;
                }
            }
        }
        unset($row);

        // =========================
        // Step B: Filter MacroOutput by date if provided
        // =========================
        $query = \App\Services\OrderEncode\OrderPages::scope(MacroOutput::select('id', 'PAGE', 'PHONE NUMBER', 'ITEM_NAME', 'COD', 'TIMESTAMP', 'FULL NAME'), 'PAGE', $co)
            ->where('STATUS', 'PROCEED');

        $driver = DB::getDriverName();

        if ($start && $end) {
            try {
                if ($driver === 'pgsql') {
                    $query->whereRaw(
                        "to_date(substring(\"TIMESTAMP\" from '.{10}$'), 'DD-MM-YYYY') BETWEEN ? AND ?",
                        [$start, $end]
                    );
                } else {
                    $query->whereBetween(
                        DB::raw("STR_TO_DATE(RIGHT(`TIMESTAMP`, 10), '%d-%m-%Y')"),
                        [date('Y-m-d', strtotime($start)), date('Y-m-d', strtotime($end))]
                    );
                }
            } catch (\Throwable $e) {
                Log::warning('⚠️ Invalid date range.', ['err' => $e->getMessage()]);
            }
        } elseif ($start) {
            try {
                if ($driver === 'pgsql') {
                    $query->whereRaw(
                        "to_date(substring(\"TIMESTAMP\" from '.{10}$'), 'DD-MM-YYYY') = ?",
                        [$start]
                    );
                } else {
                    $query->where(
                        DB::raw("STR_TO_DATE(RIGHT(`TIMESTAMP`, 10), '%d-%m-%Y')"),
                        '=',
                        date('Y-m-d', strtotime($start))
                    );
                }
            } catch (\Throwable $e) {
                Log::warning('⚠️ Invalid single date.', ['err' => $e->getMessage()]);
            }
        }

        Log::info('🗓️ Date Filter Start:', ['start' => $start]);
        Log::info('🗓️ Date Filter End:', ['end' => $end]);
        Log::info('📦 MacroOutput count after date + status filter:', ['count' => $query->count()]);

        $macroOutputRecords = $query->get();

        // =========================
        // Step C: Build Macro multiset (key -> list of ids)
        // =========================
        $macroKeyToRows = [];
        $phoneNames     = []; // normPhone → [normName => true] — para ma-detect ang SHARED phone
        foreach ($macroOutputRecords as $mo) {
            $k = $this->makeKey(
                $mo->PAGE,
                $mo->{'PHONE NUMBER'},
                $mo->ITEM_NAME,
                $mo->COD
            );
            $normName = strtolower($this->normText($mo->{'FULL NAME'} ?? ''));
            $macroKeyToRows[$k][] = [
                'id'        => (int) $mo->id,
                'full_name' => $this->normText($mo->{'FULL NAME'} ?? ''), // display
                'name'      => $normName,                                  // para sa name match
                'used'      => false,
            ];
            if ($normName !== '') {
                $phoneNames[$this->normPhone($mo->{'PHONE NUMBER'})][$normName] = true;
            }
        }

        // SHARED / placeholder phone = isang phone na pag-aari ng 2+ MAGKAIBANG tao
        // (hal. ang "fixed phone" na inilalagay kapag invalid ang totoong number).
        // Isinasama ang Excel names para mahuli kahit iisa lang ang macro row sa range.
        // Sa ganitong phone, HINDI maaasahan ang phone bilang identity → kailangan ng
        // name match kahit singleton ang key.
        foreach ($allResults as $r0) {
            $nm = $r0['receiver_name_norm'] ?? '';
            if ($nm !== '' && !empty($r0['receiver'])) $phoneNames[$r0['receiver']][$nm] = true;
        }
        $sharedPhone = [];
        foreach ($phoneNames as $ph => $names) {
            if (count($names) >= 2) $sharedPhone[$ph] = true;
        }

        // =========================
        // Step D: STRICT 1-to-1 match (duplicates MUST match)
        // =========================
        $mappingMissingCount = 0;

        foreach ($allResults as &$res) {
            if (!$res['key']) {
                if ($res['page'] === '❌ Not Found in Mapping') $mappingMissingCount++;
                $res['matched'] = false;
                $res['matched_id'] = null;
                continue;
            }

            $k = $res['key'];

            if (empty($macroKeyToRows[$k])) {
                $res['matched'] = false;
                $res['matched_id'] = null;
                continue;
            }

            // Kapag SHARED/placeholder ang phone (2+ tao ang gumagamit), hindi
            // maaasahan ang phone → KAILANGAN ang name match kahit singleton ang key.
            $needName = !empty($sharedPhone[$res['receiver']]);
            $excelName = $res['receiver_name_norm'] ?? '';
            $pick = -1;

            // 1) Name match: unused macro row na TUGMANG-TUGMA ang FULL NAME ↔ Receiver.
            if ($excelName !== '') {
                foreach ($macroKeyToRows[$k] as $i => $g) {
                    if (!$g['used'] && $g['name'] !== '' && $g['name'] === $excelName) { $pick = $i; break; }
                }
            }
            // 2) In-order fallback — TOTOONG phone lang (iisang tao ang may-ari, kaya
            //    ligtas kahit duplicate). Kapag SHARED/placeholder ang phone at walang
            //    name match → HINDI mag-fa-fallback → mananatiling "not matched" (hindi
            //    susulatan ng waybill) para hindi mapunta sa maling tao.
            if ($pick === -1 && !$needName) {
                foreach ($macroKeyToRows[$k] as $i => $g) {
                    if (!$g['used']) { $pick = $i; break; }
                }
            }

            if ($pick === -1) {
                // duplicates exhausted
                $res['matched'] = false;
                $res['matched_id'] = null;
                continue;
            }

            $macroKeyToRows[$k][$pick]['used'] = true;
            $res['matched'] = true;
            $res['matched_id'] = $macroKeyToRows[$k][$pick]['id'];
            $res['macro_full_name'] = $macroKeyToRows[$k][$pick]['full_name'];
        }
        unset($res);

        // =========================
        // Step E: Not in Excel (EXTRA in Macro) = remaining ids after allocation
        // =========================
        $extraMacroIds = [];
        foreach ($macroKeyToRows as $k => $rows) {
            foreach ($rows as $g) {
                if (!$g['used']) $extraMacroIds[] = $g['id'];
            }
        }

        // faster membership lookup
        $extraIdSet = [];
        foreach ($extraMacroIds as $id) $extraIdSet[$id] = true;

        // =========================
        // Step E2: rows and orders that are left over, compared with any capital or small letters (spec 344)
        // =========================
        foreach ($this->matchAnyCase($allResults, $macroOutputRecords, $extraIdSet) as $i => $mo) {
            $allResults[$i]['matched'] = true;
            $allResults[$i]['matched_id'] = (int) $mo->id;
            $allResults[$i]['macro_full_name'] = $this->normText($mo->{'FULL NAME'} ?? '');
            unset($extraIdSet[(int) $mo->id]);
        }

        // Plain arrays (hindi Eloquent model) dahil isinusulat ito sa JSON file ng run.
        $notInExcelRows = $macroOutputRecords->filter(function ($row) use ($extraIdSet) {
            return isset($extraIdSet[(int)$row->id]);
        })->values()->map(fn ($row) => $row->getAttributes())->all();

        $notInExcelCount = count($notInExcelRows);

        // =========================
        // Step F: Summary counts + sort
        // =========================
        $matchedCount    = collect($allResults)->where('matched', true)->count();
        $notMatchedCount = collect($allResults)->where('matched', false)->count();

        // Sort: SF mismatch first, then mapping-missing, then unmatched, then matched
        $allResults = collect($allResults)->sortBy(function ($r) {
            if (($r['sf_status'] ?? '') === 'mismatch') return 0;
            if (($r['page'] ?? '') === '❌ Not Found in Mapping') return 1;
            return ($r['matched'] ? 3 : 2);
        })->values()->all();

        // remove temp fields
        foreach ($allResults as &$r) { unset($r['key'], $r['receiver_name_norm']); }
        unset($r);

        // =========================
        // Step G: Updatable rows (STRICT: only assigned matched_id)
        // matched + has waybill + has mapped page
        // =========================
        $updatable = collect($allResults)
            ->filter(fn($r) =>
                !empty($r['matched']) &&
                !empty($r['matched_id']) &&
                !empty($r['waybill']) &&
                !empty($r['page']) &&
                $r['page'] !== '❌ Not Found in Mapping'
            )
            ->map(fn($r) => [
                'id' => (int)$r['matched_id'],
                'waybill' => $r['waybill'],
            ])
            ->values()
            ->all();

        $uniqueUpdatableCount = count(array_unique(array_column($updatable, 'id')));

        // Perfect match definition:
        // - all excel rows matched
        // - no extra macro rows
        // - no mapping missing
        $perfectMatch = ($notMatchedCount === 0) && ($notInExcelCount === 0) && ($mappingMissingCount === 0);

        return [
            'error'   => null,
            'success' => null,
            'data'    => [
                'results'              => $allResults,
                'matchedCount'         => $matchedCount,
                'notMatchedCount'      => $notMatchedCount,
                'notInExcelCount'      => $notInExcelCount,
                'notInExcelRows'       => $notInExcelRows,
                'filter_date_start'    => $start,
                'filter_date_end'      => $end,
                'updatableCount'       => $uniqueUpdatableCount,

                'mappingMissingCount'  => $mappingMissingCount,
                'skippedCancelCount'   => $skippedCancelCount,
                'processedFilesCount'  => $processedFilesCount,
                'perfectMatch'         => $perfectMatch,

                // shipping fee
                'sfMismatchCount'      => $sfMismatchCount,
                'sfCorrectCount'       => $sfCorrectCount,
                'sfNoDataCount'        => $sfNoDataCount,
                'expectedShippingFee'  => $expectedSF,

                'updatable'            => $updatable,
            ],
        ];
    }

    /**
     * Sender => page under the new rule, for senders today's rule doesn't find. It reads every mapping row (today's
     * lookup keeps only one of the names it sees as the same), and a sender is left out when its names lead to
     * more than one page. When the page itself has several spellings, the first in byte order is shown, so the
     * order of the rows never decides anything.
     */
    private function anyCaseSenderToPage(iterable $mappings): array
    {
        $pages = [];
        foreach ($mappings as $m) {
            $page = $this->normText($m->PAGE);
            $pages[$this->anyCase(strtolower($this->normText($m->SENDER_NAME)))][$this->anyCase(strtolower($page))][] = $page;
        }

        $senderToPage = [];
        foreach ($pages as $sender => $samePages) {
            if (count($samePages) !== 1) continue;
            $spellings = reset($samePages);
            sort($spellings, SORT_STRING);
            $senderToPage[$sender] = $spellings[0];
        }

        return $senderToPage;
    }

    /**
     * The matches the new rule adds. It never changes a match today's rule made.
     *
     * The rows and orders that the new rule makes the same form a group: the same page, phone, item and COD. They
     * also need the same name if two or more people use the phone (checked with the new rule), or if there's no
     * phone. A group counts all its rows and orders, including the ones today's rule matched. It adds a match only
     * when it has exactly one order and one row, and both are still free. Rows with the same waybill are one parcel,
     * so they count as one row, and the first one gets the order. Any other group is unclear and adds nothing.
     *
     * @param array $freeIds order id => true, for the orders today's rule didn't use
     * @return array<int, MacroOutput> index in $results => the order
     */
    private function matchAnyCase(array $results, iterable $orders, array $freeIds): array
    {
        // Only a phone that still has an unmatched row can get a match.
        $phones = [];
        foreach ($results as $res) {
            if (!$res['matched'] && $res['page'] !== '❌ Not Found in Mapping') $phones[$res['receiver']] = true;
        }

        // The phones that need the name: no phone ('' or '0'), and any phone with two or more names.
        $needName = ['' => true, '0' => true];
        $nameOn = []; // phone => its first name
        $addName = function (string $phone, string $name) use (&$needName, &$nameOn): void {
            if ($name === '') return;
            $nameOn[$phone] ??= $name;
            if ($nameOn[$phone] !== $name) $needName[$phone] = true;
        };
        foreach ($results as $res) {
            if (isset($phones[$res['receiver']])) $addName($res['receiver'], $this->anyCase($res['receiver_name_norm']));
        }
        foreach ($orders as $mo) {
            $phone = $this->normPhone($mo->{'PHONE NUMBER'});
            if (isset($phones[$phone])) $addName($phone, $this->anyCase(strtolower($this->normText($mo->{'FULL NAME'} ?? ''))));
        }

        // null: the name is needed and there isn't one. Texts never have a line break (normText), so groups can't mix.
        $groupOf = function (string $phone, string $key, string $name) use (&$needName): ?string {
            if (!isset($needName[$phone])) return $key;
            $name = $this->anyCase($name);

            return $name !== '' ? $key . "\n" . $name : null;
        };

        $firstRow = [];   // group => index in $results
        $foundOrder = []; // group => the order
        $unclear = [];    // group => true
        foreach ($results as $i => $res) {
            $phone = $res['receiver'];
            if (!isset($phones[$phone]) || $res['page'] === '❌ Not Found in Mapping') continue;
            $g = $groupOf($phone, $this->anyCaseKey($res['page'], $phone, $res['item'], $res['cod']), $res['receiver_name_norm']);
            if ($g === null) continue;

            $firstRow[$g] ??= $i;
            if ($res['matched']) $unclear[$g] = true;
            if ($i !== $firstRow[$g] && ($res['waybill'] === '' || $res['waybill'] !== $results[$firstRow[$g]]['waybill'])) $unclear[$g] = true;
        }
        foreach ($orders as $mo) {
            $phone = $this->normPhone($mo->{'PHONE NUMBER'});
            if (!isset($phones[$phone])) continue;
            $g = $groupOf($phone, $this->anyCaseKey($mo->PAGE, $phone, $mo->ITEM_NAME, $mo->COD),
                strtolower($this->normText($mo->{'FULL NAME'} ?? '')));
            if ($g === null || !isset($firstRow[$g])) continue;

            if (isset($foundOrder[$g])) $unclear[$g] = true;
            if (!isset($freeIds[(int) $mo->id])) $unclear[$g] = true;
            $foundOrder[$g] ??= $mo;
        }

        $matches = [];
        foreach ($foundOrder as $g => $mo) {
            if (!isset($unclear[$g])) $matches[$firstRow[$g]] = $mo;
        }

        return $matches;
    }

    /**
     * Ang mabilis na ZIP check sa web request: bukas ba at may .xlsx/.xls sa loob. Binabasa lang ang
     * listahan ng entries (walang extract), para agad makita ng staff ang parehong error gaya ng dati.
     */
    public function zipPrecheckError(string $path): ?string
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return 'Failed to open ZIP file.';
        }

        $hasExcel = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (str_ends_with($name, '/')) continue;
            if (in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['xlsx', 'xls'], true)) {
                $hasExcel = true;
                break;
            }
        }
        $zip->close();

        return $hasExcel ? null : 'ZIP contains no .xlsx or .xls files.';
    }

    private function error(string $message): array
    {
        return ['error' => $message, 'success' => null, 'data' => []];
    }

    // ============================================================
    // Excel parsing (supports Order Status filter != "Cancel Order")
    // ============================================================
    private function parseExcelFileToResults(string $path, array $senderToPage, array $anyCaseSenderToPage, string $fileLabel): array
    {
        try {
            $spreadsheet = IOFactory::load($path);
            $sheet = $spreadsheet->getActiveSheet();
            $data = $sheet->toArray(null, true, true, true);
        } catch (\Throwable $e) {
            Log::error('❌ Excel load error: ' . $e->getMessage(), ['file' => $fileLabel]);
            return ['error' => 'Failed to read Excel file.', 'results' => [], 'skippedCancelCount' => 0];
        }

        $data = array_values($data);
        if (empty($data) || !isset($data[0])) {
            return ['error' => 'Excel file has no header row.', 'results' => [], 'skippedCancelCount' => 0];
        }

        // header map
        $headers = $data[0];
        $headerMap = [];
        foreach ($headers as $col => $value) {
            $normalized = strtolower(trim(preg_replace('/\s+/', ' ', (string)($value ?? ''))));
            if ($normalized !== '') $headerMap[$normalized] = $col;
        }

        // required columns
        $senderCol = $this->resolveHeader($headerMap, ['sender name', 'sender', 'shipper']);
        $receiverCol = $this->resolveHeader($headerMap, [
            'receiver cellphone', 'receiver phone', 'receiver mobile',
            'consignee phone', 'consignee cellphone', 'phone number', 'contact number',
        ]);
        $itemCol = $this->resolveHeader($headerMap, ['item name', 'item', 'product name', 'product']);
        $codCol = $this->resolveHeader($headerMap, ['cod', 'cod amt', 'cod amount', 'cod value']);

        // order status (required dahil gusto mo i-filter)
        $statusCol = $this->resolveHeader($headerMap, ['order status', 'status', 'orderstatus', 'order_status']);

        $missing = [];
        if (!$senderCol)   $missing[] = 'Sender Name';
        if (!$receiverCol) $missing[] = 'Receiver Cellphone';
        if (!$itemCol)     $missing[] = 'Item Name';
        if (!$codCol)      $missing[] = 'COD';
        if (!$statusCol)   $missing[] = 'Order Status';

        if (count($missing)) {
            return ['error' => 'Missing column(s): ' . implode(', ', $missing), 'results' => [], 'skippedCancelCount' => 0];
        }

        // optional waybill
        $waybillCol = $this->resolveHeader($headerMap, [
            'waybill', 'waybill no', 'waybill number',
            'tracking no', 'tracking number', 'tracking',
            'airwaybill', 'awb', 'awb no', 'awb number',
        ]);

        // optional shipping fee
        $shippingFeeCol = $this->resolveHeader($headerMap, [
            'total shipping cost', 'shipping cost', 'total freight',
            'shipping fee', 'freight', 'freight cost', 'sf',
            'delivery fee', 'delivery cost',
        ]);

        // optional RECEIVER NAME — para sa tie-breaker kapag may duplicate na
        // page+phone+item+cod (hal. maraming order na iisang fixed phone).
        $receiverNameCol = $this->resolveHeader($headerMap, [
            'receiver name', 'consignee name', 'recipient name', 'customer name',
            'receiver', 'consignee', 'recipient',
        ]);

        $rows = array_slice($data, 1);

        $results = [];
        $skippedCancelCount = 0;

        foreach ($rows as $row) {
            $status = strtolower($this->normText($row[$statusCol] ?? ''));
            // Filter: skip Cancel Order (kahit may trailing spaces / different casing)
            if ($status === 'cancel order') {
                $skippedCancelCount++;
                continue;
            }

            $sender   = $this->normText($row[$senderCol] ?? '');
            $receiver = $this->normPhone($row[$receiverCol] ?? '');
            $item     = $this->normText($row[$itemCol] ?? '');
            $cod      = $this->normCod($row[$codCol] ?? '0');
            $waybill  = $waybillCol ? $this->normText($row[$waybillCol] ?? '') : '';

            // Parse shipping fee (optional)
            $shippingFee = null;
            if ($shippingFeeCol) {
                $rawSF = $row[$shippingFeeCol] ?? '';
                $rawSF = preg_replace('/[^0-9.]/', '', (string) $rawSF);
                if ($rawSF !== '' && $rawSF !== '.') {
                    $shippingFee = number_format((float) $rawSF, 2, '.', '');
                }
            }

            $mappedPage = $senderToPage[strtolower($sender)] ?? '';
            $key = $mappedPage ? $this->makeKey($mappedPage, $receiver, $item, $cod) : null;
            // Only when today's rule finds no page. The row still has no key, so it takes no part in Step D.
            if (!$mappedPage) {
                $mappedPage = $anyCaseSenderToPage[$this->anyCase(strtolower($sender))] ?? '';
            }

            $results[] = [
                'source_file'  => $fileLabel,
                'order_status' => $this->normText($row[$statusCol] ?? ''),

                'sender'       => $sender,
                'page'         => $mappedPage ?: '❌ Not Found in Mapping',
                'receiver'     => $receiver,
                'item'         => $item,
                'cod'          => $cod, // "299.00"
                'waybill'      => $waybill,
                'shipping_fee' => $shippingFee,

                'matched'      => false,
                'matched_id'   => null,
                'key'          => $key, // temp
                // Receiver NAME (display) + normalized temp copy para sa duplicate tie-breaker
                'receiver_name'      => $receiverNameCol ? $this->normText($row[$receiverNameCol] ?? '') : '',
                'receiver_name_norm' => $receiverNameCol ? strtolower($this->normText($row[$receiverNameCol] ?? '')) : '',
                'macro_full_name'    => null, // FULL NAME ng na-match na macro row (display)
            ];
        }

        return ['error' => null, 'results' => $results, 'skippedCancelCount' => $skippedCancelCount];
    }

    // ============================================================
    // ZIP helpers
    // ============================================================
    private function findExcelFilesRecursive(string $dir): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile()) continue;
            $ext = strtolower($file->getExtension());
            if (in_array($ext, ['xlsx', 'xls'], true)) {
                $out[] = $file->getPathname();
            }
        }

        return $out;
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) return;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isDir()) @rmdir($file->getPathname());
            else @unlink($file->getPathname());
        }

        @rmdir($dir);
    }

    // ============================================================
    // Helpers
    // ============================================================
    private function resolveHeader(array $headerMap, array $aliases): ?string
    {
        foreach ($aliases as $a) {
            $k = strtolower(trim(preg_replace('/\s+/', ' ', $a)));
            if (isset($headerMap[$k])) return $headerMap[$k];
        }
        return null;
    }

    private function normText($v): string
    {
        $v = (string) $v;
        $v = str_replace('Ã±', 'ñ', $v);
        $v = trim(preg_replace('/\s+/', ' ', $v));
        return $v;
    }

    private function normPhone($v): string
    {
        $p = preg_replace('/\D+/', '', (string) $v);

        // 63xxxxxxxxxx -> 0xxxxxxxxxx
        if (str_starts_with($p, '63') && strlen($p) === 12) $p = '0' . substr($p, 2);
        // 9xxxxxxxxx -> 09xxxxxxxxx
        if (strlen($p) === 10 && str_starts_with($p, '9')) $p = '0' . $p;

        return $p;
    }

    private function normCod($v): string
    {
        $raw = preg_replace('/[^0-9.]/', '', (string) $v);
        if ($raw === '' || $raw === '.') return '0.00';
        return number_format((float) $raw, 2, '.', '');
    }

    private function makeKey($page, $phone, $item, $cod): string
    {
        return strtolower($this->normText($page)) . '|' .
            $this->normPhone($phone) . '|' .
            strtolower($this->normText($item)) . '|' .
            $this->normCod($cod);
    }

    /** makeKey() for the new rule. Each text is compared on its own, so an invalid one doesn't affect the others. */
    private function anyCaseKey($page, $phone, $item, $cod): string
    {
        return $this->anyCase(strtolower($this->normText($page))) . "\n" .
            $this->normPhone($phone) . "\n" .
            $this->anyCase(strtolower($this->normText($item))) . "\n" .
            $this->normCod($cod);
    }

    /**
     * The new rule for one text: takes the text today's rule compares (normText, then strtolower) and also makes
     * Ñ, É and the other capital letters small. Only for comparing, never for showing or saving.
     *
     * - Texts that are the same today stay the same.
     * - "Ã‘" (a capital Ñ saved or read with the wrong encoding) becomes ñ.
     * - A capital changes only if it and its small letter are a pair both ways. So İ doesn't become i, and the
     *   Kelvin sign doesn't become k. No letter or symbol is removed or replaced with another one.
     * - Text that isn't valid UTF-8 stays as it is.
     */
    private function anyCase(string $text): string
    {
        if (!preg_match('/[\x80-\xFF]/', $text)) return $text; // faster for plain text; changes nothing

        // preg gives null when the text isn't valid UTF-8, and then the text stays as it is.
        return preg_replace_callback('/\p{Lu}/u', function (array $m): string {
            $small = mb_convert_case($m[0], MB_CASE_LOWER_SIMPLE, 'UTF-8');

            return mb_convert_case($small, MB_CASE_UPPER_SIMPLE, 'UTF-8') === $m[0] ? $small : $m[0];
        }, str_replace("\u{C3}\u{2018}", "\u{D1}", $text)) ?? $text;
    }
}
