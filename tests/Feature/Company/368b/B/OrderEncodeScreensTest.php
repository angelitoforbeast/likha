<?php

namespace Tests\Feature\Company\Slice368bB;

require_once __DIR__ . '/SliceBTestCase.php';

use Illuminate\Support\Facades\DB;

/** Spec 368b slice B: the order encode screens (compare, final, Forbeast sends, notes) keep to the user's company. */
class OrderEncodeScreensTest extends SliceBTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    private function encode(string $page, array $over = []): int
    {
        return (int) DB::table('order_encodes')->insertGetId($over + [
            'page' => $page, 'psid' => 1, 'spreadsheet_id' => 'S', 'tab' => 'T', 'row_number' => random_int(1, 1000000), 'input' => '{}', 'mode' => 'shadow', 'status' => 'done', 'macro_output_id' => $this->order($page),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_S_368b_1_compare_and_final_pages_show_only_the_users_company(): void
    {
        $l = $this->encode(self::L);
        $i = $this->encode(self::I);
        $this->encode(self::I, ['mode' => 'import']);

        $res = $this->actingAs($this->userOf('likha'))->get('/order-encode')->assertOk();
        $this->assertSame([$l], array_column($res->viewData('rows'), 'id'));
        $this->assertSame([self::L], $res->viewData('pages')->all());

        $res = $this->actingAs($this->userOf('incepxion'))->get('/order-encode')->assertOk();
        $this->assertSame([$i], array_column($res->viewData('rows'), 'id'));

        $this->assertSame(2, $this->actingAs($this->userOf('incepxion'))->get('/order-encode/final')->assertOk()->viewData('tiles')['orders']);
        $this->assertSame(1, $this->actingAs($this->userOf('likha'))->get('/order-encode/final')->assertOk()->viewData('tiles')['orders']);
    }

    public function test_S_368b_1_and_2_forbeast_sends_list_and_resend_keep_to_the_users_company(): void
    {
        $l = $this->encode(self::L, ['forbeast_state' => 'failed', 'forbeast' => json_encode(['ref' => 'R-L'])]);
        $i = $this->encode(self::I, ['forbeast_state' => 'failed', 'forbeast' => json_encode(['ref' => 'R-I'])]);
        $user = $this->userOf('likha');
        $rows = $this->actingAs($user)->get('/order-encode/forbeast')->assertOk()->viewData('rows');
        $this->assertSame([$l], $rows->pluck('id')->all());

        $this->actingAs($user)->post("/order-encode/forbeast/{$i}/resend")->assertNotFound();
        $this->assertSame('failed', DB::table('order_encodes')->where('id', $i)->value('forbeast_state'));
    }

    public function test_S_368b_1_shared_notes_link_only_the_users_company_orders(): void
    {
        $l = $this->order(self::L);
        $i = $this->order(self::I);
        // Spec 368c (D4): the note is incepxion's own; an order id of another company in it still gets no link.
        DB::table('address_notes')->insert(['written_key' => 'k', 'province' => 'CEBU', 'city' => 'CEBU CITY', 'barangay' => 'LAHUG', 'source' => 'staff', 'status' => 'pending', 'order_ids' => json_encode([$l, $i]), 'host_scope' => 'incepxion', 'created_at' => now(), 'updated_at' => now()]);

        $dates = $this->actingAs($this->userOf('incepxion'))->get('/order-encode/notes')->assertOk()->viewData('dates');
        $this->assertSame([$i => '2026-12-10'], $dates);
    }
}
