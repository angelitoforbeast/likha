<?php

namespace App\Services\Bookings;

use App\Models\Appointment;
use App\Models\AppointmentField;
use App\Models\BookingService;
use App\Services\PageSettings;
use App\Support\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Spec 445: the calendar fields of a page: which field is the patient name, the date and the time (required) and the
 * service and the staff member (optional), and which extra custom fields the booking card shows. Rows of the per-page
 * store (page_settings, provider `booking_fields`, keys name/date/time/service/staff/card), the way BookingSettings keeps
 * the page's booking rules: every change keeps a history row; Reset turns the rows off (the defaults again). A field is
 * named by its key: the booking's own columns are customer_name, date, time, service and staff (names a custom field key
 * can never take, BookingSetup), every other key is a custom field (appointment_fields). Hiding a field never deletes a
 * value. Also the checks of a record (no name, a bad date, a bad time) that Raw data flags and the calendar leaves out.
 */
class CalendarFields
{
    public const PROVIDER = 'booking_fields';
    public const ROLES = ['name' => 'Patient name', 'date' => 'Date', 'time' => 'Time', 'service' => 'Service', 'staff' => 'Staff'];
    public const REQUIRED = ['name', 'date', 'time'];
    /** The booking's own columns as fields, with their labels. */
    public const OWN = ['customer_name' => 'Customer name', 'date' => 'Date', 'time' => 'Time', 'service' => 'Service', 'staff' => 'Staff'];
    public const DEFAULTS = ['name' => 'customer_name', 'date' => 'date', 'time' => 'time', 'service' => 'service', 'staff' => 'staff'];
    public const NONE = 'none';
    public const KEY_RULE = '/^[a-z][a-z0-9_]{0,39}$/';

    public function __construct(private PageSettings $settings)
    {
    }

    /**
     * The mapping of $page: role => field key ('' = not mapped, optional roles only) and `card` (the picked custom field
     * keys, or null = every custom field). `saved`: some row is there.
     *
     * @return array{name: string, date: string, time: string, service: string, staff: string, card: ?list<string>, saved: bool}
     */
    public function of(string $page): array
    {
        $raw = $this->settings->all($page, self::PROVIDER);
        $out = [];
        foreach (self::DEFAULTS as $role => $def) {
            $v = strtolower(trim((string) ($raw[$role] ?? '')));
            if ($v === self::NONE && !in_array($role, self::REQUIRED, true)) $out[$role] = '';
            elseif ($v !== '' && (isset(self::OWN[$v]) || preg_match(self::KEY_RULE, $v))) $out[$role] = $v;
            else $out[$role] = $def;
        }
        $card = null;
        if (isset($raw['card'])) {
            $list = json_decode((string) $raw['card'], true);
            if (is_array($list)) $card = array_values(array_unique(array_filter(array_map(fn ($k) => is_string($k) ? $k : '', $list), fn ($k) => preg_match(self::KEY_RULE, $k) && !isset(self::OWN[$k]))));
        }

        return $out + ['card' => $card, 'saved' => $raw !== []];
    }

    /**
     * Check a mapping from the form: {name, date, time, service, staff, card: [keys]}. $known: the custom field keys of the
     * page. @return array{0: array, 1: array<string, string>} the clean mapping (as of()), the problems by field
     */
    public static function check(array $in, array $known): array
    {
        $errors = [];
        $map = [];
        $known = array_flip($known);
        foreach (self::ROLES as $role => $label) {
            $v = is_string($in[$role] ?? null) ? strtolower(trim($in[$role])) : '';
            if ($v === '' || $v === self::NONE) {
                if (in_array($role, self::REQUIRED, true)) $errors[$role] = $label . ' must be mapped to a field.';
                $map[$role] = '';
                continue;
            }
            if (!isset(self::OWN[$v]) && !isset($known[$v])) {
                $errors[$role] = $label . ': pick one of the fields of this page.';
                $map[$role] = '';
                continue;
            }
            $map[$role] = $v;
        }
        $used = [];
        foreach ($map as $role => $v) {
            if ($v === '') continue;
            if (isset($used[$v])) $errors[$role] = 'The field "' . $v . '" is already mapped to ' . self::ROLES[$used[$v]] . '. Map each field once.';
            else $used[$v] = $role;
        }
        $card = [];
        foreach ((array) ($in['card'] ?? []) as $k) {
            $k = is_string($k) ? strtolower(trim($k)) : '';
            if ($k === '' || in_array($k, $card, true)) continue;
            if (!isset($known[$k])) {
                $errors['card'] = 'Card fields: pick custom fields of this page.';
                continue;
            }
            if (isset($used[$k])) {
                $errors['card'] = 'The field "' . $k . '" is mapped to ' . self::ROLES[$used[$k]] . '; it cannot also be an extra card field.';
                continue;
            }
            $card[] = $k;
        }

        return [$map + ['card' => $card, 'saved' => true], $errors];
    }

    /** Save a checked mapping (as rows; a value already there writes nothing). @return array<string, string> problems ([] = saved) */
    public function save(string $page, array $in, array $known, ?int $userId): array
    {
        [$map, $errors] = self::check($in, $known);
        if ($errors) return $errors;
        foreach (array_keys(self::ROLES) as $role) $this->settings->set($page, self::PROVIDER, $role, $map[$role] === '' ? self::NONE : $map[$role], false, $userId, true);
        $this->settings->set($page, self::PROVIDER, 'card', json_encode($map['card']), false, $userId, true);

        return [];
    }

    /** Reset to the defaults: the rows are turned off (kept in the history). */
    public function reset(string $page, ?int $userId): void
    {
        // The page's own rows (PageSettings::pageQuery keeps to this company's rows of a shared name).
        foreach ($this->settings->pageQuery($page)->where('provider', self::PROVIDER)->where('active', true)->get() as $s) $this->settings->deactivate($s, $userId);
        PageSettings::forget($page);
    }

    /**
     * The custom field keys of $page => label: the services' fields, then the keys its bookings carry (bounded).
     * @return array<string, string>
     */
    public static function knownFields(string $co, string $page): array
    {
        $out = [];
        $q = BookingService::query()->where('page_key', Company::pageKey($page))->orderBy('sort')->orderBy('id')->limit(200);
        foreach (Company::scopeHost($q, 'host_scope', $co)->get(['fields']) as $s) {
            foreach ((array) ($s->fields ?? []) as $f) {
                $k = (string) ($f['key'] ?? '');
                if ($k !== '' && !isset($out[$k])) $out[$k] = (string) ($f['label'] ?? $k);
            }
        }
        $ids = Company::scopeHost(Appointment::query()->where('page_key', Company::pageKey($page)), 'host_scope', $co)->orderByDesc('id')->limit(2000)->pluck('id')->all();
        if ($ids !== []) {
            foreach (AppointmentField::query()->whereIn('appointment_id', $ids)->distinct()->limit(200)->pluck('key') as $k) {
                $k = (string) $k;
                if ($k !== '' && !isset($out[$k])) $out[$k] = self::label($k);
            }
        }

        return $out;
    }

    public static function label(string $key): string
    {
        return self::OWN[$key] ?? ucfirst(str_replace('_', ' ', $key));
    }

    /** A record's value of field $key ('' when not there). */
    public static function value(array $record, string $key): string
    {
        if ($key === '') return '';
        $v = $record[$key] ?? '';

        return is_scalar($v) ? trim((string) $v) : '';
    }

    /**
     * The problems of a record (flat key => value) under $map, as plain reasons: no name, a missing or bad date or time.
     * A block (kind "block") needs no name. @return list<string>
     */
    public static function flags(array $record, array $map, bool $block = false): array
    {
        $out = [];
        if (!$block && self::value($record, $map['name']) === '') $out[] = 'No name';
        $date = self::value($record, $map['date']);
        if ($date === '') $out[] = 'No date';
        elseif (self::date($date) === null) $out[] = 'Bad date "' . mb_substr($date, 0, 40) . '"';
        $time = self::value($record, $map['time']);
        if ($time === '') $out[] = 'No time';
        elseif (self::time($time) === null) $out[] = 'Bad time "' . mb_substr($time, 0, 40) . '"';

        return $out;
    }

    /** "2026-12-21" as a real date, else null. */
    public static function date(string $v): ?string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($v), $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return null;

        return $m[0];
    }

    /** "15:00", "3:00 PM", "3pm" as "HH:MM", else null. */
    public static function time(string $v): ?string
    {
        $v = strtolower(trim($v));
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $v, $m)) return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        if (preg_match('/^(0?[1-9]|1[0-2])(?::([0-5]\d))?\s*([ap])\.?m\.?$/', $v, $m)) {
            $h = (int) $m[1] % 12 + ($m[3] === 'p' ? 12 : 0);

            return sprintf('%02d:%02d', $h, (int) ($m[2] ?? 0));
        }

        return null;
    }

    /**
     * A booking as a flat record: its own columns (customer_name, date, time "HH:MM" Manila) plus its custom fields.
     * @param  iterable<AppointmentField>  $fields
     */
    public static function record(Appointment $a, iterable $fields, string $service = '', string $staff = ''): array
    {
        $start = $a->starts_at ? CarbonImmutable::parse($a->starts_at->format('Y-m-d H:i:s'), BookingView::TZ) : null;
        $r = ['customer_name' => (string) $a->customer_name, 'date' => $start?->toDateString() ?? '', 'time' => $start?->format('H:i') ?? '', 'service' => $service, 'staff' => $staff];
        foreach ($fields as $f) $r[(string) $f->key] = (string) ($f->value ?? '');

        return $r;
    }

    /** The mapping reads a custom field (so the checks need the bookings' field rows). */
    public static function readsFields(array $map): bool
    {
        foreach (self::REQUIRED as $role) if ($map[$role] !== '' && !isset(self::OWN[$map[$role]])) return true;

        return false;
    }

    /**
     * Spec 445 story 4: the bookings of $page that may show as cards (no flag under the page's mapping), in order.
     * @param  Collection<int, Appointment>  $list
     * @return Collection<int, Appointment>
     */
    public function cardable(string $page, Collection $list): Collection
    {
        if ($list->isEmpty()) return $list;
        $map = $this->of($page);
        $fields = self::readsFields($map)
            ? AppointmentField::query()->whereIn('appointment_id', $list->pluck('id')->all())->get(['appointment_id', 'key', 'value'])->groupBy('appointment_id')
            : collect();

        // Spec 444: a block (source "block") has no name; it keeps its card.
        return $list->filter(fn (Appointment $a) => self::flags(self::record($a, $fields[$a->id] ?? []), $map, $a->isBlock()) === [])->values();
    }

    /**
     * Spec 445 story 3: the card's custom fields: the picked ones (every one when none was picked yet) that have a value,
     * never a field mapped to a role. @param list<array{key: string, label: string, value: string}> $fields
     */
    public function cardFields(string $page, array $fields): array
    {
        $map = $this->of($page);
        $mapped = array_flip(array_filter(array_intersect_key($map, self::ROLES)));
        $picked = $map['card'] === null ? null : array_flip($map['card']);

        return array_values(array_filter($fields, fn ($f) => trim((string) $f['value']) !== '' && !isset($mapped[$f['key']]) && ($picked === null || isset($picked[$f['key']]))));
    }
}
