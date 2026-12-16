<?php

namespace App\Http\Controllers;

use App\Services\Jnt\HoldDownloadReport;
use Illuminate\Http\Request;

class JntHoldDownloadController extends Controller
{
    /**
     * Display the hold orders list page.
     */
    public function index(Request $request, HoldDownloadReport $report)
    {
        return view('jnt.hold-download', $report->page($request));
    }

    /**
     * Export hold orders as CSV.
     */
    public function export(Request $request, HoldDownloadReport $report)
    {
        $file = $report->csv($request);

        if ($file === null) {
            return back()->with('error', 'No HOLD orders found for the selected filters.');
        }

        return response($file['content'], 200, [
            'Content-Type'        => 'text/csv',
            'Content-Disposition' => "attachment; filename={$file['filename']}",
        ]);
    }
}
