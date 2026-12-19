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
use App\Support\BusinessType;
use App\Services\SiteIdentity\SignupCompanySigner;
use App\Support\Company;
use App\Support\PlatformAdmins;
use App\Support\OrgChart\ChartEditor;
use App\Support\OrgChart\ChartPeople;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\OrgChartStore;
use App\Support\OrgChart\TeamPages;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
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
        return $this->run($request, fn (array $body) => self::gmail($request, self::signedIn(SignInCheck::password($body))), signIn: true);
    }

    public function signInGoogle(Request $request): Response
    {
        return $this->run($request, fn (array $body) => self::gmail($request, self::signedIn(SignInCheck::google($body))), signIn: true);
    }

    public function roles(Request $request): Response
    {
        return $this->run($request, function (array $body, Actor $actor) {
            $creatable = AccountRoles::creatableBy($actor->role);

            return ['roles' => AccountRoles::CONTRACT_ORDER,
                'creatable_by_actor' => array_values(array_filter(AccountRoles::CONTRACT_ORDER, fn ($r) => in_array($r, $creatable, true)))];
        });
    }

    /**
     * Spec 419 amendment 3 GET roles/assignable: what the actor may do on the Assign roles screen, {roles, people (null =
     * everyone of the company), departments: [{role, department, rank}]} (People::assignable). 403 `forbidden` for anyone
     * who may change no one's role.
     */
    public function assignableRoles(Request $request): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => People::assignable($actor), tagged: true);
    }

    /**
     * Spec 419 amendment 3 POST users/roles {changes: [{user_id, role}]}: the Assign roles screen's one Save, all or
     * nothing (People::changeRoles). Answer {users: [user shapes]}; 422 `roles_refused` with `refusals`.
     */
    public function changeRoles(Request $request): Response
    {
        return $this->run($request, fn (array $body, Actor $actor) => self::gmail($request, People::changeRoles($actor, $body)));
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

            $org = OrgChartStore::orgView($chart, $actor->company, true, TeamPages::visibleTo($actor->id, $actor->company));
            // Spec 413b: "Not in a box" as the /org-chart page lists it, for those who may open that page (else empty).
            $editor = ChartEditor::of($actor->id, $actor->role);
            $edits = $editor->managesBoxes() || $editor->mayEdit($chart);
            $org['unplaced'] = $edits ? ChartPeople::unplaced($chart, $actor->company) : [];
            // The bot's person picker: every active person of the company as the page's picker offers them (id, name, role).
            $org['people'] = $edits ? ChartPeople::picker($actor->company) : [];

            return ['chart' => OrgChartStore::view($chart, $version), 'org' => $org];
        }, tagged: true);
    }

    /**
     * Spec 413b PUT chart/page-access: the company's "Page access follows the org chart" switch, as the /org-chart page
     * turns it (spec 411 amendment 3): Owner and CEO only (else 403 `forbidden`), body {on: true|false}, answer
     * {page_access_by_chart}. A company setting, not a chart change: no version.
     */
    public function chartPageAccess(Request $request): Response
    {
        return $this->run($request, function (array $body, Actor $actor) {
            if (!ChartEditor::of($actor->id, $actor->role)->isTop()) throw new IdentityError('forbidden');
            $on = $body['on'] ?? null;
            if (!is_bool($on)) throw IdentityError::invalid('Send on: true or false.');
            TeamPages::setByChart($actor->company, $on);

            return ['page_access_by_chart' => TeamPages::byChart($actor->company)];
        });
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

    /**
     * Spec 411 GET chart/pages: the company's pages for a team picker, {version, pages: [{key, name, facebook_page_id,
     * team_box_id}]} (TeamPages::pickerList: pages with a Facebook page id and the order pages without one). Only for
     * those who may edit the chart (Owner, CEO, Admin, a Manager in their box); anyone else 403 `forbidden`.
     */
    public function chartPages(Request $request): Response
    {
        return $this->run($request, function (array $body, Actor $actor) {
            $editor = ChartEditor::of($actor->id, $actor->role);
            [$chart, $version] = OrgChartStore::read($actor->company);
            if (!$editor->managesBoxes() && ($chart === null || !$editor->mayEdit($chart))) throw new IdentityError('forbidden');
            if ($chart === null) throw new IdentityError('chart_unreadable');

            return ['version' => $version, 'pages' => TeamPages::pickerList($chart, $actor->company)];
        }, tagged: true);
    }

    /**
     * Spec 419 amendment 3 GET chart/history (?kind=chart|role|switch|role_access): the org chart and role history the
     * actor may see, newest first, at most 200 rows: {history: [{id, at, actor, kind, action, label, box_id, user_id,
     * subject, before, after}]}. Owner, CEO and Admin see all; a branch editor the history of their branch; anyone else
     * 403 `forbidden`.
     */
    public function chartHistory(Request $request): Response
    {
        return $this->run($request, function (array $body, Actor $actor) use ($request) {
            $editor = ChartEditor::of($actor->id, $actor->role);
            [$chart] = OrgChartStore::read($actor->company);
            if (!$editor->managesBoxes() && ($chart === null || !$editor->mayEdit($chart))) throw new IdentityError('forbidden');
            $kind = $request->query('kind');
            $kind = is_string($kind) && in_array($kind, [\App\Support\OrgChart\ChartLog::KIND_CHART, \App\Support\OrgChart\ChartLog::KIND_ROLE, \App\Support\OrgChart\ChartLog::KIND_SWITCH, \App\Support\OrgChart\ChartLog::KIND_ACCESS], true) ? $kind : null;

            return ['history' => \App\Support\OrgChart\ChartLog::visible($actor->company, $editor, $chart, $kind)];
        }, tagged: true);
    }

    /** Spec 411 PUT chart/levels: the levels, body {version, levels} as the /org-chart page saves them; Owner and CEO only. */
    public function chartLevels(Request $request): Response
    {
        return $this->orgWrite($request, fn (array $body, Actor $actor, ChartEditor $editor) => OrgChartStore::levels($actor->company, $body, $editor));
    }

    /** Spec 411 PUT chart/roles: the role map, body {version, roles} as the /org-chart page saves it; Owner and CEO only. */
    public function chartRoles(Request $request): Response
    {
        return $this->orgWrite($request, fn (array $body, Actor $actor, ChartEditor $editor) => OrgChartStore::roles($actor->company, $body, $editor));
    }

    /**
     * Spec 411 amendment 2 POST chart/team-pages/claim: a Page the actor connected on the bot joins the actor's team
     * (OrgChartStore::claim). Body {facebook_page_id, name} (+ optional `version`). Answer {added: true, team_box_id}
     * or {added: false, reason: held | no_team | all_pages, team_box_id}.
     */
    public function claimTeamPage(Request $request): Response
    {
        return $this->run($request, function (array $body, Actor $actor) {
            [, , $result] = OrgChartStore::claim($actor->company, $actor->id, $body);

            return $result;
        });
    }

    /** Spec 411: a levels or role-map write (ChartEditor::levels again inside the store's lock); the answer is {chart, org}. */
    private function orgWrite(Request $request, Closure $write): Response
    {
        return $this->run($request, function (array $body, Actor $actor) use ($write) {
            $editor = ChartEditor::of($actor->id, $actor->role);
            if (!$editor->isTop()) throw new IdentityError('forbidden');
            [$chart, $version] = $write($body, $actor, $editor);

            return self::withOrg($chart, $version, $actor);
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
     * Spec 419b PUT chart/layout: {positions: {box id: {x, y} | null}} or {reset: true} ("Tidy up"), with the version
     * (OrgChartStore::layout). Answer {chart, org} (the saved places are org.layout).
     */
    public function chartLayout(Request $request): Response
    {
        return $this->chartWrite($request, fn (array $body, Actor $actor, ChartEditor $editor) => OrgChartStore::layout($actor->company, $body, $editor), true);
    }

    /**
     * A chart change: Owner, CEO and Admin of the company (spec 379), and since spec 389 a Manager in their part of the
     * chart (ChartEditor, checked again inside the store's lock). The answer is {chart} as in 379; a change of a box's
     * level or team also gives {org}. Spec 419b: so does an add with a person, a move under another box (it drops the
     * box's saved place) and a layout write.
     */
    private function chartWrite(Request $request, Closure $write, bool $withOrg = false): Response
    {
        return $this->run($request, function (array $body, Actor $actor) use ($write, $withOrg, $request) {
            $editor = ChartEditor::of($actor->id, $actor->role);
            if (!$editor->managesBoxes()) {
                [$current] = OrgChartStore::read($actor->company);
                if ($current === null || !$editor->mayEdit($current)) throw new IdentityError('forbidden');
            }
            [$chart, $version] = $write($body, $actor, $editor);
            // Spec 435: a Team box made, or a slot changed, answers with the org part too (its kind and slots).
            if ($withOrg || array_key_exists('level', $body) || array_key_exists('team', $body) || array_key_exists('slot', $body) || array_key_exists('kind', $body)
                || ($request->isMethod('POST') && ($body['user_id'] ?? null) !== null)
                || ($request->isMethod('PATCH') && array_key_exists('parent_id', $body))) return self::withOrg($chart, $version, $actor);

            return ['chart' => OrgChartStore::view($chart, $version)];
        });
    }

    /**
     * Spec 391: with `?gmail=1` (signed like every query) an answer that carries `user` or `users` also has `gmail`: the
     * person's Gmail state `{state: linked|pending|none, address: masked or null}`, or for `users` one per id. Without it
     * the answer is exactly as in 379 (the bot reads `user` as exactly eight fields, so the state is never put inside it).
     */
    /**
     * A sign-in answer: {user}, and (spec 425) for a person of a company made by sign-up its name too, so the bot names
     * its own company after it (Likha's and Incepxion's answers are unchanged).
     */
    private static function signedIn(array $user): array
    {
        $co = (string) ($user['company'] ?? '');

        return ['user' => $user] + (SignupCompanySigner::madeBySignup($co) ? ['company_name' => Company::name($co)] : []);
    }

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

    /**
     * Spec 425 POST signup/cancel (actor 0) {gmail, google_subject}: cancels the newest request of a Gmail the bot verified
     * with Google, only while it waits and only for the Google account that sent it. {request}; 404 `not_found` when the
     * Gmail has no request or the subject is not the request's; 409 `not_pending` once decided.
     */
    public function signupCancel(Request $request): Response
    {
        return $this->run($request, function (array $body) {
            $gmail = GmailLinks::normalize($body['gmail'] ?? null);
            $subject = $body['google_subject'] ?? null;
            if ($gmail === null || !is_string($subject) || !preg_match('/\A[\x21-\x7E]{1,255}\z/', $subject)) {
                throw IdentityError::invalid('Send gmail and google_subject, the verified Google account.');
            }
            // As the web cancel (30 a minute), counted per Gmail: every bot call comes from one address.
            if (RateLimiter::tooManyAttempts('company-signup-cancel:' . sha1($gmail), 30)) throw new IdentityError('slow_down');
            RateLimiter::hit('company-signup-cancel:' . sha1($gmail), 60);
            $req = SignupRequests::latestFor($gmail);
            if ($req === null || !hash_equals((string) ($req['subject'] ?? ''), $subject)) throw new IdentityError('not_found');
            try {
                $req = CompanySignup::cancel((int) $req['id']);
            } catch (SignupRefused $e) {
                throw new IdentityError($e->errorCode, $e->getMessage());
            }

            return ['request' => CompanySignup::shape($req)];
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

    /**
     * Spec 436 POST platform/companies/{company}/business-type {business_type}: a platform admin changes a company's
     * business type (404 for anyone else, as every platform route): {company}.
     */
    public function platformBusinessType(Request $request, string $company): Response
    {
        return $this->run($request, function (array $body, Actor $actor) use ($company) {
            self::platformAdmin($actor);
            if (CompanySignup::company($company) === null) throw new IdentityError('not_found');
            if ($e = BusinessType::set($company, $body['business_type'] ?? null)) throw new IdentityError('invalid', $e);
            Log::notice('COMPANY_BUSINESS_TYPE_CHANGED', ['company' => $company, 'type' => BusinessType::of($company), 'by' => $actor->id]);

            return ['company' => CompanySignup::company($company)];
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
                $actor = Actor::of($actorId);
                // Spec 425: the actor's company is the company of the work, so nothing reads another company's rows
                // through Company::current() (no one is signed in on an identity call).
                $data = config('site_identity.as_actor_company', true)
                    ? Company::as($actor->company, fn () => $work($body, $actor)) : $work($body, $actor);
            }

            return $tagged ? IdentityResponse::tagged($request, $data) : IdentityResponse::json($data, $status);
        } catch (IdentityError $e) {
            return $e->render();
        } catch (Throwable $e) {
            SiteIdentityGuard::logException('site identity call failed', $e, (string) $request->route()?->getName());

            return IdentityResponse::error('unavailable');
        } finally {
            // Spec 425: the chart log's actor is a static; never carried to the next call in a long-lived worker.
            \App\Support\OrgChart\ChartLog::actAs(null);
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
