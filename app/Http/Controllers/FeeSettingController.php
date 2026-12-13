<?php

namespace App\Http\Controllers;

use App\Models\FeeSetting;
use Illuminate\Http\Request;

class FeeSettingController extends Controller
{
    public function index(Request $request)
    {
        $scope = \App\Support\Company::current(); // spec 368: the signed-in user's company

        $settings = FeeSetting::where('host_scope', $scope)
            ->orderBy('setting_key')
            ->orderByDesc('effective_date')
            ->get();

        return view('jnt.fee-settings', [
            'settings' => $settings,
            'scope'    => $scope,
        ]);
    }

    public function store(Request $request)
    {
        $scope = \App\Support\Company::current(); // spec 368: the signed-in user's company

        $validated = $request->validate([
            'setting_key'    => 'required|in:cod_fee_rate,cod_fee_vat_rate,shipping_fee_per_order,shipping_fee_per_order_m',
            'setting_value'  => 'required|numeric|min:0',
            'effective_date' => 'required|date',
            'description'    => 'nullable|string|max:255',
        ]);

        // For rate-type settings, enforce max:1
        if (in_array($validated['setting_key'], ['cod_fee_rate', 'cod_fee_vat_rate']) && $validated['setting_value'] > 1) {
            return back()->withErrors(['setting_value' => 'Rate values must be between 0 and 1.'])->withInput();
        }

        $validated['host_scope'] = $scope;

        // Check for duplicate (same key + same effective_date + same scope)
        $exists = FeeSetting::where('setting_key', $validated['setting_key'])
            ->where('host_scope', $scope)
            ->where('effective_date', $validated['effective_date'])
            ->exists();

        if ($exists) {
            return back()->withErrors(['effective_date' => 'A setting with this key and effective date already exists.'])->withInput();
        }

        FeeSetting::create($validated);
        OwnerPrivateController::bumpCacheVersion();   // ginagamit ng naka-cache na /owner/private payload ang fees

        return redirect()->route('fee-settings.index')->with('success', 'Fee setting created successfully.');
    }

    public function update(Request $request, FeeSetting $fee_setting)
    {
        $this->ownSetting($fee_setting);
        $validated = $request->validate([
            'setting_value'  => 'required|numeric|min:0',
            'effective_date' => 'required|date',
            'description'    => 'nullable|string|max:255',
        ]);

        // For rate-type settings, enforce max:1
        if (in_array($fee_setting->setting_key, ['cod_fee_rate', 'cod_fee_vat_rate']) && $validated['setting_value'] > 1) {
            return back()->withErrors(['setting_value' => 'Rate values must be between 0 and 1.'])->withInput();
        }

        // Check for duplicate (same key + same effective_date + same scope, excluding current)
        $exists = FeeSetting::where('setting_key', $fee_setting->setting_key)
            ->where('host_scope', $fee_setting->host_scope)
            ->where('effective_date', $validated['effective_date'])
            ->where('id', '!=', $fee_setting->id)
            ->exists();

        if ($exists) {
            return back()->withErrors(['effective_date' => 'A setting with this key and effective date already exists.'])->withInput();
        }

        $fee_setting->update($validated);
        OwnerPrivateController::bumpCacheVersion();

        return redirect()->route('fee-settings.index')->with('success', 'Fee setting updated successfully.');
    }

    public function destroy(FeeSetting $fee_setting)
    {
        $this->ownSetting($fee_setting);
        $fee_setting->delete();
        OwnerPrivateController::bumpCacheVersion();

        return redirect()->route('fee-settings.index')->with('success', 'Fee setting deleted successfully.');
    }

    /**
     * Spec 368d (slice C, item 3): 404 for a fee setting of another company (its host_scope, the company slug index()
     * lists). One company: nothing is checked, as today.
     */
    private function ownSetting(FeeSetting $setting): void
    {
        if (\App\Support\Company::single()) return;
        if ((string) $setting->host_scope !== \App\Support\Company::current()) abort(404);
    }
}
