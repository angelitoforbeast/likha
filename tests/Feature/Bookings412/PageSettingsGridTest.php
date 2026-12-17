<?php

namespace Tests\Feature\Bookings412;

use App\Models\PageSetting;
use App\Services\PageSettings;
use App\Services\PageSettingsGrid;
use App\Support\BusinessType;
use App\Support\Company;
use Tests\Feature\Chatblast\ChatblastTestCase;

/**
 * Spec 412 amendment 412-2: the Page settings grid of an Appointments company: no order columns, the booking columns per
 * page (checked as /bookings/setup checks them); an Orders company's grid as before.
 */
class PageSettingsGridTest extends ChatblastTestCase
{
    private const PAGE = 'Luna Dental';

    protected function setUp(): void
    {
        parent::setUp();
        $s = app(PageSettings::class);
        foreach ([['botcake', 'page_id', '5001'], ['botcake', 'flow.shipping', '111'], ['botcake', 'flow.broadcast', '222'], ['chatbot', 'price', '1299'],
            ['chatbot', 'prompt_1', 'You are a friendly receptionist.'], ['order_encode', 'mode', 'shadow'], ['telesms', 'order_calls', 'on'], ['booking', 'slot_step', '30']] as [$p, $k, $v]) {
            $s->set(self::PAGE, $p, $k, $v, false, null, true);
        }
    }

    private function keys(): array
    {
        return array_column(app(PageSettingsGrid::class)->build()['columns'], 'group', 'key');
    }

    public function test_an_orders_company_keeps_its_grid(): void
    {
        $grid = app(PageSettingsGrid::class)->build();
        $this->assertArrayNotHasKey('business_type', $grid, 'the grid data of an Orders company is as before');
        $keys = array_column($grid['columns'], 'key');
        foreach (['botcake.flow.shipping', 'botcake.template.shipping', 'botcake.field.message', 'botcake.test_psid', 'telesms.order_calls', 'chatbot.price', 'order_encode.mode'] as $k) {
            $this->assertContains($k, $keys);
        }
        $this->assertSame([], array_values(array_filter($keys, fn ($k) => str_starts_with($k, 'booking.'))), 'no booking columns');
    }

    public function test_an_appointments_company_sees_booking_columns_and_no_order_columns(): void
    {
        BusinessType::set(Company::default(), 'appointments');
        $grid = app(PageSettingsGrid::class)->build();
        $this->assertSame('appointments', $grid['business_type']);
        $keys = $this->keys();
        foreach (['botcake.flow.shipping', 'botcake.flow.on_delivery', 'botcake.flow.in_transit', 'botcake.template.shipping', 'botcake.field.message', 'botcake.test_psid',
            'botcake.test_ok', 'telesms.order_calls', 'chatbot.price', 'order_encode.mode'] as $k) {
            $this->assertArrayNotHasKey($k, $keys, $k . ' is for orders');
        }
        foreach (['botcake.page_id', 'botcake.token', 'forbeast.token', 'botcake.flow.broadcast', 'chatbot.prompt_1'] as $k) $this->assertArrayHasKey($k, $keys, $k . ' stays');
        $this->assertSame(['booking.enabled', 'booking.slot_step', 'booking.horizon_days', 'booking.min_notice_min', 'booking.reminder_lead_min'],
            array_keys(array_filter($keys, fn ($g) => $g === 'booking')));
        $row = collect($grid['rows'])->firstWhere('name', self::PAGE);
        $this->assertSame('30', $row['cells']['booking.slot_step']['value']);

        $this->actingAs($this->user())->get('/chatblast/page-settings')->assertOk()->assertSee("initial.business_type === 'appointments'", false);
    }

    public function test_a_booking_cell_is_checked_as_the_setup_checks_it(): void
    {
        BusinessType::set(Company::default(), 'appointments');
        $this->actingAs($this->user());
        $cell = fn (string $key, string $value) => $this->postJson('/chatblast/page-settings/cell', ['page_name' => self::PAGE, 'provider' => 'booking', 'key' => $key, 'value' => $value]);

        $cell('slot_step', '7')->assertStatus(422)->assertJsonPath('error', 'Slot step: one of 5, 10, 15, 20, 30, 45, 60 minutes.');
        $cell('slot_step', '20')->assertOk();
        $cell('horizon_days', '0')->assertStatus(422);
        $cell('enabled', 'maybe')->assertStatus(422);
        $cell('enabled', 'no')->assertOk();
        $cell('api_key', 'bk_x')->assertStatus(422);
        $this->assertSame('off', PageSetting::where('page_name', self::PAGE)->where('provider', 'booking')->where('key', 'enabled')->where('active', true)->value('value'));
        $this->assertSame(20, app(\App\Services\Bookings\BookingSettings::class)->of(self::PAGE)['slot_step']);
        $this->assertFalse(app(\App\Services\Bookings\BookingSettings::class)->of(self::PAGE)['enabled']);
    }
}
