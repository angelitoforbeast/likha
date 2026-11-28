<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\SendOrderToTelesms;
use App\Models\MacroOutput;
use App\Services\PageSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/** Spec 314: ang switch kada page sa page settings grid, at ang page ng mga padala (/order-encode/telesms) na may Resend. */
class TelesmsPageTest extends TelesmsTestCase
{
    /** Isang order na may estado na ang padala (walang job), sa araw na $day; $side: ang mga column ng macro_output_telesms. */
    private function sent(string $state, string $day = '2026-10-23', array $side = []): int
    {
        $id = (int) DB::table('macro_output')->insertGetId(['TIMESTAMP' => '10:15 ' . date('d-m-Y', strtotime($day)), 'ts_date' => $day, 'PAGE' => self::PAGE,
            'FULL NAME' => 'Ana Cruz', 'PHONE NUMBER' => '9171234567', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('macro_output_telesms')->insert($side + ['macro_output_id' => $id, 'state' => $state, 'ts_date' => $day, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** @return array<int, string> ang mga estado, ayon sa order */
    private function states(): array
    {
        return DB::table('macro_output_telesms')->orderBy('macro_output_id')->pluck('state')->all();
    }

    public function test_s_314_4_1_the_grid_sets_telesms_order_calls_on_or_off_per_page_validated_and_logged(): void
    {
        $ceo = $this->user();
        $this->actingAs($ceo);
        $cell = fn (string $page, string $value, string $key = 'order_calls') => $this->postJson('/chatblast/page-settings/cell', ['page_name' => $page, 'provider' => 'telesms', 'key' => $key, 'value' => $value]);

        $cell('Page Dos', 'on')->assertOk()->assertJsonPath('cell.value', 'on')->assertJsonPath('cell.by', 'CEO User')->assertJsonPath('cell.at', '2026-10-23 10:20');
        $this->assertSame('on', app(PageSettings::class)->get('Page Dos', 'telesms', 'order_calls'));

        $cell('Page Dos', 'maybe')->assertStatus(422)->assertJsonPath('error', 'telesms.order_calls is on or off.');
        $cell('Page Dos', 'on', 'calls')->assertStatus(422)->assertJsonPath('error', 'telesms takes only: order_calls.');
        $this->assertSame('on', app(PageSettings::class)->get('Page Dos', 'telesms', 'order_calls'));

        $this->travel(5)->minutes();
        $cell('Page Dos', 'off')->assertOk()->assertJsonPath('cell.value', 'off');
        $history = $this->getJson('/chatblast/page-settings/history?page_name=Page%20Dos&provider=telesms&key=order_calls')->assertOk()->json('history');
        $this->assertSame(['on', 'CEO User', '2026-10-23 10:20', '2026-10-23 10:25'], [$history[0]['value'], $history[0]['by'], $history[0]['at'], $history[0]['replaced_at']]);

        // Ang column ay laging nasa grid (para mapunan kahit walang laman pa).
        $columns = $this->get('/chatblast/page-settings')->assertOk()->viewData('grid')['columns'];
        $this->assertSame('TeleSMS order calls', collect($columns)->firstWhere('key', 'telesms.order_calls')['label']);
    }

    public function test_s_314_4_2_the_page_shows_per_day_counts_by_reason_and_the_failed_and_given_up_orders(): void
    {
        $this->actingAs($this->user());
        foreach (['sent', 'sent', 'skipped:invalid_phone', 'skipped:cannot_proceed', 'skipped:invalid_phone', 'failed:422:customer_phone', 'gave_up', 'queued'] as $s) $this->sent($s);
        $this->sent('sent', '2026-10-22');
        $failed = DB::table('macro_output_telesms')->where('state', 'failed:422:customer_phone')->value('macro_output_id');
        $gaveUp = DB::table('macro_output_telesms')->where('state', 'gave_up')->value('macro_output_id');
        $this->sent('sent', '2026-09-01'); // labas sa 14 na araw

        $res = $this->get('/order-encode/telesms')->assertOk();

        $this->assertSame([
            ['day' => '2026-10-23', 'sent' => 2, 'skipped' => ['skipped: cannot proceed' => 1, 'skipped: invalid phone' => 2], 'failed' => ['422' => 1], 'gave_up' => 1, 'waiting' => 1],
            ['day' => '2026-10-22', 'sent' => 1, 'skipped' => [], 'failed' => [], 'gave_up' => 0, 'waiting' => 0],
        ], $res->viewData('byDay'));
        $this->assertSame([(int) $gaveUp, (int) $failed], $res->viewData('rows')->pluck('id')->all());
        $this->assertSame(['gave up', 'failed: 422 (customer_phone)'], $res->viewData('rows')->pluck('state')->all());
        $res->assertSee('likha-mo-' . $failed)->assertSee('skipped: invalid phone: 2')->assertSee('HTTP 422: 1')->assertSee('Resend')->assertSee('Sending since 2026-01-01 00:00');
    }

    public function test_s_314_4_2_resend_queues_a_failed_or_given_up_order_again_and_refuses_one_that_is_not(): void
    {
        $this->actingAs($this->user());
        $failed = $this->sent('failed:422:customer_phone');
        $gaveUp = $this->sent('gave_up', '2026-10-20'); // 3 araw na: ang Resend ay sinadya, hindi tinitingnan ang 24 oras
        $sent = $this->sent('sent');

        $this->post('/order-encode/telesms/' . $failed . '/resend')->assertRedirect('/order-encode/telesms')->assertSessionHas('status', 'Order likha-mo-' . $failed . ' was queued to send again.');
        $this->post('/order-encode/telesms/' . $gaveUp . '/resend')->assertRedirect('/order-encode/telesms')->assertSessionHas('status');
        $this->post('/order-encode/telesms/' . $sent . '/resend')->assertRedirect('/order-encode/telesms')->assertSessionHas('status', 'Order likha-mo-' . $sent . ' is not failed or given up any more.');

        Queue::assertPushed(SendOrderToTelesms::class, 2);
        $this->assertSame(['queued', 'queued', 'sent'], $this->states());
        $this->sendJobs();
        $this->assertSame(['sent', 'sent', 'sent'], $this->states());
        $this->assertCount(2, $this->posts());
        $this->assertSame('2026-10-20T10:15:00+08:00', $this->posts()[1]->data()['ordered_at']);
    }

    public function test_s_314_4_2_a_stuck_queued_order_shows_and_can_be_resent(): void
    {
        $this->actingAs($this->user());
        $id = $this->sent('queued', '2026-10-23', ['created_at' => now()->subHours(8), 'updated_at' => now()->subHours(8)]);
        $fresh = $this->sent('queued'); // bago pa: naghihintay pa ng job, hindi stuck

        $rows = $this->get('/order-encode/telesms')->assertOk()->viewData('rows');
        $this->assertSame([$id], $rows->pluck('id')->all());
        $this->assertSame('stuck (queued, never answered)', $rows[0]['state']);

        $this->post('/order-encode/telesms/' . $id . '/resend')->assertSessionHas('status');
        // Kare-resend lang: hindi na stuck habang buhay ang bagong job (ang ikalawang click ay walang ikalawang job).
        $this->assertSame([], $this->get('/order-encode/telesms')->viewData('rows')->all());
        $this->post('/order-encode/telesms/' . $id . '/resend')->assertSessionHas('status', 'Order likha-mo-' . $id . ' is not failed or given up any more.');
        $this->post('/order-encode/telesms/' . $fresh . '/resend')->assertSessionHas('status', 'Order likha-mo-' . $fresh . ' is not failed or given up any more.');
        Queue::assertPushed(SendOrderToTelesms::class, 1);
        $this->sendJobs();
        $this->assertSame('sent', $this->states()[0]);
    }

    public function test_s_314_4_2_only_the_ceo_sees_the_page(): void
    {
        $this->actingAs($this->user('Encoder', 'encoder@example.test'));
        $this->get('/order-encode/telesms')->assertNotFound();
        $this->post('/order-encode/telesms/1/resend')->assertNotFound();

        auth()->logout();
        $this->get('/order-encode/telesms')->assertRedirect();
    }
}
