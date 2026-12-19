<?php

namespace App\Http\Controllers\SiteIdentity;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SiteIdentityGuard;
use App\Services\Bookings\BookingDesk;
use App\Services\Bookings\BookingError;
use App\Services\Bookings\BookingRawScreen;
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
 * Spec 448: also the desk's views, Block time and the Raw data screen, each the same data and status as the site's web
 * endpoint (the same BookingDesk / BookingRawScreen call).
 */
class BookingsIdentityController extends Controller
{
    public function __construct(private BookingDesk $desk, private BookingRawScreen $raw)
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

    // Spec 448: the desk's views (site 446), Block time (site 444) and Raw data / Calendar fields / Preview JSON (site 445),
    // through the same BookingDesk and BookingRawScreen calls as the site's own screens.

    public function schedule(Request $request): Response
    {
        return $this->run($request, fn (Actor $a) => $this->desk->schedule($a->id, $a->role, $a->company, $request->query()));
    }

    public function list(Request $request): Response
    {
        return $this->run($request, fn (Actor $a) => $this->desk->list($a->id, $a->role, $a->company, $request->query()));
    }

    public function attention(Request $request): Response
    {
        return $this->run($request, fn (Actor $a) => $this->desk->attention($a->id, $a->role, $a->company, $request->query()));
    }

    public function slots(Request $request): Response
    {
        return $this->run($request, fn (Actor $a) => $this->desk->slots($a->id, $a->role, $a->company, $request->query()));
    }

    /** Block time: 201 with the block's card, as the site's POST /bookings/blocks. */
    public function block(Request $request): Response
    {
        return $this->run($request, fn (Actor $a, array $body) => $this->desk->block($a->id, $a->role, $a->company, $body), 201);
    }

    /** Raw data (tab raw, fields or json): the data of the site's /bookings/raw screen; 422 with the screen when a check fails. */
    public function raw(Request $request): Response
    {
        return $this->run($request, fn (Actor $a) => $this->raw->show($a->id, $a->role, $a->company, $request->query(), $request->query('tab')), screen: true);
    }

    /** Calendar fields: the body (page, action preview | save | reset, the mapping, card) over the query, as the site's form input. */
    public function rawFields(Request $request): Response
    {
        return $this->run($request, fn (Actor $a, array $body) => $this->raw->fields($a->id, $a->role, $a->company, $body + $request->query()), screen: true);
    }

    /** Preview JSON (body: page, json = the pasted text): read only. */
    public function rawPreview(Request $request): Response
    {
        return $this->run($request, fn (Actor $a, array $body) => $this->raw->preview($a->id, $a->role, $a->company, $body + $request->query()), screen: true);
    }

    /** $work's answer as JSON with $ok; $screen: $work answers [data, status] (BookingRawScreen), sent with that status. */
    private function run(Request $request, Closure $work, int $ok = 200, bool $screen = false): Response
    {
        try {
            $ctx = (array) $request->attributes->get('site_identity', []);
            $actor = Actor::of((int) ($ctx['actor'] ?? 0));
            $body = self::body((string) ($ctx['body'] ?? ''));
            $answer = Company::as($actor->company, fn () => $work($actor, $body));
            if ($screen) [$answer, $ok] = $answer;

            return IdentityResponse::json($answer, $ok);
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
