<?php

namespace Tests\Feature\SupplyFinance;

use Illuminate\Support\Facades\DB;

/**
 * Spec 365 R6: every label, empty state, flash and validation message of Supply Finance is English.
 */
class EnglishTextTest extends SupplyFinanceTestCase
{
    /** Filipino words the old pages used; none may be left in the pages or the controller. */
    private const FILIPINO = '/\b(utang|bayad|wala|pang|lahat|mula|hanggang|naidagdag|na-update|na-count|na-mark|na-save|tinanggal|naibalik|'
        . 'burahin|alisin|ilagay|aktwal|natanggap|kailangan|kahit|isa|mag-attach|magdagdag|resibo|pumili|buksan|nang|buo|pwedeng|puwedeng|hal\.|'
        . 'mo|ni|ng|sa|ang|para|lang|pa|na)\b/iu';

    public function test_the_pages_and_the_controller_have_no_filipino_left(): void
    {
        $files = array_merge(
            glob(resource_path('views/finance/supply/*.blade.php')),
            glob(resource_path('views/finance/supply/partials/*.blade.php')),
            [app_path('Http/Controllers/SupplyFinanceController.php')]
        );
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            foreach (file($file) as $n => $line) {
                $this->assertDoesNotMatchRegularExpression(self::FILIPINO, $line, basename($file) . ':' . ($n + 1));
            }
        }
    }

    public function test_the_count_without_a_report_says_why_in_english(): void
    {
        $sid = $this->supplier();
        $oid = $this->order($sid, 'delivered');
        $item = DB::table('supply_order_items')->where('supply_order_id', $oid)->first();

        $this->actingAs($this->granted('encode'))->post("/finance/supply/orders/$oid/count", ['received' => [$item->id => 9]])
            ->assertSessionHasErrors(['reports' => 'Attach at least one delivery report file before counting.']);
    }

    public function test_flash_messages_are_english(): void
    {
        $ceo = $this->ceo();
        $sid = $this->supplier();
        $oid = $this->order($sid, 'ordered');
        $item = DB::table('supply_order_items')->where('supply_order_id', $oid)->first();
        $this->actingAs($ceo);

        $this->post('/finance/supply/suppliers', ['name' => 'Sample Supplier B'])->assertSessionHas('success', 'Supplier "Sample Supplier B" added.');
        $this->put("/finance/supply/suppliers/$sid", ['name' => 'Sample Supplier A2'])->assertSessionHas('success', 'Supplier updated.');
        $this->post('/finance/supply/orders', ['supplier_id' => $sid, 'order_date' => '2026-11-10',
            'items' => [['item_name' => 'Test Item Three', 'ordered_qty' => 2, 'unit_cost' => 10]]])->assertSessionHas('success', 'Order added (₱20.00).');
        $this->put("/finance/supply/orders/$oid", ['order_date' => '2026-11-02',
            'items' => [['id' => $item->id, 'item_name' => 'Test Item One', 'ordered_qty' => 10, 'unit_cost' => 50]]])->assertSessionHas('success', 'Order updated.');
        $this->post("/finance/supply/orders/$oid/deliver")->assertSessionHas('success', 'Marked as delivered on ' . \Illuminate\Support\Carbon::now('Asia/Manila')->format('M j, Y') . '.');
        $this->post("/finance/supply/orders/$oid/count", ['received' => [$item->id => 10], 'reports' => [$this->image()]])
            ->assertSessionHas('success', 'Count saved (stock-in), checked against the order.');
        $this->post("/finance/supply/orders/$oid/files", ['reports' => [$this->image()]])->assertSessionHas('success', 'Delivery report added.');
        $this->delete("/finance/supply/orders/$oid")->assertSessionHas('success', 'Order deleted. You can restore it with Show deleted.');
        $this->post("/finance/supply/orders/$oid/restore")->assertSessionHas('success', 'Order restored.');
        $this->post('/finance/supply/payments', ['supplier_id' => $sid, 'amount' => 75, 'paid_date' => '2026-11-12'])
            ->assertSessionHas('success', 'Payment of ₱75.00 recorded.');
        $pid = (int) DB::table('supply_payments')->value('id');
        $this->put("/finance/supply/payments/$pid", ['amount' => 80, 'paid_date' => '2026-11-12'])->assertSessionHas('success', 'Payment updated.');
        $this->delete("/finance/supply/payments/$pid")->assertSessionHas('success', 'Payment deleted. You can restore it with Show deleted.');
        $this->post("/finance/supply/payments/$pid/restore")->assertSessionHas('success', 'Payment restored.');
        $fid = (int) DB::table('supply_payment_receipts')->value('id');
        $this->delete("/finance/supply/files/$fid")->assertSessionHas('success', 'File removed from the record (the file itself is kept).');

        $staff = $this->person('Data Encoder', 'Test Staff');
        $this->post('/finance/supply/access', ['user_id' => $staff->id, 'level' => 'encode'])->assertSessionHas('success', 'Access for Test Staff: Encode.');
        $this->post('/finance/supply/access', ['user_id' => $ceo->id, 'level' => 'view'])->assertSessionHasErrors(['user_id' => 'The CEO always has Full access.']);
        $this->delete('/finance/supply/access/' . $staff->id)->assertSessionHas('success', 'Access removed.');
    }

    public function test_empty_states_are_english(): void
    {
        $ceo = $this->ceo();
        $this->actingAs($ceo)->get('/finance/supply')->assertOk()->assertSee('No orders or payments yet.');
        $this->actingAs($ceo)->get('/finance/supply?type=payments')->assertOk()->assertSee('No transactions match these filters.');
        $this->actingAs($ceo)->get('/finance/supply/log')->assertOk()->assertSee('No changes recorded yet.');
        $sid = $this->supplier();
        $this->actingAs($ceo)->get("/finance/supply/$sid")->assertOk()->assertSee('Nothing counted from this supplier yet.');
    }
}
