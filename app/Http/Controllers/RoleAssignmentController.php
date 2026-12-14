<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\EmployeeProfile;
use App\Support\Company;
use App\Support\CompanyNoOwner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Role; // ← idagdag sa taas ng file

class RoleAssignmentController extends Controller
{
    // Kayang gawing CEO ng page na ito ang kahit sinong account, kaya CEO lang ang puwede rito.
    private function isCeo(): bool
    {
        $role = (string) (Auth::user()?->employeeProfile?->role ?? '');
        return strcasecmp(trim($role), 'CEO') === 0;
    }

    /**
     * Spec 368d (D12, as /owner/users), narrowed by spec 379: null for the platform owner (every user), else the signed-in
     * CEO's company (only its users).
     * One company: nothing is read, every CEO is the owner.
     */
    private function ownCompany(): ?string
    {
        if (Company::single()) return null;
        $user = Auth::user();

        return CompanyNoOwner::isPlatformOwner($user) ? null : Company::ofUser($user);
    }

    public function index()
    {
        if (!$this->isCeo()) {
            abort(403);
        }

        $co = $this->ownCompany();
        $users = User::with('employeeProfile')
            ->when($co !== null, fn ($q) => ($ids = Company::users($co)) === [] ? $q->whereRaw('1 = 0') : $q->whereIn('id', $ids))
            ->get();
        

$roles = Role::pluck('name'); // Dynamic list from roles table
// Spec 379: Admin is offered only while the identity switch is on.
if ($roles->contains(\App\Support\AccountRoles::ADMIN) && !\App\Support\AccountRoles::adminLive()) $roles = $roles->reject(fn ($r) => $r === \App\Support\AccountRoles::ADMIN)->values();


        return view('assign_roles', compact('users', 'roles'));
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
        if (!Role::where('name', $request->role_name)->exists()) {
            return response()->json(['success' => false, 'error' => 'Walang ganyang role.'], 422);
        }

        // Spec 368d: another company's user is not found for a CEO who is not the owner.
        $co = $this->ownCompany();
        if ($co !== null && Company::ofUser((int) $request->user_id) !== $co) abort(404);

        $profile = EmployeeProfile::where('user_id', $request->user_id)->first();

        if (!$profile) {
            return response()->json(['success' => false, 'error' => 'Employee profile not found.']);
        }

        $profile->role = $request->role_name;
        $profile->save();

        return response()->json([
            'success' => true,
            'role' => $profile->role,
            'access_level' => '-', // Optional if no access level in employee_profiles
        ]);
    }
}
