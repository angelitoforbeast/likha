<?php

namespace Tests\Feature\SupplyFinance\Slice423;

use App\Support\Company;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;
use Tests\Feature\SiteReads\Shipping397\SignsPageReads;

require_once __DIR__ . '/../../Company/368b/D/JntCompanyTestCase.php';
require_once __DIR__ . '/../../SiteReads/Shipping397/SignsPageReads.php';

/**
 * Spec 423 S-A8: the site read `finance-supply` through the signed API answers the page's own rows, payment states,
 * summary and paging; SupplyAccess decides who reads; bad parameters are 422; another company's rows never show; no
 * URLs and no writes; caps at whole records. Every supplier, item and amount is made up.
 */
class FinanceSupplyReadTest extends JntCompanyTestCase
{
    use SignsPageReads;

    private int $reader;
    private int $sa;
    private int $sb;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'Asia/Manila'));
        $this->readApiOn();
        // A Data Encoder with a View grant and no Supply Finance link in the role's menu: the grant opens the page.
        $this->reader = $this->person('Data Encoder');
        $this->grant($this->reader, 'view');

        $this->sa = $this->supplierRow('Sample Supplier A', 100);
        $this->sb = $this->supplierRow('Sample Supplier B', 0);
        $o1 = $this->orderRow($this->sa, 'delivered', '2026-11-01', [['Test Item One', 30, 5, null], ['Discount', 1, -20, null]]);
        $this->orderRow($this->sa, 'counted', '2026-11-05', [['Test Item Two', 24, 10, 20]]);
        $this->orderRow($this->sa, 'ordered', '2026-11-20', [['Test Item One', 12, 5, null]]);
        $this->orderRow($this->sb, 'delivered', '2026-11-03', []);
        $this->paymentRow($this->sa, 300, '2026-12-02');
        $this->paymentRow($this->sb, 10, '2026-11-04');
        DB::table('supply_item_settings')->insert(['item_name' => 'Test Item One', 'pcs_per_box' => 12, 'created_at' => now(), 'updated_at' => now()]);
        $file = DB::table('supply_payment_receipts')->insertGetId(['supply_order_id' => $o1, 'path' => 'supply_reports/abc123.png', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('supply_finance_logs')->insert(['action' => 'file_added', 'entity' => 'order', 'entity_id' => $o1, 'supplier_id' => $this->sa,
            'field' => 'file:' . $file, 'new_value' => 'delivery-report.png', 'created_at' => now()]);
    }

    private function grant(int $userId, string $level): void
    {
        DB::table('app_settings')->insert(['key' => 'supply.access.user.' . $userId, 'value' => $level, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function supplierRow(string $name, float $opening, ?string $host = null): int
    {
        return (int) DB::table('suppliers')->insertGetId(['name' => $name, 'opening_balance' => $opening, 'host_scope' => $host,
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function orderRow(int $sid, string $status, string $date, array $items, ?string $host = null): int
    {
        $id = (int) DB::table('supply_orders')->insertGetId(['supplier_id' => $sid, 'order_date' => $date, 'status' => $status, 'host_scope' => $host,
            'total_cost' => array_sum(array_map(fn ($i) => $i[1] * $i[2], $items)), 'created_at' => now(), 'updated_at' => now()]);
        $lines = [];
        foreach ($items as [$name, $qty, $cost, $rcv]) {
            $lines[] = ['supply_order_id' => $id, 'item_key' => mb_strtolower($name), 'item_name' => $name, 'ordered_qty' => $qty,
                'unit_cost' => $cost, 'received_qty' => $rcv, 'line_total' => $qty * $cost, 'created_at' => now(), 'updated_at' => now()];
        }
        if ($lines) DB::table('supply_order_items')->insert($lines);

        return $id;
    }

    private function paymentRow(int $sid, float $amount, string $date): int
    {
        return (int) DB::table('supply_payments')->insertGetId(['supplier_id' => $sid, 'amount' => $amount, 'paid_date' => $date,
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function read(string $query, ?int $user = null)
    {
        return $this->pageRead('page', 'finance-supply', ltrim($query . '&site_user=' . ($user ?? $this->reader), '&'));
    }

    /** The page's view data, as the signed-in CEO sees it. */
    private function page(string $url): array
    {
        $this->signIn('likha');
        $data = $this->get($url)->assertOk()->original->getData();
        auth()->forgetGuards();

        return $data;
    }

    private static function asJson(mixed $v): mixed
    {
        return json_decode(json_encode($v, JSON_PRESERVE_ZERO_FRACTION), true);
    }

    public function test_S_A8_1_the_read_answers_the_pages_rows_states_and_summary(): void
    {
        foreach (['' => '', 'type=orders' => 'type=orders', 'supplier=' . $this->sa . '&type=all' => 'supplier=' . $this->sa,
                  'from=2026-11-04&to=2026-12-31' => 'from=2026-11-04&to=2026-12-31', 'type=uncounted' => 'type=uncounted'] as $q => $pq) {
            $page = $this->page('/finance/supply' . ($pq === '' ? '' : '?' . $pq));
            $j = $this->pageData($this->read($q), 'finance-supply');
            $d = $j['data'];

            $this->assertSame(self::asJson($page['txRows']), $d['rows'], $q);
            $this->assertSame(['rows' => count($page['txRows']), 'capped' => false], $j['meta']);
            $this->assertEqualsWithDelta($page['totalPayable'], $d['summary']['payable'], 0.001);
            $this->assertSame([$page['notCountedCount'], $page['payableHolder']], [$d['summary']['not_counted_count'], $d['summary']['payable_holder']]);
            $this->assertEqualsWithDelta($page['paidThisMonth'], $d['summary']['paid_this_month'], 0.001);
            $this->assertSame($page['supplierOptions']->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->all(), $d['suppliers']);
            $this->assertSame([$page['tx']->currentPage(), 50, $page['tx']->lastPage(), $page['tx']->total()],
                [$d['pagination']['page'], $d['pagination']['per_page'], $d['pagination']['last_page'], $d['pagination']['total']]);
        }

        // The made-up numbers: A owes opening 100 + 130 (150 − 20) + 240 − 300 paid = 170.
        $d = $this->pageData($this->read('supplier=' . $this->sa), 'finance-supply')['data'];
        $this->assertSame(['type' => 'all', 'supplier' => $this->sa, 'from' => null, 'to' => null, 'page' => 1], $d['filters']);
        $this->assertSame(['id' => $this->sa, 'name' => 'Sample Supplier A', 'opening' => 100.0, 'delivered' => 370.0, 'paid' => 300.0,
            'balance' => 170.0, 'not_delivered' => 60.0, 'opening_left' => 0.0, 'credit' => 0.0], $d['supplier']);
        // The delivered order's line (the newer ordered order has the same item).
        $line = collect($d['rows'])->where('item', 'Test Item One')->firstWhere('status', 'delivered');
        $this->assertSame([30, 12, 2.5, 5.0, 150.0, 'paid', 'Paid', ['delivery-report.png']],
            [$line['qty'], $line['pcs_per_box'], $line['boxes'], $line['price'], $line['total'], $line['payment_state'], $line['payment_label'], $line['files']]);
        $this->assertSame('Partial ₱170.00 left', collect($d['rows'])->firstWhere('item', 'Test Item Two')['payment_label']);
        $this->assertSame('Not due yet', collect($d['rows'])->where('status', 'ordered')->first()['payment_label']);
    }

    public function test_S_A8_2_only_a_person_with_supply_finance_access_reads(): void
    {
        $none = $this->person('Data Encoder');
        $menuOnly = $this->person('Marketing');
        $this->menuShows('/finance/supply', 'Marketing');

        $this->assertRefused($this->read('', $none), 403, 'actor');
        $this->assertRefused($this->read('', $menuOnly), 403, 'actor');
        $this->assertRefused($this->read('', $this->person('Data Encoder', 'Inactive')), 403, 'actor');
        $this->pageData($this->read(''), 'finance-supply');
        $ceo = $this->person('CEO');
        $this->pageData($this->read('', $ceo), 'finance-supply');
        // A grant taken away: refused again.
        DB::table('app_settings')->where('key', 'supply.access.user.' . $this->reader)->delete();
        $this->assertRefused($this->read(''), 403, 'actor');
    }

    public function test_S_A8_3_bad_parameters_are_422(): void
    {
        foreach (['type=junk', 'type=ORDERS', 'from=2026-13-45', 'to=12%2F31%2F2026', 'page=0', 'page=abc', 'supplier=abc', 'supplier=-1',
                  'deleted=1', 'q=x'] as $q) {
            $this->assertRefused($this->read($q), 422, 'filters');
        }
        // An array parameter never reaches the read: the signed-query rules refuse it first (401), as for every read.
        $this->assertSame(401, $this->read('type%5B%5D=orders')->status());
    }

    public function test_S_A8_4_another_companys_rows_never_show(): void
    {
        \Tests\Feature\Company\ActiveCompanies::activate('incepxion');
        Company::flush();
        $si = $this->supplierRow('Other Company Supplier', 999, 'incepxion');
        $this->orderRow($si, 'delivered', '2026-12-01', [['Other Company Item', 5, 5, null]], 'incepxion');
        $this->paymentRow($si, 7, '2026-12-01');

        $text = json_encode($this->pageData($this->read(''), 'finance-supply'));
        $this->assertStringNotContainsString('Other Company', $text);

        $d = $this->pageData($this->read('supplier=' . $si), 'finance-supply')['data'];
        $this->assertSame([], $d['rows']);
        $this->assertNull($d['supplier']);
        $this->assertNotContains($si, array_column($d['suppliers'], 'id'));
    }

    public function test_S_A8_5_no_file_urls_and_no_writes(): void
    {
        $tables = ['suppliers', 'supply_orders', 'supply_order_items', 'supply_payments', 'supply_payment_receipts', 'supply_finance_logs', 'supply_item_settings'];
        $before = array_map(fn ($t) => DB::table($t)->count(), $tables);
        $grant = DB::table('app_settings')->where('key', 'like', 'supply.%')->get()->toArray();

        $text = $this->read('')->assertOk()->getContent();

        $this->assertStringContainsString('delivery-report.png', $text);
        $this->assertStringNotContainsString('abc123', $text, 'not even the stored path');
        $this->assertStringNotContainsString('/storage/', $text);
        $this->assertStringNotContainsString('http', $text);
        $this->assertStringNotContainsString('likhaaitech', $text);
        $this->assertSame($before, array_map(fn ($t) => DB::table($t)->count(), $tables));
        $this->assertEquals($grant, DB::table('app_settings')->where('key', 'like', 'supply.%')->get()->toArray());
    }

    public function test_S_A8_6_rows_are_capped_at_whole_orders(): void
    {
        $sid = $this->supplierRow('Sample Supplier Big', 0);
        for ($o = 0; $o < 41; $o++) {
            $this->orderRow($sid, 'delivered', Carbon::parse('2026-10-01')->addDays($o)->toDateString(),
                array_map(fn ($i) => ["Test Item $i", 1, 1, null], range(1, 50)));
        }

        $j = $this->pageData($this->read('supplier=' . $sid), 'finance-supply');

        $this->assertSame(['rows' => 2000, 'capped' => true], $j['meta']);
        $this->assertTrue($j['data']['capped']);
        $counts = array_count_values(array_column($j['data']['rows'], 'order_id'));
        $this->assertCount(40, $counts);
        foreach ($counts as $n) $this->assertSame(50, $n, 'no order is split');
        $this->assertSame(41, $j['data']['pagination']['records']);
    }
}
