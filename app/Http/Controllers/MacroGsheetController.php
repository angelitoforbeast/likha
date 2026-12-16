<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Models\MacroGsheetSetting;
use App\Models\MacroOutput;
use App\Models\MacroImportRun;
use App\Models\MacroImportRunItem;
use App\Jobs\ImportMacroFromGoogleSheet;
use App\Services\Imports\MacroImportStarter;

class MacroGsheetController extends Controller
{
    public function showImport()
    {
        $settings = MacroGsheetSetting::all();

        // Optional: show latest run
        // Spec 368d (slice C, item 3), 368e item 3: the runs of the user's company (the run's stamp; one company: no clause).
        $latestRun = $this->ownRuns(MacroImportRun::latest('id'))->first();

        // running/queued run (para sa Force-stop button)
        $running = $this->ownRuns(MacroImportRun::whereIn('status', ['queued', 'running']))->latest('id')->first();

        // Spec 381 L36: the page's last attempted and last successful import are the company's too (the view's fallback
        // read every company's runs).
        $lastAttemptRun = $latestRun;
        $lastSuccessRun = $this->ownRuns(MacroImportRun::where('status', 'done'))->orderByDesc('finished_at')->first();

        return view('macro.gsheet.import', compact('settings', 'latestRun', 'running', 'lastAttemptRun', 'lastSuccessRun'));
    }

    // Cancel/Force-stop ang running/queued run.
    //  - BUHAY (may kamakailang progress): mag-request ng graceful cancel — hihinto
    //    ang job sa susunod na sheet (chine-check nito ang cancel_requested).
    //  - STALE/dead (walang progress nang matagal): i-fail agad — walang worker na
    //    mag-o-overwrite, kaya diretsong maaalis ang harang.
    public function cancelImport(Request $request)
    {
        // Spec 368d (slice C, item 3), 368e item 3: only a run of the user's company (one company: no clause, as today).
        $run = $this->ownRuns(MacroImportRun::whereIn('status', ['queued', 'running']))->latest('id')->first();
        if (!$run) {
            return back()->with('success', 'Walang running/queued run na na-stop.');
        }

        // Palaging mag-request ng cancel (pipiliin ng job kung buhay ito)
        $run->cancel_requested = true;
        $run->save();

        // Stale? (walang update nang >10 min) → dead na, i-fail agad
        $stale = $run->updated_at && $run->updated_at->lt(now()->subMinutes(10));
        if ($stale) {
            $run->update(['status' => 'failed', 'finished_at' => now()]);
            MacroImportRunItem::where('run_id', $run->id)
                ->whereIn('status', ['queued', 'running', 'processing'])
                ->update(['status' => 'failed']);

            return back()->with('success', "🛑 Force-stopped ang stuck Run #{$run->id} (walang progress nang matagal). Pwede nang mag-import ulit.");
        }

        return back()->with('success', "🛑 Cancel requested para sa Run #{$run->id} — hihinto ito pagkatapos ng kasalukuyang sheet.");
    }

    public function import(Request $request)
    {
        try {
            // ✅ one run at a time — atomic guard (lock), run + items at dispatch ay nasa
            // MacroImportStarter (iisa para sa button, API at scheduler). Archived settings
            // ay hindi kasama — manage at /macro/gsheet/settings to archive/unarchive.
            $result = app(MacroImportStarter::class)->start(auth()->id(), null);
            if (!$result['started']) {
                $running = $result['run'];
                return back()->with('error', $running
                    ? "May running import pa (Run #{$running->id}). Hintayin muna matapos."
                    : 'May running import pa. Hintayin muna matapos.');
            }

            $run = $result['run'];

            // Redirect back w/ run id so UI can poll
            return redirect()
                ->route('macro.import.view', ['run_id' => $run->id])
                ->with('success', "⏳ Import started (Run #{$run->id}).");

        } catch (\Throwable $e) {
            Log::error("❌ Failed to dispatch macro import job: ".$e->getMessage());
            return back()->with('error', '❌ Failed to dispatch import job: ' . $e->getMessage());
        }
    }

    // ✅ Polling endpoint
    public function status(Request $request)
    {
        $runId = $request->query('run_id');
        if (!$runId) {
            return response()->json(['ok' => false, 'message' => 'Missing run_id'], 400);
        }

        $run = $this->ownRuns(MacroImportRun::query())->find($runId); // spec 368d: another company's run is not found
        if (!$run) {
            return response()->json(['ok' => false, 'message' => 'Run not found'], 404);
        }

        $items = MacroImportRunItem::where('run_id', $runId)
            ->orderBy('id', 'asc')
            ->get();

        return response()->json([
            'ok' => true,
            'run' => [
                'id'                => $run->id,
                'status'            => $run->status,
                'started_at'        => optional($run->started_at)->toDateTimeString(),
                'finished_at'       => optional($run->finished_at)->toDateTimeString(),
                'total_settings'    => $run->total_settings,
                'processed_settings'=> $run->processed_settings,
                'total_processed'   => $run->total_processed,
                'total_inserted'    => $run->total_inserted,
                'total_updated'     => $run->total_updated,
                'total_skipped'     => $run->total_skipped,
                'message'           => $run->message,
            ],
            'items' => $items->map(function ($it) {
                return [
                    'id'         => $it->id,
                    'setting_id' => $it->setting_id,
                    'gsheet_name'=> $it->gsheet_name,
                    'sheet_url'  => $it->sheet_url,
                    'sheet_range'=> $it->sheet_range,
                    'status'     => $it->status,
                    'processed'  => (int)$it->processed,
                    'inserted'   => (int)$it->inserted,
                    'updated'    => (int)$it->updated,
                    'skipped'    => (int)$it->skipped,
                    'message'    => $it->message,
                ];
            }),
        ]);
    }

    // =======================
    // Existing methods (kept)
    // =======================

    /**
     * Spec 368d (slice C, item 3), 368e item 3: the import runs of the current company, by the company stamped on the run
     * at its start (MacroImportStarter::ownRuns; a night or n8n run is the company it ran as). One company: the query as
     * it is.
     */
    private function ownRuns($query)
    {
        return MacroImportStarter::ownRuns($query);
    }

    private function extractSpreadsheetId($url)
    {
        preg_match('/\/d\/([a-zA-Z0-9-_]+)/', $url, $matches);
        return $matches[1] ?? null;
    }

    public function update(Request $request, $id)
    {
        $request->validate([
            'sheet_url' => 'required|url',
            'sheet_range' => 'required|string',
        ]);

        $sheetId = $this->extractSpreadsheetId($request->sheet_url);
        if (!$sheetId) {
            return back()->with('error', 'Invalid Google Sheet URL.');
        }

        // Fetch actual GSheet name (title)
        try {
            $client = new \Google_Client();
            $client->setApplicationName('Laravel GSheet');
            $client->setScopes([\Google\Service\Sheets::SPREADSHEETS_READONLY]);
            \App\Support\GoogleSheetsAuth::configure($client); // spec 416: the company's own credential, else the server's
            $client->setAccessType('offline');

            $service = new \Google\Service\Sheets($client);
            $sheetMetadata = $service->spreadsheets->get($sheetId);
            $actualName = $sheetMetadata->getProperties()->getTitle();

        } catch (\Exception $e) {
            return back()->with('error', 'Failed to fetch sheet name: ' . $e->getMessage());
        }

        $setting = MacroGsheetSetting::findOrFail($id);
        $setting->update([
            'gsheet_name' => $actualName,
            'sheet_url' => $request->sheet_url,
            'sheet_range' => $request->sheet_range,
        ]);

        return back()->with('success', 'Setting updated and name synced from GSheet.');
    }

    public function settings(Request $request)
    {
        // Default: hide archived (cleaner view). Toggle via ?show_archived=1.
        $showArchived = $request->boolean('show_archived');
        $settings = MacroGsheetSetting::query()
            ->when(!$showArchived, fn ($q) => $q->where('is_archived', false))
            ->orderBy('is_archived')
            ->orderBy('id')
            ->get();
        $archivedCount = MacroGsheetSetting::where('is_archived', true)->count();
        return view('macro.gsheet.settings', compact('settings', 'showArchived', 'archivedCount'));
    }

    public function archive($id)
    {
        $setting = MacroGsheetSetting::findOrFail($id);
        $setting->update(['is_archived' => true]);
        return back()->with('success', '📦 Sheet archived — will be skipped on import.');
    }

    public function unarchive($id)
    {
        $setting = MacroGsheetSetting::findOrFail($id);
        $setting->update(['is_archived' => false]);
        return back()->with('success', '↩️ Sheet unarchived — will be included on next import.');
    }

    public function storeSetting(Request $request)
    {
        $request->validate([
            'sheet_url' => 'required|url',
            'sheet_range' => 'required|string',
        ]);

        $sheetId = $this->extractSpreadsheetId($request->sheet_url);
        if (!$sheetId) {
            return back()->with('error', 'Invalid Google Sheet URL.');
        }

        try {
            $client = new \Google_Client();
            $client->setApplicationName('Laravel GSheet');
            $client->setScopes([\Google\Service\Sheets::SPREADSHEETS_READONLY]);
            \App\Support\GoogleSheetsAuth::configure($client); // spec 416: the company's own credential, else the server's
            $client->setAccessType('offline');

            $service = new \Google\Service\Sheets($client);
            $sheetMetadata = $service->spreadsheets->get($sheetId);
            $actualName = $sheetMetadata->getProperties()->getTitle();

        } catch (\Exception $e) {
            return back()->with('error', 'Failed to fetch sheet name: ' . $e->getMessage());
        }

        MacroGsheetSetting::create([
            'gsheet_name' => $actualName,
            'sheet_url' => $request->sheet_url,
            'sheet_range' => $request->sheet_range,
        ]);

        return back()->with('success', 'New setting saved and sheet name synced.');
    }

    public function deleteSetting($id)
    {
        MacroGsheetSetting::findOrFail($id)->delete();
        return back()->with('success', 'Setting deleted.');
    }

    public function index()
    {
        // Spec 368b: the user's company's pages.
        $records = \App\Services\OrderEncode\OrderPages::scope(MacroOutput::latest(), 'PAGE')->paginate(500);
        $totalCount = \App\Services\OrderEncode\OrderPages::scope(MacroOutput::query(), 'PAGE')->count();
        return view('macro.gsheet.index', compact('records', 'totalCount'));
    }

    public function deleteAll()
    {
        \App\Services\OrderEncode\OrderPages::deleteAll(); // spec 368/368d: only the signed-in company's orders (one company: TRUNCATE, as today)
        return back()->with('success', 'All records deleted successfully.');
    }
}
