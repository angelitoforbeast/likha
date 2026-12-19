<?php

namespace Tests\Feature\Bookings446;

require_once __DIR__ . '/Views446TestCase.php';

/**
 * Spec 446 story 4: the List view: search (patient, contact, ID, field values), filters by date range (at most 93 days),
 * staff, service, status and source, sorted by start time either way, the result count, Clear, and a click opens the card.
 */
class ListViewTest extends Views446TestCase
{
    private array $b = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->b['isabel'] = $this->book(['date' => self::DAY, 'time' => '10:00 AM', 'staff' => 'Sofia Reyes'])->id;
        $this->b['marco'] = $this->book(['date' => '2026-12-17', 'time' => '1:00 PM', 'psid' => '7002', 'customer_name' => 'Marco Diaz', 'service' => 'Filling', 'staff' => 'Carlo Lim',
            'fields' => ['preferred_branch' => 'Makati', 'payment_method' => 'GCash']])->id;
        $this->b['paolo'] = $this->create(['date' => '2026-12-18', 'staff' => $this->lim->id, 'time' => '09:00', 'customer_name' => 'Paolo Cruz', 'source' => 'phone'])->assertCreated()->json('booking.id');
        $this->b['jan'] = $this->book(['date' => '2027-01-05', 'time' => '9:00 AM', 'psid' => '7003', 'customer_name' => 'Ana Cruz'])->id;
    }

    private function rows(array $q = []): array
    {
        return $this->read('list', $q + ['from' => '2026-12-15', 'to' => '2027-01-31'])->assertOk()->json();
    }

    public function test_the_default_range_starts_today_and_the_count_is_given(): void
    {
        $r = $this->read('list')->assertOk()->json();
        $this->assertSame(['2026-12-15', '2027-01-14'], [$r['from'], $r['to']]);
        $this->assertSame([$this->b['isabel'], $this->b['marco'], $this->b['paolo'], $this->b['jan']], self::ids($r['cards']));
        $this->assertSame([4, 4], [$r['total'], $r['shown']]);
        $this->assertSame(array_keys($this->card($this->b['isabel'])), array_keys($r['cards'][0]), 'the 444 card, so a click opens it');
    }

    public function test_search_finds_the_patient_the_contact_the_id_and_field_values(): void
    {
        $this->assertSame([$this->b['marco']], self::ids($this->rows(['q' => 'marco'])['cards']));
        $this->assertSame([$this->b['marco']], self::ids($this->rows(['q' => 'gcash'])['cards']), 'a field value');
        $this->assertSame([$this->b['paolo'], $this->b['jan']], self::ids($this->rows(['q' => 'CRUZ'])['cards']));
        $this->assertSame([$this->b['isabel']], self::ids($this->rows(['q' => (string) $this->b['isabel']])['cards']), 'the ID');
        // The contact: a Messenger booking for someone else is found by the chat person's name.
        $other = $this->book(['date' => self::DAY, 'time' => '2:00 PM', 'psid' => '7010', 'customer_name' => 'Lola Nena']);
        $this->field($other->id, 'contact_name', 'Rosa Santos');
        $this->assertSame([$other->id], self::ids($this->rows(['q' => 'rosa'])['cards']));
        $none = $this->rows(['q' => 'nobody here']);
        $this->assertSame([0, []], [$none['total'], $none['cards']]);
        // Search text is plain text: % and _ are not wildcards.
        $this->assertSame(0, $this->rows(['q' => '%'])['total']);
        $this->assertSame(0, $this->rows(['q' => '_'])['total']);
    }

    public function test_filters_by_staff_service_status_source_and_dates(): void
    {
        $this->assertSame([$this->b['marco'], $this->b['paolo']], self::ids($this->rows(['staff' => $this->lim->id])['cards']));
        $this->assertSame([$this->b['marco']], self::ids($this->rows(['service' => $this->filling->id])['cards']));
        $this->assertSame([$this->b['paolo']], self::ids($this->rows(['source' => 'phone'])['cards']));
        $this->change($this->b['isabel'], ['action' => 'status', 'status' => 'confirmed'])->assertOk();
        $this->assertSame([$this->b['isabel'], $this->b['paolo']], self::ids($this->rows(['status' => 'confirmed'])['cards']), 'a desk booking is confirmed');
        $this->assertSame([$this->b['marco'], $this->b['jan']], self::ids($this->rows(['status' => 'pending'])['cards']));
        $this->assertSame([$this->b['marco'], $this->b['paolo']], self::ids($this->rows(['from' => '2026-12-17', 'to' => '2026-12-18'])['cards']));
        $this->assertSame([$this->b['marco']], self::ids($this->rows(['staff' => $this->lim->id, 'service' => $this->filling->id, 'q' => 'makati'])['cards']));
        // A filter value that is not one of the lists is refused, never put in a query.
        $this->read('list', ['status' => "x' OR 1=1"])->assertStatus(422);
        $this->read('list', ['source' => 'robot'])->assertStatus(422);
        $this->read('list', ['staff' => 'abc'])->assertStatus(422);
    }

    public function test_sorted_by_start_time_either_way(): void
    {
        $asc = self::ids($this->rows()['cards']);
        $this->assertSame([$this->b['isabel'], $this->b['marco'], $this->b['paolo'], $this->b['jan']], $asc);
        $this->assertSame(array_reverse($asc), self::ids($this->rows(['sort' => 'desc'])['cards']));
    }

    public function test_the_range_is_at_most_93_days_and_must_be_dates(): void
    {
        $this->read('list', ['from' => '2026-12-01', 'to' => '2027-03-03'])->assertOk(); // 93 days
        $this->read('list', ['from' => '2026-12-01', 'to' => '2027-03-04'])->assertStatus(422)->assertJsonPath('message', 'Dates: at most 93 days at a time.');
        $this->read('list', ['from' => '2026-12-10', 'to' => '2026-12-01'])->assertStatus(422)->assertJsonPath('message', 'Dates: the end is before the start.');
        $this->read('list', ['from' => '2026-02-30'])->assertStatus(422);
    }

    public function test_cancelled_bookings_and_blocks_are_listed_unblocked_ones_are_not(): void
    {
        $this->change($this->b['isabel'], ['action' => 'cancel'])->assertOk();
        $block = $this->block(['staff' => $this->reyes->id, 'start' => '15:00', 'end' => '16:00', 'reason' => 'Lunch'])->assertCreated()->json('booking.id');
        $gone = $this->block(['staff' => $this->reyes->id, 'start' => '16:00', 'end' => '17:00'])->assertCreated()->json('booking.id');
        $this->change($gone, ['action' => 'unblock'])->assertOk();
        $ids = self::ids($this->rows()['cards']);
        $this->assertContains($this->b['isabel'], $ids);
        $this->assertContains($block, $ids);
        $this->assertNotContains($gone, $ids);
        $this->assertSame([$block], self::ids($this->rows(['source' => 'block'])['cards']));
    }

    public function test_the_page_has_the_search_filters_sort_count_clear_and_opens_the_card(): void
    {
        $html = $this->screen();
        foreach (['bkv-l-q', 'bkv-l-from', 'bkv-l-to', 'bkv-l-staff', 'bkv-l-service', 'bkv-l-status', 'bkv-l-source', 'bkv-l-sort', 'bkv-l-count', 'bkv-l-clear'] as $id) {
            $this->assertStringContainsString('id="' . $id . '"', $html);
        }
        $this->assertStringContainsString("'/bookings/data/list?'", $html);
        $this->assertStringContainsString('openCard(b)', $html);
        // Text only: the views' script never writes HTML from data.
        $script = substr($html, strpos($html, 'Spec 446: the desk views'));
        $this->assertStringNotContainsString('innerHTML', $script);
        $this->assertStringNotContainsString('insertAdjacentHTML', $script);
    }
}
