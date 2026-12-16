<?php

namespace Tests\Feature\Jnt;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 357: the default range of /jnt_rts (JR1), the longest range it reads at once (JR3) and dates it can't read.
 */
class RtsRangeTest extends RtsTestCase
{
    private function fromJntQueries(string $url): array
    {
        return array_values(array_filter(
            $this->queriesOf(fn () => $this->get($url)->assertOk()),
            fn ($q) => str_contains($q, 'from_jnts') && !str_contains($q, 'sqlite_master') && !str_contains($q, 'pragma')
        ));
    }

    // ---------------------------------------------------------------- JR1

    public function test_JR1_H_no_dates_shows_this_month_up_to_today(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'Asia/Manila'));
        $this->row('2026-11-30 23:59:59', 'Last Month', 'A', '1', 'Delivered');
        $this->row('2026-12-01 00:00:00', 'This Month', 'B', '1', 'Delivered');
        $this->row('2026-12-17 21:00:00', 'Today', 'C', '1', 'RTS');

        $res = $this->get('/jnt_rts')->assertOk();

        $res->assertViewHas('from', '2026-12-01');
        $res->assertViewHas('to', '2026-12-17');
        $this->assertSame(['This Month', 'Today'], collect($res->viewData('results'))->pluck('sender')->sort()->values()->all());
        $res->assertSee('name="from" id="from" value="2026-12-01"', false);
        $res->assertSee('name="to"   id="to"   value="2026-12-17"', false);
    }

    public function test_JR1_E_on_the_first_of_the_month_the_range_is_that_day_in_manila(): void
    {
        // 17:30 UTC on Nov 30 is already Dec 1 in Manila.
        Carbon::setTestNow(Carbon::parse('2026-11-30 17:30:00', 'UTC'));
        $this->row('2026-11-30 12:00:00', 'Yesterday', 'A', '1', 'Delivered');
        $this->row('2026-12-01 00:10:00', 'First', 'B', '1', 'Delivered');

        $res = $this->get('/jnt_rts')->assertOk();

        $res->assertViewHas('from', '2026-12-01');
        $res->assertViewHas('to', '2026-12-01');
        $this->assertSame(['First'], collect($res->viewData('results'))->pluck('sender')->all());
    }

    public function test_JR1_one_date_given_keeps_the_default_for_the_other(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'Asia/Manila'));

        $this->get('/jnt_rts?from=2026-11-20')->assertOk()->assertViewHas('from', '2026-11-20')->assertViewHas('to', '2026-12-17');
        $this->get('/jnt_rts?to=2026-12-10')->assertOk()->assertViewHas('from', '2026-12-01')->assertViewHas('to', '2026-12-10');
    }

    // ---------------------------------------------------------------- JR3

    public function test_JR3_a_range_over_93_days_reads_nothing_and_says_so(): void
    {
        $this->row('2026-03-01 10:00:00', 'Shop', 'A', '1', 'Delivered');

        // 2026-01-01 .. 2026-04-04 is 94 days, both ends counted.
        $queries = $this->fromJntQueries('/jnt_rts?from=2026-01-01&to=2026-04-04');
        $this->assertSame([], $queries, 'no from_jnts query for a range over the limit');

        $res = $this->get('/jnt_rts?from=2026-01-01&to=2026-04-04')->assertOk();
        $res->assertViewHas('from', '2026-01-01');
        $res->assertViewHas('to', '2026-04-04');
        $this->assertSame([], $res->viewData('results'));
        $res->assertSee('That range is 94 days. Pick at most 93 days (about 3 months).');
        $res->assertSee('name="from" id="from" value="2026-01-01"', false);
    }

    public function test_JR3_a_whole_year_is_refused_the_same_way(): void
    {
        $this->assertSame([], $this->fromJntQueries('/jnt_rts?from=2025-12-01&to=2026-11-30'));
        $this->get('/jnt_rts?from=2025-12-01&to=2026-11-30')->assertOk()->assertSee('That range is 365 days.');
    }

    public function test_JR3_exactly_93_days_runs(): void
    {
        $this->row('2026-03-01 10:00:00', 'Shop', 'A', '1', 'Delivered');

        // 2026-01-01 .. 2026-04-03 is 93 days.
        $res = $this->get('/jnt_rts?from=2026-01-01&to=2026-04-03')->assertOk();
        $this->assertSame(['Shop'], collect($res->viewData('results'))->pluck('sender')->all());
        $res->assertDontSee('Pick at most');
        // Spec 409: one statement (the totals and the item list come from its groups).
        $this->assertCount(1, $this->fromJntQueries('/jnt_rts?from=2026-01-01&to=2026-04-03'));
    }

    public function test_a_reversed_range_is_unchanged_an_empty_table(): void
    {
        $this->row('2026-11-10 10:00:00', 'Shop', 'A', '1', 'Delivered');

        $res = $this->get('/jnt_rts?from=2026-11-30&to=2026-11-01')->assertOk();
        $this->assertSame([], collect($res->viewData('results'))->all());
        $res->assertDontSee('Pick at most');
    }

    // ---------------------------------------------------------------- bad input

    public static function badDates(): array
    {
        return [
            'text'            => ['from=abc&to=2026-11-30'],
            'no such day'     => ['from=2026-02-30&to=2026-03-05'],
            'bad to'          => ['from=2026-11-01&to=2026-13-01'],
            'array'           => ['from[]=2026-11-01&to=2026-11-30'],
            'script'          => ['from=%3Cscript%3Ealert(1)%3C%2Fscript%3E&to=2026-11-30'],
            'relative words'  => ['from=next+monday&to=2026-11-30'],
        ];
    }

    #[DataProvider('badDates')]
    public function test_a_date_it_cannot_read_falls_back_to_this_month_with_a_note($query): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'Asia/Manila'));
        $this->row('2026-12-05 10:00:00', 'This Month', 'A', '1', 'Delivered');

        $res = $this->get('/jnt_rts?' . $query)->assertOk();

        $res->assertViewHas('from', '2026-12-01');
        $res->assertViewHas('to', '2026-12-17');
        $this->assertSame(['This Month'], collect($res->viewData('results'))->pluck('sender')->all());
        $res->assertSee("Couldn't read that date, so this shows this month.");
        $res->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_a_guest_is_sent_to_log_in(): void
    {
        auth()->logout();
        $this->get('/jnt_rts')->assertRedirect();
    }
}
