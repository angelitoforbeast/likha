<?php

namespace Tests\Feature\SiteReads\Shipping397;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 397: made-up shipping rows for the RTS, Hold, Hold download and Supply pins and reads. "Now" is fixed at
 * 2026-12-10 12:00 Manila. Shop L and Shop L2 are likha pages (senders Sender L and Sender L2); with $two, Shop I is an
 * incepxion page (Sender I) with rows of its own that a likha read must never show.
 */
trait ShippingFixture
{
    protected function freezeNow(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'Asia/Manila'));
    }

    /** Inserts only the columns the table has (the migrations of a bare sqlite database differ a little from live). */
    protected function putRow(string $table, array $row): int
    {
        $cols = array_flip(Schema::getColumnListing($table));

        return (int) DB::table($table)->insertGetId(array_intersect_key($row, $cols));
    }

    protected function seedShipping(bool $two = false): void
    {
        $this->mysqlFunctions();
        $this->pageOf('Shop L', 'likha');
        $this->pageOf('Shop L2', 'likha');
        $this->senderOf('Shop L', 'Sender L');
        $this->senderOf('Shop L2', 'Sender L2');
        if ($two) {
            $this->pageOf('Shop I', 'incepxion');
            $this->senderOf('Shop I', 'Sender I');
        }

        // Orders: page, item, day (Y-m-d), hh:mm, waybill (null/'' = none), status.
        $orders = [
            ['Shop L', 'Soap', '2026-11-03', '09:15', 'W100', 'PROCEED'],
            ['Shop L', '2 x Soap', '2026-11-03', '10:20', 'W101', 'PROCEED'],
            ['Shop L', 'Soap', '2026-11-20', '11:00', 'W102', 'PROCEED'],
            ['Shop L', 'Lotion', '2026-11-28', '12:30', 'W103', 'PROCEED'],
            ['Shop L', '1 x Lamp', '2026-12-01', '08:00', 'W104', 'PROCEED'],
            ['Shop L', '2 x Lamp', '2026-12-02', '13:45', 'W105', 'CANNOT PROCEED'],
            ['Shop L', 'Soap', '2026-12-05', '14:00', '', 'PROCEED'],
            ['Shop L', 'Soap', '2026-12-07', '15:10', 'W106', 'PROCEED'],
            ['Shop L', 'Lotion', '2026-12-08', '16:00', 'W107', 'PROCEED'],
            ['Shop L', '3x Soap', '2026-12-09', '17:30', 'W108', 'PROCEED'],
            ['Shop L2', 'Soap', '2026-11-15', '09:00', 'W200', 'PROCEED'],
            ['Shop L2', 'Fan', '2026-12-03', '09:30', 'W201', 'PROCEED'],
            ['Shop L2', 'Fan', '2026-12-04', '10:00', null, 'PROCEED'],
            ['Shop L2', 'Fan', '2026-12-08', '10:30', 'W202', 'PROCEED'],
            ['Shop L2', 'Lotion', '2026-12-09', '11:30', 'W203', 'PROCEED'],
            ['Shop L2', '2 x Fan', '2026-12-09', '19:00', 'W204', 'PROCEED'],
            ['Shop L2', 'Soap', '2026-10-01', '08:00', 'W205', 'PROCEED'],
        ];
        if ($two) {
            $orders[] = ['Shop I', 'Secret Item', '2026-12-02', '10:00', 'W900', 'PROCEED'];
            $orders[] = ['Shop I', 'Soap', '2026-12-03', '10:00', 'W901', 'PROCEED'];
            $orders[] = ['Shop I', 'Secret Item', '2026-12-08', '10:00', 'W902', 'PROCEED'];
        }
        foreach ($orders as $i => [$page, $item, $day, $at, $wb, $status]) {
            $ts = $at . ' ' . Carbon::parse($day)->format('d-m-Y');
            $this->macro($page, ['ITEM_NAME' => $item, 'TIMESTAMP' => $ts, 'ts_date' => $day, 'waybill' => $wb, 'STATUS' => $status,
                'FULL NAME' => "Buyer {$i} " . ($page === 'Shop I' ? 'Incepxion' : 'Likha'), 'PHONE NUMBER' => '0917' . sprintf('%07d', $i),
                'ADDRESS' => "{$i} Rizal St", 'PROVINCE' => 'Laguna', 'CITY' => 'Calamba', 'BARANGAY' => 'Real', 'COD' => (string) (300 + $i * 10),
                'fb_name' => "fb{$i}"]);
        }

        // J&T rows: shipped waybills (so their orders are not held) and the RTS table's groups.
        $jnt = [
            ['Sender L', 'W100', 'Soap', '350', 'Delivered', null, '2026-11-04 10:00:00'],
            ['Sender L', 'W101', '2 x Soap', '600', 'Returned', null, '2026-11-04 11:00:00'],
            ['Sender L', 'W103', 'Lotion', '420', 'In Transit', null, '2026-11-29 09:00:00'],
            ['Sender L', 'W104', '1 x Lamp', '499', 'Problematic', null, '2026-12-01 15:00:00'],
            ['Sender L', 'W106', 'Soap', '350', 'Delivered', null, '2026-12-07 18:00:00'],
            ['Sender L', 'X1', 'Soap', '350', 'Delivered', null, '2026-12-02 10:00:00'],
            ['Sender L', 'X2', 'Soap', '350', 'For Return', 'Refused', '2026-12-03 10:00:00'],
            ['Sender L', 'X3', 'Soap', '350', 'Detained', null, '2026-12-04 10:00:00'],
            ['Sender L', 'X4', 'Lotion', '420', 'RTS', null, '2026-12-05 10:00:00'],
            ['Sender L2', 'W201', 'Fan', '899', 'Delivered', null, '2026-12-03 16:00:00'],
            ['Sender L2', 'X5', 'Fan', '899', 'In Transit', 'Rider issue', '2026-12-06 10:00:00'],
            ['Sender L2', 'X6', 'Fan', '899', 'Delivered', null, '2026-12-08 10:00:00'],
            ['Sender L2', 'X7', 'Lotion', '420', 'Delivered', null, '2026-10-20 10:00:00'],
        ];
        if ($two) {
            $jnt[] = ['Sender I', 'W901', 'Soap', '350', 'Returned', null, '2026-12-03 18:00:00'];
            $jnt[] = ['Sender I', 'X9', 'Secret Item', '999', 'Delivered', null, '2026-12-04 10:00:00'];
        }
        foreach ($jnt as [$sender, $wb, $item, $cod, $status, $reason, $at]) {
            $this->jnt($sender, ['waybill_number' => $wb, 'item_name' => $item, 'cod' => $cod, 'status' => $status, 'rts_reason' => $reason,
                'submission_time' => $at]);
        }

        // Supply: fees, COGS, RTS% per page and item, the materialised primary items, ad spend, one item setting.
        $cos = $two ? ['likha', 'incepxion'] : ['likha'];
        foreach ($cos as $co) {
            foreach (['cod_fee_rate' => 0.02, 'cod_fee_vat_rate' => 0.12, 'shipping_fee_per_order' => 36] as $key => $value) {
                $this->putRow('fee_settings', ['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2026-01-01',
                    'host_scope' => $co, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        foreach ([['Soap', 80], ['2 x Soap', 160], ['Lotion', 120], ['Fan', 300], ['1 x Lamp', 150]] as [$item, $cost]) {
            $this->putRow('cogs', ['date' => '2026-10-01', 'item_name' => $item, 'unit_cost' => $cost, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ([['Shop L', 'Soap', 22], ['Shop L', '2 x Soap', 18], ['Shop L', 'Lotion', 30], ['Shop L2', 'Fan', 12], ['Shop L2', 'Lotion', 25]] as [$page, $item, $rts]) {
            $this->putRow('page_item_settings', ['page_name' => $page, 'item_name' => $item, 'price' => 0, 'rts_pct' => $rts,
                'effective_date' => '2026-10-01', 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ([['2026-12-07', 'Shop L', 'Soap', 1, 350], ['2026-12-08', 'Shop L', 'Lotion', 1, 420], ['2026-12-08', 'Shop L2', 'Fan', 1, 899],
                  ['2026-12-03', 'Shop L2', 'Fan', 1, 899], ['2026-12-09', 'Shop L2', 'Lotion', 1, 420]] as [$d, $page, $item, $n, $cod]) {
            $this->putRow('daily_page_primary_item', ['ts_date' => $d, 'page_label' => $page, 'page_key' => mb_strtolower($page), 'primary_item' => $item,
                'primary_item_key' => mb_strtolower(preg_replace('/[\s\-_]+/u', '', $item)), 'primary_orders' => $n, 'total_orders_all' => $n,
                'primary_mode_cod' => $cod, 'computed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ([['2026-12-07', 'Shop L', '₱120.50'], ['2026-12-08', 'Shop L2', '300'], ['2026-12-08', 'Shop L', '80']] as $i => [$d, $page, $spend]) {
            $this->putRow('ads_manager_reports', ['day' => $d, 'page_name' => $page, 'campaign_name' => 'C' . $i, 'ad_id' => 'ad-' . $i,
                'amount_spent_php' => $spend, 'host_scope' => null, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->putRow('supply_item_settings', ['item_name' => 'Fan', 'lead_time_days' => 10, 'safety_days' => 2, 'is_running' => 1,
            'notes' => 'restock', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** View data as plain JSON-able arrays (collections, models and objects flattened). */
    protected static function plain(mixed $v): mixed
    {
        if ($v instanceof \Illuminate\Pagination\LengthAwarePaginator) {
            return ['total' => $v->total(), 'current_page' => $v->currentPage(), 'last_page' => $v->lastPage(), 'per_page' => $v->perPage(),
                'items' => self::plain($v->items())];
        }
        if ($v instanceof \Illuminate\Database\Eloquent\Model) return self::plain(array_diff_key($v->attributesToArray(), ["created_at" => 1, "updated_at" => 1]));
        if ($v instanceof \Illuminate\Support\Collection) return self::plain($v->all());
        if (is_object($v)) return self::plain((array) $v);
        if (is_array($v)) return array_map(fn ($x) => self::plain($x), $v);

        return $v;
    }
}
