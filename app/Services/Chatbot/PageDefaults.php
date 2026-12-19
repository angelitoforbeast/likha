<?php

namespace App\Services\Chatbot;

use App\Models\PageSetting;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use App\Support\BusinessType;
use App\Support\Company;
use App\Support\PageType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Spec 437: the default page content of each business type (Orders, Appointments), set by the platform admins on
 * /platform/page-defaults, and the one place that resolves what a page uses: the page's own value always wins; a
 * default only fills a field the page has no value for (no active row, or a blank one) and that is used for the page's
 * type. Nothing here ever writes a page's own rows.
 *
 * Storage (no new table): page_settings rows of the server's reserved settings page (Company::ALL_PAGE, `_all`, which
 * every page list, grid and Changes screen already leaves out) under the provider PROVIDER, the key
 * `<type>.<field>.<yyyymmdd>` (the effective date, Manila) and the text as the value. One active row per type, field
 * and date; a save of the same date makes the old row inactive (replaced_at, replaced_by), so every save stays as
 * history, like every page setting. Platform-wide: the same defaults for every company of the server, as the platform
 * admin list itself (PlatformAdmins, one server-level row).
 *
 * The version in use on a day is the latest with an effective date on or before that day (00:00 Manila); a later
 * one is scheduled. Reads go through PageSettings (the `_all` page's cached map), so a reply reads nothing more while
 * no default is set.
 */
final class PageDefaults
{
    public const PAGE = Company::ALL_PAGE;
    public const PROVIDER = 'page_default';
    public const TZ = 'Asia/Manila';
    /** The key is at most 100 characters: `appointments.` (13), the field and `.yyyymmdd` (9). */
    public const MAX_FIELD = 78;
    public const HISTORY_LIMIT = 200;

    /** What a field of a page uses (the editor's and the APIs' `source`). */
    public const OWN = 'own';
    public const DEFAULT = 'default';
    public const EMPTY = 'empty';

    public static function key(string $type, string $field, string $from): string
    {
        return $type . '.' . $field . '.' . str_replace('-', '', $from);
    }

    /** @return array{type: string, field: string, from: string}|null */
    public static function parse(string $key): ?array
    {
        if (!preg_match('/^(orders|appointments)\.([a-z0-9_]+)\.(\d{4})(\d{2})(\d{2})$/', $key, $m)) return null;

        return ['type' => $m[1], 'field' => $m[2], 'from' => $m[3] . '-' . $m[4] . '-' . $m[5]];
    }

    /** Today in Manila (Y-m-d): the day a default is in use for. */
    public static function today(): string
    {
        return now(self::TZ)->toDateString();
    }

    /**
     * Every active version: type => field => list of {from, value, id}, oldest effective date first.
     * @return array<string, array<string, array<int, array{from: string, value: string, id: int}>>>
     */
    public static function versions(): array
    {
        try {
            $rows = app(PageSettings::class)->allWithIds(self::PAGE, self::PROVIDER);
        } catch (Throwable) {
            return []; // no settings table (a bare test database)
        }
        $out = [];
        foreach ($rows as $key => $r) {
            $p = self::parse((string) $key);
            if ($p === null) continue;
            $out[$p['type']][$p['field']][] = ['from' => $p['from'], 'value' => (string) $r['value'], 'id' => (int) $r['id']];
        }
        foreach ($out as &$fields) foreach ($fields as &$list) usort($list, fn ($a, $b) => strcmp($a['from'], $b['from']));
        unset($fields, $list);

        return $out;
    }

    /**
     * The defaults in use on $day (default today) for $type: field => {value, since, id}.
     * @return array<string, array{value: string, since: string, id: int}>
     */
    public static function inUse(string $type, ?string $day = null, ?array $versions = null): array
    {
        $day ??= self::today();
        $out = [];
        foreach (($versions ?? self::versions())[$type] ?? [] as $field => $list) {
            $pick = null;
            foreach ($list as $v) if ($v['from'] <= $day) $pick = $v;
            if ($pick !== null && trim($pick['value']) !== '') $out[(string) $field] = ['value' => $pick['value'], 'since' => $pick['from'], 'id' => $pick['id']];
        }

        return $out;
    }

    /**
     * The versions of $type that start after $day: field => list of {from, value, id}.
     * @return array<string, array<int, array{from: string, value: string, id: int}>>
     */
    public static function scheduled(string $type, ?string $day = null, ?array $versions = null): array
    {
        $day ??= self::today();
        $out = [];
        foreach (($versions ?? self::versions())[$type] ?? [] as $field => $list) {
            $later = array_values(array_filter($list, fn ($v) => $v['from'] > $day));
            if ($later) $out[(string) $field] = $later;
        }

        return $out;
    }

    /**
     * The defaults a page of $type can use today: the ones in use whose field is used for $type in the current company
     * (ChatbotFields::isFor; an added column by the company's own Used for). Never a reserved key or SHOP DETAILS.
     * @return array<string, array{value: string, since: string, id: int}>
     */
    public static function usable(string $type, ?string $day = null): array
    {
        $in = self::inUse($type, $day);
        if (!$in) return [];
        $fields = app(ChatbotFields::class);
        $builtIn = ChatbotFields::defaults();
        $map = null;
        $out = [];
        foreach ($in as $key => $d) {
            if (in_array($key, ChatbotFields::RESERVED, true) || $key === ShopDetails::KEY) continue;
            // The company's Used for map is read only for an added column (a built-in field's is fixed).
            if (!isset($builtIn[$key]) && !in_array($key, ChatbotFields::APPOINTMENT_INPUTS, true)) $map ??= $fields->usedForMap();
            if (!$fields->isFor($key, $type, $map ?? [])) continue;
            $out[$key] = $d;
        }

        return $out;
    }

    /**
     * THE resolution: of usable($type), the defaults that fill $own (key => the page's own value): every field with no
     * own value or a blank one. @param array<string, ?string> $own
     * @return array<string, array{value: string, since: string, id: int}>
     */
    public static function filling(array $own, string $type, ?string $day = null): array
    {
        $out = [];
        foreach (self::usable($type, $day) as $key => $d) {
            if (trim((string) ($own[$key] ?? '')) === '') $out[$key] = $d;
        }

        return $out;
    }

    /**
     * filling() for $page: its own chatbot values ($own when read already, else PageSettings::all) and its type. Nothing
     * more is read while no default is set.
     * @return array<string, array{value: string, since: string, id: int}>
     */
    public static function forPage(string $page, ?array $own = null): array
    {
        if (!self::versions()) return [];
        $own ??= app(PageSettings::class)->all($page, ChatbotFields::PROVIDER);

        return self::filling($own, self::typeOf($page, $own));
    }

    /** $own with the defaults that fill it: the values the page uses. @return array<string, string> */
    public static function apply(string $page, array $own): array
    {
        foreach (self::forPage($page, $own) as $key => $d) $own[$key] = $d['value'];

        return $own;
    }

    /**
     * The page's type (PageType::of) from its own values: its own `page_type` row (no read), else the business type of
     * the page's own company (PageType::companyOf, spec 438; one read of its app setting).
     */
    public static function typeOf(string $page, array $own): string
    {
        $v = mb_strtolower(trim((string) ($own[PageType::KEY] ?? '')));
        if (isset(PageType::TYPES[$v])) return $v;

        return BusinessType::of(PageType::companyOf($page));
    }

    /** What $key of a page uses: own (its own value), default (a default fills it) or empty. */
    public static function source(string $key, ?string $own, array $filling): string
    {
        if (trim((string) $own) !== '') return self::OWN;

        return isset($filling[$key]) ? self::DEFAULT : self::EMPTY;
    }

    /**
     * A fingerprint of the defaults in use today (both types), for caches of what a page uses (the Check): '' while none
     * is set, so those caches keep their keys.
     */
    public static function print(): string
    {
        $versions = self::versions();
        if (!$versions) return '';
        $ids = [];
        foreach (array_keys(PageType::TYPES) as $type) $ids[$type] = array_map(fn ($d) => $d['id'], self::inUse($type, null, $versions));

        return sha1(json_encode($ids));
    }

    // ---- The platform screen ----

    /**
     * The fields of $type that take a default, key => label (the editor's words for that type): every editable field
     * used for $type or both, built-in ones by their fixed Used for and the added columns as both (each company's own
     * Used for decides when a page reads it). Never SHOP DETAILS (built) or a key too long for the row.
     * @return array<string, array{key: string, label: string, kind: string, group: string, hint: ?string, max: int}>
     */
    public static function fieldsFor(string $type): array
    {
        $fields = app(ChatbotFields::class);
        $out = [];
        foreach (app(PageSettingsScreen::class)->typedFields($type) as $f) {
            $k = (string) $f['key'];
            if (!($f['editable'] ?? false) || $k === ShopDetails::KEY || strlen($k) > self::MAX_FIELD || !ChatbotFields::isCopyable($k) && !in_array($k, ChatbotFields::INPUT_KEYS, true)) continue;
            if (!$fields->isFor($k, $type, [])) continue;
            $out[$k] = ['key' => $k, 'label' => (string) $f['label'], 'kind' => (string) $f['kind'], 'group' => (string) $f['group'], 'hint' => $f['hint'] ?? null, 'max' => (int) $f['max']];
        }

        return $out;
    }

    /**
     * Saves a version: $value from $from (Y-m-d, today or later). The same type, field and date again replaces that
     * version (the old row stays as history). @return ?string the refusal, or null when saved
     */
    public static function save(mixed $type, mixed $field, mixed $value, mixed $from, ?int $by): ?string
    {
        [$type, $field, $error] = self::target($type, $field);
        if ($error !== null) return $error;
        $value = is_string($value) ? trim(str_replace(["\r\n", "\r"], "\n", $value)) : '';
        if ($field === 'product_photos') $value = implode("\n", array_values(array_filter(array_map('trim', explode("\n", $value)), fn ($l) => $l !== '')));
        if ($value === '') return 'Type the default text. To stop using a default, use Remove.';
        if ($e = app(PageSettingsScreen::class)->valueError($field, $value)) return $e;
        $from = self::date($from);
        if ($from === null) return 'Effective from: pick a date (YYYY-MM-DD).';
        if ($from < self::today()) return 'Effective from: today or a later date.';

        $key = self::key($type, $field, $from);
        $status = DB::transaction(function () use ($key, $value, $by) {
            $current = self::rows()->where('key', $key)->where('active', true)->lockForUpdate()->orderByDesc('id')->get();
            $head = $current->first();
            if ($head && $current->count() === 1 && (string) $head->plainValue() === $value) return 'unchanged';
            foreach ($current as $old) self::retire($old, $by);
            PageSetting::create(['page_name' => self::PAGE, 'provider' => self::PROVIDER, 'key' => $key, 'value' => $value,
                'is_secret' => false, 'active' => true, 'created_by' => $by]);

            return $current->isEmpty() ? 'created' : 'replaced';
        });
        PageSettings::forget(self::PAGE);
        if ($status !== 'unchanged') Log::notice('PAGE_DEFAULT_SAVED', ['type' => $type, 'field' => $field, 'from' => $from, 'by' => $by, 'status' => $status]);

        return null;
    }

    /**
     * Removes a version. The one in use today: no default from now on (it and every earlier version stop; a scheduled
     * one still starts on its date). A scheduled one: it does not start. @return ?string the refusal, or null when done
     */
    public static function remove(mixed $type, mixed $field, mixed $from, ?int $by): ?string
    {
        [$type, $field, $error] = self::target($type, $field, false);
        if ($error !== null) return $error;
        $from = self::date($from);
        $dates = array_column(self::versions()[$type][$field] ?? [], 'from');
        $today = self::today();
        if ($from === null || !in_array($from, $dates, true)) return 'This default is not set.';
        if ($from <= $today && $from !== (self::inUse($type)[$field]['since'] ?? null)) return 'This default is no longer in use.';
        // Scheduled: that version only. In use: it and every earlier one (none of them is used again).
        $stop = $from > $today ? [$from] : array_values(array_filter($dates, fn ($d) => $d <= $from));

        DB::transaction(function () use ($type, $field, $stop, $by) {
            $keys = array_map(fn ($d) => self::key($type, $field, $d), $stop);
            foreach (self::rows()->whereIn('key', $keys)->where('active', true)->lockForUpdate()->get() as $row) self::retire($row, $by);
        });
        PageSettings::forget(self::PAGE);
        Log::notice('PAGE_DEFAULT_REMOVED', ['type' => $type, 'field' => $field, 'from' => $from, 'by' => $by]);

        return null;
    }

    /**
     * Every saved version of a field, newest save first: its text, effective date, who saved it and when, and its state
     * (in_use, scheduled, earlier = replaced by a later date, replaced = saved again for the same date, removed).
     * @return array<int, array<string, mixed>>
     */
    public static function history(string $type, string $field): array
    {
        if (!isset(PageType::TYPES[$type])) return [];
        $rows = self::rows()->where('key', 'like', $type . '.%')->orderByDesc('id')->limit(5000)->get()
            ->filter(fn ($r) => (self::parse((string) $r->key)['field'] ?? null) === $field)->take(self::HISTORY_LIMIT)->values();
        $users = DB::table('users')->whereIn('id', $rows->pluck('created_by')->merge($rows->pluck('replaced_by'))->filter()->unique()->values()->all())->pluck('name', 'id');
        $inUse = self::inUse($type)[$field]['id'] ?? null;
        $today = self::today();
        $last = []; // key => the id of the row before, oldest first
        $out = [];
        foreach ($rows->sortBy('id') as $r) {
            $from = self::parse((string) $r->key)['from'];
            $state = match (true) {
                (bool) $r->active && (int) $r->id === $inUse => 'in_use',
                (bool) $r->active && $from > $today => 'scheduled',
                (bool) $r->active => 'earlier',
                default => 'removed',
            };
            // An inactive row with a later save of the same date was replaced by it, not removed.
            if (isset($last[$r->key]) && $out[$last[$r->key]]['state'] === 'removed') $out[$last[$r->key]]['state'] = 'replaced';
            $last[$r->key] = (int) $r->id;
            $out[(int) $r->id] = ['id' => (int) $r->id, 'from' => $from, 'value' => (string) $r->plainValue(), 'state' => $state,
                'saved_at' => $r->created_at?->timezone(self::TZ)->format('Y-m-d H:i'), 'saved_by' => $r->created_by ? (string) ($users[$r->created_by] ?? 'user #' . $r->created_by) : null,
                'ended_at' => $r->active ? null : $r->replaced_at?->timezone(self::TZ)->format('Y-m-d H:i'),
                'ended_by' => !$r->active && $r->replaced_by ? (string) ($users[$r->replaced_by] ?? 'user #' . $r->replaced_by) : null];
        }

        return array_values(array_reverse($out));
    }

    /** The rows of the defaults (any state). */
    private static function rows()
    {
        return PageSetting::where('page_name', self::PAGE)->where('provider', self::PROVIDER);
    }

    private static function retire(PageSetting $row, ?int $by): void
    {
        $row->update(['active' => false, 'replaced_at' => now()] + ($by && \Illuminate\Support\Facades\Schema::hasColumn('page_settings', 'replaced_by') ? ['replaced_by' => $by] : []));
    }

    /** @return array{0: string, 1: string, 2: ?string} type, field and the refusal (null when both are known) */
    private static function target(mixed $type, mixed $field, bool $mustTake = true): array
    {
        $type = is_string($type) ? mb_strtolower(trim($type)) : '';
        $field = is_string($field) ? mb_strtolower(trim($field)) : '';
        if (!isset(PageType::TYPES[$type])) return [$type, $field, 'Pick Orders or Appointments.'];
        if (!preg_match('/^[a-z0-9_]{1,' . self::MAX_FIELD . '}$/', $field)) return [$type, $field, 'This field takes no default.'];
        if ($mustTake && !isset(self::fieldsFor($type)[$field])) return [$type, $field, 'This field takes no default for ' . PageType::TYPES[$type] . ' pages.'];

        return [$type, $field, null];
    }

    private static function date(mixed $v): ?string
    {
        if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($v), $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return null;

        return trim($v);
    }
}
