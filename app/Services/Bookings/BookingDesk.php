<?php

namespace App\Services\Bookings;

use App\Models\Appointment;
use App\Support\AccountRoles;
use App\Support\BusinessType;
use App\Support\Company;
use App\Support\NavAccess;
use App\Support\PageType;
use App\Support\PlatformAdmins;

/**
 * Spec 412: the person's booking actions, the one place for the rights, shared by the site's screens (/bookings,
 * /bookings/setup) and the bot's identity API. Every call names the person (user id, role as the site has it) and their
 * company:
 * - the company must take appointments (spec 424: an Appointments company, or one with an Appointments page), else
 *   not_found; the page must be an Appointments page (PageType), else not_found;
 * - view and use (calendar, day, open times, add, change a booking): the site's permission map for /bookings
 *   (NavAccess: the role's Bookings link; the CEO and the Owner always), and the page among the person's pages (the org
 *   chart's teams, BookingPages);
 * - setup writes (services, staff, hours, settings, key, sources, flow): the CEO and the Owner only;
 * - spec 436: the setup follows the page's type (PageType), not the company's business type, and the company's business
 *   type is changed by the platform admins only.
 */
class BookingDesk
{
    public const URL = '/bookings';
    /** Spec 436: the setup of an Orders page (or with no Appointments page). */
    public const ORDERS_PAGE = 'This page takes orders. Set its Type to Appointments in Page settings to take bookings.';

    public function __construct(private Bookings $bookings, private BookingView $view, private BookingSetup $setup, private BookingSettings $settings, private BookingDeskViews $views)
    {
    }

    public static function canView(?string $role): bool
    {
        return NavAccess::allows($role, self::URL);
    }

    public static function canSetup(?string $role): bool
    {
        return AccountRoles::isCeoOrOwner($role);
    }

    /** The company takes appointments (spec 424: some page of it does) and the person may view: else BookingError (not_found / forbidden). */
    public function guard(string $co, ?string $role, bool $setup = false): void
    {
        if (!PageType::companyHasAppointments($co)) throw new BookingError('not_found', 'Bookings are for pages that take appointments.');
        if ($setup ? !self::canSetup($role) : !self::canView($role)) throw new BookingError('forbidden', "You can't do this.");
    }

    /**
     * The page name among the person's Appointments pages, else not_found. $first (spec 424, the GETs of the calendar and
     * the setup): no page asked = the first of them. $booked (amendment 424-1: seeing, changing and cancelling bookings):
     * a page with bookings counts too, so a page switched back to Orders keeps its bookings; a new booking, its open times
     * and the setup take Appointments pages only.
     */
    public function page(int $userId, string $co, mixed $page, bool $first = false, bool $booked = false): string
    {
        if ($first && (!is_string($page) || trim($page) === '')) $page = ($this->pages($userId, $co)[0] ?? $this->pages($userId, $co, $booked)[0] ?? [])['name'] ?? null;
        $name = BookingPages::pick($userId, $co, $page, $booked);
        if ($name === null) throw new BookingError('not_found', 'Pick one of your pages.');

        return $name;
    }

    /** @return list<array{key: string, name: string}> $booked: as page() */
    public function pages(int $userId, string $co, bool $booked = false): array
    {
        $out = [];
        foreach (BookingPages::forUser($userId, $co, $booked) as $key => $name) $out[] = ['key' => (string) $key, 'name' => $name];

        return $out;
    }

    public function calendar(int $userId, ?string $role, string $co, array $q): array
    {
        $this->guard($co, $role);
        $page = $this->page($userId, $co, $q['page'] ?? null, true, true);
        $service = isset($q['service']) && $q['service'] !== '' && $q['service'] !== null ? $this->bookings->service($co, $page, $q['service'], false)->id : null;

        return $this->view->calendar($co, $page, (string) ($q['month'] ?? ''), $service) + ['pages' => $this->pages($userId, $co, true)];
    }

    public function day(int $userId, ?string $role, string $co, array $q): array
    {
        $this->guard($co, $role);

        return $this->view->day($co, $this->page($userId, $co, $q['page'] ?? null, false, true), (string) ($q['date'] ?? ''));
    }

    public function openTimes(int $userId, ?string $role, string $co, array $q): array
    {
        $this->guard($co, $role);
        $ignore = isset($q['booking']) && ctype_digit((string) $q['booking']) ? (int) $q['booking'] : null;
        // Amendment 424-1: the open times of a new booking take an Appointments page; moving a booking (booking = its id)
        // also a page with bookings, for a booking of that page only.
        $page = $this->page($userId, $co, $q['page'] ?? null, false, $ignore !== null);
        if ($ignore !== null) $this->bookings->appointment($co, $ignore, $page);
        $service = $this->bookings->service($co, $page, $q['service'] ?? null);
        $staff = $this->bookings->staff($co, $page, $q['staff'] ?? null);
        // Spec 444: the desk's open times (15-minute starts, no minimum notice) for the duration asked (else the booking's or the service's).
        $duration = isset($q['duration_min']) && ctype_digit((string) $q['duration_min']) ? (int) $q['duration_min'] : null;

        return $this->view->openTimes($co, $page, (string) ($q['date'] ?? ''), $service, $staff, $ignore, OpenTimes::desk($duration));
    }

    /**
     * Spec 446/448: the desk's views (Day, List, Needs attention, Available slots) for the site's screen and the bot's
     * identity API alike: the guard, then a page among the person's pages (a page with bookings counts for the reads; the
     * slots panel takes an Appointments page, as a new booking does), then BookingDeskViews.
     */
    public function schedule(int $userId, ?string $role, string $co, array $q): array
    {
        $this->guard($co, $role);

        return $this->views->schedule($co, $this->page($userId, $co, $q['page'] ?? null, false, true), (string) ($q['date'] ?? ''));
    }

    public function list(int $userId, ?string $role, string $co, array $q): array
    {
        $this->guard($co, $role);

        return $this->views->list($co, $this->page($userId, $co, $q['page'] ?? null, false, true), $q);
    }

    public function attention(int $userId, ?string $role, string $co, array $q): array
    {
        $this->guard($co, $role);

        return $this->views->attention($co, $this->page($userId, $co, $q['page'] ?? null, false, true));
    }

    public function slots(int $userId, ?string $role, string $co, array $q): array
    {
        $this->guard($co, $role);

        return $this->views->slots($co, $this->page($userId, $co, $q['page'] ?? null), $q);
    }

    /**
     * Add booking: {page, source (walk_in | phone; none = manual, as before 444), service, staff, date, time, duration_min,
     * customer_name, phone, notes, fields, request_key}. Spec 444: a time just taken or not open answers with the open
     * times of that day (options).
     */
    public function create(int $userId, ?string $role, string $co, array $in): array
    {
        $this->guard($co, $role);
        $page = $this->page($userId, $co, $in['page'] ?? null);
        $source = $in['source'] ?? null;
        if ($source !== null && $source !== '' && !in_array($source, Appointment::DESK_SOURCES, true)) throw BookingError::invalid('Source: Walk-in or Phone.');
        $a = $this->withOptions($co, $page, $in, null, fn () => $this->bookings->book($co, $page, ['psid' => null] + $in, $source ?: 'manual', $userId));

        return ['booking' => $this->view->cards($co, $page, [$a])[0]];
    }

    /** Spec 444: block a staff member's time: {page, staff, date, start, end, whole_day, reason}. */
    public function block(int $userId, ?string $role, string $co, array $in): array
    {
        $this->guard($co, $role);
        $page = $this->page($userId, $co, $in['page'] ?? null);
        $a = $this->bookings->block($co, $page, $in, $userId);

        return ['booking' => $this->view->cards($co, $page, [$a])[0]];
    }

    /**
     * Change a booking: {action: confirm | cancel | no_show | done | arrived | status | edit | reschedule | reminder |
     * block_edit | unblock, status, reason, date, time, staff, service, duration_min, customer_name, phone, notes, fields,
     * start, end, whole_day, reminder_at, reminder_off, version}. Spec 444: a `version` older than the booking's last
     * change is refused (stale); a call without one (the bot's) is not checked. A move to a time just taken or not open
     * answers with the open times of that day (options).
     */
    public function patch(int $userId, ?string $role, string $co, int $id, array $in): array
    {
        $this->guard($co, $role);
        $a = $this->bookings->appointment($co, $id);
        $page = $this->page($userId, $co, (string) $a->page_name, false, true); // a booking of a page the person can't see: not found
        $action = is_string($in['action'] ?? null) ? $in['action'] : '';
        $v = $in['version'] ?? null;
        $a = match ($action) {
            'reschedule' => $this->withOptions($co, $page, $in, $a, fn () => $this->bookings->reschedule($co, $a, $in['date'] ?? null, $in['time'] ?? null, $in['staff'] ?? null, $userId, true, $v)),
            'edit' => $this->withOptions($co, $page, $in, $a, fn () => $this->bookings->edit($co, $a, $in, $userId, $v)),
            // Spec 447: reminder_preset (1d, 2d, 4h, 2h, 1h, custom with reminder_at); reminder_at alone = custom, as before.
            'reminder' => $this->bookings->setReminder($a, $in['reminder_at'] ?? null, !empty($in['reminder_off']), $userId, $in['reminder_preset'] ?? null),
            'block_edit' => $this->bookings->editBlock($co, $a, $in, $userId, $v),
            'unblock' => $this->bookings->unblock($a, $userId, $v),
            default => $this->bookings->setStatus($a, $action, $in['reason'] ?? null, $userId, $v, $in['status'] ?? null),
        };

        return ['booking' => $this->view->cards($co, $page, [$a])[0], 'clashes' => $this->view->clashCount($co, $page)];
    }

    /**
     * Spec 444: run a write that takes a time; refused as taken or not open, the refusal carries the open times of the
     * day asked (options: [{time, value, staff_id, staff}]) for the service, staff member and duration of the form.
     */
    private function withOptions(string $co, string $page, array $in, ?Appointment $a, \Closure $write): Appointment
    {
        try {
            return $write();
        } catch (BookingError $e) {
            if (!in_array($e->errorCode, ['taken', 'outside_hours'], true)) throw $e;
            $options = [];
            try {
                $service = isset($in['service']) && $in['service'] !== '' && $in['service'] !== null ? $this->bookings->service($co, $page, $in['service'])
                    : ($a ? $this->bookings->service($co, $page, (string) $a->service_id, false) : null);
                $staffRef = isset($in['staff']) && $in['staff'] !== '' && $in['staff'] !== null ? $in['staff'] : ($a?->staff_id ? (string) $a->staff_id : null);
                $staff = $staffRef !== null ? $this->bookings->staff($co, $page, $staffRef) : null;
                $date = (string) ($in['date'] ?? ($a ? $a->starts_at->format('Y-m-d') : ''));
                $duration = isset($in['duration_min']) && ctype_digit((string) $in['duration_min']) ? (int) $in['duration_min'] : ($a ? (int) $a->duration_min : null);
                if ($service !== null && $date !== '') $options = $this->view->openTimes($co, $page, $date, $service, $staff, $a?->id, OpenTimes::desk($duration))['times'];
            } catch (BookingError) {
                $options = [];
            }

            throw new BookingError($e->errorCode, $e->getMessage(), $e->extra + ['options' => $options]);
        }
    }

    /**
     * Spec 436: the setup of an Appointments page, whatever the company's business type: its services, staff, hours and
     * settings, `page_type` (appointments) and the person's Appointments pages. No company business type in it. An Orders
     * page of the person's, or no Appointments page at all: not_found with the plain line (ORDERS_PAGE), `page_type`
     * orders, `page` (that page, or null) and `pages` (the Appointments pages), so the bot shows what the site shows.
     */
    public function setupOf(int $userId, ?string $role, string $co, array $q): array
    {
        $open = true;
        try {
            $this->guard($co, $role);
        } catch (BookingError $e) {
            // No Appointments page in the company: always a refusal below (the plain line for the person's own page).
            if ($e->errorCode !== 'not_found') throw $e;
            $open = false;
        }
        $target = $this->setupTarget($userId, $co, $q['page'] ?? null);
        // A named page that is not one of the person's, or a person who sees no page of the company: as before.
        if ($target['asked'] && !$target['matched'] || $target['page'] === null && !$target['seen']) throw new BookingError('not_found', 'Pick one of your pages.');
        if (!$open || $target['page_type'] !== BusinessType::APPOINTMENTS) throw self::ordersPage($target['page'], $target['pages']);

        return $this->view->setupOf($co, $target['page']) + ['page_type' => BusinessType::APPOINTMENTS, 'can_edit' => self::canSetup($role), 'pages' => $target['pages']];
    }

    /**
     * Spec 436: the page the Setup opens and its type. $asked (any spelling): an Appointments page of the person's (that
     * page); an Orders page of the person's (that page, type orders). Else, and with no page asked, the first Appointments
     * page the person sees (spec 424), or no page (type orders). `asked`: a page was named; `matched`: it is one of the
     * person's pages; `seen`: the person sees some page of the company (none: "No pages yet").
     *
     * @return array{page: ?string, page_type: string, pages: list<array{key: string, name: string}>, asked: bool, matched: bool, seen: bool}
     */
    public function setupTarget(int $userId, string $co, mixed $asked): array
    {
        $pages = PageType::companyHasAppointments($co) ? $this->pages($userId, $co) : [];
        $key = Company::pageKey(is_string($asked) ? $asked : '');
        $out = ['pages' => $pages, 'asked' => $key !== ''];
        if ($key !== '') {
            foreach ($pages as $p) if ($p['key'] === $key) return $out + ['page' => $p['name'], 'page_type' => BusinessType::APPOINTMENTS, 'matched' => true, 'seen' => true];
            $own = BookingPages::seenBy($userId, $co)[$key] ?? null;
            if ($own !== null) return $out + ['page' => $own, 'page_type' => PageType::of($own, $co), 'matched' => true, 'seen' => true];
        }
        $out['matched'] = false;
        if ($pages !== []) return $out + ['page' => $pages[0]['name'], 'page_type' => BusinessType::APPOINTMENTS, 'seen' => true];

        return $out + ['page' => null, 'page_type' => BusinessType::ORDERS, 'seen' => BookingPages::seenBy($userId, $co) !== []];
    }

    /** Spec 436: the refusal of the setup of an Orders page (or with no Appointments page), with the plain line. */
    public static function ordersPage(?string $page, array $pages): BookingError
    {
        return new BookingError('not_found', self::ORDERS_PAGE, ['page' => $page, 'page_type' => BusinessType::ORDERS, 'pages' => $pages]);
    }

    public function saveServices(int $userId, ?string $role, string $co, array $in): array
    {
        $this->guard($co, $role, true);
        $page = $this->page($userId, $co, $in['page'] ?? null);
        $this->setup->saveServices($co, $page, $in['services'] ?? null, $userId);

        return $this->view->setupOf($co, $page);
    }

    public function saveStaff(int $userId, ?string $role, string $co, array $in): array
    {
        $this->guard($co, $role, true);
        $page = $this->page($userId, $co, $in['page'] ?? null);
        $this->setup->saveStaff($co, $page, $in['staff'] ?? null, $userId);

        return $this->view->setupOf($co, $page);
    }

    /** {page, weekly, dates, confirm}: an hours change that leaves bookings outside is refused (clashes) until confirmed. */
    public function saveHours(int $userId, ?string $role, string $co, int $staffId, array $in): array
    {
        $this->guard($co, $role, true);
        $page = $this->page($userId, $co, $in['page'] ?? null);
        $staff = $this->setup->oneStaff($co, $page, $staffId);
        $r = $this->setup->saveHours($co, $staff, $in, !empty($in['confirm']));

        return ['hours' => $this->setup->hours($staff), 'clashes_marked' => $r['clashes'], 'clashes' => $this->view->clashCount($co, $page)];
    }

    /**
     * {page, slot_step, horizon_days, min_notice_min, reminder_lead_min, reminder_text, enabled, auto_confirm}. Spec 436: a
     * `business_type` in it is refused (403, nothing saved) unless the person is a platform admin.
     */
    public function saveSettings(int $userId, ?string $role, string $co, array $in): array
    {
        $this->guard($co, $role, true);
        $page = $this->page($userId, $co, $in['page'] ?? null);
        if (array_key_exists('business_type', $in)) self::mayChangeBusinessType($userId);
        $errors = $this->settings->save($page, $in, $userId);
        if ($errors) throw new BookingError('invalid', (string) reset($errors), ['fields' => $errors]);
        if (array_key_exists('business_type', $in) && ($e = BusinessType::set($co, $in['business_type']))) throw BookingError::invalid($e);

        return ['settings' => $this->settings->of($page), 'page_type' => BusinessType::APPOINTMENTS];
    }

    /** Spec 436: a platform admin sets the company's business type; everyone else is refused (403). */
    public function setBusinessType(int $userId, string $co, mixed $type): string
    {
        self::mayChangeBusinessType($userId);
        if ($e = BusinessType::set($co, $type)) throw BookingError::invalid($e);

        return BusinessType::of($co);
    }

    /** Spec 436: only the platform admins change a company's business type (after sign-up). */
    public static function mayChangeBusinessType(int $userId): void
    {
        if (!PlatformAdmins::is($userId)) throw new BookingError('forbidden', BusinessType::ONLY_PLATFORM);
    }

    public static function active(Appointment $a): bool
    {
        return $a->active();
    }
}
