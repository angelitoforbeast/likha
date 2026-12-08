<?php

namespace Tests\Feature\SupplyFinance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** SA4: delete hides an order or a payment (who, when), it stops counting, Restore brings it back; no file is removed. */
class SoftDeleteTest extends SupplyFinanceTestCase
{
    public function test_deleting_an_order_hides_it_keeps_items_and_files_and_stops_counting(): void
    {
        $user = $this->granted('full');
        $sid = $this->supplier(['opening_balance' => 1000]);
        $keep = $this->order($sid, 'delivered', [['Test Item One', 10, 50, null]]);     // 500
        $gone = $this->order($sid, 'counted', [['Test Item Two', 4, 25, 4]]);           // 100
        $fid = $this->orderFile($gone, 'supply_reports/kept.png');

        $this->actingAs($user)->delete("/finance/supply/orders/$gone")->assertRedirect("/finance/supply/$sid");

        $row = DB::table('supply_orders')->find($gone);
        $this->assertNotNull($row->deleted_at);
        $this->assertSame((int) $user->id, (int) $row->deleted_by);
        $this->assertSame(1, DB::table('supply_order_items')->where('supply_order_id', $gone)->count());
        $this->assertNotNull(DB::table('supply_payment_receipts')->find($fid));
        Storage::disk('public')->assertExists('supply_reports/kept.png');

        $page = $this->actingAs($user)->get("/finance/supply/$sid")->assertOk();
        // Balance = 1000 + 500 − 0; the deleted 100 is gone from it and from stock-in.
        $this->assertSame(1500.0, $page->viewData('bal')['balance']);
        $this->assertSame(500.0, $page->viewData('bal')['ordered']);
        $this->assertCount(0, $page->viewData('stockIn'));
        $this->assertSame([$keep], $page->viewData('orders')->pluck('id')->all());

        $index = $this->actingAs($user)->get('/finance/supply')->assertOk();
        $this->assertSame(1500.0, $index->viewData('totalPayable'));
    }

    public function test_deleting_a_payment_hides_it_and_keeps_its_receipt_files(): void
    {
        $user = $this->granted('full');
        $sid = $this->supplier(['opening_balance' => 1000]);
        $pid = $this->payment($sid, 400, now('Asia/Manila')->toDateString());
        $rid = $this->receipt($pid, 'supply_receipts/kept.png');

        $this->actingAs($user)->delete("/finance/supply/payments/$pid")->assertRedirect();

        $this->assertNotNull(DB::table('supply_payments')->find($pid)->deleted_at);
        $this->assertNotNull(DB::table('supply_payment_receipts')->find($rid));
        Storage::disk('public')->assertExists('supply_receipts/kept.png');

        $index = $this->actingAs($user)->get('/finance/supply')->assertOk();
        $this->assertSame(1000.0, $index->viewData('totalPayable'));
        $this->assertSame(0.0, $index->viewData('paidThisMonth'));
    }

    public function test_restore_brings_an_order_and_a_payment_back(): void
    {
        $user = $this->granted('full');
        $sid = $this->supplier(['opening_balance' => 0]);
        $oid = $this->order($sid, 'delivered', [['Test Item One', 2, 100, null]]);
        $pid = $this->payment($sid, 50);
        $this->actingAs($user)->delete("/finance/supply/orders/$oid");
        $this->actingAs($user)->delete("/finance/supply/payments/$pid");

        $this->actingAs($user)->post("/finance/supply/orders/$oid/restore")->assertRedirect();
        $this->actingAs($user)->post("/finance/supply/payments/$pid/restore")->assertRedirect();

        $this->assertNull(DB::table('supply_orders')->find($oid)->deleted_at);
        $this->assertNull(DB::table('supply_orders')->find($oid)->deleted_by);
        $this->assertNull(DB::table('supply_payments')->find($pid)->deleted_at);
        $this->assertSame(150.0, $this->actingAs($user)->get("/finance/supply/$sid")->viewData('bal')['balance']);
        $this->assertSame(['order_deleted', 'payment_deleted', 'order_restored', 'payment_restored'],
            $this->logRows()->pluck('action')->all());
    }

    public function test_restoring_a_live_row_is_not_found(): void
    {
        $user = $this->granted('full');
        $sid = $this->supplier();
        $oid = $this->order($sid);

        $this->actingAs($user)->post("/finance/supply/orders/$oid/restore")->assertNotFound();
        $this->assertSame(0, DB::table('supply_finance_logs')->count());
    }

    public function test_deleted_rows_cannot_be_edited_until_restored(): void
    {
        $user = $this->granted('full');
        $sid = $this->supplier();
        $oid = $this->order($sid, 'delivered', [['Test Item One', 2, 100, null]], ['deleted_at' => now()]);

        $this->actingAs($user)->post("/finance/supply/orders/$oid/deliver")->assertNotFound();
        $this->actingAs($user)->delete("/finance/supply/orders/$oid")->assertNotFound();
    }

    public function test_show_deleted_lists_them_greyed_for_full_only(): void
    {
        $sid = $this->supplier();
        $this->order($sid, 'delivered', [['Test Item Gone', 2, 100, null]], ['deleted_at' => now(), 'order_no' => 'PO-DELETED-1']);
        $pid = $this->payment($sid, 33);
        DB::table('supply_payments')->where('id', $pid)->update(['deleted_at' => now(), 'reference_no' => 'REF-DELETED-1']);

        $full = $this->granted('full');
        $this->actingAs($full)->get("/finance/supply/$sid")->assertOk()->assertDontSee('PO-DELETED-1')->assertSee('Show deleted');
        $this->actingAs($full)->get("/finance/supply/$sid?deleted=1")->assertOk()
            ->assertSee('PO-DELETED-1')->assertSee('REF-DELETED-1')->assertSee('Restore');

        $encode = $this->granted('encode');
        $this->actingAs($encode)->get("/finance/supply/$sid?deleted=1")->assertOk()
            ->assertDontSee('PO-DELETED-1')->assertDontSee('Show deleted');
    }

    public function test_unlinking_a_file_keeps_it_on_disk(): void
    {
        $user = $this->granted('full');
        $sid = $this->supplier();
        $oid = $this->order($sid);
        $fid = $this->orderFile($oid, 'supply_reports/stays.png');
        $pid = $this->payment($sid);
        $rid = $this->receipt($pid, 'supply_receipts/stays-too.png');

        $this->actingAs($user)->delete("/finance/supply/files/$fid")->assertRedirect();
        $this->actingAs($user)->put("/finance/supply/payments/$pid", ['amount' => 200, 'paid_date' => '2026-11-05', 'remove_receipt_ids' => [$rid]])
            ->assertRedirect();

        $this->assertNull(DB::table('supply_payment_receipts')->find($fid));
        $this->assertNull(DB::table('supply_payment_receipts')->find($rid));
        Storage::disk('public')->assertExists('supply_reports/stays.png');
        Storage::disk('public')->assertExists('supply_receipts/stays-too.png');
        $this->assertSame(2, $this->logRows(['action' => 'file_removed'])->count());
    }
}
