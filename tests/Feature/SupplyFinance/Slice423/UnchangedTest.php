<?php

namespace Tests\Feature\SupplyFinance\Slice423;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Spec 423 S-A5: what the list keeps from spec 365 (chips, summary, filters, supplier page, errors, anchors). Made-up data only. */
class UnchangedTest extends Slice423TestCase
{
    private int $a;
    private int $b;
    private int $ordered;
    private int $delivered;
    private int $counted;
    private int $pa;
    private int $pb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->supplier(['name' => 'Sample Supplier A']);
        $this->b = $this->supplier(['name' => 'Sample Supplier B']);
        $this->ordered = $this->order($this->a, 'ordered', [['Test Item One', 1, 10, null]], ['order_date' => '2026-10-01']);
        $this->delivered = $this->order($this->a, 'delivered', [['Test Item One', 1, 10, null], ['Test Item Two', 2, 10, null]], ['order_date' => '2026-11-10']);
        $this->counted = $this->order($this->b, 'counted', [['Test Item One', 1, 10, 1]], ['order_date' => '2026-11-20']);
        $this->pa = $this->payment($this->a, 5, '2026-11-10');
        $this->pb = $this->payment($this->b, 6, '2026-12-01');
    }

    private function records($res): array
    {
        return array_values(array_unique(array_column($this->rows($res), 'record')));
    }

    public function test_S_A5_1_the_payments_chip_shows_payments_only(): void
    {
        $rows = $this->rows($this->actingAs($this->ceo())->get('/finance/supply?type=payments')->assertOk());

        $this->assertSame(['payment', 'payment'], array_column($rows, 'kind'));
        $this->assertEqualsCanonicalizing([$this->pa, $this->pb], array_column($rows, 'payment_id'));
    }

    public function test_S_A5_2_all_shows_lines_and_payments_together_newest_first(): void
    {
        $res = $this->actingAs($this->ceo())->get('/finance/supply')->assertOk();

        $this->assertSame(["payment-{$this->pb}", "order-{$this->counted}", "payment-{$this->pa}", "order-{$this->delivered}", "order-{$this->ordered}"], $this->records($res));
        $this->assertCount(6, $this->rows($res), '4 lines and 2 payments');
        $this->assertStringContainsString('−₱6.00', $res->getContent());
    }

    public function test_S_A5_3_the_summary_strip_is_unchanged(): void
    {
        $res = $this->actingAs($this->granted('view'))->get('/finance/supply')->assertOk();

        // Opening 1000 each; A: delivered 30 − paid 5; B: counted 10 − paid 6.
        $this->assertEqualsWithDelta(2029.0, $res->viewData('totalPayable'), 0.001);
        $this->assertSame(1, $res->viewData('notCountedCount'));
        $this->assertEqualsWithDelta(30.0, $res->viewData('notCountedAmount'), 0.001);
        $res->assertSee('data-summary', false)->assertSee('₱2,029.00')->assertSee('1 delivery');
    }

    public function test_S_A5_4_not_counted_shows_the_lines_of_delivered_orders_not_counted(): void
    {
        $rows = $this->rows($this->actingAs($this->ceo())->get('/finance/supply?type=uncounted')->assertOk());

        $this->assertSame([$this->delivered, $this->delivered], array_column($rows, 'order_id'));
        $this->assertSame(['delivered', 'delivered'], array_column($rows, 'status'));
    }

    public function test_S_A5_5_filters_stay_in_the_url(): void
    {
        for ($i = 0; $i < 55; $i++) {
            $this->order($this->a, 'delivered', [['Test Item One', 1, 1, null]], ['order_date' => Carbon::parse('2026-01-01')->addDays($i)->toDateString()]);
        }
        $html = html_entity_decode($this->actingAs($this->ceo())->get("/finance/supply?supplier={$this->a}&from=2026-01-01&type=orders")->assertOk()->getContent());

        $this->assertMatchesRegularExpression('#href="[^"]*page=2[^"]*"#', $html);
        $this->assertMatchesRegularExpression('#href="[^"]*(supplier=' . $this->a . '[^"]*page=2|page=2[^"]*supplier=' . $this->a . ')#', $html);
        $this->assertMatchesRegularExpression('#href="[^"]*type=payments[^"]*supplier=' . $this->a . '[^"]*"[^>]*data-chip="payments"|href="[^"]*supplier=' . $this->a . '[^"]*type=payments[^"]*"[^>]*data-chip="payments"#', $html);
        $this->assertStringContainsString('<option value="' . $this->a . '" selected>', $html);
    }

    public function test_S_A5_6_the_supplier_page_has_the_same_table_without_the_supplier_column(): void
    {
        $res = $this->actingAs($this->ceo())->get("/finance/supply/{$this->a}")->assertOk();
        $html = $res->getContent();

        $this->assertSame(["payment-{$this->pa}", "order-{$this->delivered}", "order-{$this->ordered}"], $this->records($res));
        $head = substr($html, strpos($html, 'data-tx-head'), 900);
        $this->assertStringNotContainsString('<div>Supplier</div>', $head);
        $this->assertStringContainsString('<div class="text-right">Pcs/box</div>', $head);
        $this->assertStringNotContainsString('href="' . route('finance.supply.show', $this->a) . '" @click.stop', $html);
        // Opening 1000, delivered 30, paid 5: the 5 pays the opening first.
        $this->assertStringContainsString('data-opening-left>Opening balance ₱995.00 left</', $html);
        $this->assertSame(['Unpaid'], array_values(array_unique(array_column(array_filter($this->rows($res), fn ($r) => $r['order_id'] === $this->delivered), 'payment_label'))));
    }

    public function test_S_A5_8_junk_parameters_are_ignored(): void
    {
        $res = $this->actingAs($this->ceo())->get('/finance/supply?type=<b>&supplier=x&from=2026-13-45&to=nope&page=abc&deleted=maybe')->assertOk();

        $this->assertCount(5, $this->records($res));
        $this->assertSame(['type' => 'all', 'supplier' => null, 'from' => null, 'to' => null, 'deleted' => false], $res->viewData('txFilters'));
        $this->actingAs($this->ceo())->get('/finance/supply/999999')->assertNotFound();
    }

    public function test_S_A5_9_errors_are_shown_on_the_page(): void
    {
        $user = $this->granted('encode');
        $this->actingAs($user)->from('/finance/supply')->post("/finance/supply/orders/{$this->ordered}/deliver", ['delivered_on' => '2099-01-01'])
            ->assertRedirect('/finance/supply');

        $this->actingAs($user)->get('/finance/supply')->assertOk()
            ->assertSee('role="alert"', false)->assertSee('The delivered date cannot be in the future.');
    }

    public function test_S_A5_10_an_anchor_opens_its_record(): void
    {
        $html = $this->actingAs($this->ceo())->get('/finance/supply')->assertOk()->getContent();

        foreach (["order-{$this->delivered}", "payment-{$this->pa}"] as $key) {
            $this->assertStringContainsString('id="tx-' . $key . '"', $html);
            $this->assertStringContainsString("x-data=\"{ open: location.hash === '#tx-$key'", $html);
        }
        // The anchored record stops below the sticky header.
        $this->assertMatchesRegularExpression('#id="tx-order-' . $this->delivered . '" data-tx="order-' . $this->delivered . '" class="scroll-mt-32 #', $html);
    }
}
