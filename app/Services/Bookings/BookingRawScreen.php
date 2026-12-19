<?php

namespace App\Services\Bookings;

use App\Support\Company;

/**
 * Spec 445/448: the data of the Raw data, Calendar fields and Preview JSON screen of a page, for the site's /bookings/raw
 * (drawn by the bookings.raw view) and the bot's identity API (answered as JSON) alike. The rights are BookingDesk's: the
 * company takes appointments, the person may view /bookings, the page is one of the person's pages (else BookingError
 * not_found / forbidden), in the person's own company (the caller runs it inside Company::as). Calendar fields' Save and
 * Reset are for the CEO and the Owner (forbidden otherwise); Preview JSON never writes. $in is the call's input (query
 * and body): page, from, to, q, system (spec 449: 1 shows the system fields in Raw data), action, card, the mapping's
 * roles, json.
 */
class BookingRawScreen
{
    public const TABS = ['raw', 'fields', 'json'];

    public function __construct(private BookingDesk $desk, private BookingRawData $raw, private CalendarFields $fields, private BookingJsonPreview $json)
    {
    }

    /** The screen of a tab (raw, fields, json; anything else is raw). @return array{0: array, 1: int} the data and its status */
    public function show(int $uid, ?string $role, string $co, array $in, mixed $tab): array
    {
        return $this->screen($uid, $role, $co, $in, in_array($tab, self::TABS, true) ? $tab : 'raw');
    }

    /** Calendar fields: action preview (nothing saved), save, or reset (the CEO and the Owner). @return array{0: array, 1: int} */
    public function fields(int $uid, ?string $role, string $co, array $in): array
    {
        $action = in_array($in['action'] ?? null, ['preview', 'save', 'reset'], true) ? $in['action'] : 'preview';
        $map = ['card' => array_values(array_filter((array) ($in['card'] ?? []), 'is_string'))];
        foreach (array_keys(CalendarFields::ROLES) as $r) $map[$r] = is_string($in[$r] ?? null) ? $in[$r] : '';

        return $this->screen($uid, $role, $co, $in, 'fields', function (string $co, string $page) use ($action, $map, $uid, $role) {
            if ($action !== 'preview' && !BookingDesk::canSetup($role)) throw new BookingError('forbidden', "You can't do this.");
            $known = array_keys(CalendarFields::knownFields($co, $page));
            if ($action === 'reset') {
                $this->fields->reset($page, $uid);

                return ['notice' => 'Calendar fields are back to the defaults.'];
            }
            [$checked, $errors] = CalendarFields::check($map, $known);
            if ($errors) return ['errors' => $errors, 'draft' => $checked];
            if ($action === 'save') {
                $this->fields->save($page, $map, $known, $uid);

                return ['notice' => 'Calendar fields saved.'];
            }

            return ['draft' => $checked, 'notice' => 'Preview only: nothing is saved yet.', 'previewing' => true];
        });
    }

    /** Preview JSON: read only. @return array{0: array, 1: int} */
    public function preview(int $uid, ?string $role, string $co, array $in): array
    {
        $text = $in['json'] ?? null;

        return $this->screen($uid, $role, $co, $in, 'json', fn (string $co, string $page) => [
            'preview' => $this->json->preview($text, $this->fields->of($page)), 'pasted' => is_string($text) ? mb_substr($text, 0, BookingJsonPreview::MAX_BYTES) : '',
        ]);
    }

    /** The data of $tab for the asked page; $work (optional) runs first and its answer joins the data. */
    private function screen(int $uid, ?string $role, string $co, array $in, string $tab, ?\Closure $work = null): array
    {
        $this->desk->guard($co, $role);
        $page = $this->desk->page($uid, $co, $in['page'] ?? null, true, true);
        $extra = $work ? $work($co, $page) : [];
        [$from, $to] = BookingRawData::range($in['from'] ?? null, $in['to'] ?? null);
        // Spec 449: the system fields are hidden unless the Raw data tab asks system=1 (the site's screen and the bot's API alike).
        $system = $tab === 'raw' && in_array($in['system'] ?? null, ['1', 1, true], true);
        $data = $this->raw->of($co, $page, $from, $to, $tab === 'raw' ? ($in['q'] ?? '') : '', $system);
        $map = $extra['draft'] ?? $this->fields->of($page);
        $known = CalendarFields::knownFields($co, $page);

        return [$extra + [
            'tab' => $tab, 'page' => $page, 'pages' => $this->desk->pages($uid, $co, true), 'company' => Company::name($co),
            'canSave' => BookingDesk::canSetup($role), 'data' => $data, 'map' => $map, 'saved' => $this->fields->of($page), 'known' => $known,
            'sample' => $tab === 'fields' ? $this->raw->sample($co, $page, $from, $to, $map) : null,
            'errors445' => $extra['errors'] ?? [], 'maxBytes' => BookingJsonPreview::MAX_BYTES, 'maxRows' => BookingJsonPreview::MAX_ROWS,
        ], !empty($extra['errors']) ? 422 : 200];
    }
}
