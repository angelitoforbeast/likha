<?php

namespace Tests\Feature\Bookings444;

require_once __DIR__ . '/Desk444TestCase.php';

/**
 * Spec 444: the desk page carries Block time next to Add booking, the setup page the Buffer column and the Clinic rules
 * section; the desk's open times answer in 15-minute starts for the duration asked.
 */
class DeskScreensTest extends Desk444TestCase
{
    public function test_the_desk_has_block_time_and_the_setup_has_buffer_and_clinic_rules(): void
    {
        $html = $this->actingAs($this->ceo)->get('/bookings?page=Luna%20Dental')->assertOk()->getContent();
        $this->assertStringContainsString('id="bk-block"', $html);
        $this->assertStringContainsString('Block time', $html);
        $this->assertStringContainsString('id="bk-add"', $html);

        $setup = $this->actingAs($this->ceo)->get('/bookings/setup?page=Luna%20Dental')->assertOk()->getContent();
        $this->assertStringContainsString('>Buffer</th>', $setup);
        $this->assertStringContainsString('id="bks-rules"', $setup);
        $this->assertStringContainsString('Clinic rules', $setup);
        $this->assertStringContainsString('Pending holds for (hours)', $setup);
    }

    public function test_the_desk_open_times_are_15_minute_starts_for_the_duration_asked(): void
    {
        $r = $this->actingAs($this->ceo)->getJson('/bookings/data/open-times?' . http_build_query(['page' => self::PAGE, 'date' => self::DAY,
            'service' => $this->cleaning->id, 'staff' => $this->reyes->id, 'duration_min' => 120]))->assertOk();
        $values = array_column($r->json('times'), 'value');
        $this->assertSame(['09:00', '09:15', '09:30', '09:45', '10:00', '13:00'], array_slice($values, 0, 6), 'a 2-hour visit fits only where it ends by 12:00 or 17:00');
        $this->assertContains('15:00', $values);
        $this->assertNotContains('15:15', $values, 'would end after 17:00');
    }
}
