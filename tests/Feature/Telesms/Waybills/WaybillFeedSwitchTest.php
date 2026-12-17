<?php

namespace Tests\Feature\Telesms\Waybills;

use App\Services\Telesms\WaybillFeed;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/WaybillFeedTestCase.php';

/** S-422.3: the per-company switch, off by default, on the TeleSMS page with the feed's last send, today's rows and last error. */
class WaybillFeedSwitchTest extends WaybillFeedTestCase
{
    public function test_S_422_3_off_by_default_and_the_page_shows_the_switch_off(): void
    {
        $this->assertFalse(WaybillFeed::enabled());
        $this->signIn();

        $res = $this->get('/order-encode/telesms')->assertOk();
        $res->assertSee('Send J&amp;T waybills to TeleSMS', false)->assertSee('Off')->assertSee('Turn on');
        $this->assertFalse($res->viewData('waybills')['enabled']);
    }

    public function test_S_422_3_turning_it_on_the_first_time_starts_60_days_back_and_the_page_shows_the_last_send_rows_today_and_last_error(): void
    {
        $this->jnt('WB-61D', '2026-10-17 09:00:00');   // 61 days back: not copied
        $this->jnt('WB-59D', '2026-10-19 09:00:00');   // 59 days back: copied
        $this->signIn();

        $this->post('/order-encode/telesms/waybills', ['on' => '1'])->assertRedirect('/order-encode/telesms')
            ->assertSessionHas('status', 'J&T waybills will be sent to TeleSMS from the next run (every 5 minutes).');
        $this->assertTrue(WaybillFeed::enabled());
        $this->assertSame(['2026-10-18 10:00:00', 0], [$this->state()['cursor_at'], $this->state()['cursor_id']]);

        $this->sendRun();
        $this->assertSame(['WB-59D'], $this->sentWaybills());

        $this->travel(5)->minutes();
        $this->jnt('WB-NEW', '2026-12-17 10:01:00');
        $this->answers = [[503, []]];
        $this->sendRun();

        $res = $this->get('/order-encode/telesms')->assertOk();
        $w = $res->viewData('waybills');
        $this->assertTrue($w['enabled']);
        $this->assertSame('2026-12-17 10:00', $w['last_ok_at']);
        $this->assertSame(1, $w['sent_today']);
        $this->assertSame(503, $w['last_error']['status']);
        $res->assertSee('On')->assertSee('Turn off')->assertSee('Last successful send')->assertSee('2026-12-17 10:00')
            ->assertSee('Rows sent today')->assertSee('Last error')->assertSee('HTTP 503');

        // A new day starts the count again.
        $this->travel(1)->days();
        $this->assertSame(0, $this->get('/order-encode/telesms')->viewData('waybills')['sent_today']);
    }

    public function test_S_422_3_turning_it_off_stops_the_sends_and_on_again_keeps_the_cursor(): void
    {
        $this->signIn();
        $this->post('/order-encode/telesms/waybills', ['on' => '1']);
        $this->jnt('WB-1', '2026-12-10 08:00:00');
        $this->sendRun();
        $cursor = $this->state()['cursor_id'];

        $this->post('/order-encode/telesms/waybills', ['on' => '0'])->assertSessionHas('status', 'J&T waybills are no longer sent to TeleSMS.');
        $this->assertFalse(WaybillFeed::enabled());
        $this->jnt('WB-2', '2026-12-10 08:00:00');
        $this->seen = [];
        $this->sendRun();
        $this->assertSame([], $this->posts());

        $this->post('/order-encode/telesms/waybills', ['on' => '1']);
        $this->assertSame($cursor, $this->state()['cursor_id'], 'on again: from where it stopped, not 60 days back');
        $this->sendRun();
        $this->assertSame(['WB-2'], $this->sentWaybills());
    }

    public function test_S_422_3_the_start_is_a_config_value(): void
    {
        config(['telesms.waybill_feed.start_days' => 7]);
        $this->turnOn();
        $this->assertSame('2026-12-10 10:00:00', $this->state()['cursor_at']);
    }

    public function test_S_422_3_only_a_ceo_or_owner_sees_or_changes_the_switch(): void
    {
        $this->signIn('likha', 'Encoder');
        $this->get('/order-encode/telesms')->assertNotFound();
        $this->post('/order-encode/telesms/waybills', ['on' => '1'])->assertNotFound();
        $this->assertFalse(WaybillFeed::enabled());
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', '%telesms_waybills%')->count());
    }
}
