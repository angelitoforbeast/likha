<?php

namespace App\Http\Controllers;

use App\Services\Bookings\BookingDesk;
use App\Services\Bookings\BookingError;
use App\Services\Bookings\BookingFlow;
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
 * /bookings for viewing and using, the CEO and the Owner for the setup. Spec 436: the setup page opens for the CEO/Owner
 * of any company and follows the page's type (an Orders page reads one plain line); the company's business type is not
 * on it (only the platform admins change it, on /platform/companies).
 */
class BookingsController extends Controller
{
    public function __construct(private BookingDesk $desk, private BookingFlow $flow)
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
        // Spec 419 amendment 2: the page picker keeps to the teams picked in the Team filter (only narrows; the page calls
        // still take any of the person's pages).
        $visible = \App\Services\Bookings\BookingPages::visibleTo($uid, $co);
        $pages = self::pickedPages($this->desk->pages($uid, $co), $visible);

        return view('bookings.index', [
            'pages' => $pages, 'company' => Company::name($co), 'canSetup' => BookingDesk::canSetup($role),
            'page' => $this->initialPage($request, $pages), 'today' => now('Asia/Manila')->toDateString(),
            'teamVisible' => $visible,
        ]);
    }

    public function setup(Request $request)
    {
        [$uid, $role, $co] = $this->who();
        if (!BookingDesk::canSetup($role)) abort(404);
        // Spec 436: the setup follows the page's type (spec 424), never the company's business type: an Appointments page
        // has its sections; an Orders page, or no Appointments page, the plain line. No company Business type box.
        $target = $this->desk->setupTarget($uid, $co, $request->query('page'));
        $appointments = $target['page_type'] === BusinessType::APPOINTMENTS;

        return view('bookings.setup', [
            'pages' => $target['pages'], 'company' => Company::name($co), 'page' => $appointments ? $target['page'] : null,
            'appointments' => $appointments, 'empty' => !$target['seen'], 'ordersLine' => BookingDesk::ORDERS_PAGE,
            'flow' => $appointments ? $this->flowOf($target['page']) : null, 'repliesOn' => BotcakeOutbox::enabled(),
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

    /** Spec 444: block a staff member's time. */
    public function block(Request $request): JsonResponse
    {
        return $this->json(fn ($uid, $role, $co) => $this->desk->block($uid, $role, $co, $request->json()->all()), 201);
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
        // Spec 436: the platform admins only (403 for everyone else); the setup screen has no box for it any more.
        return $this->json(fn ($uid, $role, $co) => ['business_type' => $this->desk->setBusinessType($uid, $co, $request->input('business_type'))]);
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

    private function flowOf(string $page): ?array
    {
        $f = $this->flow->pageFlow($page);

        return $f ? ['id' => $f->id, 'name' => (string) $f->name, 'url' => '/chatbot/flows/' . $f->id] : null;
    }

    /**
     * Spec 419 amendment 2: $pages ({key, name}) kept to the teams the request picks (TeamScope::picked on the person's
     * pages $visible, null for every page); as given when no team is picked.
     *
     * @param  list<array{key: string, name: string}>  $pages
     * @return list<array{key: string, name: string}>
     */
    private static function pickedPages(array $pages, ?array $visible): array
    {
        $picked = \App\Support\OrgChart\TeamScope::picked($visible);
        if ($picked === $visible) return $pages;
        $keys = array_flip(array_map(fn ($n) => Company::pageKey((string) $n), (array) $picked));

        return array_values(array_filter($pages, fn ($p) => isset($keys[$p['key']])));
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
