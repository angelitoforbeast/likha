<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\OfflineAd;

class FacebookAdsController extends Controller
{
    public function store(Request $request)
    {
        $rows = json_decode($request->input('jsonData'), true);
        $inserted = 0;
        $updated = 0;

        foreach ($rows as $r) {
            // Spec 368b: only the signed-in company's row is updated; another company's same ad gets its own row.
            $existing = \App\Support\Company::scopeHost(OfflineAd::query())->where('reporting_starts', $r['reporting_starts'])
                ->where('campaign_id', $r['campaign_id'])
                ->where('ad_id', $r['ad_id'])
                ->first();

            if ($existing) {
                $existing->update([
                    'campaign_name' => $r['campaign_name'],
                    'adset_name'    => $r['adset_name'],
                    'amount_spent'  => $r['amount_spent'],
                    'impressions'   => $r['impressions'],
                    'messages'      => $r['messages'],
                    'budget'        => $r['budget'],
                    'ad_delivery'   => $r['ad_delivery'],
                    'reach'         => $r['reach'],
                    'hook_rate'     => $r['hook_rate'],
                    'hold_rate'     => $r['hold_rate'],
                ]);
                $updated++;
            } else {
                OfflineAd::create(\App\Support\Company::hostColumns() + [
                    'reporting_starts' => $r['reporting_starts'],
                    'campaign_id'      => $r['campaign_id'],
                    'ad_id'            => $r['ad_id'],
                    'campaign_name'    => $r['campaign_name'],
                    'adset_name'       => $r['adset_name'],
                    'amount_spent'     => $r['amount_spent'],
                    'impressions'      => $r['impressions'],
                    'messages'         => $r['messages'],
                    'budget'           => $r['budget'],
                    'ad_delivery'      => $r['ad_delivery'],
                    'reach'            => $r['reach'],
                    'hook_rate'        => $r['hook_rate'],
                    'hold_rate'        => $r['hold_rate'],
                ]);
                $inserted++;
            }
        }

        return back()->with('success', "<strong>{$inserted}</strong> inserted, <strong>{$updated}</strong> updated.");
    }

    public function index()
    {
        // Spec 368b: the signed-in company's rows only (host_scope; no clause with one company on the server).
        $ads = \App\Support\Company::scopeHost(OfflineAd::query())->orderBy('reporting_starts', 'desc')->paginate(25);
        return view('ads_manager.campaign_view', compact('ads'));
    }

    public function deleteAll()
    {
        \App\Support\Company::deleteAll('offline_ads', 'host_scope', 'host'); // spec 368: only the signed-in company's rows
        return redirect()
            ->route('offline_ads.campaign_view')
            ->with('success', 'All records deleted.');
    }
}