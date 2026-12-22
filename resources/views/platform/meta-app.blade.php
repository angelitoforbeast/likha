<x-layout>
  <x-slot name="title">Meta app</x-slot>
  <x-slot name="heading">Meta app</x-slot>

  {{-- Spec 454 part E: the server's own Meta app, for the platform admins. Secrets are never shown. --}}
  <style>
    .a-wrap { display:flex; flex-direction:column; gap:16px; }
    .a-card { background:#fff; border:1px solid #e5e7eb; border-radius:12px; }
    .a-head { padding:12px 16px; border-bottom:1px solid #f1f5f9; font-size:15px; font-weight:700; }
    .a-body { padding:12px 16px; display:flex; flex-direction:column; gap:12px; font-size:13px; }
    .a-row label { font-size:12px; font-weight:600; color:#334155; display:flex; flex-direction:column; gap:4px; max-width:520px; }
    .a-row input[type=text], .a-row input[type=password] { border:1px solid #d1d5db; border-radius:6px; padding:6px 8px; font-size:13px; }
    .a-src { font-size:11.5px; color:#64748b; font-weight:400; }
    .a-btn { display:inline-flex; border:0; border-radius:6px; padding:6px 12px; font-size:12.5px; font-weight:600; cursor:pointer; background:#2563eb; color:#fff; width:max-content; }
    .a-msg { padding:10px 14px; border-radius:8px; font-size:13px; } .a-ok { background:#dcfce7; color:#166534; } .a-err { background:#fee2e2; color:#991b1b; }
    .a-url { font-family:ui-monospace, Menlo, Consolas, monospace; font-size:12.5px; user-select:all; }
  </style>

  <div class="a-wrap">
    @include('platform._menu', ['current' => 'meta-app'])
    @if (session('success'))<div class="a-msg a-ok" role="status">{{ session('success') }}</div>@endif
    @if (session('error'))<div class="a-msg a-err" role="alert">{{ session('error') }}</div>@endif
    <div class="a-msg {{ $configured ? 'a-ok' : 'a-err' }}" data-configured="{{ $configured ? '1' : '0' }}">
      {{ $configured ? 'The Meta app is set up: pages can be connected on Meta pages.' : 'The Meta app is not set up (it needs an App ID and an App Secret). Nothing goes through Meta until it is.' }}
    </div>

    <section class="a-card">
      <div class="a-head">App values</div>
      <form method="POST" action="{{ url('/platform/meta-app') }}" class="a-body" autocomplete="off">
        @csrf
        @foreach ($fields as $f => $x)
          <div class="a-row" data-field="{{ $f }}">
            <label>{{ \App\Http\Controllers\PlatformMetaAppController::LABELS[$f] }}
              @if ($x['secret'])
                <input type="password" name="{{ $f }}" value="" placeholder="{{ $x['set'] ? $x['masked'] . ' (leave empty to keep)' : 'Not set' }}" autocomplete="new-password">
              @else
                <input type="text" name="{{ $f }}" value="{{ old($f, $x['value']) }}" @if ($f === 'graph_version') placeholder="{{ $version }}" @endif>
              @endif
              <span class="a-src">
                {{ ['saved' => 'Saved here', 'env' => 'From the server file (.env)'][$x['source']] ?? 'Not set' }}
                @if ($x['source'] === 'saved')
                  · <label style="display:inline;font-weight:400"><input type="checkbox" name="forget[]" value="{{ $f }}"> use the server file instead</label>
                @endif
              </span>
            </label>
          </div>
        @endforeach
        <button class="a-btn" type="submit">Save</button>
      </form>
    </section>

    <section class="a-card">
      <div class="a-head">Addresses for the Meta app</div>
      <div class="a-body">
        @foreach ($urls as $label => $u)
          <div><div class="a-src">{{ $label }}</div><div class="a-url">{{ $u }}</div></div>
        @endforeach
        <div><div class="a-src">Valid OAuth redirect URIs (Facebook Login for Business)</div>
          @foreach ($redirects as $u)<div class="a-url">{{ $u }}</div>@endforeach
        </div>
        <div class="a-src">Webhook fields: messages, messaging_postbacks, messaging_optins, messaging_referrals, message_echoes, message_deliveries, message_reads, feed. Permissions: pages_show_list, pages_messaging, pages_manage_metadata, pages_read_engagement, pages_manage_engagement, business_management.</div>
      </div>
    </section>
  </div>
</x-layout>
