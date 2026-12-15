<?php

namespace App\Http\Controllers\SiteIdentity;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SiteIdentityGuard;
use App\Services\SiteIdentity\Actor;
use App\Services\SiteIdentity\IdentityError;
use App\Services\SiteIdentity\IdentityResponse;
use App\Services\SiteIdentity\People;
use App\Services\SiteIdentity\SignInCheck;
use App\Support\AccountRoles;
use App\Support\OrgChart\OrgChartStore;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Spec 379: the identity API the bot uses (contract shared with Forbeast spec 090). SiteIdentityGuard has checked the
 * signature, the nonce and the signer binding; here every call re-reads the actor (Actor::of) and works only on the
 * actor's company. Sign-in calls are made with actor 0, every other call with the acting site user's id.
 *
 * Bodies are read from the exact signed bytes, not from Laravel's parsed (and trimmed) input. Any failure that is not
 * a refusal answers 503 and logs only the exception's class.
 */
class SiteIdentityController extends Controller
{
    public function signIn(Request $request): Response
    {
        return $this->run($request, fn (array $body) => ['user' => SignInCheck::password($body)], signIn: true);
    }

    public function signInGoogle(Request $request): Response
    {
        return $this->run($request, fn (array $body) => ['user' => SignInCheck::google($body)], signIn: true);
    }

    public function roles(Request $request): Response
    {
        return $this->run($request, function (array $body, Actor $actor) {
            $creatable = AccountRoles::creatableBy($actor->role);

            return ['roles' => AccountRoles::CONTRACT_ORDER,
                'creatable_by_actor' => array_values(array_filter(AccountRoles::CONTRACT_ORDER, fn ($r) => in_array($r, $creatable, true)))];
        });
    }

    public function users(Request $request): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => People::page($actor, $request->query('page', '1')), tagged: true);
    }

    public function showUser(Request $request, string $id): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => ['user' => People::show($actor, $id)]);
    }

    public function createUser(Request $request): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => ['user' => People::create($actor, $body)]);
    }

    public function updateUser(Request $request, string $id): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => ['user' => People::update($actor, $id, $body)]);
    }

    public function password(Request $request, string $id): Response
    {
        return $this->run($request, function (array $body, Actor $actor) use ($id) {
            People::password($actor, $id, $body);

            return ['ok' => true];
        });
    }

    public function deactivate(Request $request, string $id): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => ['user' => People::setActive($actor, $id, false)]);
    }

    public function reactivate(Request $request, string $id): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => ['user' => People::setActive($actor, $id, true)]);
    }

    public function linkGoogle(Request $request, string $id): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => ['user' => People::linkGoogle($actor, $id, $body)]);
    }

    public function unlinkGoogle(Request $request, string $id): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => ['user' => People::unlinkGoogle($actor, $id)]);
    }

    public function chart(Request $request): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => ['chart' => OrgChartStore::current($actor->company)], tagged: true);
    }

    public function importChart(Request $request): Response
    {
        return $this->run($request, function (array $body, Actor $actor) {
            if (!AccountRoles::isCeoOrOwner($actor->role)) throw new IdentityError('forbidden');

            return ['chart' => OrgChartStore::import($actor->company, $body)];
        });
    }

    public function addBox(Request $request): Response
    {
        return $this->chartWrite($request, fn (array $body, Actor $actor) => OrgChartStore::add($actor->company, $body));
    }

    public function patchBox(Request $request, string $box): Response
    {
        return $this->chartWrite($request, fn (array $body, Actor $actor) => OrgChartStore::patch($actor->company, $box, $body));
    }

    public function removeBox(Request $request, string $box): Response
    {
        return $this->chartWrite($request, fn (array $body, Actor $actor) => OrgChartStore::remove($actor->company, $box, $body));
    }

    public function move(Request $request): Response
    {
        return $this->chartWrite($request, fn (array $body, Actor $actor) => OrgChartStore::move($actor->company, $body));
    }

    /** A chart change: CEO or Admin of the company only. */
    private function chartWrite(Request $request, Closure $write): Response
    {
        return $this->run($request, function (array $body, Actor $actor) use ($write) {
            if (!AccountRoles::managesChart($actor->role)) throw new IdentityError('forbidden');

            return ['chart' => $write($body, $actor)];
        });
    }

    /**
     * Decodes the signed body, resolves the actor (none for the sign-in calls, which must be actor 0) and turns refusals
     * into {error, message}.
     */
    private function run(Request $request, Closure $work, bool $signIn = false, bool $tagged = false): Response
    {
        try {
            $ctx = (array) $request->attributes->get('site_identity', []);
            $body = self::body((string) ($ctx['body'] ?? ''));
            $actorId = (int) ($ctx['actor'] ?? 0);
            if ($signIn) {
                if ($actorId !== 0) throw new IdentityError('forbidden');
                $data = $work($body);
            } else {
                $data = $work($body, Actor::of($actorId));
            }

            return $tagged ? IdentityResponse::tagged($request, $data) : IdentityResponse::json($data);
        } catch (IdentityError $e) {
            return $e->render();
        } catch (Throwable $e) {
            SiteIdentityGuard::logException('site identity call failed', $e, (string) $request->route()?->getName());

            return IdentityResponse::error('unavailable');
        }
    }

    /** The JSON object of the body ([] for none). */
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
