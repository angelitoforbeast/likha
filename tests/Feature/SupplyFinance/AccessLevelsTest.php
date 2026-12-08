<?php

namespace Tests\Feature\SupplyFinance;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * SA1, SA2: each level against each write route. The server refuses what the level does not allow (403, nothing
 * changed); a user with no grant keeps today's answers (404 on pages, 403 on writes).
 */
class AccessLevelsTest extends SupplyFinanceTestCase
{
    /** The least level each write needs: encode < full < ceo. */
    private const ROUTES = [
        'supplier.store'        => 'encode',
        'supplier.store.opening' => 'full',
        'supplier.update'       => 'full',
        'order.store'           => 'encode',
        'order.update'          => 'encode',
        'order.deliver'         => 'encode',
        'order.count'           => 'encode',
        'order.files'           => 'encode',
        'order.delete'          => 'full',
        'order.restore'         => 'full',
        'payment.store'         => 'full',
        'payment.update'        => 'full',
        'payment.delete'        => 'full',
        'payment.restore'       => 'full',
        'file.unlink'           => 'full',
        'access.store'          => 'ceo',
        'access.destroy'        => 'ceo',
    ];

    private const RANK = ['none' => 0, 'view' => 1, 'encode' => 2, 'full' => 3, 'ceo' => 4];

    public static function matrix(): array
    {
        $cases = [];
        foreach (array_keys(self::ROUTES) as $route) {
            foreach (array_keys(self::RANK) as $level) {
                $cases["$route as $level"] = [$route, $level];
            }
        }

        return $cases;
    }

    #[DataProvider('matrix')]
    public function test_each_level_against_each_write_route(string $route, string $level): void
    {
        $user = $level === 'ceo' ? $this->ceo() : $this->granted($level === 'none' ? null : $level);
        $sid = $this->supplier();
        $oid = $this->order($sid, 'delivered');
        $pid = $this->payment($sid);
        $fid = $this->orderFile($oid);
        $deletedOrder = $this->order($sid, 'delivered', [['Test Item Two', 2, 10, null]], ['deleted_at' => now()]);
        $deletedPayment = (int) DB::table('supply_payments')->insertGetId([
            'supplier_id' => $sid, 'amount' => 30, 'paid_date' => '2026-11-06', 'deleted_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $other = $this->person('Marketing');
        DB::table('app_settings')->insert(['key' => 'supply.access.user.' . $other->id, 'value' => 'view', 'created_at' => now(), 'updated_at' => now()]);
        $item = DB::table('supply_order_items')->where('supply_order_id', $oid)->first();
        $orderedOid = $this->order($sid, 'ordered', [['Test Item Five', 1, 5, null]]);

        $before = $this->snapshot();

        $this->actingAs($user);
        $res = match ($route) {
            'supplier.store' => $this->post('/finance/supply/suppliers', ['name' => 'Sample Supplier B', 'contact' => 'x', 'terms' => 'COD', 'notes' => 'n']),
            'supplier.store.opening' => $this->post('/finance/supply/suppliers', ['name' => 'Sample Supplier C', 'opening_balance' => 500]),
            'supplier.update' => $this->put("/finance/supply/suppliers/$sid", ['name' => 'Sample Supplier A2', 'opening_balance' => 1000]),
            'order.store' => $this->post('/finance/supply/orders', [
                'supplier_id' => $sid, 'order_date' => '2026-11-10',
                'items' => [['item_name' => 'Test Item Three', 'ordered_qty' => 3, 'unit_cost' => 20]],
            ]),
            'order.update' => $this->put("/finance/supply/orders/$oid", [
                'order_date' => '2026-11-03',
                'items' => [['id' => $item->id, 'item_name' => 'Test Item One', 'ordered_qty' => 12, 'unit_cost' => 50]],
            ]),
            'order.deliver' => $this->post("/finance/supply/orders/$orderedOid/deliver"),
            'order.count' => $this->post("/finance/supply/orders/$oid/count", [
                'received' => [$item->id => 9], 'reports' => [$this->image()],
            ]),
            'order.files' => $this->post("/finance/supply/orders/$oid/files", ['reports' => [$this->image()]]),
            'order.delete' => $this->delete("/finance/supply/orders/$oid"),
            'order.restore' => $this->post("/finance/supply/orders/$deletedOrder/restore"),
            'payment.store' => $this->post('/finance/supply/payments', ['supplier_id' => $sid, 'amount' => 75, 'paid_date' => '2026-11-12']),
            'payment.update' => $this->put("/finance/supply/payments/$pid", ['amount' => 210, 'paid_date' => '2026-11-05']),
            'payment.delete' => $this->delete("/finance/supply/payments/$pid"),
            'payment.restore' => $this->post("/finance/supply/payments/$deletedPayment/restore"),
            'file.unlink' => $this->delete("/finance/supply/files/$fid"),
            'access.store' => $this->post('/finance/supply/access', ['user_id' => $other->id, 'level' => 'full']),
            'access.destroy' => $this->delete('/finance/supply/access/' . $other->id),
        };

        $allowed = self::RANK[$level] >= self::RANK[self::ROUTES[$route]];
        if ($allowed) {
            $this->assertNotContains($res->status(), [403, 404], "$route as $level should be allowed");
            $this->assertLessThan(400, $res->status(), "$route as $level: " . $res->status());
            $this->assertNotEquals($before, $this->snapshot(), "$route as $level changed nothing");
            $this->assertGreaterThan($before['log_rows'], $this->snapshot()['log_rows'], "$route as $level wrote no log row");
        } else {
            $res->assertStatus(403);
            $this->assertEquals($before, $this->snapshot(), "$route as $level changed something on 403");
        }
    }

    /** Everything a write could touch, minus timestamps. */
    private function snapshot(): array
    {
        $out = [];
        foreach (['suppliers', 'supply_orders', 'supply_order_items', 'supply_payments', 'supply_payment_receipts'] as $t) {
            $out[$t] = DB::table($t)->orderBy('id')->get()->map(function ($r) {
                $a = (array) $r;
                unset($a['created_at'], $a['updated_at']);

                return $a;
            })->all();
        }
        $out['grants'] = DB::table('app_settings')->where('key', 'like', 'supply.access.%')->orderBy('key')->pluck('value', 'key')->all();
        $out['log_rows'] = DB::table('supply_finance_logs')->count();

        return $out;
    }

    public static function pages(): array
    {
        return [
            'index' => ['/finance/supply'],
            'supplier' => ['/finance/supply/{sid}'],
        ];
    }

    #[DataProvider('pages')]
    public function test_pages_answer_404_without_a_grant_and_open_with_any_level(string $url): void
    {
        $sid = $this->supplier();
        $url = str_replace('{sid}', (string) $sid, $url);

        $this->actingAs($this->granted(null, 'Marketing - OIC'))->get($url)->assertNotFound();
        foreach (['view', 'encode', 'full'] as $level) {
            $this->actingAs($this->granted($level))->get($url)->assertOk();
        }
        $this->actingAs($this->ceo())->get($url)->assertOk();
    }

    public function test_log_page_is_for_full_and_ceo_only(): void
    {
        $this->actingAs($this->granted(null))->get('/finance/supply/log')->assertNotFound();
        $this->actingAs($this->granted('view'))->get('/finance/supply/log')->assertForbidden();
        $this->actingAs($this->granted('encode'))->get('/finance/supply/log')->assertForbidden();
        $this->actingAs($this->granted('full'))->get('/finance/supply/log')->assertOk();
        $this->actingAs($this->ceo())->get('/finance/supply/log')->assertOk();
    }

    public function test_an_unknown_level_value_is_no_grant(): void
    {
        $user = $this->person('Data Encoder');
        DB::table('app_settings')->insert(['key' => 'supply.access.user.' . $user->id, 'value' => 'admin', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($user)->get('/finance/supply')->assertNotFound();
    }

    public function test_ceo_spelled_with_spaces_is_still_full(): void
    {
        $this->actingAs($this->person(' ceo '))->get('/finance/supply/log')->assertOk();
    }

    public function test_encode_supplier_add_cannot_set_the_opening_note_either(): void
    {
        $this->actingAs($this->granted('encode'))
            ->post('/finance/supply/suppliers', ['name' => 'Sample Supplier D', 'opening_balance_note' => 'as of today'])
            ->assertForbidden();
        $this->assertSame(0, DB::table('suppliers')->count());
    }
}
