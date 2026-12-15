<?php

namespace App\Http\Controllers;

use App\Services\GoogleSignIn\GmailLinks;
use App\Services\GoogleSignIn\GmailRefused;
use App\Services\SiteIdentity\Actor;
use App\Services\SiteIdentity\IdentityError;
use App\Services\SiteIdentity\People;
use App\Support\AccountRoles;
use App\Support\Company;
use App\Support\CompanyNoOwner;
use App\Support\OrgChart\OrgPlaces;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The users list at /owner/users: name, role, email, date created, who made the account, and a password reset.
 *
 * No one sees a password here, the CEO included. The page reads no `password_plain` and no password
 * copy is kept; the reset writes only the one-way hash (an old copy is cleared) and answers without the password.
 *
 * Spec 379 F.2: a CEO and an Admin open it, each for their own company only (as ViewerRows scopes the list). Only a
 * CEO resets a CEO's password; an Admin gets 403 `ceo_protected` for a CEO's account.
 *
 * Spec 368d item 1 (D12), narrowed by spec 379: only the platform owner (CompanyNoOwner::isPlatformOwner) resets another
 * company's user; every other CEO and Admin only their own company's users (404 for any other user). With one company
 * every user is the company's.
 */
class OwnerUsersController extends Controller
{
    private function checkAccess(): void
    {
        if (!AccountRoles::managesUsersList(Auth::user()?->employeeProfile?->role)) abort(404);
    }

    /** The reset's company: null for the platform owner (any user), else the signed-in user's company. One company: null. */
    private function ownCompany(): ?string
    {
        if (Company::single()) return null;
        $user = Auth::user();

        return CompanyNoOwner::isPlatformOwner($user) ? null : Company::ofUser($user);
    }

    /** GET /owner/users — table view */
    public function index(Request $request)
    {
        $this->checkAccess();

        $hasCreator = Schema::hasColumn('users', 'created_by');

        $query = DB::table('users as u')
            ->leftJoin('employee_profiles as ep', 'ep.user_id', '=', 'u.id')
            ->select([
                'u.id',
                'u.email',
                'u.created_at',
                'ep.name as employee_name',
                'ep.role',
                'ep.employment_type',
                'ep.status as employment_status',
            ]);

        // Sino ang gumawa ng account sa /accounts/create (spec 298): pangalan sa employee_profiles, email kung wala.
        if ($hasCreator) {
            $query->leftJoin('users as cu', 'cu.id', '=', 'u.created_by')
                ->addSelect('cu.email as created_by_email')
                ->selectSub(
                    DB::table('employee_profiles')->select('name')->whereColumn('user_id', 'u.created_by')->limit(1),
                    'created_by_name'
                );
        } else {
            $query->addSelect(DB::raw('NULL as created_by_email'), DB::raw('NULL as created_by_name'));
        }

        // Spec 368d item 1, 368l (iii): only the viewer's own company's users. One company: no clause.
        \App\Support\ViewerRows::scope($query, ['u.id'], Auth::user());

        $rows = $query->orderBy('ep.role')->orderBy('ep.name')->orderBy('u.email')->get();

        $viewerRole = Auth::user()?->employeeProfile?->role;
        $viewerCo = Company::single() ? null : Company::ofUser(Auth::user());
        foreach ($rows as $row) {
            $row->can_reset = AccountRoles::mayActOn($viewerRole, $row->role) === null
                && !(AccountRoles::isOwner($row->role) && $viewerCo !== null && Company::ofUser((int) $row->id) !== $viewerCo);
        }

        // Spec 391: each person's Gmail, company (read-only) and place in the org chart, and what the viewer may edit.
        $ownCo = Company::ofUser(Auth::user());
        $gmail = GmailLinks::statesOf($rows->pluck('id')->all());
        $org = OrgPlaces::of($ownCo, $rows->pluck('id')->all());
        $givable = self::givable($viewerRole);
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $row->gmail = $gmail[$id] ?? ['state' => GmailLinks::NONE, 'address' => null];
            $row->company = Company::ofUser($id);
            $row->org = $org['places'][$id] ?? null;
            $row->can_edit = $row->company === $ownCo && AccountRoles::mayActOn($viewerRole, $row->role) === null;
            $row->roles = $row->can_edit ? self::rolesFor($givable, $row->role) : [];
        }

        return view('owner.users', [
            'users' => $rows,
            'showCompany' => false,
            'orgChartOn' => $org['on'],
            'showIntegrations' => AccountRoles::isCeoOrOwner($viewerRole),
        ]);
    }

    /** Spec 391: the roles the viewer may give in an edit (as People::update checks them), read once for the page. */
    private static function givable(?string $viewerRole): array
    {
        $creatable = AccountRoles::creatableBy($viewerRole);

        return array_values(array_filter(AccountRoles::ALL, fn ($role) => in_array($role, $creatable, true) && AccountRoles::mayActOn($viewerRole, $role) === null));
    }

    /** Spec 391: the roles offered when editing a person: the ones the viewer may give, and the person's own. */
    private static function rolesFor(array $givable, ?string $current): array
    {
        $out = $givable;
        $current = AccountRoles::canonical($current) ?? $current;
        if ($current !== null && $current !== '' && !in_array($current, $out, true)) array_unshift($out, $current);

        return $out;
    }

    /**
     * PATCH /owner/users/{id} (spec 391): name, email and role of a person of the viewer's own company, with the identity
     * API's rules and answers (People::update: mayActOn, the roles the viewer may give, one Owner, the last CEO, a free
     * email). Another company's person is 404 for everyone. A `company` (or any other field) sent is ignored: the company
     * is not changed here.
     */
    public function update(Request $request, int $id)
    {
        $this->checkAccess();
        try {
            $body = array_intersect_key((array) $request->json()->all(), array_flip(['name', 'email', 'role']));
            $user = People::update(Actor::of((int) Auth::id()), $id, $body);

            return response()->json(['ok' => true, 'user' => $user]);
        } catch (IdentityError $e) {
            if ($e->errorCode === 'not_found') abort(404);

            return response()->json(['ok' => false, 'error' => $e->errorCode, 'message' => $e->getMessage()], $e->status());
        }
    }

    /**
     * POST /owner/users/{id}/gmail (spec 391): set (`gmail`: an address) or clear (`gmail`: null or empty) a person's
     * Gmail. A set Gmail waits as pending until that person signs in with Google using it. Own company only (404), and
     * only on someone the viewer may act on (mayActOn). Logged in GmailLinks.
     */
    public function gmail(Request $request, int $id)
    {
        $this->checkAccess();
        $row = People::find(Company::ofUser(Auth::user()), $id) ?? abort(404);
        $deny = AccountRoles::mayActOn(Auth::user()?->employeeProfile?->role, $row['profile']?->role);
        if ($deny !== null) {
            return response()->json(['ok' => false, 'error' => $deny, 'message' => AccountRoles::MESSAGES[$deny] ?? AccountRoles::MESSAGES[AccountRoles::FORBIDDEN]], 403);
        }
        try {
            GmailLinks::setByManager($id, $request->json('gmail'), (int) Auth::id());
        } catch (GmailRefused $e) {
            return response()->json(['ok' => false, 'error' => $e->reason, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'gmail' => GmailLinks::stateOf($id)]);
    }

    /** POST /owner/users/{id}/password — set new password */
    public function updatePassword(Request $request, int $id)
    {
        $this->checkAccess();

        $validated = $request->validate([
            'password' => 'required|string|min:4|max:255',
        ]);

        if (!DB::table('users')->where('id', $id)->exists()) abort(404, 'User not found.');
        // Spec 368d item 1: another company's user is not found for anyone but the owner.
        $co = $this->ownCompany();
        if ($co !== null && Company::ofUser($id) !== $co) abort(404, 'User not found.');

        // An Admin may not act on a CEO account: only a CEO (or the Owner) resets a CEO's password. Spec 385: only the Owner
        // resets the Owner's, and only the Owner of the same company (the platform owner never another company's Owner).
        $targetRole = DB::table('employee_profiles')->where('user_id', $id)->orderBy('id')->value('role');
        $deny = AccountRoles::mayActOn(Auth::user()?->employeeProfile?->role, $targetRole);
        if ($deny === null && AccountRoles::isOwner($targetRole) && !Company::single() && Company::ofUser($id) !== Company::ofUser(Auth::user())) {
            $deny = AccountRoles::OWNER_PROTECTED;
        }
        if ($deny !== null) {
            return response()->json(['ok' => false, 'error' => $deny, 'message' => AccountRoles::MESSAGES[$deny] ?? AccountRoles::MESSAGES[AccountRoles::FORBIDDEN]], 403);
        }

        // Hash only (no copy), new remember token; the user's other sessions end (the request's own session stays).
        People::setPassword($id, (string) $validated['password'], $request->session()->getId());

        return response()->json(['ok' => true, 'id' => $id]);
    }
}
