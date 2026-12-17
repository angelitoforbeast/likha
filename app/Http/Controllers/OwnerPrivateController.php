<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Auth;
use App\Models\Cogs;
use App\Models\FeeSetting;
use App\Models\SupplyExcludedPage;
use App\Services\OwnerPrivate\OwnerPrivateRead;
use App\Support\OrgChart\TeamScope;
use App\Support\ProfitDayM;

class OwnerPrivateController extends Controller
{
    /**
     * Spec 395: the reads of these screens (the page, its data, item summary, breakdowns, edit logs, daily) live in
     * OwnerPrivateRead, so the bot's page reads run the same code; this controller keeps the writes.
     */
    private function read(): OwnerPrivateRead
    {
        return app(OwnerPrivateRead::class);
    }

    /*
     * Spec 411 amendment 1: a person in a team sees only their team's pages here (TeamScope::signedIn, the org chart's
     * one list per team); the CEO, the Owner and people not placed in a team see every page as before. The reads run
     * the same OwnerPrivateRead code; the team's pages are kept from what it answers (as the bot's marketing-summary*
     * reads keep them), and a read of one page outside the team is refused (403).
     * Spec 419 amendment 2: the lists also keep to the teams picked in the Team filter (TeamScope::picked; only narrows).
     */

    public function index()
    {
        $team = TeamScope::picked(TeamScope::signedIn()); // spec 419: and the Team filter's teams
        if ($team === null) return $this->read()->index();
        $view = $this->read()->index();
        if (!$view instanceof \Illuminate\View\View) return $view;
        $pages = $view->getData()['pages'] ?? [];

        return $view->with('pages', collect(TeamScope::names($team, is_array($pages) ? $pages : collect($pages)->all()))->values());
    }

    public function data(Request $request)
    {
        $team = TeamScope::picked(TeamScope::signedIn()); // spec 419: and the Team filter's teams
        if ($team === null) return $this->read()->data($request);
        // One page: a person in a team reads only a page of theirs; "all" is the sum of their team's pages.
        $page = (string) $request->input('page_name', 'all');
        if ($page !== 'all' && !TeamScope::has($team, $page)) {
            $this->read()->checkAccess();
            abort(403);
        }

        return $this->read()->data($request, $team);
    }

    public function adDelivery(Request $request, \App\Services\AdDeliveryStatus $status)
    {
        $team = TeamScope::picked(TeamScope::signedIn()); // spec 419: and the Team filter's teams
        if ($team !== null && is_array($request->input('pages'))) {
            $this->read()->checkAccess();
            $mine = TeamScope::names($team, array_filter($request->input('pages'), 'is_string'));
            if ($mine === []) return response()->json(['ok' => true, 'by_page' => (object) []]);
            $request->merge(['pages' => array_values($mine)]);
        }

        return $this->read()->adDelivery($request, $status);
    }

    public function itemSummary(Request $request)
    {
        $team = TeamScope::picked(TeamScope::signedIn()); // spec 419: and the Team filter's teams
        if ($team === null) return $this->read()->itemSummary($request);
        $res = $this->read()->itemSummary($request);
        if (!$res instanceof \Illuminate\Http\JsonResponse || $res->getStatusCode() !== 200) return $res;
        $data = $res->getData(true);
        if (!is_array($data) || !array_key_exists('rows', $data)) return $res;
        $data['rows'] = TeamScope::rows($team, (array) $data['rows'], 'page_key');
        if (array_key_exists('skipped_pages', $data)) {
            $data['skipped_pages'] = TeamScope::names($team, (array) $data['skipped_pages']);
            $data['skipped_count'] = count($data['skipped_pages']);
        }

        return $res->setData($data);
    }

    public function editLogs(Request $request)
    {
        $team = TeamScope::picked(TeamScope::signedIn()); // spec 419: and the Team filter's teams
        if ($team === null) return $this->read()->editLogs($request);
        $this->read()->checkLogsAccess();

        return view('owner.edit_logs', $this->read()->editLogsData($request, array_values(array_unique(array_map(fn ($n) => \App\Support\Company::pageKey((string) $n), $team)))));
    }

    public function breakdownPage(Request $request)
    {
        $team = TeamScope::picked(TeamScope::signedIn()); // spec 419: and the Team filter's teams
        if ($team === null) return $this->read()->breakdownPage($request);
        $read = $this->read();
        $read->checkAccess();
        $pageKey = (string) $request->input('page_key', '');
        if ($pageKey !== '') {
            if (!TeamScope::has($team, $pageKey)) abort(403);

            return $read->breakdownPage($request);
        }

        return view('owner.private-breakdown-matrix', TeamScope::breakdown($team, $read->breakdownMatrixFor($request)));
    }

    public function pageRangeBreakdown(Request $request)
    {
        $team = TeamScope::signedIn();
        if ($team !== null && !TeamScope::has($team, trim((string) $request->input('page_key', '')))) {
            $this->read()->checkAccess();

            return response()->json(['ok' => false, 'message' => 'This page is not in your team.'], 403);
        }

        return $this->read()->pageRangeBreakdown($request);
    }

    public function daily(Request $request)
    {
        return $this->read()->daily($request);
    }

    public function dailyData(Request $request)
    {
        return $this->read()->dailyData($request);
    }

    public static function dailyJntQuery(string $from, string $to): \Illuminate\Database\Query\Builder
    {
        return OwnerPrivateRead::dailyJntQuery($from, $to);
    }

    /** Canonical role string from the logged-in user's employee profile (OwnerPrivateRead's, the one rule). */
    private function getNormalizedRole(): string
    {
        return $this->read()->getNormalizedRole();
    }

    /** True if the current user is the CEO. */
    private function isCEO(): bool
    {
        return $this->read()->isCEO();
    }

    private function checkCEOAccess(): void
    {
        $this->read()->checkCEOAccess();
    }
    /** Stricter check for endpoints that mutate data — CEO + Marketing-OIC. */
    private function checkWriteAccess(): void
    {
        $role = $this->getNormalizedRole();
        if (!\App\Support\AccountRoles::isCeoOrOwner($role) && $role !== 'Marketing - OIC') abort(404);
    }

    /** Action note write gate — CEO + Marketing-OIC + Marketing (mas maluwag). */
    private function checkActionWriteAccess(): void
    {
        $role = $this->getNormalizedRole();
        if (!\App\Support\AccountRoles::isCeoOrOwner($role) && !in_array($role, ['Marketing - OIC', 'Marketing Staff 1', 'Marketing'], true)) abort(403);
    }

    /**
     * Auto-mirror missing (item_name, date) pairs from `cogs` → `cogs_ceo`.
     *
     * Called after Marketing's cogs upsert / cascade. Only inserts rows na wala
     * pa sa cogs_ceo — existing CEO values stay untouched. Driver-aware (MySQL
     * uses INSERT IGNORE, Postgres uses ON CONFLICT DO NOTHING).
     */
    private function mirrorMissingCogsToCogsCeo(string $itemName): void
    {
        try {
            // Spec 368: only the current company's cogs rows, written as its cogs_ceo rows (host_scope; none for the
            // default company, so with one company the statement is today's). The unique key is per company.
            $host = \App\Support\Company::hostValue();
            $cols = ['item_name', 'date', 'unit_cost'];
            $pick = 'item_name, date, unit_cost';
            $bind = [];
            if ($host !== null) {
                $cols[] = 'host_scope';
                $pick .= ', ?';
                $bind[] = $host;
            }
            $src = \App\Support\Company::table('cogs')->where('item_name', $itemName)
                ->selectRaw($pick . ', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP', $bind);
            DB::statement(self::mirrorCogsSql(DB::connection()->getDriverName(), $src->toSql(), [...$cols, 'created_at', 'updated_at']), $src->getBindings());
        } catch (\Throwable $e) {
            \Log::warning('mirrorMissingCogsToCogsCeo failed', [
                'item' => $itemName, 'err' => $e->getMessage(),
            ]);
        }
    }

    /** INSERT of $select's rows into cogs_ceo that skips an (item, day) the company already has there. */
    private static function mirrorCogsSql(string $driver, string $select, array $cols): string
    {
        $into = 'cogs_ceo (' . implode(', ', $cols) . ') ' . $select;

        return match ($driver) {
            'pgsql' => 'INSERT INTO ' . $into . ' ON CONFLICT (item_name, date, host_key) DO NOTHING',
            default => 'INSERT IGNORE INTO ' . $into,
        };
    }

    /** Bumps the global version sentinel — all existing cache keys orphaned. */
    public static function bumpCacheVersion(): void
    {
        // Use time() so concurrent bumps don't collide. Resolution: 1 second.
        Cache::forever(OwnerPrivateRead::CACHE_VERSION_KEY, (string) time());
    }

    public function saveItemSetting(Request $request)
    {
        // Mutates RTS / item_value — CEO + Marketing-OIC. Marketing role can
        // VIEW /owner/private but cannot edit data integrity fields.
        $this->checkWriteAccess();

        // Scope param controls which fields get validated + saved:
        //   'rts'   → only rts_pct + comment (preserves existing promo)
        //   'promo' → only promo (preserves existing rts + comment; requires existing row)
        //   'cogs'  → only item_value + item_value_ceo (touches cogs/cogs_ceo, NOT page_item_settings)
        //   'all'   → backward-compat (used by inline edit + matrix modal) — saves everything
        $scope = strtolower(trim((string) $request->input('scope', 'all')));
        if (!in_array($scope, ['all', 'rts', 'promo', 'cogs'], true)) $scope = 'all';

        // Conditional validation per scope.
        $rules = [
            'page_name'      => 'required|string|max:255',
            'item_name'      => 'required|string|max:255',
            'effective_date' => 'required|date',
            'apply_through'  => 'nullable|date',
            // Price tag — required for RTS+Promo saves (sila yung price-scoped).
            // Frontend sends rounded int from cell's mode_cod.
            'mode_cod_int'   => 'nullable|integer|min:0',
        ];
        if (in_array($scope, ['all', 'rts'], true)) {
            // rts_pct nullable: kapag blanko (remark-only), carry-forward ang dating
            // effective RTS na naka-key sa page + canonicalKey (alias-or-item_name)
            // + price — tuloy-tuloy ang effectivity, walang kailangang bagong value.
            $rules['rts_pct'] = 'nullable|numeric|min:0|max:100';
            $rules['comment'] = 'required|string|min:1|max:500';
            // 'mira_rts' = galing sa Use Mira RTS button; nakatala sa log.
            $rules['source']  = 'nullable|in:mira_rts';
            // Spec 358: the person setting an RTS% says whether it comes from data ('updated') or
            // only stands in until there is data ('placeholder'). Needed whenever a value is typed;
            // 0 deletes the setting (nothing left to tag) and a blank RTS% keeps the carried basis.
            // A Mira RTS value is computed from returns, so it counts as 'updated' when none is sent.
            $rules['rts_basis'] = [
                \Illuminate\Validation\Rule::requiredIf(function () use ($request) {
                    $rts = $request->input('rts_pct');
                    return $request->input('source') !== 'mira_rts' && is_numeric($rts) && (float) $rts > 0;
                }),
                'nullable',
                'in:updated,placeholder',
            ];
        }
        if (in_array($scope, ['all', 'cogs'], true)) {
            $rules['item_value']         = 'required|numeric|min:0';
            $rules['item_value_ceo']     = 'nullable|numeric|min:0';
            $rules['item_value_comment'] = 'nullable|string|max:500';
        }
        if (in_array($scope, ['all', 'promo'], true)) {
            // Promo free-text — required only when scope explicitly touches promo.
            // For scope=rts, server preserves existing promo (no client input needed).
            $rules['promo'] = 'required|string|min:1|max:255';
        }
        $validated = $request->validate($rules, [
            'rts_basis.required' => 'Pick a basis: Updated or Placeholder.',
            'rts_basis.in'       => 'The basis must be Updated or Placeholder.',
        ]);
        // Resolve price tag — for RTS+Promo writes, this is required (otherwise
        // the row becomes orphaned). Cogs-only saves don't need it (item-global).
        $modeCodInt = isset($validated['mode_cod_int']) ? (int) $validated['mode_cod_int'] : null;
        $needsPriceTag = in_array($scope, ['all', 'rts', 'promo'], true);
        if ($needsPriceTag && $modeCodInt === null) {
            return response()->json([
                'ok' => false,
                'message' => 'mode_cod_int (cell price) is required for RTS/Promo saves. Refresh the page and try again.',
            ], 422);
        }

        $pageName  = trim($validated['page_name']);
        $itemName  = trim($validated['item_name']);
        // Alias resolver — used by the alias-aware carry-forward lookup below.
        // STORAGE stays per-variant (raw item_name). Ang "same-alias = same" ay
        // ginagawa sa RESOLUTION side (main / breakdown / matrix / itemSummary)
        // na canonical-key na — kaya hindi nasisira ang raw-keyed lookups o ang
        // no-alias case (canonicalKey == normalize kapag walang mapping).
        $aliasesSave = new \App\Services\ItemAliasResolver();
        $effDate   = $validated['effective_date'];

        // ── Capture old values for audit log (read BEFORE mutation) ──────────
        // Match the same composite key na ginagamit ng upsert below — so na-fe-fetch
        // natin yung right row (per-price for the current price tag).
        $oldRtsQuery = \App\Models\PageItemSetting::table()
            ->where('page_name', $pageName)
            ->where('item_name', $itemName)
            ->where('effective_date', $effDate);
        if ($needsPriceTag) {
            $oldRtsQuery->where('mode_cod_int', $modeCodInt);
        }
        // rts_basis (spec 358) is read only where the column exists, so a database that has not
        // run its migration yet keeps saving as before.
        $hasBasisCol = Schema::hasColumn('page_item_settings', 'rts_basis');
        $oldCols = ['rts_pct', 'promo', 'comment', 'item_value_comment'];
        if ($hasBasisCol) $oldCols[] = 'rts_basis';
        $oldRtsRow = $oldRtsQuery->first($oldCols);
        $oldCogsRow = \App\Support\Company::table('cogs')
            ->where('item_name', $itemName)
            ->where('date', $effDate)
            ->first(['unit_cost']);
        $oldCogsCeoRow = Schema::hasTable('cogs_ceo')
            ? \App\Support\Company::table('cogs_ceo')
                ->where('item_name', $itemName)
                ->where('date', $effDate)
                ->first(['unit_cost'])
            : null;
        $oldRts     = $oldRtsRow     ? (float) $oldRtsRow->rts_pct      : null;
        $oldPromo   = $oldRtsRow     ? (string)($oldRtsRow->promo ?? 'NONE') : null;
        $oldCogs    = $oldCogsRow    ? (float) $oldCogsRow->unit_cost   : null;
        $oldCogsCeo = $oldCogsCeoRow ? (float) $oldCogsCeoRow->unit_cost : null;
        // The basis belongs to the RTS value: a row without an RTS has nothing to tag.
        $oldBasis   = ($oldRtsRow && $oldRtsRow->rts_pct !== null) ? ($oldRtsRow->rts_basis ?? null) : null;

        // ── Carry-forward last-effective RTS + Promo (alias-aware) ───────────
        // When a save touches only ONE field (scope=rts → promo preserved, or
        // scope=promo → rts preserved), the OTHER field must CONTINUE whatever
        // was effective just before $effDate — hindi i-reset. Dati, ang promo ay
        // nagde-default sa literal 'NONE' kapag walang row sa exact na date,
        // kaya tahimik na napuputol ang tumatakbong promo (e.g. "pure selling").
        // Ngayon: hanapin ang HULING effective value (≤ $effDate) sa buong item
        // family (alias-aware), faithfully carried (kasama ang dating 'NONE').
        $carryRts   = $oldRts;
        // The carried RTS keeps its own basis: taken from the same row the RTS comes from.
        $carryBasis = $oldBasis;
        $carryPromo = ($oldPromo !== null && $oldPromo !== '') ? $oldPromo : null;
        if ($needsPriceTag) {
            $canonTarget = $aliasesSave->canonicalKey($itemName);
            $histCols = ['item_name', 'rts_pct', 'promo'];
            if ($hasBasisCol) $histCols[] = 'rts_basis';
            $histRows = \App\Models\PageItemSetting::table()
                ->where('page_name', $pageName)
                ->where('effective_date', '<=', $effDate)
                ->where('mode_cod_int', $modeCodInt)
                ->orderByDesc('effective_date')->orderByDesc('id')
                ->get($histCols);
            $foundRts = $oldRts !== null;
            $foundPromo = $carryPromo !== null;
            foreach ($histRows as $h) {
                if ($foundRts && $foundPromo) break;
                if ($aliasesSave->canonicalKey((string)$h->item_name) !== $canonTarget) continue;
                if (!$foundRts && $h->rts_pct !== null) {
                    $carryRts = (float) $h->rts_pct; $foundRts = true;
                    $carryBasis = $h->rts_basis ?? null;
                }
                if (!$foundPromo && ($h->promo ?? 'NONE') !== '') {
                    $carryPromo = (string) ($h->promo ?? 'NONE'); $foundPromo = true;
                }
            }
        }

        $applyThrough = !empty($validated['apply_through']) && $validated['apply_through'] > $effDate
            ? $validated['apply_through']
            : null;

        // Track new values for audit log — set only when scope writes them.
        $rtsPctNew       = null;
        $rtsBasisNew     = null;
        $promoNew        = null;
        $itemValueNew    = null;
        $itemValueCeoNew = null;

        // -----------------------------------------------------------------
        // New clean model (2026-04-24):
        //   - COGS (item_value) is GLOBAL: stored only in `cogs` (item, date).
        //     This endpoint UPSERTS cogs when item_value > 0. It NEVER deletes
        //     a cogs row (cogs is global — deleting from a per-page form would
        //     silently wipe the cost basis for every other page on that date).
        //     To delete a cogs row, use the /item/cogs management page.
        //   - RTS% is PER-PAGE: stored in `page_item_settings`
        //     (page, item, effective_date). Saving rts_pct > 0 upserts that row;
        //     saving rts_pct = 0 deletes the (page, item, date) override so it
        //     falls back to the previous effective_date.
        //   - The two fields are independent: zeroing one doesn't force zeroing
        //     the other. Form still requires numeric values, but 0 means "clear
        //     my override" for that field's scope (see above).
        // -----------------------------------------------------------------
        try {
            // ─── RTS / Promo → page_item_settings ──────────────────────────────
            //
            // Scope-aware merge: only fields in the active scope are overwritten.
            // Outside-of-scope fields are preserved from the existing row.
            //
            //   scope=rts   → writes rts_pct + comment (preserves existing promo)
            //   scope=promo → writes promo only (preserves rts + comment; requires row)
            //   scope=all   → writes everything (backward-compat)
            if (in_array($scope, ['all', 'rts', 'promo'], true)) {
                // RTS and Promo are INDEPENDENT per (page, item, price) reference.
                // Either can be saved standalone. The other field is preserved
                // from existing row (if any) or left NULL.
                //
                // Resolve final values per scope:
                //   - scope=rts   → use validated rts_pct + comment; preserve promo
                //   - scope=promo → use validated promo; preserve rts_pct + comment
                //   - scope=all   → use all validated values (backward-compat)
                //
                // If no row exists at exact date, $oldRts/$oldPromo are NULL —
                // preserved field stays NULL (and that's OK now that rts_pct
                // column is nullable).
                // Blanko ang RTS (remark-only save) → carry-forward ang last-effective
                // RTS ($carryRts), na naka-key sa page + canonicalKey (alias-or-item_name)
                // + price. Kaya pwede mag-dagdag ng remark nang walang re-entry, at
                // tuloy-tuloy ang RTS effectivity ng buong alias family.
                $rtsBlank = !array_key_exists('rts_pct', $validated)
                    || $validated['rts_pct'] === null
                    || $validated['rts_pct'] === '';
                $rtsToSave = in_array($scope, ['all', 'rts'], true)
                    ? ($rtsBlank ? $carryRts : (float) $validated['rts_pct'])
                    : $carryRts;   // carry-forward last-effective RTS (was: exact-date only)

                // Basis (spec 358): the picked one; else, for a Mira RTS value, 'updated'; else, when
                // the RTS itself is carried (blank RTS%, or a promo-only save), the carried row's basis.
                $basisPicked = in_array($scope, ['all', 'rts'], true)
                    ? ($validated['rts_basis'] ?? (($validated['source'] ?? null) === 'mira_rts' ? 'updated' : null))
                    : null;
                $basisToSave = $rtsToSave === null ? null
                    : ($basisPicked ?? ((!in_array($scope, ['all', 'rts'], true) || $rtsBlank) ? $carryBasis : null));

                $promoToSave = in_array($scope, ['all', 'promo'], true)
                    ? trim((string) ($validated['promo'] ?? ''))
                    : ($carryPromo ?? 'NONE'); // carry-forward last-effective promo; 'NONE' kapag wala (iisang ibig sabihin ng "walang promo")

                $commentToSave = in_array($scope, ['all', 'rts'], true)
                    ? ($validated['comment'] ?? null)
                    : ($oldRtsRow->comment ?? null);

                $ivCommentToSave = in_array($scope, ['all', 'cogs'], true)
                    ? ($validated['item_value_comment'] ?? null)
                    : ($oldRtsRow->item_value_comment ?? null);

                // DELETE branch: only fires when user EXPLICITLY sets rts=0 via
                // scope=rts or scope=all (clearing the RTS override). Promo-only
                // saves never delete — they always upsert with rts preserved.
                // DELETE only kapag SADYANG nag-0 ang user (explicit clear) — HINDI
                // kapag blanko (remark-only). Blank → carry-forward, never delete.
                $userExplicitlyClearedRts = in_array($scope, ['all', 'rts'], true)
                    && !$rtsBlank
                    && $rtsToSave !== null && (float)$rtsToSave === 0.0;

                if ($userExplicitlyClearedRts) {
                    // rts=0 (explicit clear) → DELETE override row for (page, item, price, date).
                    // Different-price rows on same date stay intact (own scope).
                    \App\Models\PageItemSetting::table()
                        ->where('page_name', $pageName)
                        ->where('item_name', $itemName)
                        ->where('mode_cod_int', $modeCodInt)
                        ->where('effective_date', $effDate)
                        ->delete();
                    if ($applyThrough) {
                        \App\Models\PageItemSetting::table()
                            ->where('page_name', $pageName)
                            ->where('item_name', $itemName)
                            ->where('mode_cod_int', $modeCodInt)
                            ->where('effective_date', '>', $effDate)
                            ->where('effective_date', '<=', $applyThrough)
                            ->delete();
                    }
                } else {
                    // Upsert keyed by (page, item, price, date) — different price
                    // creates a separate row, no cross-price overwrite.
                    // rts_pct may be null (promo-only save sa brand-new scope).
                    $values = [
                        'rts_pct'            => $rtsToSave,  // nullable
                        'promo'              => $promoToSave,
                        'comment'            => $commentToSave,
                        'item_value_comment' => $ivCommentToSave,
                        'updated_at'         => now(),
                        'created_at'         => now(),
                    ];
                    if ($hasBasisCol) $values['rts_basis'] = $basisToSave;
                    // Spec 368l (i): a new row is the current company's (the update finds only its rows).
                    $values += \App\Models\PageItemSetting::hostColumns();
                    \App\Models\PageItemSetting::table()->updateOrInsert(
                        [
                            'page_name'      => $pageName,
                            'item_name'      => $itemName,
                            'effective_date' => $effDate,
                            'mode_cod_int'   => $modeCodInt,
                        ],
                        $values
                    );
                    // Cascade — only same-price rows ang ina-update. Different
                    // price periods sa target range stay untouched (own scope).
                    if ($applyThrough) {
                        $cascade = ['updated_at' => now()];
                        if (in_array($scope, ['all', 'rts'], true))      $cascade['rts_pct'] = $rtsToSave;
                        // The copied RTS keeps the basis it was saved with.
                        if (in_array($scope, ['all', 'rts'], true) && $hasBasisCol) $cascade['rts_basis'] = $basisToSave;
                        if (in_array($scope, ['all', 'promo'], true))    $cascade['promo']   = $promoToSave;
                        \App\Models\PageItemSetting::table()
                            ->where('page_name', $pageName)
                            ->where('item_name', $itemName)
                            ->where('mode_cod_int', $modeCodInt)
                            ->where('effective_date', '>', $effDate)
                            ->where('effective_date', '<=', $applyThrough)
                            ->update($cascade);
                    }
                    $rtsPctNew   = $rtsToSave;
                    $rtsBasisNew = $basisToSave;
                    $promoNew    = $promoToSave;
                }
            }

            // ─── COGS / CEO COGS → cogs + cogs_ceo (global, upsert-only) ───────
            if (in_array($scope, ['all', 'cogs'], true)) {
                $itemValue = (float) ($validated['item_value'] ?? 0);
                if ($itemValue > 0) {
                    Cogs::updateOrCreate(
                        ['item_name' => $itemName, 'date' => $effDate],
                        ['unit_cost' => $itemValue]
                    );
                    if ($applyThrough) {
                        \App\Support\Company::table('cogs')
                            ->where('item_name', $itemName)
                            ->where('date', '>', $effDate)
                            ->where('date', '<=', $applyThrough)
                            ->update(['unit_cost' => $itemValue, 'updated_at' => now()]);
                    }
                    // Auto-mirror sa cogs_ceo: fill missing (item, date) pairs only;
                    // never overwrites existing CEO values.
                    $this->mirrorMissingCogsToCogsCeo($itemName);
                    $itemValueNew = $itemValue;
                }
                // item_value = 0 → intentionally no-op on cogs. (Delete via /item/cogs.)

                // CEO-only: write item_value_ceo if present + role check passes.
                if ($this->isCEO() && isset($validated['item_value_ceo'])) {
                    $itemValueCeo = (float) $validated['item_value_ceo'];
                    if ($itemValueCeo > 0) {
                        \App\Models\CogsCeo::updateOrCreate(
                            ['item_name' => $itemName, 'date' => $effDate],
                            ['unit_cost' => $itemValueCeo]
                        );
                        if ($applyThrough) {
                            \App\Support\Company::table('cogs_ceo')
                                ->where('item_name', $itemName)
                                ->where('date', '>', $effDate)
                                ->where('date', '<=', $applyThrough)
                                ->update(['unit_cost' => $itemValueCeo, 'updated_at' => now()]);
                        }
                        $itemValueCeoNew = $itemValueCeo;
                    }
                }
            }
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 500);
        }

        // ── Audit log (best-effort — failure here doesn't block the save) ────
        try {
            $action = ($oldRts === null && $oldCogs === null && $oldCogsCeo === null) ? 'create' : 'update';
            $logRow = [
                'user_email'         => Auth::user()?->email,
                'action'             => $action,
                'page_name'          => $pageName,
                'item_name'          => $itemName,
                'effective_date'     => $effDate,
                'old_rts_pct'        => $oldRts,
                'new_rts_pct'        => $rtsPctNew,
                'old_item_value'     => $oldCogs,
                'new_item_value'     => $itemValueNew,
                'comment'            => $validated['comment'] ?? null,
                'item_value_comment' => $validated['item_value_comment'] ?? null,
                'created_at'         => now(),
                'updated_at'         => now(),
            ];
            if (Schema::hasColumn('page_item_settings_log', 'old_item_value_ceo')) {
                $logRow['old_item_value_ceo'] = $oldCogsCeo;
                $logRow['new_item_value_ceo'] = $itemValueCeoNew;
            }
            if (Schema::hasColumn('page_item_settings_log', 'old_promo')) {
                $logRow['old_promo'] = $oldPromo;
                $logRow['new_promo'] = $promoNew;
            }
            if (Schema::hasColumn('page_item_settings_log', 'scope')) {
                $logRow['scope'] = $scope;
            }
            if (Schema::hasColumn('page_item_settings_log', 'new_rts_basis')) {
                $logRow['old_rts_basis'] = $oldBasis;
                $logRow['new_rts_basis'] = $rtsBasisNew;
            }
            if (($validated['source'] ?? null) === 'mira_rts' && Schema::hasColumn('page_item_settings_log', 'source')) {
                $logRow['source'] = 'mira_rts';
            }
            DB::table('page_item_settings_log')->insert($logRow + \App\Services\ItemSettingsLog::hostColumns()); // spec 368c (#12)
        } catch (\Throwable $e) {
            \Log::error('saveItemSetting audit log failed: ' . $e->getMessage());
        }

        // Invalidate cache — bagong values, all owner_private reads should
        // refresh on next query. Cheap operation: just bumps a sentinel.
        self::bumpCacheVersion();

        return response()->json([
            'ok'            => true,
            'scope'         => $scope,
            'rts_deleted'   => in_array($scope, ['all', 'rts'], true) && $rtsPctNew === null,
            'cogs_upserted' => $itemValueNew !== null,
            'new_rts_pct'   => $rtsPctNew,
            'new_promo'     => $promoNew,
            'new_item_value'=> $itemValueNew,
        ]);
    }

    /**
     * POST /owner/private/item-setting/delete — burahin ang effective-date anchor
     * ng ISANG field (rts | promo | cogs) sa (page, item, date[, price]). Babalik
     * ang value sa naunang effective (inheritance/back-fill). CEO + Marketing-OIC.
     *
     * - cogs  → delete ang cogs (+ cogs_ceo) row sa item+date.
     * - rts   → rts_pct = NULL; promo → 'NONE' (NOT NULL ang column). Burahin ang
     *   buong row kapag wala nang RTS, promo at comment para malinis; kung may
     *   natitira pa, ang promo na 'NONE' ay "walang promo" mula sa date na ito.
     * - Kapag pumalya: JSON {ok:false, message} na nababasa, walang SQL.
     */
    public function deleteItemSetting(Request $request)
    {
        $this->checkWriteAccess();

        $data = $request->validate([
            'page_name'      => 'required|string|max:255',
            'item_name'      => 'required|string|max:255',
            'effective_date' => 'required|date',
            'mode_cod_int'   => 'nullable|integer|min:0',
            'field'          => 'required|in:rts,promo,cogs',
        ]);

        $page  = trim($data['page_name']);
        $item  = trim($data['item_name']);
        $eff   = $data['effective_date'];
        $cod   = isset($data['mode_cod_int']) ? (int) $data['mode_cod_int'] : null;
        $field = $data['field'];

        // Edit log: isang 'delete' row kada nabura na field (old → NULL), kasabay ng delete.
        $log = [
            'user_email'     => Auth::user()?->email,
            'action'         => 'delete',
            'page_name'      => $page,
            'item_name'      => $item,
            'effective_date' => $eff,
            'scope'          => $field,
            'source'         => 'owner_private',
        ];

        if ($field === 'cogs') {
            DB::transaction(function () use ($item, $eff, $log) {
                $oldCogs = \App\Support\Company::table('cogs')->where('item_name', $item)->where('date', $eff)->value('unit_cost');
                $oldCeo  = Schema::hasTable('cogs_ceo')
                    ? \App\Support\Company::table('cogs_ceo')->where('item_name', $item)->where('date', $eff)->value('unit_cost')
                    : null;

                \App\Support\Company::table('cogs')->where('item_name', $item)->where('date', $eff)->delete();
                if (Schema::hasTable('cogs_ceo')) {
                    \App\Support\Company::table('cogs_ceo')->where('item_name', $item)->where('date', $eff)->delete();
                }

                if ($oldCogs !== null || $oldCeo !== null) {
                    \App\Services\ItemSettingsLog::write($log + [
                        'old_item_value'     => $oldCogs,
                        'old_item_value_ceo' => $oldCeo,
                    ]);
                }
            });
        } else {
            $hasPromoCol = Schema::hasColumn('page_item_settings', 'promo');
            if ($field === 'promo' && !$hasPromoCol) {
                return response()->json(['ok' => true, 'field' => $field]); // walang promo column
            }

            $q = \App\Models\PageItemSetting::table()
                ->where('page_name', $page)
                ->where('item_name', $item)
                ->where('effective_date', $eff);
            if ($cod !== null) $q->where('mode_cod_int', $cod);

            // "Walang promo" = 'NONE' (NOT NULL ang column); NULL / '' ng lumang row ay pareho.
            $noPromo = fn ($v) => $v === null || trim((string) $v) === '' || strtoupper(trim((string) $v)) === 'NONE';

            // A removed RTS takes its basis (spec 358) with it, where that column exists.
            $clearRts = Schema::hasColumn('page_item_settings', 'rts_basis')
                ? ['rts_pct' => null, 'rts_basis' => null]
                : ['rts_pct' => null];

            try {
                DB::transaction(function () use ($q, $field, $hasPromoCol, $log, $noPromo, $clearRts) {
                    foreach ($q->get() as $r) {
                        $newRts   = $field === 'rts'   ? null : ($r->rts_pct ?? null);
                        $newPromo = $field === 'promo' ? 'NONE' : ($hasPromoCol ? ($r->promo ?? null) : null);
                        // Burahin lang ang row kapag wala nang natitira (RTS, promo, comment) — walang mawawala.
                        if ($newRts === null && $noPromo($newPromo) && trim((string) ($r->comment ?? '')) === '') {
                            \App\Models\PageItemSetting::table()->where('id', $r->id)->delete();
                        } else {
                            \App\Models\PageItemSetting::table()->where('id', $r->id)->update(
                                $field === 'rts' ? $clearRts : ['promo' => 'NONE']
                            );
                        }

                        if ($field === 'rts' && $r->rts_pct !== null) {
                            \App\Services\ItemSettingsLog::write($log + ['old_rts_pct' => $r->rts_pct, 'old_rts_basis' => $r->rts_basis ?? null]);
                        } elseif ($field === 'promo' && !$noPromo($r->promo ?? null)) {
                            \App\Services\ItemSettingsLog::write($log + ['old_promo' => $r->promo, 'new_promo' => 'NONE']);
                        }
                    }
                });
            } catch (\Throwable $e) {
                // Huwag ipakita ang SQL error sa user; nasa log ang detalye.
                \Log::error('deleteItemSetting failed', ['field' => $field, 'error' => $e->getMessage()]);
                return response()->json([
                    'ok'      => false,
                    'message' => 'Hindi nabura ang ' . strtoupper($field) . '. Subukan ulit; kung ayaw pa rin, i-report sa admin.',
                ], 500);
            }
        }

        self::bumpCacheVersion();
        return response()->json(['ok' => true, 'field' => $field]);
    }

    /**
     * CEO-only manual refresh of daily_page_primary_item for a date range.
     * Accepts optional start_date / end_date — defaults to last 90 days.
     */
    public function refreshPrimaryItems(Request $request)
    {
        $this->checkWriteAccess();

        $tz    = new \DateTimeZone('Asia/Manila');
        $today = (new \DateTime('now', $tz))->format('Y-m-d');

        $from = $request->input('start_date');
        $to   = $request->input('end_date');

        if (!$from && !$to) {
            $to   = $today;
            $from = (new \DateTime($today, $tz))->modify('-89 days')->format('Y-m-d');
        } else {
            if (!$from) $from = $to;
            if (!$to)   $to   = $from;
        }

        if (strtotime($from) === false || strtotime($to) === false) {
            return response()->json(['ok' => false, 'message' => 'Invalid date(s)'], 422);
        }
        if ($from > $to) [$from, $to] = [$to, $from];

        try {
            $svc = app(\App\Services\DailyPrimaryItemService::class);
            $t0  = microtime(true);
            $summary = $svc->recomputeRange($from, $to);
            self::bumpCacheVersion();   // bagong primary rows → huwag ipakita ang lumang naka-cache na numbers
            $summary['elapsed_s'] = round(microtime(true) - $t0, 2);
            $summary['from'] = $from;
            $summary['to']   = $to;

            return response()->json(['ok' => true, 'summary' => $summary]);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /owner/private/action — upsert the per-(page, date) Action note.
     * Body: { page_key, ts_date (Y-m-d), comment }. Writes page_day_actions +
     * an audit row sa page_day_action_logs. Role: CEO + MOIC + Marketing.
     */
    public function saveAction(Request $request)
    {
        $this->checkActionWriteAccess();

        $validated = $request->validate([
            'page_key' => 'required|string|max:255',
            'ts_date'  => 'required|date',
            'comment'  => 'nullable|string|max:2000',
        ]);

        $pageKey = trim((string) $validated['page_key']);
        \App\Support\Company::ensurePageRows($pageKey); // spec 368b: another company's page is 404 (368m: its own notes of a shared channel)
        $tsDate  = substr((string) $validated['ts_date'], 0, 10);
        $comment = trim((string) ($validated['comment'] ?? ''));

        $userId   = (int) (auth()->id() ?? 0) ?: null;
        $userName = (string) (optional(auth()->user())->name ?? '');

        // Old value for the audit log.
        // Spec 368m: the company's own note (a shared channel name has one per company).
        $existing = \App\Support\PageRows::table('page_day_actions')
            ->where('page_key', $pageKey)
            ->where('ts_date', $tsDate)
            ->first(['comment']);
        $oldComment = $existing ? (string) ($existing->comment ?? '') : '';

        if ($comment === '') {
            // Empty → delete the note (clears the cell).
            \App\Support\PageRows::table('page_day_actions')
                ->where('page_key', $pageKey)
                ->where('ts_date', $tsDate)
                ->delete();
        } elseif ($existing) {
            \App\Support\PageRows::table('page_day_actions')
                ->where('page_key', $pageKey)
                ->where('ts_date', $tsDate)
                ->update([
                    'comment'    => $comment,
                    'updated_by' => $userId,
                    'updated_at' => now(),
                ]);
        } else {
            DB::table('page_day_actions')->insert([
                'page_key'   => $pageKey,
                'ts_date'    => $tsDate,
                'comment'    => $comment,
                'created_by' => $userId,
                'updated_by' => $userId,
                'created_at' => now(),
                'updated_at' => now(),
            ] + \App\Support\PageRows::hostColumns('page_day_actions'));
        }

        // Audit trail — only kapag may aktwal na pagbabago.
        if ($oldComment !== $comment) {
            DB::table('page_day_action_logs')->insert([
                'page_key'       => $pageKey,
                'ts_date'        => $tsDate,
                'old_comment'    => $oldComment !== '' ? $oldComment : null,
                'new_comment'    => $comment !== '' ? $comment : null,
                'edited_by'      => $userId,
                'edited_by_name' => $userName !== '' ? $userName : null,
                'edited_at'      => now(),
                'created_at'     => now(),
                'updated_at'     => now(),
            ] + \App\Support\PageRows::hostColumns('page_day_action_logs'));
        }

        // Invalidate owner_private cache so the main view shows the new note.
        self::bumpCacheVersion();

        return response()->json([
            'ok'         => true,
            'page_key'   => $pageKey,
            'ts_date'    => $tsDate,
            'comment'    => $comment !== '' ? $comment : null,
            'updated_by' => $userName !== '' ? $userName : null,
            'updated_at' => now('Asia/Manila')->format('Y-m-d H:i'),
        ]);
    }

    /**
     * GET /owner/private/action/logs?page_key=&ts_date= — edit history for a
     * (page, date) Action note. Same role gate as the writer.
     */
    public function actionLogs(Request $request)
    {
        $this->checkActionWriteAccess();

        $pageKey = trim((string) $request->input('page_key', ''));
        $tsDate  = substr((string) $request->input('ts_date', ''), 0, 10);
        if ($pageKey === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tsDate)) {
            return response()->json(['ok' => false, 'message' => 'Invalid input'], 422);
        }
        \App\Support\Company::ensurePageRows($pageKey); // spec 368b: another company's page is 404 (368m: its own logs of a shared channel)
        // Spec 411 amendment 1: a person in a team reads the logs of their team's pages only.
        if (!TeamScope::has(TeamScope::signedIn(), $pageKey)) return response()->json(['ok' => false, 'message' => 'This page is not in your team.'], 403);

        $logs =\App\Support\PageRows::table('page_day_action_logs') // spec 368m: the company's own history
            ->where('page_key', $pageKey)
            ->where('ts_date', $tsDate)
            ->orderByDesc('id')
            ->limit(50)
            ->get(['old_comment', 'new_comment', 'edited_by_name', 'edited_at'])
            ->map(fn ($l) => [
                'old'  => $l->old_comment,
                'new'  => $l->new_comment,
                'by'   => $l->edited_by_name,
                'at'   => $l->edited_at ? substr((string)$l->edited_at, 0, 16) : null,
            ]);

        return response()->json(['ok' => true, 'logs' => $logs]);
    }

    /**
     * POST /owner/private/claude-action — CEO lang: edit ng Claude Action + Reason ng (page, date).
     * Body: { page_key, ts_date (Y-m-d), action, reason }. Walang laman ang dalawa = burahin ang note.
     * Source = 'ceo:<pangalan>'; kapag walang binago sa text, walang sinusulat (hindi nagbabago ang source).
     */
    public function saveClaudeAction(Request $request, \App\Services\PageDayClaudeActionService $claude)
    {
        return $this->saveCeoOnlyNote($request, $claude, 'claude');
    }

    /** POST /owner/private/ceo-action — pareho ng nasa itaas, pero sa sariling note ng CEO (page_day_ceo_actions). */
    public function saveCeoAction(Request $request, \App\Services\PageDayCeoActionService $ceo)
    {
        return $this->saveCeoOnlyNote($request, $ceo, 'ceo');
    }

    /** Iisang katawan para sa dalawang route; ang $prefix ang bumubuo ng {prefix}_action, _reason, _source, _at sa sagot. */
    private function saveCeoOnlyNote(Request $request, \App\Services\PageDayClaudeActionService $claude, string $prefix)
    {
        $this->checkCEOAccess();

        $v = $request->validate([
            'page_key' => 'required|string|max:255',
            'ts_date'  => 'required|date_format:Y-m-d',
            'action'   => 'nullable|string|max:2000',
            'reason'   => 'nullable|string|max:4000',
        ]);

        $pageKey = trim($v['page_key']);
        $tsDate  = $v['ts_date'];
        $action  = trim((string) ($v['action'] ?? ''));
        $reason  = trim((string) ($v['reason'] ?? ''));
        $source  = mb_substr('ceo:' . (string) optional(auth()->user())->name, 0, 255);

        try {
            $stored = $claude->forPage($pageKey, $tsDate, $tsDate)[$tsDate] ?? null;
            if ($action === '' && $reason === '') {
                $status = $claude->clear($pageKey, $tsDate, $source)['status'];
            } elseif ($stored && $stored['action'] === ($action !== '' ? $action : null) && $stored['reason'] === ($reason !== '' ? $reason : null)) {
                $status = 'unchanged';
            } else {
                $status = $claude->save($pageKey, $tsDate, $action, $reason, $source)['status'];
            }
        } catch (\InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        // Fresh read para ang cell ay kapareho ng makikita pagkatapos mag-reload.
        $now = $claude->forPage($pageKey, $tsDate, $tsDate)[$tsDate] ?? null;

        return response()->json([
            'ok'                => true,
            'status'            => $status,
            'page_key'          => $pageKey,
            'ts_date'           => $tsDate,
            "{$prefix}_action"  => $now['action'] ?? null,
            "{$prefix}_reason"  => $now['reason'] ?? null,
            "{$prefix}_source"  => $now['source'] ?? null,
            "{$prefix}_at"      => $now['at'] ?? null,
        ]);
    }

}
