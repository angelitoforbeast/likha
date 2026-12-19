<?php

namespace App\Services\Bookings;

use App\Models\Appointment;
use App\Models\AppointmentField;
use App\Models\BookingStaff;
use App\Support\Company;
use Carbon\CarbonImmutable;

/**
 * Spec 446: the front desk's views of a page, read only, from the existing tables (no new table): the Day view (one
 * column per staff member, 15-minute rows over the page's hours), the List view (search and filters over at most
 * MAX_DAYS days), Needs attention (the bookings from today on that need the desk) and the Available slots panel (the
 * open times of OpenTimes, the one checker). Every read keeps to the page and the company (Company::scopeHost on the
 * statement); the page itself is the person's (BookingDesk::page). The cards are BookingView::cards (spec 444's card),
 * so every view opens the same card. Every value is plain text; the screen puts it in as text.
 */
class BookingDeskViews
{
    public const STEP = 15;
    public const MAX_DAYS = 93;
    public const LIST_DAYS = 30;
    public const MAX_ROWS = 2000;
    public const MAX_CARDS = 300;
    public const MAX_SEARCH = 100;
    public const ATTENTION_DAYS = 93;
    public const GROUP_CARDS = 100;
    public const NEXT_DAYS = 31;
    /** Spec 447's contract: the reply to a reminder, an appointment_fields row with this key. */
    public const REPLY_KEY = 'reply_status';
    public const NO_REPLY_AFTER_MIN = 120;
    public const GROUPS = [
        'no_reply' => ['No reply to the reminder', 'Reminder sent over 2 hours ago, still awaiting a reply.'],
        'reschedule' => ['Reschedule requested', 'The patient asked for another time in Messenger.'],
        'missing_fields' => ['Missing required fields', 'A required custom field of the service is blank.'],
        'conflict' => ['Conflict', 'Outside the staff member’s hours. Edit or cancel it.'],
        'reminder' => ['Reminder failed or skipped', 'The Messenger reminder did not go out.'],
        'pending_hold' => ['Pending past half its hold', 'Not confirmed yet; its hold on the time ends soon.'],
    ];

    public function __construct(private BookingView $view, private BookingSetup $setup, private OpenTimes $times, private BookingSettings $settings, private Bookings $bookings)
    {
    }

    /**
     * The Day view of $date: the day panel's cards (444's, cancelled ones too: the screen hides them behind a toggle),
     * one column per staff member (the active ones, and an inactive one with an entry that day) with their hours, the grid
     * from the earliest hour to the latest (bookings outside the hours widen it; a block is cut to it), the place of each
     * card (column, from and to in minutes of the day) and the counts of bookings, blocks and cancelled apart.
     */
    public function schedule(string $co, string $page, string $date): array
    {
        $d = $this->view->day($co, $page, $date);
        $day = OpenTimes::day($date);
        $staff = $this->setup->staff($co, $page);
        $ranges = $this->times->ranges(array_map(fn (BookingStaff $s) => (int) $s->id, $staff), $day);
        $used = [];
        foreach ($d['cards'] as $c) $used[(int) ($c['staff']['id'] ?? 0)] = true;

        $columns = [];
        $lo = null;
        $hi = null;
        foreach ($staff as $s) {
            if (!$s->active && !isset($used[(int) $s->id])) continue;
            $hours = [];
            foreach ($ranges[$s->id] ?? [] as [$from, $to]) {
                $hours[] = [$from->format('H:i'), self::hm($day, $to)];
                $lo = min($lo ?? PHP_INT_MAX, self::minutes($day, $from));
                $hi = max($hi ?? 0, self::minutes($day, $to));
            }
            $columns[] = ['id' => (int) $s->id, 'label' => $s->label(), 'active' => (bool) $s->active, 'hours' => $hours, 'off' => $hours === []];
        }
        if (isset($used[0])) $columns[] = ['id' => 0, 'label' => 'No staff member', 'active' => true, 'hours' => [], 'off' => true];

        $spans = [];
        foreach ($d['cards'] as $c) {
            $from = self::minutes($day, CarbonImmutable::parse($c['starts_at'], BookingView::TZ));
            $to = min(1440, $from + max(1, (int) $c['duration_min']));
            $spans[$c['id']] = [$from, $to];
            if ($c['kind'] === 'block') continue; // a block (a whole day too) never stretches the grid
            $lo = min($lo ?? PHP_INT_MAX, $from);
            $hi = max($hi ?? 0, $to);
        }
        $lo ??= 9 * 60;
        $hi ??= 17 * 60;
        if ($hi <= $lo) $hi = min(1440, $lo + 60);
        $start = intdiv($lo, 60) * 60;
        $end = min(1440, (int) ceil($hi / 60) * 60);

        $place = [];
        foreach ($d['cards'] as $c) {
            [$from, $to] = $spans[$c['id']];
            $place[$c['id']] = ['col' => (int) ($c['staff']['id'] ?? 0), 'from' => max($start, min($from, $end - self::STEP)), 'to' => max(min($to, $end), max($start, min($from, $end - self::STEP)) + self::STEP)];
        }
        $rows = [];
        for ($m = $start; $m < $end; $m += self::STEP) $rows[] = sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        $bookings = count(array_filter($d['cards'], fn ($c) => $c['kind'] === 'booking' && $c['status'] !== 'cancelled'));
        $blocks = count(array_filter($d['cards'], fn ($c) => $c['kind'] === 'block'));
        $cancelled = count(array_filter($d['cards'], fn ($c) => $c['kind'] === 'booking' && $c['status'] === 'cancelled'));

        return [
            'page' => $page, 'date' => $d['date'], 'heading' => $d['heading'], 'today' => now(BookingView::TZ)->toDateString(),
            'start' => sprintf('%02d:%02d', intdiv($start, 60), $start % 60), 'end' => sprintf('%02d:%02d', intdiv($end, 60), $end % 60), 'step' => self::STEP,
            'rows' => $rows, 'columns' => $columns, 'cards' => $d['cards'], 'place' => (object) $place,
            'counts' => ['bookings' => $bookings, 'blocks' => $blocks, 'cancelled' => $cancelled],
            'summary' => self::plural($bookings, 'booking') . ' · ' . self::plural($blocks, 'block'),
        ];
    }

    /**
     * The List view: {from, to (Y-m-d, at most MAX_DAYS days; default today and LIST_DAYS on), q (patient, contact, ID,
     * phone, field values; plain text), staff, service (ids), status, source (from their lists), sort (asc | desc by
     * start time)}. Bookings and blocks (an unblocked time is gone), flagged records left out as on the calendar. At most
     * MAX_ROWS rows are read and MAX_CARDS cards returned; `total` counts every match read.
     */
    public function list(string $co, string $page, array $in): array
    {
        $today = now(BookingView::TZ)->toImmutable()->startOfDay();
        $from = self::dateIn($in['from'] ?? null, $today);
        $to = self::dateIn($in['to'] ?? null, $from->addDays(self::LIST_DAYS));
        if ($to->lt($from)) throw BookingError::invalid('Dates: the end is before the start.');
        if ($from->diffInDays($to) + 1 > self::MAX_DAYS) throw BookingError::invalid('Dates: at most ' . self::MAX_DAYS . ' days at a time.');
        $staff = self::idIn($in['staff'] ?? null, 'Staff');
        $service = self::idIn($in['service'] ?? null, 'Service');
        $status = self::oneOf($in['status'] ?? null, array_keys(Appointment::STATUSES), 'Status');
        $source = self::oneOf($in['source'] ?? null, array_keys(Appointment::SOURCES), 'Source');
        $sort = ($in['sort'] ?? '') === 'desc' ? 'desc' : 'asc';
        $search = self::searchIn($in['q'] ?? '');

        $q = Appointment::query()->where('page_key', Company::pageKey($page))
            ->where('starts_at', '>=', $from->format('Y-m-d H:i:s'))->where('starts_at', '<', $to->addDay()->format('Y-m-d H:i:s'))
            ->where(fn ($w) => $w->where('source', '!=', 'block')->orWhere('status', 'blocked'))
            ->when($staff !== null, fn ($w) => $w->where('staff_id', $staff))->when($service !== null, fn ($w) => $w->where('service_id', $service))
            ->when($status !== null, fn ($w) => $w->where('status', $status))->when($source !== null, fn ($w) => $w->where('source', $source))
            ->orderBy('starts_at', $sort)->orderBy('id', $sort)->limit(self::MAX_ROWS + 1);
        Company::scopeHost($q, 'host_scope', $co);
        $list = $q->get();
        $capped = $list->count() > self::MAX_ROWS;
        $list = app(CalendarFields::class)->cardable($page, $list->take(self::MAX_ROWS));
        if ($search !== '' && $list->isNotEmpty()) {
            $fields = AppointmentField::query()->whereIn('appointment_id', $list->pluck('id')->all())->get(['appointment_id', 'key', 'value'])->groupBy('appointment_id');
            $list = $list->filter(function ($a) use ($fields, $search) {
                $texts = [(string) $a->id, (string) $a->customer_name, (string) ($a->phone ?? '')];
                foreach ($fields[$a->id] ?? [] as $f) if ($f->key !== 'request_key') $texts[] = (string) $f->value;
                foreach ($texts as $t) if ($t !== '' && mb_stripos($t, $search) !== false) return true;

                return false;
            })->values();
        }
        $cards = $this->view->cards($co, $page, $list->take(self::MAX_CARDS)->all());

        return [
            'page' => $page, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'q' => $search, 'sort' => $sort,
            'staff' => $staff, 'service' => $service, 'status' => $status, 'source' => $source,
            'total' => $list->count(), 'shown' => count($cards), 'capped' => $capped, 'cards' => $cards,
            'statuses' => self::options(Appointment::STATUSES), 'sources' => self::options(Appointment::SOURCES),
            'max_days' => self::MAX_DAYS,
        ];
    }

    /**
     * Needs attention: the page's bookings from today to ATTENTION_DAYS on that the desk still expects (pending or
     * confirmed; flagged records left out), in time order, in the groups of GROUPS (a booking can be in more than one):
     * - no_reply: spec 447's reply_status row is awaiting_reply and the reminder went out (sent at, else due at) at least
     *   NO_REPLY_AFTER_MIN minutes ago;
     * - reschedule: reply_status reschedule_requested;
     * - missing_fields: a required custom field of its service has no value;
     * - conflict: clash (outside the staff member's hours);
     * - reminder: reminder_status failed or skipped;
     * - pending_hold: pending, with a hold (hold_until), past half of it (from when it was booked).
     * `total` counts each booking once; each group carries up to GROUP_CARDS cards and `why` (id => reasons).
     */
    public function attention(string $co, string $page): array
    {
        $now = CarbonImmutable::instance(now())->setTimezone(BookingView::TZ);
        $today = $now->startOfDay();
        $q = Appointment::query()->where('page_key', Company::pageKey($page))->whereIn('status', ['pending', 'confirmed'])->where('source', '!=', 'block')
            ->where('starts_at', '>=', $today->format('Y-m-d H:i:s'))->where('starts_at', '<', $today->addDays(self::ATTENTION_DAYS)->format('Y-m-d H:i:s'))
            ->orderBy('starts_at')->orderBy('id')->limit(self::MAX_ROWS);
        Company::scopeHost($q, 'host_scope', $co);
        $list = app(CalendarFields::class)->cardable($page, $q->get());
        $fields = $list->isEmpty() ? collect() : AppointmentField::query()->whereIn('appointment_id', $list->pluck('id')->all())->get(['appointment_id', 'key', 'value'])->groupBy('appointment_id');
        $services = collect($this->setup->services($co, $page))->keyBy('id');
        $hits = array_fill_keys(array_keys(self::GROUPS), []);
        $why = array_fill_keys(array_keys(self::GROUPS), []);

        foreach ($list as $a) {
            $own = collect($fields[$a->id] ?? []);
            $values = $own->mapWithKeys(fn ($f) => [(string) $f->key => trim((string) $f->value)])->all();
            $reply = $values[self::REPLY_KEY] ?? '';
            $add = function (string $group, string $reason) use (&$hits, &$why, $a) {
                $hits[$group][] = $a;
                $why[$group][$a->id][] = $reason;
            };
            $sentAt = $a->reminder_sent_at ?? $a->reminder_at;
            if ($reply === 'awaiting_reply' && $sentAt !== null && CarbonImmutable::parse($sentAt->format('Y-m-d H:i:s'), BookingView::TZ)->addMinutes(self::NO_REPLY_AFTER_MIN)->lte($now)) {
                $add('no_reply', 'Reminder sent ' . CarbonImmutable::parse($sentAt->format('Y-m-d H:i:s'), BookingView::TZ)->format('M j, g:i A') . ', no reply yet');
            }
            if ($reply === 'reschedule_requested') $add('reschedule', 'Asked to reschedule');
            $service = $services[$a->service_id] ?? null;
            foreach ((array) ($service?->fields ?? []) as $f) {
                if (!empty($f['required']) && ($values[(string) ($f['key'] ?? '')] ?? '') === '') $add('missing_fields', (string) ($f['label'] ?? $f['key'] ?? 'Field'));
            }
            if ($a->clash) $add('conflict', 'Outside the staff member’s hours');
            if (in_array($a->reminder_status, ['failed', 'skipped'], true)) {
                $add('reminder', 'Reminder ' . $a->reminder_status . ($a->reminder_error !== null && $a->reminder_error !== '' ? ': ' . mb_substr((string) $a->reminder_error, 0, 200) : ''));
            }
            if ($a->status === 'pending' && $a->hold_until !== null && $a->created_at !== null) {
                $made = CarbonImmutable::parse($a->created_at->format('Y-m-d H:i:s'), BookingView::TZ);
                $until = CarbonImmutable::parse($a->hold_until->format('Y-m-d H:i:s'), BookingView::TZ);
                $half = $made->addSeconds(intdiv(max(0, $until->getTimestamp() - $made->getTimestamp()), 2));
                if ($half->lte($now)) $add('pending_hold', 'Hold ends ' . $until->format('M j, g:i A'));
            }
        }

        $show = [];
        foreach ($hits as $group => $rows) foreach (array_slice($rows, 0, self::GROUP_CARDS) as $a) $show[$a->id] = $a;
        $cards = collect($this->view->cards($co, $page, array_values($show)))->keyBy('id');
        $groups = [];
        $all = [];
        foreach (self::GROUPS as $key => [$label, $hint]) {
            foreach ($hits[$key] as $a) $all[$a->id] = true;
            $groups[] = ['key' => $key, 'label' => $label, 'hint' => $hint, 'count' => count($hits[$key]),
                'cards' => array_values(array_map(fn ($a) => $cards[$a->id], array_slice($hits[$key], 0, self::GROUP_CARDS))),
                'why' => (object) $why[$key]];
        }

        return ['page' => $page, 'today' => $today->toDateString(), 'total' => count($all), 'groups' => $groups];
    }

    /**
     * The Available slots panel: the desk's open times (OpenTimes, 15-minute starts, the service's length) of {date,
     * service, staff (blank = any)}, split Morning (before 12:00) and Afternoon; a day with none names the next date with
     * an open time within NEXT_DAYS days (each day through the same checker) and its times.
     */
    public function slots(string $co, string $page, array $in): array
    {
        $service = $this->bookings->service($co, $page, $in['service'] ?? null);
        $staff = $this->bookings->staff($co, $page, $in['staff'] ?? null);
        $day = OpenTimes::day($in['date'] ?? null);
        if ($day === null || !is_string($in['date'] ?? null) || CalendarFields::date((string) $in['date']) === null) throw BookingError::invalid('Date: a date like 2026-12-18.');
        $one = fn (CarbonImmutable $d) => $this->view->openTimes($co, $page, $d->toDateString(), $service, $staff, null, OpenTimes::desk(null));
        $split = function (array $times) {
            $out = ['morning' => [], 'afternoon' => []];
            foreach ($times as $t) $out[$t['value'] < '12:00' ? 'morning' : 'afternoon'][] = $t;

            return $out;
        };
        $r = $one($day);
        $label = $day->format('D, M j');
        $next = null;
        if ($r['count'] === 0) {
            $today = now(BookingView::TZ)->toImmutable()->startOfDay();
            $d = $day->addDay()->lt($today) ? $today : $day->addDay();
            for ($i = 0; $i < self::NEXT_DAYS; $i++, $d = $d->addDay()) {
                $n = $one($d);
                if ($n['count'] > 0) {
                    $next = ['date' => $d->toDateString(), 'label' => $d->format('D, M j'), 'count' => $n['count']] + $split($n['times']);
                    break;
                }
            }
            $closed = in_array($day->toDateString(), $this->settings->of($page)['closed_dates'], true);
            $message = ($closed ? 'Closed on ' . $label . '.' : 'No open times on ' . $label . '.')
                . ($next ? ' Next open date: ' . $next['label'] . ' (' . self::plural($next['count'], 'open time') . ').' : ' No open time in the next ' . self::NEXT_DAYS . ' days.');
        } else {
            $message = self::plural($r['count'], 'open time') . ' on ' . $label;
        }

        return ['page' => $page, 'date' => $day->toDateString(), 'label' => $label, 'service' => (string) $service->name, 'service_id' => (int) $service->id,
            'staff_id' => $staff ? (int) $staff->id : null, 'duration_min' => (int) $service->duration_min, 'count' => $r['count']]
            + $split($r['times']) + ['next' => $next, 'message' => $message];
    }

    // ---- input ----

    private static function dateIn(mixed $v, CarbonImmutable $default): CarbonImmutable
    {
        if ($v === null || $v === '') return $default;
        $d = is_string($v) ? CalendarFields::date($v) : null;
        if ($d === null) throw BookingError::invalid('Dates: a date like 2026-12-18.');

        return CarbonImmutable::parse($d, BookingView::TZ)->startOfDay();
    }

    private static function idIn(mixed $v, string $what): ?int
    {
        if ($v === null || $v === '') return null;
        if (!is_scalar($v) || !ctype_digit((string) $v) || strlen((string) $v) > 18) throw BookingError::invalid($what . ': pick one from the list.');

        return (int) $v;
    }

    private static function oneOf(mixed $v, array $allowed, string $what): ?string
    {
        if ($v === null || $v === '') return null;
        if (!is_string($v) || !in_array($v, $allowed, true)) throw BookingError::invalid($what . ': pick one from the list.');

        return $v;
    }

    private static function searchIn(mixed $v): string
    {
        return is_string($v) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $v)), 0, self::MAX_SEARCH) : '';
    }

    private static function options(array $labels): array
    {
        $out = [];
        foreach ($labels as $value => $label) $out[] = ['value' => (string) $value, 'label' => (string) $label];

        return $out;
    }

    private static function minutes(CarbonImmutable $day, CarbonImmutable $t): int
    {
        return (int) max(0, min(1440, round(($t->getTimestamp() - $day->getTimestamp()) / 60)));
    }

    /** "17:00", and "24:00" for the end of the day. */
    private static function hm(CarbonImmutable $day, CarbonImmutable $t): string
    {
        $m = self::minutes($day, $t);

        return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
    }

    private static function plural(int $n, string $word): string
    {
        return $n . ' ' . $word . ($n === 1 ? '' : 's');
    }
}
