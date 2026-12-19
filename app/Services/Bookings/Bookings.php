<?php

namespace App\Services\Bookings;

use App\Models\Appointment;
use App\Models\AppointmentField;
use App\Models\AppointmentHistory;
use App\Models\BookingService;
use App\Models\BookingStaff;
use App\Services\PageSettings;
use App\Support\Company;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Spec 412: the writes of a booking, the same for the flow API, the Booking calendar and the bot. A booking is made only
 * at an open time (OpenTimes) inside one transaction that locks the page's eligible staff rows first, and the unique key
 * on (host_key, page_key, staff_id, starts_at, slot_hold) is the last guard: two customers can never get the same time.
 * Cancelling frees the time (slot_hold NULL) and turns the reminder off; rescheduling moves the reminder (a reminder
 * already sent stays sent: one send per booking, ever).
 *
 * Spec 444: every write that takes or moves time (book, reschedule, edit, block, edit block) locks every staff row of
 * the page FOR UPDATE as the first statement of its transaction, so the open-time check after it reads the rows
 * committed by any other write (also under REPEATABLE READ) and the page-wide chair limit holds; the check is OpenTimes,
 * the same as the listing. The desk's sources (walk_in, phone; manual from before) take a duration and a request key (a
 * retry of one submit returns the first booking). A blocked time is a row of source block with no service. Every change
 * is a row of appointment_history; a booking's version is its last history row id, and a form that sends an older
 * version is refused (stale). A pending Messenger booking holds its time for the page's pending hold, then expires.
 */
class Bookings
{
    public const MAX_NAME = 120;
    public const MAX_PHONE = 40;
    public const MAX_NOTES = 1000;
    public const MAX_REASON = 300;
    public const MAX_VALUE = 500;
    /** Spec 444: the desk's durations: 15 minutes to 8 hours in 15-minute steps (or the service's own minutes). */
    public const MIN_DURATION = 15;
    public const MAX_DURATION = 480;
    public const EXPIRE_BATCH = 200;
    public const EXPIRED = 'Not confirmed in time';
    public const TAKEN = 'That time was just taken. Pick another time.';
    public const STALE = 'This booking changed. Reload to see the latest.';
    public const BLOCK_TAKEN = 'That time has a booking or a block of this staff member. Move or cancel it first.';
    public const SYSTEM = 'System';
    public const MESSENGER = 'Messenger';
    /**
     * Spec 447: the reminder presets of a booking (appointment_fields key reminder_preset; no row = the page's reminder,
     * Booking setup, 1 day before by default): minutes before the start, or custom (its time is reminder_at).
     */
    public const PRESETS = ['1d' => [1440, '1 day before'], '2d' => [2880, '2 days before'], '4h' => [240, '4 hours before'], '2h' => [120, '2 hours before'],
        '1h' => [60, '1 hour before'], 'custom' => [null, 'Custom date and time']];
    public const PAST = 'Time already passed';
    public const CUSTOM_LATE = 'The custom time is not before the booking. Pick a new one.';
    public const NO_CHAT = 'This booking has no Messenger chat to remind.';
    public const BAD_PRESET = 'Reminder: 1 day, 2 days, 4 hours, 2 hours or 1 hour before, or a custom date and time.';
    public const CANCELLED_IN_MESSENGER = 'Cancelled by customer in Messenger';

    public function __construct(private OpenTimes $times, private BookingSettings $settings, private PageSettings $pages)
    {
    }

    // ---- lookups ----

    /** The page's active service named or numbered $ref. */
    public function service(string $co, string $page, mixed $ref, bool $activeOnly = true): BookingService
    {
        $ref = is_scalar($ref) ? trim((string) $ref) : '';
        if ($ref === '') throw BookingError::invalid('Service: pick a service.');
        $q = BookingService::query()->where('page_key', Company::pageKey($page))->when($activeOnly, fn ($w) => $w->where('active', true));
        Company::scopeHost($q, 'host_scope', $co);
        $found = ctype_digit($ref) ? (clone $q)->whereKey((int) $ref)->first() : null;
        $found ??= $q->orderBy('sort')->orderBy('id')->get()->first(fn ($s) => self::loose($s->name) === self::loose($ref));
        if ($found === null) throw BookingError::invalid('Service: "' . mb_substr($ref, 0, 60) . '" is not a service of this page.');

        return $found;
    }

    /** The page's active staff member named or numbered $ref (name, or title and name), or null for "any". */
    public function staff(string $co, string $page, mixed $ref): ?BookingStaff
    {
        $ref = is_scalar($ref) ? trim((string) $ref) : '';
        if ($ref === '' || in_array(self::loose($ref), ['any', 'anyone', 'none', 'no preference'], true)) return null;
        $q = BookingStaff::query()->where('page_key', Company::pageKey($page))->where('active', true);
        Company::scopeHost($q, 'host_scope', $co);
        $found = ctype_digit($ref) ? (clone $q)->whereKey((int) $ref)->first() : null;
        $found ??= $q->orderBy('sort')->orderBy('id')->get()->first(fn ($s) => in_array(self::loose($ref), [self::loose($s->name), self::loose($s->label())], true));
        if ($found === null) throw BookingError::invalid('Staff: "' . mb_substr($ref, 0, 60) . '" is not a staff member of this page.');

        return $found;
    }

    public function appointment(string $co, int $id, ?string $page = null): Appointment
    {
        $q = Appointment::query()->whereKey($id)->when($page !== null, fn ($w) => $w->where('page_key', Company::pageKey($page)));
        Company::scopeHost($q, 'host_scope', $co);
        $a = $q->first();
        if ($a === null) throw new BookingError('not_found', 'No such booking.');

        return $a;
    }

    /** The customer's next active booking on the page (the flow's change by psid), or null. */
    public function nextOf(string $co, string $page, string $psid): ?Appointment
    {
        if (!ctype_digit($psid)) return null;
        $q = Appointment::query()->where('page_key', Company::pageKey($page))->where('psid', $psid)->whereIn('status', Appointment::ACTIVE)
            ->where('starts_at', '>=', now()->format('Y-m-d H:i:s'))->orderBy('starts_at')->orderBy('id');
        Company::scopeHost($q, 'host_scope', $co);

        return $q->first();
    }

    /**
     * Spec 447: every upcoming active booking of the customer on the page, by start (at most 20): "Booking: change" picks
     * one only when there is one, or the one a reminder's payload names.
     * @return list<Appointment>
     */
    public function upcomingOf(string $co, string $page, string $psid): array
    {
        if (!ctype_digit($psid)) return [];
        $q = Appointment::query()->where('page_key', Company::pageKey($page))->where('psid', $psid)->whereIn('status', Appointment::ACTIVE)
            ->where('starts_at', '>=', now()->format('Y-m-d H:i:s'))->orderBy('starts_at')->orderBy('id')->limit(20);

        return Company::scopeHost($q, 'host_scope', $co)->get()->all();
    }

    /** Spec 447: the booking's reminder preset (a key of PRESETS), or null for the page's reminder. */
    public function presetOf(int $id): ?string
    {
        $v = AppointmentField::query()->where('appointment_id', $id)->where('key', 'reminder_preset')->value('value');

        return is_string($v) && isset(self::PRESETS[$v]) ? $v : null;
    }

    /** Spec 444: the booking's version: its last history row id (0 = none yet, a booking made before 444). */
    public function version(int $id): int
    {
        return (int) (AppointmentHistory::query()->where('appointment_id', $id)->max('id') ?? 0);
    }

    // ---- writes ----

    /**
     * Book. $in: customer_name, date, time, service (name or id), staff (optional), psid, phone, notes, fields (key =>
     * value: the service's custom fields; other keys are dropped). $source: messenger | manual | walk_in | phone (anything
     * else is messenger). Spec 444: the desk's sources also take duration_min and request_key; a Messenger booking takes
     * contact_name (the chat person) and, while pending, holds its time for the page's pending hold.
     */
    public function book(string $co, string $page, array $in, string $source, ?int $userId = null): Appointment
    {
        $cfg = $this->settings->of($page);
        if (!$cfg['enabled']) throw new BookingError('off', 'Bookings are off for this page.');
        $source = in_array($source, ['manual', ...Appointment::DESK_SOURCES], true) ? $source : 'messenger';
        $desk = $source !== 'messenger';
        $service = $this->service($co, $page, $in['service'] ?? null);
        $staff = $this->staff($co, $page, $in['staff'] ?? null);
        $name = self::text($in['customer_name'] ?? null, self::MAX_NAME);
        if ($name === '') throw BookingError::invalid('Customer name is missing.');
        [$day, $start] = $this->when($in['date'] ?? null, $in['time'] ?? null);
        $duration = $desk ? self::duration($service, $in['duration_min'] ?? null) : (int) $service->duration_min;
        $key = $desk ? self::requestKey($in['request_key'] ?? null) : null;
        $contact = $desk ? '' : self::text($in['contact_name'] ?? null, self::MAX_NAME);
        $psid = self::text($in['psid'] ?? null, 40);
        if ($psid !== '' && !ctype_digit($psid)) $psid = '';
        $fields = $this->fields($service, (array) ($in['fields'] ?? []));
        $phone = self::text($in['phone'] ?? null, self::MAX_PHONE);
        $notes = self::text($in['notes'] ?? null, self::MAX_NOTES, true);

        $a = DB::transaction(function () use ($co, $page, $service, $staff, $day, $start, $duration, $key, $contact, $name, $psid, $phone, $notes, $fields, $source, $desk, $userId, $cfg) {
            $this->lockPage($co, $page);
            if ($key !== null && ($done = $this->byRequestKey($co, $page, $key)) !== null) return $done; // the same submit again
            $staffId = $this->openStaff($co, $page, $service, $staff, $day, $start, null, null, $desk ? OpenTimes::desk($duration) : []);
            $status = $desk || $cfg['auto_confirm'] ? 'confirmed' : 'pending';
            $hold = !$desk && $status === 'pending' && $cfg['pending_hold_hours'] > 0 ? now()->addHours($cfg['pending_hold_hours'])->format('Y-m-d H:i:s') : null;
            try {
                $a = Appointment::create([
                    'page_key' => Company::pageKey($page), 'page_name' => $page, 'page_id' => $this->pageId($page), 'service_id' => $service->id, 'staff_id' => $staffId,
                    'psid' => $psid !== '' ? $psid : null, 'customer_name' => $name, 'phone' => $phone !== '' ? $phone : null,
                    'starts_at' => $start->format('Y-m-d H:i:s'), 'ends_at' => $start->addMinutes($duration)->format('Y-m-d H:i:s'),
                    'duration_min' => $duration, 'status' => $status, 'source' => $source, 'notes' => $notes !== '' ? $notes : null, 'clash' => false, 'slot_hold' => 1,
                    'hold_until' => $hold, 'reminder_status' => 'off', 'created_by' => $userId, 'updated_by' => $userId,
                ] + Company::hostColumns($co));
            } catch (QueryException $e) {
                if (self::duplicate($e)) throw new BookingError('taken', self::TAKEN);
                throw $e;
            }
            foreach ($fields + array_filter(['contact_name' => $contact, 'request_key' => (string) $key]) as $k => $v) AppointmentField::create(['appointment_id' => $a->id, 'key' => $k, 'value' => $v]);
            $this->schedule($a, $cfg);
            $a->save();
            $this->log($a, 'create', $this->snapshot($a, $fields) + ['source' => $source, 'status' => $status], $userId);

            return $a;
        });

        return $a->fresh();
    }

    /**
     * Move a booking to another date, time and (optionally) staff member, at an open time; the reminder moves with it.
     * Spec 444: $desk = the desk's open times (15-minute starts, no minimum notice); $version: refused when stale.
     */
    public function reschedule(string $co, Appointment $a, mixed $date, mixed $time, mixed $staffRef = null, ?int $userId = null, bool $desk = false, mixed $version = null): Appointment
    {
        if ($a->isBlock()) throw BookingError::invalid('A blocked time is changed with Edit block.');
        if (!$a->active()) throw BookingError::invalid('Only a pending or confirmed booking can be rescheduled.');
        $page = (string) $a->page_name;
        $service = $this->service($co, $page, (string) $a->service_id, false);
        $staff = $staffRef === null || $staffRef === '' ? null : $this->staff($co, $page, $staffRef);
        [$day, $start] = $this->when($date, $time);

        DB::transaction(function () use ($co, $a, $page, $service, $staff, $day, $start, $userId, $desk, $version) {
            $this->lockPage($co, $page);
            $row = $this->lockRow($a, $version);
            if (!$row->active()) throw BookingError::invalid('Only a pending or confirmed booking can be rescheduled.');
            $before = $this->snapshot($row);
            $opt = $desk ? OpenTimes::desk((int) $row->duration_min) : ['duration' => (int) $row->duration_min];
            $staffId = $this->openStaff($co, $page, $service, $staff, $day, $start, $row->id, $staff === null ? $row->staff_id : null, $opt);
            $row->fill(['starts_at' => $start->format('Y-m-d H:i:s'), 'ends_at' => $start->addMinutes((int) $row->duration_min)->format('Y-m-d H:i:s'),
                'staff_id' => $staffId, 'clash' => false, 'updated_by' => $userId]);
            // Amendment 412-3 (b): a sent reminder was for the old time; the new time gets its own (never twice for one time).
            $this->schedule($row, $this->settings->of($page), $row->reminder_status === 'off' && $row->reminder_error === 'off by staff');
            $this->save($row);
            $this->clearReply((int) $row->id); // spec 447: the reply was about the old time; the new time's reminder asks again
            $this->log($row, 'reschedule', self::diff($before, $this->snapshot($row)), $userId);
        });

        return $a->fresh();
    }

    /**
     * Spec 444: edit a booking. $in: customer_name, date, time, duration_min, fields (the service's; replaces them), phone,
     * notes; service and staff for a desk booking only (a Messenger booking keeps its service, staff and contact). A move
     * (time, duration, staff or service) keeps the ID and is saved only at an open time of the staff member it stays
     * with (the same lock and check as a booking; taken / outside_hours otherwise, nothing saved); the reminder follows.
     */
    public function edit(string $co, Appointment $a, array $in, ?int $userId = null, mixed $version = null): Appointment
    {
        if ($a->isBlock()) throw BookingError::invalid('A blocked time is changed with Edit block.');
        if ($a->status === 'cancelled') throw BookingError::invalid('This booking is cancelled.');
        $page = (string) $a->page_name;
        $messenger = $a->source === 'messenger';
        $service = $this->service($co, $page, (string) $a->service_id, false);
        if (self::given($in, 'service')) {
            $new = $this->service($co, $page, $in['service']);
            if ($new->id !== $service->id) {
                if ($messenger) throw BookingError::invalid('The service of a Messenger booking cannot be changed here.');
                $service = $new;
            }
        }
        $staff = null;
        if (self::given($in, 'staff')) {
            $staff = $this->staff($co, $page, $in['staff']);
            if ($staff !== null && $staff->id !== $a->staff_id && $messenger) throw BookingError::invalid('The staff member of a Messenger booking cannot be changed here.');
        }
        $name = array_key_exists('customer_name', $in) ? self::text($in['customer_name'], self::MAX_NAME) : (string) $a->customer_name;
        if ($name === '') throw BookingError::invalid('Customer name is missing.');
        $moveAsked = self::given($in, 'date') || self::given($in, 'time');
        [$day, $start] = $moveAsked ? $this->when($in['date'] ?? $a->starts_at->format('Y-m-d'), $in['time'] ?? $a->starts_at->format('H:i'))
            : [CarbonImmutable::parse($a->starts_at->format('Y-m-d'), OpenTimes::TZ), CarbonImmutable::parse($a->starts_at->format('Y-m-d H:i:s'), OpenTimes::TZ)];
        $serviceChanged = $service->id !== $a->service_id;
        $duration = self::given($in, 'duration_min') ? self::duration($service, $in['duration_min']) : ($serviceChanged ? (int) $service->duration_min : (int) $a->duration_min);
        $fields = array_key_exists('fields', $in) || $serviceChanged ? $this->fields($service, (array) ($in['fields'] ?? $this->customFields($a->id))) : null;
        $phone = array_key_exists('phone', $in) ? self::text($in['phone'], self::MAX_PHONE) : (string) ($a->phone ?? '');
        $notes = array_key_exists('notes', $in) ? self::text($in['notes'], self::MAX_NOTES, true) : (string) ($a->notes ?? '');
        // Spec 447: the reminder preset picked in Edit (Messenger bookings only); a custom time is checked against the start it keeps or gets.
        $preset = self::given($in, 'reminder_preset') ? $this->presetIn($a, $in['reminder_preset'], $in['reminder_at'] ?? null, $start) : null;
        // Spec 449: the preset the booking already has (an old or full form sends it back) is no change: the reminder is
        // not recomputed by an edit that keeps it (a custom time counts only when it differs).
        if ($preset !== null && $preset[0] === $this->presetOf((int) $a->id)
            && ($preset[0] !== 'custom' || $preset[1]?->format('Y-m-d H:i') === ($a->reminder_at ? CarbonImmutable::parse($a->reminder_at->format('Y-m-d H:i:s'), OpenTimes::TZ)->format('Y-m-d H:i') : null))) {
            $preset = null;
        }

        DB::transaction(function () use ($co, $a, $page, $service, $staff, $name, $day, $start, $duration, $fields, $phone, $notes, $userId, $version, $preset) {
            $this->lockPage($co, $page);
            $row = $this->lockRow($a, $version);
            if ($row->status === 'cancelled') throw BookingError::invalid('This booking is cancelled.');
            $before = $this->snapshot($row);
            // The staff member it stays with: the one picked (a desk booking), else its own.
            $staff ??= $row->staff_id ? Company::scopeHost(BookingStaff::query()->whereKey($row->staff_id), 'host_scope', $co)->first() : null;
            $moved = !$start->eq(CarbonImmutable::parse($row->starts_at->format('Y-m-d H:i:s'), OpenTimes::TZ)) || $duration !== (int) $row->duration_min
                || $service->id !== $row->service_id || ($staff?->id ?? $row->staff_id) !== $row->staff_id;
            if ($moved) {
                $staffId = $this->openStaff($co, $page, $service, $staff, $day, $start, $row->id, null, OpenTimes::desk($duration));
                $row->fill(['service_id' => $service->id, 'staff_id' => $staffId, 'starts_at' => $start->format('Y-m-d H:i:s'),
                    'ends_at' => $start->addMinutes($duration)->format('Y-m-d H:i:s'), 'duration_min' => $duration, 'clash' => false]);
                if ($row->active()) $this->schedule($row, $this->settings->of($page), $row->reminder_status === 'off' && $row->reminder_error === 'off by staff');
            }
            $reminder = $preset !== null && $row->active() ? $this->applyPreset($row, $preset[0], $preset[1], $this->settings->of($page)) : null;
            $row->fill(['customer_name' => $name, 'phone' => $phone !== '' ? $phone : null, 'notes' => $notes !== '' ? $notes : null, 'updated_by' => $userId]);
            $this->save($row);
            if ($moved) $this->clearReply((int) $row->id); // spec 447: the reply was about the old time
            if ($fields !== null) {
                AppointmentField::query()->where('appointment_id', $row->id)->whereNotIn('key', [...Appointment::SYSTEM_FIELDS, ...array_keys($fields)])->delete();
                foreach ($fields as $k => $v) AppointmentField::query()->updateOrCreate(['appointment_id' => $row->id, 'key' => $k], ['value' => $v]);
            }
            $changes = self::diff($before, $this->snapshot($row)) + ($reminder ?? []);
            if ($changes !== []) $this->log($row, 'edit', $changes, $userId);
        });

        return $a->fresh();
    }

    /**
     * confirm | cancel | no_show | done | arrived, or (spec 444) status with $status one of the visit statuses: the card's
     * control sets them back and forth (a wrong click is undone); cancelled only through cancel. A visit marked arrived,
     * done or no-show is not reminded; set back to pending or confirmed, its reminder is scheduled again (unless staff
     * turned it off). Leaving pending ends a pending hold.
     */
    public function setStatus(Appointment $a, string $action, mixed $reason = null, ?int $userId = null, mixed $version = null, mixed $status = null): Appointment
    {
        $to = ['confirm' => 'confirmed', 'cancel' => 'cancelled', 'no_show' => 'no_show', 'done' => 'done', 'arrived' => 'arrived'][$action] ?? null;
        if ($action === 'status') {
            if ($status === 'cancelled') throw BookingError::invalid('Cancel a booking with Cancel.');
            if (!is_string($status) || !in_array($status, Appointment::VISIT, true)) throw BookingError::invalid('Status: Pending confirmation, Confirmed, Arrived, Completed or No-show.');
            $to = $status;
        }
        if ($to === null) throw BookingError::invalid('Action: confirm, cancel, no_show, done, arrived, status, edit, reschedule or reminder.');

        DB::transaction(function () use ($a, $action, $to, $reason, $userId, $version) {
            $row = $this->lockRow($a, $version);
            if ($row->isBlock()) throw BookingError::invalid('A blocked time has no status. Unblock it instead.');
            if ($row->status === 'cancelled') throw BookingError::invalid('This booking is cancelled.');
            if ($action === 'confirm' && $row->status !== 'pending') throw BookingError::invalid('Only a pending booking can be confirmed.');
            if ($row->status === $to) return;
            $from = (string) $row->status;
            $row->status = $to;
            $row->updated_by = $userId;
            $row->hold_until = null;
            $changes = ['status' => [$from, $to]];
            if ($to === 'cancelled') {
                $row->slot_hold = null; // frees the time
                $row->clash = false;
                $row->cancel_reason = self::text($reason, self::MAX_REASON) ?: null;
                if ($row->reminder_status !== 'sent') $row->reminder_status = 'off';
                if ($row->cancel_reason !== null) $changes['cancel_reason'] = [null, $row->cancel_reason];
            }
            if (in_array($to, ['no_show', 'done', 'arrived'], true) && $row->reminder_status === 'scheduled') $row->reminder_status = 'off';
            if (in_array($to, Appointment::ACTIVE, true) && !in_array($from, Appointment::ACTIVE, true) && $row->reminder_status === 'off' && $row->reminder_error !== 'off by staff') {
                $this->schedule($row, $this->settings->of((string) $row->page_name));
            }
            $row->save();
            if ($to === 'cancelled') $this->clearReply((int) $row->id); // spec 447
            $this->log($row, $to === 'cancelled' ? 'cancel' : 'status', $changes, $userId);
        });

        return $a->fresh();
    }

    /**
     * Edit reminder: off, or (spec 447) a preset of PRESETS ($preset; custom takes $at), or a new time alone (Manila
     * "YYYY-MM-DD HH:MM", before the booking: the custom preset, as before). A picked preset whose time has passed is
     * saved as skipped ("Time already passed"); a custom time must be after now and before the booking.
     */
    public function setReminder(Appointment $a, mixed $at, bool $off, ?int $userId = null, mixed $preset = null): Appointment
    {
        if ($a->reminder_status === 'sent') throw BookingError::invalid('The reminder was already sent.');
        if ($off) {
            $a->fill(['reminder_status' => 'off', 'reminder_error' => 'off by staff', 'updated_by' => $userId])->save();
            $this->log($a, 'reminder', ['reminder' => ['on', 'off']], $userId);

            return $a->fresh();
        }
        if (!$a->active()) throw BookingError::invalid('Only a pending or confirmed booking has a reminder.');
        $given = is_string($preset) && trim($preset) !== '' ? trim($preset) : 'custom';
        [$key, $custom] = $this->presetIn($a, $given, $at, CarbonImmutable::parse($a->starts_at->format('Y-m-d H:i:s'), OpenTimes::TZ));
        DB::transaction(function () use ($a, $key, $custom, $userId) {
            $row = $this->lockRow($a, null);
            if ($row->reminder_status === 'sent') throw BookingError::invalid('The reminder was already sent.');
            $changes = $this->applyPreset($row, $key, $custom, $this->settings->of((string) $row->page_name));
            $row->updated_by = $userId;
            $row->save();
            $this->log($row, 'reminder', $changes, $userId);
        });

        return $a->fresh();
    }

    /**
     * Spec 447: a preset as given, checked: [key, the custom time or null]. Refused for a booking with no Messenger chat,
     * an unknown preset, or a custom time missing, past, or not before $start.
     * @return array{0: string, 1: ?CarbonImmutable}
     */
    private function presetIn(Appointment $a, mixed $preset, mixed $at, CarbonImmutable $start): array
    {
        if ($a->isBlock() || $a->psid === null || $a->psid === '') throw BookingError::invalid(self::NO_CHAT);
        if (!is_string($preset) || !isset(self::PRESETS[$preset])) throw BookingError::invalid(self::BAD_PRESET);
        if ($preset !== 'custom') return [$preset, null];
        $t = null;
        try {
            $t = is_string($at) && trim($at) !== '' ? CarbonImmutable::parse(str_replace('T', ' ', trim($at)), OpenTimes::TZ) : null;
        } catch (\Throwable) {
        }
        if ($t === null) throw BookingError::invalid('Reminder: a date and time like 2026-12-09 09:00.');
        if ($t->lte(now()) || $t->gte($start)) throw BookingError::invalid('Reminder: a time after now and before the booking.');

        return ['custom', $t];
    }

    /**
     * Spec 447: keep the preset row and set the reminder of $row by it (the caller saves the row). A reminder staff
     * turned off is on again. @return array<string, array{0: mixed, 1: mixed}> what changed, for the history
     */
    private function applyPreset(Appointment $row, string $key, ?CarbonImmutable $custom, array $cfg): array
    {
        $was = $this->presetOf((int) $row->id);
        $oldAt = $row->reminder_at?->format('Y-m-d H:i');
        $oldLabel = $row->reminder_status === 'off' ? 'Off' : ($was !== null ? self::PRESETS[$was][1] : 'Page default');
        AppointmentField::query()->updateOrCreate(['appointment_id' => $row->id, 'key' => 'reminder_preset'], ['value' => $key]);
        if ($custom !== null) $row->reminder_at = $custom->format('Y-m-d H:i:s');
        $row->reminder_error = null;
        $this->schedule($row, $cfg);
        $newAt = $row->reminder_at?->format('Y-m-d H:i');

        return array_filter(['reminder' => [$oldLabel, self::PRESETS[$key][1]], 'reminder_at' => [$oldAt, $newAt]], fn ($v) => $v[0] !== $v[1]);
    }

    /**
     * Spec 447: the reply to the reminder and the times offered are about one booking time: gone once it moves or is
     * cancelled. Spec 449: so is the cancel question asked (cancel_ask).
     */
    private function clearReply(int $id): void
    {
        AppointmentField::query()->where('appointment_id', $id)->whereIn('key', ['reply_status', 'reschedule_offers', 'cancel_ask'])->delete();
    }

    /** Spec 447: the booking's reply to its reminder (a key of Appointment::REPLY_STATUSES), or null. */
    public function replyOf(int $id): ?string
    {
        $v = AppointmentField::query()->where('appointment_id', $id)->where('key', 'reply_status')->value('value');

        return is_string($v) && isset(Appointment::REPLY_STATUSES[$v]) ? $v : null;
    }

    /**
     * Spec 447: the customer's reply to the reminder, from Messenger (history by "Messenger"). Never the visit status:
     * reconfirmed keeps the slot held (a pending hold ends) and drops the times offered; $offers (reschedule_requested):
     * the times now offered ["Y-m-d H:i"] and the chat that asked (a typed number must be the next message).
     */
    public function reply(Appointment $a, string $status, ?array $offers = null, ?int $chatId = null): Appointment
    {
        if (!isset(Appointment::REPLY_STATUSES[$status])) throw BookingError::invalid('Reply: awaiting_reply, reconfirmed or reschedule_requested.');
        DB::transaction(function () use ($a, $status, $offers, $chatId) {
            $row = $this->lockRow($a, null);
            if (!$row->active() || $row->isBlock()) throw new BookingError('not_found', 'This booking is not active.');
            $from = $this->replyOf((int) $row->id);
            AppointmentField::query()->updateOrCreate(['appointment_id' => $row->id, 'key' => 'reply_status'], ['value' => $status]);
            if ($status === 'reconfirmed') {
                if ($row->hold_until !== null) $row->fill(['hold_until' => null])->save();
                AppointmentField::query()->where('appointment_id', $row->id)->whereIn('key', ['reschedule_offers', 'cancel_ask'])->delete();
            }
            if ($offers !== null) {
                AppointmentField::query()->updateOrCreate(['appointment_id' => $row->id, 'key' => 'reschedule_offers'],
                    ['value' => json_encode(['at' => now()->format('Y-m-d H:i:s'), 'chat' => $chatId, 'times' => array_values($offers)])]);
            }
            if ($from !== $status) $this->log($row, 'reply', ['reply_status' => [$from, $status]], null);
        });

        return $a->fresh();
    }

    /**
     * Spec 447 story 7: the customer cancels in Messenger (the reminder's Cancel, or the flow's Booking: change): the time
     * is free, cancel_reason is "Cancelled by customer in Messenger" (spec 449: always; a reason given by the flow follows
     * after " – "), the reminder is off with no time, the reply is dropped, and the history says Messenger.
     */
    public function cancelFromMessenger(Appointment $a, mixed $reason = null): Appointment
    {
        DB::transaction(function () use ($a, $reason) {
            $row = $this->lockRow($a, null);
            if ($row->isBlock()) throw BookingError::invalid('A blocked time has no status. Unblock it instead.');
            if ($row->status === 'cancelled') throw BookingError::invalid('This booking is cancelled.');
            if (!$row->active()) throw BookingError::invalid('Only a pending or confirmed booking can be cancelled in Messenger.');
            $given = self::text($reason, self::MAX_REASON);
            $why = $given === '' || str_starts_with($given, self::CANCELLED_IN_MESSENGER) ? ($given ?: self::CANCELLED_IN_MESSENGER)
                : mb_substr(self::CANCELLED_IN_MESSENGER . ' – ' . $given, 0, self::MAX_REASON);
            $from = (string) $row->status;
            $row->fill(['status' => 'cancelled', 'slot_hold' => null, 'clash' => false, 'hold_until' => null, 'cancel_reason' => $why,
                'reminder_status' => 'off', 'reminder_at' => null, 'reminder_error' => null, 'updated_by' => null])->save();
            $this->clearReply((int) $row->id);
            $this->log($row, 'cancel', ['status' => [$from, 'cancelled'], 'cancel_reason' => [null, $why]], null);
        });

        return $a->fresh();
    }

    // ---- blocked time (spec 444) ----

    /**
     * Block a staff member's time: $in staff, date, start and end ("HH:MM") or whole_day, reason. An appointments row of
     * source block (no service, no reminder, no Messenger link) that holds its time like a booking; refused over a
     * booking or another block of the staff member.
     */
    public function block(string $co, string $page, array $in, ?int $userId = null): Appointment
    {
        $staff = $this->staff($co, $page, $in['staff'] ?? null);
        if ($staff === null) throw BookingError::invalid('Staff: pick whose time is blocked.');
        [$start, $end] = self::blockTimes($in['date'] ?? null, $in['start'] ?? null, $in['end'] ?? null, filter_var($in['whole_day'] ?? false, FILTER_VALIDATE_BOOLEAN));
        $reason = self::text($in['reason'] ?? null, self::MAX_REASON);

        return DB::transaction(function () use ($co, $page, $staff, $start, $end, $reason, $userId) {
            $this->lockPage($co, $page);
            $this->blockFree($co, $page, (int) $staff->id, $start, $end);
            try {
                $a = Appointment::create([
                    'page_key' => Company::pageKey($page), 'page_name' => $page, 'service_id' => null, 'staff_id' => $staff->id, 'psid' => null, 'customer_name' => '',
                    'starts_at' => $start->format('Y-m-d H:i:s'), 'ends_at' => $end->format('Y-m-d H:i:s'), 'duration_min' => (int) $start->diffInMinutes($end),
                    'status' => 'blocked', 'source' => Appointment::BLOCK, 'notes' => $reason !== '' ? $reason : null, 'clash' => false, 'slot_hold' => 1,
                    'reminder_status' => 'off', 'created_by' => $userId, 'updated_by' => $userId,
                ] + Company::hostColumns($co));
            } catch (QueryException $e) {
                if (self::duplicate($e)) throw new BookingError('taken', self::BLOCK_TAKEN);
                throw $e;
            }
            $this->log($a, 'block', $this->snapshot($a), $userId);

            return $a->fresh();
        });
    }

    /** Edit a blocked time: date, start, end or whole_day, reason (what is not given stays). */
    public function editBlock(string $co, Appointment $a, array $in, ?int $userId = null, mixed $version = null): Appointment
    {
        if (!$a->isBlock() || $a->status !== 'blocked') throw BookingError::invalid('Only a blocked time is changed with Edit block.');
        $whole = filter_var($in['whole_day'] ?? false, FILTER_VALIDATE_BOOLEAN);
        [$start, $end] = self::blockTimes($in['date'] ?? $a->starts_at->format('Y-m-d'), $in['start'] ?? $a->starts_at->format('H:i'),
            $in['end'] ?? ($a->ends_at->format('Y-m-d') === $a->starts_at->format('Y-m-d') ? $a->ends_at->format('H:i') : '24:00'), $whole);
        $reason = array_key_exists('reason', $in) ? self::text($in['reason'], self::MAX_REASON) : (string) ($a->notes ?? '');
        $page = (string) $a->page_name;

        DB::transaction(function () use ($co, $a, $page, $start, $end, $reason, $userId, $version) {
            $this->lockPage($co, $page);
            $row = $this->lockRow($a, $version);
            if ($row->status !== 'blocked') throw BookingError::invalid('Only a blocked time is changed with Edit block.');
            $before = $this->snapshot($row);
            $this->blockFree($co, $page, (int) $row->staff_id, $start, $end, $row->id);
            $row->fill(['starts_at' => $start->format('Y-m-d H:i:s'), 'ends_at' => $end->format('Y-m-d H:i:s'), 'duration_min' => (int) $start->diffInMinutes($end),
                'notes' => $reason !== '' ? $reason : null, 'updated_by' => $userId]);
            $this->save($row, self::BLOCK_TAKEN);
            $changes = self::diff($before, $this->snapshot($row));
            if ($changes !== []) $this->log($row, 'block_edit', $changes, $userId);
        });

        return $a->fresh();
    }

    /** Unblock: the time is free at once (slot_hold NULL); the row and its history stay. */
    public function unblock(Appointment $a, ?int $userId = null, mixed $version = null): Appointment
    {
        if (!$a->isBlock()) throw BookingError::invalid('Only a blocked time is unblocked.');
        DB::transaction(function () use ($a, $userId, $version) {
            $row = $this->lockRow($a, $version);
            if ($row->status !== 'blocked') throw BookingError::invalid('This time is not blocked any more.');
            $row->fill(['status' => 'cancelled', 'slot_hold' => null, 'updated_by' => $userId])->save();
            $this->log($row, 'unblock', ['status' => ['blocked', 'cancelled']], $userId);
        });

        return $a->fresh();
    }

    // ---- pending hold (spec 444) ----

    /**
     * Cancel the company's pending bookings whose hold has passed ("Not confirmed in time"; the time is freed, the reminder
     * turned off, no message sent). At most $limit a run (bookings:remind, every minute); each row is re-read under its
     * lock, so a run that meets a booking confirmed or already expired changes nothing. @return int the bookings expired
     */
    public function expirePending(string $co, int $limit = self::EXPIRE_BATCH): int
    {
        $q = Appointment::query()->whereNotNull('hold_until')->where('hold_until', '<=', now()->format('Y-m-d H:i:s'))->where('status', 'pending')->where('slot_hold', 1)
            ->orderBy('hold_until')->orderBy('id')->limit(max(1, $limit));
        $n = 0;
        foreach (Company::scopeHost($q, 'host_scope', $co)->pluck('id') as $id) {
            $n += DB::transaction(function () use ($id, $co) {
                $row = Company::scopeHost(Appointment::query()->whereKey($id), 'host_scope', $co)->lockForUpdate()->first();
                if ($row === null || $row->status !== 'pending' || $row->slot_hold !== 1 || $row->hold_until === null || $row->hold_until->gt(now())) return 0;
                $row->fill(['status' => 'cancelled', 'cancel_reason' => self::EXPIRED, 'slot_hold' => null, 'clash' => false, 'hold_until' => null,
                    'reminder_status' => $row->reminder_status === 'sent' ? 'sent' : 'off'])->save();
                $this->log($row, 'expire', ['status' => ['pending', 'cancelled'], 'cancel_reason' => [null, self::EXPIRED]], null, self::SYSTEM);

                return 1;
            });
        }

        return $n;
    }

    // ---- inside ----

    /**
     * Spec 444: lock every staff row of the page (FOR UPDATE, by id). The first statement of every transaction that takes
     * or moves time: a second write of the page waits here, and reads after it see what the first one committed.
     */
    private function lockPage(string $co, string $page): void
    {
        $q = BookingStaff::query()->where('page_key', Company::pageKey($page))->orderBy('id')->lockForUpdate();
        Company::scopeHost($q, 'host_scope', $co)->get(['id']);
    }

    /** Spec 444: the booking's row, locked and read again; refused (stale) when $version is given and older. */
    private function lockRow(Appointment $a, mixed $version): Appointment
    {
        $row = Appointment::query()->whereKey($a->id)->lockForUpdate()->first();
        if ($row === null) throw new BookingError('not_found', 'No such booking.');
        if ($version !== null) {
            if (!is_int($version) && !(is_string($version) && ctype_digit($version))) throw BookingError::invalid('Version: a whole number.');
            if ((int) $version !== $this->version($row->id)) throw new BookingError('stale', self::STALE);
        }

        return $row;
    }

    /**
     * The staff member who gets the booking at $start: the one asked for, or the first free one by sort (the open time's);
     * $prefer when it is free. The open check is OpenTimes with $opt (inside the caller's page lock). A time no one is free
     * at: taken when a booking or block holds it (with the buffers) or every chair is taken, else outside_hours.
     */
    private function openStaff(string $co, string $page, BookingService $service, ?BookingStaff $staff, CarbonImmutable $day, CarbonImmutable $start, ?int $ignore = null, ?int $prefer = null, array $opt = []): int
    {
        $eligible = $this->times->eligible($co, Company::pageKey($page), (int) $service->id, $staff);
        if ($eligible->isEmpty()) throw new BookingError('outside_hours', $staff ? 'That staff member does not do this service.' : 'No staff member does this service.');
        $open = [];
        foreach ($eligible as $s) {
            foreach ($this->times->times($co, $page, $day->toDateString(), $service, $s, $ignore, null, $opt) as $o) {
                if ($o['at']->eq($start)) $open[] = (int) $s->id;
            }
        }
        if ($open !== []) return $prefer !== null && in_array($prefer, $open, true) ? $prefer : $open[0];
        $end = $start->addMinutes((int) ($opt['duration'] ?? 0) ?: (int) $service->duration_min);
        $buffer = (int) ($service->buffer_min ?? 0);
        foreach ($this->times->busy($co, Company::pageKey($page), $eligible->pluck('id')->all(), $day, $ignore) as $list) {
            foreach ($list as $h) if (!OpenTimes::free([$h], $start, $end, $buffer)) throw new BookingError('taken', self::TAKEN);
        }
        $chairs = $this->settings->of($page)['chairs'];
        if ($chairs !== null && OpenTimes::concurrent($this->times->visits($co, Company::pageKey($page), $day, $ignore), $start, $end) >= $chairs) throw new BookingError('taken', self::TAKEN);

        throw new BookingError('outside_hours', 'That time is not open. Pick one of the open times.');
    }

    /** Spec 444: a block of the staff member's time is refused when a booking or another block holds part of it. */
    private function blockFree(string $co, string $page, int $staffId, CarbonImmutable $start, CarbonImmutable $end, ?int $ignore = null): void
    {
        $q = Appointment::query()->where('page_key', Company::pageKey($page))->where('staff_id', $staffId)->where('slot_hold', 1)
            ->where('starts_at', '<', $end->format('Y-m-d H:i:s'))->where('ends_at', '>', $start->format('Y-m-d H:i:s'))->when($ignore !== null, fn ($w) => $w->whereKeyNot($ignore));
        if (Company::scopeHost($q, 'host_scope', $co)->exists()) throw new BookingError('taken', self::BLOCK_TAKEN);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the start and the end of a block (the whole day: midnight to midnight) */
    private static function blockTimes(mixed $date, mixed $start, mixed $end, bool $wholeDay): array
    {
        $day = OpenTimes::day($date);
        if ($day === null) throw BookingError::invalid('Date: a date like 2026-12-18.');
        if ($wholeDay) return [$day, $day->addDay()];
        $hm = fn ($v) => is_string($v) && preg_match('/^\d{1,2}:\d{2}$/', trim($v)) ? OpenTimes::at($day, trim($v)) : null;
        [$s, $e] = [$hm($start), $hm($end)];
        if ($s === null || $e === null || $e->gt($day->addDay())) throw BookingError::invalid('Block: a start and an end like 12:00 and 13:00, or the whole day.');
        if ($e->lte($s)) throw BookingError::invalid('Block: the end is after the start.');

        return [$s, $e];
    }

    /** Save a moved row; the unique key refusing it is taken. */
    private function save(Appointment $row, string $taken = self::TAKEN): void
    {
        try {
            $row->save();
        } catch (QueryException $e) {
            if (self::duplicate($e)) throw new BookingError('taken', $taken);
            throw $e;
        }
    }

    /** Spec 444: the booking with this request key on the page (the same desk submit again), or null. */
    private function byRequestKey(string $co, string $page, string $key): ?Appointment
    {
        $ids = AppointmentField::query()->where('key', 'request_key')->where('value', $key)->limit(10)->pluck('appointment_id')->all();
        if ($ids === []) return null;
        $q = Appointment::query()->whereIn('id', $ids)->where('page_key', Company::pageKey($page))->orderBy('id');

        return Company::scopeHost($q, 'host_scope', $co)->first();
    }

    /** Spec 444: the desk form's request key (8 to 64 letters, digits, - or _), or null when none is sent. */
    private static function requestKey(mixed $v): ?string
    {
        if ($v === null || $v === '') return null;
        if (!is_string($v) || !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $v)) throw BookingError::invalid('Request key: 8 to 64 letters, digits, - or _.');

        return $v;
    }

    /** Spec 444: the desk's duration: none = the service's minutes; else 15 minutes to 8 hours in 15-minute steps (or the service's own). */
    private static function duration(BookingService $service, mixed $v): int
    {
        if ($v === null || $v === '') return (int) $service->duration_min;
        $d = is_int($v) || (is_string($v) && ctype_digit(trim($v))) ? (int) $v : null;
        if ($d === (int) $service->duration_min) return $d;
        if ($d === null || $d < self::MIN_DURATION || $d > self::MAX_DURATION || $d % 15 !== 0) throw BookingError::invalid('Duration: 15 minutes to 8 hours, in 15-minute steps.');

        return $d;
    }

    private static function given(array $in, string $key): bool
    {
        return array_key_exists($key, $in) && $in[$key] !== null && $in[$key] !== '';
    }

    /** @return array<string, string> the booking's custom field values (not the system's rows) */
    private function customFields(int $id): array
    {
        return AppointmentField::query()->where('appointment_id', $id)->whereNotIn('key', Appointment::SYSTEM_FIELDS)->orderBy('id')->pluck('value', 'key')->all();
    }

    /** Spec 444: what the history compares: the values people see (names, not ids; "Y-m-d H:i" times). */
    private function snapshot(Appointment $a, ?array $fields = null): array
    {
        $service = $a->service_id ? BookingService::query()->whereKey($a->service_id)->value('name') : null;
        $staff = $a->staff_id ? BookingStaff::query()->whereKey($a->staff_id)->first()?->label() : null;
        $out = [
            'customer_name' => (string) $a->customer_name, 'phone' => $a->phone !== null ? (string) $a->phone : null, 'notes' => $a->notes !== null ? (string) $a->notes : null,
            'service' => $service !== null ? (string) $service : null, 'staff' => $staff, 'starts_at' => $a->starts_at->format('Y-m-d H:i'),
            'ends_at' => $a->ends_at->format('Y-m-d H:i'), 'duration_min' => (int) $a->duration_min,
        ];
        if ($a->isBlock()) unset($out['customer_name'], $out['phone'], $out['service']);
        foreach ($fields ?? $this->customFields((int) $a->id) as $k => $v) $out['field.' . $k] = (string) $v;

        return array_filter($out, fn ($v) => $v !== null && $v !== '');
    }

    /** @return array<string, array{0: mixed, 1: mixed}> field => [from, to] for what differs */
    private static function diff(array $before, array $after): array
    {
        $out = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $k) {
            if (($before[$k] ?? null) !== ($after[$k] ?? null)) $out[$k] = [$before[$k] ?? null, $after[$k] ?? null];
        }
        if (isset($out['starts_at']) || isset($out['duration_min'])) unset($out['ends_at']);

        return $out;
    }

    /** Spec 444: a history row (append-only). $label: "System"; else the user's name, or "Messenger" with no user. */
    private function log(Appointment $a, string $action, array $changes, ?int $userId, ?string $label = null): void
    {
        $label ??= $userId === null ? self::MESSENGER : (string) (\App\Models\User::query()->whereKey($userId)->value('name') ?: 'User #' . $userId);
        AppointmentHistory::create(['appointment_id' => $a->id, 'at' => now()->format('Y-m-d H:i:s'), 'by_user_id' => $userId, 'by_label' => mb_substr($label, 0, 80),
            'action' => $action, 'changes' => $changes !== [] ? $changes : null]);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the day and the start */
    private function when(mixed $date, mixed $time): array
    {
        $day = OpenTimes::day($date);
        if ($day === null) throw BookingError::invalid('Date: a date like 2026-12-18 or Dec 18.');
        $start = OpenTimes::time($day, $time);
        if ($start === null) throw BookingError::invalid('Time: a time like 9:00 AM.');

        return [$day, $start];
    }

    /** The service's custom field values: its keys only, text, cut; a required one that is empty is refused. */
    private function fields(BookingService $service, array $given): array
    {
        $out = [];
        foreach ((array) ($service->fields ?? []) as $f) {
            $key = (string) ($f['key'] ?? '');
            if ($key === '' || in_array($key, Appointment::SYSTEM_FIELDS, true)) continue;
            $v = self::text($given[$key] ?? null, self::MAX_VALUE, true);
            if ($v === '' && !empty($f['required'])) throw BookingError::invalid('"' . ($f['label'] ?? $key) . '" is missing.');
            if ($v !== '') $out[$key] = $v;
        }

        return $out;
    }

    /**
     * Set the reminder of a new or moved booking (the caller saves). $keepOff: staff turned it off; it stays off.
     * Amendment 412-3 (b): a start nearer than the reminder lead gets its reminder at once (reminder time = now, sent by the
     * next bookings:remind run, every minute); otherwise at the lead, as before. A start the reminder was already sent for
     * is not reminded again (status sent); a moved booking gets one reminder for its new time.
     */
    private function schedule(Appointment $a, array $cfg, bool $keepOff = false): void
    {
        if ($keepOff) return;
        $start = CarbonImmutable::parse(($a->starts_at instanceof \DateTimeInterface ? $a->starts_at->format('Y-m-d H:i:s') : (string) $a->starts_at), OpenTimes::TZ);
        $at = $start->subMinutes($cfg['reminder_lead_min']);
        if ($at->lt(now())) $at = CarbonImmutable::now(OpenTimes::TZ)->startOfMinute();
        if (in_array($start->format('Y-m-d H:i'), $a->remindedStarts(), true)) {
            $a->reminder_status = 'sent';
            $a->reminder_error = null;

            return;
        }
        // Spec 447: a preset picked for the booking: its time before the start (custom: the time kept), skipped when that
        // time has already passed (never sent late, never at once); no preset = the page's reminder, as before.
        $preset = $a->exists && $a->psid !== null && $a->psid !== '' ? $this->presetOf((int) $a->id) : null;
        if ($preset !== null) {
            if ($preset === 'custom') {
                $at = $a->reminder_at ? CarbonImmutable::parse($a->reminder_at->format('Y-m-d H:i:s'), OpenTimes::TZ) : null;
                $why = $at === null || !$at->lt($start) ? self::CUSTOM_LATE : ($at->lt(now()->startOfMinute()) ? self::PAST : null);
            } else {
                $at = $start->subMinutes((int) self::PRESETS[$preset][0]);
                $why = $at->lt(now()->startOfMinute()) ? self::PAST : null;
            }
            $a->reminder_at = ($at ?? $start)->format('Y-m-d H:i:s');
            $a->reminder_status = $why === null ? 'scheduled' : 'skipped';
            $a->reminder_error = $why;

            return;
        }
        $why = match (true) {
            $a->psid === null || $a->psid === '' => 'no Messenger customer',
            $cfg['reminder_lead_min'] <= 0 => 'reminders are off for the page',
            $start->lte(now()) => 'the booking time has passed',
            default => null,
        };
        $a->reminder_at = $at->format('Y-m-d H:i:s');
        $a->reminder_status = $why === null ? 'scheduled' : 'off';
        $a->reminder_error = $why;
    }

    /** The page's Facebook page id (botcake.page_id), for the inbox link and the reminder; null without one. */
    private function pageId(string $page): ?string
    {
        $id = trim((string) $this->pages->get($page, 'botcake', 'page_id'));

        return ctype_digit($id) ? $id : null;
    }

    /** One line (or, with $lines, several), trimmed, valid UTF-8, at most $max characters. */
    public static function text(mixed $v, int $max, bool $lines = false): string
    {
        if (!is_scalar($v)) return '';
        $v = mb_scrub((string) $v, 'UTF-8');
        $v = $lines ? (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) : (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v);

        return mb_substr(trim($v), 0, $max);
    }

    public static function loose(string $v): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $v)));
    }

    private static function duplicate(QueryException $e): bool
    {
        $code = (string) ($e->errorInfo[1] ?? '');

        return $code === '1062' || $code === '19' || $code === '2067' || str_contains(strtolower($e->getMessage()), 'unique');
    }
}
