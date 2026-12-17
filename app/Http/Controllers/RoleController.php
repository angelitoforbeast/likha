<?php

namespace App\Http\Controllers;

use App\Support\Company;
use App\Support\OrgChart\ChartLog;
use App\Support\OrgChart\ChartRefused;
use App\Support\OrgChart\RolePageAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use DB;

class RoleController extends Controller
{
    /** Spec 294: only the CEO may see, add or rename roles (same rule as ChecklistController::isCeo()). */
    private function abortUnlessCeo(): void
    {
        // Spec 368e E2.4: the roles are shared by every company on the server: with two or more active companies only the
        // owner may list, add or rename them (404 for anyone else). One active company: as before.
        \App\Support\ViewerRows::ownerOnlyWhenShared(Auth::user());
        $role = strtoupper(trim((string) (Auth::user()?->employeeProfile?->role ?? '')));
        if (!\App\Support\AccountRoles::isCeoOrOwner($role)) abort(403);
    }

    /** Spec 419 amendment 3: the roles table has the department and rank columns (migration 419400). */
    private static function hasLadder(): bool
    {
        $columns = Schema::getColumnListing('roles');

        return in_array('department', $columns, true) && in_array('rank', $columns, true);
    }

    /** The ladder fields of a store or update, validated (none when the columns are not there yet). */
    private static function ladderFields(Request $request): array
    {
        if (!self::hasLadder()) return [];
        $request->validate([
            'department' => 'nullable|string|max:40',
            'rank' => 'nullable|integer|min:1|max:65535',
        ]);
        $department = trim((string) $request->input('department', ''));

        return ['department' => $department === '' ? null : $department, 'rank' => $request->filled('rank') ? (int) $request->input('rank') : null];
    }

    public function index()
    {
        $this->abortUnlessCeo();
        // Spec 379: the Admin role is listed only while the identity switch is on (off, the page is as before).
        $roles = DB::table('roles')->get();
        if ($roles->contains(fn ($r) => $r->name === 'Admin') && !\App\Support\AccountRoles::adminLive()) {
            $roles = $roles->reject(fn ($r) => $r->name === 'Admin')->values();
        }
        // Spec 419 amendment 3: each role's "Sees all pages" for the viewer's own company (the roles are shared).
        $seesAll = [];
        foreach (RolePageAccess::view(Company::ofUser(Auth::user())) as $row) $seesAll[RolePageAccess::key($row['role'])] = $row;
        $hasLadder = self::hasLadder();

        return view('roles.index', compact('roles', 'seesAll', 'hasLadder'));
    }

    public function store(Request $request)
    {
        $this->abortUnlessCeo();

        $request->validate([
            'name' => 'required|string|max:255',
            'access_level' => 'nullable|integer',
        ]);
        $ladder = self::ladderFields($request);

        DB::table('roles')->insert([
            'name' => $request->name,
            'guard_name' => 'web',
            'access_level' => $request->access_level,
            'created_at' => now(),
            'updated_at' => now(),
        ] + $ladder);

        return redirect()->back()->with('success', 'Role added.');
    }

    public function update(Request $request, $id)
    {
        $this->abortUnlessCeo();

        $request->validate([
            'name' => 'required|string|max:255',
            'access_level' => 'nullable|integer',
        ]);
        $ladder = self::ladderFields($request);

        DB::table('roles')->where('id', $id)->update([
            'name' => $request->name,
            'access_level' => $request->access_level,
            'updated_at' => now(),
        ] + $ladder);

        // Spec 419 amendment 3: the row's "Sees all pages" box (sent with the row; Owner and CEO are fixed on).
        if ($request->boolean('sees_all_sent') && !RolePageAccess::fixed($request->name)) {
            ChartLog::actAs((int) Auth::id());
            try {
                RolePageAccess::set(Company::ofUser(Auth::user()), [trim((string) $request->name) => $request->boolean('sees_all')]);
            } catch (ChartRefused) {
                // A role the list does not offer (Admin while the identity switch is off): nothing to set.
            }
        }

        return redirect()->back()->with('success', 'Role updated.');
    }
}
