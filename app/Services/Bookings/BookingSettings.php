<?php

namespace App\Services\Bookings;

use App\Services\PageSettings;
use App\Support\Company;

/**
 * Spec 412: the booking settings of a page, rows of the existing per-page store (page_settings, provider `booking`; the
 * Page | Key | Value precedent, so every change keeps a history row). A missing row is its default. The flow API key is
 * one per company: a secret row of the company's "all pages" page (Company::allPage()), because a table source serves
 * every page of the company.
 */
class BookingSettings
{
    public const PROVIDER = 'booking';
    public const KEY_ROW = 'api_key';
    public const DEFAULTS = [
        'slot_step' => 15,
        'horizon_days' => 30,
        'min_notice_min' => 120,
        'reminder_lead_min' => 1440,
        'reminder_text' => 'Hi {name}! A reminder of your {service} with {staff} on {date} at {time} (Manila time). Reply here if you need to change it.',
        'enabled' => true,
        'auto_confirm' => false,
    ];
    public const STEPS = [5, 10, 15, 20, 30, 45, 60];
    public const LEADS = [60 => '1 hour before', 120 => '2 hours before', 180 => '3 hours before', 360 => '6 hours before', 720 => '12 hours before',
        1440 => '1 day before', 2880 => '2 days before'];
    public const PLACEHOLDERS = ['name', 'service', 'staff', 'date', 'time'];
    public const MAX_TEXT = 600;

    public function __construct(private PageSettings $settings)
    {
    }

    /** @return array{slot_step: int, horizon_days: int, min_notice_min: int, reminder_lead_min: int, reminder_text: string, enabled: bool, auto_confirm: bool} */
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
        ];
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
        if (array_key_exists('reminder_text', $in)) {
            $t = is_string($in['reminder_text']) ? trim($in['reminder_text']) : '';
            if ($t === '' || mb_strlen($t) > self::MAX_TEXT || !mb_check_encoding($t, 'UTF-8')) $errors['reminder_text'] = 'Reminder text: 1 to ' . self::MAX_TEXT . ' characters.';
            elseif (preg_match_all('/\{([a-z_]+)\}/', $t, $m) && array_diff($m[1], self::PLACEHOLDERS)) {
                $errors['reminder_text'] = 'Reminder text can use only ' . implode(', ', array_map(fn ($p) => '{' . $p . '}', self::PLACEHOLDERS)) . '.';
            } else {
                $rows['reminder_text'] = $t;
            }
        }
        foreach (['enabled', 'auto_confirm'] as $k) {
            if (array_key_exists($k, $in)) $rows[$k] = filter_var($in[$k], FILTER_VALIDATE_BOOLEAN) ? 'on' : 'off';
        }
        return [$rows, $errors];
    }

    // ---- the company's flow API key ----

    public function apiKey(string $co): string
    {
        return trim((string) Company::as($co, fn () => $this->settings->get(Company::allPage($co), self::PROVIDER, self::KEY_ROW)));
    }

    /** A new random key for the company (the old one stops working). @return string the new key (shown once) */
    public function newApiKey(string $co, ?int $userId): string
    {
        $key = 'bk_' . bin2hex(random_bytes(24));
        Company::as($co, fn () => $this->settings->set(Company::allPage($co), self::PROVIDER, self::KEY_ROW, $key, true, $userId, true));

        return $key;
    }

    /** The company whose key this is (compared in constant time with every company's), or null. */
    public function companyOfKey(#[\SensitiveParameter] string $key): ?string
    {
        $key = trim($key);
        if ($key === '' || strlen($key) > 200) return null;
        $found = null;
        foreach (Company::several() ? Company::active() : [Company::default()] as $co) {
            $own = $this->apiKey($co);
            if ($own !== '' && hash_equals($own, $key)) $found ??= $co;
        }

        return $found;
    }

    /** The reminder text with the booking's values put in (each once, as plain text). */
    public static function fill(string $text, array $values): string
    {
        return (string) preg_replace_callback('/\{(' . implode('|', self::PLACEHOLDERS) . ')\}/', fn ($m) => (string) ($values[$m[1]] ?? ''), $text);
    }
}
