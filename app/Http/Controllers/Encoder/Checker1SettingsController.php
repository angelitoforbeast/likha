<?php

namespace App\Http\Controllers\Encoder;

use App\Http\Controllers\Controller;
use App\Services\AstraEncoder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * GLOBAL settings for /encoder/checker_1/idle-summary.
 *
 * Currently manages:
 *   - Idle-classification thresholds (work / idle / long-break in seconds)
 *   - Default shift window (start / end, HH:MM in PH time)
 *
 * Storage: app_settings table
 *   - key = 'encoder_checker_1_idle_thresholds' → JSON {"work": 300, "idle": 1800, "long": 7200}
 *   - key = 'encoder_checker_1_shift_times'      → JSON {"start": "09:00", "end": "18:00"}
 *
 * No role gate yet — open to anyone who can hit the route. Add ->middleware()
 * later when tested.
 */
class Checker1SettingsController extends Controller
{
    public const KEY_THRESHOLDS = 'encoder_checker_1_idle_thresholds';
    public const KEY_SHIFT      = 'encoder_checker_1_shift_times';

    public const DEFAULTS = [
        'work' => 300,   // 5 min — gaps ≤ this = working/searching
        'idle' => 1800,  // 30 min — gaps ≤ this = idle break
        'long' => 7200,  // 2 hrs — gaps ≤ this = long break (otherwise = away)
    ];

    public const SHIFT_DEFAULTS = [
        'start' => '09:00',  // 9 AM PH
        'end'   => '18:00',  // 6 PM PH
    ];

    public function index()
    {
        return view('encoder.checker_1.settings', [
            'thresholds'    => self::loadThresholds(),
            'defaults'      => self::DEFAULTS,
            'shift'         => self::loadShift(),
            'shiftDefaults' => self::SHIFT_DEFAULTS,
            'saved'         => session('settings_saved', false),
            // ✨ Astra engine API key (CEO lang ang makakakita/makakapagpalit; hindi ipinapakita ang buong key)
            'isCeo'         => self::isCeo(),
            'astraKey'      => self::isCeo() ? AstraEncoder::apiKeyInfo() : null,
            'astraEngine'   => AstraEncoder::engineSettings(),
            'astraModels'   => AstraEncoder::MODELS,
            'astraEfforts'  => AstraEncoder::EFFORTS,
            'astraAddressRules' => self::isCeo() ? AstraEncoder::addressRulesMode() : null,
            'astraWebProceed'   => self::isCeo() ? AstraEncoder::webBarangayProceed() : null,
            // 🌙 Night run settings — CEO lang
            'night'         => self::isCeo() ? \App\Support\NightRunSettings::read() : null,
        ]);
    }

    /** CEO check — same pattern as MacroCheckerController::isCeo(). */
    private static function isCeo(): bool
    {
        $role = preg_replace('/\s+/u', ' ', trim((string) (Auth::user()?->employeeProfile?->role ?? '')));
        return \App\Support\AccountRoles::isCeoOrOwner($role);
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            // Thresholds (seconds)
            'work'        => 'required|integer|min:30|max:3600',
            'idle'        => 'required|integer|min:60|max:14400',
            'long'        => 'required|integer|min:300|max:43200',
            // Shift window (HH:MM 24-hr PH)
            'shift_start' => 'required|date_format:H:i',
            'shift_end'   => 'required|date_format:H:i',
        ]);

        if ($validated['work'] >= $validated['idle']) {
            return back()->withInput()->withErrors(['work' => 'Working threshold must be less than Idle threshold.']);
        }
        if ($validated['idle'] >= $validated['long']) {
            return back()->withInput()->withErrors(['idle' => 'Idle threshold must be less than Long break threshold.']);
        }
        if ($validated['shift_start'] >= $validated['shift_end']) {
            return back()->withInput()->withErrors(['shift_start' => 'Shift start time must be earlier than shift end time.']);
        }

        self::saveThresholds([
            'work' => $validated['work'],
            'idle' => $validated['idle'],
            'long' => $validated['long'],
        ]);
        self::saveShift([
            'start' => $validated['shift_start'],
            'end'   => $validated['shift_end'],
        ]);

        // ✨ Astra model + reasoning effort — CEO lang; '' = default mula sa config/.env
        if (self::isCeo() && ($request->has('astra_model') || $request->has('astra_effort'))) {
            AstraEncoder::storeEngineSettings((string) $request->input('astra_model', ''), (string) $request->input('astra_effort', ''));
        }

        // ✨ Astra address rules switch — CEO lang. Ang pagpipiliang walang napili ay hindi ipinapadala ng browser, kaya ang
        // hidden marker ang patunay na nasa form talaga ang switch: ang lumang page o direktang post na walang marker ay
        // hindi dapat makapag-off o makapag-on ng rules.
        // Tatlo ang pagpipilian (0 / 1 / 2). Ang walang ipinadala ay `0`, gaya ng dating checkbox na walang tsek; ang ibang
        // value ay hindi isinusulat at hindi rin nagpapatay ng rules. Ang pangalawang setting ay ginagalaw lang kapag
        // ipinadala ito at isa ito sa apat na salita nito.
        if (self::isCeo() && $request->has('astra_address_rules_present')) {
            $mode = $request->input('astra_address_rules') ?? '0';
            if (is_string($mode) && in_array($mode, ['0', '1', '2'], true)) AstraEncoder::storeAddressRulesMode($mode);

            $webProceed = $request->input('astra_web_barangay_proceed');
            if (is_string($webProceed) && in_array($webProceed, AstraEncoder::WEB_PROCEED_VALUES, true)) AstraEncoder::storeWebBarangayProceed($webProceed);
        }

        // ✨ Astra API key — CEO lang; blangko = walang babaguhin; 'clear' = burahin (babalik sa .env)
        if (self::isCeo()) {
            if ($request->boolean('astra_api_key_clear')) {
                AstraEncoder::storeApiKey(null);
            } else {
                $newKey = trim((string) $request->input('astra_api_key', ''));
                if ($newKey !== '') {
                    if (strlen($newKey) < 20 || preg_match('/\s/', $newKey)) {
                        return back()->withInput($request->except('astra_api_key'))->withErrors(['astra_api_key' => 'Mukhang hindi valid ang API key (masyadong maikli o may space).']);
                    }
                    AstraEncoder::storeApiKey($newKey);
                }
            }
        }

        return redirect()
            ->route('encoder.checker1.settings')
            ->with('settings_saved', true);
    }

    /**
     * Read saved thresholds. Falls back to DEFAULTS for any missing key.
     */
    public static function loadThresholds(): array
    {
        return self::readJsonOrDefault(self::KEY_THRESHOLDS, self::DEFAULTS, ['work', 'idle', 'long']);
    }

    /** Back-compat alias — Checker1IdleSummaryController calls ::load(). */
    public static function load(): array
    {
        return self::loadThresholds();
    }

    public static function loadShift(): array
    {
        return self::readJsonOrDefault(self::KEY_SHIFT, self::SHIFT_DEFAULTS, ['start', 'end']);
    }

    /**
     * Generic read-or-default helper. Returns DEFAULTS if row missing /
     * invalid JSON / missing keys, with per-key fallback so partial saves
     * still work.
     */
    private static function readJsonOrDefault(string $key, array $defaults, array $fields): array
    {
        $out = $defaults;
        $row = DB::table('app_settings')->where('key', \App\Support\CompanySetting::readKey($key))->first(['value']);
        if (!$row || !$row->value) return $out;
        $decoded = json_decode($row->value, true);
        if (!is_array($decoded)) return $out;
        foreach ($fields as $f) {
            if (isset($decoded[$f])) $out[$f] = $decoded[$f];
        }
        return $out;
    }

    private static function saveThresholds(array $thresholds): void
    {
        self::upsert(self::KEY_THRESHOLDS, [
            'work' => (int) $thresholds['work'],
            'idle' => (int) $thresholds['idle'],
            'long' => (int) $thresholds['long'],
        ]);
    }

    private static function saveShift(array $shift): void
    {
        self::upsert(self::KEY_SHIFT, [
            'start' => (string) $shift['start'],
            'end'   => (string) $shift['end'],
        ]);
    }

    private static function upsert(string $key, array $payload): void
    {
        DB::table('app_settings')->updateOrInsert(
            ['key' => \App\Support\CompanySetting::writeKey($key)],
            ['value' => json_encode($payload), 'updated_at' => now(), 'created_at' => now()]
        );
    }
}
