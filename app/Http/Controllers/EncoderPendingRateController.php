<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class EncoderPendingRateController extends Controller
{
    public function index(Request $request)
    {
        // Default: last 7 days INCLUDING today
        // Uses app timezone; if your app timezone is already Asia/Manila, you're good.
        $tz = config('app.timezone', 'Asia/Manila');

        $end   = Carbon::today($tz);
        $start = (clone $end)->subDays(6);

        $startDate = $request->query('start_date', $start->toDateString());
        $endDate   = $request->query('end_date', $end->toDateString());

        // Normalize to dates (safe)
        try {
            $startDateObj = Carbon::parse($startDate, $tz)->startOfDay();
        } catch (\Throwable $e) {
            $startDateObj = $start->startOfDay();
        }

        try {
            $endDateObj = Carbon::parse($endDate, $tz)->startOfDay();
        } catch (\Throwable $e) {
            $endDateObj = $end->startOfDay();
        }

        // Ensure start <= end
        if ($startDateObj->gt($endDateObj)) {
            [$startDateObj, $endDateObj] = [$endDateObj, $startDateObj];
        }

        // Spec 393: one query with the bot's page read (PendingRateRead); spec 419: the team's pages while the company's
        // "Page access follows the org chart" switch is on (null: every page, as before).
        $data = \App\Services\SiteReads\Pages\Reports\PendingRateReport::rows($startDateObj->toDateString(), $endDateObj->toDateString(), \App\Support\OrgChart\TeamScope::picked(\App\Support\OrgChart\TeamScope::byChart())); // spec 419 amendment 2: and the Team filter's teams

        return view('macro_output.pending-rate', [
            'data' => $data,
            'start_date' => $startDateObj->toDateString(),
            'end_date' => $endDateObj->toDateString(),
            'tz' => $tz,
        ]);
    }
}
