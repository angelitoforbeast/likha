<?php

namespace Tests\Feature\Company\Slice368bB;

require_once __DIR__ . '/SliceBTestCase.php';

use App\Support\Company;
use Illuminate\Support\Facades\DB;

/** Spec 368b slice B: order tally, sales declaration and the night run screens keep to the user's company. */
class ReportScreensTest extends SliceBTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    public function test_S_368b_1_order_tally_counts_only_the_users_company(): void
    {
        foreach ([self::L, self::I, self::I] as $page) {
            DB::table('likha_orders')->insert(['date' => '2026-12-10', 'page_name' => $page, 'name' => 'Ana']);
            $this->order($page, ['fb_name' => 'Ana']);
        }
        $res = $this->actingAs($this->userOf('likha'))->get('/orders/tally')->assertOk();
        $this->assertSame(['likha_orders' => 1, 'macro_output' => 1], $res->viewData('totals'));
        $this->assertSame([self::L], $res->viewData('combined')->pluck('page_name')->unique()->values()->all());

        $res = $this->actingAs($this->userOf('incepxion'))->get('/orders/tally/2026-12-10')->assertOk();
        $this->assertSame([self::I], collect($res->viewData('results'))->pluck('page_name')->unique()->values()->all());
        $this->assertCount(2, $res->viewData('results'));
    }

    public function test_S_368b_1_sales_declaration_uses_only_the_senders_of_the_users_company(): void
    {
        DB::table('page_sender_mappings')->insert([['PAGE' => self::L, 'SENDER_NAME' => 'Sender L'], ['PAGE' => self::I, 'SENDER_NAME' => 'Sender I']]);
        Company::flush();
        foreach (['Sender L' => [100, 'WB-L'], 'Sender I' => [250, 'WB-I']] as $sender => [$cod, $wb]) {
            DB::table('from_jnts')->insert(['waybill_number' => $wb, 'sender' => $sender, 'status' => 'Delivered', 'item_name' => 'GLOW', 'cod' => $cod, 'submission_time' => '2026-12-05 10:00:00',
                'host_scope' => $sender === 'Sender I' ? 'incepxion' : null]); // spec 368c amendment 1: the row's company
        }
        $res = $this->actingAs($this->userOf('incepxion'))->get('/jnt/sales-declaration?month=2026-12')->assertOk();
        $this->assertEquals(250, $res->viewData('monthTotal'));
        $this->assertSame(1, $res->viewData('monthCount'));

        $json = $this->actingAs($this->userOf('likha'))->postJson('/jnt/sales-declaration/filter', ['month' => '2026-12'])->assertOk()->json();
        $this->assertSame(['Sender L'], $json['senders']);
    }

    public function test_S_368b_1_night_rows_show_only_the_users_company(): void
    {
        // Spec 368c (#6): a night step belongs to one company (host_scope); its rows are still filtered by page.
        $step = DB::table('night_run_steps')->insertGetId(['night_date' => '2026-12-11', 'kind' => 'astra', 'state' => 'finished', 'trigger' => 'schedule', 'host_scope' => 'incepxion']);
        foreach ([$this->order(self::L), $this->order(self::I)] as $id) {
            DB::table('night_astra_rows')->insert(['step_id' => $step, 'macro_output_id' => $id, 'state' => 'done']);
        }
        $rows = $this->actingAs($this->userOf('incepxion'))->getJson("/encoder/checker_1/ai-checker/night/{$step}/rows")->assertOk()->json('rows');
        $this->assertSame([self::I], array_column($rows, 'page'));
        $this->actingAs($this->userOf('likha'))->getJson("/encoder/checker_1/ai-checker/night/{$step}/rows")->assertNotFound();
    }

    public function test_S_368b_3_night_settings_are_saved_for_the_users_company(): void
    {
        DB::table('app_settings')->insert(['key' => 'night_astra_time', 'value' => '01:00']);
        $form = ['night_astra_enabled' => '1', 'night_import_time_1' => '00:10', 'night_import_time_2' => '00:40',
            'night_astra_time' => '02:30', 'night_astra_stop_time' => '05:00', 'night_astra_max_rows' => 300];
        $this->actingAs($this->userOf('incepxion'))->post('/encoder/checker_1/settings/night', $form)->assertRedirect();

        $this->assertSame('01:00', DB::table('app_settings')->where('key', 'night_astra_time')->value('value'));
        $this->assertSame('02:30', DB::table('app_settings')->where('key', 'company.incepxion.night_astra_time')->value('value'));
        $this->assertSame('1', DB::table('app_settings')->where('key', 'company.incepxion.night_astra_enabled')->value('value'));
        $this->assertSame('02:30', Company::as('incepxion', fn () => \App\Support\NightRunSettings::read()['night_astra_time']));
        $this->assertSame('01:00', Company::as('likha', fn () => \App\Support\NightRunSettings::read()['night_astra_time']));
    }
}
