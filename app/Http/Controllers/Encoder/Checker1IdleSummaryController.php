<?php

namespace App\Http\Controllers\Encoder;

use App\Http\Controllers\Controller;
use App\Services\Checker1\Checker1IdleSummary;
use Illuminate\Http\Request;
use Carbon\Carbon;

/**
 * Idle / activity timeline for encoders.
 *
 * Parses macro_output.status_logs for the date range, groups timestamps per
 * (user, calendar-date PH), and sends them to the view. The view classifies
 * inter-edit gaps into active/idle/long-break/away buckets using client-side
 * thresholds (so the user can adjust sliders without re-fetching).
 *
 * Why status_logs only (not historical_logs): user choice — STATUS changes are
 * the most reliable activity signal per encoder; historical_logs add noise from
 * field edits that may not represent independent "work units".
 *
 * Spec 394: the data is built by Checker1IdleSummary, shared with the signed page read.
 */
class Checker1IdleSummaryController extends Controller
{
    public function index(Request $request)
    {
        $tz = 'Asia/Manila';

        // Default range: last 7 days through today (PH calendar).
        [$startDate, $endDate] = Checker1IdleSummary::range($request->query('start'), $request->query('end'));

        // Date column spine (sorted ASC for matrix display).
        $dates = Checker1IdleSummary::dates($startDate, $endDate);

        // [user => [Y-m-d => [unix_ts, ...]]] — accumulated across chunks.
        $byUserDate = [];

        Checker1IdleSummary::rowsQuery($dates)->orderBy('id')->chunkById(2000, function ($rows) use ($startDate, $endDate, &$byUserDate) {
            Checker1IdleSummary::collect($rows, $startDate, $endDate, $byUserDate);
        }, 'id', 'id');

        [$users, $byUserDate] = Checker1IdleSummary::finish($byUserDate);

        $prettyDates = array_map(fn($d) => Carbon::parse($d, $tz)->format('M j'), $dates);

        return view('encoder.checker_1.idle_summary', [
            'start'       => $startDate->format('Y-m-d'),
            'end'         => $endDate->format('Y-m-d'),
            'dates'       => $dates,
            'prettyDates' => $prettyDates,
            'users'       => $users,
            'byUserDate'  => $byUserDate, // Sent as JSON to Alpine for client-side classification
            // Thresholds loaded from app_settings (managed at /encoder/checker_1/idle-thresholds).
            // Falls back to controller defaults when no saved value exists yet.
            'thresholds'  => Checker1SettingsController::loadThresholds(),
            'shift'       => Checker1SettingsController::loadShift(),
        ]);
    }
}
