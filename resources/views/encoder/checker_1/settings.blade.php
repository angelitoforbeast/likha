<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <title>Checker 1 – Settings</title>
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <script src="https://cdn.tailwindcss.com"></script>
  <style>
    body { background:#f3f4f6; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif; }
    .swatch { display:inline-block; width:14px; height:14px; border-radius:3px; vertical-align:middle; margin-right:6px; }
  </style>
</head>
<body class="text-gray-900">

  <nav class="bg-white border-b sticky top-0 z-50">
    <div class="max-w-4xl mx-auto px-4">
      <div class="h-14 flex items-center justify-between">
        <div class="font-semibold text-lg">Checker 1 – Settings</div>
        <a href="{{ route('encoder.checker1.idle-summary') }}" class="text-sm text-blue-600 hover:underline">
          ← Back to Idle Summary
        </a>
      </div>
    </div>
  </nav>

  <main class="max-w-3xl mx-auto px-4 py-6 space-y-4">

    @if($saved)
      <div class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-3 text-sm">
        ✓ Settings saved. Refresh the Idle Summary page to apply.
      </div>
    @endif

    @if($errors->any())
      <div class="bg-red-50 border border-red-200 text-red-800 rounded-lg p-3 text-sm">
        @foreach($errors->all() as $err)
          <div>• {{ $err }}</div>
        @endforeach
      </div>
    @endif

    <form method="POST" action="{{ route('encoder.checker1.settings.update') }}" class="space-y-4">
      @csrf

      {{-- Shift window --}}
      <section class="bg-white rounded-xl shadow p-5">
        <div class="font-semibold text-lg mb-1">🕐 Shift Window</div>
        <p class="text-sm text-gray-500 mb-4">
          Default working hours (PH time). Encoders' status-log activity outside this window will be flagged separately in the Idle Summary.
        </p>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label for="shift_start" class="block text-sm font-semibold mb-1">Shift start</label>
            <input type="time" id="shift_start" name="shift_start" required
                   value="{{ old('shift_start', $shift['start']) }}"
                   class="border rounded px-3 py-2 w-full text-sm font-mono">
            <p class="text-xs text-gray-500 mt-1">Default: 09:00 (9 AM)</p>
          </div>
          <div>
            <label for="shift_end" class="block text-sm font-semibold mb-1">Shift end</label>
            <input type="time" id="shift_end" name="shift_end" required
                   value="{{ old('shift_end', $shift['end']) }}"
                   class="border rounded px-3 py-2 w-full text-sm font-mono">
            <p class="text-xs text-gray-500 mt-1">Default: 18:00 (6 PM)</p>
          </div>
        </div>
      </section>

      {{-- Idle thresholds --}}
      <section class="bg-white rounded-xl shadow p-5">
        <div class="font-semibold text-lg mb-1">⚙ Activity Thresholds</div>
        <p class="text-sm text-gray-500 mb-5">
          These values determine how inter-edit gaps in <code class="bg-gray-100 px-1 py-0.5 rounded text-xs">status_logs</code> are
          classified into <strong>Working / Idle / Long break / Away</strong> buckets.
        </p>

        <div class="space-y-5">
          <div>
            <label for="work" class="block text-sm font-semibold mb-1">
              <span class="swatch" style="background:#22c55e;"></span>Working threshold (≤)
            </label>
            <div class="flex items-center gap-3">
              <input type="number" id="work" name="work" min="30" max="3600" step="10"
                     value="{{ old('work', $thresholds['work']) }}"
                     class="border rounded px-3 py-2 w-32 text-sm font-mono" required>
              <span class="text-sm text-gray-500">seconds</span>
              <span class="text-xs text-gray-400" id="work_help"></span>
            </div>
            <p class="text-xs text-gray-500 mt-1">
              Gaps shorter than this = active work (typing, searching addresses, looking up info). Default: 300 (5 min).
            </p>
          </div>

          <div>
            <label for="idle" class="block text-sm font-semibold mb-1">
              <span class="swatch" style="background:#f59e0b;"></span>Idle break threshold (≤)
            </label>
            <div class="flex items-center gap-3">
              <input type="number" id="idle" name="idle" min="60" max="14400" step="60"
                     value="{{ old('idle', $thresholds['idle']) }}"
                     class="border rounded px-3 py-2 w-32 text-sm font-mono" required>
              <span class="text-sm text-gray-500">seconds</span>
              <span class="text-xs text-gray-400" id="idle_help"></span>
            </div>
            <p class="text-xs text-gray-500 mt-1">
              Gaps in (working, this] = idle break (bathroom, snack, phone). Default: 1800 (30 min).
            </p>
          </div>

          <div>
            <label for="long" class="block text-sm font-semibold mb-1">
              <span class="swatch" style="background:#ef4444;"></span>Long break threshold (≤)
            </label>
            <div class="flex items-center gap-3">
              <input type="number" id="long" name="long" min="300" max="43200" step="60"
                     value="{{ old('long', $thresholds['long']) }}"
                     class="border rounded px-3 py-2 w-32 text-sm font-mono" required>
              <span class="text-sm text-gray-500">seconds</span>
              <span class="text-xs text-gray-400" id="long_help"></span>
            </div>
            <p class="text-xs text-gray-500 mt-1">
              Gaps in (idle, this] = long break (lunch, smoking). Anything longer is classified as "away" and excluded from totals. Default: 7200 (2 hrs).
            </p>
          </div>
        </div>
      </section>

      {{-- ✨ Astra engine API key (CEO lang) --}}
      @if(!empty($isCeo))
      <section class="bg-white rounded-xl shadow p-5">
        <div class="font-semibold text-lg mb-1">✨ Astra engine — OpenAI API key</div>
        <p class="text-sm text-gray-500 mb-3">
          Hiwalay na key para sa <strong>✨ Astra Fix / Astra Check</strong> sa checker_1 (para hiwalay ang billing).
          Naka-encrypt sa database. Kung walang naka-save dito, gagamitin ang <code class="bg-gray-100 px-1 rounded text-xs">ASTRA_ENCODER_API_KEY</code>
          o <code class="bg-gray-100 px-1 rounded text-xs">OPENAI_API_KEY</code> sa .env.
        </p>
        <div class="text-sm mb-3">
          Kasalukuyang gamit:
          @php $src = $astraKey['source'] ?? 'wala'; @endphp
          <span class="inline-block rounded px-2 py-0.5 text-xs font-semibold {{ $src === 'settings' ? 'bg-emerald-100 text-emerald-800' : ($src === 'wala' ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-700') }}">
            {{ ['settings' => 'Settings (database)', 'company' => 'Company settings', 'env_astra' => '.env ASTRA_ENCODER_API_KEY', 'env_openai' => '.env OPENAI_API_KEY (shared)', 'wala' => 'WALANG KEY'][$src] ?? $src }}
          </span>
          @if(!empty($astraKey['masked'])) <span class="font-mono text-gray-600 ml-1">{{ $astraKey['masked'] }}</span> @endif
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
          <div>
            <label for="astra_model" class="block text-sm font-semibold mb-1">AI model</label>
            <select id="astra_model" name="astra_model" class="border rounded px-3 py-2 w-full text-sm font-mono">
              <option value="" @selected(($astraEngine['model_source'] ?? '') !== 'settings')>default sa config ({{ $astraEngine['config_model'] ?? 'gpt-6-astra' }})</option>
              @foreach($astraModels as $m)
                <option value="{{ $m }}" @selected(($astraEngine['model_source'] ?? '') === 'settings' && ($astraEngine['model'] ?? '') === $m)>{{ $m }}</option>
              @endforeach
            </select>
            <p class="text-xs text-gray-500 mt-1">Ginagamit ngayon: <b>{{ $astraEngine['model'] ?? '' }}</b> ({{ ($astraEngine['model_source'] ?? '') === 'settings' ? 'settings' : 'config/.env' }})</p>
          </div>
          <div>
            <label for="astra_effort" class="block text-sm font-semibold mb-1">Reasoning effort</label>
            <select id="astra_effort" name="astra_effort" class="border rounded px-3 py-2 w-full text-sm font-mono">
              <option value="" @selected(($astraEngine['effort_source'] ?? '') !== 'settings')>default sa config ({{ $astraEngine['config_effort'] ?? 'high' }})</option>
              @foreach($astraEfforts as $e)
                <option value="{{ $e }}" @selected(($astraEngine['effort_source'] ?? '') === 'settings' && ($astraEngine['effort'] ?? '') === $e)>{{ $e }}</option>
              @endforeach
            </select>
            <p class="text-xs text-gray-500 mt-1">Ginagamit ngayon: <b>{{ $astraEngine['effort'] ?? '' }}</b> ({{ ($astraEngine['effort_source'] ?? '') === 'settings' ? 'settings' : 'config/.env' }})</p>
          </div>
        </div>
        <p class="text-xs text-gray-500 mb-4">
          Tantiya kada row (gpt-6-astra): <b>medium</b> ≈ ₱6–10 · <b>high</b> ≈ ₱8–12 (default, sapat sa test) · <b>xhigh</b> ≈ ₱25–45 · <b>max</b> mas mahal pa.
          Mas mura ang gpt-5.x pero mas madalas magkamali sa mahihirap na address. Agad na gagamitin sa susunod na Astra Fix / Astra Check.
        </p>
        <label for="astra_api_key" class="block text-sm font-semibold mb-1">Bagong key</label>
        <input type="password" id="astra_api_key" name="astra_api_key" autocomplete="new-password"
               placeholder="sk-…  (iwan blangko = walang babaguhin)"
               class="border rounded px-3 py-2 w-full text-sm font-mono">
        <label class="flex items-center gap-2 mt-2 text-sm text-gray-700">
          <input type="checkbox" name="astra_api_key_clear" value="1">
          Burahin ang naka-save na key (babalik sa .env)
        </label>
        <p class="text-xs text-gray-500 mt-2">Agad na gagamitin sa susunod na Astra Fix / Astra Check — walang restart o cache clear na kailangan.</p>
        {{-- Ang hidden marker ang nagsasabi sa server na nasa form ang switch (ang pagpipiliang walang napili ay hindi ipinapadala). --}}
        <input type="hidden" name="astra_address_rules_present" value="1">
        <fieldset class="mt-4">
          <legend class="block text-sm font-semibold mb-1">Astra address rules</legend>
          <label for="astra_address_rules" class="flex items-center gap-2 text-sm text-gray-700">
            <input type="radio" id="astra_address_rules" name="astra_address_rules" value="1" aria-describedby="astra_address_rules_help_1" @checked(($astraAddressRules ?? '0') === '1')>
            New address rules for Astra (match like the classic checker)
          </label>
          <p id="astra_address_rules_help_1" class="text-xs text-gray-500 mt-1 mb-2">The program maps Astra's form to the J&amp;T list and checks the barangay against the customer's own words.</p>
          <label for="astra_address_rules_2" class="flex items-center gap-2 text-sm text-gray-700">
            <input type="radio" id="astra_address_rules_2" name="astra_address_rules" value="2" aria-describedby="astra_address_rules_help_2" @checked(($astraAddressRules ?? '0') === '2')>
            New address rules + web search first
          </label>
          <p id="astra_address_rules_help_2" class="text-xs text-gray-500 mt-1 mb-2">The same rules, and Astra must search the web for the barangay first. A barangay found only on the web is written for a person to confirm.</p>
          <label for="astra_address_rules_0" class="flex items-center gap-2 text-sm text-gray-700">
            <input type="radio" id="astra_address_rules_0" name="astra_address_rules" value="0" aria-describedby="astra_address_rules_help" @checked(!in_array($astraAddressRules ?? '0', ['1', '2'], true))>
            Off
          </label>
          <p id="astra_address_rules_help" class="text-xs text-gray-500 mt-1">Off: Astra works as before. Turn on after reading the replay numbers.</p>
        </fieldset>
        <label for="astra_web_barangay_proceed" class="block text-sm font-semibold mt-4 mb-1">Barangay found on the web may PROCEED</label>
        <select id="astra_web_barangay_proceed" name="astra_web_barangay_proceed" aria-describedby="astra_web_barangay_proceed_help" class="border rounded px-3 py-2 w-full text-sm">
          @foreach(['0' => 'Never: a person confirms it (default)', 'official' => 'Only from an official list or page', 'several' => 'From an official page, or two or more sources that agree', 'single' => 'From any source, even a single one'] as $value => $text)
            <option value="{{ $value }}" @selected(($astraWebProceed ?? '0') === (string) $value)>{{ $text }}</option>
          @endforeach
        </select>
        <p id="astra_web_barangay_proceed_help" class="text-xs text-gray-500 mt-1">Used only with "New address rules + web search first", and only when everything else on the row passes.</p>
      </section>
      @endif

      {{-- Save bar --}}
      <div class="flex items-center gap-2">
        <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white font-semibold rounded px-4 py-2 text-sm">
          💾 Save All Settings
        </button>
        <button type="button"
                onclick="document.getElementById('shift_start').value='{{ $shiftDefaults['start'] }}';
                         document.getElementById('shift_end').value='{{ $shiftDefaults['end'] }}';
                         document.getElementById('work').value={{ $defaults['work'] }};
                         document.getElementById('idle').value={{ $defaults['idle'] }};
                         document.getElementById('long').value={{ $defaults['long'] }};
                         updateHelpers();"
                class="border hover:bg-gray-50 rounded px-4 py-2 text-sm">
          Reset all to defaults
        </button>
      </div>
    </form>

    {{-- 🌙 Night run — CEO lang; hiwalay na form, hindi nested sa taas --}}
    @if(!empty($night))
    <form method="POST" action="{{ route('night_run.settings') }}" class="bg-white rounded-xl shadow p-5 space-y-4">
      @csrf
      <div>
        <div class="font-semibold text-lg mb-1">🌙 Night run</div>
        <p class="text-sm text-gray-500">Times are Philippine time. Rows not started by the stop time are left for a person.</p>
      </div>

      {{-- May old input ang form na ito kapag isa sa mga oras niya ay nasa old(): ang wala sa old = naka-uncheck. --}}
      @php $nightSubmitted = old('night_import_time_1') !== null; @endphp

      @if(session('night_settings_saved'))
        <div class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-3 text-sm" role="status">Night run settings saved.</div>
      @endif

      {{-- Sariling error bag (`night`): hindi lalabas sa listahan sa taas ng page. --}}
      @if($errors->night->any())
        <div class="bg-red-50 border border-red-200 text-red-800 rounded-lg p-3 text-sm" role="alert">
          @foreach($errors->night->all() as $err)
            <div>• {{ $err }}</div>
          @endforeach
        </div>
      @endif

      <div class="space-y-3">
        @foreach([
          'night_macro_import_enabled' => ['Night macro import', 'Imports the macro sheets every night.'],
          'night_likha_import_enabled' => ['Night Likha import', 'Imports the Likha order sheets every night.'],
          'night_astra_enabled'        => ['Night Astra', 'Astra checks the blank orders of the day before.'],
        ] as $field => [$label, $help])
          <div>
            <label class="flex items-center gap-2 text-sm font-semibold">
              <input type="checkbox" name="{{ $field }}" value="1" @checked($nightSubmitted ? (bool) old($field) : $night[$field])>
              {{ $label }}
            </label>
            <p class="text-xs text-gray-500 mt-1 ml-6">{{ $help }}</p>
          </div>
        @endforeach
      </div>

      <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        @foreach([
          'night_import_time_1'   => ['Import time 1', 'The first import of the night.'],
          'night_import_time_2'   => ['Import time 2', 'The second import; must be later than time 1.'],
          'night_astra_time'      => ['Astra time', 'When Astra starts; must be earlier than the stop time.'],
          'night_astra_stop_time' => ['Astra stop time', 'Rows not started by the stop time are left for a person.'],
        ] as $field => [$label, $help])
          <div>
            <label for="{{ $field }}" class="block text-sm font-semibold mb-1">{{ $label }}</label>
            <input type="time" id="{{ $field }}" name="{{ $field }}" required value="{{ old($field, $night[$field]) }}"
                   class="border rounded px-3 py-2 w-full text-sm font-mono">
            <p class="text-xs text-gray-500 mt-1">{{ $help }}</p>
          </div>
        @endforeach
        <div>
          <label for="night_astra_max_rows" class="block text-sm font-semibold mb-1">Max rows per night</label>
          <input type="number" id="night_astra_max_rows" name="night_astra_max_rows" required min="1" max="20000" step="1"
                 value="{{ old('night_astra_max_rows', $night['night_astra_max_rows']) }}"
                 class="border rounded px-3 py-2 w-full text-sm font-mono">
          <p class="text-xs text-gray-500 mt-1">A safety limit, 1 to 20000. Orders past it are left for a person.</p>
        </div>
      </div>

      <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white font-semibold rounded px-4 py-2 text-sm">
        Save night run settings
      </button>
    </form>
    @endif

    <section class="bg-white rounded-xl shadow p-5">
      <div class="font-semibold mb-2">📊 Quick reference: seconds → human</div>
      <table class="text-sm">
        <tbody class="divide-y">
          <tr><td class="py-1 pr-6 font-mono">60</td><td class="text-gray-600">1 minute</td></tr>
          <tr><td class="py-1 pr-6 font-mono">180</td><td class="text-gray-600">3 minutes</td></tr>
          <tr><td class="py-1 pr-6 font-mono">300</td><td class="text-gray-600">5 minutes (default Working)</td></tr>
          <tr><td class="py-1 pr-6 font-mono">600</td><td class="text-gray-600">10 minutes</td></tr>
          <tr><td class="py-1 pr-6 font-mono">900</td><td class="text-gray-600">15 minutes</td></tr>
          <tr><td class="py-1 pr-6 font-mono">1800</td><td class="text-gray-600">30 minutes (default Idle)</td></tr>
          <tr><td class="py-1 pr-6 font-mono">3600</td><td class="text-gray-600">1 hour</td></tr>
          <tr><td class="py-1 pr-6 font-mono">5400</td><td class="text-gray-600">1.5 hours</td></tr>
          <tr><td class="py-1 pr-6 font-mono">7200</td><td class="text-gray-600">2 hours (default Long)</td></tr>
          <tr><td class="py-1 pr-6 font-mono">10800</td><td class="text-gray-600">3 hours</td></tr>
          <tr><td class="py-1 pr-6 font-mono">14400</td><td class="text-gray-600">4 hours</td></tr>
        </tbody>
      </table>
    </section>
  </main>

  <script>
    function fmtSec(s) {
      s = Number(s) || 0;
      if (s < 60) return s + 's';
      if (s < 3600) {
        const m = Math.floor(s/60), sec = s % 60;
        return m + 'm' + (sec ? ' ' + sec + 's' : '');
      }
      const h = Math.floor(s/3600), m = Math.round((s%3600)/60);
      return h + 'h' + (m ? ' ' + m + 'm' : '');
    }
    function updateHelpers() {
      ['work', 'idle', 'long'].forEach(id => {
        const v = document.getElementById(id).value;
        document.getElementById(id + '_help').textContent = '= ' + fmtSec(v);
      });
    }
    ['work', 'idle', 'long'].forEach(id => {
      document.getElementById(id).addEventListener('input', updateHelpers);
    });
    updateHelpers();
  </script>
</body>
</html>
