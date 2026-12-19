<?php

namespace Tests\Feature\Bookings448;

use App\Models\Appointment;

require_once __DIR__ . '/Bot448TestCase.php';

/**
 * Spec 448 stories 1 and 2, Block time: the bot's POST blocks makes the block the site's POST /bookings/blocks makes
 * (201 with the desk's card) and refuses what the site refuses, with the same status and JSON.
 */
class BotBlock448Test extends Bot448TestCase
{
    public function test_a_block_through_the_api_is_the_sites_block(): void
    {
        $r = $this->bot('POST', '/blocks', $this->ceo, ['page' => self::PAGE, 'date' => self::DAY, 'staff' => $this->reyes->id, 'start' => '14:00', 'end' => '15:00', 'reason' => 'Seminar']);
        $r->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
        $card = $r->json('booking');
        $this->assertSame(['block', 'blocked', '2:00 PM', '3:00 PM', 'Seminar', 'Dr. Sofia Reyes'],
            [$card['kind'], $card['status'], $card['time'], $card['ends_time'], $card['notes'], $card['staff']['label']]);
        $this->assertSame($this->card($card['id']), $card, 'the card the day panel shows');
        $this->assertSame([null, 'block'], [Appointment::findOrFail($card['id'])->service_id, Appointment::findOrFail($card['id'])->source]);

        // The web's block of the other staff member at the same time: the same card but for its id, staff and version.
        $web = $this->block(['staff' => $this->lim->id, 'start' => '14:00', 'end' => '15:00', 'reason' => 'Seminar'])->assertCreated()->json('booking');
        $strip = fn (array $c) => array_diff_key($c, array_flip(['id', 'staff', 'version', 'history', 'actions']));
        $this->assertSame($strip($web), $strip($card));

        $whole = $this->bot('POST', '/blocks', $this->ceo, ['page' => self::PAGE, 'date' => '2026-12-17', 'staff' => $this->reyes->id, 'whole_day' => true])->assertCreated()->json('booking');
        $this->assertSame($this->card($whole['id'], '2026-12-17'), $whole);
    }

    public function test_the_same_refusals_as_the_site(): void
    {
        $this->book(['date' => self::DAY, 'time' => '10:00 AM', 'staff' => 'Sofia Reyes']);
        $cases = [
            ['staff' => $this->reyes->id, 'start' => '10:00', 'end' => '11:00'],          // over a booking: 409 taken
            ['staff' => $this->reyes->id, 'start' => '15:00', 'end' => '14:00'],          // end before start
            ['staff' => 999999, 'start' => '15:00', 'end' => '16:00'],                    // not a staff member of the page
            ['start' => '15:00', 'end' => '16:00'],                                       // no staff
            ['staff' => $this->reyes->id, 'start' => 'soon', 'end' => '16:00'],
            ['staff' => $this->reyes->id, 'start' => '15:00', 'end' => '16:00', 'page' => 'No Such Page'],
        ];
        $statuses = [];
        foreach ($cases as $in) {
            $body = $in + ['page' => self::PAGE, 'date' => self::DAY];
            $w = $this->actingAs($this->ceo)->postJson('/bookings/blocks', $body);
            $b = $this->bot('POST', '/blocks', $this->ceo, $body);
            $this->assertSame([$w->status(), $w->json()], [$b->status(), $b->json()], json_encode($in));
            $statuses[] = $b->status();
        }
        $this->assertSame(409, $statuses[0]);
        $this->assertSame('taken', $this->bot('POST', '/blocks', $this->ceo, $cases[0] + ['page' => self::PAGE, 'date' => self::DAY])->json('error'));
        $this->assertSame(404, $statuses[5]);
        foreach ($statuses as $s) $this->assertGreaterThanOrEqual(400, $s);
        $this->assertSame(0, Appointment::where('source', Appointment::BLOCK)->count(), 'nothing blocked');
    }

    public function test_a_broken_body_is_refused_before_anything_is_written(): void
    {
        $this->api('POST', 'bookings/blocks', '[1,2]', $this->ceo)->assertStatus(422)->assertJsonPath('error', 'invalid');
        $this->assertSame(0, Appointment::count());
    }
}
