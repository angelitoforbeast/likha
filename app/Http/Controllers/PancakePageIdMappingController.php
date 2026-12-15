<?php

namespace App\Http\Controllers;

use App\Models\PancakeId;
use App\Services\PancakeIdAutoMapper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class PancakePageIdMappingController extends Controller
{
    public function index(Request $request)
    {
        // Spec 368b: the signed-in user's company's pages only.
        $mappings = \App\Support\Company::scope(PancakeId::query(), 'pancake_page_name')
            ->orderBy('pancake_page_name')
            ->orderBy('pancake_page_id')
            ->get();

        // Distinct page_name list from ads_manager_reports.page_name (the same query as getPageNames: one company filter)
        $pageNames = $this->getPageNames();

        // Unmapped pancake_page_id list from pancake_conversations (IDs not in pancake_id table).
        // Spec 382: each company sees its own unmapped ids (PancakeIdAutoMapper::companyOf); an id of no known company is
        // the default company's only. With one company on the server the list is as before: the default company's, all.
        $unmapped = collect();
        $co = \App\Support\Company::current();
        $single = \App\Support\Company::single();
        if (
            (!$single || \App\Support\Company::isDefault($co)) &&
            Schema::hasTable('pancake_conversations') &&
            Schema::hasColumn('pancake_conversations', 'pancake_page_id')
        ) {
            $unmapped = DB::table('pancake_conversations as pc')
                ->leftJoin('pancake_id as pi', 'pi.pancake_page_id', '=', 'pc.pancake_page_id')
                ->whereNull('pi.pancake_page_id')
                ->whereNotNull('pc.pancake_page_id')
                ->whereRaw("TRIM(pc.pancake_page_id) <> ''")
                ->groupBy('pc.pancake_page_id')
                ->select([
                    'pc.pancake_page_id',
                    DB::raw('COUNT(*) as conversations_count'),
                ])
                ->orderByDesc('conversations_count')
                ->orderBy('pc.pancake_page_id')
                ->get();

            if (!$single && $unmapped->isNotEmpty()) {
                $names = app(PancakeIdAutoMapper::class)->allCompaniesCatalogNames($unmapped->pluck('pancake_page_id')->all());
                $unmapped = $unmapped->filter(function ($u) use ($names, $co) {
                    $id = trim((string) $u->pancake_page_id);

                    return PancakeIdAutoMapper::listedFor(PancakeIdAutoMapper::companyOf($id, $names[$id] ?? []), $co);
                })->values();
            }
        }

        return view('pancake.page-page-id-mapping', [
            'mappings'  => $mappings,
            'unmapped'  => $unmapped,
            'pageNames' => $pageNames,
        ]);
    }

    public function store(Request $request)
{
    $pageNames = $this->getPageNames();

    $rules = [
        'pancake_page_id' => ['required', 'string', 'max:255', 'unique:pancake_id,pancake_page_id'],
        'pancake_page_name' => ['required', 'string', 'max:255', 'unique:pancake_id,pancake_page_name'],
    ];

    $data = $request->validate($rules);

    $data['pancake_page_id'] = trim($data['pancake_page_id']);
    $data['pancake_page_name'] = trim($data['pancake_page_name']);
    \App\Support\Company::ensurePage($data['pancake_page_name']); // spec 368b: only a page of the user's company

    PancakeId::create($data);

    // Optional warning if not in ads_manager_reports list (if list exists)
    $warning = null;
    if ($pageNames->count() > 0) {
        $inList = $pageNames->contains(function ($pn) use ($data) {
            return mb_strtolower(trim((string) $pn)) === mb_strtolower($data['pancake_page_name']);
        });

        if (!$inList) {
            $warning = "Saved, but '{$data['pancake_page_name']}' is not in ads_manager_reports.page_name list.";
        }
    }

    $redirect = redirect()
        ->to('/pancake/page-id-mapping')
        ->with('success', 'Mapping added successfully.');

    if ($warning) {
        $redirect->with('warning', $warning);
    }

    return $redirect;
}

public function update(Request $request, $id)
{
    $mapping = PancakeId::findOrFail($id);
    \App\Support\Company::ensurePage($mapping->pancake_page_name); // spec 368b: another company's mapping is 404
    $pageNames = $this->getPageNames();

    $rules = [
        'pancake_page_id' => [
            'required', 'string', 'max:255',
            Rule::unique('pancake_id', 'pancake_page_id')->ignore($mapping->id),
        ],
        'pancake_page_name' => [
            'required', 'string', 'max:255',
            Rule::unique('pancake_id', 'pancake_page_name')->ignore($mapping->id),
        ],
    ];

    $data = $request->validate($rules);

    $data['pancake_page_id'] = trim($data['pancake_page_id']);
    $data['pancake_page_name'] = trim($data['pancake_page_name']);
    \App\Support\Company::ensurePage($data['pancake_page_name']);

    $mapping->update($data);

    $warning = null;
    if ($pageNames->count() > 0) {
        $inList = $pageNames->contains(function ($pn) use ($data) {
            return mb_strtolower(trim((string) $pn)) === mb_strtolower($data['pancake_page_name']);
        });

        if (!$inList) {
            $warning = "Updated, but '{$data['pancake_page_name']}' is not in ads_manager_reports.page_name list.";
        }
    }

    $redirect = redirect()
        ->to('/pancake/page-id-mapping')
        ->with('success', 'Mapping updated successfully.');

    if ($warning) {
        $redirect->with('warning', $warning);
    }

    return $redirect;
}



    public function destroy($id)
    {
        $mapping = PancakeId::findOrFail($id);
        \App\Support\Company::ensurePage($mapping->pancake_page_name); // spec 368b: another company's mapping is 404
        $mapping->delete();

        return redirect()
            ->to('/pancake/page-id-mapping')
            ->with('success', 'Mapping deleted successfully.');
    }

    private function getPageNames()
    {
        if (
            Schema::hasTable('ads_manager_reports') &&
            Schema::hasColumn('ads_manager_reports', 'page_name')
        ) {
            // Spec 368b: the signed-in user's company's pages only.
            return \App\Support\Company::scope(DB::table('ads_manager_reports'), 'page_name')
                ->whereNotNull('page_name')
                ->whereRaw("TRIM(page_name) <> ''")
                ->distinct()
                ->orderBy('page_name')
                ->pluck('page_name');
        }

        return collect();
    }
}
