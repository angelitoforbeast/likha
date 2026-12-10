<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\AdsManager;

class FromAdsManagerController extends Controller
{
    public function store(Request $request)
    {
        $data = json_decode($request->jsonData, true);
        $batches = array_chunk($data, 1000);

        $insertCount = 0;
        $updateCount = 0;
        // Spec 368b: the signed-in company's pages only. A row of another company's page is not written, and the existing
        // rows are looked up and updated among the company's own rows. One company on the server: every row is kept.
        $co = \App\Support\Company::current();
        $mine = fn () => \App\Support\Company::scope(AdsManager::query(), 'page', $co);

        foreach ($batches as $batch) {
            $batch = array_values(array_filter($batch, fn ($row) => \App\Support\Company::ofPage((string) ($row['page'] ?? '')) === $co));
            if (!$batch) continue;
            $keys = collect($batch)->map(function ($row) {
                return $row['page'] . '__' . $row['reporting_starts'];
            });

            $existingRecords = $mine()->whereIn(
                \DB::raw("CONCAT(page, '__', reporting_starts)"),
                $keys
            )->get()->keyBy(function ($item) {
                return $item->page . '__' . $item->reporting_starts;
            });

            $insertRows = [];

            foreach ($batch as $row) {
                $key = $row['page'] . '__' . $row['reporting_starts'];

                if (isset($existingRecords[$key])) {
                    $mine()->where('page', $row['page'])
                        ->where('reporting_starts', $row['reporting_starts'])
                        ->update([
                            'amount_spent' => $row['amount_spent'] ?? '',
                            'cpm' => $row['cpm'] ?? '', // cost per message
                            'cpi' => $row['cpi'] ?? '', // cost per 1000 impressions
                            'updated_at' => now(),
                        ]);
                    $updateCount++;
                } else {
                    $insertRows[] = [
                        'reporting_starts' => $row['reporting_starts'] ?? '',
                        'page' => $row['page'] ?? '',
                        'amount_spent' => $row['amount_spent'] ?? '',
                        'cpm' => $row['cpm'] ?? '', // cost per message
                        'cpi' => $row['cpi'] ?? '', // cost per 1000 impressions
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                    $insertCount++;
                }
            }

            if (!empty($insertRows)) {
                AdsManager::insert($insertRows);
            }
        }

        return redirect('/ads_manager/index')->with('success', "✅ Upload complete! Inserted: $insertCount | Updated: $updateCount");
    }

    public function view()
    {
        // Spec 368b: the signed-in company's pages only.
        $ads = \App\Support\Company::scope(AdsManager::query(), 'page')->orderBy('reporting_starts', 'desc')->paginate(1000);
        return view('ads_manager.view', compact('ads'));
    }
    public function updateField(Request $request)
{
    $id = $request->input('id');
    $field = $request->input('field');
    $value = $request->input('value');

    $allowedFields = ['reporting_starts', 'page', 'amount_spent', 'cpm', 'cpi'];

    if (!in_array($field, $allowedFields)) {
        return response()->json(['success' => false, 'message' => 'Invalid field']);
    }
    // Spec 368b: a row cannot be moved to another company's page.
    if ($field === 'page' && \App\Support\Company::ofPage((string) $value) !== \App\Support\Company::current()) {
        return response()->json(['success' => false, 'message' => 'Invalid page']);
    }

    try {
        \App\Support\Company::scope(AdsManager::query(), 'page')->where('id', $id)->update([$field => $value]); // spec 368b: own rows only
        return response()->json(['success' => true]);
    } catch (\Exception $e) {
        return response()->json(['success' => false, 'message' => $e->getMessage()]);
    }
}

public function deleteRow(Request $request)
{
    $id = $request->input('id');

    try {
        \App\Support\Company::scope(AdsManager::query(), 'page')->where('id', $id)->delete(); // spec 368b: own rows only
        return response()->json(['success' => true]);
    } catch (\Exception $e) {
        return response()->json(['success' => false, 'message' => $e->getMessage()]);
    }
}


}
