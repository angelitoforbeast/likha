<?php

namespace Tests\Feature\Bookings449;

use App\Models\AppointmentHistory;
use App\Services\Bookings\BookingRawData;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Bookings446\Views446TestCase;

require_once __DIR__ . '/../Bookings446/Views446TestCase.php';

/**
 * Spec 449 fixes 3, 4, 5, 7 and 10 (the desk): an edit without a time change keeps the booking and its reminder, and
 * the Edit form keeps the booking's own time; a block card's service is an object; the card versions and history are
 * read per card; the auto refresh leaves the slots panel alone; Raw data hides the system field keys.
 */
class Desk449Test extends Views446TestCase
{
    // ---- fix 3: Edit keeps the booking's time ----

    public function test_449_3_an_edit_without_a_time_change_never_moves_the_booking_or_recomputes_its_reminder(): void
    {
        $a = $this->book(['date' => '2026-12-17', 'time' => '2:00 PM', 'staff' => 'Sofia Reyes']);
        $this->change($a->id, ['action' => 'reminder', 'reminder_preset' => '2h'])->assertOk();
        $this->set($a->id, ['reminder_status' => 'failed', 'reminder_error' => 'The send failed (RuntimeException).']);
        $before = $this->a($a->id);
        $history = AppointmentHistory::query()->where('appointment_id', $a->id)->count();

        // The same preset comes back with a name fix (an old form): nothing about the time or the reminder changes.
        $this->change($a->id, ['action' => 'edit', 'version' => $this->version($a->id), 'customer_name' => 'Isabel M. Mendoza', 'reminder_preset' => '2h',
            'date' => '2026-12-17', 'time' => '14:00'])->assertOk();
        $row = $this->a($a->id);
        $this->assertSame('Isabel M. Mendoza', $row->customer_name);
        $this->assertSame([$before->starts_at->format('Y-m-d H:i'), $before->reminder_at->format('Y-m-d H:i'), 'failed', 'The send failed (RuntimeException).'],
            [$row->starts_at->format('Y-m-d H:i'), $row->reminder_at->format('Y-m-d H:i'), $row->reminder_status, $row->reminder_error]);
        $edit = AppointmentHistory::query()->where('appointment_id', $a->id)->orderByDesc('id')->first();
        $this->assertSame($history + 1, AppointmentHistory::query()->where('appointment_id', $a->id)->count());
        $this->assertSame(['customer_name'], array_keys($edit->changes));
    }

    public function test_449_3_a_name_fix_on_a_booking_whose_time_has_passed_keeps_it(): void
    {
        $this->at('2026-12-15 08:30:00');
        $id = $this->create(['date' => '2026-12-15', 'time' => '09:00', 'staff' => $this->reyes->id])->assertCreated()->json('booking.id');
        $this->at('2026-12-15 10:00:00');
        $this->change($id, ['action' => 'edit', 'version' => $this->version($id), 'customer_name' => 'Paolo Cruz', 'duration_min' => 45])->assertOk();
        $this->assertSame(['Paolo Cruz', '2026-12-15 09:00'], [$this->a($id)->customer_name, $this->a($id)->starts_at->format('Y-m-d H:i')]);
    }

    public function test_449_3_the_edit_form_keeps_the_current_time_and_sends_date_and_time_only_when_changed(): void
    {
        $html = $this->screen();
        // The booking's own date and time are always in the time list (and picked), even when not open.
        $this->assertStringContainsString("own.label + ' (current time)'", $html);
        $this->assertStringContainsString('b.start_value, { date: b.date, value: b.start_value, label: b.time })', $html);
        // Save sends date and time only when the person changed them.
        $this->assertStringContainsString("const moved = fd.get('date') !== b.date || fd.get('time') !== b.start_value;", $html);
        $this->assertStringContainsString("...(moved ? { date: fd.get('date'), time: fd.get('time') } : {})", $html);
    }

    // ---- fix 4: a block card's service ----

    private function aBlock(): array
    {
        return $this->block(['staff' => $this->reyes->id, 'start' => '12:00', 'end' => '13:00', 'reason' => 'Lunch'])->assertCreated()->json('booking');
    }

    public function test_449_4_a_block_card_has_a_service_object_and_still_reads_as_a_block(): void
    {
        $made = $this->aBlock();
        $card = $this->card($made['id']);
        $this->assertSame(['id' => 0, 'name' => 'Blocked time', 'color' => 'slate'], $card['service']);
        $this->assertSame(['block', 'blocked', 'Blocked'], [$card['kind'], $card['status'], $card['status_label']]);
        $this->assertSame(['id' => 0, 'name' => 'Blocked time', 'color' => 'slate'], $made['service'], 'the answer of the write too');
        $this->assertSame(['id' => 0, 'name' => 'Blocked time', 'color' => 'slate'], $this->read('schedule', ['date' => self::DAY])->json('cards.0.service'));
    }

    // ---- fix 5: versions and history per card ----

    public function test_449_5_versions_and_history_are_read_per_card_never_cut_by_other_cards_history(): void
    {
        $busy = $this->book(['date' => self::DAY, 'time' => '9:00 AM', 'staff' => 'Sofia Reyes']);
        $rows = [];
        for ($i = 0; $i < 5100; $i++) $rows[] = ['appointment_id' => $busy->id, 'at' => '2026-12-15 09:00:00', 'by_label' => 'System', 'action' => 'edit', 'changes' => null];
        foreach (array_chunk($rows, 500) as $chunk) DB::table('appointment_history')->insert($chunk);
        $late = $this->book(['date' => self::DAY, 'time' => '10:00 AM', 'staff' => 'Carlo Lim', 'psid' => '7002', 'customer_name' => 'Ben Cruz']);
        $this->change($late->id, ['action' => 'confirm', 'version' => $this->version($late->id)])->assertOk();

        $day = $this->read('day', ['date' => self::DAY])->assertOk()->json('cards');
        $byId = collect($day)->keyBy('id');
        $this->assertSame($this->version($late->id), $byId[$late->id]['version']);
        $this->assertSame(['create', 'status'], array_column($byId[$late->id]['history'], 'action'), 'the newest rows are there');
        $this->assertSame($this->version($busy->id), $byId[$busy->id]['version']);
        $this->assertCount(50, $byId[$busy->id]['history'], 'a card shows its newest 50');
        $busyHistory = $byId[$busy->id]['history'];
        $this->assertSame($this->version($busy->id), $busyHistory[count($busyHistory) - 1]['id']);
        // The stale-form check still passes with the card's version.
        $this->change($late->id, ['action' => 'edit', 'version' => $byId[$late->id]['version'], 'customer_name' => 'Ben Cruz Jr.'])->assertOk();
    }

    // ---- fix 7: the auto refresh and the slots panel ----

    public function test_449_7_the_auto_refresh_does_not_reload_the_slots_panel_but_focus_and_actions_do(): void
    {
        $html = $this->screen();
        $this->assertStringContainsString("if ((view === 'calendar' || view === 'day') && opts.slots !== false) await loadSlots();", $html);
        $this->assertStringContainsString('quiet = !now; // the 30 s tick (now false) leaves the slots panel alone; focus (now true) reloads it', $html);
        $this->assertStringContainsString("root.addEventListener('bk:changed', () => { const q = quiet; quiet = false; onChanged({ slots: !q }); });", $html);
        $this->assertStringContainsString('else await onChanged({ slots: !!now });', $html);
        $this->assertStringContainsString('setInterval(() => tick(false), EVERY)', $html);
    }

    // ---- fix 10: Raw data hides the system field keys ----

    public function test_449_10_raw_data_hides_the_system_field_keys_from_its_columns_and_search(): void
    {
        $a = $this->book(['date' => self::DAY, 'time' => '10:00 AM', 'staff' => 'Sofia Reyes', 'contact_name' => 'Isabel Mendoza']);
        $this->change($a->id, ['action' => 'reminder', 'reminder_preset' => '2h'])->assertOk();
        $this->field($a->id, 'reply_status', 'awaiting_reply');
        $this->field($a->id, 'reschedule_offers', '{"at":"2026-12-15 10:00:00","chat":null,"times":[]}');
        $this->field($a->id, 'request_key', 'k-123');
        $raw = fn (string $q = '', bool $system = false) => Company::as('likha', fn () => app(BookingRawData::class)->of('likha', self::PAGE, '2026-12-01', '2026-12-31', $q, $system));

        $data = $raw();
        foreach (['contact_name', 'request_key', 'reminder_preset', 'reply_status', 'reschedule_offers'] as $k) {
            $this->assertArrayNotHasKey('f:' . $k, $data['columns'], $k . ' is not a column');
            $this->assertArrayNotHasKey('f:' . $k, $data['rows'][0]['values']);
        }
        $this->assertSame(0, $raw('awaiting_reply')['shown'], 'a system value is not found by search');
        $this->assertSame(0, $raw('k-123')['shown']);
        $this->assertSame(1, $raw('Isabel')['shown']);

        $html = $this->actingAs($this->ceo)->get('/bookings/raw?page=Luna%20Dental')->assertOk()->getContent();
        $this->assertStringNotContainsString('title="reply_status"', $html);
        $this->assertStringNotContainsString('awaiting_reply', $html);

        // Shown when asked for.
        $this->assertArrayHasKey('f:reply_status', $raw('', true)['columns']);
        $this->assertStringContainsString('title="reply_status"', $this->actingAs($this->ceo)->get('/bookings/raw?page=Luna%20Dental&system=1')->assertOk()->getContent());
    }

    private function at(string $when): void
    {
        $this->travelTo(\Carbon\Carbon::parse($when, 'Asia/Manila'));
    }
}
