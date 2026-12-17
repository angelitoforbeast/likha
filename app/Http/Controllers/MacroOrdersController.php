<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

/**
 * Orders-per-item (per date) report — /macro/orders.
 *
 * Counts ALL orders (rows sa macro_output) per BASE item name — tinatanggal ang
 * "N x" quantity prefix at SINUSUMA ang ORDER COUNT (hindi units / hindi ×qty):
 *
 *   "1 x FLASHLIGHT" = 5 orders  +  "2 x FLASHLIGHT" = 2 orders  →  FLASHLIGHT = 7
 *
 * Pivot per date. Default range = last 7 days EXCLUDING today. Rightmost columns
 * = Total + Average (per day).
 */
class MacroOrdersController extends Controller
{
    public function index(Request $request)
    {
        $tz = 'Asia/Manila';

        // Fresh visit (walang params) → default last 7 days EXCLUDING today
        // (today-7 .. today-1 = kahapon pabalik ng 7 araw).
        if (!$request->hasAny(['date_range', 'q', 'by'])) {
            $start = Carbon::now($tz)->subDays(7)->toDateString();
            $end   = Carbon::now($tz)->subDay()->toDateString();
            return redirect()->route('macro.orders', [
                'q'          => '',
                'date_range' => $start . ' to ' . $end,
            ]);
        }

        $q      = trim((string) $request->input('q', ''));
        // Count by:
        //   name       → raw item name (tinanggal ang "N x") — pinagsama ang variants
        //   name_full  → BUONG item name (HINDI tinanggal ang "N x" — magkahiwalay
        //                ang "1 x FAN" at "2 x FAN")
        //   alias      → per item alias (hal. 1Fan / 2Fan magkahiwalay)
        //   alias_base → alias na tinanggal ang number sa unahan (1Fan + 2Fan → Fan)
        $by     = in_array($request->input('by'), ['alias', 'alias_base', 'name_full'], true)
            ? $request->input('by')
            : 'name';

        // ── Date range (default last 7 days excl today kapag invalid/wala) ──────
        $dateRange = trim((string) $request->input('date_range', ''));
        $startStr = $endStr = null;
        if ($dateRange !== '') {
            $parts    = preg_split('/\s+(?:to|-)\s+/i', $dateRange);
            $startStr = $parts[0] ?? null;
            $endStr   = $parts[1] ?? $parts[0] ?? null;
        }
        $validDate = fn ($s) => is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s);
        if (!$validDate($startStr) || !$validDate($endStr)) {
            $startStr = Carbon::now($tz)->subDays(7)->toDateString();
            $endStr   = Carbon::now($tz)->subDay()->toDateString();
        }
        if ($startStr > $endStr) { [$startStr, $endStr] = [$endStr, $startStr]; }

        // Spec 393: one query with the bot's page read (MacroOrdersRead); spec 419: the team's pages while the company's
        // "Page access follows the org chart" switch is on (null: every page, as before).
        return view('macro.orders', \App\Services\SiteReads\Pages\Reports\MacroOrdersReport::build($startStr, $endStr, $q, $by, false, \App\Support\OrgChart\TeamScope::picked(\App\Support\OrgChart\TeamScope::byChart()))); // spec 419 amendment 2: and the Team filter's teams
    }
}
