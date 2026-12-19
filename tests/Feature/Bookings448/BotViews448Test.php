<?php

namespace Tests\Feature\Bookings448;

require_once __DIR__ . '/Bot448TestCase.php';

/**
 * Spec 448 stories 1 and 2, the views: the bot's GET schedule, list, attention and slots answer exactly what the site's
 * /bookings/data/{schedule,list,attention,slots} answer (status and JSON, refusals included) for the same person.
 */
class BotViews448Test extends Bot448TestCase
{
    private array $b = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->b['isabel'] = $this->book(['date' => self::DAY, 'time' => '10:00 AM', 'staff' => 'Sofia Reyes'])->id;
        $this->b['marco'] = $this->book(['date' => '2026-12-17', 'time' => '1:00 PM', 'psid' => '7002', 'customer_name' => 'Marco Diaz', 'service' => 'Filling', 'staff' => 'Carlo Lim',
            'fields' => ['preferred_branch' => 'Makati', 'payment_method' => 'GCash']])->id;
        $this->b['paolo'] = $this->create(['date' => '2026-12-18', 'staff' => $this->lim->id, 'time' => '09:00', 'customer_name' => 'Paolo Cruz', 'source' => 'phone'])->assertCreated()->json('booking.id');
        $this->b['block'] = $this->block(['staff' => $this->reyes->id, 'start' => '15:00', 'end' => '16:00', 'reason' => 'Seminar'])->assertCreated()->json('booking.id');
    }

    public function test_schedule_is_the_day_views_data(): void
    {
        $day = $this->sameRead('/bookings/data/schedule', '/schedule', ['page' => self::PAGE, 'date' => self::DAY])->assertOk()->json();
        $this->assertSame([$this->b['isabel'], $this->b['block']], self::ids($day['cards']));
        $this->assertNotEmpty($day['columns']);
        $this->sameRead('/bookings/data/schedule', '/schedule', ['page' => self::PAGE, 'date' => '2026-12-17']);
        $this->sameRead('/bookings/data/schedule', '/schedule', ['page' => self::PAGE]);
        $this->sameRead('/bookings/data/schedule', '/schedule', ['page' => self::PAGE, 'date' => 'soon']);
    }

    public function test_list_with_the_same_filters_search_sort_and_93_day_cap(): void
    {
        $all = $this->sameRead('/bookings/data/list', '/list', ['page' => self::PAGE])->assertOk()->json();
        $this->assertSame([$this->b['isabel'], $this->b['block'], $this->b['marco'], $this->b['paolo']], self::ids($all['cards']));
        foreach ([['q' => 'gcash'], ['staff' => $this->lim->id], ['service' => $this->filling->id], ['source' => 'phone'], ['source' => 'block'], ['status' => 'pending'],
            ['sort' => 'desc'], ['from' => '2026-12-17', 'to' => '2026-12-18'], ['staff' => $this->lim->id, 'q' => 'makati']] as $q) {
            $this->sameRead('/bookings/data/list', '/list', $q + ['page' => self::PAGE])->assertOk();
        }
        $this->assertSame([$this->b['marco']], self::ids($this->sameRead('/bookings/data/list', '/list', ['page' => self::PAGE, 'q' => 'gcash'])->json('cards')));
        $this->sameRead('/bookings/data/list', '/list', ['page' => self::PAGE, 'from' => '2026-12-01', 'to' => '2027-03-03'])->assertOk();
        $this->sameRead('/bookings/data/list', '/list', ['page' => self::PAGE, 'from' => '2026-12-01', 'to' => '2027-03-04'])
            ->assertStatus(422)->assertJsonPath('error', 'invalid')->assertJsonPath('message', 'Dates: at most 93 days at a time.');
        $this->sameRead('/bookings/data/list', '/list', ['page' => self::PAGE, 'from' => '2026-12-10', 'to' => '2026-12-01'])->assertStatus(422);
        $this->sameRead('/bookings/data/list', '/list', ['page' => self::PAGE, 'status' => "x' OR 1=1"])->assertStatus(422);
        $this->sameRead('/bookings/data/list', '/list', ['page' => self::PAGE, 'staff' => 'abc'])->assertStatus(422);
    }

    public function test_attention_counts_and_lists(): void
    {
        $this->set($this->b['marco'], ['clash' => true]);
        $this->set($this->b['isabel'], ['reminder_status' => 'failed']);
        $a = $this->sameRead('/bookings/data/attention', '/attention', ['page' => self::PAGE])->assertOk()->json();
        $this->assertGreaterThanOrEqual(2, $a['total']);
    }

    public function test_slots_with_the_next_open_date_within_31_days(): void
    {
        $s = $this->sameRead('/bookings/data/slots', '/slots', ['page' => self::PAGE, 'date' => self::DAY, 'service' => $this->cleaning->id, 'staff' => $this->reyes->id])->assertOk()->json();
        $this->assertSame('09:00', $s['morning'][0]['value']);
        $this->sameRead('/bookings/data/slots', '/slots', ['page' => self::PAGE, 'date' => self::DAY, 'service' => 'Cleaning'])->assertOk();

        $this->settings(['closed_dates' => [self::DAY, '2026-12-17']]);
        $closed = $this->sameRead('/bookings/data/slots', '/slots', ['page' => self::PAGE, 'date' => self::DAY, 'service' => $this->cleaning->id, 'staff' => $this->reyes->id])->json();
        $this->assertSame('2026-12-18', $closed['next']['date']);

        \App\Support\Company::as('likha', fn () => app(\App\Services\Bookings\BookingSetup::class)->saveHours('likha', $this->lim, ['weekly' => []], true)); // Dr. Lim's bookings get marked
        $none = $this->sameRead('/bookings/data/slots', '/slots', ['page' => self::PAGE, 'date' => '2026-12-18', 'service' => $this->cleaning->id, 'staff' => $this->lim->id])->json();
        $this->assertNull($none['next']);

        $this->sameRead('/bookings/data/slots', '/slots', ['page' => self::PAGE, 'date' => self::DAY, 'service' => 999999])->assertStatus(422);
        $this->sameRead('/bookings/data/slots', '/slots', ['page' => self::PAGE, 'date' => self::DAY, 'service' => $this->cleaning->id, 'staff' => 999999])->assertStatus(422);
        $this->sameRead('/bookings/data/slots', '/slots', ['page' => self::PAGE, 'date' => 'soon', 'service' => $this->cleaning->id])->assertStatus(422);
    }

    public function test_the_api_answers_are_not_cached(): void
    {
        $this->bot('GET', '/list?page=Luna%20Dental', $this->ceo)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    }
}
