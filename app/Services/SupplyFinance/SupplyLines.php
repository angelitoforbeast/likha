<?php

namespace App\Services\SupplyFinance;

use App\Support\ItemBaseKey;

/**
 * Spec 423: the rows of the Transactions list as the owner's sheet has them, one per order item line
 * (Date | Item | Supplier | Qty | Boxes | Pcs/box | Price/pc | Total | Status | Payment), and one per payment.
 * An order with no lines gives one "(no items)" row. Every line carries its order's payment state. The page and the
 * bot's read (finance-supply) both print these arrays, so they show the same thing. No URLs: file names only.
 */
final class SupplyLines
{
    /** The keys of a row, in order (every row has all of them; the read's JSON documents them). */
    public const KEYS = [
        'kind', 'record', 'order_id', 'payment_id', 'line_id', 'date', 'item', 'item_key', 'supplier_id', 'supplier',
        'qty', 'boxes', 'pcs_per_box', 'price', 'total', 'status', 'received', 'variance',
        'payment_state', 'payment_label', 'payment_left', 'deleted', 'order_no', 'delivered_on',
        'method', 'reference_no', 'notes', 'tag_order_id', 'files',
    ];

    public const METHODS = ['cash' => 'Cash', 'gcash' => 'GCash', 'bank' => 'Bank transfer', 'check' => 'Check'];

    /**
     * @param iterable<object{kind: string, model: mixed}> $records the page's records, in the page's order
     * @param array<string, int> $pcs pcs/box by item key
     * @param array<string, string> $fileNames 'file:<id>' => the name the file was added under
     * @return list<array<string, mixed>>
     */
    public static function rows(iterable $records, PaymentStates $states, array $pcs, array $fileNames): array
    {
        $rows = [];
        foreach ($records as $r) {
            $m = $r->model;
            $deleted = $m->deleted_at !== null;
            if ($r->kind === 'order') {
                $s = $deleted ? ['state' => PaymentStates::NONE, 'left' => 0.0, 'paid' => 0.0] : $states->order((int) $m->id);
                $base = [
                    'record'        => 'order-' . $m->id,
                    'order_id'      => (int) $m->id,
                    'payment_id'    => null,
                    'date'          => $m->order_date?->toDateString(),
                    'supplier_id'   => (int) $m->supplier_id,
                    'supplier'      => $m->supplier->name ?? null,
                    'status'        => (string) $m->status,
                    'payment_state' => $s['state'],
                    'payment_label' => PaymentStates::label($s),
                    'payment_left'  => round((float) $s['left'], 2),
                    'deleted'       => $deleted,
                    'order_no'      => $m->order_no,
                    'delivered_on'  => $m->delivered_at?->toDateString(),
                    'method'        => null,
                    'reference_no'  => null,
                    'tag_order_id'  => null,
                    'files'         => $m->reports->map(fn ($f) => $fileNames['file:' . $f->id] ?? basename((string) $f->path))->values()->all(),
                ];
                $items = $m->items->sortBy('id')->values();
                if ($items->isEmpty()) {
                    $rows[] = ['kind' => 'no_items', 'line_id' => null, 'item' => null, 'item_key' => null, 'qty' => null,
                        'pcs_per_box' => null, 'boxes' => null, 'price' => null, 'total' => round((float) $m->total_cost, 2),
                        'received' => null, 'variance' => null] + $base;
                    continue;
                }
                foreach ($items as $it) {
                    $key = ItemBaseKey::key((string) $it->item_name);
                    $per = $pcs[$key] ?? null;
                    $qty = (int) $it->ordered_qty;
                    $rcv = $it->received_qty === null ? null : (int) $it->received_qty;
                    $rows[] = [
                        'kind'        => 'line',
                        'line_id'     => (int) $it->id,
                        'item'        => (string) $it->item_name,
                        'item_key'    => $key,
                        'qty'         => $qty,
                        'pcs_per_box' => $per,
                        // Boxes = Qty ÷ Pcs/box, at most 2 decimals; blank when pcs/box is not set.
                        'boxes'       => $per ? round($qty / $per, 2) : null,
                        'price'       => round((float) $it->unit_cost, 2),
                        'total'       => round((float) $it->line_total, 2),
                        'received'    => $rcv,
                        'variance'    => $rcv === null ? null : $rcv - $qty,
                    ] + $base;
                }
            } else {
                $tag = $m->supply_order_id === null ? null : (int) $m->supply_order_id;
                $tagged = $tag !== null ? $states->order($tag) : null;
                $rows[] = [
                    'kind'          => 'payment',
                    'record'        => 'payment-' . $m->id,
                    'order_id'      => null,
                    'payment_id'    => (int) $m->id,
                    'line_id'       => null,
                    'date'          => $m->paid_date?->toDateString(),
                    'item'          => null,
                    'item_key'      => null,
                    'supplier_id'   => (int) $m->supplier_id,
                    'supplier'      => $m->supplier->name ?? null,
                    'qty'           => null,
                    'pcs_per_box'   => null,
                    'boxes'         => null,
                    'price'         => null,
                    // The amount paid (the page shows it as −₱).
                    'total'         => round((float) $m->amount, 2),
                    'status'        => 'payment',
                    'received'      => null,
                    'variance'      => null,
                    'payment_state' => PaymentStates::NONE,
                    'payment_label' => '',
                    'payment_left'  => 0.0,
                    'deleted'       => $deleted,
                    'order_no'      => null,
                    'delivered_on'  => null,
                    'method'        => self::METHODS[$m->method] ?? ($m->method ? ucfirst((string) $m->method) : null),
                    'reference_no'  => $m->reference_no,
                    'notes'         => $m->notes,
                    // Only a tag to a live order of the same supplier (and company) counts; any other tag is not shown.
                    'tag_order_id'  => $tagged !== null && $tagged['state'] !== PaymentStates::NONE && ($tagged['supplier_id'] ?? null) === (int) $m->supplier_id ? $tag : null,
                    'files'         => self::paymentFiles($m, $fileNames),
                ];
            }
        }

        // One key order for every row.
        return array_map(fn ($r) => array_merge(array_fill_keys(self::KEYS, null), array_intersect_key($r, array_flip(self::KEYS))), $rows);
    }

    /** Receipt names of a payment; the legacy single receipt_path when it has none. */
    private static function paymentFiles($m, array $fileNames): array
    {
        $names = $m->receipts->map(fn ($f) => $fileNames['file:' . $f->id] ?? basename((string) $f->path))->values()->all();
        if ($names === [] && $m->receipt_path) $names[] = basename((string) $m->receipt_path);

        return $names;
    }

    /** Boxes as the page prints it: up to 2 decimals, no trailing zeros (30 / 12 = "2.5"). */
    public static function number(?float $v): string
    {
        if ($v === null) return '';

        return rtrim(rtrim(number_format($v, 2, '.', ','), '0'), '.');
    }
}
