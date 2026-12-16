<?php

namespace App\Http\Controllers\SiteIdentity;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SiteIdentityGuard;
use App\Services\CompanySignup\CompanySignup;
use App\Services\CompanySignup\SignupRefused;
use App\Services\CompanySignup\SignupRequests;
use App\Services\GoogleSignIn\GmailLinks;
use App\Services\SiteIdentity\Actor;
use App\Services\SiteIdentity\BotSignOn;
use App\Services\SiteIdentity\IdentityError;
use App\Services\SiteIdentity\IdentityResponse;
use App\Services\SiteIdentity\People;
use App\Services\SiteIdentity\SignInCheck;
use App\Services\SiteIdentity\SiteMenu;
use App\Support\AccountRoles;
use App\Support\PlatformAdmins;
use App\Support\OrgChart\ChartEditor;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\OrgChartStore;
use App\Support\OrgChart\TeamPages;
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
        return $this->run($request, fn (array $body) => self::gmail($request, ['user' => SignInCheck::password($body)]), signIn: true);
    }

    public function signInGoogle(Request $request): Response
    {
        return $this->run($request, fn (array $body) => self::gmail($request, ['user' => SignInCheck::google($body)]), signIn: true);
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
        return $this->run($request, fn (array $body, Actor $actor) => self::gmail($request, People::page($actor, $request->query('page', '1'))), tagged: true);
    }

    public function showUser(Request $request, string $id): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => self::gmail($request, ['user' => People::show($actor, $id)]));
    }

    public function createUser(Request $request): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => self::gmail($request, ['user' => People::create($actor, $body)]));
    }

    public function updateUser(Request $request, string $id): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => self::gmail($request, ['user' => People::update($actor, $id, $body)]));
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
        return $this->run($request, fn (array $body, Actor $actor) => self::gmail($request, ['user' => People::setActive($actor, $id, false)]));
    }

    public function reactivate(Request $request, string $id): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => self::gmail($request, ['user' => People::setActive($actor, $id, true)]));
    }

    public function linkGoogle(Request $request, string $id): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => self::gmail($request, ['user' => People::linkGoogle($actor, $id, $body)]));
    }

    public function unlinkGoogle(Request $request, string $id): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => self::gmail($request, ['user' => People::unlinkGoogle($actor, $id)]));
    }

    /**
     * GET chart: {chart} exactly as spec 379 (the bot's parser takes exactly v, version and boxes). Spec 389: with
     * `?org=1` the answer also has `org` (levels, role map, each box's level and team, the company's pages and who holds
     * each, and `actor_pages`: the page names the actor sees, null for every page).
     */
    public function chart(Request $request): Response
    {
        $withOrg = $request->query('org') === '1';

        return $this->run($request, function (array $body, Actor $actor) use ($withOrg) {
            if (!$withOrg) return ['chart' => OrgChartStore::current($actor->company)];
            [$chart, $version] = OrgChartStore::read($actor->company);
            if ($chart === null) throw new IdentityError('chart_unreadable');

            return ['chart' => OrgChartStore::view($chart, $version),
                'org' => OrgChartStore::orgView($chart, $actor->company, true, TeamPages::visibleTo($actor->id, $actor->company))];
        }, tagged: true);
    }

    /**
     * PUT chart, Owner and CEO only: `mode: "import"` (spec 379, answer {chart}); spec 389 adds `mode: "levels"` with
     * `levels` and `mode: "roles"` with `roles` (answer {chart, org}).
     */
    public function importChart(Request $request): Response
    {
        return $this->run($request, function (array $body, Actor $actor) {
            if (!AccountRoles::isCeoOrOwner($actor->role)) throw new IdentityError('forbidden');
            $mode = $body['mode'] ?? null;
            if ($mode === 'levels' || $mode === 'roles') {
                $editor = ChartEditor::of($actor->id, $actor->role);
                [$chart, $version] = $mode === 'levels' ? OrgChartStore::levels($actor->company, $body, $editor) : OrgChartStore::roles($actor->company, $body, $editor);

                return self::withOrg($chart, $version, $actor);
            }
            [$chart, $version] = OrgChartStore::import($actor->company, $body);

            return ['chart' => OrgChartStore::view($chart, $version)];
        });
    }

    public function addBox(Request $request): Response
    {
        return $this->chartWrite($request, fn (array $body, Actor $actor, ChartEditor $editor) => OrgChartStore::add($actor->company, $body, $editor));
    }

    public function patchBox(Request $request, string $box): Response
    {
        return $this->chartWrite($request, fn (array $body, Actor $actor, ChartEditor $editor) => OrgChartStore::patch($actor->company, $box, $body, $editor));
    }

    public function removeBox(Request $request, string $box): Response
    {
        return $this->chartWrite($request, fn (array $body, Actor $actor, ChartEditor $editor) => OrgChartStore::remove($actor->company, $box, $body, $editor));
    }

    public function move(Request $request): Response
    {
        return $this->chartWrite($request, fn (array $body, Actor $actor, ChartEditor $editor) => OrgChartStore::move($actor->company, $body, $editor));
    }

    /**
     * A chart change: Owner, CEO and Admin of the company (spec 379), and since spec 389 a Manager in their part of the
     * chart (ChartEditor, checked again inside the store's lock). The answer is {chart} as in 379; a change of a box's
     * level or team also gives {org}.
     */
    private function chartWrite(Request $request, Closure $write): Response
    {
        return $this->run($request, function (array $body, Actor $actor) use ($write) {
            $editor = ChartEditor::of($actor->id, $actor->role);
            if (!$editor->managesBoxes()) {
                [$current] = OrgChartStore::read($actor->company);
                if ($current === null || !$editor->mayEdit($current)) throw new IdentityError('forbidden');
            }
            [$chart, $version] = $write($body, $actor, $editor);
            if (array_key_exists('level', $body) || array_key_exists('team', $body)) return self::withOrg($chart, $version, $actor);

            return ['chart' => OrgChartStore::view($chart, $version)];
        });
    }

    /**
     * Spec 391: with `?gmail=1` (signed like every query) an answer that carries `user` or `users` also has `gmail`: the
     * person's Gmail state `{state: linked|pending|none, address: masked or null}`, or for `users` one per id. Without it
     * the answer is exactly as in 379 (the bot reads `user` as exactly eight fields, so the state is never put inside it).
     */
    private static function gmail(Request $request, array $data): array
    {
        if ($request->query('gmail') !== '1') return $data;
        if (isset($data['user']['id'])) return $data + ['gmail' => GmailLinks::stateOf((int) $data['user']['id'])];
        if (isset($data['users'])) {
            $states = GmailLinks::statesOf(array_map(fn ($u) => (int) $u['id'], $data['users']));
            $out = [];
            foreach ($states as $id => $state) $out[(string) $id] = $state;

            return $data + ['gmail' => (object) $out];
        }

        return $data;
    }

    /** Spec 392 GET menu: the site's sidebar for the actor (SiteMenu). 404 unless bot sign-on is on. */
    public function menu(Request $request): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => SiteMenu::of(self::botSignOn($actor)));
    }

    /** Spec 392 POST sign-on: a one-time ticket for the actor (BotSignOn). 404 unless bot sign-on is on. */
    public function signOn(Request $request): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => BotSignOn::issue(self::botSignOn($actor)));
    }

    /** Spec 392 POST sign-on/match (actor 0): the account of the signing company with that email. */
    public function signOnMatch(Request $request): Response
    {
        $signer = ((array) $request->attributes->get('site_identity', []))['signer'] ?? null;

        return $this->run($request, function (array $body) use ($signer) {
            if (!BotSignOn::enabled()) throw new IdentityError('not_found');

            return BotSignOn::match($body, is_string($signer) ? $signer : null);
        }, signIn: true);
    }

    /**
     * Spec 414 POST signup/company (actor 0): a company request for a Gmail the bot verified with Google. Body:
     * google_subject, gmail, name, and optional business_type, industry, industry_other, profile, logo_base64. 201 {request}.
     */
    public function signupCompany(Request $request): Response
    {
        return $this->run($request, function (array $body) {
            $logo = $body['logo_base64'] ?? null;
            if ($logo !== null && !is_string($logo)) $logo = '!';
            $fields = array_intersect_key($body, array_flip(['name', 'business_type', 'industry', 'industry_other', 'profile']));
            try {
                $req = CompanySignup::submit(['gmail' => $body['gmail'] ?? null, 'subject' => $body['google_subject'] ?? null, 'host' => null], $fields, $logo, 'api');
            } catch (SignupRefused $e) {
                throw new IdentityError($e->errorCode, $e->getMessage(), $e->errors === [] ? [] : ['errors' => $e->errors]);
            }

            return ['request' => CompanySignup::shape($req)];
        }, signIn: true, status: 201);
    }

    /** Spec 414 GET signup/status?gmail= (actor 0): {request} of that Gmail's newest request, null when none. */
    public function signupStatus(Request $request): Response
    {
        return $this->run($request, function () use ($request) {
            $gmail = GmailLinks::normalize($request->query('gmail'));
            if ($gmail === null) throw IdentityError::invalid('Send gmail, the verified Gmail.');
            $req = SignupRequests::latestFor($gmail);

            return ['request' => $req === null ? null : CompanySignup::shape($req)];
        }, signIn: true);
    }

    /** Spec 414 GET platform/companies (a platform admin; 404 for anyone else): {requests, companies, admins}. */
    public function platformCompanies(Request $request): Response
    {
        return $this->run($request, function (array $body, Actor $actor) {
            self::platformAdmin($actor);

            return ['requests' => array_map(fn (array $r) => CompanySignup::shape($r), SignupRequests::all()),
                'companies' => CompanySignup::companies(), 'admins' => PlatformAdmins::people()];
        });
    }

    /** Spec 414 POST platform/companies/{id}/approve: {request, company}. */
    public function platformApprove(Request $request, string $id): Response
    {
        return $this->run($request, function (array $body, Actor $actor) use ($id) {
            self::platformAdmin($actor);
            try {
                $out = CompanySignup::approve((int) $id, $actor->id);
            } catch (SignupRefused $e) {
                throw new IdentityError($e->errorCode, $e->getMessage(), $e->errors === [] ? [] : ['errors' => $e->errors]);
            }
            $company = array_values(array_filter(CompanySignup::companies(), fn (array $c) => $c['slug'] === $out['slug']))[0] ?? null;

            return ['request' => CompanySignup::shape($out['request']), 'company' => $company];
        });
    }

    /** Spec 414 POST platform/companies/{id}/reject {reason}: {request}. */
    public function platformReject(Request $request, string $id): Response
    {
        return $this->run($request, function (array $body, Actor $actor) use ($id) {
            self::platformAdmin($actor);
            try {
                $req = CompanySignup::reject((int) $id, $actor->id, $body['reason'] ?? null);
            } catch (SignupRefused $e) {
                throw new IdentityError($e->errorCode, $e->getMessage(), $e->errors === [] ? [] : ['errors' => $e->errors]);
            }

            return ['request' => CompanySignup::shape($req)];
        });
    }

    private static function platformAdmin(Actor $actor): void
    {
        if (!PlatformAdmins::is($actor->id)) throw new IdentityError('not_found');
    }

    private static function botSignOn(Actor $actor): Actor
    {
        return BotSignOn::enabled() ? $actor : throw new IdentityError('not_found');
    }

    private static function withOrg(OrgChart $chart, int $version, Actor $actor): array
    {
        return ['chart' => OrgChartStore::view($chart, $version), 'org' => OrgChartStore::orgView($chart, $actor->company)];
    }

    /**
     * Decodes the signed body, resolves the actor (none for the sign-in calls, which must be actor 0) and turns refusals
     * into {error, message}.
     */
    private function run(Request $request, Closure $work, bool $signIn = false, bool $tagged = false, int $status = 200): Response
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

            return $tagged ? IdentityResponse::tagged($request, $data) : IdentityResponse::json($data, $status);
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
