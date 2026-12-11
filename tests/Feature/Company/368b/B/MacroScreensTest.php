<?php

namespace Tests\Feature\Company\Slice368bB;

require_once __DIR__ . '/SliceBTestCase.php';

use Illuminate\Support\Facades\DB;

/**
 * Spec 368b slice B: the AI checker buttons, the page-name screen, the macro sheet list, orders per item and the CEO
 * export keep to the user's company.
 */
class MacroScreensTest extends SliceBTestCase
{
    private int $l;
    private int $i;

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        // Blank rows with a chat: what the AI checker buttons pick up.
        $this->l = $this->order(self::L, ['STATUS' => null, 'PROVINCE' => null, 'all_user_input' => 'hi po']);
        $this->i = $this->order(self::I, ['STATUS' => null, 'PROVINCE' => null, 'all_user_input' => 'hi po']);
    }

    public function test_S_368b_1_ai_checker_count_and_start_pick_only_the_users_company(): void
    {
        $user = $this->userOf('likha');
        $this->actingAs($user)->getJson('/encoder/checker_1/ai-checker/count?date=2026-12-10')->assertOk()->assertJson(['count' => 1]);
        $this->actingAs($user)->postJson('/encoder/checker_1/ai-checker/start', ['date' => '2026-12-10'])->assertOk()->assertJson(['ids' => [$this->l]]);
        $this->actingAs($user)->postJson('/encoder/checker_1/ai-checker/start', ['ids' => [$this->l, $this->i]])->assertOk()->assertJson(['ids' => [$this->l]]);

        $other = $this->userOf('incepxion');
        $this->actingAs($other)->getJson('/encoder/checker_1/ai-checker/count?date=2026-12-10')->assertOk()->assertJson(['count' => 1]);
        $this->actingAs($other)->postJson('/encoder/checker_1/ai-checker/start', ['date' => '2026-12-10'])->assertOk()->assertJson(['ids' => [$this->i]]);
    }

    public function test_S_368b_2_ai_checker_row_of_another_company_is_not_found(): void
    {
        $user = $this->userOf('likha');
        $this->actingAs($user)->getJson("/encoder/checker_1/ai-checker/row-state/{$this->i}")->assertNotFound();
        $this->actingAs($user)->getJson("/encoder/checker_1/ai-checker/row-state/{$this->l}")->assertOk()->assertJson(['id' => $this->l]);
        $this->actingAs($user)->postJson("/encoder/checker_1/ai-checker/run-row/{$this->i}")->assertNotFound();
    }

    public function test_S_368b_1_page_name_and_macro_sheet_list_show_only_the_users_company(): void
    {
        $user = $this->userOf('incepxion');
        $rows = $this->actingAs($user)->get('/encoder/page-name?date=2026-12-10')->assertOk()->viewData('rows');
        $this->assertSame([self::I], collect($rows)->pluck('PAGE')->unique()->values()->all());

        $res = $this->actingAs($user)->get('/macro/gsheet/index')->assertOk();
        $this->assertSame([$this->i], collect($res->viewData('records')->items())->pluck('id')->all());
        $this->assertSame(1, $res->viewData('totalCount'));
    }

    public function test_S_368b_1_orders_per_item_counts_only_the_users_company(): void
    {
        // sqlite has no STR_TO_DATE: the MySQL function, enough for "HH:MM DD-MM-YYYY".
        DB::connection()->getPdo()->sqliteCreateFunction('STR_TO_DATE', function ($s) {
            $d = \DateTime::createFromFormat('H:i d-m-Y', (string) $s);

            return $d ? $d->format('Y-m-d H:i:s') : null;
        }, 2);
        $this->order(self::I, ['ITEM_NAME' => '1 x OTHER ITEM']);
        $res = $this->actingAs($this->userOf('likha'))->get('/macro/orders?q=&date_range=2026-12-10+to+2026-12-10')->assertOk();
        $this->assertSame(['GLOW SERUM'], $res->viewData('pivotRows')->pluck('label')->all());
        $this->assertSame(1, $res->viewData('grandTotal'));
    }

    public function test_S_368b_1_export_counts_lists_and_downloads_only_the_users_company(): void
    {
        DB::table('page_sender_mappings')->insert([
            ['PAGE' => self::L, 'SENDER_NAME' => 'Sender L'],
            ['PAGE' => self::I, 'SENDER_NAME' => 'Sender I'],
        ]);
        \App\Support\Company::flush();
        foreach (['Sender L' => 'WB-L', 'Sender I' => 'WB-I'] as $sender => $wb) {
            // Spec 368c amendment 1: a J&T row carries the company that wrote it (host_scope; NULL = the server's own).
            DB::table('from_jnts')->insert(['waybill_number' => $wb, 'sender' => $sender, 'status' => 'Delivered', 'item_name' => 'GLOW', 'province' => 'CEBU', 'city' => 'CEBU CITY', 'barangay' => 'LAHUG',
                'host_scope' => $sender === 'Sender I' ? 'incepxion' : null]);
        }

        $user = $this->userOf('likha');
        $this->actingAs($user)->postJson('/macro/export/count', ['table' => 'macro_output'])->assertOk()->assertJson(['count' => 1]);
        $this->actingAs($user)->postJson('/macro/export/count', ['table' => 'from_jnts'])->assertOk()->assertJson(['count' => 1]);
        $this->assertSame([self::L], $this->actingAs($user)->get('/macro/export?table=macro_output')->assertOk()->viewData('distinctPages'));
        $this->assertSame(['Sender L'], $this->actingAs($user)->get('/macro/export?table=from_jnts')->assertOk()->viewData('distinctSenders'));

        $other = $this->userOf('incepxion');
        $this->actingAs($other)->postJson('/macro/export/count', ['table' => 'from_jnts'])->assertOk()->assertJson(['count' => 1]);
        // Its own cache key: not the list cached for likha above.
        $this->assertSame([self::I], $this->actingAs($other)->get('/macro/export?table=macro_output')->assertOk()->viewData('distinctPages'));
        $csv = $this->actingAs($other)->post('/macro/export/download', ['table' => 'from_jnts', 'columns' => ['waybill_number']])->assertOk()->streamedContent();
        $this->assertStringContainsString('WB-I', $csv);
        $this->assertStringNotContainsString('WB-L', $csv);
    }

    public function test_S_368b_4_one_company_counts_every_row(): void
    {
        DB::table('page_settings')->where('provider', 'site')->delete();
        \Tests\Feature\Company\ActiveCompanies::onlyDefault(); // spec 368c D6: one active company
        \App\Support\Company::flush();
        $this->actingAs($this->userOf('likha'))->getJson('/encoder/checker_1/ai-checker/count?date=2026-12-10')->assertOk()->assertJson(['count' => 2]);
        $this->actingAs($this->userOf('likha'))->postJson('/macro/export/count', ['table' => 'macro_output'])->assertOk()->assertJson(['count' => 2]);
    }
}
