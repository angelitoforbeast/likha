<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\EmployeeProfile;
use App\Support\AccountRoles;
use App\Support\Company;
use App\Support\CompanyOwners;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Role; // ← idagdag sa taas ng file

class RoleAssignmentController extends Controller
{
    // Kayang gawing CEO ng page na ito ang kahit sinong account, kaya CEO lang ang puwede rito.
    private function isCeo(): bool
    {
        $role = (string) (Auth::user()?->employeeProfile?->role ?? '');
        return \App\Support\AccountRoles::isCeoOrOwner($role);
    }

    /**
     * Spec 381 L23: the signed-in CEO's company (only its users), the default company's CEO too: this is not an owner
     * screen. One company: null, nothing is read and every user is listed.
     */
    private function ownCompany(): ?string
    {
        if (Company::single()) return null;

        return Company::ofUser(Auth::user());
    }

    public function index()
    {
        if (!$this->isCeo()) {
            abort(403);
        }

        $co = $this->ownCompany();
        $users = User::with('employeeProfile')
            ->when($co !== null, fn ($q) => \App\Support\UserCompanies::scope($q, 'users.id', $co))
            ->get();
        

$roles = Role::pluck('name'); // Dynamic list from roles table
// Spec 379: Admin is offered only while the identity switch is on.
if ($roles->contains(\App\Support\AccountRoles::ADMIN) && !\App\Support\AccountRoles::adminLive()) $roles = $roles->reject(fn ($r) => $r === \App\Support\AccountRoles::ADMIN)->values();
// Spec 385: Owner is offered only to the Owner (whether or not the roles table has the row); an Owner's row is shown, not
// changeable, to anyone else.
$viewerIsOwner = \App\Support\AccountRoles::isOwner(Auth::user()?->employeeProfile?->role);
$roles = $roles->reject(fn ($r) => \App\Support\AccountRoles::isOwner($r))->values();
if ($viewerIsOwner) $roles = $roles->prepend(\App\Support\AccountRoles::OWNER)->values();


        return view('assign_roles', compact('users', 'roles', 'viewerIsOwner'));
    }

    public function update(Request $request)
    {
        if (!$this->isCeo()) {
            return response()->json(['success' => false, 'error' => 'CEO lang ang puwedeng magpalit ng role.'], 403);
        }

        $request->validate([
            'user_id' => 'required|exists:users,id',
            'role_name' => 'required|string|max:255',
        ]);

        // JSON ang sagot (hindi redirect ng validation) dahil fetch ang tumatawag at JSON ang binabasa nito.
        // Spec 379: Admin is given only while the identity switch is on.
        if ($request->role_name === \App\Support\AccountRoles::ADMIN && !\App\Support\AccountRoles::adminLive()) {
            return response()->json(['success' => false, 'error' => 'Walang ganyang role.'], 422);
        }
        // Spec 385: Owner is a role of the code (AccountRoles), given here without a roles-table row.
        $givesOwner = AccountRoles::isOwner($request->role_name);
        if (!$givesOwner && !Role::where('name', $request->role_name)->exists()) {
            return response()->json(['success' => false, 'error' => 'Walang ganyang role.'], 422);
        }

        // Spec 368d: another company's user is not found for a CEO who is not the owner.
        $co = $this->ownCompany();
        if ($co !== null && Company::ofUser((int) $request->user_id) !== $co) abort(404);

        $profile = EmployeeProfile::where('user_id', $request->user_id)->first();

        if (!$profile) {
            return response()->json(['success' => false, 'error' => 'Employee profile not found.']);
        }

        // Spec 385: only the Owner gives the Owner role or changes the Owner's, and a company has one active Owner. The
        // user is of the Owner's own company (ownCompany above; one company: the only one).
        $actorRole = Auth::user()?->employeeProfile?->role;
        if (($givesOwner || AccountRoles::isOwner($profile->role)) && !AccountRoles::isOwner($actorRole)) {
            return response()->json(['success' => false, 'error' => AccountRoles::MESSAGES[AccountRoles::OWNER_PROTECTED]], 403);
        }
        $newRole = $givesOwner ? AccountRoles::OWNER : $request->role_name;
        $taken = $givesOwner && !AccountRoles::isOwner($profile->role)
            && CompanyOwners::taken(Company::ofUser((int) $request->user_id), (int) $request->user_id);
        if ($taken) {
            return response()->json(['success' => false, 'error' => CompanyOwners::TAKEN_MESSAGE], 422);
        }

        $profile->role = $newRole;
        $profile->save();

        return response()->json([
            'success' => true,
            'role' => $profile->role,
            'access_level' => '-', // Optional if no access level in employee_profiles
        ]);
    }
}
