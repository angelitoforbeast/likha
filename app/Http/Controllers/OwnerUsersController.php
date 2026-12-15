<?php

namespace App\Http\Controllers;

use App\Services\SiteIdentity\People;
use App\Support\AccountRoles;
use App\Support\Company;
use App\Support\CompanyNoOwner;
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

        return view('owner.users', [
            'users' => $rows,
            'showCompany' => false,
        ]);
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
