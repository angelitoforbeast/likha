<?php

namespace App\Http\Controllers;

use App\Services\Bookings\BookingDesk;
use App\Services\Bookings\BookingDeskViews;
use App\Services\Bookings\BookingError;
use App\Support\Company;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Spec 446: the JSON of the desk's views (/bookings/data/schedule, list, attention, slots). The rights are BookingDesk's,
 * as for the calendar: an Appointments company, the permission map of /bookings, a page among the person's pages (a
 * page with bookings counts for the reads; the slots panel takes an Appointments page, as a new booking does).
 */
class BookingDeskViewsController extends Controller
{
    public function __construct(private BookingDesk $desk, private BookingDeskViews $views)
    {
    }

    public function schedule(Request $request): JsonResponse
    {
        return $this->json(fn ($uid, $co) => $this->views->schedule($co, $this->page($uid, $co, $request, true), (string) $request->query('date', '')));
    }

    public function list(Request $request): JsonResponse
    {
        return $this->json(fn ($uid, $co) => $this->views->list($co, $this->page($uid, $co, $request, true), $request->query()));
    }

    public function attention(Request $request): JsonResponse
    {
        return $this->json(fn ($uid, $co) => $this->views->attention($co, $this->page($uid, $co, $request, true)));
    }

    public function slots(Request $request): JsonResponse
    {
        return $this->json(fn ($uid, $co) => $this->views->slots($co, $this->page($uid, $co, $request, false), $request->query()));
    }

    private function page(int $uid, string $co, Request $request, bool $booked): string
    {
        return $this->desk->page($uid, $co, $request->query('page'), false, $booked);
    }

    private function json(Closure $work): JsonResponse
    {
        $user = Auth::user();
        $raw = $user?->employeeProfile?->role ?? $user?->role ?? null;
        $role = $raw !== null ? preg_replace('/\s+/u', ' ', trim((string) $raw)) : null;
        $uid = (int) $user->id;
        $co = Company::ofUser($user);
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        try {
            return response()->json(Company::as($co, function () use ($work, $uid, $role, $co) {
                $this->desk->guard($co, $role);

                return $work($uid, $co);
            }), 200, [], $flags);
        } catch (BookingError $e) {
            return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()] + $e->extra, $e->status(), [], $flags);
        } catch (Throwable $e) {
            Log::warning('bookings: view failed', ['route' => (string) request()->route()?->getName(), 'exception' => $e::class]);

            return response()->json(['error' => 'unavailable', 'message' => 'Something went wrong. Try again.'], 503);
        }
    }
}
