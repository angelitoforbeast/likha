<?php

namespace App\Services\Bookings;

use App\Services\PageSettings;
use App\Support\Company;

/**
 * Spec 412: the booking settings of a page, rows of the existing per-page store (page_settings, provider `booking`; the
 * Page | Key | Value precedent, so every change keeps a history row). A missing row is its default. Amendment 412-3: there is
 * no booking API key (the flow's booking steps read and write the booking tables directly).
 *
 * Spec 444: the clinic rules of the page, rows of the same store: breaks (daily ranges, "12:00-13:00,15:00-15:15"),
 * closed_dates (page-wide, "2026-12-25,2027-01-01"), chairs (patients at the same time on the page; 0 = no limit) and
 * pending_hold_hours (how long a pending Messenger booking holds its time; 0 = no expiry). The store takes no empty
 * value, so "none" and "0" are the empty ones. The buffer after a service is on the service (booking_services.buffer_min).
 */
class BookingSettings
{
    public const PROVIDER = 'booking';
    public const DEFAULTS = [
        'slot_step' => 15,
        'horizon_days' => 30,
        'min_notice_min' => 120,
        'reminder_lead_min' => 1440,
        // Spec 447: the Messenger texts are Taglish with po.
        'reminder_text' => 'Hi! Paalala lang po: {name} – {service} kay {staff} sa {date} at {time} (Manila time).',
        'enabled' => true,
        'auto_confirm' => false,
        'breaks' => 'none',
        'closed_dates' => 'none',
        'chairs' => 0,
        'pending_hold_hours' => 24,
    ] + self::REPLY_TEXTS;
    /**
     * Spec 447: the Messenger texts of the reminder's question and of the answers to the customer's reply (Taglish with
     * po). {options} is the numbered list of open times offered for a reschedule (added at the end when a text leaves it out).
     */
    public const REPLY_TEXTS = [
        'reminder_ask_text' => 'Makakapunta po ba kayo? I-tap po ang Confirm, o Reschedule kung gusto po ninyong ilipat ang oras. Puwede rin pong i-reply ang YES o RESCHEDULE.',
        'reply_confirm_text' => 'Salamat po! Confirmed na po ang {service} ni {name} sa {date}, {time}. See you po!',
        'reply_offer_text' => "Sige po. Ito po ang mga bakanteng oras kay {staff}:\n{options}\nI-tap po ang oras na gusto ninyo, o i-reply ang numero. Hawak pa rin po namin ang dati ninyong oras ({date}, {time}) hanggang makapili kayo.",
        'reply_taken_text' => "Pasensya na po, nakuha na po ang oras na iyan. Ito po ang ibang bakanteng oras kay {staff}:\n{options}\nHawak pa rin po namin ang dati ninyong oras ({date}, {time}).",
        'reply_none_text' => 'Pasensya na po, walang bakanteng oras si {staff} sa susunod na 21 araw. Hawak pa rin po namin ang inyong oras ({date}, {time}). May staff po kaming sasagot sa inyo dito.',
        'reply_moved_text' => 'Nailipat na po! Ang {service} ni {name} ay sa {date}, {time} na po, kay {staff}. Salamat po!',
        'reply_cancel_text' => 'Na-cancel na po ang {service} ni {name} sa {date}, {time}. Salamat po sa pagsabi!',
    ];
    /** Spec 447: what Booking setup calls each of them. */
    /**
     * Spec 449: the default question after the reminder on a route that sends no buttons (Botcake): the replies to type.
     * A page that saved its own question keeps it on every route.
     */
    public const ASK_NO_BUTTONS = 'Makakapunta po ba kayo? I-reply po ang YES para i-confirm, RESCHEDULE para palitan ang oras, o CANCEL para i-cancel.';

    public const REPLY_LABELS = ['reminder_ask_text' => 'Question after the reminder', 'reply_confirm_text' => 'Answer to Confirm',
        'reply_offer_text' => 'Answer to Reschedule (open times)', 'reply_taken_text' => 'Picked time just taken', 'reply_none_text' => 'No open time in 21 days',
        'reply_moved_text' => 'Moved to the new time', 'reply_cancel_text' => 'Answer to Cancel'];
    /** Spec 447: the reply texts can also use {options}. */
    public const REPLY_PLACEHOLDERS = ['name', 'contact', 'service', 'staff', 'date', 'time', 'options'];
    public const MAX_BREAKS = 6;
    public const MAX_CLOSED = 200;
    public const MAX_CHAIRS = 100;
    public const MAX_HOLD_HOURS = 720;
    public const STEPS = [5, 10, 15, 20, 30, 45, 60];
    public const LEADS = [60 => '1 hour before', 120 => '2 hours before', 180 => '3 hours before', 240 => '4 hours before', 360 => '6 hours before', 720 => '12 hours before',
        1440 => '1 day before', 2880 => '2 days before'];
    /** {name} = the patient; spec 447: {contact} = the chat person (the patient when no one else booked). */
    public const PLACEHOLDERS = ['name', 'contact', 'service', 'staff', 'date', 'time'];
    public const MAX_TEXT = 600;

    public function __construct(private PageSettings $settings)
    {
    }

    /**
     * @return array{slot_step: int, horizon_days: int, min_notice_min: int, reminder_lead_min: int, reminder_text: string, enabled: bool, auto_confirm: bool,
     *   breaks: list<array{start: string, end: string}>, closed_dates: list<string>, chairs: ?int, pending_hold_hours: int}
     */
    public function of(string $page): array
    {
        $raw = $this->settings->all($page, self::PROVIDER);
        $int = fn (string $k, int $min, int $max) => isset($raw[$k]) && ctype_digit(trim((string) $raw[$k])) ? max($min, min($max, (int) $raw[$k])) : self::DEFAULTS[$k];
        $bool = fn (string $k) => isset($raw[$k]) ? in_array(strtolower(trim((string) $raw[$k])), ['1', 'on', 'yes', 'true'], true) : self::DEFAULTS[$k];

        return [
            'slot_step' => in_array($s = $int('slot_step', 5, 60), self::STEPS, true) ? $s : self::DEFAULTS['slot_step'],
            'horizon_days' => $int('horizon_days', 1, 365),
            'min_notice_min' => $int('min_notice_min', 0, 10080),
            'reminder_lead_min' => $int('reminder_lead_min', 0, 10080),
            'reminder_text' => trim((string) ($raw['reminder_text'] ?? '')) !== '' ? (string) $raw['reminder_text'] : self::DEFAULTS['reminder_text'],
            'enabled' => $bool('enabled'),
            'auto_confirm' => $bool('auto_confirm'),
            'breaks' => self::breaksOf((string) ($raw['breaks'] ?? '')),
            'closed_dates' => self::datesOf((string) ($raw['closed_dates'] ?? '')),
            'chairs' => $int('chairs', 0, self::MAX_CHAIRS) ?: null,
            'pending_hold_hours' => $int('pending_hold_hours', 0, self::MAX_HOLD_HOURS),
        ] + array_map(fn ($k) => trim((string) ($raw[$k] ?? '')) !== '' ? (string) $raw[$k] : self::REPLY_TEXTS[$k], array_combine(array_keys(self::REPLY_TEXTS), array_keys(self::REPLY_TEXTS)));
    }

    /** Spec 444: the stored breaks ("12:00-13:00,15:00-15:15") as ranges; anything unreadable is left out. @return list<array{start: string, end: string}> */
    public static function breaksOf(string $stored): array
    {
        $out = [];
        foreach (explode(',', $stored) as $part) {
            if (preg_match('/^\s*(\d{2}:\d{2})\s*-\s*(\d{2}:\d{2})\s*$/', $part, $m) && $m[1] < $m[2]) $out[] = ['start' => $m[1], 'end' => $m[2]];
        }

        return $out;
    }

    /** Spec 444: the stored closed dates ("2026-12-25,2027-01-01"). @return list<string> */
    public static function datesOf(string $stored): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $stored)), fn ($d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)));
    }

    /**
     * Save the settings given (others stay). @return array<string, string> field => problem ([] = saved)
     */
    public function save(string $page, array $in, ?int $userId): array
    {
        [$rows, $errors] = self::check($in);
        if ($errors) return $errors;
        foreach ($rows as $k => $v) $this->settings->set($page, self::PROVIDER, $k, $v, false, $userId, true);

        return [];
    }

    /**
     * Amendment 412-2: one booking cell of the Page settings grid: the problem, or the value as stored ("on"/"off" for
     * the switches). @return array{0: ?string, 1: string}
     */
    public static function cell(string $key, string $value): array
    {
        if (!array_key_exists($key, self::DEFAULTS)) return ['Booking keys: ' . implode(', ', array_keys(self::DEFAULTS)) . '.', $value];
        if (in_array($key, ['enabled', 'auto_confirm'], true) && filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null) {
            return ['On or off (on, off, yes, no, 1, 0).', $value];
        }
        [$rows, $errors] = self::check([$key => $value]);

        return $errors ? [(string) reset($errors), $value] : [null, (string) $rows[$key]];
    }

    /** @return array{0: array<string, string>, 1: array<string, string>} the rows to store, the problems by field */
    public static function check(array $in): array
    {
        $rows = [];
        $errors = [];
        $num = function (string $k, int $min, int $max, string $label) use ($in, &$rows, &$errors) {
            if (!array_key_exists($k, $in)) return;
            $v = $in[$k];
            if (!is_int($v) && !(is_string($v) && ctype_digit(trim($v)))) {
                $errors[$k] = $label . ': a whole number from ' . $min . ' to ' . $max . '.';

                return;
            }
            $v = (int) $v;
            if ($v < $min || $v > $max) $errors[$k] = $label . ': a whole number from ' . $min . ' to ' . $max . '.';
            else $rows[$k] = (string) $v;
        };
        if (array_key_exists('slot_step', $in)) {
            $v = (int) (is_scalar($in['slot_step']) ? $in['slot_step'] : 0);
            if (!in_array($v, self::STEPS, true)) $errors['slot_step'] = 'Slot step: one of ' . implode(', ', self::STEPS) . ' minutes.';
            else $rows['slot_step'] = (string) $v;
        }
        $num('horizon_days', 1, 365, 'Book ahead');
        $num('min_notice_min', 0, 10080, 'Minimum notice');
        $num('reminder_lead_min', 0, 10080, 'Reminder');
        // Spec 447: the reminder's question and the reply texts are checked the same way ({options} in the replies only).
        $texts = ['reminder_text' => ['Reminder text', self::PLACEHOLDERS]];
        foreach (self::REPLY_LABELS as $k => $label) $texts[$k] = [$label, $k === 'reminder_ask_text' ? self::PLACEHOLDERS : self::REPLY_PLACEHOLDERS];
        foreach ($texts as $k => [$label, $allowed]) {
            if (!array_key_exists($k, $in)) continue;
            $t = is_string($in[$k]) ? trim($in[$k]) : '';
            if ($t === '' || mb_strlen($t) > self::MAX_TEXT || !mb_check_encoding($t, 'UTF-8')) $errors[$k] = $label . ': 1 to ' . self::MAX_TEXT . ' characters.';
            elseif (preg_match_all('/\{([a-z_]+)\}/', $t, $m) && array_diff($m[1], $allowed)) {
                $errors[$k] = $label . ' can use only ' . implode(', ', array_map(fn ($p) => '{' . $p . '}', $allowed)) . '.';
            } else {
                $rows[$k] = $t;
            }
        }
        foreach (['enabled', 'auto_confirm'] as $k) {
            if (array_key_exists($k, $in)) $rows[$k] = filter_var($in[$k], FILTER_VALIDATE_BOOLEAN) ? 'on' : 'off';
        }
        // Spec 444: the clinic rules. A blank chair limit or pending hold is none (stored 0).
        foreach (['chairs' => [self::MAX_CHAIRS, 'Chair limit'], 'pending_hold_hours' => [self::MAX_HOLD_HOURS, 'Pending holds for (hours)']] as $k => [$max, $label]) {
            if (!array_key_exists($k, $in)) continue;
            $v = $in[$k];
            if ($v === null || (is_string($v) && trim($v) === '')) $v = 0;
            if (!is_int($v) && !(is_string($v) && ctype_digit(trim($v))) || (int) $v < 0 || (int) $v > $max) $errors[$k] = $label . ': blank or a whole number up to ' . $max . '.';
            else $rows[$k] = (string) (int) $v;
        }
        if (array_key_exists('breaks', $in)) {
            [$v, $e] = self::cleanBreaks($in['breaks']);
            if ($e !== null) $errors['breaks'] = $e;
            else $rows['breaks'] = $v;
        }
        if (array_key_exists('closed_dates', $in)) {
            [$v, $e] = self::cleanDates($in['closed_dates']);
            if ($e !== null) $errors['closed_dates'] = $e;
            else $rows['closed_dates'] = $v;
        }

        return [$rows, $errors];
    }

    /**
     * Spec 444: breaks as given (a list of {start, end}, or the stored text) to the stored text, or the problem.
     * @return array{0: string, 1: ?string}
     */
    private static function cleanBreaks(mixed $v): array
    {
        if (is_string($v)) $v = trim($v) === '' || trim($v) === 'none' ? [] : array_map(fn ($p) => array_combine(['start', 'end'], array_pad(array_map('trim', explode('-', $p, 2)), 2, '')), explode(',', $v));
        if ($v === null) $v = [];
        if (!is_array($v)) return ['', 'Breaks: a list of ranges like 12:00-13:00.'];
        if (count($v) > self::MAX_BREAKS) return ['', 'Breaks: at most ' . self::MAX_BREAKS . '.'];
        $out = [];
        foreach ($v as $r) {
            $s = is_array($r) ? self::hm($r['start'] ?? null) : null;
            $e = is_array($r) ? self::hm($r['end'] ?? null) : null;
            if ($s === null || $e === null || $e <= $s) return ['', 'Breaks: each has a start before its end (HH:MM).'];
            $out[] = [$s, $e];
        }
        usort($out, fn ($a, $b) => strcmp($a[0], $b[0]));
        for ($i = 1; $i < count($out); $i++) if ($out[$i][0] < $out[$i - 1][1]) return ['', 'Breaks: the breaks overlap.'];

        return [$out ? implode(',', array_map(fn ($r) => $r[0] . '-' . $r[1], $out)) : 'none', null];
    }

    /** @return array{0: string, 1: ?string} */
    private static function cleanDates(mixed $v): array
    {
        if (is_string($v)) $v = trim($v) === '' || trim($v) === 'none' ? [] : array_map('trim', explode(',', $v));
        if ($v === null) $v = [];
        if (!is_array($v)) return ['', 'Closed dates: dates like 2026-12-25.'];
        $out = [];
        foreach ($v as $d) {
            if (!is_string($d) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($d), $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return ['', 'Closed dates: dates like 2026-12-25.'];
            $out[trim($d)] = true;
        }
        if (count($out) > self::MAX_CLOSED) return ['', 'Closed dates: at most ' . self::MAX_CLOSED . '.'];
        $list = array_keys($out);
        sort($list);

        return [$list ? implode(',', $list) : 'none', null];
    }

    private static function hm(mixed $v): ?string
    {
        if (!is_string($v) || !preg_match('/^(\d{1,2}):(\d{2})$/', trim($v), $m) || (int) $m[2] > 59 || (int) $m[1] > 24 || ((int) $m[1] === 24 && (int) $m[2] > 0)) return null;

        return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
    }

    /** The reminder text with the booking's values put in (each once, as plain text). Spec 447: and the reply texts' {options}. */
    public static function fill(string $text, array $values): string
    {
        return (string) preg_replace_callback('/\{(' . implode('|', self::REPLY_PLACEHOLDERS) . ')\}/', fn ($m) => (string) ($values[$m[1]] ?? ''), $text);
    }
}
