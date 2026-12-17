<?php

namespace App\Http\Controllers\SiteIdentity;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SiteIdentityGuard;
use App\Services\Bookings\BookingDesk;
use App\Services\Bookings\BookingError;
use App\Services\SiteIdentity\Actor;
use App\Services\SiteIdentity\IdentityError;
use App\Services\SiteIdentity\IdentityResponse;
use App\Support\Company;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Spec 412: the bookings of the identity API, for the bot's booking screens (spec 106 on the bot). Signed and guarded as
 * every identity route (SiteIdentityGuard); the actor is re-read on every call (Actor::of) and works on their own company
 * only, with the rights of the site's screens (BookingDesk). Refusals are the identity API's {error, message}:
 * not_found (not an Appointments company, a page or booking the actor can't see), forbidden (no right), invalid (422),
 * taken / outside_hours / clashes (409, with `clashes` listing the bookings an hours change would leave outside).
 */
class BookingsIdentityController extends Controller
{
    public function __construct(private BookingDesk $desk)
    {
    }

    public function calendar(Request $request): Response
    {
        return $this->run($request, fn (Actor $a) => $this->desk->calendar($a->id, $a->role, $a->company, $request->query()));
    }

    public function day(Request $request): Response
    {
        return $this->run($request, fn (Actor $a) => $this->desk->day($a->id, $a->role, $a->company, $request->query()));
    }

    public function openTimes(Request $request): Response
    {
        return $this->run($request, fn (Actor $a) => $this->desk->openTimes($a->id, $a->role, $a->company, $request->query()));
    }

    public function setup(Request $request): Response
    {
        return $this->run($request, fn (Actor $a) => $this->desk->setupOf($a->id, $a->role, $a->company, $request->query()));
    }

    public function services(Request $request): Response
    {
        return $this->run($request, fn (Actor $a, array $body) => $this->desk->saveServices($a->id, $a->role, $a->company, $body));
    }

    public function staff(Request $request): Response
    {
        return $this->run($request, fn (Actor $a, array $body) => $this->desk->saveStaff($a->id, $a->role, $a->company, $body));
    }

    public function hours(Request $request, string $id): Response
    {
        return $this->run($request, fn (Actor $a, array $body) => $this->desk->saveHours($a->id, $a->role, $a->company, (int) $id, $body));
    }

    public function settings(Request $request): Response
    {
        return $this->run($request, fn (Actor $a, array $body) => $this->desk->saveSettings($a->id, $a->role, $a->company, $body));
    }

    public function create(Request $request): Response
    {
        return $this->run($request, fn (Actor $a, array $body) => $this->desk->create($a->id, $a->role, $a->company, $body));
    }

    public function patch(Request $request, string $id): Response
    {
        return $this->run($request, fn (Actor $a, array $body) => $this->desk->patch($a->id, $a->role, $a->company, (int) $id, $body));
    }

    private function run(Request $request, Closure $work): Response
    {
        try {
            $ctx = (array) $request->attributes->get('site_identity', []);
            $actor = Actor::of((int) ($ctx['actor'] ?? 0));
            $body = self::body((string) ($ctx['body'] ?? ''));

            return IdentityResponse::json(Company::as($actor->company, fn () => $work($actor, $body)));
        } catch (IdentityError $e) {
            return $e->render();
        } catch (BookingError $e) {
            return IdentityResponse::json(['error' => $e->errorCode, 'message' => $e->getMessage()] + $e->extra, $e->status());
        } catch (Throwable $e) {
            SiteIdentityGuard::logException('site identity bookings call failed', $e, (string) $request->route()?->getName());

            return IdentityResponse::error('unavailable');
        }
    }

    private static function body(string $raw): array
    {
        if (trim($raw) === '') return [];
        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw IdentityError::invalid('The body must be a JSON object.');
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) throw IdentityError::invalid('The body must be a JSON object.');

        return $data;
    }
}
