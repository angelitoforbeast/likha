<?php

namespace Tests\Feature\Bookings447;

require_once __DIR__ . '/Reply447TestCase.php';

/**
 * Spec 447 story 1: the reminder is set per booking (1 day before by default, 2 days, 4 hours, 2 hours, 1 hour, or a
 * custom date and time in Manila) on the card and in Edit; the card shows the recipient (the chat contact), the due time
 * in Manila and the status with its reason. Walk-in, phone and blocks have no Messenger reminder ("No Messenger chat").
 */
class ReminderPreset447Test extends Reply447TestCase
{
    public function test_447_1_each_preset_sets_the_due_time_in_manila_and_the_default_is_one_day_before(): void
    {
        $a = $this->messenger('2026-12-17', '2:00 PM', '7001', 'Lorna Santos', 'Ana Santos');
        $r = $this->card($a->id, '2026-12-17')['reminder'];
        $this->assertSame([true, 'Ana Santos', 'Ana Santos', 'default', '1 day before (page default)', 'scheduled', 'Scheduled', '2026-12-16 14:00'],
            [$r['messenger'], $r['recipient'], $r['to'], $r['preset'], $r['preset_label'], $r['status'], $r['status_label'], $r['at']]);
        $this->assertSame('Dec 16, 2026 · 2:00 PM (Manila)', $r['due_label']);
        $this->assertSame(['1d', '2d', '4h', '2h', '1h', 'custom'], array_column($r['presets'], 'value'));
        $this->assertSame(['1 day before', '2 days before', '4 hours before', '2 hours before', '1 hour before', 'Custom date and time'], array_column($r['presets'], 'label'));
        $this->assertTrue($r['can_edit']);
        $this->assertNull($this->field($a->id, 'reminder_preset'), 'no row until a preset is picked');

        foreach (['2d' => '2026-12-15 14:00', '4h' => '2026-12-17 10:00', '2h' => '2026-12-17 12:00', '1h' => '2026-12-17 13:00', '1d' => '2026-12-16 14:00'] as $p => $at) {
            $r = $this->change($a->id, ['action' => 'reminder', 'reminder_preset' => $p])->assertOk()->json('booking.reminder');
            $this->assertSame([$p, 'scheduled', $at], [$r['preset'], $r['status'], $r['at']], $p);
            $this->assertSame($p, $this->field($a->id, 'reminder_preset'), 'an appointment_fields row');
        }
        $r = $this->change($a->id, ['action' => 'reminder', 'reminder_preset' => 'custom', 'reminder_at' => '2026-12-16 18:30'])->assertOk()->json('booking.reminder');
        $this->assertSame(['custom', 'Custom date and time', 'scheduled', '2026-12-16 18:30', 'Dec 16, 2026 · 6:30 PM (Manila)'], [$r['preset'], $r['preset_label'], $r['status'], $r['at'], $r['due_label']]);

        // Refused: a custom time missing, after the booking or in the past; a preset that is not one of the list.
        $this->change($a->id, ['action' => 'reminder', 'reminder_preset' => 'custom'])->assertStatus(422);
        $this->change($a->id, ['action' => 'reminder', 'reminder_preset' => 'custom', 'reminder_at' => '2026-12-17 15:00'])->assertStatus(422);
        $this->change($a->id, ['action' => 'reminder', 'reminder_preset' => 'custom', 'reminder_at' => '2026-12-15 09:00'])->assertStatus(422);
        $this->change($a->id, ['action' => 'reminder', 'reminder_preset' => '3h'])->assertStatus(422)->assertJsonPath('message', 'Reminder: 1 day, 2 days, 4 hours, 2 hours or 1 hour before, or a custom date and time.');
        $this->assertSame('2026-12-16 18:30', $this->a($a->id)->reminder_at->format('Y-m-d H:i'), 'a refusal changes nothing');

        // Off, then on again with a preset.
        $this->change($a->id, ['action' => 'reminder', 'reminder_off' => true])->assertOk()->assertJsonPath('booking.reminder.status', 'off');
        $this->change($a->id, ['action' => 'reminder', 'reminder_preset' => '1h'])->assertOk()->assertJsonPath('booking.reminder.status', 'scheduled')
            ->assertJsonPath('booking.reminder.at', '2026-12-17 13:00');

        $labels = array_column($this->card($a->id, '2026-12-17')['history'], 'action_label');
        $this->assertContains('Reminder changed', $labels);
    }

    public function test_447_1_edit_sets_the_preset_and_a_move_recomputes_its_due_time(): void
    {
        $a = $this->messenger('2026-12-17', '2:00 PM');
        $this->change($a->id, ['action' => 'edit', 'version' => $this->version($a->id), 'reminder_preset' => '2h'])->assertOk()
            ->assertJsonPath('booking.reminder.preset', '2h')->assertJsonPath('booking.reminder.at', '2026-12-17 12:00');

        // Moved: the same preset, the new time.
        $this->change($a->id, ['action' => 'edit', 'version' => $this->version($a->id), 'date' => '2026-12-18', 'time' => '09:00'])->assertOk()
            ->assertJsonPath('booking.reminder.preset', '2h')->assertJsonPath('booking.reminder.at', '2026-12-18 07:00')->assertJsonPath('booking.reminder.status', 'scheduled');

        // A custom time is kept while it is before the booking; a move to before it skips it with the reason.
        $this->change($a->id, ['action' => 'edit', 'version' => $this->version($a->id), 'reminder_preset' => 'custom', 'reminder_at' => '2026-12-17 20:00'])->assertOk()
            ->assertJsonPath('booking.reminder.at', '2026-12-17 20:00');
        $r = $this->change($a->id, ['action' => 'edit', 'version' => $this->version($a->id), 'date' => '2026-12-17', 'time' => '09:00'])->assertOk()->json('booking.reminder');
        $this->assertSame(['skipped', 'Skipped', 'The custom time is not before the booking. Pick a new one.'], [$r['status'], $r['status_label'], $r['reason']]);

        // The edit refuses a preset for a booking with no chat and a wrong preset, saving nothing.
        $this->change($a->id, ['action' => 'edit', 'version' => $this->version($a->id), 'customer_name' => 'Renamed', 'reminder_preset' => 'soon'])->assertStatus(422);
        $this->assertSame('Isabel Mendoza', $this->a($a->id)->customer_name);
    }

    public function test_447_1_walk_in_phone_and_blocks_have_no_messenger_chat(): void
    {
        $walk = $this->create(['time' => '09:00', 'staff' => $this->reyes->id])->assertCreated()->json('booking');
        $phone = $this->create(['time' => '10:00', 'staff' => $this->reyes->id, 'source' => 'phone', 'customer_name' => 'Phone Rhea'])->assertCreated()->json('booking');
        $block = $this->block(['staff' => $this->lim->id, 'start' => '12:00', 'end' => '13:00'])->assertCreated()->json('booking');
        foreach ([$walk, $phone, $block] as $card) {
            $r = $card['reminder'];
            $this->assertSame([false, 'off', 'No Messenger chat', false], [$r['messenger'], $r['status'], $r['status_label'], $r['can_edit']], $card['source']);
        }
        $this->change($walk['id'], ['action' => 'reminder', 'reminder_preset' => '2h'])->assertStatus(422)->assertJsonPath('message', 'This booking has no Messenger chat to remind.');
        $this->change($phone['id'], ['action' => 'edit', 'version' => $phone['version'], 'reminder_preset' => '1h'])->assertStatus(422);
    }

    public function test_447_1_the_card_shows_a_failed_reminder_with_its_reason(): void
    {
        $a = $this->messenger('2026-12-17', '2:00 PM');
        $this->failWith = 'Outside the 24-hour window';
        $this->at('2026-12-16 14:01:00');
        $this->remind();
        $r = $this->card($a->id, '2026-12-17')['reminder'];
        $this->assertSame(['failed', 'Failed', 'Outside the 24-hour window'], [$r['status'], $r['status_label'], $r['reason']]);
        $this->assertNull($this->field($a->id, 'reply_status'), 'not sent: no reply is awaited');
    }
}
