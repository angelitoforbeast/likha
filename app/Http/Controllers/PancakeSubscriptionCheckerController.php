<?php

namespace App\Http\Controllers;

use App\Services\SiteReads\Pages\Reports\PurchasesReport;
use Illuminate\Http\Request;

class PancakeSubscriptionCheckerController extends Controller
{
    public function index(Request $request)
    {
        // Range inputs; default both = today
        $from = $request->input('from');
        $to   = $request->input('to');

        if (!$from || !$to) {
            $from = now()->toDateString(); // Y-m-d
            $to   = $from;
        }

        // Spec 393: one set of queries with the bot's page read (PurchasesRead).
        ['rows' => $rows, 'totals' => $totals] = PurchasesReport::build($from, $to);

        return view('ads_manager.pancake-subscription-checker', [
            'from'   => $from,
            'to'     => $to,
            'rows'   => $rows,
            'totals' => $totals,
        ]);
    }
}
