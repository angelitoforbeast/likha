<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Manual campaign ownership tagging — used by /ads_manager/campaigns/history.
 *
 * Endpoints:
 *   GET  /ads_manager/campaigns/assignments?campaign_ids=X,Y  → bulk fetch
 *   POST /ads_manager/campaigns/assignments                    → create/update + log
 *   GET  /ads_manager/campaigns/assignments/history?campaign_id=X → audit log
 *   GET  /ads_manager/employees                                → dropdown list
 *
 * Access:
 *   - Read endpoints: any /ads_manager accessor
 *   - Write endpoint: CEO + Marketing-OIC only (mirrors saveItemSetting gate)
 */
class CampaignAssignmentController extends Controller
{
    /** Read gate — anyone with /ads_manager access (mirrors existing pattern). */
    private function checkReadAccess(): void
    {
        $raw  = Auth::user()?->employeeProfile?->role ?? '';
        $norm = preg_replace('/\s+/u', ' ', trim((string) $raw));
        if (!self::assignable($norm)) abort(404);
    }

    /**
     * CEO (or Owner) or a marketing role: who reads the assignments and who may be assigned. Spec 419-5: every marketing
     * role (App\Support\Roles), as Marketing - OIC and Marketing before.
     */
    private static function assignable(?string $role): bool
    {
        return \App\Support\AccountRoles::isCeoOrOwner($role) || \App\Support\Roles::isMarketing($role);
    }

    /**
     * The company's employees who may be assigned (assignable), CEO and Owner first, then the Marketing - OIC roles, then
     * the rest, each by name. Spec 419-5: filtered here by the one rule, not by a role pattern in SQL.
     */
    private static function assignableEmployees(): \Illuminate\Support\Collection
    {
        $rank = fn ($e) => \App\Support\AccountRoles::isCeoOrOwner($e->role) ? 1 : (\App\Support\Roles::isMarketingOic($e->role) ? 2 : 3);

        // Spec 368c (#9): the company's employees (one company: no clause).
        return \App\Support\UserCompanies::scope(DB::table('employee_profiles'), 'user_id')
            ->whereNotNull('role')
            ->get(['id', 'name', 'role'])
            ->filter(fn ($e) => self::assignable($e->role))
            ->sort(fn ($a, $b) => [$rank($a), mb_strtolower((string) $a->name)] <=> [$rank($b), mb_strtolower((string) $b->name)])
            ->values();
    }

    /** Write gate — CEO + Marketing-OIC only. */
    private function checkWriteAccess(): void
    {
        $raw  = Auth::user()?->employeeProfile?->role ?? '';
        $norm = preg_replace('/\s+/u', ' ', trim((string) $raw));
        $isCEO  = \App\Support\AccountRoles::isCeoOrOwner($norm);
        // Spec 419-5: the Marketing - OIC checks also let in the Marketing Manager and any "- OIC" role of Marketing.
        $isMOIC = \App\Support\Roles::isMarketingOic($norm);
        if (!($isCEO || $isMOIC)) abort(403, 'Only CEO + Marketing-OIC can manage assignments.');
    }

    /**
     * GET /ads_manager/campaigns/assignments?campaign_ids=X,Y,Z
     *
     * Bulk fetch current assignments for given campaign IDs. Returns map keyed
     * by campaign_id so frontend can stitch into render loop. Walang result for
     * unassigned campaigns (frontend treats missing as "Unassigned").
     */
    public function list(Request $request)
    {
        $this->checkReadAccess();

        $raw = trim((string) $request->query('campaign_ids', ''));
        if ($raw === '') return response()->json(['ok' => true, 'assignments' => new \stdClass()]);

        $ids = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $raw)),
            fn($s) => $s !== ''
        )));
        if (empty($ids)) return response()->json(['ok' => true, 'assignments' => new \stdClass()]);
        if (count($ids) > 500) abort(422, 'Too many campaign_ids (max 500 per request)');

        if (!Schema::hasTable('campaign_assignments')) {
            return response()->json(['ok' => true, 'assignments' => new \stdClass()]);
        }

        // Single query: get assignments + JOIN employee_profiles + JOIN users
        // Spec 368c (#9): the company's assignments (host_scope; one company: no clause).
        $rows = \App\Support\Company::table('campaign_assignments as ca')
            ->leftJoin('employee_profiles as ep', 'ep.id', '=', 'ca.assigned_employee_id')
            ->leftJoin('users as u', 'u.id', '=', 'ca.assigned_by_user_id')
            ->leftJoin('employee_profiles as ebp', 'ebp.user_id', '=', 'u.id')
            ->whereIn('ca.campaign_id', $ids)
            ->select([
                'ca.campaign_id',
                'ca.assigned_employee_id',
                'ca.note',
                'ca.assigned_at',
                'ca.updated_at',
                'ep.name as employee_name',
                'ep.role as employee_role',
                DB::raw('COALESCE(ebp.name, u.name) as assigned_by_name'),
            ])
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $out[$r->campaign_id] = [
                'campaign_id'      => $r->campaign_id,
                'employee_id'      => $r->assigned_employee_id ? (int) $r->assigned_employee_id : null,
                'employee_name'    => $r->employee_name ?: ($r->assigned_employee_id ? '(deleted)' : null),
                'employee_role'    => $r->employee_role,
                'note'             => $r->note,
                'assigned_by_name' => $r->assigned_by_name,
                'updated_at'       => $r->updated_at,
            ];
        }

        return response()->json(['ok' => true, 'assignments' => (object) $out]);
    }

    /**
     * POST /ads_manager/campaigns/assignments
     *
     * Body: { campaign_id, employee_id (or null), note }
     *   - employee_id = null → "unassign" (sets to null, still keeps audit row)
     *
     * Behavior:
     *   1. Read current assignment for the campaign (or null kung wala pa)
     *   2. Upsert with new value
     *   3. Insert log row with old → new
     */
    public function save(Request $request)
    {
        $this->checkWriteAccess();

        $validated = $request->validate([
            'campaign_id'  => 'required|string|max:191',
            'employee_id'  => 'nullable|integer|min:1',
            'note'         => 'nullable|string|max:255',
        ]);

        $campaignId = trim((string) $validated['campaign_id']);
        $newEmployeeId = isset($validated['employee_id']) ? (int) $validated['employee_id'] : null;
        $note = isset($validated['note']) ? trim((string) $validated['note']) : null;
        if ($note === '') $note = null;

        // Verify employee exists (kung not-null) + belongs sa allowed roles
        if ($newEmployeeId !== null) {
            // Spec 368c (#9): an employee of another company is not found (one company: no clause).
            $ep = \App\Support\UserCompanies::scope(DB::table('employee_profiles'), 'user_id')->where('id', $newEmployeeId)->first(['id', 'role']);
            if (!$ep) {
                return response()->json(['ok' => false, 'message' => 'Employee not found'], 422);
            }
            // Soft enforcement of role filter (matches dropdown logic)
            $roleNorm = preg_replace('/\s+/u', ' ', trim((string) $ep->role));
            $isAllowedRole = self::assignable($roleNorm);
            if (!$isAllowedRole) {
                return response()->json(['ok' => false, 'message' => 'Employee role not allowed for campaign assignment'], 422);
            }
        }

        $userId = Auth::id();
        $now = now();

        // Read current state (for audit log)
        // Spec 368c (#9): the company's row. A campaign another company has assigned is not this company's: 404.
        $current = \App\Support\Company::table('campaign_assignments')->where('campaign_id', $campaignId)->first(['assigned_employee_id']);
        if (!$current && !\App\Support\Company::single() && DB::table('campaign_assignments')->where('campaign_id', $campaignId)->exists()) abort(404);
        $oldEmployeeId = $current ? (int) $current->assigned_employee_id : null;

        try {
            DB::table('campaign_assignments')->updateOrInsert(
                ['campaign_id' => $campaignId],
                [
                    'assigned_employee_id' => $newEmployeeId,
                    'assigned_by_user_id'  => $userId,
                    'note'                 => $note,
                    'assigned_at'          => $now,
                    'updated_at'           => $now,
                    'created_at'           => $current ? null : $now,
                ] + ($current ? [] : \App\Support\Company::hostColumns())
            );

            // Audit log — best effort, doesn't block save kung mag-fail
            try {
                DB::table('campaign_assignments_log')->insert([
                    'campaign_id'        => $campaignId,
                    'old_employee_id'    => $oldEmployeeId,
                    'new_employee_id'    => $newEmployeeId,
                    'changed_by_user_id' => $userId,
                    'note'               => $note,
                    'created_at'         => $now,
                ] + \App\Support\Company::hostColumns()); // spec 368c (#9)
            } catch (\Throwable $e) {
                \Log::warning('campaign_assignments_log insert failed: ' . $e->getMessage());
            }
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'message' => 'Save failed: ' . $e->getMessage()], 500);
        }

        // Return updated state — frontend can refresh row without re-fetch
        $refreshed = \App\Support\Company::table('campaign_assignments as ca')
            ->leftJoin('employee_profiles as ep', 'ep.id', '=', 'ca.assigned_employee_id')
            ->where('ca.campaign_id', $campaignId)
            ->select(['ca.campaign_id', 'ca.assigned_employee_id', 'ca.note', 'ca.updated_at',
                      'ep.name as employee_name', 'ep.role as employee_role'])
            ->first();

        return response()->json([
            'ok' => true,
            'assignment' => [
                'campaign_id'   => $campaignId,
                'employee_id'   => $refreshed && $refreshed->assigned_employee_id ? (int) $refreshed->assigned_employee_id : null,
                'employee_name' => $refreshed->employee_name ?? null,
                'employee_role' => $refreshed->employee_role ?? null,
                'note'          => $refreshed->note ?? null,
                'updated_at'    => $refreshed->updated_at ?? null,
            ],
        ]);
    }

    /**
     * GET /ads_manager/campaigns/assignments/history?campaign_id=X
     *
     * Returns audit log for a specific campaign, latest first.
     */
    public function history(Request $request)
    {
        $this->checkReadAccess();

        $campaignId = trim((string) $request->query('campaign_id', ''));
        if ($campaignId === '') abort(422, 'campaign_id required');

        if (!Schema::hasTable('campaign_assignments_log')) {
            return response()->json(['ok' => true, 'history' => []]);
        }

        // Spec 368c (#9): the company's log rows (host_scope; one company: no clause).
        $rows = \App\Support\Company::table('campaign_assignments_log as l')
            ->leftJoin('employee_profiles as oep', 'oep.id', '=', 'l.old_employee_id')
            ->leftJoin('employee_profiles as nep', 'nep.id', '=', 'l.new_employee_id')
            ->leftJoin('users as u', 'u.id', '=', 'l.changed_by_user_id')
            ->leftJoin('employee_profiles as ebp', 'ebp.user_id', '=', 'u.id')
            ->where('l.campaign_id', $campaignId)
            ->orderByDesc('l.id')
            ->limit(100)
            ->select([
                'l.id',
                'l.created_at',
                'l.note',
                'oep.name as old_employee_name',
                'oep.role as old_employee_role',
                'nep.name as new_employee_name',
                'nep.role as new_employee_role',
                DB::raw('COALESCE(ebp.name, u.name) as changed_by_name'),
            ])
            ->get();

        return response()->json(['ok' => true, 'history' => $rows]);
    }

    /**
     * GET /ads_manager/campaigns/assignments/log
     *
     * Full audit log page for ALL campaigns with filters + pagination.
     * Read-only viewer. Replaces yung in-page modal.
     */
    public function logPage(Request $request)
    {
        $this->checkReadAccess();

        $campaignFilter   = trim((string) $request->query('campaign', ''));
        $employeeFilter   = (int)         $request->query('employee_id', 0);
        $changedByFilter  = (int)         $request->query('changed_by', 0);
        $actionFilter     = (string)      $request->query('action', '');  // 'assigned'|'reassigned'|'unassigned'|''
        $fromDate         = trim((string) $request->query('from_date', ''));
        $toDate           = trim((string) $request->query('to_date', ''));

        $allEmployees = collect();
        $allChangers  = collect();
        $rows = collect();
        $total = 0;

        if (Schema::hasTable('campaign_assignments_log')) {
            // Spec 368c (#9): the company's log rows (host_scope; one company: no clause).
            $query = \App\Support\Company::table('campaign_assignments_log as l')
                ->leftJoin('employee_profiles as oep', 'oep.id', '=', 'l.old_employee_id')
                ->leftJoin('employee_profiles as nep', 'nep.id', '=', 'l.new_employee_id')
                ->leftJoin('users as u', 'u.id', '=', 'l.changed_by_user_id')
                ->leftJoin('employee_profiles as ebp', 'ebp.user_id', '=', 'u.id')
                ->leftJoin('campaign_assignments as ca', 'ca.campaign_id', '=', 'l.campaign_id')
                // Need campaign_name from somewhere — try latest entity_name sa ads_manager_reports
                ->leftJoin(DB::raw('(SELECT campaign_id, MAX(campaign_name) AS name FROM ads_manager_reports GROUP BY campaign_id) AS cn'), 'cn.campaign_id', '=', 'l.campaign_id')
                ->select([
                    'l.id',
                    'l.campaign_id',
                    'l.old_employee_id',
                    'l.new_employee_id',
                    'l.note',
                    'l.created_at',
                    'oep.name as old_employee_name',
                    'oep.role as old_employee_role',
                    'nep.name as new_employee_name',
                    'nep.role as new_employee_role',
                    DB::raw('COALESCE(ebp.name, u.name) as changed_by_name'),
                    'u.email as changed_by_email',
                    'cn.name as campaign_name',
                ]);

            if ($campaignFilter !== '') {
                $like = '%' . $campaignFilter . '%';
                $query->where(function ($q) use ($like, $campaignFilter) {
                    $q->where('l.campaign_id', $campaignFilter)
                      ->orWhere('cn.name', 'like', $like);
                });
            }
            if ($employeeFilter > 0) {
                $query->where(function ($q) use ($employeeFilter) {
                    $q->where('l.old_employee_id', $employeeFilter)
                      ->orWhere('l.new_employee_id', $employeeFilter);
                });
            }
            if ($changedByFilter > 0) {
                $query->where('l.changed_by_user_id', $changedByFilter);
            }
            if ($actionFilter === 'assigned') {
                $query->whereNull('l.old_employee_id')->whereNotNull('l.new_employee_id');
            } elseif ($actionFilter === 'reassigned') {
                $query->whereNotNull('l.old_employee_id')->whereNotNull('l.new_employee_id');
            } elseif ($actionFilter === 'unassigned') {
                $query->whereNotNull('l.old_employee_id')->whereNull('l.new_employee_id');
            }
            if ($fromDate !== '') $query->where('l.created_at', '>=', $fromDate . ' 00:00:00');
            if ($toDate   !== '') $query->where('l.created_at', '<=', $toDate   . ' 23:59:59');

            $rows = $query->orderByDesc('l.id')->paginate(50)->appends($request->query());
            $total = $rows->total();

            // Dropdown options
            if (Schema::hasTable('employee_profiles')) {
                // Spec 368c (#9): the company's employees (one company: no clause). Spec 419-5: the assignable ones, by name.
                $allEmployees = self::assignableEmployees()->sortBy(fn ($e) => mb_strtolower((string) $e->name))->values();
            }
            $allChangers = \App\Support\Company::table('campaign_assignments_log as l')
                ->leftJoin('users as u', 'u.id', '=', 'l.changed_by_user_id')
                ->leftJoin('employee_profiles as ep', 'ep.user_id', '=', 'u.id')
                ->whereNotNull('l.changed_by_user_id')
                ->select('l.changed_by_user_id as id', DB::raw('COALESCE(ep.name, u.name) as name'))
                ->distinct()
                ->orderBy('name')
                ->get();
        }

        return view('ads_manager.assignment_history', [
            'rows'             => $rows,
            'total'            => $total,
            'allEmployees'     => $allEmployees,
            'allChangers'      => $allChangers,
            'campaignFilter'   => $campaignFilter,
            'employeeFilter'   => $employeeFilter,
            'changedByFilter'  => $changedByFilter,
            'actionFilter'     => $actionFilter,
            'fromDate'         => $fromDate,
            'toDate'           => $toDate,
        ]);
    }

    /**
     * GET /ads_manager/employees
     *
     * Returns list of employees na pwedeng i-assign — filtered to roles:
     * CEO, Marketing-OIC, Marketing. Returns: [{ id, name, role }, ...]
     */
    public function employees(Request $request)
    {
        $this->checkReadAccess();

        if (!Schema::hasTable('employee_profiles')) {
            return response()->json(['ok' => true, 'employees' => []]);
        }

        // Any spacing, case and dash of a role (App\Support\Roles); CEO and Owner first, then the OICs, then by name.
        $rows = self::assignableEmployees();

        return response()->json(['ok' => true, 'employees' => $rows]);
    }
}
