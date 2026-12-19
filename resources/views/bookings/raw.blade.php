<x-layout>
  <x-slot name="title">Booking raw data</x-slot>
  <x-slot name="heading">Bookings</x-slot>

  @include('bookings._style')
  <style>
    .bkr-scroll { overflow-x:auto; border:1px solid var(--bk-line); border-radius:10px; }
    .bkr-scroll .bk-table th, .bkr-scroll .bk-table td { white-space:nowrap; }
    .bkr-scroll .bk-table td.bkr-long { white-space:normal; min-width:180px; max-width:320px; word-break:break-word; }
    .bkr-flag { display:inline-block; font-size:11px; font-weight:600; padding:1px 8px; border-radius:999px; background:#fff1f3; color:var(--bk-rose); margin:0 4px 2px 0; white-space:nowrap; }
    .bkr-ok { font-size:11px; color:var(--bk-green-2); font-weight:600; }
    tr.bkr-bad td { background:#fffafa; }
    .bkr-bar { display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap; margin-bottom:12px; }
    .bkr-bar .bk-lbl { min-width:150px; }
    .bkr-bar .bkr-q { flex:1; min-width:220px; }
    .bkr-count { font-size:12.5px; color:var(--bk-muted); margin:0 0 10px; }
    .bkr-tabs a { text-decoration:none; display:inline-flex; align-items:center; color:var(--bk-ink); }
    .bkr-tabs a[aria-current=page] { background:var(--bk-green); border-color:var(--bk-green); color:#fff; }
    .bkr-map { display:grid; grid-template-columns:repeat(auto-fill, minmax(210px, 1fr)); gap:12px; margin-bottom:14px; }
    .bkr-picks { display:flex; flex-wrap:wrap; gap:8px 14px; font-size:13px; margin:6px 0 14px; }
    .bkr-picks label { display:inline-flex; gap:6px; align-items:center; }
    .bkr-acts { display:flex; gap:8px; flex-wrap:wrap; align-items:center; }
    .bkr-note { font-size:12.5px; padding:8px 12px; border-radius:8px; background:var(--bk-green-bg); color:var(--bk-green); margin:0 0 12px; }
    .bkr-errs { font-size:12.5px; padding:8px 12px 8px 28px; border-radius:8px; background:#fff1f3; color:var(--bk-rose); margin:0 0 12px; }
    .bkr-card { max-width:380px; border:1px solid var(--bk-line); border-radius:12px; padding:4px 16px; background:#fff; }
    .bkr-json { width:100%; min-height:220px; font-family:ui-monospace, Menlo, Consolas, monospace; font-size:12.5px; border:1px solid var(--bk-line); border-radius:8px; padding:10px; }
    .bkr-matched { display:flex; flex-wrap:wrap; gap:6px; margin:0 0 12px; }
  </style>

  {{-- Spec 445: Raw data, Calendar fields and Preview JSON of a page. Server-rendered: every value is escaped by Blade;
       nothing pasted is ever run. Preview JSON never writes. --}}
  <div class="bk" id="bkr" data-page="{{ $page }}" data-tab="{{ $tab }}">
    <div class="bk-top">
      <div>
        <h2 class="bk-h">Raw data<span class="bk-h-dot">.</span></h2>
        <div class="bk-sub">{{ $company }} · every record of the page with all its fields. All times in Manila (GMT+8).</div>
      </div>
      <div class="bk-tools">
        @if (count($pages) > 1)
          <form method="get" action="{{ url('/bookings/raw') }}" class="bk-pick">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 21V8l8-5 8 5v13H4zm5-2h6v-6H9v6z" fill="currentColor"/></svg>
            <input type="hidden" name="tab" value="{{ $tab }}">
            <select name="page" id="bkr-page" aria-label="Page" onchange="this.form.submit()">
              @foreach ($pages as $p)
                <option value="{{ $p['name'] }}" @selected($p['name'] === $page)>{{ $p['name'] }}</option>
              @endforeach
            </select>
          </form>
        @else
          <span class="bk-pick bk-pick-one">{{ $page }}</span>
        @endif
        <a class="bk-btn-ghost" id="bkr-cal" href="{{ url('/bookings') . '?page=' . rawurlencode($page) }}">Calendar</a>
      </div>
    </div>

    <nav class="bk-tabs bkr-tabs" aria-label="Raw data views">
      @foreach (['raw' => 'Raw data', 'fields' => 'Calendar fields', 'json' => 'Preview JSON'] as $t => $label)
        <a class="bk-tab" href="{{ url('/bookings/raw') . '?' . http_build_query(['page' => $page, 'tab' => $t]) }}" @if ($tab === $t) aria-current="page" @endif>{{ $label }}</a>
      @endforeach
    </nav>

    @if (!empty($notice))
      <p class="bkr-note" role="status">{{ $notice }}</p>
    @endif
    @if (!empty($errors445))
      <ul class="bkr-errs" role="alert">
        @foreach ($errors445 as $e)<li>{{ $e }}</li>@endforeach
      </ul>
    @endif

    @if ($tab === 'raw')
      <section class="bk-card-box bk-sec" id="bkr-raw">
        <form method="get" action="{{ url('/bookings/raw') }}" class="bkr-bar">
          <input type="hidden" name="page" value="{{ $page }}">
          <input type="hidden" name="tab" value="raw">
          <label class="bk-lbl">From<input type="date" name="from" value="{{ $data['from'] }}"></label>
          <label class="bk-lbl">To<input type="date" name="to" value="{{ $data['to'] }}"></label>
          <label class="bk-lbl bkr-q">Search ID or any value<input type="search" name="q" id="bkr-q" value="{{ $data['search'] }}" maxlength="100" placeholder="e.g. 12, Makati, Lorna"></label>
          @if ($data['system'] ?? false)<input type="hidden" name="system" value="1">@endif
          <button type="submit" class="bk-btn">Search</button>
          {{-- Spec 449: the system fields (contact, request key, reminder preset, reply, offers) are hidden by default. --}}
          <a class="bk-btn-ghost" id="bkr-system" href="{{ url('/bookings/raw') . '?' . http_build_query(['page' => $page, 'tab' => 'raw', 'from' => $data['from'], 'to' => $data['to'], 'q' => $data['search']] + (($data['system'] ?? false) ? [] : ['system' => 1])) }}">{{ ($data['system'] ?? false) ? 'Hide system fields' : 'Show system fields' }}</a>
          @if ($data['search'] !== '')
            <a class="bk-btn-ghost" id="bkr-clear" href="{{ url('/bookings/raw') . '?' . http_build_query(['page' => $page, 'tab' => 'raw', 'from' => $data['from'], 'to' => $data['to']]) }}">Clear</a>
          @endif
        </form>
        <p class="bkr-count" id="bkr-count">
          @if ($data['search'] !== '')
            {{ $data['shown'] }} of {{ $data['total'] }} {{ $data['total'] === 1 ? 'record' : 'records' }} match "{{ $data['search'] }}"
          @else
            {{ $data['total'] }} {{ $data['total'] === 1 ? 'record' : 'records' }} from {{ $data['from'] }} to {{ $data['to'] }}
          @endif
          @if ($data['flagged'] > 0) · {{ $data['flagged'] }} flagged (not shown on the calendar)@endif
          @if ($data['capped']) · the first {{ \App\Services\Bookings\BookingRawData::MAX_ROWS }} only: pick a shorter range @endif
        </p>
        @if ($data['rows'] === [])
          <p class="bk-none">{{ $data['search'] !== '' ? 'No record matches.' : 'No records in this range.' }}</p>
        @else
          <div class="bkr-scroll">
            <table class="bk-table" id="bkr-table">
              <thead><tr><th>Check</th>@foreach ($data['columns'] as $key => $label)@php $fk = str_starts_with($key, 'f:') ? substr($key, 2) : $key; @endphp<th title="{{ $fk }}">{{ $label }}@if ($fk !== str_replace(' ', '_', strtolower($label)))<br><span class="bk-key">{{ $fk }}</span>@endif</th>@endforeach</tr></thead>
              <tbody>
                @foreach ($data['rows'] as $r)
                  <tr class="{{ $r['valid'] ? '' : 'bkr-bad' }}" data-id="{{ $r['values']['id'] }}">
                    <td>
                      @if ($r['valid'])<span class="bkr-ok">OK</span>@else @foreach ($r['flags'] as $f)<span class="bkr-flag">{{ $f }}</span>@endforeach @endif
                    </td>
                    @foreach ($data['columns'] as $key => $label)
                      @if ($key === 'id')
                        <td>@if ($r['link'])<a class="bk-link bkr-open" href="{{ url($r['link']) }}">{{ $r['values']['id'] }}</a>@else{{ $r['values']['id'] }}@endif</td>
                      @else
                        <td class="{{ in_array($key, ['notes'], true) || str_starts_with($key, 'f:') ? 'bkr-long' : '' }}">{{ $r['values'][$key] ?? '' }}</td>
                      @endif
                    @endforeach
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
        @endif
      </section>
    @elseif ($tab === 'fields')
      <section class="bk-card-box bk-sec" id="bkr-fields">
        <div class="bk-sec-head">
          <div>
            <h3>Calendar fields</h3>
            <p>Which field is the patient name, the date and the time (required), and the service and staff (optional). Pick the extra fields the booking card shows; a blank one is hidden. Hiding a field never deletes its values.</p>
          </div>
          @if ($saved['saved'])<span class="bk-tag bk-tag-on">Saved for this page</span>@else<span class="bk-tag">Defaults</span>@endif
        </div>
        <form method="post" action="{{ url('/bookings/raw/fields') }}" id="bkr-fields-form">
          @csrf
          <input type="hidden" name="page" value="{{ $page }}">
          <div class="bkr-map">
            @foreach (\App\Services\Bookings\CalendarFields::ROLES as $role => $label)
              @php $required = in_array($role, \App\Services\Bookings\CalendarFields::REQUIRED, true); @endphp
              <label class="bk-lbl">{{ $label }}{{ $required ? ' *' : ' (optional)' }}
                <select name="{{ $role }}" id="bkr-map-{{ $role }}">
                  @unless ($required)<option value="none" @selected(($map[$role] ?? '') === '')>Not shown</option>@endunless
                  <optgroup label="Booking">
                    @foreach (\App\Services\Bookings\CalendarFields::OWN as $k => $l)
                      <option value="{{ $k }}" @selected(($map[$role] ?? '') === $k)>{{ $l }} ({{ $k }})</option>
                    @endforeach
                  </optgroup>
                  @if ($known !== [])
                    <optgroup label="Custom fields">
                      @foreach ($known as $k => $l)
                        <option value="{{ $k }}" @selected(($map[$role] ?? '') === $k)>{{ $l }} ({{ $k }})</option>
                      @endforeach
                    </optgroup>
                  @endif
                </select>
                @if (!empty($errors445[$role]))<span class="bk-err">{{ $errors445[$role] }}</span>@endif
              </label>
            @endforeach
          </div>
          <div class="bk-hint">Extra fields on the booking card</div>
          @if ($known === [])
            <p class="bk-none">This page has no custom fields yet (add them to a service in Setup).</p>
          @else
            <div class="bkr-picks" id="bkr-picks">
              @foreach ($known as $k => $l)
                <label><input type="checkbox" name="card[]" value="{{ $k }}" @checked($map['card'] === null || in_array($k, $map['card'], true))> {{ $l }} <span class="bk-key">{{ $k }}</span></label>
              @endforeach
            </div>
          @endif
          <div class="bkr-acts">
            <button type="submit" name="action" value="preview" class="bk-btn-ghost" id="bkr-preview">Preview</button>
            @if ($canSave)
              <button type="submit" name="action" value="save" class="bk-btn" id="bkr-save">Save</button>
              <button type="submit" name="action" value="reset" class="bk-btn-ghost bk-btn-danger" id="bkr-reset" formnovalidate>Reset to defaults</button>
            @else
              <span class="bk-hint">Only the CEO and the Owner can save the calendar fields.</span>
            @endif
          </div>
        </form>
      </section>

      <section class="bk-card-box bk-sec" id="bkr-card-preview">
        <div class="bk-sec-head"><div><h3>Card preview</h3><p>A booking of this page in {{ $data['from'] }} to {{ $data['to'] }}, as its card would read{{ !empty($previewing) ? ' with the fields above (not saved)' : '' }}.</p></div></div>
        @if (!$sample)
          <p class="bk-none">No booking in this range to preview.</p>
        @else
          @php
            $rec = $sample['record'];
            $flags = \App\Services\Bookings\CalendarFields::flags($rec, $map);
            $mappedKeys = array_filter(array_intersect_key($map, \App\Services\Bookings\CalendarFields::ROLES));
            $extras = [];
            foreach ($rec as $k => $v) {
              if (isset(\App\Services\Bookings\CalendarFields::OWN[$k]) || in_array($k, $mappedKeys, true) || trim((string) $v) === '') continue;
              if ($map['card'] !== null && !in_array($k, $map['card'], true)) continue;
              $extras[$k] = $v;
            }
          @endphp
          <div class="bkr-card">
            <article class="bk-bcard" style="border:0">
              @if ($flags !== [])<p>@foreach ($flags as $f)<span class="bkr-flag">{{ $f }}</span>@endforeach</p><p class="bk-hint">A record with a flag is not shown on the calendar.</p>@endif
              @php $t = \App\Services\Bookings\CalendarFields::time(\App\Services\Bookings\CalendarFields::value($rec, $map['time'])); @endphp
              <div class="bk-bcard-top"><div class="bk-time"><b>{{ $t !== null ? \Carbon\CarbonImmutable::createFromFormat('H:i', $t)->format('g:i A') : \App\Services\Bookings\CalendarFields::value($rec, $map['time']) }}</b><span>{{ \App\Services\Bookings\CalendarFields::value($rec, $map['date']) }}</span></div><span class="bk-badge">ID {{ $sample['id'] }}</span></div>
              <h4 class="bk-name">{{ \App\Services\Bookings\CalendarFields::value($rec, $map['name']) }}</h4>
              @if ($map['service'] !== '' && \App\Services\Bookings\CalendarFields::value($rec, $map['service']) !== '')<div class="bk-svc"><i class="bk-dot"></i><span>{{ \App\Services\Bookings\CalendarFields::value($rec, $map['service']) }}</span></div>@endif
              @if ($map['staff'] !== '' && \App\Services\Bookings\CalendarFields::value($rec, $map['staff']) !== '')<div class="bk-line"><span>{{ \App\Services\Bookings\CalendarFields::value($rec, $map['staff']) }}</span></div>@endif
              @if ($extras !== [])
                <details class="bk-fields" open><summary>Custom fields</summary>
                  @foreach ($extras as $k => $v)<div class="bk-field"><span>{{ $known[$k] ?? \App\Services\Bookings\CalendarFields::label($k) }}</span><b>{{ $v }}</b></div>@endforeach
                </details>
              @endif
            </article>
          </div>
        @endif
      </section>
    @else
      <section class="bk-card-box bk-sec" id="bkr-json-box">
        <div class="bk-sec-head">
          <div>
            <h3>Preview JSON</h3>
            <p>Paste bookings as an array or as {"bookings": [...]}; flat fields or custom_fields as an object or a list of {"key", "value"}. Fields are matched to the calendar fields of this page. Read only: nothing is saved. At most 1 MB and {{ number_format($maxRows) }} bookings.</p>
          </div>
          <a class="bk-btn-ghost" id="bkr-return" href="{{ url('/bookings/raw') . '?' . http_build_query(['page' => $page, 'tab' => 'raw']) }}">Return to page data</a>
        </div>
        <form method="post" action="{{ url('/bookings/raw/preview') }}" id="bkr-json-form">
          @csrf
          <input type="hidden" name="page" value="{{ $page }}">
          <textarea name="json" id="bkr-json" class="bkr-json" spellcheck="false" aria-label="JSON" placeholder='[{"booking_id": "B-101", "custom_fields": {"patient_name": "Lorna Santos", "appointment_date": "2026-12-21", "appointment_time": "15:00"}}]'>{{ $pasted ?? '' }}</textarea>
          <div class="bkr-acts" style="margin-top:10px"><button type="submit" class="bk-btn" id="bkr-json-go">Preview</button></div>
        </form>
      </section>

      @isset($preview)
        <section class="bk-card-box bk-sec" id="bkr-json-result">
          @if ($preview['errors'] !== [])
            <ul class="bkr-errs" id="bkr-json-errors" role="alert">
              @foreach ($preview['errors'] as $e)<li>{{ $e }}</li>@endforeach
            </ul>
          @else
            <p class="bkr-note" id="bkr-json-ok">0 errors · {{ $preview['count'] }} {{ $preview['count'] === 1 ? 'booking' : 'bookings' }}{{ $preview['flagged'] ? ' · ' . $preview['flagged'] . ' flagged' : '' }}. Nothing was saved.</p>
          @endif
          @if ($preview['rows'] !== [])
            <div class="bkr-matched" id="bkr-json-matched">
              @foreach (\App\Services\Bookings\CalendarFields::ROLES as $role => $label)
                <span class="bk-tag {{ $preview['matched'][$role] !== '' ? 'bk-tag-on' : '' }}">{{ $label }} ← {{ $preview['matched'][$role] !== '' ? $preview['matched'][$role] : 'not found' }}</span>
              @endforeach
            </div>
            <div class="bkr-scroll">
              <table class="bk-table" id="bkr-json-table">
                <thead><tr><th>Check</th>@foreach ($preview['columns'] as $key => $label)<th>{{ $label }}</th>@endforeach</tr></thead>
                <tbody>
                  @foreach ($preview['rows'] as $r)
                    <tr class="{{ $r['flags'] === [] ? '' : 'bkr-bad' }}">
                      <td>@if ($r['flags'] === [])<span class="bkr-ok">OK</span>@else @foreach ($r['flags'] as $f)<span class="bkr-flag">{{ $f }}</span>@endforeach @endif</td>
                      @foreach ($preview['columns'] as $key => $label)<td class="bkr-long">{{ $r['values'][$key] ?? '' }}</td>@endforeach
                    </tr>
                  @endforeach
                </tbody>
              </table>
            </div>
          @endif
        </section>
      @endisset
    @endif
  </div>
</x-layout>
