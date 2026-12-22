<x-layout>
  <x-slot name="title">Company settings</x-slot>
  <x-slot name="heading">Company settings</x-slot>

  <style>
    .cs-wrap { max-width: 960px; margin: 0 auto; padding: 1.5rem 1rem 3rem; }
    .cs-panel { background: #fff; border: 1px solid var(--lk-line); border-radius: .875rem; box-shadow: 0 1px 2px rgb(17 24 39 / .04); }
    .cs-company { padding: 1.25rem; }
    .cs-head { display: flex; align-items: center; gap: .875rem; }
    .cs-logo { width: 3.25rem; height: 3.25rem; flex-shrink: 0; border-radius: .75rem; object-fit: contain; background: #f9fafb; border: 1px solid var(--lk-line); }
    .cs-initials { display: grid; place-items: center; background: var(--lk-accent-soft); color: var(--lk-accent-ink); border-color: #dbeafe;
      font-size: 1.125rem; font-weight: 700; letter-spacing: .02em; }
    .cs-name { margin: 0; font-size: 1.125rem; font-weight: 600; letter-spacing: -.01em; color: var(--lk-ink); }
    .cs-sub { margin: .125rem 0 0; font-size: .8125rem; color: var(--lk-muted); }
    .cs-form { margin-top: 1.25rem; padding-top: 1.25rem; border-top: 1px solid var(--lk-line); }
    .cs-grid2 { display: grid; gap: 1rem; grid-template-columns: 1fr; }
    .cs-field label, .cs-label { display: block; margin-bottom: .375rem; font-size: .8125rem; font-weight: 500; color: var(--lk-text); }
    .cs-field select, .cs-field input[type=text], .cs-field textarea { width: 100%; height: 2.5rem; padding: 0 .75rem; border: 1px solid #d1d5db; border-radius: .5rem;
      background: #fff; font: inherit; font-size: .875rem; color: var(--lk-ink); transition: border-color .15s, box-shadow .15s; }
    .cs-field textarea { height: auto; min-height: 5.5rem; padding: .5rem .75rem; line-height: 1.45; resize: vertical; }
    .cs-field select:focus, .cs-field input[type=text]:focus, .cs-field textarea:focus { outline: none; border-color: var(--lk-accent); box-shadow: 0 0 0 3px rgb(37 99 235 / .15); }
    .cs-readonly { display: flex; align-items: center; height: 2.5rem; padding: 0 .75rem; border: 1px dashed #d1d5db; border-radius: .5rem; font-size: .875rem; color: var(--lk-ink); background: #f9fafb; }
    .cs-note { margin: .375rem 0 0; font-size: .75rem; line-height: 1.4; color: var(--lk-muted); }
    .cs-actions { display: flex; align-items: center; justify-content: flex-end; gap: .75rem; margin-top: 1.25rem; }
    .cs-btn { height: 2.5rem; padding: 0 1.125rem; border-radius: .5rem; background: var(--lk-accent); color: #fff; font-size: .875rem; font-weight: 600; transition: background-color .15s; }
    .cs-btn:hover { background: var(--lk-accent-ink); }
    .cs-msg { display: flex; gap: .5rem; align-items: flex-start; margin-bottom: 1rem; padding: .75rem 1rem; border-radius: .625rem; font-size: .875rem; }
    .cs-ok { background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; }
    .cs-err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
    .cs-section { margin-top: 2.25rem; }
    .cs-section-title { margin: 0 0 .75rem; font-size: 1rem; font-weight: 600; letter-spacing: -.01em; color: var(--lk-ink); }
    .cs-cards { display: grid; gap: .75rem; grid-template-columns: 1fr; }
    .cs-card { display: flex; flex-direction: column; gap: .5rem; min-height: 8rem; padding: 1rem; color: inherit; text-decoration: none;
      transition: border-color .15s, box-shadow .15s, transform .15s var(--lk-ease); }
    .cs-card:hover { border-color: #bfdbfe; box-shadow: 0 6px 18px -8px rgb(37 99 235 / .35); }
    .cs-card:active { transform: translateY(1px); }
    .cs-card-top { display: flex; align-items: center; gap: .75rem; }
    .cs-icon { display: grid; place-items: center; width: 2.25rem; height: 2.25rem; flex-shrink: 0; border-radius: .625rem; background: var(--lk-accent-soft); color: var(--lk-accent); font-size: .9375rem; }
    .cs-card-title { flex: 1; min-width: 0; font-size: .9375rem; font-weight: 600; color: var(--lk-ink); }
    .cs-arrow { font-size: .75rem; color: var(--lk-faint); transition: transform .15s var(--lk-ease), color .15s; }
    .cs-card:hover .cs-arrow { color: var(--lk-accent); transform: translateX(2px); }
    .cs-card-desc { margin: 0; font-size: .8125rem; line-height: 1.45; color: var(--lk-muted); }
    .cs-status { display: flex; align-items: flex-start; gap: .5rem; margin: auto 0 0; padding-top: .25rem; font-size: .8125rem; font-weight: 500; color: var(--lk-text); font-variant-numeric: tabular-nums; }
    .cs-status::before { content: ""; width: .375rem; height: .375rem; margin-top: .45em; border-radius: 9999px; background: #9ca3af; flex-shrink: 0; }
    .cs-status[data-card-status="warn"] { color: #b45309; }
    .cs-status[data-card-status="warn"]::before { background: #f59e0b; }
    @media (min-width: 640px) {
      .cs-wrap { padding: 2rem 1.5rem 3rem; }
      .cs-company { padding: 1.5rem; }
      .cs-grid2 { grid-template-columns: 1fr 1fr; }
      .cs-cards { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (min-width: 1024px) { .cs-cards { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
    @media (prefers-reduced-motion: reduce) { .cs-card, .cs-arrow { transition: none; } }
  </style>

  <div class="cs-wrap">
    @if (session('success'))
      <div class="cs-msg cs-ok" role="status"><i class="fa-solid fa-circle-check mt-0.5" aria-hidden="true"></i><span>{{ session('success') }}</span></div>
    @endif
    @if ($errors->any())
      <div class="cs-msg cs-err" role="alert"><i class="fa-solid fa-circle-exclamation mt-0.5" aria-hidden="true"></i><div>@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div></div>
    @endif

    <section class="cs-panel cs-company" aria-labelledby="cs-company-name">
      <div class="cs-head">
        @if ($logo)
          <img class="cs-logo" data-company-logo src="{{ $logo }}" alt="{{ $name }} logo">
        @else
          <span class="cs-logo cs-initials" data-company-initials aria-hidden="true">{{ $initials }}</span>
        @endif
        <div class="min-w-0">
          <h2 class="cs-name truncate" id="cs-company-name">{{ $name }}</h2>
          <p class="cs-sub">Company profile</p>
        </div>
      </div>

      <form class="cs-form" method="POST" action="{{ url('/company/profile') }}">
        @csrf
        @php $ind = old('industry', $industry); @endphp
        <div class="cs-grid2">
          <div class="cs-field">
            <label for="industry">Industry</label>
            <select id="industry" name="industry">
              <option value="" data-suggest="orders">Not set</option>
              @foreach ($industries as $value => $label)
                <option value="{{ $value }}" data-suggest="{{ in_array($value, $appointmentIndustries, true) ? 'appointments' : 'orders' }}" @selected($ind === $value)>{{ $label }}</option>
              @endforeach
            </select>
          </div>
          <div class="cs-field">
            {{-- Spec 436: only the platform admins change the business type. --}}
            @if ($canChangeType)
              <label for="business_type">Business type</label>
              <select id="business_type" name="business_type">
                @foreach ($types as $value => $label)
                  <option value="{{ $value }}" @selected(old('business_type', $businessType) === $value)>{{ $label }}</option>
                @endforeach
              </select>
            @else
              <span class="cs-label">Business type</span>
              <div class="cs-readonly" data-business-type>{{ $types[$businessType] ?? 'Orders' }}</div>
              <p class="cs-note">{{ $onlyPlatform }}</p>
            @endif
          </div>
        </div>
        <div class="cs-field mt-4" id="industry-other-box" @if ($ind !== 'other') hidden @endif>
          <label for="industry_other">Your industry</label>
          <input type="text" id="industry_other" name="industry_other" maxlength="60" value="{{ old('industry_other', $industryOther) }}">
        </div>
        <div class="cs-field mt-4">
          <label for="profile">Short profile</label>
          <textarea id="profile" name="profile" rows="3" maxlength="500" placeholder="What the company does, in a sentence or two.">{{ old('profile', $profile) }}</textarea>
        </div>
        <div class="cs-actions">
          <button class="cs-btn" type="submit">Save</button>
        </div>
      </form>
    </section>

    @foreach ($sections as $section)
      <section class="cs-section" aria-labelledby="cs-sec-{{ $loop->index }}">
        <h2 class="cs-section-title" data-settings-section id="cs-sec-{{ $loop->index }}">{{ $section['title'] }}</h2>
        <div class="cs-cards">
          @foreach ($section['cards'] as $card)
            <a class="cs-panel cs-card" data-settings-card="{{ $card['key'] }}" href="{{ url($card['href']) }}">
              <span class="cs-card-top">
                <span class="cs-icon" aria-hidden="true"><i class="{{ $card['icon'] }}"></i></span>
                <span class="cs-card-title" data-card-title>{{ $card['title'] }}</span>
                <i class="fa-solid fa-chevron-right cs-arrow" aria-hidden="true"></i>
              </span>
              <span class="cs-card-desc" data-card-desc>{{ $card['desc'] }}</span>
              @if ($card['status'] !== null)
                <span class="cs-status" data-card-status="{{ $card['tone'] ?? 'ok' }}">{{ $card['status'] }}</span>
              @endif
            </a>
          @endforeach
        </div>
      </section>
    @endforeach
  </div>

  <script>
    (function () {
      var industry = document.getElementById('industry'), other = document.getElementById('industry-other-box');
      industry.addEventListener('change', function () { other.hidden = industry.value !== 'other'; });
    })();
  </script>
</x-layout>
