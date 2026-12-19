<?php

namespace Tests\Feature\Bookings412;

use App\Models\Appointment;
use App\Models\AppointmentField;
use App\Models\User;
use App\Services\Bookings\CalendarFields;
use App\Support\Company;
use Illuminate\Support\Facades\DB;

/**
 * Spec 445: /bookings/raw (Raw data, Calendar fields, Preview JSON), the booking card following the calendar fields, the
 * flagged records left off the calendar, and the rights (the person's pages, the person's company).
 */
class BookingRawData445Test extends BookingTestCase
{
    /** The reference handoff's page-4 sample, as given. */
    public const SAMPLE = <<<'JSON'
[{
    "booking_id": "B-101", "source": "Messenger",
    "contact_name": "Ana Santos", "conversation_id": "T-12",
    "entry_type": "booking", "duration_minutes": 45,
    "custom_fields": {
       "patient_name": "Lorna Santos", "patient_type": "Returning",
       "appointment_date": "2026-12-21", "appointment_time": "15:00",
       "service": "Dental cleaning", "dentist": "Dr. Sofia Reyes"
    }
}]
JSON;

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPage();
        $this->allowIp('likha', '203.0.113.9');
        $this->allowIp('incepxion', '203.0.113.9');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->ceo = $this->person('likha', 'CEO');
    }

    private function raw(string $query = '', ?User $as = null)
    {
        return $this->actingAs($as ?? $this->ceo)->get('/bookings/raw?page=Luna%20Dental' . $query);
    }

    private function fields(array $in, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->ceo)->post('/bookings/raw/fields', $in + ['page' => 'Luna Dental']);
    }

    private function previewJson(string $json, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->ceo)->post('/bookings/raw/preview', ['page' => 'Luna Dental', 'json' => $json]);
    }

    /** Isabel (Cleaning, Dec 16 10:00), Marco (Filling, Dec 17 1:00 PM, Makati / GCash) and Ana (Filling, Jan 5, Pasig). */
    private function three(): array
    {
        return [
            $this->book(['date' => '2026-12-16', 'time' => '10:00 AM', 'staff' => 'Sofia Reyes']),
            $this->book(['date' => '2026-12-17', 'time' => '1:00 PM', 'psid' => '7002', 'customer_name' => 'Marco Diaz', 'service' => 'Filling',
                'fields' => ['preferred_branch' => 'Makati', 'payment_method' => 'GCash']]),
            $this->book(['date' => '2027-01-05', 'time' => '9:00 AM', 'psid' => '7003', 'customer_name' => 'Ana Cruz', 'service' => 'Filling', 'fields' => ['preferred_branch' => 'Pasig']]),
        ];
    }

    private function fieldRows(): \Illuminate\Support\Collection
    {
        return DB::table('page_settings')->where('provider', CalendarFields::PROVIDER)->orderBy('id')->get();
    }

    // ---- story 1: Raw data ----

    public function test_raw_data_lists_this_months_records_with_every_field_key_as_a_column(): void
    {
        [$isabel, $marco] = $this->three();

        $html = $this->raw()->assertOk()->assertSee('Raw data')->getContent();
        foreach (['customer_name', 'date', 'time', 'service', 'staff', 'status', 'preferred_branch', 'payment_method', 'Preferred branch'] as $col) $this->assertStringContainsString($col, $html);
        $this->assertStringContainsString('Isabel Mendoza', $html);
        $this->assertStringContainsString('Marco Diaz', $html);
        $this->assertStringContainsString('Makati', $html);
        $this->assertStringContainsString('GCash', $html);
        $this->assertStringNotContainsString('Ana Cruz', $html, 'January is not in this month');
        $this->assertStringContainsString('2 records from 2026-12-01 to 2026-12-31', $html);
        $this->assertStringContainsString('Dr. Sofia Reyes', $html);

        $jan = $this->raw('&from=2027-01-01&to=2027-01-31')->assertOk()->getContent();
        $this->assertStringContainsString('Ana Cruz', $jan);
        $this->assertStringNotContainsString('Marco Diaz', $jan);
        $this->assertStringContainsString('Pasig', $jan);
    }

    public function test_a_valid_id_opens_its_card_on_the_calendar_date(): void
    {
        [$isabel, $marco] = $this->three();

        $html = $this->raw()->assertOk()->getContent();
        $this->assertStringContainsString('/bookings?page=Luna+Dental&amp;date=2026-12-17&amp;booking=' . $marco->id . '"', $html);
        // The calendar reads ?booking= and highlights that card (the partial, no change to the card code).
        $cal = $this->actingAs($this->ceo)->get('/bookings?page=Luna%20Dental&date=2026-12-17&booking=' . $marco->id)->assertOk()->getContent();
        $this->assertStringContainsString('bk-bcard-open', $cal);
        $this->assertStringContainsString("get('booking')", $cal);
        $this->assertStringContainsString('id="bk-raw"', $cal, 'the Raw data link of the bookings screen');
    }

    public function test_search_across_the_id_and_every_value_with_a_count_and_clear(): void
    {
        [$isabel, $marco, $ana] = $this->three();

        $html = $this->raw('&q=makati')->assertOk()->getContent();
        $this->assertStringContainsString('1 of 2 records match "makati"', $html);
        $this->assertStringContainsString('Marco Diaz', $html);
        $this->assertStringNotContainsString('Isabel Mendoza', $html);
        $this->assertStringContainsString('id="bkr-clear"', $html);

        $byId = $this->raw('&q=' . $isabel->id)->assertOk()->getContent();
        $this->assertStringContainsString('data-id="' . $isabel->id . '"', $byId);

        $none = $this->raw('&q=nobody-here')->assertOk()->getContent();
        $this->assertStringContainsString('0 of 2 records match', $none);
        $this->assertStringContainsString('No record matches.', $none);

        $this->assertStringNotContainsString('id="bkr-clear"', $this->raw()->getContent(), 'no Clear without a search');
        $xss = $this->raw('&q=' . rawurlencode('<b>x</b>'))->assertOk()->getContent();
        $this->assertStringNotContainsString('<b>x</b>', $xss, 'the search text is escaped');
    }

    public function test_blocks_show_with_their_kind(): void
    {
        [$isabel] = $this->three();
        $this->assertMatchesRegularExpression('/<td[^>]*>Booking<\/td>/', $this->raw()->getContent());

        // A block (spec 444: source "block", status "blocked", no service, no name): shown as a Block, no name needed.
        DB::table('appointments')->where('id', $isabel->id)->update(['source' => Appointment::BLOCK, 'status' => 'blocked', 'service_id' => null, 'customer_name' => '']);
        $html = $this->raw()->getContent();
        $this->assertMatchesRegularExpression('/<td[^>]*>Block<\/td>/', $html);
        $this->assertStringNotContainsString('No name', $html);
        // A block with no name is not a flagged record: it keeps its card on the day.
        $day = Company::as('likha', fn () => app(\App\Services\Bookings\BookingView::class)->day('likha', self::PAGE, '2026-12-16'));
        $this->assertSame(['block'], array_column($day['cards'], 'kind'));
    }

    // ---- story 2: Calendar fields ----

    public function test_calendar_fields_default_to_the_booking_columns_and_every_custom_field(): void
    {
        $this->three();
        $map = Company::as('likha', fn () => app(CalendarFields::class)->of(self::PAGE));
        $this->assertSame(['name' => 'customer_name', 'date' => 'date', 'time' => 'time', 'service' => 'service', 'staff' => 'staff', 'card' => null, 'saved' => false], $map);

        $html = $this->raw('&tab=fields')->assertOk()->assertSee('Calendar fields')->assertSee('Defaults')->getContent();
        $this->assertMatchesRegularExpression('/<select name="name"[^>]*>.*?<option value="customer_name"\s+selected/s', $html);
        $this->assertStringContainsString('value="preferred_branch" checked', $html);
        $this->assertStringContainsString('id="bkr-save"', $html);
        $this->assertStringContainsString('Card preview', $html);
    }

    public function test_save_keeps_rows_with_history_and_reset_turns_them_off(): void
    {
        $this->three();
        $this->fields(['action' => 'save', 'name' => 'customer_name', 'date' => 'date', 'time' => 'time', 'service' => 'service', 'staff' => 'none', 'card' => ['preferred_branch']])
            ->assertOk()->assertSee('Calendar fields saved.');
        $rows = $this->fieldRows()->where('active', true);
        $this->assertSame(['name' => 'customer_name', 'date' => 'date', 'time' => 'time', 'service' => 'service', 'staff' => 'none', 'card' => '["preferred_branch"]'],
            $rows->pluck('value', 'key')->all(), 'rows of the page store, provider booking_fields');
        $map = Company::as('likha', fn () => app(CalendarFields::class)->of(self::PAGE));
        $this->assertSame('', $map['staff']);
        $this->assertSame(['preferred_branch'], $map['card']);

        $this->fields(['action' => 'save', 'name' => 'customer_name', 'date' => 'date', 'time' => 'time', 'service' => 'service', 'staff' => 'staff', 'card' => ['payment_method']])->assertOk();
        $this->assertSame(1, $this->fieldRows()->where('key', 'card')->where('active', false)->count(), 'the old card row is kept as history');
        $this->assertSame('["payment_method"]', $this->fieldRows()->where('key', 'card')->where('active', true)->first()->value);

        $this->fields(['action' => 'reset'])->assertOk()->assertSee('back to the defaults');
        $this->assertSame(0, $this->fieldRows()->where('active', true)->count());
        $this->assertGreaterThan(0, $this->fieldRows()->count(), 'reset keeps the history rows');
        $this->assertFalse(Company::as('likha', fn () => app(CalendarFields::class)->of(self::PAGE))['saved']);
    }

    public function test_the_same_field_may_not_be_mapped_twice_and_the_required_ones_must_be_mapped(): void
    {
        $this->three();
        $this->fields(['action' => 'save', 'name' => 'preferred_branch', 'date' => 'date', 'time' => 'time', 'service' => 'preferred_branch', 'staff' => 'staff'])
            ->assertStatus(422)->assertSee('is already mapped to Patient name');
        $this->fields(['action' => 'save', 'name' => 'customer_name', 'date' => 'date', 'time' => 'date', 'service' => 'service', 'staff' => 'staff'])
            ->assertStatus(422)->assertSee('already mapped to Date');
        $this->fields(['action' => 'save', 'name' => 'none', 'date' => 'date', 'time' => 'time', 'service' => 'service', 'staff' => 'staff'])
            ->assertStatus(422)->assertSee('Patient name must be mapped to a field.');
        $this->fields(['action' => 'save', 'name' => 'customer_name', 'date' => 'date', 'time' => 'time', 'service' => 'service', 'staff' => 'staff', 'card' => ['not_a_field']])
            ->assertStatus(422)->assertSee('pick custom fields of this page');
        $this->fields(['action' => 'save', 'name' => 'preferred_branch', 'date' => 'date', 'time' => 'time', 'service' => 'service', 'staff' => 'staff', 'card' => ['preferred_branch']])
            ->assertStatus(422)->assertSee('cannot also be an extra card field');
        $this->assertSame(0, $this->fieldRows()->count(), 'nothing saved');
    }

    public function test_preview_shows_the_card_and_saves_nothing(): void
    {
        $this->three();
        $html = $this->fields(['action' => 'preview', 'name' => 'customer_name', 'date' => 'date', 'time' => 'time', 'service' => 'service', 'staff' => 'staff', 'card' => ['payment_method']])
            ->assertOk()->assertSee('Preview only: nothing is saved yet.')->getContent();
        $this->assertSame(0, $this->fieldRows()->count());
        $this->assertStringContainsString('Marco Diaz', $html, 'the richest booking of the range is the sample');
        $this->assertStringContainsString('GCash', $html);
        $this->assertStringNotContainsString('<b>Makati</b>', $html, 'preferred_branch is not picked');
    }

    public function test_only_the_ceo_and_the_owner_save_but_staff_may_preview(): void
    {
        $this->three();
        $staff = $this->person('likha', 'Marketing');
        $this->raw('&tab=fields', $staff)->assertOk()->assertDontSee('id="bkr-save"', false)->assertSee('Only the CEO and the Owner can save');
        $this->fields(['action' => 'save', 'name' => 'customer_name', 'date' => 'date', 'time' => 'time', 'card' => []], $staff)->assertForbidden();
        $this->fields(['action' => 'reset'], $staff)->assertForbidden();
        $this->fields(['action' => 'preview', 'name' => 'customer_name', 'date' => 'date', 'time' => 'time', 'card' => []], $staff)->assertOk();
        $this->assertSame(0, $this->fieldRows()->count());
    }

    public function test_the_page_settings_grid_does_not_write_the_calendar_fields(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(\App\Services\PageSettings::class)->set(self::PAGE, CalendarFields::PROVIDER, 'card', '[]');
    }

    // ---- story 3: the card ----

    public function test_the_card_shows_the_picked_fields_with_a_value_and_hides_blank_ones(): void
    {
        [, $marco] = $this->three();
        $blank = $this->book(['date' => '2026-12-17', 'time' => '2:00 PM', 'psid' => '7004', 'customer_name' => 'Bea Lopez', 'service' => 'Filling', 'fields' => ['preferred_branch' => 'Taguig']]);
        AppointmentField::create(['appointment_id' => $blank->id, 'key' => 'payment_method', 'value' => '   ']);
        $day = fn () => collect($this->actingAs($this->ceo)->getJson('/bookings/data/day?page=Luna%20Dental&date=2026-12-17')->assertOk()->json('cards'))->keyBy('id');

        $cards = $day();
        $this->assertSame(['preferred_branch', 'payment_method'], array_column($cards[$marco->id]['fields'], 'key'), 'default: every custom field with a value');
        $this->assertSame(['preferred_branch'], array_column($cards[$blank->id]['fields'], 'key'), 'a blank field is hidden');

        $this->fields(['action' => 'save', 'name' => 'customer_name', 'date' => 'date', 'time' => 'time', 'service' => 'service', 'staff' => 'staff', 'card' => ['payment_method']])->assertOk();
        $cards = $day();
        $this->assertSame([['key' => 'payment_method', 'label' => 'Payment method', 'value' => 'GCash']], $cards[$marco->id]['fields']);
        $this->assertSame([], $cards[$blank->id]['fields']);

        // Hidden fields keep their values: the rows stay and Raw data still shows them.
        $this->assertSame('Makati', AppointmentField::where('appointment_id', $marco->id)->where('key', 'preferred_branch')->value('value'));
        $this->assertStringContainsString('Makati', $this->raw()->getContent());
    }

    // ---- story 4: flags ----

    public function test_a_record_without_a_name_is_flagged_and_left_off_the_calendar(): void
    {
        [$isabel, $marco] = $this->three();
        DB::table('appointments')->where('id', $marco->id)->update(['customer_name' => '  ']);

        $html = $this->raw()->assertOk()->getContent();
        $this->assertStringContainsString('No name', $html);
        $this->assertStringContainsString('1 flagged', $html);
        $this->assertStringNotContainsString('booking=' . $marco->id . '"', $html, 'a flagged ID has no calendar link');
        $this->assertStringContainsString('booking=' . $isabel->id . '"', $html);

        $this->assertSame([], $this->actingAs($this->ceo)->getJson('/bookings/data/day?page=Luna%20Dental&date=2026-12-17')->assertOk()->json('cards'));
        $cal = $this->actingAs($this->ceo)->getJson('/bookings/data/calendar?page=Luna%20Dental&month=2026-12')->assertOk()->json();
        $this->assertSame(1, $cal['total']);
        $this->assertSame(['2026-12-16'], array_column($cal['days'], 'date'));
    }

    public function test_a_bad_date_or_time_of_the_mapped_fields_is_flagged_and_left_off_the_calendar(): void
    {
        [$isabel, $marco] = $this->three();
        foreach ([[$isabel, '2026-12-16', '10:00'], [$marco, '2026-13-45', '25:99']] as [$a, $d, $t]) {
            AppointmentField::create(['appointment_id' => $a->id, 'key' => 'visit_date', 'value' => $d]);
            AppointmentField::create(['appointment_id' => $a->id, 'key' => 'visit_time', 'value' => $t]);
        }
        $this->fields(['action' => 'save', 'name' => 'customer_name', 'date' => 'visit_date', 'time' => 'visit_time', 'service' => 'service', 'staff' => 'staff', 'card' => []])->assertOk();

        $html = $this->raw()->getContent();
        $this->assertStringContainsString('Bad date &quot;2026-13-45&quot;', $html);
        $this->assertStringContainsString('Bad time &quot;25:99&quot;', $html);
        $this->assertSame([], $this->actingAs($this->ceo)->getJson('/bookings/data/day?page=Luna%20Dental&date=2026-12-17')->assertOk()->json('cards'));
        $this->assertCount(1, $this->actingAs($this->ceo)->getJson('/bookings/data/day?page=Luna%20Dental&date=2026-12-16')->json('cards'));
        $this->assertSame(1, $this->actingAs($this->ceo)->getJson('/bookings/data/calendar?page=Luna%20Dental&month=2026-12')->json('total'));
    }

    public function test_the_date_and_time_checks(): void
    {
        $this->assertSame('2026-12-21', CalendarFields::date('2026-12-21'));
        $this->assertNull(CalendarFields::date('2026-02-30'));
        $this->assertNull(CalendarFields::date('21/12/2026'));
        $this->assertSame('15:00', CalendarFields::time('15:00'));
        $this->assertSame('15:00', CalendarFields::time('3:00 PM'));
        $this->assertSame('09:30', CalendarFields::time('9:30am'));
        $this->assertSame('12:00', CalendarFields::time('12 pm'));
        $this->assertNull(CalendarFields::time('25:00'));
        $this->assertNull(CalendarFields::time('noon'));
    }

    // ---- story 5: Preview JSON ----

    public function test_the_reference_sample_previews_with_no_errors_and_writes_nothing(): void
    {
        $this->three();
        $before = [DB::table('appointments')->count(), DB::table('appointment_fields')->count(), DB::table('page_settings')->count()];

        $html = $this->previewJson(self::SAMPLE)->assertOk()->getContent();
        $this->assertStringContainsString('0 errors · 1 booking', $html);
        $this->assertStringNotContainsString('id="bkr-json-errors"', $html);
        foreach (['Patient name ← patient_name', 'Date ← appointment_date', 'Time ← appointment_time', 'Service ← service', 'Staff ← dentist'] as $m) $this->assertStringContainsString($m, $html);
        foreach (['B-101', 'Lorna Santos', 'Returning', 'Dental cleaning', 'Dr. Sofia Reyes', 'Ana Santos', 'T-12'] as $v) $this->assertStringContainsString($v, $html);
        $this->assertStringContainsString('<span class="bkr-ok">OK</span>', $html);
        $this->assertStringContainsString('id="bkr-return"', $html);
        $this->assertStringContainsString('Return to page data', $html);
        $this->assertSame($before, [DB::table('appointments')->count(), DB::table('appointment_fields')->count(), DB::table('page_settings')->count()], 'Preview JSON writes nothing');
    }

    public function test_a_bookings_object_with_a_list_of_key_values_and_flat_rows(): void
    {
        $json = json_encode(['bookings' => [
            ['booking_id' => 'B-1', 'custom_fields' => [['key' => 'patient_name', 'value' => 'Lorna'], ['key' => 'appointment_date', 'value' => '2026-12-21'], ['key' => 'appointment_time', 'value' => '3:00 PM']]],
            ['booking_id' => 'B-2', 'patient_name' => 'Ben', 'appointment_date' => '2026-12-22', 'appointment_time' => '9:00'],
            ['booking_id' => 'B-3', 'patient_name' => '', 'appointment_date' => '2026-02-30', 'appointment_time' => 'later'],
            ['booking_id' => 'B-4', 'entry_type' => 'block', 'block_reason' => 'Lunch', 'appointment_date' => '2026-12-21', 'appointment_time' => '12:00'],
        ]]);
        $html = $this->previewJson($json)->assertOk()->getContent();
        $this->assertStringContainsString('0 errors · 4 bookings · 1 flagged', $html);
        $this->assertStringContainsString('Lorna', $html);
        $this->assertStringContainsString('No name', $html);
        $this->assertStringContainsString('Bad date &quot;2026-02-30&quot;', $html);
        $this->assertStringContainsString('Bad time &quot;later&quot;', $html);
        $this->assertStringContainsString('<td class="bkr-long">Block</td>', $html);
        $this->assertStringContainsString('Lunch', $html);
    }

    public function test_broken_json_and_a_duplicate_booking_id_show_their_errors(): void
    {
        $this->previewJson('[{"booking_id": "B-1", ')->assertOk()->assertSee('Broken JSON: Syntax error.');
        $dup = json_encode([['booking_id' => 'B-1', 'patient_name' => 'A', 'appointment_date' => '2026-12-21', 'appointment_time' => '10:00'],
            ['booking_id' => 'B-1', 'patient_name' => 'B', 'appointment_date' => '2026-12-21', 'appointment_time' => '11:00']]);
        $this->previewJson($dup)->assertOk()->assertSee('Duplicate booking_id &quot;B-1&quot; (bookings 1 and 2).', false);
        $this->previewJson('{"rows": []}')->assertOk()->assertSee('Paste an array of bookings');
        $this->previewJson('[1, 2]')->assertOk()->assertSee('Booking 1 is not an object.');
    }

    public function test_preview_json_limits_and_escaping(): void
    {
        $this->previewJson('[{"note": "' . str_repeat('a', 1048577) . '"}]')->assertOk()->assertSee('too big: 1 MB at most');
        $this->previewJson(json_encode(array_fill(0, 2001, ['booking_id' => 'x'])))->assertOk()->assertSee('Too many bookings: 2000 at most.');
        $html = $this->previewJson(json_encode([['booking_id' => '<img src=x onerror=alert(1)>', 'patient_name' => '<script>alert(1)</script>', 'appointment_date' => '2026-12-21', 'appointment_time' => '10:00']]))
            ->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_preview_json_follows_the_saved_mapping(): void
    {
        $this->book(['date' => '2026-12-17', 'time' => '1:00 PM', 'customer_name' => 'Marco Diaz', 'service' => 'Filling', 'fields' => ['preferred_branch' => 'Makati']]);
        // The page's patient name is its "preferred_branch" field (a test mapping): the JSON's key of that name wins over the aliases.
        $this->fields(['action' => 'save', 'name' => 'preferred_branch', 'date' => 'date', 'time' => 'time', 'service' => 'service', 'staff' => 'staff', 'card' => []])->assertOk();
        $html = $this->previewJson(json_encode([['booking_id' => 'B-9', 'preferred_branch' => 'Makati', 'patient_name' => 'Lorna', 'date' => '2026-12-21', 'time' => '10:00']]))->getContent();
        $this->assertStringContainsString('Patient name ← preferred_branch', $html);
        $this->assertStringContainsString('Date ← date', $html);
    }

    // ---- story 6: access ----

    public function test_only_the_persons_pages_and_never_another_company(): void
    {
        $this->three();
        $this->seedPage('Sol Clinic', '6001', 'incepxion');
        $this->book(['date' => '2026-12-16', 'time' => '10:00 AM', 'customer_name' => 'Their Patient'], 'messenger', 'incepxion', 'Sol Clinic');

        $this->actingAs($this->ceo)->get('/bookings/raw?page=Sol%20Clinic')->assertNotFound();
        $this->actingAs($this->ceo)->post('/bookings/raw/preview', ['page' => 'Sol Clinic', 'json' => '[]'])->assertNotFound();
        $this->actingAs($this->ceo)->post('/bookings/raw/fields', ['page' => 'Sol Clinic', 'action' => 'reset'])->assertNotFound();
        $this->assertStringNotContainsString('Their Patient', $this->raw()->getContent());

        $theirs = $this->person('incepxion', 'CEO');
        $html = $this->actingAs($theirs)->get('/bookings/raw')->assertOk()->getContent();
        $this->assertStringContainsString('Their Patient', $html);
        $this->assertStringNotContainsString('Marco Diaz', $html);
        $this->actingAs($theirs)->get('/bookings/raw?page=Luna%20Dental')->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->get('/bookings/raw')->assertRedirect();
    }

    public function test_a_team_member_sees_only_the_teams_pages(): void
    {
        $this->three();
        $this->fbPage('Sol Spa', '5002');
        $this->navAllows('Marketing');
        $lead = $this->person('likha', 'Marketing - OIC');
        $staff = $this->person('likha', 'Marketing', name: 'Sam Staff');
        $this->w($this->ceo, 'PUT', 'chart', ['mode' => 'roles', 'roles' => ['CEO' => 'ceo', 'Marketing - OIC' => 'team-leader', 'Marketing' => 'staff']])->assertOk();
        $top = $this->box($this->ceo, 'CEO');
        $this->fill($this->ceo, $top, $this->ceo);
        $t = $this->box($this->ceo, 'Team Leader', $top);
        $this->level($this->ceo, $t, 'team-leader')->assertOk();
        $this->fill($this->ceo, $t, $lead);
        $s = $this->box($this->ceo, 'Staff', $t);
        $this->level($this->ceo, $s, 'staff')->assertOk();
        $this->fill($this->ceo, $s, $staff);
        $this->team($this->ceo, $t, ['name' => 'Spa', 'pages' => ['Sol Spa']])->assertOk();

        $this->raw('', $staff)->assertNotFound();
        $this->previewJson(self::SAMPLE, $staff)->assertNotFound();
        $this->actingAs($staff)->get('/bookings/raw?page=Sol%20Spa')->assertOk()->assertDontSee('Marco Diaz');

        $this->navDenies('Marketing');
        $this->actingAs($staff)->get('/bookings/raw?page=Sol%20Spa')->assertForbidden();
    }
}
