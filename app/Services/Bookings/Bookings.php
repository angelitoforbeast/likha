<?php

namespace App\Services\Bookings;

use App\Models\Appointment;
use App\Models\AppointmentField;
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
 */
class Bookings
{
    public const MAX_NAME = 120;
    public const MAX_PHONE = 40;
    public const MAX_NOTES = 1000;
    public const MAX_REASON = 300;
    public const MAX_VALUE = 500;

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

    // ---- writes ----

    /**
     * Book. $in: customer_name, date, time, service (name or id), staff (optional), psid, phone, notes, fields (key =>
     * value: the service's custom fields; other keys are dropped). $source: messenger | manual.
     */
    public function book(string $co, string $page, array $in, string $source, ?int $userId = null): Appointment
    {
        $cfg = $this->settings->of($page);
        if (!$cfg['enabled']) throw new BookingError('off', 'Bookings are off for this page.');
        $service = $this->service($co, $page, $in['service'] ?? null);
        $staff = $this->staff($co, $page, $in['staff'] ?? null);
        $name = self::text($in['customer_name'] ?? null, self::MAX_NAME);
        if ($name === '') throw BookingError::invalid('Customer name is missing.');
        [$day, $start] = $this->when($in['date'] ?? null, $in['time'] ?? null);
        $psid = self::text($in['psid'] ?? null, 40);
        if ($psid !== '' && !ctype_digit($psid)) $psid = '';
        $fields = $this->fields($service, (array) ($in['fields'] ?? []));
        $phone = self::text($in['phone'] ?? null, self::MAX_PHONE);
        $notes = self::text($in['notes'] ?? null, self::MAX_NOTES, true);

        $a = DB::transaction(function () use ($co, $page, $service, $staff, $day, $start, $name, $psid, $phone, $notes, $fields, $source, $userId, $cfg) {
            $staffId = $this->openStaff($co, $page, $service, $staff, $day, $start);
            try {
                $a = Appointment::create([
                    'page_key' => Company::pageKey($page), 'page_name' => $page, 'page_id' => $this->pageId($page), 'service_id' => $service->id, 'staff_id' => $staffId,
                    'psid' => $psid !== '' ? $psid : null, 'customer_name' => $name, 'phone' => $phone !== '' ? $phone : null,
                    'starts_at' => $start->format('Y-m-d H:i:s'), 'ends_at' => $start->addMinutes((int) $service->duration_min)->format('Y-m-d H:i:s'),
                    'duration_min' => (int) $service->duration_min, 'status' => $source === 'manual' || $cfg['auto_confirm'] ? 'confirmed' : 'pending',
                    'source' => $source === 'manual' ? 'manual' : 'messenger', 'notes' => $notes !== '' ? $notes : null, 'clash' => false, 'slot_hold' => 1,
                    'reminder_status' => 'off', 'created_by' => $userId, 'updated_by' => $userId,
                ] + Company::hostColumns($co));
            } catch (QueryException $e) {
                if (self::duplicate($e)) throw new BookingError('taken', 'That time was just taken. Pick another time.');
                throw $e;
            }
            foreach ($fields as $k => $v) AppointmentField::create(['appointment_id' => $a->id, 'key' => $k, 'value' => $v]);
            $this->schedule($a, $cfg);
            $a->save();

            return $a;
        });

        return $a->fresh();
    }

    /** Move a booking to another date, time and (optionally) staff member, at an open time; the reminder moves with it. */
    public function reschedule(string $co, Appointment $a, mixed $date, mixed $time, mixed $staffRef = null, ?int $userId = null): Appointment
    {
        if (!$a->active()) throw BookingError::invalid('Only a pending or confirmed booking can be rescheduled.');
        $page = (string) $a->page_name;
        $service = $this->service($co, $page, (string) $a->service_id, false);
        $staff = $staffRef === null || $staffRef === '' ? null : $this->staff($co, $page, $staffRef);
        [$day, $start] = $this->when($date, $time);

        DB::transaction(function () use ($co, $a, $page, $service, $staff, $day, $start, $userId) {
            $staffId = $this->openStaff($co, $page, $service, $staff, $day, $start, $a->id, $staff === null ? $a->staff_id : null);
            $a->fill(['starts_at' => $start->format('Y-m-d H:i:s'), 'ends_at' => $start->addMinutes((int) $a->duration_min)->format('Y-m-d H:i:s'),
                'staff_id' => $staffId, 'clash' => false, 'updated_by' => $userId]);
            // Amendment 412-3 (b): a sent reminder was for the old time; the new time gets its own (never twice for one time).
            $this->schedule($a, $this->settings->of($page), $a->reminder_status === 'off' && $a->reminder_error === 'off by staff');
            try {
                $a->save();
            } catch (QueryException $e) {
                if (self::duplicate($e)) throw new BookingError('taken', 'That time was just taken. Pick another time.');
                throw $e;
            }
        });

        return $a->fresh();
    }

    /** confirm | cancel | no_show | done */
    public function setStatus(Appointment $a, string $action, mixed $reason = null, ?int $userId = null): Appointment
    {
        $to = ['confirm' => 'confirmed', 'cancel' => 'cancelled', 'no_show' => 'no_show', 'done' => 'done'][$action] ?? null;
        if ($to === null) throw BookingError::invalid('Action: confirm, cancel, no_show, done, reschedule or reminder.');
        if ($a->status === 'cancelled') throw BookingError::invalid('This booking is cancelled.');
        if ($to === 'confirmed' && $a->status !== 'pending') throw BookingError::invalid('Only a pending booking can be confirmed.');
        $a->status = $to;
        $a->updated_by = $userId;
        if ($to === 'cancelled') {
            $a->slot_hold = null; // frees the time
            $a->clash = false;
            $a->cancel_reason = self::text($reason, self::MAX_REASON) ?: null;
            if ($a->reminder_status !== 'sent') $a->reminder_status = 'off';
        }
        if (in_array($to, ['no_show', 'done'], true) && $a->reminder_status === 'scheduled') $a->reminder_status = 'off';
        $a->save();

        return $a->fresh();
    }

    /** Edit reminder: a new time (Manila "YYYY-MM-DD HH:MM", before the booking) or off. */
    public function setReminder(Appointment $a, mixed $at, bool $off, ?int $userId = null): Appointment
    {
        if ($a->reminder_status === 'sent') throw BookingError::invalid('The reminder was already sent.');
        if ($off) {
            $a->fill(['reminder_status' => 'off', 'reminder_error' => 'off by staff', 'updated_by' => $userId])->save();

            return $a->fresh();
        }
        if (!$a->active()) throw BookingError::invalid('Only a pending or confirmed booking has a reminder.');
        if ($a->psid === null || $a->psid === '') throw BookingError::invalid('This booking has no Messenger customer to remind.');
        $t = null;
        try {
            $t = is_string($at) && trim($at) !== '' ? CarbonImmutable::parse($at, OpenTimes::TZ) : null;
        } catch (\Throwable) {
        }
        if ($t === null) throw BookingError::invalid('Reminder: a date and time like 2026-12-09 09:00.');
        if ($t->lte(now()) || $t->gte(CarbonImmutable::parse($a->starts_at->format('Y-m-d H:i:s'), OpenTimes::TZ))) {
            throw BookingError::invalid('Reminder: a time after now and before the booking.');
        }
        $a->fill(['reminder_at' => $t->format('Y-m-d H:i:s'), 'reminder_status' => 'scheduled', 'reminder_error' => null, 'updated_by' => $userId])->save();

        return $a->fresh();
    }

    // ---- inside ----

    /**
     * The staff member who gets the booking at $start: the one asked for, or the first free one by sort (the open time's).
     * Locks the eligible staff rows (a second booking of the page waits here). A time no one is free at: taken when a
     * booking holds it, else outside_hours.
     */
    private function openStaff(string $co, string $page, BookingService $service, ?BookingStaff $staff, CarbonImmutable $day, CarbonImmutable $start, ?int $ignore = null, ?int $prefer = null): int
    {
        $eligible = $this->times->eligible($co, Company::pageKey($page), (int) $service->id, $staff);
        if ($eligible->isEmpty()) throw new BookingError('outside_hours', $staff ? 'That staff member does not do this service.' : 'No staff member does this service.');
        BookingStaff::query()->whereIn('id', $eligible->pluck('id'))->lockForUpdate()->get(['id']);
        $open = [];
        foreach ($eligible as $s) {
            foreach ($this->times->times($co, $page, $day->toDateString(), $service, $s, $ignore) as $o) {
                if ($o['at']->eq($start)) $open[] = (int) $s->id;
            }
        }
        if ($open !== []) return $prefer !== null && in_array($prefer, $open, true) ? $prefer : $open[0];
        $held = $this->times->busy($co, Company::pageKey($page), $eligible->pluck('id')->all(), $day, $ignore);
        $end = $start->addMinutes((int) $service->duration_min);
        foreach ($held as $list) foreach ($list as [$bs, $be]) if ($bs->lt($end) && $be->gt($start)) throw new BookingError('taken', 'That time was just taken. Pick another time.');

        throw new BookingError('outside_hours', 'That time is not open. Pick one of the open times.');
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
            if ($key === '') continue;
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
