<?php

namespace Tests\Feature\Bookings444;

use App\Models\Appointment;
use App\Services\Bookings\BookingError;
use App\Services\Bookings\BookingSetup;
use App\Support\Company;

/**
 * Spec 444 story 11 (only people who see the page's bookings change them; another company never sees or changes a
 * record) and story 12, handoff test 2 (the chat and the desk take the last slot at the same time: one is saved, the
 * other gets "That time was just taken" with other options; no duplicate on retry).
 */
class AccessAndHandoff2Test extends Desk444TestCase
{
    public function test_only_people_who_see_the_pages_bookings_change_them(): void
    {
        $a = $this->book(['date' => self::DAY, 'time' => '10:00 AM']);
        $block = $this->block(['staff' => $this->reyes->id, 'start' => '14:00', 'end' => '15:00'])->json('booking.id');
        $staff = $this->person('likha', 'Marketing');
        $this->change($a->id, ['action' => 'status', 'status' => 'arrived'], $staff)->assertOk();
        $this->navDenies('Marketing');
        $this->change($a->id, ['action' => 'status', 'status' => 'confirmed'], $staff)->assertForbidden();
        $this->change($a->id, ['action' => 'edit', 'customer_name' => 'X'], $staff)->assertForbidden();
        $this->block(['staff' => $this->reyes->id, 'start' => '15:00', 'end' => '16:00'], $staff)->assertForbidden();
        $this->create(['staff' => $this->reyes->id, 'time' => '09:00'], $staff)->assertForbidden();

        // Another company: its CEO never sees or changes Likha's rows, bookings or blocks.
        $this->appointmentsCompany('incepxion');
        $this->fbPage('Other Clinic', '6001', 'incepxion');
        $theirs = $this->person('incepxion', 'CEO');
        foreach ([[$a->id, ['action' => 'edit', 'customer_name' => 'X']], [$a->id, ['action' => 'cancel']], [$a->id, ['action' => 'status', 'status' => 'done']], [$block, ['action' => 'unblock']]] as [$id, $in]) {
            $this->change($id, $in, $theirs)->assertNotFound();
        }
        $this->block(['staff' => $this->reyes->id, 'start' => '15:00', 'end' => '16:00'], $theirs)->assertNotFound();
        $this->actingAs($theirs)->getJson('/bookings/data/day?page=Luna%20Dental&date=' . self::DAY)->assertNotFound();
        $this->assertSame(['arrived', 'Isabel Mendoza', 1], [$this->a($a->id)->status, $this->a($a->id)->customer_name, $this->a($a->id)->slot_hold], 'nothing changed');
        $this->assertSame('blocked', $this->a($block)->status);
    }

    public function test_handoff_2_the_chat_and_the_desk_take_the_last_slot_at_the_same_time(): void
    {
        // Wednesday has two times for a cleaning: Dr. Sofia at 9:00 and 3:00 PM; Dr. Lim is off.
        Company::as('likha', function () {
            $setup = app(BookingSetup::class);
            $setup->saveHours('likha', $this->reyes, ['dates' => [['date' => self::DAY, 'ranges' => [['start' => '09:00', 'end' => '09:45'], ['start' => '15:00', 'end' => '15:45']]]]], false);
            $setup->saveHours('likha', $this->lim, ['dates' => [['date' => self::DAY, 'off' => true]]], false);
        });
        $this->assertSame(['09:00', '15:00'], $this->open());

        // The chat saves first; the desk's submit of the same time gets the refusal and the other option.
        $chat = $this->book(['date' => self::DAY, 'time' => '9:00 AM']);
        $r = $this->create(['time' => '09:00', 'request_key' => 'desk-submit-0001'])->assertStatus(409)
            ->assertJsonPath('error', 'taken')->assertJsonPath('message', 'That time was just taken. Pick another time.');
        $this->assertSame(['15:00'], array_column($r->json('options'), 'value'));
        $this->create(['time' => '09:00', 'request_key' => 'desk-submit-0001'])->assertStatus(409); // the retry: still one booking
        $this->assertSame([$chat->id], Appointment::where('slot_hold', 1)->pluck('id')->all());

        // The desk saves first at 3:00 PM; its retry returns the same booking; the chat gets the refusal.
        $desk = $this->create(['time' => '15:00', 'request_key' => 'desk-submit-0002'])->assertCreated()->json('booking.id');
        $this->assertSame($desk, $this->create(['time' => '15:00', 'request_key' => 'desk-submit-0002'])->assertCreated()->json('booking.id'));
        try {
            $this->book(['date' => self::DAY, 'time' => '3:00 PM', 'psid' => '7002']);
            $this->fail('the chat took a taken time');
        } catch (BookingError $e) {
            $this->assertSame(['taken', 'That time was just taken. Pick another time.'], [$e->errorCode, $e->getMessage()]);
        }
        $this->assertSame(2, Appointment::where('slot_hold', 1)->count());
        $this->assertSame([], $this->open());
    }
}
