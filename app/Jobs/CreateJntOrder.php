<?php

namespace App\Jobs;

use App\Models\AppSetting;
use App\Models\JntShipment;
use App\Models\JntBatchRun;
use App\Services\Jnt\JntClient;
use App\Services\Jnt\JntPayloadBuilder;
use App\Services\OrderEncode\OrderPages;
use App\Support\Company;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;



class CreateJntOrder implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;

    /**
     * Seconds the booking lock of one shipment lives: above the job timeout (120 s, so a killed worker's lock
     * still expires) and far below the queue's retry_after (1900 s, so the next try never meets a stale lock).
     */
    public const LOCK_SECONDS = 180;

    /** Spec 368d: the shipment's reason when its order has no company (two or more companies active, D9). */
    public const NO_COMPANY_REASON = 'The page has no company: link it on the No company list first.';

    public function __construct(public int $shipmentId)
    {
        // Every dispatch and every retry of a booking runs on the J&T booking queue (spec 267).
        $this->onQueue(config('jnt.queues.book', 'jnt-book'));
    }

    /**
     * Several jnt-book workers run at once (spec 267): one worker at a time books a shipment. A worker that finds
     * the shipment locked drops its copy of the job (the holder books it); the holder re-reads the shipment after
     * taking the lock, so a shipment with a mailno is never sent to J&T again.
     */
    public function handle(): void
    {
        $lock = Cache::lock('jnt-book:shipment:' . $this->shipmentId, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return;
        }

        try {
            // Spec 368: the booking goes out with the J&T account of the order's company. One company: no read, as today.
            if (Company::single()) {
                $this->book();
            } else {
                $this->bookAsOrderCompany();
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Spec 368d (slice C, item 1): the company of the order is its macro_output_pages row (stamped when the order was
     * saved, so a channel order such as "TELE …" or "RID …" books with the company that took it), else its page's
     * (OrderPages::companyOf). An order of no company (D9: a page with no company row, two or more companies active) or
     * of a company not active on this server uses no company's J&T account: it is logged, the shipment shows the reason
     * and counts once as failed in its run, and it books on a later Retry once the page is linked. The same rule as
     * TelesmsOrders::send.
     */
    private function bookAsOrderCompany(): void
    {
        $moId = (int) DB::table('jnt_shipments')->where('id', $this->shipmentId)->value('macro_output_id');
        $page = (string) DB::table('macro_output')->where('id', $moId)->value('PAGE');
        $co = OrderPages::companyOf($moId, $page);
        if ($co === null || !Company::isActive($co)) {
            $this->waitForCompany($moId, $page, $co);
            return;
        }

        Company::as($co, fn () => $this->book());
    }

    private function waitForCompany(int $moId, string $page, ?string $co): void
    {
        $shipment = JntShipment::query()->find($this->shipmentId);
        if (!$shipment || !empty($shipment->mailno)) return;
        Log::warning('JNT_BOOK_NO_COMPANY', ['shipment_id' => $this->shipmentId, 'order_id' => $moId, 'page' => $page, 'company' => $co]);
        $reason = $co === null ? self::NO_COMPANY_REASON : "The order's company is not active on this server: {$co}.";
        $this->markFail($shipment, $reason, ['reason' => 'no_company', 'company' => $co]);
    }

    /** The try that ends the job (the last of $tries, a timeout, or fail()): the shipment counts once in its run. */
    public function failed(?\Throwable $e): void
    {
        $shipment = JntShipment::query()->find($this->shipmentId);
        if (! $shipment) return;

        $message = $e ? $e->getMessage() : 'failed';
        $this->markFail($shipment, $message, $e ? ['exception' => get_class($e), 'message' => $message] : []);
    }

    private function book(): void
{
    /** @var \App\Models\JntShipment|null $shipment */
    $shipment = JntShipment::query()->find($this->shipmentId);
    if (!$shipment) return;

    // Idempotency: if already has mailno, skip
    if (!empty($shipment->mailno)) return;

    // If run is stopped, skip
    if (!empty($shipment->jnt_batch_run_id)) {
        $run = JntBatchRun::query()->find($shipment->jnt_batch_run_id);
        if ($run && $run->status === 'stopped') return;
    }

    // Load macro_output row
    $row = DB::table('macro_output')->where('id', $shipment->macro_output_id)->first();
    if (!$row) {
        $this->markFail($shipment, 'macro_output not found');
        return;
    }

    $rowArr = (array) $row;
    $norm = $this->normalizeMacroRow($rowArr);

    try {
        $page   = (string) ($norm['page'] ?? '');
        $client = JntClient::fromPageOrConfig($page);

        $origItemName = trim((string)($norm['item_name'] ?? 'Item'));
        $itemName = $origItemName;
        if (preg_match('/^(\d+)\s*[xX]\s+(.+)$/u', $itemName, $m)) {
            $itemName = trim($m[2]);   // stripped — used for payload/remark only
        }
        if ($itemName === '') $itemName = 'Item';

        // Apply force_uppercase if enabled on the account
        if ($client->isForceUppercase()) {
            $norm['full_name']    = mb_strtoupper((string)($norm['full_name'] ?? ''));
            $norm['FULL NAME']    = mb_strtoupper((string)($norm['FULL NAME'] ?? ''));
            $norm['address']      = mb_strtoupper((string)($norm['address'] ?? ''));
            $norm['ADDRESS']      = mb_strtoupper((string)($norm['ADDRESS'] ?? ''));
            $norm['province']     = mb_strtoupper((string)($norm['province'] ?? ''));
            $norm['PROVINCE']     = mb_strtoupper((string)($norm['PROVINCE'] ?? ''));
            $norm['city']         = mb_strtoupper((string)($norm['city'] ?? ''));
            $norm['CITY']         = mb_strtoupper((string)($norm['CITY'] ?? ''));
            $norm['barangay']     = mb_strtoupper((string)($norm['barangay'] ?? ''));
            $norm['BARANGAY']     = mb_strtoupper((string)($norm['BARANGAY'] ?? ''));
            $norm['item_name']    = mb_strtoupper((string)($norm['item_name'] ?? ''));
            $norm['ITEM_NAME']    = mb_strtoupper((string)($norm['ITEM_NAME'] ?? ''));
            $origItemName         = mb_strtoupper($origItemName);
            $itemName             = mb_strtoupper($itemName);
        }

        // Generate stable pure-numeric txlogisticid: 4905026 + MMDD + shipmentId (8 digits)
        $tx = $shipment->txlogisticid;
        if (empty($tx)) {
            $mmdd = now('Asia/Manila')->format('md');
            $tx   = '4905026' . $mmdd . str_pad((string)$shipment->id, 8, '0', STR_PAD_LEFT);
            $shipment->txlogisticid = $tx;
            $shipment->save();
        }

        // ✅ sender from DB (global or per page)
        $senderOpts = $this->resolveSenderOpts($page, $origItemName, $client->isUseItemSenderMapping());

        $payload = JntPayloadBuilder::buildCreateFromMacroOutput($norm, array_merge([
            'txlogisticid'       => $tx,
            'remark'             => $origItemName,
            'eccompanyid'        => $client->getEccompanyid(),
            'customerid'         => $client->getCustomerid(),
            'pickup_days_offset' => (int) AppSetting::get('jnt_pickup_days_offset', $client->getPickupDaysOffset()),
        ], $senderOpts));



        $res = $client->createOrder($payload);

        // Try to get response item
        $item = [];
        if (is_array($res)) {
            if (!empty($res['responseitems'][0]) && is_array($res['responseitems'][0])) {
                $item = $res['responseitems'][0];
            } elseif (!empty($res['orderList'][0]) && is_array($res['orderList'][0])) {
                $item = $res['orderList'][0];
            }
        }

        $successRaw = $item['success'] ?? $res['success'] ?? null;
        $success = $this->toBool($successRaw);

        $tx     = $item['txlogisticid'] ?? $payload['txlogisticid'] ?? null;
        $mailno = $item['mailno'] ?? $item['billcode'] ?? null;
        $reason = $item['reason'] ?? $item['desc'] ?? $res['reason'] ?? $res['msg'] ?? null;

        // ✅ capture exact request/response from client
        $protocol = [
            'endpoint'            => $client->lastRequest['endpoint'] ?? null,
            'msg_type'            => $client->lastRequest['msg_type'] ?? null,
            'logistics_interface' => $client->lastRequest['logistics_interface'] ?? null, // exact JSON string
            'data_digest'         => $client->lastRequest['data_digest'] ?? null,
            'form'                => $client->lastRequest['form'] ?? null,
        ];

        $responsePayload = [
            'http_status' => $client->lastResponse['http_status'] ?? null,
            'raw'         => $client->lastResponse['raw'] ?? null,  // exact raw response
            'json'        => $client->lastResponse['json'] ?? $res, // parsed json
        ];

        $booked = false;
        DB::transaction(function () use (
            $shipment, $success, $tx, $mailno, $reason,
            $payload, $protocol, $responsePayload, &$booked
        ) {
            $locked = JntShipment::query()->lockForUpdate()->find($shipment->id);
            if (!$locked) return;
            if (!empty($locked->mailno)) return;
            $booked = $success && !empty($mailno);

            // ✅ snapshot receiver fields for debugging B063
            $receiver = $payload['receiver'] ?? [];

            $locked->update([
                'txlogisticid'      => $tx,
                'mailno'            => $mailno,
                'success'           => $success ? 1 : 0,
                'reason'            => JntShipment::reasonText($reason),

                'request_payload'   => $payload,
                'request_protocol'  => $protocol,
                'response_payload'  => $responsePayload,

                'receiver_name'     => $receiver['name'] ?? null,
                'receiver_phone'    => $receiver['phone'] ?? null,
                'receiver_prov'     => $receiver['prov'] ?? null,
                'receiver_city'     => $receiver['city'] ?? null,
                'receiver_area'     => $receiver['area'] ?? null,
                'receiver_address'  => $receiver['address'] ?? null,
            ]);

            // Update batch run counters
            if (!empty($locked->jnt_batch_run_id)) {
                $run = JntBatchRun::query()->lockForUpdate()->find($locked->jnt_batch_run_id);
                if ($run) {
                    $run->processed = (int)$run->processed + 1;
                    if ($success) $run->success_count = (int)$run->success_count + 1;
                    else $run->fail_count = (int)$run->fail_count + 1;

                    if ((int)$run->processed >= (int)$run->total) {
                        $run->status = 'finished';
                        $run->finished_at = now();
                    }

                    $run->save();
                }
            }
        });

        // Spec 269: the label is fetched and kept now, so printing only stitches it. Spec 367: only on a server with a
        // jnt-label worker (config jnt.labels.after_booking, off by default).
        if ($booked && \App\Support\CompanyConfig::get('jnt.labels.after_booking', false)) {
            $this->queueLabel((string) $mailno, $page);
        }

    } catch (\Throwable $e) {
        // A missing sender mapping does not fix itself between tries: the job fails now, once (failed() counts it).
        if (str_starts_with($e->getMessage(), 'SENDER_NAME_')) {
            $this->job ? $this->fail($e) : $this->failed($e);
            return;
        }

        // Any other error: the reason shows on the shipment now; the run counts it once, on the last try (failed()).
        $this->markFail($shipment, $e->getMessage(), [
            'exception' => get_class($e),
            'message'   => $e->getMessage(),
        ], false);
        throw $e;
    }
}


    /** The booking is stored already: a label job that cannot be queued never fails it (the print run fetches the label). */
    private function queueLabel(string $mailno, string $page): void
    {
        try {
            FetchJntLabel::dispatch($mailno, $page !== '' ? $page : null, $this->shipmentId);
        } catch (\Throwable $e) {
            Log::warning('J&T label job not queued; the print run fetches the label', [
                'mailno' => $mailno, 'error' => $e->getMessage(),
            ]);
        }
    }

    private function markFail(JntShipment $shipment, string $reason, array $extraResponse = [], bool $count = true): void
    {
        DB::transaction(function () use ($shipment, $reason, $extraResponse, $count) {
            $locked = JntShipment::query()->lockForUpdate()->find($shipment->id);
            if (!$locked) return;
            if (!empty($locked->mailno)) return; // booked already: never mark it failed or count it again

            $locked->update([
                'success' => 0,
                'reason' => JntShipment::reasonText($reason),
                'response_payload' => $extraResponse ?: ($locked->response_payload ?? null),
            ]);

            if ($count && !empty($locked->jnt_batch_run_id)) {
                $run = JntBatchRun::query()->lockForUpdate()->find($locked->jnt_batch_run_id);
                if ($run) {
                    $run->processed = (int)$run->processed + 1;
                    $run->fail_count = (int)$run->fail_count + 1;

                    if ((int)$run->processed >= (int)$run->total) {
                        $run->status = 'finished';
                        $run->finished_at = now();
                    }

                    $run->save();
                }
            }
        });
    }

    private function toBool($v): bool
    {
        if (is_bool($v)) return $v;
        if (is_numeric($v)) return ((int)$v) === 1;
        $s = strtolower(trim((string)$v));
        return in_array($s, ['true', '1', 'yes', 'ok', 'success'], true);
    }

    /**
     * Normalize macro_output row.
     * Your actual columns include: "FULL NAME", "PHONE NUMBER" (with spaces).
     */
    private function normalizeMacroRow(array $rowArr): array
    {
        // Keep original too (builder might read either)
        $fullName = $rowArr['FULL NAME'] ?? $rowArr['FULL_NAME'] ?? $rowArr['full_name'] ?? null;
        $phone = $rowArr['PHONE NUMBER'] ?? $rowArr['PHONE_NUMBER'] ?? $rowArr['phone_number'] ?? null;

        return array_merge($rowArr, [
            'full_name' => $fullName,
            'phone_number' => $phone,
            'address' => $rowArr['ADDRESS'] ?? $rowArr['address'] ?? null,
            'province' => $rowArr['PROVINCE'] ?? $rowArr['province'] ?? null,
            'city' => $rowArr['CITY'] ?? $rowArr['city'] ?? null,
            'barangay' => $rowArr['BARANGAY'] ?? $rowArr['barangay'] ?? null,
            'item_name' => $rowArr['ITEM_NAME'] ?? $rowArr['item_name'] ?? null,
            'cod' => $rowArr['COD'] ?? $rowArr['cod'] ?? null,
            'page' => $rowArr['PAGE'] ?? $rowArr['page'] ?? null,
            'ts_date' => $rowArr['ts_date'] ?? $rowArr['TS_DATE'] ?? null,
        ]);
    }

    private function resolveSenderOpts(string $page, string $itemName = '', bool $useItemMapping = false): array
{
    $page     = trim($page);
    $itemName = trim($itemName);

    // Spec 368d: per company (a channel name such as "TELE 1" may be used by two companies); the server's own: today's key.
    $cacheKey = 'jnt_sender_opts:' . ($page !== '' ? $page : 'default') . Company::cacheSuffix();
    if ($useItemMapping && $itemName !== '') {
        $cacheKey .= ':item:' . md5($itemName);
    }

    return Cache::remember($cacheKey, 60, function () use ($page, $itemName, $useItemMapping) {

        // 1) sender name - per page+item or per page only
        $senderName = null;

        if ($page !== '' && Schema::hasTable('page_sender_mappings')) {
            if ($useItemMapping && $itemName !== '') {
                // Page + Item Name lookup — no fallback. Spec 368d-C1: the booking company's own mapping (one company: no clause).
                $senderName = Company::table('page_sender_mappings')
                    ->where('PAGE', $page)
                    ->where('item_name', $itemName)
                    ->whereNotNull('item_name')
                    ->orderByDesc('id')
                    ->value('SENDER_NAME');
            } else {
                // Page-only lookup (old behavior) — only pick records with no item_name. Spec 368d-C1: the company's own.
                $senderName = Company::table('page_sender_mappings')
                    ->where('PAGE', $page)
                    ->whereNull('item_name')
                    ->orderByDesc('id')
                    ->value('SENDER_NAME');
            }
        }

        // No fallback — if not found, fail with a clear error
        if (!$senderName) {
            throw new \RuntimeException("SENDER_NAME_NOT_FOUND: no page_sender_mappings entry for page='{$page}' item='{$itemName}'");
        }

        // 2) sender address fields - latest (from sender_addresses) — no config fallback.
        // Spec 368c (#10): the latest row of the page's company; one company: the latest row, as before.
        // Spec 368d: the booking runs as the order's company (handle()), so its sender address is that company's latest row.
        $addr = Company::single() ? \App\Models\SenderAddress::latestForPage($page) : \App\Models\SenderAddress::latestFor(Company::current());

        $opts = [
            'sender_name'    => $senderName,
            'sender_phone'   => $addr->jnt_sender_phone   ?? null,
            'sender_mobile'  => $addr->jnt_sender_phone   ?? null,
            'sender_prov'    => $addr->jnt_sender_prov    ?? null,
            'sender_city'    => $addr->jnt_sender_city    ?? null,
            'sender_area'    => $addr->jnt_sender_area    ?? null,
            'sender_address' => $addr->jnt_sender_address ?? null,
        ];

        // remove null/blank
        return array_filter($opts, fn($v) => !is_null($v) && trim((string)$v) !== '');
    });
}



}
