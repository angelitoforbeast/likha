<?php

namespace Tests\Feature\SupplyFinance\Slice423;

use Illuminate\Support\Facades\DB;

/** Spec 423 S-A4: pcs/box, a current setting per item key, set from the order detail (Encode and up). Made-up data only. */
class PcsPerBoxTest extends Slice423TestCase
{
    private function lineOf(int $orderId, int $nth = 0): int
    {
        return (int) DB::table('supply_order_items')->where('supply_order_id', $orderId)->orderBy('id')->skip($nth)->value('id');
    }

    public function test_S_A4_1_encode_sets_pcs_per_box_once_for_the_item(): void
    {
        $sid = $this->supplier();
        $oid = $this->order($sid, 'delivered', [['Test Item One', 30, 5, null]]);
        $other = $this->order($sid, 'ordered', [['Test Item One', 60, 5, null]]);
        $user = $this->granted('encode');

        // The detail offers the field to Encode.
        $this->actingAs($user)->get('/finance/supply')->assertOk()
            ->assertSee('action="' . route('finance.supply.items.pcs') . '"', false)->assertSee('name="pcs_per_box"', false);

        $this->actingAs($user)->post('/finance/supply/items/pcs-per-box', ['item_id' => $this->lineOf($oid), 'pcs_per_box' => '12'])
            ->assertRedirect()->assertSessionHas('success', 'Pcs/box for "Test Item One": 12.');

        $this->assertSame(1, DB::table('supply_item_settings')->count());
        $this->assertSame(['Test Item One', 12], [DB::table('supply_item_settings')->value('item_name'), (int) DB::table('supply_item_settings')->value('pcs_per_box')]);
        $rows = $this->rows($this->actingAs($user)->get('/finance/supply')->assertOk());
        $this->assertSame([[$other, 12, 5.0], [$oid, 12, 2.5]], array_map(fn ($r) => [$r['order_id'], $r['pcs_per_box'], $r['boxes']], $rows));
        // Logged on the order it was set from.
        $log = $this->logRows(['action' => 'order_updated', 'entity_id' => $oid])->first();
        $this->assertSame(['item:Test Item One:pcs_per_box', null, '12'], [$log->field, $log->old_value, $log->new_value]);

        // Blank clears it.
        $this->actingAs($user)->post('/finance/supply/items/pcs-per-box', ['item_id' => $this->lineOf($oid), 'pcs_per_box' => ''])->assertRedirect();
        $this->assertNull(DB::table('supply_item_settings')->value('pcs_per_box'));
    }

    public function test_S_A4_2_a_view_user_cannot_set_it(): void
    {
        $sid = $this->supplier();
        $oid = $this->order($sid, 'delivered', [['Test Item One', 30, 5, null]]);
        $view = $this->granted('view');

        $this->actingAs($view)->get('/finance/supply')->assertOk()->assertDontSee('name="pcs_per_box"', false);
        $this->actingAs($view)->post('/finance/supply/items/pcs-per-box', ['item_id' => $this->lineOf($oid), 'pcs_per_box' => '12'])->assertForbidden();
        $this->actingAs($this->granted(null))->post('/finance/supply/items/pcs-per-box', ['item_id' => $this->lineOf($oid), 'pcs_per_box' => '12'])->assertForbidden();

        $this->assertSame(0, DB::table('supply_item_settings')->count());
    }

    public function test_S_A4_3_zero_negative_and_non_integer_values_are_refused(): void
    {
        $sid = $this->supplier();
        $oid = $this->order($sid, 'delivered', [['Test Item One', 30, 5, null]]);
        $this->pcs('Test Item One', 6);
        $user = $this->granted('encode');

        foreach (['0', '-3', '2.5', '12.0', 'abc', '1e3', '100001'] as $bad) {
            $this->actingAs($user)->from('/finance/supply')->post('/finance/supply/items/pcs-per-box', ['item_id' => $this->lineOf($oid), 'pcs_per_box' => $bad])
                ->assertRedirect('/finance/supply')->assertSessionHasErrors('pcs_per_box');
        }
        // An item line that is not one: refused too.
        $this->actingAs($user)->post('/finance/supply/items/pcs-per-box', ['item_id' => 999999, 'pcs_per_box' => '6'])->assertNotFound();

        $this->assertSame(6, (int) DB::table('supply_item_settings')->value('pcs_per_box'));
        $this->assertSame(0, $this->logRows(['action' => 'order_updated'])->count());
    }

    public function test_S_A4_4_it_is_matched_by_item_key_and_keeps_the_items_other_settings(): void
    {
        $sid = $this->supplier();
        $oid = $this->order($sid, 'delivered', [['glow   TAPE', 24, 5, null], ['Glow Tape Mini', 24, 5, null]]);
        $row = $this->pcs('  Glow Tape ', null, ['lead_time_days' => 11, 'safety_days' => 4]);

        $this->actingAs($this->granted('encode'))->post('/finance/supply/items/pcs-per-box', ['item_id' => $this->lineOf($oid), 'pcs_per_box' => '8'])->assertRedirect();

        $this->assertSame(1, DB::table('supply_item_settings')->count(), 'the existing row of the same key, no new row');
        $s = DB::table('supply_item_settings')->find($row);
        $this->assertSame([8, 11, 4], [(int) $s->pcs_per_box, (int) $s->lead_time_days, (int) $s->safety_days]);
        $rows = $this->rows($this->actingAs($this->ceo())->get('/finance/supply')->assertOk());
        $this->assertSame([8, null], array_column($rows, 'pcs_per_box'), 'another item with a longer name does not match');
        $this->assertSame([3.0, null], array_column($rows, 'boxes'));
    }

    public function test_S_A4_6_a_change_updates_old_rows_too(): void
    {
        $sid = $this->supplier();
        $old = $this->order($sid, 'counted', [['Test Item One', 48, 5, 48]], ['order_date' => '2026-06-01']);
        $new = $this->order($sid, 'delivered', [['Test Item One', 24, 5, null]], ['order_date' => '2026-11-01']);
        $user = $this->granted('encode');

        $this->actingAs($user)->post('/finance/supply/items/pcs-per-box', ['item_id' => $this->lineOf($new), 'pcs_per_box' => '12']);
        $this->assertSame([2.0, 4.0], array_column($this->rows($this->actingAs($user)->get('/finance/supply')), 'boxes'));

        $this->actingAs($user)->post('/finance/supply/items/pcs-per-box', ['item_id' => $this->lineOf($old), 'pcs_per_box' => '24']);
        $rows = $this->rows($this->actingAs($user)->get('/finance/supply'));
        $this->assertSame([24, 24], array_column($rows, 'pcs_per_box'));
        $this->assertSame([1.0, 2.0], array_column($rows, 'boxes'));
        $log = $this->logRows(['action' => 'order_updated', 'entity_id' => $old])->first();
        $this->assertSame(['12', '24'], [$log->old_value, $log->new_value]);
    }
}
