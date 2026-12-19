<?php

namespace App\Http\Controllers;

use App\Services\Bookings\BookingDesk;
use App\Services\Bookings\BookingError;
use App\Services\Bookings\BookingJsonPreview;
use App\Services\Bookings\BookingRawData;
use App\Services\Bookings\CalendarFields;
use App\Support\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Spec 445: /bookings/raw, the Raw data of a page (its records with every field, the search, the flags), its Calendar
 * fields (the mapping of the booking card; Save and Reset for the CEO and the Owner, like the booking setup) and Preview
 * JSON (pasted JSON checked against the mapping; never written). The rights are BookingDesk's: the company takes
 * appointments, the person may view /bookings, and the page is one of the person's pages (else 404), in the person's
 * own company.
 */
class BookingRawController extends Controller
{
    public const TABS = ['raw', 'fields', 'json'];

    public function __construct(private BookingDesk $desk, private BookingRawData $raw, private CalendarFields $fields, private BookingJsonPreview $json)
    {
    }

    public function index(Request $request)
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'raw';

        return $this->screen($request, $tab);
    }

    /** Calendar fields: action preview (nothing saved), save, or reset (the CEO and the Owner). */
    public function saveFields(Request $request)
    {
        $action = in_array($request->input('action'), ['preview', 'save', 'reset'], true) ? $request->input('action') : 'preview';
        $in = ['card' => array_values(array_filter((array) $request->input('card', []), 'is_string'))];
        foreach (array_keys(CalendarFields::ROLES) as $role) $in[$role] = is_string($request->input($role)) ? $request->input($role) : '';

        return $this->screen($request, 'fields', function (string $co, string $page, int $uid, ?string $role) use ($action, $in) {
            if ($action !== 'preview' && !BookingDesk::canSetup($role)) abort(403);
            $known = array_keys(CalendarFields::knownFields($co, $page));
            if ($action === 'reset') {
                $this->fields->reset($page, $uid);

                return ['notice' => 'Calendar fields are back to the defaults.'];
            }
            [$map, $errors] = CalendarFields::check($in, $known);
            if ($errors) return ['errors' => $errors, 'draft' => $map];
            if ($action === 'save') {
                $this->fields->save($page, $in, $known, $uid);

                return ['notice' => 'Calendar fields saved.'];
            }

            return ['draft' => $map, 'notice' => 'Preview only: nothing is saved yet.', 'previewing' => true];
        });
    }

    /** Preview JSON: read only. */
    public function preview(Request $request)
    {
        $text = $request->input('json');

        return $this->screen($request, 'json', fn (string $co, string $page) => [
            'preview' => $this->json->preview($text, $this->fields->of($page)), 'pasted' => is_string($text) ? mb_substr($text, 0, BookingJsonPreview::MAX_BYTES) : '',
        ]);
    }

    /** The screen of $tab for the asked page; $work (optional) runs first and its answer goes to the view. */
    private function screen(Request $request, string $tab, ?\Closure $work = null)
    {
        [$uid, $role, $co] = $this->who();

        return Company::as($co, function () use ($request, $tab, $work, $uid, $role, $co) {
            try {
                $this->desk->guard($co, $role);
                $page = $this->desk->page($uid, $co, $request->input('page'), true, true);
            } catch (BookingError $e) {
                abort($e->status() === 403 ? 403 : 404);
            }
            $extra = $work ? $work($co, $page, $uid, $role) : [];
            [$from, $to] = BookingRawData::range($request->input('from'), $request->input('to'));
            $data = $this->raw->of($co, $page, $from, $to, $tab === 'raw' ? $request->input('q', '') : '', $tab === 'raw' && $request->query('system') === '1'); // spec 449
            $map = $extra['draft'] ?? $this->fields->of($page);
            $known = CalendarFields::knownFields($co, $page);

            return response()->view('bookings.raw', $extra + [
                'tab' => $tab, 'page' => $page, 'pages' => $this->desk->pages($uid, $co, true), 'company' => Company::name($co),
                'canSave' => BookingDesk::canSetup($role), 'data' => $data, 'map' => $map, 'saved' => $this->fields->of($page), 'known' => $known,
                'sample' => $tab === 'fields' ? $this->raw->sample($co, $page, $from, $to, $map) : null,
                'errors445' => $extra['errors'] ?? [], 'maxBytes' => BookingJsonPreview::MAX_BYTES, 'maxRows' => BookingJsonPreview::MAX_ROWS,
            ], !empty($extra['errors']) ? 422 : 200);
        });
    }

    /** @return array{0: int, 1: ?string, 2: string} user id, role, company (as BookingsController) */
    private function who(): array
    {
        $user = Auth::user();
        $raw = $user?->employeeProfile?->role ?? $user?->role ?? null;

        return [(int) $user->id, $raw !== null ? preg_replace('/\s+/u', ' ', trim((string) $raw)) : null, Company::ofUser($user)];
    }
}
