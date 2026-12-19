<?php

namespace App\Services\Bookings;

/**
 * Spec 445 story 5: Preview JSON, read only. Pasted text (untrusted: at most MAX_BYTES and MAX_ROWS, json_decode only,
 * never evaluated) in the reference format: an array of bookings or {"bookings": [...]}; each booking flat, or with its
 * custom fields nested in `custom_fields` as an object or a list of {key, value}. Keys are made lowercase a-z0-9_.
 * Each calendar role is matched to the page's saved mapping when the rows carry that key, else to the first known alias
 * they carry. Errors: broken JSON, a wrong shape, too big, too many rows, a duplicate booking_id. Rows are flagged as Raw
 * data flags them (CalendarFields::flags). Nothing is written anywhere.
 */
class BookingJsonPreview
{
    public const MAX_BYTES = 1048576;
    public const MAX_ROWS = 2000;
    public const DEPTH = 16;
    public const MAX_VALUE = 500;
    /** The known keys of each role, in order (after the saved mapping's key). */
    public const ALIASES = [
        'name' => ['patient_name', 'customer_name', 'name', 'client_name', 'full_name', 'contact_name'],
        'date' => ['appointment_date', 'date', 'booking_date', 'visit_date'],
        'time' => ['appointment_time', 'time', 'start_time', 'booking_time', 'visit_time'],
        'service' => ['service', 'service_name', 'treatment'],
        'staff' => ['dentist', 'staff', 'staff_name', 'doctor', 'provider'],
    ];
    public const ID_KEYS = ['booking_id', 'id'];

    /**
     * @return array{errors: list<string>, rows: list<array{values: array<string, string>, flags: list<string>, kind: string}>, columns: array<string, string>,
     *   matched: array<string, string>, count: int, flagged: int}
     */
    public function preview(mixed $text, array $saved): array
    {
        $out = ['errors' => [], 'rows' => [], 'columns' => [], 'matched' => [], 'count' => 0, 'flagged' => 0];
        if (!is_string($text) || trim($text) === '') return ['errors' => ['Paste JSON to preview.']] + $out;
        if (strlen($text) > self::MAX_BYTES) return ['errors' => ['The JSON is too big: 1 MB at most.']] + $out;
        $data = json_decode($text, true, self::DEPTH, JSON_BIGINT_AS_STRING);
        if (json_last_error() !== JSON_ERROR_NONE) return ['errors' => ['Broken JSON: ' . json_last_error_msg() . '.']] + $out;
        if (is_array($data) && !array_is_list($data) && array_key_exists('bookings', $data)) $data = $data['bookings'];
        if (!is_array($data) || !array_is_list($data)) return ['errors' => ['Paste an array of bookings, or {"bookings": [...]}.']] + $out;
        if (count($data) > self::MAX_ROWS) return ['errors' => ['Too many bookings: ' . self::MAX_ROWS . ' at most.']] + $out;

        $records = [];
        $errors = [];
        foreach ($data as $i => $item) {
            if (!is_array($item) || array_is_list($item) && $item !== []) {
                $errors[] = 'Booking ' . ($i + 1) . ' is not an object.';
                continue;
            }
            $records[$i] = self::flatten($item);
        }
        $seen = [];
        foreach ($records as $i => $r) {
            $id = '';
            foreach (self::ID_KEYS as $k) if (($r[$k] ?? '') !== '') { $id = $r[$k]; break; }
            if ($id === '') continue;
            if (isset($seen[$id])) $errors[] = 'Duplicate booking_id "' . mb_substr($id, 0, 60) . '" (bookings ' . ($seen[$id] + 1) . ' and ' . ($i + 1) . ').';
            else $seen[$id] = $i;
        }

        $map = self::match($records, $saved);
        $columns = ['booking_id' => 'Booking ID', 'kind' => 'Kind'];
        foreach (CalendarFields::ROLES as $role => $label) $columns['role:' . $role] = $label;
        $rows = [];
        foreach ($records as $i => $r) {
            $kind = strtolower($r['entry_type'] ?? $r['kind'] ?? 'booking') === 'block' ? 'block' : 'booking';
            $values = ['booking_id' => $r['booking_id'] ?? $r['id'] ?? '', 'kind' => ucfirst($kind)];
            foreach (CalendarFields::ROLES as $role => $label) $values['role:' . $role] = CalendarFields::value($r, $map[$role]);
            foreach ($r as $k => $v) {
                $values[$k] = $v;
                $columns[$k] ??= $k;
            }
            $flags = CalendarFields::flags($r, $map, $kind === 'block');
            if (($values['booking_id'] ?? '') === '') array_unshift($flags, 'No booking_id');
            $rows[] = ['values' => $values, 'flags' => $flags, 'kind' => $kind];
        }
        $matched = [];
        foreach (CalendarFields::ROLES as $role => $label) $matched[$role] = $map[$role];

        return ['errors' => $errors, 'rows' => $rows, 'columns' => $columns, 'matched' => $matched, 'count' => count($rows),
            'flagged' => count(array_filter($rows, fn ($r) => $r['flags'] !== []))];
    }

    /** One booking as flat key => text: its own keys and its custom_fields (object, or a list of {key, value}). */
    public static function flatten(array $item): array
    {
        $out = [];
        $put = function (mixed $k, mixed $v) use (&$out) {
            $k = self::key($k);
            if ($k === '') return;
            $out[$k] = self::text($v);
        };
        foreach ($item as $k => $v) {
            if (self::key($k) === 'custom_fields' && is_array($v)) continue;
            $put($k, $v);
        }
        $custom = $item['custom_fields'] ?? null;
        if (is_array($custom)) {
            if (array_is_list($custom)) {
                foreach ($custom as $f) if (is_array($f)) $put($f['key'] ?? $f['name'] ?? '', $f['value'] ?? '');
            } else {
                foreach ($custom as $k => $v) $put($k, $v);
            }
        }

        return $out;
    }

    /** A key as lowercase a-z0-9_ (at most 40). */
    public static function key(mixed $k): string
    {
        if (!is_string($k) && !is_int($k)) return '';

        return substr(trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower((string) $k)), '_'), 0, 40);
    }

    public static function text(mixed $v): string
    {
        if ($v === null) return '';
        if (is_bool($v)) return $v ? 'true' : 'false';
        $s = is_scalar($v) ? (string) $v : (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (!mb_check_encoding($s, 'UTF-8')) $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');

        return mb_substr(trim($s), 0, self::MAX_VALUE);
    }

    /**
     * Each role's key in $records: the saved mapping's key when some record has it, else the first alias some record
     * has, else '' (a key is matched to one role only). @param array<int, array<string, string>> $records
     */
    public static function match(array $records, array $saved): array
    {
        $have = [];
        foreach ($records as $r) foreach ($r as $k => $v) $have[$k] = true;
        $map = [];
        $used = [];
        foreach (CalendarFields::ROLES as $role => $label) {
            $map[$role] = '';
            $want = array_merge([(string) ($saved[$role] ?? '')], self::ALIASES[$role]);
            foreach ($want as $k) {
                if ($k !== '' && isset($have[$k]) && !isset($used[$k])) {
                    $map[$role] = $k;
                    $used[$k] = true;
                    break;
                }
            }
        }

        return $map;
    }
}
