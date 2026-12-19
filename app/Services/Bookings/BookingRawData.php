<?php

namespace App\Services\Bookings;

use App\Models\Appointment;
use App\Models\AppointmentField;
use App\Support\Company;
use Carbon\CarbonImmutable;

/**
 * Spec 445 story 1: the raw records of a page in a date range (Manila; default this month; at most 366 days and
 * MAX_ROWS rows): one flat row per booking (its own columns and every custom field key it carries), the flags of each
 * (CalendarFields::flags under the page's mapping) and the search across the ID and every value. Read only. Every value
 * is returned as plain text; the screen escapes it.
 */
class BookingRawData
{
    public const MAX_ROWS = 2000;
    public const MAX_DAYS = 366;
    public const MAX_SEARCH = 100;
    /** The own columns of a raw row, in order, with their labels. */
    public const COLUMNS = ['id' => 'ID', 'kind' => 'Kind', 'date' => 'Date', 'time' => 'Time', 'customer_name' => 'Customer name', 'phone' => 'Phone',
        'service' => 'Service', 'staff' => 'Staff', 'status' => 'Status', 'source' => 'Source', 'duration_min' => 'Minutes', 'psid' => 'Messenger ID', 'notes' => 'Notes'];

    public function __construct(private BookingSetup $setup, private CalendarFields $fields)
    {
    }

    /** [from, to] (inclusive, Y-m-d) from the query: default this month; a bad or reversed range falls back; at most MAX_DAYS. */
    public static function range(mixed $from, mixed $to): array
    {
        $first = now(BookingView::TZ)->toImmutable()->startOfMonth();
        $f = is_string($from) ? CalendarFields::date($from) : null;
        $t = is_string($to) ? CalendarFields::date($to) : null;
        $f = $f ? CarbonImmutable::parse($f, BookingView::TZ) : $first;
        $t = $t ? CarbonImmutable::parse($t, BookingView::TZ) : ($f->equalTo($first) ? $first->endOfMonth()->startOfDay() : $f->endOfMonth()->startOfDay());
        if ($t->lessThan($f)) $t = $f->endOfMonth()->startOfDay();
        if ($f->diffInDays($t) >= self::MAX_DAYS) $t = $f->addDays(self::MAX_DAYS - 1);

        return [$f->toDateString(), $t->toDateString()];
    }

    /**
     * The page's records from $from to $to, searched by $search. Spec 449: the system field keys (Appointment::SYSTEM_FIELDS:
     * the contact, the request key, the reminder preset, the reply and the offers) are left out of the columns and the
     * search unless $system.
     *
     * @return array{rows: list<array{values: array<string, string>, flags: list<string>, valid: bool, link: ?string}>, columns: array<string, string>,
     *   total: int, shown: int, flagged: int, capped: bool, search: string, from: string, to: string, map: array, system: bool}
     */
    public function of(string $co, string $page, string $from, string $to, mixed $search = '', bool $system = false): array
    {
        $map = $this->fields->of($page);
        $search = is_string($search) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $search)), 0, self::MAX_SEARCH) : '';
        $q = Appointment::query()->where('page_key', Company::pageKey($page))
            ->where('starts_at', '>=', $from . ' 00:00:00')->where('starts_at', '<', CarbonImmutable::parse($to)->addDay()->toDateString() . ' 00:00:00')
            ->orderBy('starts_at')->orderBy('id')->limit(self::MAX_ROWS + 1);
        Company::scopeHost($q, 'host_scope', $co);
        $list = $q->get();
        $capped = $list->count() > self::MAX_ROWS;
        $list = $list->take(self::MAX_ROWS);
        $services = collect($this->setup->services($co, $page))->keyBy('id');
        $staff = collect($this->setup->staff($co, $page))->keyBy('id');
        $fields = $list->isEmpty() ? collect() : AppointmentField::query()->whereIn('appointment_id', $list->pluck('id')->all())->orderBy('id')->get(['appointment_id', 'key', 'value'])->groupBy('appointment_id');
        $known = CalendarFields::knownFields($co, $page);

        $hide = $system ? [] : array_flip(self::systemKeys());
        $custom = array_diff_key($known, $hide);
        $rows = [];
        foreach ($list as $a) {
            $s = $services[$a->service_id] ?? null;
            $st = $a->staff_id ? ($staff[$a->staff_id] ?? null) : null;
            $own = $fields[$a->id] ?? collect();
            $record = CalendarFields::record($a, $own, $s ? (string) $s->name : '', $st ? $st->label() : '');
            // The row kind: a blocked time (spec 444: source "block") or a booking.
            $kind = $a->isBlock() ? 'block' : 'booking';
            $values = ['id' => (string) $a->id, 'kind' => ucfirst($kind), 'date' => $record['date'], 'time' => $record['time'], 'customer_name' => $record['customer_name'],
                'phone' => (string) ($a->phone ?? ''), 'service' => $record['service'], 'staff' => $record['staff'],
                'status' => $a::STATUSES[$a->status] ?? (string) $a->status, 'source' => $a::SOURCES[$a->source] ?? (string) $a->source,
                'duration_min' => (string) $a->duration_min, 'psid' => (string) ($a->psid ?? ''), 'notes' => (string) ($a->notes ?? '')];
            foreach ($own as $f) {
                if (isset($hide[(string) $f->key])) continue;
                $values['f:' . $f->key] = (string) ($f->value ?? '');
                $custom[(string) $f->key] ??= CalendarFields::label((string) $f->key);
            }
            $flags = CalendarFields::flags($record, $map, strtolower($kind) === 'block');
            $rows[] = ['values' => $values, 'flags' => $flags, 'valid' => $flags === [],
                'link' => $flags === [] ? '/bookings?' . http_build_query(['page' => $page, 'date' => $record['date'], 'booking' => (int) $a->id]) : null];
        }
        $total = count($rows);
        if ($search !== '') {
            $needle = mb_strtolower($search);
            $rows = array_values(array_filter($rows, function ($r) use ($needle) {
                foreach ($r['values'] as $v) if ($v !== '' && str_contains(mb_strtolower($v), $needle)) return true;
                foreach ($r['flags'] as $v) if (str_contains(mb_strtolower($v), $needle)) return true;

                return false;
            }));
        }
        // The custom fields right after the booking's who/when/what, then the rest of its own columns.
        $columns = array_intersect_key(self::COLUMNS, array_flip(['id', 'kind', 'date', 'time', 'customer_name', 'service', 'staff']));
        foreach ($custom as $k => $label) $columns['f:' . $k] = $label;
        $columns += self::COLUMNS;

        return ['rows' => $rows, 'columns' => $columns, 'total' => $total, 'shown' => count($rows), 'flagged' => count(array_filter($rows, fn ($r) => !$r['valid'])),
            'capped' => $capped, 'search' => $search, 'from' => $from, 'to' => $to, 'map' => $map, 'system' => $system];
    }

    /** Spec 449: the field keys the system writes (hidden from Raw data by default). @return list<string> */
    private static function systemKeys(): array
    {
        return Appointment::SYSTEM_FIELDS;
    }

    /** The first valid record of the page in the range (the Calendar fields preview), or null. */
    public function sample(string $co, string $page, string $from, string $to, array $map): ?array
    {
        $q = Appointment::query()->where('page_key', Company::pageKey($page))->where('status', '!=', 'cancelled')->where('source', '!=', Appointment::BLOCK)
            ->where('starts_at', '>=', $from . ' 00:00:00')->where('starts_at', '<', CarbonImmutable::parse($to)->addDay()->toDateString() . ' 00:00:00')
            ->orderBy('starts_at')->orderBy('id')->limit(50);
        Company::scopeHost($q, 'host_scope', $co);
        $list = $q->get();
        if ($list->isEmpty()) return null;
        $services = collect($this->setup->services($co, $page))->keyBy('id');
        $staff = collect($this->setup->staff($co, $page))->keyBy('id');
        $fields = AppointmentField::query()->whereIn('appointment_id', $list->pluck('id')->all())->orderBy('id')->get(['appointment_id', 'key', 'value'])->groupBy('appointment_id');
        $first = null;
        foreach ($list as $a) {
            $s = $services[$a->service_id] ?? null;
            $st = $a->staff_id ? ($staff[$a->staff_id] ?? null) : null;
            $r = CalendarFields::record($a, $fields[$a->id] ?? [], $s ? (string) $s->name : '', $st ? $st->label() : '');
            $first ??= ['id' => (int) $a->id, 'record' => $r];
            // The richest record first: the one with the most custom field values.
            if (count(array_filter(array_diff_key($r, CalendarFields::OWN))) > count(array_filter(array_diff_key($first['record'], CalendarFields::OWN)))) $first = ['id' => (int) $a->id, 'record' => $r];
        }

        return $first;
    }
}
