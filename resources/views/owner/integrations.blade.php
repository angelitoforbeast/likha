<x-layout>
  <x-slot name="title">Integrations</x-slot>
  <x-slot name="heading">Integrations</x-slot>

  <style>
    .i-card { background:#fff; border:1px solid #e5e7eb; border-radius:12px; box-shadow:0 1px 2px rgba(0,0,0,0.04); }
    .i-head { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:12px 16px; border-bottom:1px solid #f1f5f9; flex-wrap:wrap; }
    .i-title { font-size:14px; font-weight:700; color:#0f172a; }
    .i-sub { font-size:12px; color:#64748b; margin-top:2px; }
    .i-btn { display:inline-flex; align-items:center; gap:6px; background:#1877f2; color:#fff; font-weight:600; font-size:12.5px; padding:7px 12px; border-radius:6px; text-decoration:none; }
    .i-btn:hover { background:#166fe0; }
    .i-table { width:100%; border-collapse:collapse; font-size:12.5px; }
    .i-table th { background:#f8fafc; color:#475569; font-size:10.5px; font-weight:600; text-transform:uppercase; letter-spacing:0.04em; padding:8px 12px; text-align:left; border-bottom:2px solid #e2e8f0; }
    .i-table td { padding:9px 12px; border-bottom:1px solid #f1f5f9; vertical-align:top; }
    .i-pill { display:inline-block; padding:1px 8px; border-radius:999px; font-size:10.5px; font-weight:600; }
    .i-connected { background:#dcfce7; color:#166534; } .i-failing { background:#fee2e2; color:#991b1b; }
    .i-no_webhook { background:#fef3c7; color:#92400e; } .i-not_connected { background:#f1f5f9; color:#64748b; }
    .i-note { font-size:11px; color:#94a3b8; margin-top:3px; }
    @media (max-width: 640px) { .i-hide-sm { display:none; } }
  </style>

  @php
    $labels = ['connected' => 'Connected', 'failing' => 'Token failing', 'no_webhook' => 'No webhook', 'not_connected' => 'Not connected'];
  @endphp

  <div class="w-full flex flex-col gap-4 p-2">
    {{-- Amendment 412-1: one setting per company. Appointments turns on the Booking calendar for every page. --}}
    <div class="i-card" data-business-type-card>
      <div class="i-head">
        <div>
          <div class="i-title">Business type</div>
          <div class="i-sub">Orders: the order screens. Appointments: the Booking calendar and the booking flow for every page of the company.</div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
          <select id="business-type" class="border rounded px-2 py-1 text-sm" aria-label="Business type">
            @foreach ($businessTypes as $value => $label)
              <option value="{{ $value }}" @selected($value === $businessType)>{{ $label }}</option>
            @endforeach
          </select>
          <button type="button" class="i-btn" id="business-type-save" style="border:0;cursor:pointer;">Save</button>
          @if ($businessType === 'appointments')
            <a href="{{ url('/bookings/setup') }}" class="i-note" style="margin:0;color:#1877f2;">Booking setup</a>
          @endif
          <span class="i-note" id="business-type-msg" style="margin:0;"></span>
        </div>
      </div>
    </div>
    <script>
      document.getElementById('business-type-save').addEventListener('click', async () => {
        const msg = document.getElementById('business-type-msg');
        const r = await fetch('/bookings/setup/business-type', { method: 'POST', credentials: 'same-origin',
          headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
          body: JSON.stringify({ business_type: document.getElementById('business-type').value }) });
        const j = await r.json().catch(() => ({}));
        msg.textContent = r.ok ? 'Saved.' : (j.message || 'Not saved.');
        if (r.ok) setTimeout(() => location.reload(), 400);
      });
    </script>
    <div class="i-card" data-facebook-card>
      <div class="i-head">
        <div>
          <div class="i-title">Facebook Pages · {{ $company }}</div>
          <div class="i-sub">Your company's Pages and how each is connected to the bot. Tokens stay with incepxionbot and are never shown here.</div>
        </div>
        @if ($connectUrl)
          <a href="{{ $connectUrl }}" target="_blank" rel="noopener noreferrer" class="i-btn" data-connect-facebook>Connect or reconnect Facebook ↗</a>
        @endif
      </div>
      <div style="overflow-x:auto;">
        <table class="i-table">
          <thead>
            <tr>
              <th>Page</th>
              <th class="i-hide-sm">Page ID</th>
              <th>Answered by</th>
              @foreach ($gateways as $gw)
                <th>{{ \App\Services\Chatbot\Gateways::label($gw) }}</th>
              @endforeach
            </tr>
          </thead>
          <tbody>
            @forelse ($pages as $p)
              <tr data-page="{{ $p['name'] }}">
                <td style="font-weight:600;color:#0f172a;">{{ $p['name'] }}</td>
                <td class="i-hide-sm" style="font-family:ui-monospace,monospace;color:#64748b;">{{ $p['page_id'] }}</td>
                <td>{{ $p['provider'] === 'gateway' ? \App\Services\Chatbot\Gateways::label($p['active']) : 'Botcake' }}</td>
                @foreach ($gateways as $gw)
                  @php $g = $p['gateways'][$gw]; @endphp
                  <td data-gateway-state="{{ $gw }}:{{ $g['state'] }}">
                    <span class="i-pill i-{{ $g['state'] }}">{{ $labels[$g['state']] }}</span>
                    @if ($g['status'])
                      <div class="i-note">{{ $g['status'] }}</div>
                    @endif
                  </td>
                @endforeach
              </tr>
            @empty
              <tr><td colspan="{{ 3 + count($gateways) }}" style="text-align:center;padding:24px;color:#94a3b8;">No Pages for this company yet.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
      <div style="padding:9px 16px;font-size:11px;color:#94a3b8;border-top:1px solid #f1f5f9;">
        @if ($connectUrl)
          Connecting opens incepxionbot in a new tab. Come back and reload this page to see the new state.
        @else
          The connect button appears once the incepxionbot connect address is set on this site.
        @endif
        @if ($gateways === [])
          No bot gateway is set up on this site.
        @endif
      </div>
    </div>
  </div>
</x-layout>
