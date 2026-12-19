<x-layout>
  <x-slot name="title">Default page content</x-slot>
  <x-slot name="heading">Default page content</x-slot>

  {{-- Spec 437: the platform admins' defaults per business type. A page's own value always wins; a default fills only
       a field the page has no value for, from 00:00 Manila of its Effective from date. --}}
  <style>
    .d-wrap { display:flex; flex-direction:column; gap:16px; }
    .d-card { background:#fff; border:1px solid #e5e7eb; border-radius:12px; box-shadow:0 1px 2px rgba(0,0,0,0.04); }
    .d-head { padding:12px 16px; border-bottom:1px solid #f1f5f9; }
    .d-title { font-size:14px; font-weight:700; color:#0f172a; }
    .d-sub { font-size:12px; color:#64748b; margin-top:2px; }
    .d-tabs { display:flex; gap:6px; }
    .d-tab { padding:6px 14px; border-radius:999px; font-size:13px; font-weight:600; text-decoration:none; border:1px solid #e2e8f0; color:#334155; background:#fff; }
    .d-tab[aria-current] { background:#1d4ed8; border-color:#1d4ed8; color:#fff; }
    .d-table { width:100%; border-collapse:collapse; font-size:12.5px; table-layout:fixed; }
    .d-table th { background:#f8fafc; color:#475569; font-size:10.5px; font-weight:600; text-transform:uppercase; letter-spacing:0.04em; padding:8px 12px; text-align:left; border-bottom:2px solid #e2e8f0; }
    .d-table td { padding:9px 12px; border-bottom:1px solid #f1f5f9; vertical-align:top; overflow-wrap:anywhere; }
    .d-group td { background:#f8fafc; font-size:11px; font-weight:700; color:#334155; text-transform:uppercase; letter-spacing:0.04em; }
    .d-text { white-space:pre-line; color:#0f172a; max-height:7.5em; overflow:hidden; }
    .d-none { color:#94a3b8; }
    .d-pill { display:inline-block; padding:1px 8px; border-radius:999px; font-size:10.5px; font-weight:600; }
    .d-use { background:#dcfce7; color:#166534; } .d-later { background:#e0e7ff; color:#3730a3; }
    .d-btn { display:inline-flex; align-items:center; border:0; border-radius:6px; padding:5px 10px; font-size:12px; font-weight:600; cursor:pointer; text-decoration:none; }
    .d-ok { background:#16a34a; color:#fff; } .d-light { background:#f1f5f9; color:#334155; } .d-no { background:#fff; color:#b91c1c; border:1px solid #fecaca; }
    .d-acts { display:flex; flex-wrap:wrap; gap:6px; align-items:center; }
    .d-edit summary { list-style:none; } .d-edit summary::-webkit-details-marker { display:none; }
    .d-box { margin-top:8px; display:flex; flex-direction:column; gap:8px; padding:12px; border:1px solid #bfdbfe; background:#eff6ff; border-radius:8px; }
    .d-box textarea { width:100%; min-height:140px; border:1px solid #d1d5db; border-radius:6px; padding:8px; font-size:13px; font-family:inherit; resize:vertical; background:#fff; }
    .d-box label { font-size:12px; font-weight:600; color:#334155; display:flex; flex-direction:column; gap:4px; }
    .d-box input[type=date] { border:1px solid #d1d5db; border-radius:6px; padding:6px 8px; font-size:13px; max-width:200px; background:#fff; }
    .d-msg { padding:10px 14px; border-radius:8px; font-size:13px; } .d-msg-ok { background:#dcfce7; color:#166534; } .d-msg-err { background:#fee2e2; color:#991b1b; }
    .d-help { font-size:11px; color:#64748b; font-weight:400; }
    @media (max-width: 720px) {
      .d-table thead { display:none; } .d-table, .d-table tbody, .d-table tr, .d-table td { display:block; width:auto; }
      .d-table tr { padding:8px 0; border-bottom:1px solid #e2e8f0; } .d-table td { border:0; padding:4px 16px; }
      .d-table td[data-label]::before { content:attr(data-label); display:block; color:#64748b; font-size:10.5px; font-weight:600; text-transform:uppercase; }
    }
  </style>

  @php
    $groups = \App\Services\Chatbot\PageSettingsScreen::groups($type);
    $byGroup = collect($rows)->groupBy('group');
    $openField = session('default_field');
  @endphp

  <div class="d-wrap">
    @include('platform._menu', ['current' => 'page-defaults'])
    @if (session('success'))<div class="d-msg d-msg-ok" role="status">{{ session('success') }}</div>@endif

    <section class="d-card">
      <div class="d-head" style="display:flex;flex-wrap:wrap;gap:12px;align-items:center">
        <div style="flex:1;min-width:240px">
          <div class="d-title">Default page content by business type</div>
          <div class="d-sub">The same for every company. A page's own value always wins: a default only fills a field the page has no value for. It is used from 00:00 Manila time of its Effective from date. Pages are never changed. Today: {{ $today }}.</div>
        </div>
        <div class="d-tabs" role="tablist">
          @foreach ($types as $k => $label)
            <a class="d-tab" role="tab" href="{{ url('/platform/page-defaults?type=' . $k) }}" @if ($k === $type) aria-current="page" aria-selected="true" @else aria-selected="false" @endif data-type-tab="{{ $k }}">{{ $label }}</a>
          @endforeach
        </div>
      </div>
      <div class="d-sub" style="padding:8px 16px">{{ $types[$type] }} pages: {{ $set }} {{ $set === 1 ? 'field has' : 'fields have' }} a default in use; {{ $pending }} scheduled.</div>

      <table class="d-table">
        <thead><tr><th style="width:22%">Field</th><th style="width:36%">Default in use</th><th style="width:20%">Scheduled</th><th style="width:22%">Actions</th></tr></thead>
        <tbody>
        @foreach ($groups as $g => $gLabel)
          @continue(!isset($byGroup[$g]))
          <tr class="d-group"><td colspan="4">{{ $gLabel }}</td></tr>
          @foreach ($byGroup[$g] as $r)
            @php $use = $r['in_use']; $open = $openField === $r['key']; @endphp
            <tr id="f-{{ $r['key'] }}" data-field="{{ $r['key'] }}">
              <td data-label="Field"><div style="font-weight:600;color:#0f172a">{{ $r['label'] }}</div><div class="d-help">{{ $r['key'] }}</div></td>
              <td data-label="Default in use">
                @if ($use)
                  <span class="d-pill d-use">Since {{ $use['since'] }}</span>
                  <div class="d-text" style="margin-top:4px">{{ $use['value'] }}</div>
                @else
                  <span class="d-none">None: pages without their own value leave it empty.</span>
                @endif
              </td>
              <td data-label="Scheduled">
                @forelse ($r['scheduled'] as $s)
                  <div style="margin-bottom:6px"><span class="d-pill d-later">From {{ $s['from'] }}</span>
                    <form method="POST" action="{{ url('/platform/page-defaults/remove') }}" style="display:inline" onsubmit="return confirm('Cancel the default scheduled from {{ $s['from'] }}?');">@csrf
                      <input type="hidden" name="type" value="{{ $type }}"><input type="hidden" name="field" value="{{ $r['key'] }}"><input type="hidden" name="from" value="{{ $s['from'] }}">
                      <button class="d-btn d-light" type="submit" style="padding:2px 8px">Cancel</button></form>
                    <div class="d-text d-help" style="color:#334155">{{ \Illuminate\Support\Str::limit($s['value'], 160) }}</div></div>
                @empty
                  <span class="d-none">-</span>
                @endforelse
              </td>
              <td data-label="Actions">
                <details class="d-edit" @if ($open) open @endif>
                  <summary class="d-acts"><span class="d-btn d-ok" role="button">Edit</span>
                    <a class="d-btn d-light" href="{{ url('/platform/page-defaults/history?type=' . $type . '&field=' . $r['key']) }}">History</a></summary>
                  <form class="d-box" method="POST" action="{{ url('/platform/page-defaults') }}">@csrf
                    <input type="hidden" name="type" value="{{ $type }}"><input type="hidden" name="field" value="{{ $r['key'] }}">
                    <label>Default text<textarea name="value" maxlength="{{ $r['max'] }}" aria-label="Default of {{ $r['label'] }}">{{ $open ? old('value', $use['value'] ?? '') : ($use['value'] ?? '') }}</textarea>
                      @if ($r['hint'])<span class="d-help">{{ $r['hint'] }}</span>@endif</label>
                    <label>Effective from<input type="date" name="from" min="{{ $today }}" value="{{ $open ? old('from', $today) : $today }}" required>
                      <span class="d-help">Used from 00:00 Manila time of this day. A later date schedules it; until then the one in use stays.</span></label>
                    @if ($open && $errors->has('default'))<div class="d-msg d-msg-err" role="alert">{{ $errors->first('default') }}</div>@endif
                    <div class="d-acts"><button class="d-btn d-ok" type="submit">Save</button></div>
                  </form>
                </details>
                @if ($use)
                  <form method="POST" action="{{ url('/platform/page-defaults/remove') }}" style="margin-top:6px" onsubmit="return confirm('Stop using this default? Pages without their own value leave the field empty. A scheduled default still starts on its date.');">@csrf
                    <input type="hidden" name="type" value="{{ $type }}"><input type="hidden" name="field" value="{{ $r['key'] }}"><input type="hidden" name="from" value="{{ $use['since'] }}">
                    <button class="d-btn d-no" type="submit">Remove</button></form>
                @endif
              </td>
            </tr>
          @endforeach
        @endforeach
        </tbody>
      </table>
    </section>
    @if ($errors->has('default') && !collect($rows)->contains('key', $openField))<div class="d-msg d-msg-err" role="alert">{{ $errors->first('default') }}</div>@endif
  </div>
</x-layout>
