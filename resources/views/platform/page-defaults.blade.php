<x-layout>
  <x-slot name="title">Default flow</x-slot>
  <x-slot name="heading">Default flow</x-slot>

  {{-- Spec 441: the platform admins' default flow per business type. Amendment 441-4: a NEW page added on or after
       the Effective from date (00:00 Manila) is linked to the default flow of its type; existing pages are not changed. --}}
  <style>
    .d-wrap { display:flex; flex-direction:column; gap:16px; }
    .d-card { background:#fff; border:1px solid #e5e7eb; border-radius:12px; box-shadow:0 1px 2px rgba(0,0,0,0.04); }
    .d-head { padding:12px 16px; border-bottom:1px solid #f1f5f9; display:flex; flex-wrap:wrap; gap:8px; align-items:center; }
    .d-title { font-size:15px; font-weight:700; color:#0f172a; }
    .d-sub { font-size:12px; color:#64748b; margin-top:2px; }
    .d-body { padding:12px 16px; display:flex; flex-direction:column; gap:12px; font-size:13px; }
    .d-none { color:#94a3b8; }
    .d-pill { display:inline-block; padding:1px 8px; border-radius:999px; font-size:11px; font-weight:600; }
    .d-use { background:#dcfce7; color:#166534; } .d-later { background:#e0e7ff; color:#3730a3; }
    .d-btn { display:inline-flex; align-items:center; border:0; border-radius:6px; padding:6px 12px; font-size:12.5px; font-weight:600; cursor:pointer; text-decoration:none; }
    .d-ok { background:#16a34a; color:#fff; } .d-light { background:#f1f5f9; color:#334155; } .d-no { background:#fff; color:#b91c1c; border:1px solid #fecaca; }
    .d-acts { display:flex; flex-wrap:wrap; gap:8px; align-items:center; }
    .d-form { display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end; padding:12px; border:1px solid #bfdbfe; background:#eff6ff; border-radius:8px; }
    .d-form label { font-size:12px; font-weight:600; color:#334155; display:flex; flex-direction:column; gap:4px; }
    .d-form select, .d-form input[type=date] { border:1px solid #d1d5db; border-radius:6px; padding:6px 8px; font-size:13px; background:#fff; min-width:200px; }
    .d-msg { padding:10px 14px; border-radius:8px; font-size:13px; } .d-msg-ok { background:#dcfce7; color:#166534; } .d-msg-err { background:#fee2e2; color:#991b1b; } .d-msg-warn { background:#fef3c7; color:#92400e; }
    .d-help { font-size:11.5px; color:#64748b; font-weight:400; }
  </style>

  @php $openType = session('default_type'); @endphp

  <div class="d-wrap">
    @include('platform._menu', ['current' => 'page-defaults'])
    @if (session('success'))<div class="d-msg d-msg-ok" role="status">{{ session('success') }}</div>@endif
    <p class="d-sub" style="margin:0">The same for every company. For NEW pages only: a page added on or after the Effective from date (00:00 Manila time) gets the default flow of its type (Orders or Appointments) as its own flow, which its owner can change. Pages that already exist are not changed. Today: {{ $today }}.</p>

    @foreach ($rows as $type => $r)
      @php $use = $r['in_use']; @endphp
      <section class="d-card" id="t-{{ $type }}" data-default-type="{{ $type }}">
        <div class="d-head">
          <div style="flex:1;min-width:220px"><div class="d-title">{{ $r['label'] }} pages</div>
            <div class="d-sub">The flow a new {{ strtolower($r['label']) }} page gets when it is added.</div></div>
          <a class="d-btn d-light" href="{{ url('/platform/page-defaults/history?type=' . $type) }}">History</a>
        </div>
        <div class="d-body">
          <div data-in-use>
            <div class="d-help" style="font-weight:600;text-transform:uppercase;letter-spacing:.04em">Default flow in use</div>
            @if ($use)
              <div style="margin-top:4px;display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                <b style="color:#0f172a">{{ $use['name'] }}</b><span class="d-pill d-use">Since {{ $use['from'] }}</span>
                <form method="POST" action="{{ url('/platform/page-defaults/remove') }}" onsubmit="return confirm('Remove the default flow of {{ $r['label'] }} pages? New pages will get no flow. Pages that have it keep it. A scheduled default still starts on its date.');">@csrf
                  <input type="hidden" name="type" value="{{ $type }}"><input type="hidden" name="from" value="{{ $use['from'] }}">
                  <button class="d-btn d-no" type="submit">Remove</button></form>
              </div>
              @if ($r['problem'])<div class="d-msg d-msg-warn" role="alert" data-default-problem style="margin-top:6px">{{ $r['problem'] }}</div>@endif
            @else
              <div class="d-none" style="margin-top:4px">None: new pages get no flow.</div>
            @endif
          </div>

          <div data-scheduled>
            <div class="d-help" style="font-weight:600;text-transform:uppercase;letter-spacing:.04em">Scheduled</div>
            @forelse ($r['scheduled'] as $s)
              <div style="margin-top:4px;display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                <span class="d-pill d-later">From {{ $s['from'] }}</span><b style="color:#0f172a">{{ $s['name'] }}</b>
                <form method="POST" action="{{ url('/platform/page-defaults/remove') }}" onsubmit="return confirm('Cancel the default flow scheduled from {{ $s['from'] }}?');">@csrf
                  <input type="hidden" name="type" value="{{ $type }}"><input type="hidden" name="from" value="{{ $s['from'] }}">
                  <button class="d-btn d-light" type="submit">Cancel scheduled</button></form>
              </div>
              @if ($s['problem'])<div class="d-msg d-msg-warn" role="alert" style="margin-top:4px">{{ $s['problem'] }}</div>@endif
            @empty
              <div class="d-none" style="margin-top:4px">-</div>
            @endforelse
          </div>

          <form class="d-form" method="POST" action="{{ url('/platform/page-defaults') }}">@csrf
            <input type="hidden" name="type" value="{{ $type }}">
            <label>Flow<select name="flow_id" required aria-label="Default flow of {{ $r['label'] }} pages">
              <option value="">Pick a published flow</option>
              @foreach ($choices as $f)
                <option value="{{ $f['id'] }}" @selected((string) ($openType === $type ? old('flow_id', $use['flow_id'] ?? '') : ($use['flow_id'] ?? '')) === (string) $f['id'])>{{ $f['name'] }}</option>
              @endforeach
            </select></label>
            <label>Effective from<input type="date" name="from" min="{{ $today }}" value="{{ $openType === $type ? old('from', $today) : $today }}" required></label>
            <button class="d-btn d-ok" type="submit">Save</button>
            <span class="d-help" style="flex-basis:100%">Used from 00:00 Manila time of this day. A later date schedules it; until then the one in use stays. Only published flows of the flow editor are listed.</span>
          </form>
          @if ($openType === $type && $errors->has('default'))<div class="d-msg d-msg-err" role="alert">{{ $errors->first('default') }}</div>@endif

          @if ($type === 'appointments')
            <div data-generic-booking-flow style="border-top:1px solid #f1f5f9;padding-top:10px">
              @if ($generic)
                <span class="d-help">Generic booking flow: <b style="color:#0f172a">{{ $generic['name'] }}</b>. It works on any Appointments page: it reads the page's own services, staff and custom fields from its Bookings setup. Pick it above to make it the default.</span>
              @else
                <form method="POST" action="{{ url('/platform/page-defaults/generic-booking-flow') }}" class="d-acts" onsubmit="return confirm('Make the published flow &quot;{{ \App\Services\Bookings\GenericBookingFlow::NAME }}&quot;?');">@csrf
                  <button class="d-btn d-light" type="submit">Create generic booking flow</button>
                  <span class="d-help">Makes one published flow, "{{ \App\Services\Bookings\GenericBookingFlow::NAME }}", that works on any Appointments page (its services, staff and custom fields are read from the page's own Bookings setup). Then pick it above.</span>
                </form>
              @endif
            </div>
          @endif
        </div>
      </section>
    @endforeach
    @if ($errors->has('default') && !isset($rows[$openType ?? '']))<div class="d-msg d-msg-err" role="alert">{{ $errors->first('default') }}</div>@endif

    {{-- Spec 456: the house templates of Generate (one set for every company). An edit is a row of the platform's own
         settings page over the repo's data file; Reset goes back to the file's text and keeps the edit as history. --}}
    <section class="d-card" id="generate-templates" data-generate-templates>
      <div class="d-head">
        <div style="flex:1;min-width:220px"><div class="d-title">Generate templates</div>
          <div class="d-sub">The fixed texts Generate fills for Orders pages: the messages, follow-ups and Loop prompts. One set for every company. The Loop prompts are the staff's own text: Generate replaces only their variables, written @{{NAME}}.</div></div>
      </div>
      <div class="d-body">
        @if ($errors->has('template'))<div class="d-msg d-msg-err" role="alert">{{ $errors->first('template') }}</div>@endif
        <div class="d-acts">
          @foreach ($templates['groups'] as $group => $names)
            <span class="d-help" style="flex-basis:100%;font-weight:600;color:#334155">{{ $group }}</span>
            @foreach ($names as $name)
              <a class="d-btn {{ $templates['open'] === $name ? 'd-ok' : 'd-light' }}" href="{{ url('/platform/page-defaults?template=' . rawurlencode($name)) }}#generate-templates">{{ \App\Services\Chatbot\GenerateTemplates::label($name) }}@if (isset($templates['saved'][$name])) <span class="d-pill d-later" style="margin-left:6px">Edited</span>@endif</a>
            @endforeach
          @endforeach
        </div>
        @if ($templates['open'] !== null)
          @php $name = $templates['open']; @endphp
          <form method="POST" action="{{ url('/platform/page-defaults/templates') }}" class="d-form" style="flex-direction:column;align-items:stretch" data-template-form="{{ $name }}">@csrf
            <input type="hidden" name="name" value="{{ $name }}">
            <label>{{ \App\Services\Chatbot\GenerateTemplates::label($name) }} <span class="d-help">{{ isset($templates['saved'][$name]) ? 'Edited on this site.' : 'The house text from the data file.' }}</span>
              <textarea name="text" rows="18" style="border:1px solid #d1d5db;border-radius:6px;padding:8px;font:12.5px/1.5 ui-monospace,monospace;background:#fff;width:100%">{{ old('text', $templates['text']) }}</textarea></label>
            <div class="d-acts">
              <button class="d-btn d-ok" type="submit">Save</button>
              @if (isset($templates['saved'][$name]))<button class="d-btn d-no" type="submit" formaction="{{ url('/platform/page-defaults/templates/reset') }}" onclick="return confirm('Go back to the house text? This edit is kept in the history.');">Reset to the house text</button>@endif
              <span class="d-help">{{ $templates['help'] }} Pages change only when someone generates and saves them.</span>
            </div>
          </form>
        @endif
      </div>
    </section>
  </div>
</x-layout>

