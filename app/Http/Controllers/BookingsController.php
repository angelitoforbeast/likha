<?php

namespace App\Http\Controllers;

use App\Services\Bookings\BookingDesk;
use App\Services\Bookings\BookingError;
use App\Services\Bookings\BookingFlow;
use App\Services\Bookings\BookingSettings;
use App\Services\Chatbot\BotcakeOutbox;
use App\Support\BusinessType;
use App\Support\Company;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Spec 412: /bookings (the Booking calendar) and /bookings/setup, and the JSON of their actions. The rights are
 * BookingDesk's (the same as the bot's identity API): an Appointments company only (404 otherwise), the permission map of
 * /bookings for viewing and using, the CEO and the Owner for the setup. The setup page itself opens for the CEO/Owner of
 * an Orders company too, so the business type can be switched there.
 */
class BookingsController extends Controller
{
    public function __construct(private BookingDesk $desk, private BookingFlow $flow, private BookingSettings $settings)
    {
    }

    public function index(Request $request)
    {
        [$uid, $role, $co] = $this->who();
        try {
            $this->desk->guard($co, $role);
        } catch (BookingError $e) {
            abort($e->status() === 403 ? 403 : 404);
        }
        $pages = $this->desk->pages($uid, $co);

        return view('bookings.index', [
            'pages' => $pages, 'company' => Company::name($co), 'canSetup' => BookingDesk::canSetup($role),
            'page' => $this->initialPage($request, $pages), 'today' => now('Asia/Manila')->toDateString(),
        ]);
    }

    public function setup(Request $request)
    {
        [$uid, $role, $co] = $this->who();
        if (!BookingDesk::canSetup($role)) abort(404);
        $appointments = BusinessType::appointments($co);
        $pages = $appointments ? $this->desk->pages($uid, $co) : [];
        $page = $this->initialPage($request, $pages);

        return view('bookings.setup', [
            'pages' => $pages, 'company' => Company::name($co), 'page' => $page, 'businessType' => BusinessType::of($co), 'types' => BusinessType::TYPES,
            'appointments' => $appointments, 'hasKey' => $appointments && $this->settings->apiKey($co) !== '',
            'flow' => $appointments && $page !== null ? $this->flowOf($page) : null, 'repliesOn' => BotcakeOutbox::enabled(),
        ]);
    }

    public function calendar(Request $request): JsonResponse
    {
        return $this->json(fn ($uid, $role, $co) => $this->desk->calendar($uid, $role, $co, $request->query()));
    }

    public function day(Request $request): JsonResponse
    {
        return $this->json(fn ($uid, $role, $co) => $this->desk->day($uid, $role, $co, $request->query()));
    }

    public function openTimes(Request $request): JsonResponse
    {
        return $this->json(fn ($uid, $role, $co) => $this->desk->openTimes($uid, $role, $co, $request->query()));
    }

    public function setupData(Request $request): JsonResponse
    {
        return $this->json(function ($uid, $role, $co) use ($request) {
            $data = $this->desk->setupOf($uid, $role, $co, $request->query());
            $data['flow'] = $this->flowOf($data['page']);

            return $data;
        });
    }

    public function create(Request $request): JsonResponse
    {
        return $this->json(fn ($uid, $role, $co) => $this->desk->create($uid, $role, $co, $request->json()->all()), 201);
    }

    public function patch(Request $request, int $id): JsonResponse
    {
        return $this->json(fn ($uid, $role, $co) => $this->desk->patch($uid, $role, $co, $id, $request->json()->all()));
    }

    public function services(Request $request): JsonResponse
    {
        return $this->json(fn ($uid, $role, $co) => $this->desk->saveServices($uid, $role, $co, $request->json()->all()));
    }

    public function staff(Request $request): JsonResponse
    {
        return $this->json(fn ($uid, $role, $co) => $this->desk->saveStaff($uid, $role, $co, $request->json()->all()));
    }

    public function hours(Request $request, int $id): JsonResponse
    {
        return $this->json(fn ($uid, $role, $co) => $this->desk->saveHours($uid, $role, $co, $id, $request->json()->all()));
    }

    public function settings(Request $request): JsonResponse
    {
        return $this->json(fn ($uid, $role, $co) => $this->desk->saveSettings($uid, $role, $co, $request->json()->all()));
    }

    public function businessType(Request $request): JsonResponse
    {
        return $this->json(fn ($uid, $role, $co) => ['business_type' => $this->desk->setBusinessType($role, $co, $request->input('business_type'))]);
    }

    /** A new flow API key for the company, shown once (the CEO pastes nothing: the sources take it on "Add sources"). */
    public function apiKey(): JsonResponse
    {
        return $this->json(function ($uid, $role, $co) {
            $this->desk->guard($co, $role, true);
            $key = $this->settings->newApiKey($co, $uid);
            $this->flowSourcesRefresh($co, $uid);

            return ['key' => $key, 'last4' => substr($key, -4)];
        });
    }

    public function sources(): JsonResponse
    {
        return $this->json(function ($uid, $role, $co) {
            $this->desk->guard($co, $role, true);

            return ['sources' => $this->flow->ensureSources($co, $uid)];
        });
    }

    public function flow(Request $request): JsonResponse
    {
        return $this->json(function ($uid, $role, $co) use ($request) {
            $this->desk->guard($co, $role, true);
            $page = $this->desk->page($uid, $co, $request->input('page'));
            $flow = $this->flow->create($co, $page, $uid);

            return ['flow' => ['id' => $flow->id, 'name' => $flow->name, 'url' => '/chatbot/flows/' . $flow->id]];
        }, 201);
    }

    /** After a new key, sources that exist take it (a source never keeps an old key). */
    private function flowSourcesRefresh(string $co, int $uid): void
    {
        $names = array_values(BookingFlow::NAMES);
        $any = Company::as($co, fn () => collect(app(\App\Services\Chatbot\TableSources::class)->all())->contains(fn ($s) => in_array($s['name'], $names, true)));
        if ($any) {
            try {
                $this->flow->ensureSources($co, $uid);
            } catch (BookingError) {
                // the key is saved; "Add booking API sources" says what is missing
            }
        }
    }

    private function flowOf(string $page): ?array
    {
        $f = $this->flow->pageFlow($page);

        return $f ? ['id' => $f->id, 'name' => (string) $f->name, 'url' => '/chatbot/flows/' . $f->id] : null;
    }

    /** @return array{0: int, 1: ?string, 2: string} user id, role, company */
    private function who(): array
    {
        $user = Auth::user();
        $raw = $user?->employeeProfile?->role ?? $user?->role ?? null;

        return [(int) $user->id, $raw !== null ? preg_replace('/\s+/u', ' ', trim((string) $raw)) : null, Company::ofUser($user)];
    }

    private function initialPage(Request $request, array $pages): ?string
    {
        $want = Company::pageKey((string) $request->query('page', ''));
        foreach ($pages as $p) if ($p['key'] === $want) return $p['name'];

        return $pages[0]['name'] ?? null;
    }

    private function json(Closure $work, int $ok = 200): JsonResponse
    {
        [$uid, $role, $co] = $this->who();
        try {
            return response()->json(Company::as($co, fn () => $work($uid, $role, $co)), $ok, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (BookingError $e) {
            return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()] + $e->extra, $e->status(), [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (Throwable $e) {
            Log::warning('bookings: action failed', ['route' => (string) request()->route()?->getName(), 'exception' => $e::class]);

            return response()->json(['error' => 'unavailable', 'message' => 'Something went wrong. Try again.'], 503);
        }
    }
}
