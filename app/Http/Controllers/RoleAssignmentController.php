<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\EmployeeProfile;
use App\Support\AccountRoles;
use App\Support\Company;
use App\Support\CompanyOwners;
use App\Support\OrgChart\ChartEditor;
use App\Support\OrgChart\ChartLog;
use App\Support\OrgChart\RoleAssigner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

/**
 * /assign-roles. The Owner and the CEO: every person of their company, any role (spec 385: only the Owner gives or
 * changes the Owner role). Spec 419 amendment 3: also a branch editor (anyone whose box has boxes under it, or a
 * Manager): only the people in boxes strictly below their own, only roles of their own department ranked below their
 * own (RoleAssigner). Anyone else 403. Changes are collected on the page and saved together (POST /assign-roles/save,
 * all or nothing); every role change writes one history row; the page shows the role history the viewer may see.
 */
class RoleAssignmentController extends Controller
{
    public const MAX_CHANGES = 200;

    private function viewerRole(): ?string
    {
        return Auth::user()?->employeeProfile?->role;
    }

    private function assigner(): RoleAssigner
    {
        $user = Auth::user();

        return RoleAssigner::of((int) $user->id, $this->viewerRole(), Company::ofUser($user));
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

    /** The roles the Owner and the CEO may give here (the roles table; Admin only while live; Owner only to the Owner). */
    private function topRoles(bool $viewerIsOwner)
    {
        $roles = Role::pluck('name');
        // Spec 379: Admin is offered only while the identity switch is on.
        if ($roles->contains(AccountRoles::ADMIN) && !AccountRoles::adminLive()) $roles = $roles->reject(fn ($r) => $r === AccountRoles::ADMIN)->values();
        // Spec 385: Owner is offered only to the Owner (whether or not the roles table has the row); an Owner's row is shown,
        // not changeable, to anyone else.
        $roles = $roles->reject(fn ($r) => AccountRoles::isOwner($r))->values();
        if ($viewerIsOwner) $roles = $roles->prepend(AccountRoles::OWNER)->values();

        return $roles;
    }

    public function index()
    {
        $assigner = $this->assigner();
        if (!$assigner->mayOpen()) abort(403);

        $co = $this->ownCompany();
        $viewerIsOwner = AccountRoles::isOwner($this->viewerRole());
        $query = User::with('employeeProfile')->when($co !== null, fn ($q) => \App\Support\UserCompanies::scope($q, 'users.id', $co));
        if ($assigner->isTop()) {
            $users = $query->get();
            $roles = $this->topRoles($viewerIsOwner);
            $editable = null;
        } else {
            $ids = $assigner->branchPeople();
            $users = $query->whereIn('users.id', $ids === [] ? [0] : $ids)->get()
                ->sortBy(fn ($u) => array_search((int) $u->id, $ids, true))->values();
            $roles = collect($assigner->giveable());
            $editable = $users->filter(fn ($u) => $assigner->mayChangeFrom($u->employeeProfile?->role))->pluck('id')->map(fn ($id) => (int) $id)->all();
        }
        $history = ChartLog::visible($assigner->co, ChartEditor::of((int) Auth::id(), $this->viewerRole()), $assigner->isTop() ? null : $assigner->chart(), ChartLog::KIND_ROLE);
        $isTop = $assigner->isTop();
        $department = $assigner->department();

        return view('assign_roles', compact('users', 'roles', 'viewerIsOwner', 'editable', 'history', 'isTop', 'department'));
    }

    /**
     * The old single change (one select saves at once), kept working with the same checks as the batch Save. Answers
     * {success, role} or {success: false, error}.
     */
    public function update(Request $request)
    {
        $assigner = $this->assigner();
        if (!$assigner->mayOpen()) {
            return response()->json(['success' => false, 'error' => 'Only the CEO or the people above someone in the org chart can change roles.'], 403);
        }

        $request->validate([
            'user_id' => 'required|exists:users,id',
            'role_name' => 'required|string|max:255',
        ]);

        return DB::transaction(function () use ($request, $assigner) {
            $checked = $this->check($assigner, (int) $request->user_id, (string) $request->role_name);
            if (isset($checked['status'])) {
                if ($checked['status'] === 404) abort(404);

                return response()->json(['success' => false, 'error' => $checked['error']], $checked['status']);
            }
            $this->apply($assigner, $checked['profile'], $checked['role']);

            return response()->json([
                'success' => true,
                'role' => $checked['profile']->role,
                'access_level' => '-', // Optional if no access level in employee_profiles
            ]);
        });
    }

    /**
     * POST /assign-roles/save {changes: [{user_id, role_name}]}: the page's one Save. Every change is checked (each against
     * the changes before it) and all are saved, or none: the answer lists every refused row and why.
     * 200 {success: true, saved: [{user_id, role}]}; 422 {success: false, error, refusals: [{user_id, name, error}]};
     * 403 for someone who may not open the page; 422 {success: false, error} for a malformed body.
     */
    public function save(Request $request)
    {
        $assigner = $this->assigner();
        if (!$assigner->mayOpen()) {
            return response()->json(['success' => false, 'error' => 'Only the CEO or the people above someone in the org chart can change roles.'], 403);
        }
        $changes = $request->input('changes');
        $bad = fn (string $why) => response()->json(['success' => false, 'error' => $why], 422);
        if (!is_array($changes) || $changes === [] || !array_is_list($changes)) return $bad('Nothing to save.');
        if (count($changes) > self::MAX_CHANGES) return $bad('Save at most ' . self::MAX_CHANGES . ' changes at a time.');
        $seen = [];
        foreach ($changes as $c) {
            $uid = is_array($c) ? filter_var($c['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            $role = is_array($c) ? ($c['role_name'] ?? null) : null;
            if ($uid === false || !is_string($role) || trim($role) === '' || mb_strlen($role) > 255) return $bad('Each change needs a person and a role.');
            if (isset($seen[$uid])) return $bad('Each person can be changed once per save.');
            $seen[$uid] = true;
        }

        $refusals = [];
        $saved = [];
        DB::beginTransaction();
        try {
            foreach ($changes as $c) {
                $uid = (int) $c['user_id'];
                $checked = $this->check($assigner, $uid, (string) $c['role_name']);
                if (isset($checked['status'])) {
                    $refusals[] = ['user_id' => $uid, 'name' => $this->nameOf($uid), 'error' => $checked['error']];
                    continue;
                }
                $this->apply($assigner, $checked['profile'], $checked['role']);
                $saved[] = ['user_id' => $uid, 'role' => $checked['profile']->role];
            }
            if ($refusals !== []) {
                DB::rollBack();

                return response()->json(['success' => false, 'error' => 'Nothing was saved. Fix the rows below and save again.', 'refusals' => $refusals], 422);
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return response()->json(['success' => true, 'saved' => $saved]);
    }

    /**
     * One change's checks: ['profile' => ..., 'role' => new role] when allowed, else ['status' => int, 'error' => text].
     * The Owner and the CEO: the checks of before (a role of the roles table or Owner; Admin only while live; only the
     * Owner gives or changes the Owner role; one Owner per company). A branch editor: RoleAssigner too.
     */
    private function check(RoleAssigner $assigner, int $userId, string $roleName): array
    {
        $refuse = fn (int $status, string $error) => ['status' => $status, 'error' => $error];
        // Spec 379: Admin is given only while the identity switch is on.
        if ($roleName === AccountRoles::ADMIN && !AccountRoles::adminLive()) return $refuse(422, 'There is no such role.');
        // Spec 385: Owner is a role of the code (AccountRoles), given here without a roles-table row.
        $givesOwner = AccountRoles::isOwner($roleName);
        if (!$givesOwner && !Role::where('name', $roleName)->exists()) return $refuse(422, 'There is no such role.');
        if (!DB::table('users')->where('id', $userId)->exists()) return $refuse(404, 'Not found.');

        // Spec 368d: another company's user is not found for a CEO who is not the owner.
        $co = $this->ownCompany();
        if ($co !== null && Company::ofUser($userId) !== $co) return $refuse(404, 'Not found.');

        $profile = EmployeeProfile::where('user_id', $userId)->lockForUpdate()->first();
        if (!$profile) return $refuse(200, 'Employee profile not found.');

        // Spec 419 amendment 3: a branch editor's limits (their branch, their department, below their rank).
        $why = $assigner->refusal($userId, $profile->role, $roleName);
        if ($why !== null) return $refuse(403, $why);

        // Spec 385: only the Owner gives the Owner role or changes the Owner's, and a company has one active Owner.
        $actorRole = $this->viewerRole();
        if (($givesOwner || AccountRoles::isOwner($profile->role)) && !AccountRoles::isOwner($actorRole)) {
            return $refuse(403, AccountRoles::MESSAGES[AccountRoles::OWNER_PROTECTED]);
        }
        $newRole = $givesOwner ? AccountRoles::OWNER : $roleName;
        $taken = $givesOwner && !AccountRoles::isOwner($profile->role)
            && CompanyOwners::taken(Company::ofUser($userId), $userId);
        if ($taken) return $refuse(422, CompanyOwners::TAKEN_MESSAGE);

        return ['profile' => $profile, 'role' => $newRole];
    }

    /** Writes the role and its history row (none when the role is the same). */
    private function apply(RoleAssigner $assigner, EmployeeProfile $profile, string $role): void
    {
        $before = $profile->role;
        $profile->role = $role;
        $profile->save();
        ChartLog::actAs((int) Auth::id());
        RoleAssigner::log(Company::ofUser((int) $profile->user_id), (int) $profile->user_id, $before, $role, $assigner->chart(), $profile->name);
    }

    private function nameOf(int $userId): string
    {
        $name = DB::table('employee_profiles')->where('user_id', $userId)->orderBy('id')->value('name')
            ?? DB::table('users')->where('id', $userId)->value('name');

        return trim((string) $name) !== '' ? (string) $name : 'Person #' . $userId;
    }
}
