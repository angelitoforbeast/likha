<x-layout>
  <x-slot name="title">Platform companies</x-slot>
  <x-slot name="heading">Platform companies</x-slot>

  <style>
    .p-wrap { display:flex; flex-direction:column; gap:16px; }
    .p-card { background:#fff; border:1px solid #e5e7eb; border-radius:12px; box-shadow:0 1px 2px rgba(0,0,0,0.04); }
    .p-head { padding:12px 16px; border-bottom:1px solid #f1f5f9; }
    .p-title { font-size:14px; font-weight:700; color:#0f172a; }
    .p-sub { font-size:12px; color:#64748b; margin-top:2px; }
    .p-scroll { overflow-x:auto; }
    .p-table { width:100%; border-collapse:collapse; font-size:12.5px; }
    .p-table th { background:#f8fafc; color:#475569; font-size:10.5px; font-weight:600; text-transform:uppercase; letter-spacing:0.04em; padding:8px 12px; text-align:left; border-bottom:2px solid #e2e8f0; white-space:nowrap; }
    .p-table td { padding:9px 12px; border-bottom:1px solid #f1f5f9; vertical-align:top; overflow-wrap:break-word; }
    /* Phones: each row becomes a card of label and value, so Approve and Reject stay on screen. */
    @media (max-width: 640px) {
      .p-table thead { display:none; }
      .p-table tr { display:block; padding:8px 0; border-bottom:1px solid #e2e8f0; }
      .p-table td { display:grid; grid-template-columns:104px minmax(0,1fr); gap:8px; border:0; padding:4px 16px; }
      .p-table td::before { content:attr(data-label); color:#64748b; font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.03em; padding-top:1px; }
      .p-table td.p-blank { display:none; }
      .p-table td > .p-pill { justify-self:start; }
      .p-table td[data-label=""] { grid-template-columns:minmax(0,1fr); padding-top:8px; }
      .p-table td[data-label=""]::before { display:none; }
      .p-actions { min-width:0; }
    }
    .p-logo { width:36px; height:36px; object-fit:contain; border:1px solid #e5e7eb; border-radius:6px; }
    .p-btn { display:inline-flex; align-items:center; border:0; border-radius:6px; padding:6px 11px; font-size:12px; font-weight:600; cursor:pointer; }
    .p-ok { background:#16a34a; color:#fff; } .p-no { background:#fff; color:#b91c1c; border:1px solid #fecaca; } .p-light { background:#f1f5f9; color:#334155; }
    .p-actions { display:flex; flex-direction:column; gap:6px; min-width:210px; }
    .p-actions textarea, .p-add input { width:100%; border:1px solid #d1d5db; border-radius:6px; padding:6px 8px; font-size:12px; font-family:inherit; }
    .p-pill { display:inline-block; padding:1px 8px; border-radius:999px; font-size:10.5px; font-weight:600; }
    .p-pending { background:#fef3c7; color:#92400e; } .p-approved, .p-active { background:#dcfce7; color:#166534; }
    .p-rejected { background:#fee2e2; color:#991b1b; } .p-cancelled, .p-inactive { background:#f1f5f9; color:#64748b; }
    .p-empty { padding:14px 16px; font-size:12.5px; color:#64748b; }
    .p-msg { padding:10px 14px; border-radius:8px; font-size:13px; }
    .p-msg-ok { background:#dcfce7; color:#166534; } .p-msg-err { background:#fee2e2; color:#991b1b; }
    .p-add { display:flex; gap:8px; padding:12px 16px; flex-wrap:wrap; } .p-add input { max-width:320px; }
    .p-note { font-size:11px; color:#94a3b8; margin-top:3px; white-space:pre-line; }
    .p-new { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:12px 16px; padding:14px 16px; }
    .p-field { display:flex; flex-direction:column; gap:4px; font-size:12px; color:#334155; font-weight:600; }
    .p-field input, .p-field select, .p-first input { border:1px solid #d1d5db; border-radius:6px; padding:7px 9px; font-size:13px; font-family:inherit; font-weight:400; background:#fff; }
    .p-field .p-help { font-size:11px; font-weight:400; color:#64748b; }
    .p-field-err input, .p-field-err select { border-color:#f87171; }
    .p-err { font-size:11.5px; font-weight:500; color:#b91c1c; }
    .p-new-foot { grid-column:1 / -1; display:flex; align-items:center; gap:12px; flex-wrap:wrap; }
    .p-first summary { font-size:12px; color:#334155; cursor:pointer; }
    .p-first input { width:100%; margin-top:4px; font-size:12px; }
    @media (max-width: 640px) { .p-new { grid-template-columns:minmax(0,1fr); } .p-spacer { display:none; } }
  </style>

  @php
    $when = fn ($t) => $t ? \Illuminate\Support\Carbon::parse($t)->timezone('Asia/Manila')->format('M j, Y g:i A') : '';
    $industry = fn ($r) => \App\Support\CompanyProfile::industryLabel($r['industry'] ?? null, $r['industry_other'] ?? null);
  @endphp

  <div class="p-wrap">
    @include('platform._menu', ['current' => 'companies'])
    @if (session('success'))<div class="p-msg p-msg-ok">{{ session('success') }}</div>@endif
    @if ($errors->any())<div class="p-msg p-msg-err">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif

    @php $ne = $errors->getBag('new'); @endphp
    <section class="p-card" id="new-company">
      <div class="p-head"><div class="p-title">New company</div><div class="p-sub">Makes the company and its Owner account at once, without a request. Type the Owner's first password and give it to them yourself; it is kept hashed only and never shown again. The Owner signs in at /login with this email and password.</div></div>
      @if ($ne->has('new'))<div class="p-msg p-msg-err" style="margin:12px 16px 0">{{ $ne->first('new') }}</div>@endif
      <form class="p-new" method="POST" action="{{ url('/platform/companies/new') }}" autocomplete="off" onsubmit="return confirm('Make this company and its Owner account?');">@csrf
        <label class="p-field {{ $ne->has('name') ? 'p-field-err' : '' }}">Company name
          <input type="text" name="name" maxlength="{{ \App\Support\CompanyProfile::NAME_MAX }}" value="{{ old('name') }}" required>
          @if ($ne->has('name'))<span class="p-err">{{ $ne->first('name') }}</span>@endif
        </label>
        <label class="p-field {{ $ne->has('business_type') ? 'p-field-err' : '' }}">Business type
          <select name="business_type" required>
            @foreach ($types as $value => $label)<option value="{{ $value }}" @selected(old('business_type', 'orders') === $value)>{{ $label }}</option>@endforeach
          </select>
          <span class="p-help">Appointments turns on Bookings for this company.</span>
          @if ($ne->has('business_type'))<span class="p-err">{{ $ne->first('business_type') }}</span>@endif
        </label>
        <label class="p-field {{ $ne->has('email') ? 'p-field-err' : '' }}">Owner email
          <input type="email" name="email" maxlength="255" value="{{ old('email') }}" autocomplete="off" required>
          <span class="p-help">Must not be used by any account yet.</span>
          @if ($ne->has('email'))<span class="p-err">{{ $ne->first('email') }}</span>@endif
        </label>
        <div class="p-spacer"></div>
        <label class="p-field {{ $ne->has('password') ? 'p-field-err' : '' }}">Owner password
          <input type="password" name="password" minlength="12" maxlength="200" autocomplete="new-password" required>
          <span class="p-help">At least 12 characters.</span>
          @if ($ne->has('password'))<span class="p-err">{{ $ne->first('password') }}</span>@endif
        </label>
        <label class="p-field {{ $ne->has('password') ? 'p-field-err' : '' }}">Confirm password
          <input type="password" name="password_confirmation" minlength="12" maxlength="200" autocomplete="new-password" required>
        </label>
        <div class="p-new-foot"><button class="p-btn p-ok" type="submit">Make company</button><span class="p-note" style="margin:0">Refused when the name is already a company of this site or the email is already an account.</span></div>
      </form>
    </section>

    <section class="p-card">
      <div class="p-head"><div class="p-title">Pending requests</div><div class="p-sub">Companies asked for with a Gmail. Approve makes the company and its Owner account; Reject keeps the request with your reason, which the person sees.</div></div>
      @if ($pending === [])
        <div class="p-empty">No requests are waiting.</div>
      @else
        <div class="p-scroll"><table class="p-table">
          <thead><tr><th>Logo</th><th>Company</th><th>Gmail</th><th>Industry</th><th>Business type</th><th>Sent</th><th></th></tr></thead>
          <tbody>
          @foreach ($pending as $r)
            <tr>
              <td data-label="Logo" class="{{ empty($r['logo']) ? 'p-blank' : '' }}">@if (!empty($r['logo']))<img class="p-logo" src="{{ url('/platform/companies/' . $r['id'] . '/logo') }}" alt="Logo">@endif</td>
              <td data-label="Company"><div><strong>{{ $r['name'] }}</strong>@if (!empty($r['profile']))<div class="p-note">{{ $r['profile'] }}</div>@endif</div></td>
              <td data-label="Gmail">{{ $r['gmail'] }}</td>
              <td data-label="Industry">{{ $industry($r) ?: 'Not set' }}</td>
              <td data-label="Business type">{{ $types[$r['business_type']] ?? 'Orders' }}</td>
              <td data-label="Sent">{{ $when($r['created_at'] ?? null) }}</td>
              <td data-label="">
                <div class="p-actions">
                  <form method="POST" action="{{ url('/platform/companies/' . $r['id'] . '/approve') }}" autocomplete="off" onsubmit="return confirm('Approve this company?');">@csrf
                    <details class="p-first"><summary>Set a first password (optional)</summary>
                      <input type="password" name="password" minlength="12" maxlength="200" autocomplete="new-password" placeholder="Password, at least 12 characters">
                      <input type="password" name="password_confirmation" minlength="12" maxlength="200" autocomplete="new-password" placeholder="Confirm password">
                      <div class="p-note">Empty: the Owner signs in with Google only.</div>
                    </details>
                    <button class="p-btn p-ok" type="submit" style="margin-top:4px">Approve</button>
                  </form>
                  <form method="POST" action="{{ url('/platform/companies/' . $r['id'] . '/reject') }}">@csrf
                    <textarea name="reason" rows="2" maxlength="500" placeholder="Reason (the person sees it)" required></textarea>
                    <button class="p-btn p-no" type="submit" style="margin-top:4px">Reject</button>
                  </form>
                </div>
              </td>
            </tr>
          @endforeach
          </tbody>
        </table></div>
      @endif
    </section>

    <section class="p-card">
      <div class="p-head"><div class="p-title">Companies</div><div class="p-sub">The companies of this site. The business type is the type of every page without its own Type; only platform admins change it.</div></div>
      <div class="p-scroll"><table class="p-table">
        <thead><tr><th>Company</th><th>Key</th><th>State</th><th>Industry</th><th>Business type</th><th>Shipping fee in Generate</th><th>Owner account</th></tr></thead>
        <tbody>
        @php($shipDisplays = \App\Services\Chatbot\GenerateOffer::displays(array_column($companies instanceof \Illuminate\Support\Collection ? $companies->all() : (array) $companies, 'slug'))) {{-- 456-7 (9): one read for every company --}}
        @foreach ($companies as $c)
          <tr>
            <td data-label="Company"><strong>{{ $c['name'] }}</strong></td>
            <td data-label="Key">{{ $c['slug'] }}</td>
            <td data-label="State"><span class="p-pill {{ $c['active'] ? 'p-active' : 'p-inactive' }}">{{ $c['active'] ? 'Active' : 'Inactive' }}</span></td>
            <td data-label="Industry">{{ \App\Support\CompanyProfile::industryLabel($c['industry'], \App\Support\CompanyProfile::industryOther($c['slug'])) ?: 'Not set' }}</td>
            <td data-label="Business type">
              {{-- Spec 436: the platform admins' business type control. --}}
              <form method="POST" action="{{ url('/platform/companies/' . rawurlencode($c['slug']) . '/business-type') }}" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap" data-business-type-form="{{ $c['slug'] }}">@csrf
                <select name="business_type" aria-label="Business type of {{ $c['name'] }}" style="border:1px solid #d1d5db;border-radius:6px;padding:4px 6px;font-size:12px;background:#fff">
                  @foreach ($types as $value => $label)<option value="{{ $value }}" @selected(($c['business_type'] ?? 'orders') === $value)>{{ $label }}</option>@endforeach
                </select>
                <button class="p-btn p-light" type="submit">Change</button>
              </form>
            </td>
            <td data-label="Shipping fee in Generate">
              {{-- Spec 456 (amendments 456-1..3): where Generate may first show the shipping fee amount, the platform admins' choice. --}}
              <form method="POST" action="{{ url('/platform/companies/' . rawurlencode($c['slug']) . '/shipping-display') }}" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap" data-shipping-display-form="{{ $c['slug'] }}">@csrf
                <select name="shipping_display" aria-label="Shipping fee in Generate of {{ $c['name'] }}" style="border:1px solid #d1d5db;border-radius:6px;padding:4px 6px;font-size:12px;background:#fff">
                  @foreach (\App\Services\Chatbot\GenerateOffer::DISPLAYS as $value => $label)<option value="{{ $value }}" @selected(($shipDisplays[$c['slug']] ?? \App\Services\Chatbot\GenerateOffer::UPFRONT) === $value)>{{ $label }}</option>@endforeach
                </select>
                <button class="p-btn p-light" type="submit">Change</button>
              </form>
            </td>
            <td data-label="Owner account">{{ $c['owner_user_id'] ? '#' . $c['owner_user_id'] : 'None' }}</td>
          </tr>
        @endforeach
        </tbody>
      </table></div>
    </section>

    @if ($decided !== [])
    <section class="p-card">
      <div class="p-head"><div class="p-title">Decided requests</div><div class="p-sub">The newest 50.</div></div>
      <div class="p-scroll"><table class="p-table">
        <thead><tr><th>Company</th><th>Gmail</th><th>State</th><th>Decided</th><th>Reason</th></tr></thead>
        <tbody>
        @foreach ($decided as $r)
          <tr>
            <td data-label="Company">{{ $r['name'] }}</td><td data-label="Gmail">{{ $r['gmail'] }}</td>
            <td data-label="State"><span class="p-pill p-{{ $r['status'] }}">{{ ucfirst($r['status']) }}</span></td>
            <td data-label="Decided">{{ $when($r['decided_at'] ?? null) }}</td>
            <td data-label="Reason"><span class="p-note" style="color:#334155">{{ $r['reason'] ?? '' }}</span></td>
          </tr>
        @endforeach
        </tbody>
      </table></div>
    </section>
    @endif

    <section class="p-card">
      <div class="p-head"><div class="p-title">Platform admins</div><div class="p-sub">They approve companies and keep this list. The last one can't be removed.</div></div>
      <div class="p-scroll"><table class="p-table">
        <thead><tr><th>Name</th><th>Email</th><th></th></tr></thead>
        <tbody>
        @foreach ($admins as $a)
          <tr>
            <td data-label="Name"><div>{{ $a['name'] }}@if ($a['id'] === $me) <span class="p-note">(you)</span>@endif</div></td>
            <td data-label="Email">{{ $a['email'] }}</td>
            <td data-label="" class="{{ count($admins) > 1 ? '' : 'p-blank' }}">@if (count($admins) > 1)<form method="POST" action="{{ url('/platform/companies/admins/' . $a['id'] . '/remove') }}" onsubmit="return confirm('Remove this platform admin?');">@csrf<button class="p-btn p-light" type="submit">Remove</button></form>@endif</td>
          </tr>
        @endforeach
        </tbody>
      </table></div>
      <form class="p-add" method="POST" action="{{ url('/platform/companies/admins') }}">@csrf
        <input type="email" name="email" placeholder="Email of an existing account" required>
        <button class="p-btn p-ok" type="submit">Add platform admin</button>
      </form>
    </section>
  </div>
</x-layout>
