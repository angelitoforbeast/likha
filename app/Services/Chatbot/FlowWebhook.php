<?php

namespace App\Services\Chatbot;

use App\Models\MacroOutput;
use App\Services\OrderEncode\ForbeastOrders;
use App\Services\OrderEncode\LiveOrder;
use App\Services\OrderEncode\TelesmsOrders;
use App\Services\OrderEncode\Upload;

/**
 * The flow's Webhook step (spec 321): posts the run's order row (the row Upload to macro saved in this run, or else the
 * customer's open row, the same row Encode order takes) to one destination. next = posted, or a skip (no order row, posted
 * before, a rule of the destination); failed = the post failed or was refused, or the destination is missing. The Test
 * tab never posts: it says what it would post and which fields.
 */
class FlowWebhook
{
    public const NO_ROW = 'No order row';
    public const MISSING = 'Destination missing';
    /** Every field TeleSMS takes (the blank ones are left out of a real post). */
    private const TELESMS_FIELDS = ['external_id', 'source', 'shop_name', 'customer_name', 'customer_phone', 'item', 'cod_amount', 'province', 'city',
        'barangay', 'address', 'details', 'ordered_at'];

    public function __construct(private WebhookDestinations $destinations, private WebhookSender $sender, private TelesmsOrders $telesms, private LiveOrder $live)
    {
    }

    /** @return array{port: string, note: string, no_order?: bool} */
    public function run(FlowRun $run, string $nodeId, array $c): array
    {
        $destId = WebhookDestinations::cleanId($c['destination'] ?? '');
        $dest = $destId !== '' ? $this->destinations->find($destId) : null;
        if ($dest === null) {
            $run->event('webhook', $nodeId, ['result' => 'failed', 'error' => self::MISSING]);

            return ['port' => 'failed', 'note' => self::MISSING];
        }
        $name = $dest['name'];

        if ($run->test) {
            $row = $this->row($run);
            $fields = $dest['format'] === 'order_json' ? WebhookSender::ORDER_JSON_FIELDS : ($row ? array_keys($this->telesms->payload($row)) : self::TELESMS_FIELDS);
            $run->event('webhook', $nodeId, ['result' => 'test', 'destination' => $name]);

            return ['port' => 'next', 'note' => 'Test: would post order ' . ($row ? ForbeastOrders::ref((int) $row->id) : '(no order row in this test)') . ' to ' . $name
                . ': fields ' . implode(', ', $fields)];
        }
        if (!BotcakeOutbox::enabled()) {
            $run->event('webhook', $nodeId, ['result' => 'skipped', 'destination' => $name]);

            return ['port' => 'next', 'note' => BotcakeOutbox::SWITCHED_OFF];
        }
        $run->runId ??= bin2hex(random_bytes(4));
        $row = $this->row($run);
        if (!$row) {
            $run->event('webhook', $nodeId, ['result' => 'no_row', 'destination' => $name]);

            return ['port' => 'next', 'note' => self::NO_ROW];
        }

        [$port, $note, $result] = $dest['builtin'] ? $this->telesms($run, $nodeId, $row) : $this->saved($run, $nodeId, $dest, $row);
        $run->event('webhook', $nodeId, ['result' => $result, 'destination' => $name, 'row' => (string) $row->id] + ($port === 'failed' ? ['error' => $note] : []));

        return ['port' => $port, 'note' => $note];
    }

    /** The run's order row: the one Upload to macro saved in this run, or else the customer's open row (as Encode order). */
    private function row(FlowRun $run): ?MacroOutput
    {
        $up = Upload::ofRun($run);

        return $up ? MacroOutput::find($up->macro_output_id) : $this->live->openRow($run->pageName, (string) $run->fields->psid);
    }

    /** @return array{0: string, 1: string, 2: string} port, note, result */
    private function telesms(FlowRun $run, string $nodeId, MacroOutput $row): array
    {
        $ref = ForbeastOrders::ref((int) $row->id, (string) $row->PAGE);
        $r = $this->telesms->sendFromStep($row, $run->flowId, $nodeId);
        $state = (string) ($r['state'] ?? '');

        return match ($r['result']) {
            'not_set' => ['failed', 'TeleSMS is not set up on this server (URL or key)', 'failed'],
            'not_new' => ['next', 'Not posted to TeleSMS: the order is not new (go-live or 24 h age)', 'skipped'],
            'sent' => ['next', 'Posted order ' . $ref . ' to TeleSMS', 'sent'],
            'skipped' => ['next', 'Not posted to TeleSMS: ' . $state, 'skipped'],
            'failed' => ['failed', 'TeleSMS refused order ' . $ref . ': ' . $state, 'failed'],
            'paused' => ['failed', 'TeleSMS refused the key: order ' . $ref . ' is sent when TeleSMS takes it again', 'paused'],
            'retry' => ['failed', 'TeleSMS did not answer: retrying in the background', 'retry'],
            default => match (true) { // already: another path has this order
                $state === TelesmsOrders::SENT => ['next', 'Already posted order ' . $ref . ' to TeleSMS', 'already'],
                in_array($state, [TelesmsOrders::QUEUED, TelesmsOrders::WAITING, TelesmsOrders::PAUSED], true) => ['next', 'Already queued for TeleSMS: order ' . $ref, 'already'],
                str_starts_with($state, TelesmsOrders::SKIPPED . ':') => ['next', 'Not posted to TeleSMS earlier: ' . $state, 'already'],
                default => ['failed', 'TeleSMS refused order ' . $ref . ' earlier: ' . $state, 'already'],
            },
        };
    }

    /** @return array{0: string, 1: string, 2: string} port, note, result */
    private function saved(FlowRun $run, string $nodeId, array $dest, MacroOutput $row): array
    {
        $ref = ForbeastOrders::ref((int) $row->id, (string) $row->PAGE);
        $name = $dest['name'];
        $r = $this->sender->send($dest, $row, $run->flowId, $nodeId);

        return match ($r['result']) {
            'refused' => ['failed', 'Post to ' . $name . ' refused: ' . $r['reason'], 'refused'],
            'no_key' => ['failed', 'The key of ' . $name . ' cannot be read (add it again)', 'failed'],
            'skipped' => ['next', 'Not posted to ' . $name . ': ' . $r['reason'], 'skipped'],
            'already' => ['next', 'Already posted order ' . $ref . ' to ' . $name, 'already'],
            'busy' => ['next', 'Already being posted: order ' . $ref . ' to ' . $name, 'already'],
            'sent' => ['next', 'Posted order ' . $ref . ' to ' . $name . ' (HTTP ' . $r['code'] . ')', 'sent'],
            default => ['failed', 'Post to ' . $name . ' failed: ' . ($r['code'] ?? null ? 'HTTP ' . $r['code'] . (($r['reason'] ?? '') !== '' ? ' (' . $r['reason'] . ')' : '') : 'no answer'), 'failed'],
        };
    }
}
