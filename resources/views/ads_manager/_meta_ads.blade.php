{{-- Facebook (Meta Ads API): connect, Sync now, write mode. Walang token dito, kahit kailan.
     Compare with uploads is hidden: the API sync is the main source now. Its route, job and data stay so it can come back. --}}
<div class="border rounded p-4 space-y-4" id="meta-ads-card">
  <div class="flex items-center justify-between flex-wrap gap-2">
    <h2 class="font-semibold">Facebook (Meta Ads API)</h2>
    <a href="{{ route('ads_manager.meta.ad_accounts') }}" id="ad-accounts-link" class="text-sm text-blue-700 underline">Ad Accounts: balance, spend cap, payment</a>
    <span class="text-xs px-2 py-0.5 rounded {{ $meta['write_mode'] ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-700' }}">
      Write mode: {{ $meta['write_mode'] ? 'ON' : 'OFF (no writes)' }}
    </span>
  </div>

  @error('meta')
    <div class="rounded bg-red-100 text-red-800 px-3 py-2 text-sm">{{ $message }}</div>
  @enderror

  @if (!$meta['set_up'])
    <p class="text-sm text-gray-600">Meta app not set up yet. Kapag naka-set na ang app, dito magko-connect ng Facebook.@if ($meta['app']) Ilagay ang Meta app sa ibaba.@endif</p>
  @else
    {{-- Connect stays available: each Facebook account is added from its own browser profile with the same Likha login.
         Disconnect is on each of your own rows in the table below. --}}
    <div class="flex gap-2 flex-wrap items-center">
      <a href="{{ route('ads_manager.meta.connect') }}" id="meta-connect" class="bg-blue-600 hover:bg-blue-700 text-white text-sm px-3 py-1.5 rounded">{{ $meta['mine'] ? 'Connect another Facebook' : 'Connect Facebook' }}</a>
      @if ($meta['mine'])
        <span class="text-xs text-gray-500">Connects the Facebook account signed in on this browser. The same account again refreshes its row.</span>
      @endif
    </div>
  @endif

  {{-- Ang Meta app ng site (spec 281), CEO lang. Ang App Secret ay hindi kailanman ipinapakita: Set / Not set at Replace lang. --}}
  @if ($meta['app'])
    @php
      $app = $meta['app'];
      $appErrors = ['app_id', 'app_secret', 'config_id', 'meta_app'];
      $appOpen = !$meta['set_up'] || $errors->hasAny($appErrors) || session('meta_app_warning');
      $appSource = fn ($f) => ['saved' => 'saved here', 'env' => 'from the server file (.env)'][$app['sources'][$f] ?? ''] ?? 'none';
    @endphp
    <details id="meta-app-settings" class="border-t pt-3"{{ $appOpen ? ' open' : '' }}>
      <summary class="font-semibold text-sm cursor-pointer select-none">
        Meta app (CEO): {{ $app['app_id'] ? 'App ID ' . $app['app_id'] : 'not set' }}
        <span class="meta-app-caret inline-block transition-transform">▸</span>
      </summary>
      <style>#meta-app-settings[open] .meta-app-caret { transform: rotate(90deg); }</style>
      <div class="pt-2 space-y-3 text-sm">
        @if (session('meta_app_warning'))
          <div class="rounded bg-yellow-100 text-yellow-800 px-3 py-2">{{ session('meta_app_warning') }}</div>
        @endif
        @if ($errors->hasAny($appErrors))
          <div class="rounded bg-red-100 text-red-800 px-3 py-2">
            @foreach ($appErrors as $f)
              @foreach ($errors->get($f) as $m)<div>{{ $m }}</div>@endforeach
            @endforeach
          </div>
        @endif

        <p class="text-xs text-gray-500">Ilagay ang dalawang ito sa Meta app (developers.facebook.com): Facebook Login for Business → Settings, at App settings → Basic.</p>
        <div class="grid gap-2 sm:grid-cols-2">
          @foreach (['Redirect URI' => $app['redirect_uri'], 'App Domain' => $app['app_domain']] as $label => $val)
            <div class="text-xs min-w-0">{{ $label }}
              <div class="flex gap-2 items-center">
                <code class="font-mono border rounded p-1 bg-gray-50 break-all">{{ $val }}</code>
                <button type="button" data-copy="{{ $val }}" class="meta-app-copy bg-gray-200 hover:bg-gray-300 text-gray-800 text-xs px-2 py-1 rounded shrink-0">Copy</button>
              </div>
            </div>
          @endforeach
        </div>

        <form method="POST" action="{{ route('ads_manager.meta.app') }}" class="flex gap-3 flex-wrap items-end" autocomplete="off">
          @csrf
          <label class="text-xs">App ID
            <input type="text" name="app_id" value="{{ old('app_id', $app['app_id']) }}" inputmode="numeric" class="border rounded p-1 block w-48 font-mono">
            <span class="text-gray-500">{{ $appSource('app_id') }}</span>
          </label>
          <label class="text-xs">App Secret:
            @if ($app['secret_set'])
              <span class="px-1.5 rounded bg-green-100 text-green-800">Set</span>
            @else
              <span class="px-1.5 rounded bg-red-100 text-red-800">Not set</span>
            @endif
            <input type="password" name="app_secret" value="" placeholder="Replace: 32 hex characters" autocomplete="new-password" class="border rounded p-1 block w-64 font-mono">
            <span class="text-gray-500">{{ $app['secret_set'] ? 'Replace: iwanang blangko para hindi palitan' : 'Required' }} · {{ $appSource('app_secret') }}</span>
          </label>
          <label class="text-xs">Configuration ID (optional)
            <input type="text" name="config_id" value="{{ old('config_id', $app['config_id']) }}" inputmode="numeric" class="border rounded p-1 block w-48 font-mono">
            <span class="text-gray-500">{{ $appSource('config_id') }}</span>
          </label>
          <button class="bg-gray-800 hover:bg-gray-900 text-white text-sm px-3 py-1.5 rounded">Save Meta app</button>
        </form>
        <form method="POST" action="{{ route('ads_manager.meta.app.test') }}" class="flex gap-2 items-center flex-wrap">
          @csrf
          <button class="bg-indigo-600 hover:bg-indigo-700 text-white text-sm px-3 py-1.5 rounded" onclick="this.disabled=true;this.form.submit();">Test</button>
          <span class="text-xs text-gray-500">Sinusubok ang naka-save na App ID at App Secret (humihingi ng app token sa Facebook).</span>
        </form>
        @if ($app['connections'] > 0)
          <p class="text-xs text-yellow-800">Kapag pinalitan ang App ID, ang {{ $app['connections'] }} naka-connect na Facebook ay ginawa sa lumang app: kailangan nilang mag-Connect ulit. Hindi sila binubura.</p>
        @endif
      </div>
    </details>
    <script>
      document.querySelectorAll('#meta-app-settings .meta-app-copy').forEach(function (b) {
        b.addEventListener('click', function () {
          navigator.clipboard.writeText(b.dataset.copy).then(function () {
            b.textContent = 'Copied';
            setTimeout(function () { b.textContent = 'Copy'; }, 1500);
          });
        });
      });
    </script>
  @endif

  {{-- Mga naka-connect --}}
  <div class="overflow-auto">
    <table class="min-w-full text-sm">
      <thead class="bg-gray-50">
        <tr class="text-left">
          <th class="p-2">Person</th>
          <th class="p-2">Ad accounts</th>
          <th class="p-2">Last sync</th>
          <th class="p-2">Expires</th>
          <th class="p-2"></th>
        </tr>
      </thead>
      <tbody>
        @forelse ($meta['people'] as $p)
          <tr class="border-t align-top" data-connection="{{ $p['ref'] }}">
            <td class="p-2">{{ $p['likha_name'] }}<div class="text-xs text-gray-500">Facebook: {{ $p['fb_user_name'] ?? '—' }}</div></td>
            <td class="p-2 text-xs">
              @foreach ($p['ad_accounts'] ?? [] as $a)
                <div>{{ $a['name'] }} <span class="font-mono text-gray-500">{{ $a['id'] }}</span></div>
              @endforeach
            </td>
            <td class="p-2 text-xs font-mono">{{ !empty($p['last_sync_at']) ? \Carbon\Carbon::parse($p['last_sync_at'])->timezone('Asia/Manila')->format('M j, g:i A') : '—' }}</td>
            <td class="p-2 text-xs font-mono">{{ !empty($p['expires_at']) ? \Carbon\Carbon::createFromTimestamp($p['expires_at'])->timezone('Asia/Manila')->format('M j, Y') : '—' }}</td>
            <td class="p-2">
              @if ($p['reconnect'])
                @if ($p['mine'] && $meta['set_up'])
                  <a href="{{ route('ads_manager.meta.connect') }}" class="bg-red-600 hover:bg-red-700 text-white text-xs px-2 py-1 rounded">Reconnect</a>
                @else
                  <span class="bg-red-100 text-red-800 text-xs px-2 py-1 rounded">Reconnect</span>
                @endif
                <div class="text-xs text-red-700 mt-1">{{ ($p['status'] ?? 'ok') === 'expired' ? 'Token expired' : 'Expires within 7 days' }}</div>
                @if ($p['mine'] && $meta['set_up'])
                  <div class="text-xs text-gray-500 mt-1">Reconnect from the browser signed in as {{ $p['fb_user_name'] ?? 'this Facebook account' }}.</div>
                @endif
              @else
                <span class="text-xs text-green-700">OK</span>
              @endif
              @if ($p['mine'])
                <form method="POST" action="{{ route('ads_manager.meta.disconnect') }}" class="mt-1" onsubmit="return confirm(@js('Disconnect ' . ($p['fb_user_name'] ?? 'this Facebook') . '?'));">
                  @csrf
                  <input type="hidden" name="ref" value="{{ $p['ref'] }}">
                  <button class="bg-gray-200 hover:bg-gray-300 text-gray-800 text-xs px-2 py-1 rounded">Disconnect</button>
                </form>
              @endif
            </td>
          </tr>
        @empty
          <tr><td class="p-2 text-gray-500" colspan="5">Wala pang naka-connect na Facebook.</td></tr>
        @endforelse
      </tbody>
    </table>
  </div>

  {{-- Mga ad account na binabasa ng Sync (CEO, Marketing, Marketing - OIC ang pumipili) --}}
  @if ($meta['accounts'])
    {{-- Collapsed to one line (spec 246); open again after a save that came back with an error, so the error is seen. --}}
    @php
      $accountsChecked = count(array_filter($meta['accounts'], fn ($a) => !empty($a['selected'])));
      $accountsOpen = session('meta_accounts_error') || $errors->has('accounts') || $errors->has('accounts.*');
    @endphp
    <details id="meta-accounts-section" class="border-t pt-3"{{ $accountsOpen ? ' open' : '' }}>
    <summary class="font-semibold text-sm cursor-pointer select-none">
      Ad accounts to sync ({{ $accountsChecked }} of {{ count($meta['accounts']) }} checked)
      <span class="meta-accounts-caret inline-block transition-transform">▸</span>
    </summary>
    <style>#meta-accounts-section[open] .meta-accounts-caret { transform: rotate(90deg); }</style>
    <form method="POST" action="{{ route('ads_manager.meta.accounts') }}" class="pt-2 space-y-2" id="meta-accounts">
      @csrf
      @if ($errors->has('accounts') || $errors->has('accounts.*'))
        <div class="rounded bg-red-100 text-red-800 px-3 py-2 text-sm">{{ $errors->first('accounts') ?: $errors->first('accounts.*') }}</div>
      @endif
      <p class="text-xs text-gray-500">
        Sync now at ang schedule: ang may check lang.
        Ang bagong account ay naka-check na; ang inalisan ng check ay hindi na babalik.
      </p>
      <div class="divide-y border rounded">
        @foreach ($meta['accounts'] as $a)
          <label class="flex items-start gap-3 p-2 text-sm {{ $meta['can_choose_accounts'] ? 'cursor-pointer' : '' }}">
            <input type="checkbox" name="accounts[]" value="{{ $a['id'] }}" @checked($a['selected']) @disabled(!$meta['can_choose_accounts']) class="mt-1 h-5 w-5 shrink-0">
            <span class="min-w-0">
              <span class="font-medium break-words">{{ $a['name'] !== '' ? $a['name'] : 'Ad account' }}</span>
              <span class="font-mono text-xs text-gray-500 break-all">{{ $a['id'] }}</span>
              <span class="block text-xs text-gray-500 break-words">Facebook: {{ implode(', ', $a['who']) }}</span>
            </span>
          </label>
        @endforeach
      </div>
      @if ($meta['can_choose_accounts'])
        <button class="bg-gray-800 hover:bg-gray-900 text-white text-sm px-4 py-2 rounded">Save accounts</button>
      @else
        <p class="text-xs text-gray-500">CEO, Marketing at Marketing - OIC lang ang nakakapagpalit ng pili.</p>
      @endif
    </form>
    </details>
  @endif

  {{-- Sync now --}}
  <div class="flex gap-3 flex-wrap items-end">
    @if ($meta['write_mode'])
      <form method="POST" action="{{ route('ads_manager.meta.sync') }}">
        @csrf
        @if (!empty($meta['sync_block']))
          <button type="button" class="bg-green-600 text-white text-sm px-3 py-1.5 rounded opacity-50 cursor-not-allowed" id="meta-sync-now" disabled>Sync now</button>
        @else
          <button class="bg-green-600 hover:bg-green-700 text-white text-sm px-3 py-1.5 rounded" id="meta-sync-now" onclick="this.disabled=true;this.form.submit();">Sync now</button>
        @endif
      </form>
      @if (!empty($meta['sync_block']))
        <p class="text-xs text-gray-600 self-center" id="meta-sync-blocked">{{ $meta['sync_block']['reason'] }}</p>
      @endif
    @endif
  </div>

  {{-- The latest run, manual or scheduled. While it is queued or running the box asks the status route every 3 s and
       redraws itself, so nobody has to refresh the page to see it end. --}}
  @if (!empty($meta['last_run']))
    <div id="meta-sync-run-box">
      @include('ads_manager._meta_sync_run', ['run' => $meta['last_run']])
    </div>
    <script>
      (function () {
        const box = document.getElementById('meta-sync-run-box');
        if (!box) return;
        function next() {
          const run = box.querySelector('#meta-sync-run');
          if (!run || (run.dataset.state !== 'queued' && run.dataset.state !== 'running')) return;
          setTimeout(async function () {
            try {
              const res = await fetch(run.dataset.statusUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
              if (res.ok) {
                const j = await res.json();
                if (j && j.html) box.innerHTML = j.html;
              }
            } catch (e) { /* a missed poll is tried again on the next tick */ }
            next();
          }, 3000);
        }
        next();
      })();
    </script>
  @endif

  @if ($meta['is_ceo'])
    <form method="POST" action="{{ route('ads_manager.meta.write_mode') }}" class="flex gap-2 flex-wrap items-end text-sm border-t pt-3">
      @csrf
      <label class="text-xs">Write mode (CEO)
        <select name="write_mode" class="border rounded p-1 block">
          <option value="off" @selected(!$meta['write_mode'])>Off: no writes</option>
          <option value="on" @selected($meta['write_mode'])>On: schedule + Sync now write the report</option>
        </select>
      </label>
      <label class="text-xs">Schedule (Manila, H:i, comma)
        <input type="text" name="schedule" value="{{ implode(',', $meta['schedule']) }}" class="border rounded p-1 block w-48">
      </label>
      {{-- Spec 323: when set, it replaces the schedule times. --}}
      <label class="text-xs">Every N min from the last sync (15–1440, empty = the times)
        <input type="text" name="interval_minutes" value="{{ $meta['interval'] ?? '' }}" inputmode="numeric" class="border rounded p-1 block w-24">
      </label>
      <button class="bg-gray-800 hover:bg-gray-900 text-white text-sm px-3 py-1.5 rounded">Save</button>
    </form>
    @error('interval_minutes')
      <div class="rounded bg-red-100 text-red-800 px-3 py-2 text-sm" id="meta-interval-error">{{ $message }}</div>
    @enderror
  @endif
  {{-- The automatic sync as it runs now: every N minutes from the last sync (manual or scheduled), or the times. --}}
  @if ($meta['interval'])
    @php
      $nextText = $meta['write_mode'] && $meta['next_run'] ? ' · next ~' . $meta['next_run'] . ' Manila' : ' (when write mode is on)';
    @endphp
    <p class="text-xs text-gray-500" id="meta-sync-interval">Every {{ $meta['interval'] }} min from the last sync (Sync now or scheduled){{ $nextText }}.</p>
  @elseif (!$meta['is_ceo'])
    <p class="text-xs text-gray-500">Schedule (kapag naka-on ang write mode): {{ implode(', ', $meta['schedule']) }} Manila.</p>
  @endif

  {{-- Mga huling API run at event --}}
  @if ($meta['logs']->isNotEmpty())
    <details class="text-xs border-t pt-3">
      <summary class="cursor-pointer">API runs and changes (latest 20)</summary>
      <div class="overflow-auto">
        <table class="min-w-full mt-2">
          <tbody>
            @foreach ($meta['logs'] as $l)
              <tr class="border-t">
                <td class="p-1 font-mono">#{{ $l->id }}</td>
                <td class="p-1">{{ $l->original_name }}</td>
                <td class="p-1">{{ $l->type === 'ads_manager_api' ? strtoupper($l->status) . ' · +' . $l->inserted . ' / ~' . $l->updated . ' / skip ' . $l->skipped : '' }}</td>
                @php
                  // One line per account; runs before spec 288 joined them with "; ". More than 3 lines collapse.
                  $lines = preg_split('/\n|; (?=act_\d+:|No page name|Page not in your page list)/', (string) $l->error_message, -1, PREG_SPLIT_NO_EMPTY);
                @endphp
                <td class="p-1 text-red-700" data-log-errors>
                  @foreach (array_slice($lines, 0, 3) as $line)<div>{{ $line }}</div>@endforeach
                  @if (count($lines) > 3)
                    <details><summary class="cursor-pointer">{{ count($lines) - 3 }} more</summary>
                      @foreach (array_slice($lines, 3) as $line)<div>{{ $line }}</div>@endforeach
                    </details>
                  @endif
                  @if (!empty($meta['refused'][$l->id]))
                    @include('ads_manager._refused', ['ref' => $meta['refused'][$l->id]])
                  @endif
                </td>
                <td class="p-1">{{ $l->who }}</td>
                <td class="p-1 font-mono">{{ $l->created_at?->timezone('Asia/Manila')->format('M j, g:i A') }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    </details>
  @endif
</div>
