<?php

namespace Tests\Feature\SupplyFinance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/** SA3: every write leaves log rows (who, role, action, record, field old → new); the log is read-only. */
class ChangeLogTest extends SupplyFinanceTestCase
{
    public function test_supplier_add_and_edit_are_logged_field_by_field(): void
    {
        $ceo = $this->ceo();
        $this->actingAs($ceo)->post('/finance/supply/suppliers', ['name' => 'Sample Supplier B', 'terms' => 'COD', 'opening_balance' => 300]);
        $sid = (int) DB::table('suppliers')->value('id');

        $created = $this->logRows(['action' => 'supplier_created']);
        $this->assertSame($sid, (int) $created[0]->supplier_id);
        $this->assertSame('supplier', $created[0]->entity);
        $this->assertSame((int) $ceo->id, (int) $created[0]->user_id);
        $this->assertContains('name', $created->pluck('field')->all());
        $this->assertSame('300.00', $created->firstWhere('field', 'opening_balance')->new_value);

        $this->actingAs($ceo)->put("/finance/supply/suppliers/$sid", ['name' => 'Sample Supplier B2', 'terms' => 'COD', 'opening_balance' => 300]);
        $edit = $this->logRows(['action' => 'supplier_updated']);
        $this->assertCount(1, $edit, 'only the changed field is logged');
        $this->assertSame(['name', 'Sample Supplier B', 'Sample Supplier B2'], [$edit[0]->field, $edit[0]->old_value, $edit[0]->new_value]);
    }

    public function test_order_add_edit_deliver_count_are_logged(): void
    {
        $user = $this->granted('encode');
        $sid = $this->supplier();

        $this->actingAs($user)->post('/finance/supply/orders', [
            'supplier_id' => $sid, 'order_date' => '2026-11-10',
            'items' => [['item_name' => 'Test Item Three', 'ordered_qty' => 3, 'unit_cost' => 20]],
        ])->assertRedirect();
        $oid = (int) DB::table('supply_orders')->value('id');
        $item = DB::table('supply_order_items')->where('supply_order_id', $oid)->first();
        $created = $this->logRows(['action' => 'order_created']);
        $this->assertNotEmpty($created);
        $this->assertSame('Data Encoder', $created[0]->role);
        $this->assertSame(['order', $oid, $sid], [$created[0]->entity, (int) $created[0]->entity_id, (int) $created[0]->supplier_id]);
        $this->assertSame('60.00', $created->firstWhere('field', 'total_cost')->new_value);

        $this->actingAs($user)->put("/finance/supply/orders/$oid", [
            'order_date' => '2026-11-10',
            'items' => [
                ['id' => $item->id, 'item_name' => 'Test Item Three', 'ordered_qty' => 5, 'unit_cost' => 20],
                ['item_name' => 'Test Item Four', 'ordered_qty' => 1, 'unit_cost' => 7],
            ],
        ])->assertRedirect();
        $upd = $this->logRows(['action' => 'order_updated'])->keyBy('field');
        $this->assertSame(['60.00', '107.00'], [$upd['total_cost']->old_value, $upd['total_cost']->new_value]);
        $this->assertSame(['3', '5'], [$upd['item:Test Item Three:ordered_qty']->old_value, $upd['item:Test Item Three:ordered_qty']->new_value]);
        $this->assertNull($upd['item:Test Item Four']->old_value);
        $this->assertSame('1 × 7.00', $upd['item:Test Item Four']->new_value);

        $this->actingAs($user)->post("/finance/supply/orders/$oid/deliver")->assertRedirect();
        $deliver = $this->logRows(['action' => 'order_delivered']);
        $this->assertSame(['status', 'ordered', 'delivered'], [$deliver[0]->field, $deliver[0]->old_value, $deliver[0]->new_value]);

        $this->actingAs($user)->post("/finance/supply/orders/$oid/count", [
            'received' => [$item->id => 4], 'reports' => [$this->image('report-one.png')],
        ])->assertRedirect();
        $count = $this->logRows(['action' => 'order_counted'])->keyBy('field');
        $this->assertSame([null, '4'], [$count['item:Test Item Three:received_qty']->old_value, $count['item:Test Item Three:received_qty']->new_value]);
        $this->assertSame('counted', $count['status']->new_value);
        $file = $this->logRows(['action' => 'file_added'])->first();
        $this->assertSame('report-one.png', $file->new_value);
        $this->assertSame('order', $file->entity);
        $this->assertSame($oid, (int) $file->entity_id);
    }

    public function test_payment_add_edit_delete_restore_and_file_unlink_are_logged(): void
    {
        $user = $this->granted('full');
        $sid = $this->supplier();

        $this->actingAs($user)->post('/finance/supply/payments', [
            'supplier_id' => $sid, 'amount' => 75, 'paid_date' => '2026-11-12', 'receipts' => [$this->image('receipt-a.png')],
        ])->assertRedirect();
        $pid = (int) DB::table('supply_payments')->value('id');
        $this->assertSame('75.00', $this->logRows(['action' => 'payment_created', 'field' => 'amount'])->first()->new_value);
        $this->assertSame('receipt-a.png', $this->logRows(['action' => 'file_added'])->first()->new_value);

        $this->actingAs($user)->put("/finance/supply/payments/$pid", ['amount' => 80, 'paid_date' => '2026-11-12']);
        $upd = $this->logRows(['action' => 'payment_updated']);
        $this->assertSame([['amount', '75.00', '80.00']], $upd->map(fn ($r) => [$r->field, $r->old_value, $r->new_value])->all());

        $rid = (int) DB::table('supply_payment_receipts')->value('id');
        $this->actingAs($user)->delete("/finance/supply/files/$rid")->assertRedirect();
        $unlink = $this->logRows(['action' => 'file_removed'])->first();
        $this->assertSame(['payment', $pid, 'receipt-a.png'], [$unlink->entity, (int) $unlink->entity_id, $unlink->old_value]);

        $this->actingAs($user)->delete("/finance/supply/payments/$pid");
        $this->actingAs($user)->post("/finance/supply/payments/$pid/restore");
        $this->assertSame(['payment_deleted', 'payment_restored'], $this->logRows(['entity' => 'payment'])
            ->whereIn('action', ['payment_deleted', 'payment_restored'])->pluck('action')->values()->all());
    }

    public function test_a_save_with_no_change_logs_nothing(): void
    {
        $user = $this->granted('full');
        $sid = $this->supplier(['name' => 'Sample Supplier A', 'contact' => null, 'terms' => null, 'opening_balance' => 1000]);

        $this->actingAs($user)->put("/finance/supply/suppliers/$sid", ['name' => 'Sample Supplier A', 'opening_balance' => 1000]);
        $this->assertSame(0, DB::table('supply_finance_logs')->count());
    }

    public function test_log_page_lists_newest_first_with_filters(): void
    {
        $ceo = $this->ceo();
        $staff = $this->granted('full');
        $a = $this->supplier(['name' => 'Sample Supplier A']);
        $b = $this->supplier(['name' => 'Sample Supplier B']);
        // The filter dropdowns list every supplier name, so the rows are told apart by their notes.
        $this->actingAs($staff)->put("/finance/supply/suppliers/$a", ['name' => 'Sample Supplier A', 'notes' => 'note-by-staff', 'opening_balance' => 1000]);
        $this->travel(1)->minutes();
        $this->actingAs($ceo)->put("/finance/supply/suppliers/$b", ['name' => 'Sample Supplier B', 'notes' => 'note-by-owner', 'opening_balance' => 1000]);

        $page = $this->actingAs($ceo)->get('/finance/supply/log')->assertOk();
        $page->assertSeeInOrder(['note-by-owner', 'note-by-staff']);

        $this->actingAs($ceo)->get('/finance/supply/log?user=' . $staff->id)->assertOk()
            ->assertSee('note-by-staff')->assertDontSee('note-by-owner');
        $this->actingAs($ceo)->get("/finance/supply/log?supplier=$b")->assertOk()
            ->assertSee('note-by-owner')->assertDontSee('note-by-staff');
        $this->actingAs($ceo)->get('/finance/supply/log?action=order_created')->assertOk()
            ->assertDontSee('note-by-staff');
        $this->actingAs($ceo)->get('/finance/supply/log?from=2000-01-01&to=2000-01-02')->assertOk()
            ->assertDontSee('note-by-staff');
        $today = now('Asia/Manila')->toDateString();
        $this->actingAs($ceo)->get("/finance/supply/log?from=$today&to=$today")->assertOk()
            ->assertSee('note-by-staff');
        // Junk filters are ignored, not an error.
        $this->actingAs($ceo)->get('/finance/supply/log?from=not-a-date&user=abc&action=<b>')->assertOk();
    }

    public function test_log_page_is_paginated(): void
    {
        $ceo = $this->ceo();
        $rows = [];
        for ($i = 1; $i <= 120; $i++) {
            $rows[] = ['user_id' => $ceo->id, 'role' => 'CEO', 'action' => 'supplier_updated', 'entity' => 'supplier',
                'entity_id' => 1, 'supplier_id' => 1, 'field' => 'notes', 'old_value' => "old $i", 'new_value' => "note-$i-end",
                'created_at' => now()->subMinutes(200 - $i)];
        }
        DB::table('supply_finance_logs')->insert($rows);

        $this->actingAs($ceo)->get('/finance/supply/log')->assertOk()->assertSee('note-120-end')->assertDontSee('note-1-end');
        $this->actingAs($ceo)->get('/finance/supply/log?page=3')->assertOk()->assertSee('note-1-end');
    }

    public function test_supplier_history_tab_lists_only_that_suppliers_rows(): void
    {
        $ceo = $this->ceo();
        $a = $this->supplier(['name' => 'Sample Supplier A']);
        $b = $this->supplier(['name' => 'Sample Supplier B']);
        $this->actingAs($ceo)->put("/finance/supply/suppliers/$a", ['name' => 'Sample Supplier A', 'notes' => 'note-for-a', 'opening_balance' => 1000]);
        $this->actingAs($ceo)->put("/finance/supply/suppliers/$b", ['name' => 'Sample Supplier B', 'notes' => 'note-for-b', 'opening_balance' => 1000]);

        $this->actingAs($ceo)->get("/finance/supply/$a")->assertOk()
            ->assertSee('data-tab="history"', false)->assertSee('note-for-a')->assertDontSee('note-for-b');
        $this->actingAs($this->granted('encode'))->get("/finance/supply/$a")->assertOk()
            ->assertDontSee('data-tab="history"', false)->assertDontSee('note-for-a');
    }

    public function test_no_route_changes_or_deletes_a_log_row(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (!str_contains($route->uri(), 'finance/supply')) continue;
            if (array_intersect($route->methods(), ['PUT', 'PATCH', 'DELETE'])) {
                $this->assertStringNotContainsString('log', $route->uri());
            }
        }
        $this->assertFalse(Route::has('finance.supply.log.destroy'));
    }

    public function test_log_values_and_file_names_are_escaped(): void
    {
        $ceo = $this->ceo();
        $sid = $this->supplier();
        $this->actingAs($ceo)->put("/finance/supply/suppliers/$sid", ['name' => '<script>alert(1)</script>', 'opening_balance' => 1000]);
        $pid = $this->payment($sid);
        $this->actingAs($ceo)->put("/finance/supply/payments/$pid", ['amount' => 200, 'paid_date' => '2026-11-05',
            'receipts' => [$this->image('<img src=x onerror=alert(2)>.png')]]);

        $html = $this->actingAs($ceo)->get('/finance/supply/log')->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<img src=x onerror', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }
}
