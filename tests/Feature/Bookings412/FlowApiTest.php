<?php

namespace Tests\Feature\Bookings412;

use App\Models\Appointment;
use App\Models\AppointmentField;
use Illuminate\Testing\TestResponse;

/**
 * Spec 412 "Flow API": open-times (Get row), book (Insert row) and change (Update row) in the shapes TableApi reads,
 * behind the company's booking key; refusals as {error, reason}.
 */
class FlowApiTest extends BookingTestCase
{
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPage();
        $this->key = $this->key();
    }

    private function flowCall(string $method, string $what, array $body = [], ?string $key = null, string $q = ''): TestResponse
    {
        $headers = ['X-Booking-Key' => $key ?? $this->key, 'Accept' => 'application/json'];

        return $method === 'GET'
            ? $this->getJson('/api/bookings/flow/' . $what . $q, $headers)
            : $this->postJson('/api/bookings/flow/' . $what, $body, $headers);
    }

    private function bookBody(array $fields): array
    {
        return ['action' => 'insert', 'column' => 'id', 'value' => '', 'fields' => $fields + [
            'page' => self::PAGE, 'psid' => '7001', 'customer_name' => 'Isabel Mendoza', 'phone' => '0917 000 0000', 'service' => 'Cleaning', 'date' => '2026-12-16', 'time' => '10:00 AM',
        ]];
    }

    public function test_open_times_answers_one_row_that_echoes_the_lookup(): void
    {
        $q = 'luna dental | 2026-12-16 | cleaning | any';
        $r = $this->flowCall('GET', 'open-times', q: '?q=' . rawurlencode($q))->assertOk();
        $this->assertSame($q, $r->json('lookup'), 'Get row keeps the row whose lookup equals the value');
        $this->assertSame('Luna Dental', $r->json('page'));
        $this->assertSame('2026-12-16', $r->json('date'));
        $this->assertSame('Wednesday, Dec 16', $r->json('date_label'));
        $this->assertSame('Cleaning', $r->json('service'));
        $this->assertSame(24, $r->json('count'));
        $this->assertSame('9:00 AM', $r->json('first'));
        $this->assertStringStartsWith('9:00 AM, 9:15 AM, ', $r->json('times'));

        $this->flowCall('GET', 'open-times', q: '?q=' . rawurlencode('Luna Dental | 2026-12-19 | Cleaning'))->assertOk()->assertJson(['count' => 0, 'times' => '', 'first' => '']);
        $this->flowCall('GET', 'open-times', q: '?q=' . rawurlencode('Luna Dental | someday | Cleaning'))->assertStatus(422)->assertJson(['error' => 'invalid']);
        $this->flowCall('GET', 'open-times', q: '?q=' . rawurlencode('Luna Dental | 2026-12-16 | Massage'))->assertStatus(422)->assertJson(['error' => 'invalid']);
    }

    public function test_book_ok_saves_the_booking_with_its_custom_fields_as_rows(): void
    {
        $r = $this->flowCall('POST', 'book', $this->bookBody(['service' => 'Filling', 'date' => '2026-12-17', 'preferred_branch' => 'Makati', 'payment_method' => 'Cash', 'shoe_size' => '9']))->assertStatus(201);
        $r->assertJson(['result' => 'inserted', 'page' => 'Luna Dental', 'date' => '2026-12-17', 'time' => '10:00 AM', 'service' => 'Filling', 'staff' => 'Dr. Sofia Reyes', 'status' => 'pending']);
        $a = Appointment::findOrFail($r->json('id'));
        $this->assertSame('likha', $a->host_scope);
        $this->assertSame('luna dental', $a->page_key);
        $this->assertSame('5001', $a->page_id);
        $this->assertSame('2026-12-17 10:00:00', $a->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-17 10:30:00', $a->ends_at->format('Y-m-d H:i:s'));
        $this->assertSame('messenger', $a->source);
        $this->assertSame(['payment_method' => 'Cash', 'preferred_branch' => 'Makati'], AppointmentField::where('appointment_id', $a->id)->orderBy('key')->pluck('value', 'key')->all(),
            'only the service\'s own fields are kept');
        $this->assertSame('scheduled', $a->reminder_status);
        $this->assertSame('2026-12-16 10:00:00', $a->reminder_at->format('Y-m-d H:i:s'), 'one day before');

        // Booked inside the reminder time (tomorrow 10:00, a day ahead is now): no reminder, and why.
        $b = Appointment::findOrFail($this->flowCall('POST', 'book', $this->bookBody(['psid' => '7002']))->assertStatus(201)->json('id'));
        $this->assertSame('off', $b->reminder_status);
        $this->assertSame('booked inside the reminder time', $b->reminder_error);
    }

    public function test_book_refuses_a_taken_time_a_time_outside_hours_and_a_missing_required_field(): void
    {
        $this->flowCall('POST', 'book', $this->bookBody(['staff' => 'Dr. Sofia Reyes']))->assertStatus(201);
        $this->flowCall('POST', 'book', $this->bookBody(['staff' => 'Sofia Reyes', 'psid' => '7002']))
            ->assertStatus(409)->assertJson(['error' => 'taken', 'reason' => 'That time was just taken. Pick another time.']);
        // Without a staff member the other doctor gets it; a third is taken.
        $this->flowCall('POST', 'book', $this->bookBody(['psid' => '7002']))->assertStatus(201)->assertJson(['staff' => 'Dr. Carlo Lim']);
        $this->flowCall('POST', 'book', $this->bookBody(['psid' => '7003']))->assertStatus(409)->assertJson(['error' => 'taken']);

        $this->flowCall('POST', 'book', $this->bookBody(['time' => '12:15 PM']))->assertStatus(409)->assertJson(['error' => 'outside_hours']);
        $this->flowCall('POST', 'book', $this->bookBody(['date' => '2026-12-19']))->assertStatus(409)->assertJson(['error' => 'outside_hours']);
        $this->flowCall('POST', 'book', $this->bookBody(['time' => '11:30 AM']))->assertStatus(409)->assertJson(['error' => 'outside_hours'], '45 minutes do not fit before 12:00');

        $this->flowCall('POST', 'book', $this->bookBody(['service' => 'Filling', 'time' => '2:00 PM']))
            ->assertStatus(422)->assertJson(['error' => 'invalid', 'reason' => '"Preferred branch" is missing.']);
        $this->flowCall('POST', 'book', $this->bookBody(['customer_name' => '  ']))->assertStatus(422)->assertJson(['error' => 'invalid']);
        $this->assertSame(2, Appointment::count());
    }

    public function test_a_wrong_or_missing_key_is_refused_and_a_key_never_reaches_another_company(): void
    {
        $this->flowCall('POST', 'book', $this->bookBody([]), 'bk_wrong')->assertStatus(401)->assertJson(['error' => 'unauthorized']);
        $this->postJson('/api/bookings/flow/book', $this->bookBody([]))->assertStatus(401);
        $this->getJson('/api/bookings/flow/open-times?q=' . rawurlencode('Luna Dental | 2026-12-16 | Cleaning'))->assertStatus(401);
        // Bearer works too.
        $this->getJson('/api/bookings/flow/open-times?q=' . rawurlencode('Luna Dental | 2026-12-16 | Cleaning'), ['Authorization' => 'Bearer ' . $this->key])->assertOk();

        // Incepxion's key cannot book on Likha's page.
        $this->appointmentsCompany('incepxion');
        $theirs = $this->key('incepxion');
        $this->flowCall('POST', 'book', $this->bookBody([]), $theirs)->assertStatus(422)->assertJson(['reason' => 'Page: not a page of this company.']);
        // An Orders company's key does nothing.
        \App\Support\BusinessType::set('likha', 'orders');
        $this->flowCall('POST', 'book', $this->bookBody([]))->assertStatus(422)->assertJson(['error' => 'off']);
        $this->assertSame(0, Appointment::count());
    }

    public function test_change_reschedules_cancels_to_free_the_time_and_confirms(): void
    {
        $id = $this->flowCall('POST', 'book', $this->bookBody(['staff' => 'Sofia Reyes']))->json('id');

        $this->flowCall('POST', 'change', ['column' => 'id', 'value' => (string) $id, 'fields' => ['page' => self::PAGE, 'action' => 'confirm']])
            ->assertOk()->assertJson(['result' => 'updated', 'status' => 'confirmed']);

        // By psid: the customer's next booking.
        $this->flowCall('POST', 'change', ['column' => 'psid', 'value' => '7001', 'fields' => ['page' => self::PAGE, 'action' => 'reschedule', 'date' => 'Dec 17', 'time' => '2:00 PM']])
            ->assertOk()->assertJson(['date' => '2026-12-17', 'time' => '2:00 PM', 'staff' => 'Dr. Sofia Reyes']);
        $a = Appointment::findOrFail($id);
        $this->assertSame('2026-12-16 14:00:00', $a->reminder_at->format('Y-m-d H:i:s'), 'the reminder moved with it');
        // The old time is free again.
        $this->flowCall('POST', 'book', $this->bookBody(['staff' => 'Sofia Reyes', 'psid' => '7009']))->assertStatus(201);

        $this->flowCall('POST', 'change', ['column' => 'id', 'value' => (string) $id, 'fields' => ['page' => self::PAGE, 'action' => 'cancel', 'reason' => 'Out of town']])
            ->assertOk()->assertJson(['status' => 'cancelled']);
        $a->refresh();
        $this->assertNull($a->slot_hold);
        $this->assertSame('off', $a->reminder_status);
        $this->assertSame('Out of town', $a->cancel_reason);
        $this->flowCall('POST', 'book', $this->bookBody(['staff' => 'Sofia Reyes', 'psid' => '7010', 'date' => '2026-12-17', 'time' => '2:00 PM']))->assertStatus(201);

        $this->flowCall('POST', 'change', ['column' => 'psid', 'value' => '9999', 'fields' => ['page' => self::PAGE, 'action' => 'cancel']])->assertStatus(404);
        $this->flowCall('POST', 'change', ['column' => 'id', 'value' => (string) $id, 'fields' => ['page' => self::PAGE, 'action' => 'explode']])->assertStatus(422);
    }

    public function test_calls_are_limited_per_page(): void
    {
        for ($i = 0; $i < \App\Http\Controllers\BookingFlowApiController::READS_PER_PAGE; $i++) {
            $this->flowCall('GET', 'open-times', q: '?q=' . rawurlencode('Luna Dental | 2026-12-16 | Cleaning'))->assertOk();
        }
        $this->flowCall('GET', 'open-times', q: '?q=' . rawurlencode('Luna Dental | 2026-12-16 | Cleaning'))->assertStatus(422)->assertJsonFragment(['reason' => 'Too many booking calls for this page. Try again in a minute.']);
    }
}
