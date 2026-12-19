<?php

namespace App\Services\Bookings;

use App\Models\Appointment;
use App\Models\BookingService;
use App\Models\BookingStaff;
use App\Models\StaffHour;
use App\Support\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Spec 412: the setup of an Appointments page: services, staff, each staff member's weekly hours and dated changes (a day
 * off, other hours), and the clash rule. An hours change that leaves bookings outside the hours is refused until it is
 * confirmed (the refusal lists them: "3 bookings on Dec 24 fall outside your hours"); once saved, those bookings are marked
 * clash until they are rescheduled, moved to another staff member or cancelled.
 */
class BookingSetup
{
    public const COLORS = ['green' => '#16a34a', 'blue' => '#2563eb', 'violet' => '#7c3aed', 'amber' => '#d97706', 'rose' => '#e11d48', 'teal' => '#0d9488', 'slate' => '#475569', 'pink' => '#db2777'];
    public const MAX_SERVICES = 60;
    public const MAX_STAFF = 60;
    public const MAX_FIELDS = 12;
    public const MAX_RANGES = 6;
    public const MAX_DATES = 120;
    /** Spec 444: the most minutes kept free after a service. */
    public const MAX_BUFFER = 240;

    public function __construct(private OpenTimes $times)
    {
    }

    /** @return list<BookingService> */
    public function services(string $co, string $page, bool $activeOnly = false): array
    {
        $q = BookingService::query()->where('page_key', Company::pageKey($page))->when($activeOnly, fn ($w) => $w->where('active', true))->orderBy('sort')->orderBy('id');

        return Company::scopeHost($q, 'host_scope', $co)->get()->all();
    }

    /** @return list<BookingStaff> */
    public function staff(string $co, string $page, bool $activeOnly = false): array
    {
        $q = BookingStaff::query()->where('page_key', Company::pageKey($page))->when($activeOnly, fn ($w) => $w->where('active', true))->orderBy('sort')->orderBy('id');

        return Company::scopeHost($q, 'host_scope', $co)->get()->all();
    }

    public function oneStaff(string $co, string $page, int $id): BookingStaff
    {
        $q = BookingStaff::query()->whereKey($id)->where('page_key', Company::pageKey($page));
        $s = Company::scopeHost($q, 'host_scope', $co)->first();
        if ($s === null) throw new BookingError('not_found', 'No such staff member on this page.');

        return $s;
    }

    /**
     * Save the page's services: the list in its order; an entry with an id changes that service, one without adds it; a
     * service left out is turned off (never deleted: bookings name it).
     */
    public function saveServices(string $co, string $page, mixed $list, ?int $userId): void
    {
        if (!is_array($list) || !array_is_list($list)) throw BookingError::invalid('Services: a list.');
        if (count($list) > self::MAX_SERVICES) throw BookingError::invalid('At most ' . self::MAX_SERVICES . ' services.');
        $have = collect($this->services($co, $page))->keyBy('id');
        $clean = [];
        $names = [];
        foreach ($list as $i => $s) {
            if (!is_array($s)) throw BookingError::invalid('Service ' . ($i + 1) . ': an object.');
            $n = $i + 1;
            $name = Bookings::text($s['name'] ?? null, 80);
            if ($name === '') throw BookingError::invalid("Service {$n}: a name.");
            if (isset($names[Bookings::loose($name)])) throw BookingError::invalid("Service {$n}: \"{$name}\" is there twice.");
            $names[Bookings::loose($name)] = true;
            $dur = filter_var($s['duration_min'] ?? null, FILTER_VALIDATE_INT);
            if ($dur === false || $dur < 5 || $dur > 600) throw BookingError::invalid("Service {$n}: duration from 5 to 600 minutes.");
            // Spec 444: the buffer after the service (blank = none).
            $buffer = ($s['buffer_min'] ?? null) === null || ($s['buffer_min'] ?? '') === '' ? 0 : filter_var($s['buffer_min'], FILTER_VALIDATE_INT);
            if ($buffer === false || $buffer < 0 || $buffer > self::MAX_BUFFER) throw BookingError::invalid("Service {$n}: buffer from 0 to " . self::MAX_BUFFER . " minutes.");
            $price = $s['price'] ?? null;
            if ($price !== null && $price !== '') {
                if (!is_numeric($price) || (float) $price < 0 || (float) $price > 10000000) throw BookingError::invalid("Service {$n}: price is a number (or blank).");
                $price = round((float) $price, 2);
            } else {
                $price = null;
            }
            $color = is_string($s['color'] ?? null) && isset(self::COLORS[$s['color']]) ? $s['color'] : array_keys(self::COLORS)[$i % count(self::COLORS)];
            $id = isset($s['id']) && $s['id'] !== null && $s['id'] !== '' ? filter_var($s['id'], FILTER_VALIDATE_INT) : null;
            if ($id === false || ($id !== null && !$have->has($id))) throw BookingError::invalid("Service {$n}: not a service of this page.");
            $clean[] = ['id' => $id, 'name' => $name, 'duration_min' => $dur, 'buffer_min' => $buffer, 'price' => $price, 'color' => $color,
                'active' => !array_key_exists('active', $s) || filter_var($s['active'], FILTER_VALIDATE_BOOLEAN), 'sort' => $i + 1, 'fields' => self::cleanFields($s['fields'] ?? [], $n)];
        }
        DB::transaction(function () use ($co, $page, $clean, $have, $userId) {
            $kept = [];
            foreach ($clean as $c) {
                $id = $c['id'];
                unset($c['id']);
                if ($id !== null) {
                    $have[$id]->fill($c + ['updated_by' => $userId])->save();
                    $kept[] = $id;
                } else {
                    $kept[] = BookingService::create($c + ['page_key' => Company::pageKey($page), 'page_name' => $page, 'created_by' => $userId, 'updated_by' => $userId] + Company::hostColumns($co))->id;
                }
            }
            foreach ($have as $id => $s) if (!in_array($id, $kept, true) && $s->active) $s->fill(['active' => false, 'updated_by' => $userId])->save();
        });
    }

    /** [{key, label, required}] from the form: key = letters, digits and _ (made from the label when blank). */
    public static function cleanFields(mixed $fields, int $n): array
    {
        if (!is_array($fields)) return [];
        if (count($fields) > self::MAX_FIELDS) throw BookingError::invalid("Service {$n}: at most " . self::MAX_FIELDS . ' custom fields.');
        $out = [];
        foreach ($fields as $f) {
            if (!is_array($f)) continue;
            $label = Bookings::text($f['label'] ?? null, 60);
            $key = Bookings::text($f['key'] ?? null, 40);
            if ($label === '' && $key === '') continue;
            $key = trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower($key !== '' ? $key : $label)), '_');
            if ($key === '' || !preg_match('/^[a-z][a-z0-9_]{0,39}$/', $key)) throw BookingError::invalid("Service {$n}: a custom field key starts with a letter (letters, digits, _).");
            if (in_array($key, ['page', 'psid', 'customer_name', 'phone', 'service', 'staff', 'date', 'time', 'notes', 'id', 'status', 'lookup', 'action', 'reason', ...Appointment::SYSTEM_FIELDS], true)) {
                throw BookingError::invalid("Service {$n}: \"{$key}\" is a booking's own field; pick another key.");
            }
            if (isset($out[$key])) throw BookingError::invalid("Service {$n}: the custom field \"{$key}\" is there twice.");
            $out[$key] = ['key' => $key, 'label' => $label !== '' ? $label : ucfirst(str_replace('_', ' ', $key)), 'required' => !empty($f['required'])];
        }

        return array_values($out);
    }

    /** Save the page's staff (as services: ids change, no id adds, left out = turned off). */
    public function saveStaff(string $co, string $page, mixed $list, ?int $userId): void
    {
        if (!is_array($list) || !array_is_list($list)) throw BookingError::invalid('Staff: a list.');
        if (count($list) > self::MAX_STAFF) throw BookingError::invalid('At most ' . self::MAX_STAFF . ' staff members.');
        $have = collect($this->staff($co, $page))->keyBy('id');
        $serviceIds = array_map(fn ($s) => (int) $s->id, $this->services($co, $page));
        $clean = [];
        foreach ($list as $i => $s) {
            if (!is_array($s)) throw BookingError::invalid('Staff ' . ($i + 1) . ': an object.');
            $n = $i + 1;
            $name = Bookings::text($s['name'] ?? null, 80);
            if ($name === '') throw BookingError::invalid("Staff {$n}: a name.");
            $id = isset($s['id']) && $s['id'] !== null && $s['id'] !== '' ? filter_var($s['id'], FILTER_VALIDATE_INT) : null;
            if ($id === false || ($id !== null && !$have->has($id))) throw BookingError::invalid("Staff {$n}: not a staff member of this page.");
            $uid = isset($s['user_id']) && $s['user_id'] !== null && $s['user_id'] !== '' ? filter_var($s['user_id'], FILTER_VALIDATE_INT) : null;
            if ($uid === false || ($uid !== null && (!\App\Models\User::whereKey($uid)->exists() || Company::ofUser($uid) !== $co))) throw BookingError::invalid("Staff {$n}: the linked user is not a user of this company.");
            $svc = array_values(array_unique(array_map('intval', array_filter((array) ($s['services'] ?? []), fn ($x) => is_numeric($x)))));
            if (array_diff($svc, $serviceIds)) throw BookingError::invalid("Staff {$n}: a service that is not this page's.");
            $clean[] = ['id' => $id, 'name' => $name, 'title' => Bookings::text($s['title'] ?? null, 30) ?: null, 'user_id' => $uid, 'services' => $svc,
                'active' => !array_key_exists('active', $s) || filter_var($s['active'], FILTER_VALIDATE_BOOLEAN), 'sort' => $i + 1];
        }
        DB::transaction(function () use ($co, $page, $clean, $have) {
            $kept = [];
            foreach ($clean as $c) {
                $id = $c['id'];
                unset($c['id']);
                if ($id !== null) {
                    $have[$id]->fill($c)->save();
                    $kept[] = $id;
                } else {
                    $kept[] = BookingStaff::create($c + ['page_key' => Company::pageKey($page), 'page_name' => $page] + Company::hostColumns($co))->id;
                }
            }
            foreach ($have as $id => $s) if (!in_array($id, $kept, true) && $s->active) $s->fill(['active' => false])->save();
        });
    }

    /** @return array{weekly: array<int, list<array{start: string, end: string}>>, dates: list<array{date: string, off: bool, ranges: list<array{start: string, end: string}>, note: ?string}>} */
    public function hours(BookingStaff $s): array
    {
        $weekly = array_fill(0, 7, []);
        $dates = [];
        foreach (StaffHour::query()->where('staff_id', $s->id)->orderBy('date')->orderBy('weekday')->orderBy('start_time')->get() as $r) {
            $range = $r->off ? null : ['start' => substr((string) $r->start_time, 0, 5), 'end' => substr((string) $r->end_time, 0, 5)];
            if ($r->date === null) {
                if ($range) $weekly[(int) $r->weekday][] = $range;
                continue;
            }
            $d = substr((string) $r->date, 0, 10);
            $dates[$d] ??= ['date' => $d, 'off' => false, 'ranges' => [], 'note' => null];
            if ($r->off) $dates[$d]['off'] = true;
            elseif ($range) $dates[$d]['ranges'][] = $range;
            if ($r->note) $dates[$d]['note'] = (string) $r->note;
        }

        return ['weekly' => $weekly, 'dates' => array_values($dates)];
    }

    /**
     * Save a staff member's hours. $in: weekly (weekday 0-6 => [{start, end}], replaces the whole week when given), dates
     * ([{date, off, ranges, note}], each replaces that date; off false with no ranges = back to the weekly hours).
     * Bookings it would leave outside the hours: refused (BookingError clashes, listing them) unless $confirm; with
     * $confirm saved and marked clash. @return array{clashes: int}
     */
    public function saveHours(string $co, BookingStaff $s, array $in, bool $confirm): array
    {
        $weekly = array_key_exists('weekly', $in) ? $this->cleanWeekly($in['weekly']) : null;
        $dates = array_key_exists('dates', $in) ? $this->cleanDates($in['dates']) : [];
        if ($weekly === null && $dates === []) throw BookingError::invalid('Hours: give weekly hours or dates.');

        $apply = function () use ($s, $weekly, $dates) {
            if ($weekly !== null) {
                StaffHour::query()->where('staff_id', $s->id)->whereNull('date')->delete();
                foreach ($weekly as $day => $ranges) foreach ($ranges as $r) StaffHour::create(['staff_id' => $s->id, 'weekday' => $day, 'start_time' => $r['start'], 'end_time' => $r['end'], 'off' => false]);
            }
            foreach ($dates as $d) {
                StaffHour::query()->where('staff_id', $s->id)->where('date', $d['date'])->delete();
                if ($d['off']) StaffHour::create(['staff_id' => $s->id, 'date' => $d['date'], 'off' => true, 'note' => $d['note']]);
                else foreach ($d['ranges'] as $r) StaffHour::create(['staff_id' => $s->id, 'date' => $d['date'], 'start_time' => $r['start'], 'end_time' => $r['end'], 'off' => false, 'note' => $d['note']]);
            }
        };

        // The bookings left outside: the change applied inside a transaction that is always rolled back.
        DB::beginTransaction();
        try {
            $apply();
            $outside = $this->outside($co, $s);
        } finally {
            DB::rollBack();
        }
        if ($outside !== [] && !$confirm) {
            throw new BookingError('clashes', self::clashLine($outside), ['clashes' => $outside]);
        }
        DB::transaction(function () use ($apply, $co, $s) {
            $apply();
            $this->markClashes($co, $s);
        });

        return ['clashes' => count($outside)];
    }

    /** "3 bookings on Dec 24 fall outside your hours" (by day, the first three days). */
    public static function clashLine(array $outside): string
    {
        $byDay = [];
        foreach ($outside as $o) $byDay[$o['day']] = ($byDay[$o['day']] ?? 0) + 1;
        $parts = [];
        foreach (array_slice($byDay, 0, 3, true) as $day => $n) $parts[] = $n . ' booking' . ($n === 1 ? '' : 's') . ' on ' . $day;
        $more = count($byDay) > 3 ? ' and more' : '';

        return implode(', ', $parts) . $more . (count($outside) === 1 ? ' falls' : ' fall') . ' outside these hours. Save anyway? They will be marked until you reschedule, move or cancel them.';
    }

    /** Mark the staff member's future active bookings: clash = outside the hours now. */
    public function markClashes(string $co, BookingStaff $s): void
    {
        $ids = array_column($this->outside($co, $s), 'id');
        $q = Appointment::query()->where('staff_id', $s->id)->whereIn('status', Appointment::ACTIVE)->where('starts_at', '>=', now()->startOfDay()->format('Y-m-d H:i:s'));
        Company::scopeHost($q, 'host_scope', $co);
        (clone $q)->whereIn('id', $ids ?: [0])->update(['clash' => true]);
        (clone $q)->whereNotIn('id', $ids ?: [0])->where('clash', true)->update(['clash' => false]);
    }

    /** The staff member's active bookings from today on that do not fit their hours. @return list<array{id: int, day: string, time: string}> */
    public function outside(string $co, BookingStaff $s): array
    {
        $q = Appointment::query()->where('staff_id', $s->id)->whereIn('status', Appointment::ACTIVE)->where('starts_at', '>=', now()->startOfDay()->format('Y-m-d H:i:s'))
            ->orderBy('starts_at')->limit(2000);
        Company::scopeHost($q, 'host_scope', $co);
        $out = [];
        foreach ($q->get(['id', 'starts_at', 'duration_min']) as $a) {
            $start = CarbonImmutable::parse($a->starts_at->format('Y-m-d H:i:s'), OpenTimes::TZ);
            if (!$this->times->fits((int) $s->id, $start, (int) $a->duration_min)) $out[] = ['id' => (int) $a->id, 'day' => $start->format('M j'), 'time' => OpenTimes::label($start)];
        }

        return $out;
    }

    /** @return array<int, list<array{start: string, end: string}>> */
    private function cleanWeekly(mixed $w): array
    {
        if (!is_array($w)) throw BookingError::invalid('Weekly hours: weekday (0 = Sunday .. 6) => ranges.');
        $out = array_fill(0, 7, []);
        foreach ($w as $day => $ranges) {
            if (!is_numeric($day) || (int) $day < 0 || (int) $day > 6) throw BookingError::invalid('Weekly hours: weekdays are 0 (Sunday) to 6 (Saturday).');
            $out[(int) $day] = self::cleanRanges($ranges, 'Weekly hours');
        }

        return $out;
    }

    private function cleanDates(mixed $dates): array
    {
        if (!is_array($dates) || !array_is_list($dates)) throw BookingError::invalid('Dates: a list.');
        if (count($dates) > self::MAX_DATES) throw BookingError::invalid('At most ' . self::MAX_DATES . ' dates at once.');
        $out = [];
        foreach ($dates as $d) {
            $date = is_array($d) && is_string($d['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d['date']) ? $d['date'] : null;
            if ($date === null || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) throw BookingError::invalid('Dates: each needs a date like 2026-12-24.');
            $off = !empty($d['off']);
            $out[$date] = ['date' => $date, 'off' => $off, 'ranges' => $off ? [] : self::cleanRanges($d['ranges'] ?? [], $date), 'note' => Bookings::text($d['note'] ?? null, 120) ?: null];
        }

        return array_values($out);
    }

    /** @return list<array{start: string, end: string}> sorted, not overlapping */
    private static function cleanRanges(mixed $ranges, string $what): array
    {
        if (!is_array($ranges)) throw BookingError::invalid($what . ': ranges like {start: "09:00", end: "12:00"}.');
        if (count($ranges) > self::MAX_RANGES) throw BookingError::invalid($what . ': at most ' . self::MAX_RANGES . ' ranges a day.');
        $out = [];
        foreach ($ranges as $r) {
            $s = is_array($r) ? self::hm($r['start'] ?? null) : null;
            $e = is_array($r) ? self::hm($r['end'] ?? null) : null;
            if ($s === null || $e === null || $e <= $s) throw BookingError::invalid($what . ': each range has a start before its end (HH:MM).');
            $out[] = ['start' => $s, 'end' => $e];
        }
        usort($out, fn ($a, $b) => strcmp($a['start'], $b['start']));
        for ($i = 1; $i < count($out); $i++) if ($out[$i]['start'] < $out[$i - 1]['end']) throw BookingError::invalid($what . ': the ranges overlap.');

        return $out;
    }

    private static function hm(mixed $v): ?string
    {
        if (!is_string($v) || !preg_match('/^(\d{1,2}):(\d{2})$/', trim($v), $m) || (int) $m[2] > 59 || (int) $m[1] > 24 || ((int) $m[1] === 24 && (int) $m[2] > 0)) return null;

        return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
    }
}
