<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\PancakeConversation;
use App\Models\PancakeId;
use Illuminate\Support\Facades\Schema;

class PancakeConversationIndexController extends Controller
{
    public function index(Request $request)
    {
        // filters
        $startDate = $request->string('start_date')->toString();          // YYYY-MM-DD
        $endDate   = $request->string('end_date')->toString();            // YYYY-MM-DD

        // ✅ Page Name exact + search (LIKE)
        $pageName  = trim((string) $request->input('pancake_page_name', '')); // exact dropdown
        $pageQ     = trim((string) $request->input('page_q', ''));            // LIKE search

        // ✅ Search (full_name / customers_chat)
        $search    = trim((string) $request->input('q', ''));

        // pagination
        $perPage   = (int) $request->input('per_page', 50);
        if (!in_array($perPage, [25, 50, 100, 200], true)) $perPage = 50;

        // base query
        $query = PancakeConversation::query()
            ->with(['page']); // ✅ eager load page name

        // Spec 381 L28: the conversations of the viewer's company's pages (their pancake_id row). A Pancake page id with no
        // mapping has no page, so it is the server's default company's (spec 368b, as /pancake/retrieve2). One company: no clause.
        if (!\App\Support\Company::single()) {
            $own = \App\Support\Company::scope(PancakeId::query()->select('pancake_page_id'), 'pancake_page_name');
            $query->where(function ($w) use ($own) {
                $w->whereIn('pancake_page_id', $own);
                if (\App\Support\Company::isDefault()) $w->orWhereNotIn('pancake_page_id', PancakeId::query()->select('pancake_page_id'));
            });
        }
        // date filters (by created_at date)
        if ($startDate !== '') $query->whereDate('created_at', '>=', $startDate);
        if ($endDate !== '')   $query->whereDate('created_at', '<=', $endDate);

        // page exact filter
        if ($pageName !== '') {
            $query->whereHas('page', function ($q) use ($pageName) {
                $q->where('pancake_page_name', $pageName);
            });
        }

        // page name search (LIKE)
        if ($pageQ !== '') {
            $query->whereHas('page', function ($q) use ($pageQ) {
                $q->where('pancake_page_name', 'like', "%{$pageQ}%");
            });
        }

        // general search (puwede ring eksaktong PSID)
        if ($search !== '') {
            $hasPsid = Schema::hasColumn('pancake_conversations', 'psid');
            $query->where(function ($qq) use ($search, $hasPsid) {
                $qq->where('full_name', 'like', "%{$search}%")
                   ->orWhere('customers_chat', 'like', "%{$search}%");
                if ($hasPsid) $qq->orWhere('psid', $search);
            });
        }

        // results
        $rows = $query
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->appends($request->query());

        // dropdown data for pages (from mapping table). Spec 368m: the current company's pages only, as the mapping screen.
        $pageNames = \App\Support\Company::scope(PancakeId::query(), 'pancake_page_name')
            ->select('pancake_page_name')
            ->whereNotNull('pancake_page_name')
            ->where('pancake_page_name', '!=', '')
            ->distinct()
            ->orderBy('pancake_page_name')
            ->pluck('pancake_page_name');

        return view('pancake.index', [
            'rows'      => $rows,

            // dropdown list
            'pageNames' => $pageNames,

            // filters back to UI
            'startDate' => $startDate,
            'endDate'   => $endDate,
            'pageName'  => $pageName,
            'pageQ'     => $pageQ,
            'search'    => $search,
            'perPage'   => $perPage,
        ]);
    }
}
