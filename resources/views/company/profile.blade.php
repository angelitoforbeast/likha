<x-layout>
  <x-slot name="title">Company profile</x-slot>
  <x-slot name="heading">Company profile</x-slot>

  <style>
    .cp-card { background:#fff; border:1px solid #e5e7eb; border-radius:12px; box-shadow:0 1px 2px rgba(0,0,0,0.04); padding:16px; max-width:620px; }
    .cp-card label { display:block; font-size:12.5px; font-weight:600; color:#1f2937; margin:12px 0 4px; }
    .cp-card select, .cp-card input[type=text], .cp-card textarea { width:100%; border:1px solid #d1d5db; border-radius:6px; padding:7px 9px; font-size:13px; font-family:inherit; }
    .cp-row { display:flex; gap:12px; flex-wrap:wrap; } .cp-row > div { flex:1; min-width:200px; }
    .cp-btn { background:#2563eb; color:#fff; border:0; border-radius:6px; padding:8px 14px; font-weight:600; font-size:13px; margin-top:14px; cursor:pointer; }
    .cp-note { font-size:11.5px; color:#64748b; margin-top:4px; }
    .cp-msg { padding:10px 14px; border-radius:8px; font-size:13px; margin-bottom:12px; max-width:620px; }
    .cp-ok { background:#dcfce7; color:#166534; } .cp-err { background:#fee2e2; color:#991b1b; }
  </style>

  @if (session('success'))<div class="cp-msg cp-ok">{{ session('success') }}</div>@endif
  @if ($errors->any())<div class="cp-msg cp-err">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif

  <form class="cp-card" method="POST" action="{{ url('/company/profile') }}">
    @csrf
    <div style="font-size:15px;font-weight:700;color:#0f172a">{{ $name }}</div>
    <div class="cp-row">
      <div>
        <label for="industry">Industry</label>
        @php $ind = old('industry', $industry); @endphp
        <select id="industry" name="industry">
          <option value="" data-suggest="orders">Not set</option>
          @foreach ($industries as $value => $label)
            <option value="{{ $value }}" data-suggest="{{ in_array($value, $appointmentIndustries, true) ? 'appointments' : 'orders' }}" @selected($ind === $value)>{{ $label }}</option>
          @endforeach
        </select>
      </div>
      <div>
        {{-- Spec 436: only the platform admins change the business type. --}}
        @if ($canChangeType)
          <label for="business_type">Business type</label>
          <select id="business_type" name="business_type">
            @foreach ($types as $value => $label)
              <option value="{{ $value }}" @selected(old('business_type', $businessType) === $value)>{{ $label }}</option>
            @endforeach
          </select>
        @else
          <label>Business type</label>
          <div style="padding:7px 0;font-size:13px;color:#0f172a" data-business-type>{{ $types[$businessType] ?? 'Orders' }}</div>
        @endif
      </div>
    </div>
    <div id="industry-other-box" @if ($ind !== 'other') hidden @endif>
      <label for="industry_other">Your industry</label>
      <input type="text" id="industry_other" name="industry_other" maxlength="60" value="{{ old('industry_other', $industryOther) }}">
    </div>
    <div class="cp-note">{{ \App\Support\BusinessType::ONLY_PLATFORM }}</div>
    <label for="profile">Short profile</label>
    <textarea id="profile" name="profile" rows="3" maxlength="500">{{ old('profile', $profile) }}</textarea>
    <button class="cp-btn" type="submit">Save</button>
  </form>

  <script>
    (function () {
      var industry = document.getElementById('industry'), other = document.getElementById('industry-other-box');
      industry.addEventListener('change', function () {
        other.hidden = industry.value !== 'other';
      });
    })();
  </script>
</x-layout>
