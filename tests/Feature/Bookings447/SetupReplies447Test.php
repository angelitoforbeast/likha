<?php

namespace Tests\Feature\Bookings447;

use App\Services\Bookings\BookingSettings;

require_once __DIR__ . '/Reply447TestCase.php';

/** Spec 447: Booking setup's Messenger replies (Taglish, po) and the 4 hours page reminder. */
class SetupReplies447Test extends Reply447TestCase
{
    public function test_447_setup_shows_and_saves_the_messenger_reply_texts(): void
    {
        $setup = $this->actingAs($this->ceo)->getJson('/bookings/data/setup?page=Luna%20Dental')->assertOk();
        $this->assertSame(BookingSettings::REPLY_LABELS, $setup->json('reply_labels'));
        $this->assertContains('options', $setup->json('reply_placeholders'));
        $this->assertSame('4 hours before', $setup->json('leads.240'));
        foreach (array_keys(BookingSettings::REPLY_LABELS) as $k) $this->assertStringContainsString('po', $setup->json('settings.' . $k), $k . ' is Taglish with po');

        $this->actingAs($this->ceo)->putJson('/bookings/setup/settings', ['page' => self::PAGE, 'reply_confirm_text' => 'Salamat po, {contact}! Kita-kits po sa {date}, {time}.',
            'reminder_lead_min' => 240])->assertOk()->assertJsonPath('settings.reply_confirm_text', 'Salamat po, {contact}! Kita-kits po sa {date}, {time}.')
            ->assertJsonPath('settings.reminder_lead_min', 240);
        $this->actingAs($this->ceo)->putJson('/bookings/setup/settings', ['page' => self::PAGE, 'reminder_ask_text' => 'Pili po: {options}'])->assertStatus(422)
            ->assertJsonPath('message', 'Question after the reminder can use only {name}, {contact}, {service}, {staff}, {date}, {time}.');
        $this->actingAs($this->ceo)->putJson('/bookings/setup/settings', ['page' => self::PAGE, 'reply_offer_text' => ''])->assertStatus(422)
            ->assertJsonPath('message', 'Answer to Reschedule (open times): 1 to 600 characters.');
    }

    public function test_447_the_saved_confirm_text_is_what_the_customer_gets(): void
    {
        $this->settings(['reply_confirm_text' => 'Salamat po, {contact}! Kita-kits po sa {date}, {time}.']);
        $a = $this->messenger('2026-12-17', '2:00 PM', '7001', 'Miguel Mendoza', 'Isabel Mendoza');
        $this->at('2026-12-16 14:00');
        $this->remind();
        $this->assertTrue($this->tap('BKR:' . $a->id . ':yes'));
        $this->assertSame('Salamat po, Isabel Mendoza! Kita-kits po sa Thursday, Dec 17, 2:00 PM.', $this->last()['text']);
    }
}
