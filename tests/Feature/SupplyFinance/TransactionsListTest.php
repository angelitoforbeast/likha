<?php

namespace Tests\Feature\SupplyFinance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Spec 365 R2: Transactions — orders and payments in one list, newest first; filters in the URL; row actions per
 * level; the summary strip on today's formulas; row details; Show deleted. All data made up.
 */
class TransactionsListTest extends SupplyFinanceTestCase
{
    /** [kind:id, ...] of the list as the page shows it. */
    private function keys($res): array
    {
        return $res->viewData('tx')->getCollection()->map(fn ($r) => $r->kind . ':' . $r->model->id)->all();
    }

    public function test_orders_and_payments_are_one_list_newest_first(): void
    {
        $a = $this->supplier(['name' => 'Sample Supplier A']);
        $b = $this->supplier(['name' => 'Sample Supplier B']);
        $o1 = $this->order($a, 'delivered', [['Test Item One', 1, 10, null]], ['order_date' => '2026-11-01', 'order_no' => 'PO-OLDEST']);
        $p1 = $this->payment($b, 50, '2026-11-03');
        $o2 = $this->order($b, 'ordered', [['Test Item Two', 1, 10, null]], ['order_date' => '2026-11-04', 'order_no' => 'PO-MIDDLE']);
        $p2 = $this->payment($a, 70, '2026-11-06');
        DB::table('supply_payments')->where('id', $p2)->update(['reference_no' => 'REF-NEWEST']);

        $res = $this->actingAs($this->granted('view'))->get('/finance/supply')->assertOk();

        $this->assertSame(["payment:$p2", "order:$o2", "payment:$p1", "order:$o1"], $this->keys($res));
        $res->assertSeeInOrder(['REF-NEWEST', 'PO-MIDDLE', 'PO-OLDEST']);
        $res->assertSee('Sample Supplier A')->assertSee('Sample Supplier B');
    }

    public function test_amounts_carry_their_sign(): void
    {
        $sid = $this->supplier();
        $this->order($sid, 'ordered', [['Test Item One', 1, 111, null]]);
        $this->order($sid, 'counted', [['Test Item Two', 1, 222, 1]]);
        $this->payment($sid, 333);

        $html = $this->actingAs($this->ceo())->get('/finance/supply')->assertOk()->getContent();

        // Spec 423: a line's total carries no "+" (the rows are order lines); a payment still shows −₱.
        $this->assertStringContainsString('₱222.00', $html);
        $this->assertStringNotContainsString('+₱222.00', $html);
        $this->assertStringContainsString('−₱333.00', $html);
        $this->assertStringContainsString('₱111.00', $html);
        $this->assertStringNotContainsString('+₱111.00', $html);
        $this->assertStringNotContainsString('−₱111.00', $html);
    }

    public function test_chips_supplier_and_dates_filter_the_list(): void
    {
        $a = $this->supplier(['name' => 'Sample Supplier A']);
        $b = $this->supplier(['name' => 'Sample Supplier B']);
        $ordered = $this->order($a, 'ordered', [['Test Item One', 1, 10, null]], ['order_date' => '2026-10-01']);
        $delivered = $this->order($a, 'delivered', [['Test Item One', 1, 10, null]], ['order_date' => '2026-11-10']);
        $counted = $this->order($b, 'counted', [['Test Item One', 1, 10, 1]], ['order_date' => '2026-11-20']);
        $pa = $this->payment($a, 5, '2026-11-10');
        $pb = $this->payment($b, 6, '2026-12-01');
        $ceo = $this->ceo();

        $this->assertEqualsCanonicalizing(["order:$ordered", "order:$delivered", "order:$counted"],
            $this->keys($this->actingAs($ceo)->get('/finance/supply?type=orders')));
        $this->assertEqualsCanonicalizing(["payment:$pa", "payment:$pb"],
            $this->keys($this->actingAs($ceo)->get('/finance/supply?type=payments')));
        $this->assertSame(["order:$delivered"], $this->keys($this->actingAs($ceo)->get('/finance/supply?type=uncounted')));
        $this->assertEqualsCanonicalizing(["order:$ordered", "order:$delivered", "payment:$pa"],
            $this->keys($this->actingAs($ceo)->get("/finance/supply?supplier=$a")));
        // Both ends of the date range are whole days.
        $this->assertEqualsCanonicalizing(["order:$delivered", "payment:$pa", "order:$counted"],
            $this->keys($this->actingAs($ceo)->get('/finance/supply?from=2026-11-10&to=2026-11-20')));
        $this->assertSame(["payment:$pa"],
            $this->keys($this->actingAs($ceo)->get("/finance/supply?type=payments&supplier=$a&from=2026-11-10&to=2026-11-10")));
        // Junk is ignored, not an error.
        $this->assertCount(5, $this->keys($this->actingAs($ceo)->get('/finance/supply?type=<b>&supplier=x&from=2026-13-45&to=nope&page=abc')->assertOk()));
    }

    public function test_dates_stored_with_a_time_fall_inside_the_to_day(): void
    {
        $sid = $this->supplier();
        $oid = $this->order($sid, 'delivered', [['Test Item One', 1, 10, null]], ['order_date' => '2026-11-10 00:00:00']);

        $this->assertSame(["order:$oid"], $this->keys($this->actingAs($this->ceo())->get('/finance/supply?from=2026-11-10&to=2026-11-10')));
    }

    public function test_filters_stay_in_the_url_and_the_list_pages_by_50(): void
    {
        $sid = $this->supplier();
        $other = $this->supplier(['name' => 'Sample Supplier B']);
        for ($i = 0; $i < 30; $i++) {
            $this->order($sid, 'delivered', [['Test Item One', 1, 1, null]], ['order_date' => Carbon::parse('2026-01-01')->addDays($i)->toDateString()]);
            $this->payment($sid, 1, Carbon::parse('2026-01-01')->addDays($i)->toDateString());
        }
        $this->payment($other, 1, '2026-01-05');
        $ceo = $this->ceo();

        $p1 = $this->actingAs($ceo)->get("/finance/supply?supplier=$sid&from=2026-01-01")->assertOk();
        $this->assertCount(50, $this->keys($p1));
        $this->assertSame(60, $p1->viewData('tx')->total());
        $html = $p1->getContent();
        $this->assertStringContainsString('page=2', $html);
        $this->assertMatchesRegularExpression('#href="[^"]*supplier=' . $sid . '[^"]*page=2|href="[^"]*page=2[^"]*supplier=' . $sid . '#', html_entity_decode($html));
        // The chips keep the other filters.
        $this->assertMatchesRegularExpression('#href="[^"]*type=payments[^"]*"[^>]*data-chip="payments"#', html_entity_decode($html));
        $this->assertStringContainsString("supplier=$sid", html_entity_decode(preg_replace('#.*(<a[^>]*data-chip="payments").*#s', '$1', $html)));

        $p2 = $this->actingAs($ceo)->get("/finance/supply?supplier=$sid&from=2026-01-01&page=2")->assertOk();
        $this->assertCount(10, $this->keys($p2));
        $this->assertEmpty(array_intersect($this->keys($p1), $this->keys($p2)));
    }

    public function test_row_actions_follow_the_level(): void
    {
        $sid = $this->supplier();
        $delivered = $this->order($sid, 'delivered');
        $ordered = $this->order($sid, 'ordered', [['Test Item Two', 2, 5, null]]);
        $counted = $this->order($sid, 'counted', [['Test Item Three', 2, 5, 2]]);
        $this->payment($sid);

        foreach (['encode', 'full', 'ceo'] as $level) {
            $html = $this->actingAs($level === 'ceo' ? $this->ceo() : $this->granted($level))->get('/finance/supply')->assertOk()->getContent();
            // Count on the delivered order, Mark delivered on the ordered one, nothing on the counted one or the payment.
            $this->assertSame(1, substr_count($html, 'data-action="count"'), $level);
            $this->assertSame(1, substr_count($html, 'data-action="deliver"'), $level);
            $this->assertStringContainsString("/finance/supply/orders/$ordered/deliver", $html);
            $this->assertStringContainsString("/finance/supply/orders/$delivered/count", $html);
            $this->assertStringContainsString("/finance/supply/orders/$delivered/files", $html);
            $this->assertStringContainsString("/finance/supply/orders/$counted/count", $html, 'a counted order can be re-counted from its detail');
        }

        $view = $this->actingAs($this->granted('view'))->get('/finance/supply')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-action=', $view);
        $this->assertDoesNotMatchRegularExpression('#/finance/supply/orders/\d+/(deliver|count|files)#', $view);
        $this->assertStringNotContainsString('data-new-menu', $view);
        $this->assertDoesNotMatchRegularExpression('#<form method="POST" action="[^"]*/finance/supply#', $view);
    }

    public function test_edit_delete_and_unlink_are_full_only_in_the_details(): void
    {
        $sid = $this->supplier();
        $oid = $this->order($sid, 'delivered');
        $this->orderFile($oid);
        $pid = $this->payment($sid);

        $encode = $this->actingAs($this->granted('encode'))->get('/finance/supply')->assertOk()->getContent();
        $this->assertStringContainsString("/finance/supply/orders/$oid\"", $encode, 'Encode edits an order');
        $this->assertStringNotContainsString('name="_method" value="DELETE"', $encode);
        $this->assertStringNotContainsString("/finance/supply/payments/$pid", $encode);
        $this->assertStringNotContainsString('/finance/supply/files/', $encode);

        $full = $this->actingAs($this->granted('full'))->get('/finance/supply')->assertOk()->getContent();
        $this->assertStringContainsString("/finance/supply/payments/$pid", $full);
        $this->assertStringContainsString('/finance/supply/files/', $full);
        $this->assertStringContainsString('name="_method" value="DELETE"', $full);
    }

    public function test_the_detail_shows_items_files_and_history(): void
    {
        $sid = $this->supplier();
        $user = $this->granted('encode');
        $this->actingAs($user)->post('/finance/supply/orders', [
            'supplier_id' => $sid, 'order_date' => '2026-11-10', 'order_no' => 'PO-DETAIL',
            'items' => [['item_name' => 'Test Item Detail', 'ordered_qty' => 4, 'unit_cost' => 25]],
        ]);
        $oid = (int) DB::table('supply_orders')->value('id');
        $this->actingAs($user)->post("/finance/supply/orders/$oid/deliver");
        // A file name is untrusted text.
        $this->actingAs($user)->post("/finance/supply/orders/$oid/files", ['reports' => [$this->image('<img src=x onerror=alert(1)>.png')]]);

        $full = $this->actingAs($this->granted('full'))->get('/finance/supply')->assertOk();
        $full->assertSee('Test Item Detail')->assertSee('₱100.00');
        $full->assertSee('supply_reports/', false);
        $full->assertSee('&lt;img src=x onerror=alert(1)&gt;.png', false)->assertDontSee('<img src=x onerror', false);
        $full->assertSee('data-record-history', false)->assertSee('Marked delivered')->assertSee('Order added');

        $this->actingAs($this->granted('view'))->get('/finance/supply')->assertOk()
            ->assertSee('Test Item Detail')->assertSee('supply_reports/', false)
            ->assertDontSee('data-record-history', false);
    }

    public function test_the_summary_strip_keeps_todays_formulas(): void
    {
        $month = Carbon::now('Asia/Manila')->startOfMonth();
        $a = $this->supplier(['name' => 'Sample Supplier A', 'opening_balance' => 1250.50]);
        $b = $this->supplier(['name' => 'Sample Supplier B', 'opening_balance' => 0]);
        $this->order($a, 'ordered', [['Test Item One', 10, 12.5, null]]);
        $this->order($a, 'delivered', [['Test Item One', 20, 12.5, null], ['Discount', 1, -50, null]]);   // 200
        $this->order($a, 'counted', [['Test Item Two', 8, 30, 7]]);                                     // 240
        $this->order($b, 'counted', [['Test Item Two', 5, 30, 5]]);                                     // 150
        $this->order($b, 'delivered', [['Test Item Three', 3, 99.99, null]]);                            // 299.97
        $this->payment($a, 100, $month->copy()->addDays(1)->toDateString());
        $this->payment($a, 60.25, $month->copy()->subDays(3)->toDateString());
        $this->payment($b, 400, $month->copy()->addDays(2)->toDateString());
        $this->order($a, 'delivered', [['Test Item Two', 100, 1000, null]], ['deleted_at' => now()]);
        $gone = $this->payment($b, 9999, $month->copy()->addDays(1)->toDateString());
        DB::table('supply_payments')->where('id', $gone)->update(['deleted_at' => now()]);

        $res = $this->actingAs($this->granted('view'))->get('/finance/supply')->assertOk();

        // Payable: A 1250.50 + 440 − 160.25 = 1530.25; B 449.97 − 400 = 49.97.
        $this->assertEqualsWithDelta(1580.22, $res->viewData('totalPayable'), 0.001);
        $this->assertSame(2, $res->viewData('notCountedCount'));
        $this->assertEqualsWithDelta(499.97, $res->viewData('notCountedAmount'), 0.001);
        $this->assertEqualsWithDelta(500, $res->viewData('paidThisMonth'), 0.001);
        $this->assertNull($res->viewData('payableHolder'));
        $res->assertSee('₱1,580.22')->assertSee('2 deliveries')->assertSee('₱500.00');
    }

    public function test_payable_now_names_the_only_supplier_holding_it(): void
    {
        $a = $this->supplier(['name' => 'Sample Supplier A', 'opening_balance' => 300]);
        $this->supplier(['name' => 'Sample Supplier B', 'opening_balance' => 0]);

        $res = $this->actingAs($this->ceo())->get('/finance/supply')->assertOk();
        $this->assertSame('Sample Supplier A', $res->viewData('payableHolder'));
        $res->assertSee('All of it to Sample Supplier A');
    }

    public function test_show_deleted_is_for_full_and_ceo(): void
    {
        $sid = $this->supplier();
        $this->order($sid, 'delivered', [['Test Item Gone', 2, 100, null]], ['deleted_at' => now(), 'order_no' => 'PO-DELETED-1']);
        $pid = $this->payment($sid, 33);
        DB::table('supply_payments')->where('id', $pid)->update(['deleted_at' => now(), 'reference_no' => 'REF-DELETED-1']);

        foreach (['full', 'ceo'] as $level) {
            $user = $level === 'ceo' ? $this->ceo() : $this->granted('full');
            $this->actingAs($user)->get('/finance/supply')->assertOk()
                ->assertDontSee('PO-DELETED-1')->assertSee('Show deleted');
            $this->actingAs($user)->get('/finance/supply?deleted=1')->assertOk()
                ->assertSee('PO-DELETED-1')->assertSee('REF-DELETED-1')->assertSee('Hide deleted')
                ->assertSee('data-action="restore"', false);
        }
        foreach (['view', 'encode'] as $level) {
            $this->actingAs($this->granted($level))->get('/finance/supply?deleted=1')->assertOk()
                ->assertDontSee('PO-DELETED-1')->assertDontSee('REF-DELETED-1')->assertDontSee('Show deleted');
        }
    }

    public function test_a_page_costs_the_same_queries_with_few_or_many_rows(): void
    {
        $ceo = $this->ceo();
        $count = function () use ($ceo) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($ceo)->get('/finance/supply')->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $seed = function (int $n) {
            for ($i = 0; $i < $n; $i++) {
                $sid = $this->supplier(['name' => "Sample Supplier $i"]);
                $oid = $this->order($sid, 'delivered', [['Test Item One', 1, 10, null], ['Test Item Two', 1, 5, null]]);
                $this->orderFile($oid, "supply_reports/r$i.png");
                $pid = $this->payment($sid, 3);
                $this->receipt($pid, "supply_receipts/r$i.png");
            }
        };

        $seed(2);
        $count();   // the first request fills the per-process caches (page-access rule, item names, schema checks)
        $few = $count();
        $seed(20);
        $many = $count();

        $this->assertSame($few, $many, "queries: $few with 4 rows, $many with 44 rows");
    }
}
