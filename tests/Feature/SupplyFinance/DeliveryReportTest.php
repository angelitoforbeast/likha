<?php

namespace Tests\Feature\SupplyFinance;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** SA5: Count / Receive needs at least one delivery report file; files live on the order in supply_payment_receipts. */
class DeliveryReportTest extends SupplyFinanceTestCase
{
    public function test_count_without_a_file_is_refused_and_changes_nothing(): void
    {
        $user = $this->granted('encode');
        $sid = $this->supplier();
        $oid = $this->order($sid, 'delivered');
        $item = DB::table('supply_order_items')->where('supply_order_id', $oid)->first();

        $this->actingAs($user)->post("/finance/supply/orders/$oid/count", ['received' => [$item->id => 8]])
            ->assertSessionHasErrors('reports');

        $this->assertSame('delivered', DB::table('supply_orders')->find($oid)->status);
        $this->assertNull(DB::table('supply_order_items')->find($item->id)->received_qty);
        $this->assertSame(0, DB::table('supply_finance_logs')->count());
    }

    public function test_count_with_files_stores_them_on_the_order(): void
    {
        $user = $this->granted('encode');
        $sid = $this->supplier();
        $oid = $this->order($sid, 'delivered');
        $item = DB::table('supply_order_items')->where('supply_order_id', $oid)->first();

        $this->actingAs($user)->post("/finance/supply/orders/$oid/count", [
            'received' => [$item->id => 8],
            'reports' => [$this->image('a.png'), UploadedFile::fake()->create('b.pdf', 100, 'application/pdf')],
        ])->assertRedirect();

        $files = DB::table('supply_payment_receipts')->where('supply_order_id', $oid)->get();
        $this->assertCount(2, $files);
        $this->assertTrue($files->every(fn ($f) => $f->supply_payment_id === null && (int) $f->uploaded_by === (int) $user->id));
        $this->assertSame('counted', DB::table('supply_orders')->find($oid)->status);
        $this->assertSame(8, (int) DB::table('supply_order_items')->find($item->id)->received_qty);
    }

    public function test_a_recount_of_an_order_that_has_a_file_needs_no_new_file(): void
    {
        $user = $this->granted('encode');
        $sid = $this->supplier();
        $oid = $this->order($sid, 'counted', [['Test Item One', 10, 50, 10]]);
        $this->orderFile($oid);
        $item = DB::table('supply_order_items')->where('supply_order_id', $oid)->first();

        $this->actingAs($user)->post("/finance/supply/orders/$oid/count", ['received' => [$item->id => 9]])->assertSessionHasNoErrors();
        $this->assertSame(9, (int) DB::table('supply_order_items')->find($item->id)->received_qty);
    }

    public function test_file_type_and_size_rules(): void
    {
        $user = $this->granted('encode');
        $sid = $this->supplier();
        $oid = $this->order($sid, 'delivered');

        $this->actingAs($user)->post("/finance/supply/orders/$oid/files", ['reports' => [UploadedFile::fake()->create('x.exe', 10)]])
            ->assertSessionHasErrors('reports.0');
        $this->actingAs($user)->post("/finance/supply/orders/$oid/files", ['reports' => [UploadedFile::fake()->image('big.png')->size(9000)]])
            ->assertSessionHasErrors('reports.0');
        $this->actingAs($user)->post("/finance/supply/orders/$oid/files", ['reports' => []])
            ->assertSessionHasErrors('reports');
        $this->assertSame(0, DB::table('supply_payment_receipts')->count());

        $this->actingAs($user)->post("/finance/supply/orders/$oid/files", ['reports' => [
            $this->image('one.jpg'), $this->image('two.webp'), $this->image('three.png'),
        ]])->assertSessionHasNoErrors();
        $this->assertSame(3, DB::table('supply_payment_receipts')->where('supply_order_id', $oid)->count());
    }

    public function test_files_cannot_be_added_to_a_deleted_order(): void
    {
        $user = $this->granted('encode');
        $sid = $this->supplier();
        $oid = $this->order($sid, 'delivered', [['Test Item One', 1, 1, null]], ['deleted_at' => now()]);

        $this->actingAs($user)->post("/finance/supply/orders/$oid/files", ['reports' => [$this->image()]])->assertNotFound();
    }

    public function test_the_order_shows_report_thumbnails_and_variance(): void
    {
        $sid = $this->supplier();
        $oid = $this->order($sid, 'counted', [['Test Item One', 10, 50, 7], ['Test Item Two', 5, 10, 5]]);
        $this->orderFile($oid, 'supply_reports/thumb-check.png');

        $page = $this->actingAs($this->granted('view'))->get("/finance/supply/$sid")->assertOk();
        $page->assertSee('supply_reports/thumb-check.png', false);
        $page->assertSee('−3');

        $index = $this->actingAs($this->ceo())->get('/finance/supply')->assertOk();
        $index->assertSee('data-report="1"', false);
        $index->assertSee('−3');
    }

    public function test_received_vs_ordered_compares_counted_lines_only(): void
    {
        $sid = $this->supplier();
        // A discount line is left blank in the count; it is not "missing" stock.
        $this->order($sid, 'counted', [['Test Item One', 40, 80, 40], ['Discount', 1, -200, null]]);

        $this->actingAs($this->ceo())->get('/finance/supply')->assertOk()->assertSee('40 / 40')->assertDontSee('40 / 41');
        $this->actingAs($this->ceo())->get("/finance/supply/$sid")->assertOk()->assertSee('40 / 40')->assertDontSee('40 / 41');
    }

    public function test_view_level_sees_no_upload_or_unlink_controls(): void
    {
        $sid = $this->supplier();
        $oid = $this->order($sid, 'delivered');
        $this->orderFile($oid);

        $this->actingAs($this->granted('view'))->get("/finance/supply/$sid")->assertOk()
            ->assertDontSee("/finance/supply/orders/$oid/files", false)
            ->assertDontSee('/finance/supply/files/', false)
            ->assertDontSee("/finance/supply/orders/$oid/count", false);
        $this->actingAs($this->granted('encode'))->get("/finance/supply/$sid")->assertOk()
            ->assertSee("/finance/supply/orders/$oid/files", false)
            ->assertDontSee('/finance/supply/files/', false);
        $this->actingAs($this->granted('full'))->get("/finance/supply/$sid")->assertOk()
            ->assertSee('/finance/supply/files/', false);
    }
}
