<?php

namespace App\Http\Controllers;

use App\Services\Pancake\Retrieve2Report;
use Illuminate\Http\Request;

/**
 * /pancake/retrieve2. Spec 396: the reads (range, query, rows, export) are App\Services\Pancake\Retrieve2Report,
 * shared with the signed page reads; this keeps reading the request and rendering.
 */
class PancakeRetrieve2Controller extends Controller
{
    public function __construct(private readonly Retrieve2Report $report)
    {
    }

    public function index(Request $request)
    {
        [$preset, $dateFrom, $dateTo] = $this->report->range($request->get('preset', ''), $request->get('date_from'), $request->get('date_to'));

        $pageContains = trim((string) $request->get('page_contains', ''));
        $nameContains = trim((string) $request->get('name_contains', ''));

        $rows = $this->report->page($dateFrom, $dateTo, $pageContains, $nameContains)->withQueryString();

        return view('pancake.retrieve2', [
            'rows'          => $rows,
            'preset'        => $preset,
            'date_from'     => $dateFrom,
            'date_to'       => $dateTo,
            'page_contains' => $pageContains,
            'name_contains' => $nameContains,
            'tz'            => Retrieve2Report::TZ,
        ]);
    }

    /**
     * ✅ Export ALL rows (no pagination) for current filters/date range.
     * Returns JSON rows.
     */
    public function export(Request $request)
    {
        [, $dateFrom, $dateTo] = $this->report->range($request->get('preset', ''), $request->get('date_from'), $request->get('date_to'));

        $pageContains = trim((string) $request->get('page_contains', ''));
        $nameContains = trim((string) $request->get('name_contains', ''));

        return response()->json($this->report->export($dateFrom, $dateTo, $pageContains, $nameContains));
    }
}
