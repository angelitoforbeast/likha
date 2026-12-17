<?php

namespace App\Http\Controllers;

use App\Models\MacroOutput;
use App\Services\AiCheckerRowRunner;
use App\Support\Company;
use App\Support\OrgChart\TeamScope;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Endpoints sa /encoder/checker_1/ai-checker/* — drives the CHECKER_11_1
 * PHP port (App\Services\MacroChecker) from the encoder/checker_1 view.
 *
 * Batch processing is FRONTEND-DRIVEN — JS loops through IDs sequentially,
 * calling /run-row/{id} per item. Same UX as clicking per-row AI Fix one at
 * a time. No background job, no cache polling.
 *
 * Endpoints:
 *   GET   count          → count of INCOMPLETE rows in current filter
 *   POST  start          → returns IDs to process (frontend loops them)
 *   POST  run-row/{id}   → process ONE row (used per-row + by batch loop)
 */
class MacroCheckerController extends Controller
{
    /**
     * Role gate — AI Checker + AI Fix endpoints are limited sa CEO / Marketing /
     * Marketing - OIC. Iba pa roles get 403.
     *
     * Uses EFFECTIVE role — honors CEO's "View as <role>" override
     * (session('nav_view_as_role')) so when CEO is previewing as Data Encoder,
     * backend ALSO blocks (matches what the previewed role would see).
     * Same pattern as layout.blade.php at MacroOutputController::index.
     *
     * Returns null if allowed, else a 403 JsonResponse to be returned by caller.
     */
    private function checkRole()
    {
        if (\App\Support\AiCheckerAccess::allows()) {
            return null; // allowed (default role O nasa extra allowlist)
        }
        return response()->json([
            'ok'    => false,
            'error' => 'Forbidden — AI Checker is limited to Marketing, Marketing - OIC, CEO, at mga pinayagang user.',
        ], 403);
    }

    /** CEO-only gate (para sa access management — pagbibigay ng permission). */
    private function isCeo(): bool
    {
        $role = preg_replace('/\s+/u', ' ', trim((string) (Auth::user()?->employeeProfile?->role ?? '')));
        return \App\Support\AccountRoles::isCeoOrOwner($role);
    }

    /**
     * Build the "blank rows" base query using the same date/PAGE filters
     * as MacroOutputController::index() so the user is operating on the
     * same set they're looking at.
     */
    private function blankRowsQuery(Request $request)
    {
        $tz   = 'Asia/Manila';
        $date = $request->filled('date') ? $request->date : now($tz)->subDay()->toDateString();
        $formattedDMY = Carbon::parse($date, $tz)->format('d-m-Y');

        $tsType = null;
        try { $tsType = Schema::getColumnType('macro_output', 'ts_date'); } catch (\Throwable $e) {}

        $q = \App\Services\OrderEncode\OrderPages::scope(MacroOutput::query(), 'PAGE') // spec 368b: the user's company's pages
            ->where(function ($qq) use ($date, $formattedDMY, $tsType, $tz) {
                $qq->where(function ($a) use ($date, $tsType, $tz) {
                    $a->whereNotNull('ts_date');
                    if ($tsType === 'date') {
                        $a->where('ts_date', '=', $date);
                    } else {
                        $start = Carbon::parse($date, $tz)->startOfDay()->toDateTimeString();
                        $end   = Carbon::parse($date, $tz)->endOfDay()->toDateTimeString();
                        $a->whereBetween('ts_date', [$start, $end]);
                    }
                })->orWhere(function ($b) use ($formattedDMY) {
                    $b->whereNull('ts_date')
                      ->whereNotNull('TIMESTAMP')
                      ->where('TIMESTAMP', 'LIKE', "%{$formattedDMY}%");
                });
            });

        if ($request->filled('PAGE')) {
            $q->where('PAGE', $request->PAGE);
        }
        TeamScope::narrow($q, 'PAGE', TeamScope::picked(TeamScope::byChart())); // spec 419: the team's pages (switch on) and the Team filter's (the grid's rows)

        // Skip criteria (per user): process row kung
        //   1. may chat (all_user_input non-empty)
        //   2. STATUS is blank (huwag galawin yung PROCEED/CANNOT PROCEED/ODZ)
        //   3. ANY of (FULL NAME/PHONE/ADDRESS/PROVINCE/CITY/BARANGAY) is blank
        // Matches the INCOMPLETE pill filter sa /encoder/checker_1 view.
        $wrap = fn (string $col) => DB::getQueryGrammar()->wrap($col);

        $q->whereNotNull('all_user_input')->where('all_user_input', '<>', '');

        $STATUS = $wrap('STATUS');
        $q->where(function ($s) use ($STATUS) {
            $s->whereNull('STATUS')->orWhereRaw("TRIM({$STATUS}) = ''");
        });
        // Spec 322: ang code na "Address Line" lang ay hindi pinapatakbo ng mga button: tama na ang lugar, at ang kalye ng customer
        // ay hindi kayang hanapin ng AI (ang bot ang nagtatanong). Ang per-row AI Fix ay hindi dumadaan dito.
        \App\Services\NightAstraRun::whereNotOnlyAddressLine($q);

        // scope=blank → LAHAT ng walang STATUS (kasama ang kumpleto na pero hindi pa PROCEED); default = incomplete lang
        if ($request->input('scope') === 'blank') return $q;

        $q->where(function ($a) use ($wrap) {
            $cols = ['PROVINCE', 'CITY', 'BARANGAY', 'PHONE NUMBER', 'FULL NAME'];
            foreach ($cols as $c) {
                $w = $wrap($c);
                $a->orWhereNull($c)->orWhereRaw("TRIM({$w}) = ''");
            }
        });

        return $q;
    }

    /** GET /encoder/checker_1/ai-checker/count?date=YYYY-MM-DD[&PAGE=…] */
    public function count(Request $request)
    {
        if ($r = $this->checkRole()) return $r;

        return response()->json([
            'ok'    => true,
            'count' => $this->blankRowsQuery($request)->count(),
        ]);
    }

    /**
     * POST /encoder/checker_1/ai-checker/start
     * Returns the list of IDs to process. Frontend mismo ang nag-loop sequentially
     * (calls /run-row/{id} per item) — same UX behavior as clicking per-row AI Fix
     * one at a time. No background job, no cache polling.
     *
     * Body: { date, PAGE, ids?: [optional explicit list] }
     */
    public function start(Request $request)
    {
        if ($r = $this->checkRole()) return $r;

        $explicitIds = $request->input('ids');
        if (is_array($explicitIds) && !empty($explicitIds)) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $explicitIds), fn ($v) => $v > 0)));
            // Spec 368b: another company's ids are left out (no query added with one company on the server).
            if (!Company::single() && $ids) $ids = \App\Services\OrderEncode\OrderPages::scope(MacroOutput::whereIn('id', $ids), 'PAGE')->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
            // Spec 419: nor the ids of pages outside the team (switch on; no query while it is off).
            $team = TeamScope::byChart();
            if ($team !== null && $ids) $ids = TeamScope::narrow(MacroOutput::whereIn('id', $ids), 'PAGE', $team)->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
        } else {
            $ids = $this->blankRowsQuery($request)
                ->limit(500) // safety cap per run
                ->orderBy('id')
                ->pluck('id')
                ->toArray();
        }

        if (empty($ids)) {
            return response()->json([
                'ok'    => false,
                'error' => 'No blank rows na pwedeng i-process sa current view filter.',
            ], 422);
        }

        return response()->json([
            'ok'       => true,
            'ids'      => $ids,
            'count'    => count($ids),
            'batch_id' => (string) Str::uuid(),   // ginagamit ng frontend para sa per-batch logs
        ]);
    }

    /**
     * POST /encoder/checker_1/ai-checker/run-row/{id}
     *
     * SYNC per-row trigger — temporary (per user spec). Processes one row
     * immediately and returns the result. Aalisin pag stable na yung batch.
     */
    public function runRow(Request $request, $id)
    {
        if ($r = $this->checkRole()) return $r;
        @set_time_limit(300);   // Astra engine na may tools ay pwedeng umabot ng 1–2 minuto kada row
        // Spec 368b: another company's row is not found (no query added with one company on the server).
        if (!Company::single() && !\App\Services\OrderEncode\OrderPages::scope(MacroOutput::whereKey((int) $id), 'PAGE')->exists()) {
            return response()->json(['ok' => false, 'error' => 'Row not found'], 404);
        }
        // Spec 419: nor a row of a page outside the team (switch on; no query while it is off).
        $team = TeamScope::byChart();
        if ($team !== null && !TeamScope::narrow(MacroOutput::whereKey((int) $id), 'PAGE', $team)->exists()) {
            return response()->json(['ok' => false, 'error' => 'Row not found'], 404);
        }

        // Ang mismong takbo ng row ay nasa AiCheckerRowRunner (iisa para sa browser at sa night run).
        // Logging context — 'batch' (AI Checker) o 'single' (AI Fix per row).
        $out = (new AiCheckerRowRunner())->run(
            (int) $id,
            $request->input('engine') === 'astra' ? 'astra' : 'classic',   // ✨ Astra Fix/Check o 🤖 AI Fix/Checker
            null,   // the company of the row's page (spec 368)
            [
                'source'      => $request->input('source') === 'batch' ? 'batch' : 'single',
                'batch_id'    => $request->input('batch_id') ?: null,
                'batch_total' => (int) $request->input('batch_total', 0),
                'user_id'     => Auth::id(),
                'user_name'   => Auth::user()?->name ?? Auth::user()?->email ?? 'unknown',
            ]
        );

        return response()->json($out['payload'], $out['status']);
    }

    /**
     * GET /encoder/checker_1/ai-checker/answers — CEO-only page: ano ang aktwal na sagot ng AI
     * kada takbo (RESOLVE/candidates, MAP, GUARD, VERIFYK, searches, before→after, gastos).
     * Galing sa ai_checker_logs.detail (JSON). Hiwalay na page, walang popup sa checker_1.
     */
    public function answers(Request $request)
    {
        if (!$this->isCeo()) abort(403);

        $tz   = 'Asia/Manila';
        $date = trim((string) $request->query('date', ''));
        if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = Carbon::now($tz)->format('Y-m-d');
        $filters = [
            'date'      => $date,
            'page'      => trim((string) $request->query('page', '')),
            'mid'       => trim((string) $request->query('mid', '')),
            'outcome'   => in_array($request->query('outcome'), ['fixed', 'partial', 'failed'], true) ? (string) $request->query('outcome') : '',
            'escalated' => (bool) $request->query('escalated'),
            'engine'    => in_array($request->query('engine'), ['astra', 'classic'], true) ? (string) $request->query('engine') : '',
        ];
        $limit = 300;
        $logs  = collect();
        $totals = ['count' => 0, 'fixed' => 0, 'escalated' => 0, 'searches' => 0, 'cost' => 0.0, 'avg_ms' => 0];

        if (Schema::hasTable('ai_checker_logs')) {
            $hasDetail = Schema::hasColumn('ai_checker_logs', 'detail');
            // PH day → timezone ng app (created_at = now() ng app; kung UTC ang app, UTC ang window; kung PH, PH)
            $start = Carbon::parse($date, $tz)->startOfDay()->setTimezone(config('app.timezone', 'UTC'));
            $end   = (clone $start)->addDay();
            // Spec 381 L2: the viewer's company's rows only (the order's page).
            $q = Company::scope(DB::table('ai_checker_logs')->whereBetween('created_at', [$start, $end]), 'page');
            if ($filters['page'] !== '')   $q->where('page', 'like', '%' . $filters['page'] . '%');
            if ($filters['mid'] !== '')    $q->where('macro_output_id', (int) $filters['mid']);
            if ($filters['outcome'] !== '') $q->where('outcome', $filters['outcome']);
            if ($filters['escalated'] && $hasDetail) $q->where('escalated', 1);
            if ($hasDetail && $filters['engine'] === 'astra')   $q->where('model', 'like', '%astra%');
            if ($hasDetail && $filters['engine'] === 'classic') $q->where(function ($w) { $w->whereNull('model')->orWhere('model', 'not like', '%astra%'); });

            $agg = (clone $q)->selectRaw(
                'COUNT(*) AS c, SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) AS f, AVG(duration_ms) AS a'
                . ($hasDetail ? ', SUM(escalated) AS e, SUM(searches) AS s, SUM(cost_usd) AS cost' : ''),
                ['fixed']
            )->first();
            $totals = [
                'count'     => (int) ($agg->c ?? 0),
                'fixed'     => (int) ($agg->f ?? 0),
                'escalated' => (int) ($agg->e ?? 0),
                'searches'  => (int) ($agg->s ?? 0),
                'cost'      => (float) ($agg->cost ?? 0),
                'avg_ms'    => (float) ($agg->a ?? 0),
            ];

            $logs = $q->orderByDesc('id')->limit($limit)->get()->map(function ($l) use ($hasDetail) {
                $l->detail = ($hasDetail && !empty($l->detail)) ? (json_decode($l->detail, true) ?: []) : [];
                return $l;
            });
        }

        return view('encoder.ai_checker_answers', compact('logs', 'filters', 'totals', 'limit'));
    }
    /**
     * GET /encoder/checker_1/ai-checker/row-state/{id} — kasalukuyang laman ng row. Ginagamit ng browser kapag nag-timeout
     * ang run-row (nginx/PHP) pero natapos naman ng server: hinihintay at kinukuha ang resulta sa halip na ❌.
     */
    public function rowState(Request $request, $id)
    {
        if ($r = $this->checkRole()) return $r;
        $row = MacroOutput::find((int) $id);
        // Spec 368b: another company's row is not found.
        if (!$row || \App\Services\OrderEncode\OrderPages::companyOf((int) $row->id, $row->PAGE) !== Company::current()) return response()->json(['ok' => false, 'error' => 'Row not found'], 404); // 368d: its stamped company
        if (!TeamScope::has(TeamScope::byChart(), $row->PAGE)) return response()->json(['ok' => false, 'error' => 'Row not found'], 404); // spec 419: a page outside the team
        $fields = ['FULL NAME', 'PHONE NUMBER', 'ADDRESS', 'PROVINCE', 'CITY', 'BARANGAY'];
        $out = [];
        foreach (array_merge($fields, ['APP SCRIPT CHECKER', 'STATUS']) as $f) $out[$f] = $row->{$f};
        $allFilled = count(array_filter($fields, fn ($f) => trim((string) $row->{$f}) !== '')) === count($fields);
        return response()->json([
            'ok' => true, 'id' => $row->id, 'row' => $out, 'all_filled' => $allFilled,
            'updated_at_ms' => $row->updated_at ? $row->updated_at->getTimestamp() * 1000 : 0,
        ]);
    }

    /** Global by design (spec 381 L2): the 90-day prune of the logs of every company (by age only; nothing is shown). */
    private static function pruneAllCompaniesLogs(): void
    {
        try {
            DB::table('ai_checker_logs')->where('created_at', '<', now()->subDays(90))->delete();
        } catch (\Throwable $e) {}
    }

    /**
     * GET /encoder/checker_1/ai-checker/logs — standalone logs page (walang
     * hyperlink sa checker_1). Per-batch summary (group by batch_id) + recent
     * single AI Fix entries. Auto-prune: panatilihin ang huling 90 araw.
     */
    public function logs(Request $request)
    {
        if ($this->checkRole()) abort(403);

        $batches = collect();
        $singles = collect();

        if (Schema::hasTable('ai_checker_logs')) {
            // Auto-prune (>90 araw).
            self::pruneAllCompaniesLogs();

            // Per-batch summary, the pages of each batch, and the recent single AI Fix entries (spec 394:
            // AiCheckerLogs, the same queries the signed page read runs).
            $batches = \App\Services\Checker1\AiCheckerLogs::latestBatches(); // spec 408: batchesQuery()'s rows through the index
            $batchIds = $batches->pluck('batch_id')->filter()->all();
            $pagesQuery = \App\Services\Checker1\AiCheckerLogs::pagesQuery($batchIds);
            \App\Services\Checker1\AiCheckerLogs::attachPages($batches, $pagesQuery ? $pagesQuery->get() : []);

            $singles = \App\Services\Checker1\AiCheckerLogs::singlesQuery()->get();

            // Spec 419: with the team switch on, the single fixes of the team's pages, and the batches whose pages are all
            // the team's (a batch's counts cover each of its pages); switch off, CEO/Owner: every row, as before. Amendment 2:
            // and the teams picked in the Team filter.
            $team = TeamScope::picked(TeamScope::byChart());
            if ($team !== null) {
                $singles = collect(TeamScope::rows($team, $singles, 'page'));
                $batches = $batches->filter(fn ($b) => ($b->pages ?? []) !== [] && count(TeamScope::names($team, $b->pages)) === count($b->pages))->values();
            }
        }

        return view('encoder.ai_checker_logs', [
            'batches' => $batches,
            'singles' => $singles,
            'isCeo'   => $this->isCeo(),   // para sa "Manage access" link (CEO lang)
            // 🌙 Night run: ang gastos ay nasa data ng CEO lang; settings para sa "Run now" form niya.
            'night'         => \App\Services\NightRunSummary::build($this->isCeo()),
            'nightSettings' => $this->isCeo() ? \App\Support\NightRunSettings::read() : null,
        ]);
    }

    /**
     * GET /encoder/checker_1/ai-checker/access — CEO-only. Set kung sino-sinong
     * EXTRA users (bukod sa default roles) ang pwedeng gumamit ng AI Checker.
     */
    public function accessEdit()
    {
        if (!$this->isCeo()) abort(403);

        $allowedIds = \App\Support\AiCheckerAccess::allowedUserIds();

        // Spec 381 L23: the users of the signed-in CEO's company only. One company: no clause.
        $users = \App\Models\User::with('employeeProfile')->tap(fn ($q) => \App\Support\UserCompanies::scope($q, 'users.id'))
            ->orderBy('name')
            ->get()
            ->map(function ($u) use ($allowedIds) {
                $role = $u->employeeProfile?->role;
                return (object) [
                    'id'           => (int) $u->id,
                    'name'         => $u->name,
                    'email'        => $u->email,
                    'role'         => $role,
                    'role_allowed' => \App\Support\AiCheckerAccess::roleAllowed($role),
                    'in_allowlist' => in_array((int) $u->id, $allowedIds, true),
                ];
            });

        return view('encoder.ai_checker_access', ['users' => $users]);
    }

    /** POST /encoder/checker_1/ai-checker/access — i-save ang extra allowlist (CEO-only). */
    public function accessUpdate(Request $request)
    {
        if (!$this->isCeo()) abort(403);

        // Spec 381 L23 (review): the key holds every company's ids and the page lists only this company's people, so the
        // save replaces only this company's ids; the other companies' allowed ids stay. A new id of another company: 422.
        $stored = \App\Support\AiCheckerAccess::allowedUserIds();
        $picked = \App\Support\UserCompanies::pickedOrRefuse(array_map('intval', array_values(array_filter((array) $request->input('user_ids', [])))), $stored, Auth::user(), 'user_ids');
        \App\Support\AiCheckerAccess::setAllowedUserIds(array_values(array_unique([...$picked, ...\App\Support\UserCompanies::othersOf($stored, Auth::user())])));

        return redirect()
            ->route('macro_checker.access')
            ->with('success', '✅ Na-update ang AI Checker access (extra users).');
    }
}
