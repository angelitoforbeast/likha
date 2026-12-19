<?php

namespace App\Http\Controllers;

use App\Services\Bookings\BookingError;
use App\Services\Bookings\BookingRawScreen;
use App\Support\Company;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Spec 445: /bookings/raw, the Raw data of a page (its records with every field, the search, the flags), its Calendar
 * fields (the mapping of the booking card; Save and Reset for the CEO and the Owner, like the booking setup) and Preview
 * JSON (pasted JSON checked against the mapping; never written). The rights are BookingDesk's: the company takes
 * appointments, the person may view /bookings, and the page is one of the person's pages (else 404), in the person's
 * own company. Spec 448: the screen's data is BookingRawScreen's, the same the bot's identity API answers as JSON.
 */
class BookingRawController extends Controller
{
    public const TABS = BookingRawScreen::TABS;

    public function __construct(private BookingRawScreen $screen)
    {
    }

    public function index(Request $request)
    {
        return $this->view(fn ($uid, $role, $co) => $this->screen->show($uid, $role, $co, $request->input(), $request->query('tab')));
    }

    /** Calendar fields: action preview (nothing saved), save, or reset (the CEO and the Owner). */
    public function saveFields(Request $request)
    {
        return $this->view(fn ($uid, $role, $co) => $this->screen->fields($uid, $role, $co, $request->input()));
    }

    /** Preview JSON: read only. */
    public function preview(Request $request)
    {
        return $this->view(fn ($uid, $role, $co) => $this->screen->preview($uid, $role, $co, $request->input()));
    }

    /** The bookings.raw screen of $work's data and status; a refusal is 403 (no right) or 404. */
    private function view(Closure $work)
    {
        [$uid, $role, $co] = $this->who();

        return Company::as($co, function () use ($work, $uid, $role, $co) {
            try {
                [$data, $status] = $work($uid, $role, $co);
            } catch (BookingError $e) {
                abort($e->status() === 403 ? 403 : 404);
            }

            return response()->view('bookings.raw', $data, $status);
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
