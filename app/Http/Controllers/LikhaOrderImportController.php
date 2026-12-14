<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Jobs\ImportLikhaFromGoogleSheet;
use App\Models\LikhaOrder;
use App\Models\LikhaOrderSetting;
use App\Models\LikhaImportRun;
use App\Models\LikhaImportRunSheet;
use App\Services\Imports\LikhaImportStarter;

class LikhaOrderImportController extends Controller
{
    public function index(Request $request)
    {
        // Skip archived settings — kept around for reference sa /likha_order_import/settings
        // pero hindi na dapat lumabas sa import page para malinis at consistent
        // with the start() method na hindi rin ipo-process ang archives.
        $settings = LikhaOrderSetting::where('is_archived', false)->orderBy('id')->get();

        // ✅ The company's last attempt + last successful (spec 381 L21: its runs only, through their sheets' settings)
        $lastAttemptRun = LikhaImportStarter::ownRuns(LikhaImportRun::query())->orderByDesc('id')->first();

        $lastSuccessRun = LikhaImportStarter::ownRuns(LikhaImportRun::where('status', 'done'))
            ->orderByDesc('finished_at')
            ->first();

        // ✅ Per setting: last finished_at where the run ACTUALLY processed data
        // (processed_count > 0). Runs that completed but skipped every row
        // (e.g., dupes only) no longer refresh the timestamp — gives a true
        // "last time this sheet brought in new data" signal for stale detection.
        $lastImportedMap = LikhaImportRunSheet::query()
            ->when(!\App\Support\Company::single(), fn ($q) => $q->whereIn('setting_id', LikhaImportStarter::ownSettingIds()))
            ->where('status', 'done')
            ->whereNotNull('finished_at')
            ->where('processed_count', '>', 0)
            ->select('setting_id', DB::raw('MAX(finished_at) as last_success_at'))
            ->groupBy('setting_id')
            ->pluck('last_success_at', 'setting_id')
            ->toArray();

        return view('likha_order.import', compact(
            'settings',
            'lastAttemptRun',
            'lastSuccessRun',
            'lastImportedMap'
        ));
    }

    // AJAX start import
    public function start(Request $request)
    {
        // Skip archived settings — they're kept around for reference but no
        // longer need to be imported. Unarchive sa /likha_order_import/settings
        // to bring them back into the import job.
        // Run + sheets + dispatch ay nasa LikhaImportStarter (isang run lang sa bawat pagkakataon).
        return $this->startResponse(app(LikhaImportStarter::class)->start());
    }

    // Sagot ng start/startOne: gaya ng dati kapag nagsimula; 409 kapag may running pa.
    private function startResponse(array $result)
    {
        $run = $result['run'];

        if (($result['reason'] ?? null) === LikhaImportStarter::NO_SHEETS) { // spec 381 L21 (review)
            return response()->json(['ok' => false, 'message' => 'No sheet to import.', 'run_id' => null], 422);
        }
        if (!$result['started']) {
            return response()->json([
                'ok' => false,
                'message' => $run
                    ? "May running import pa (Run #{$run->id}). Hintayin muna matapos."
                    : 'May running import pa. Hintayin muna matapos.',
                'run_id' => $run?->id,
            ], 409);
        }

        return response()->json([
            'ok' => true,
            'run_id' => $run->id,
        ]);
    }

    // AJAX start import — IISANG sheet lang (manual per-gsheet). Gumagawa ng run
    // na may isang runSheet; ang SAME job ang nag-pro-process (skip ang walang
    // runSheet), kaya ang sheet na 'to lang ang tatakbo — gamit pa rin ang J1+1
    // resume logic. Pollable via /status?run_id= (gaya ng bulk).
    public function startOne(LikhaOrderSetting $setting)
    {
        return $this->startResponse(app(LikhaImportStarter::class)->start($setting));
    }

    // AJAX polling
    public function status(Request $request)
    {
        $runId = (int) $request->query('run_id');
        // Spec 381 L21: another company's run is not found.
        $run = LikhaImportStarter::ownRuns(LikhaImportRun::with(['sheets.setting']))->findOrFail($runId);

        return response()->json([
            'run' => [
                'id' => $run->id,
                'status' => $run->status,
                'total_settings' => $run->total_settings,
                'total_processed' => $run->total_processed,
                'total_inserted' => $run->total_inserted,
                'total_updated' => $run->total_updated,
                'total_skipped' => $run->total_skipped,
                'total_failed' => $run->total_failed,
                'message' => $run->message,
                'started_at' => optional($run->started_at)->toDateTimeString(),
                'finished_at' => optional($run->finished_at)->toDateTimeString(),
            ],
            'sheets' => $run->sheets->map(function ($rs) {
                return [
                    'setting_id' => $rs->setting_id,
                    'status' => $rs->status,
                    'processed' => $rs->processed_count,
                    'inserted' => $rs->inserted_count,
                    'updated' => $rs->updated_count,
                    'skipped' => $rs->skipped_count,
                    'message' => $rs->message,

                    // ✅ needed for real-time "Last Imported" update in UI
                    'finished_at' => optional($rs->finished_at)->toDateTimeString(),

                    'spreadsheet_title' => $rs->setting?->spreadsheet_title,
                    'sheet_url' => $rs->setting?->sheet_url,
                    'sheet_id' => $rs->setting?->sheet_id,
                    'range' => $rs->setting?->range,
                ];
            }),
        ]);
    }

    public function view(Request $request)
    {
        if ($request->isMethod('delete')) {
            \App\Support\Company::deleteAll('likha_orders', 'page_name'); // spec 368: only the signed-in company's rows
            return redirect('/likha_order/view')->with('status', '🗑️ All records deleted.');
        }

        // Spec 380 (A6): only the viewer's company's orders and pages (page name, as deleteAll above).
        $query = \App\Support\Company::scope(LikhaOrder::query(), 'page_name');

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%$search%")
                  ->orWhere('phone_number', 'like', "%$search%")
                  ->orWhere('page_name', 'like', "%$search%");
            });
        }

        if ($request->filled('date')) {
            $query->whereDate('date', $request->input('date'));
        }

        if ($request->filled('page_name')) {
            $query->where('page_name', $request->input('page_name'));
        }

        $orders = $query->latest()->paginate(100);
        $pages = \App\Support\Company::scope(LikhaOrder::select('page_name'), 'page_name')->distinct()->pluck('page_name');

        return view('likha_order.view', compact('orders', 'pages'));
    }
}
