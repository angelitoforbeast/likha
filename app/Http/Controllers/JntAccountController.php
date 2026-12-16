<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\JntAccount;
use App\Models\PageJntMapping;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class JntAccountController extends Controller
{
    // ── Accounts ────────────────────────────────────────────────

    public function index()
    {
        $accounts = JntAccount::orderBy('label')->get();
        $pickupOffset = (int) AppSetting::get('jnt_pickup_days_offset', 0);
        return view('jnt.accounts.index', compact('accounts', 'pickupOffset'));
    }

    public function saveSettings(Request $request)
    {
        $offset = max(0, min(30, (int) $request->input('jnt_pickup_days_offset', 0)));
        AppSetting::set('jnt_pickup_days_offset', $offset);
        return back()->with('success', 'JNT settings saved.');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'label'       => 'required|string|max:100',
            'eccompanyid' => 'required|string|max:100',
            'customerid'  => 'required|string|max:100',
        ]);

        $data['force_uppercase']         = $request->boolean('force_uppercase');
        $data['use_item_sender_mapping'] = $request->boolean('use_item_sender_mapping');
        $data['pickup_days_offset']      = max(0, min(30, (int) $request->input('pickup_days_offset', 0)));

        JntAccount::create($data);

        return back()->with('success', 'JNT Account added successfully.');
    }

    public function update(Request $request, JntAccount $account)
    {
        $data = $request->validate([
            'label'       => 'required|string|max:100',
            'eccompanyid' => 'required|string|max:100',
            'customerid'  => 'required|string|max:100',
        ]);

        $data['force_uppercase']         = $request->boolean('force_uppercase');
        $data['use_item_sender_mapping'] = $request->boolean('use_item_sender_mapping');
        $data['pickup_days_offset']      = max(0, min(30, (int) $request->input('pickup_days_offset', 0)));

        $account->update($data);

        return back()->with('success', 'JNT Account updated.');
    }

    public function destroy(JntAccount $account)
    {
        $account->delete();
        return back()->with('success', 'JNT Account deleted.');
    }

    // ── Page Mapping ─────────────────────────────────────────────

    public function mapping()
    {
        $accounts = JntAccount::orderBy('label')->get();

        // Spec 368b/368d-C1: the user's company's pages and order channels, and its own mappings (PageJntMapping is a
        // company model; one company: no clause).
        $pages = \App\Services\OrderEncode\OrderPages::scope(DB::table('macro_output'), 'PAGE')
            ->whereNotNull('PAGE')
            ->where('PAGE', '!=', '')
            ->select('PAGE')
            ->distinct()
            ->orderBy('PAGE')
            ->pluck('PAGE');
        // Spec 400-1: a page whose name is tagged to another company is that company's, even when this company has old
        // orders with that name: not listed (the save skips it too). One company: no page is another company's.
        if (!\App\Support\Company::single()) {
            $pages = $pages->reject(fn ($page) => $this->isOtherCompanysPage((string) $page))->values();
        }

        $mappings = PageJntMapping::with('account')
            ->get()
            ->keyBy('page');

        return view('jnt.accounts.mapping', compact('accounts', 'pages', 'mappings'));
    }

    public function saveMapping(Request $request)
    {
        $data = $request->validate([
            'mappings'   => 'array',
            'mappings.*' => 'nullable|integer|exists:jnt_accounts,id',
        ]);

        $mappings = $data['mappings'] ?? [];

        // Spec 368b/368d-C1: an account must be the user's company's (another company's: 404, before anything is saved).
        $accountIds = array_values(array_unique(array_map('intval', array_filter($mappings))));
        if ($accountIds !== [] && !\App\Support\Company::single()
            && JntAccount::whereKey($accountIds)->count() !== count($accountIds)) abort(404);

        $skipped = 0;
        foreach ($mappings as $page => $accountId) {
            // Spec 400: a page the company may not map (another company's page, a name with no orders of the company) is
            // skipped and the rest saves. The mapping row is the company's own (saved with its host_scope, 368d-C1).
            $page = (string) $page; // PHP makes a digit-only name an integer key
            if (!$this->mayMapPage($page)) {
                $skipped++;
                continue;
            }
            if ($accountId) {
                PageJntMapping::updateOrCreate(
                    ['page' => $page],
                    ['jnt_account_id' => (int) $accountId]
                );
            } else {
                PageJntMapping::where('page', $page)->delete();
            }
        }
        \App\Services\NavBadgeService::forgetMappings(); // spec 380: the company's badge counts

        $note = $skipped === 0 ? '' : ' ' . $skipped . ' ' . ($skipped === 1 ? 'page was' : 'pages were')
            . ' skipped (not this company\'s).';

        return back()->with('success', 'Page mappings saved.' . $note);
    }

    /**
     * Spec 400: the company may map $page when it is its page by name or one of its order channels (368d-C1, no SQL), or,
     * for a name tagged to no company, when it has orders with that exact page name (one indexed lookup). A name tagged
     * to another company: never (400-1), whatever orders this company has with it.
     */
    private function mayMapPage(string $page): bool
    {
        if (\App\Services\OrderEncode\OrderPages::isOwnPageName($page)) return true;
        if ($this->isOtherCompanysPage($page)) return false;

        return \App\Services\OrderEncode\OrderPages::scope(DB::table('macro_output'), 'PAGE')
            ->where('PAGE', $page)
            ->exists();
    }

    /** Spec 400-1: $page's name is tagged to a company other than the current one (no SQL: the cached company map). */
    private function isOtherCompanysPage(string $page): bool
    {
        $co = \App\Support\Company::ofPage($page);

        return $co !== null && $co !== \App\Support\Company::current();
    }
}
