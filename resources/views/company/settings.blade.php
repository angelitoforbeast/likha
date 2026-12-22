<x-layout>
  <x-slot name="title">Company settings</x-slot>
  <x-slot name="heading">Company settings</x-slot>

  <style>
    .cs-wrap { max-width: 960px; margin: 0 auto; padding: 1.5rem 1rem 3rem; }
    .cs-panel { background: #fff; border: 1px solid var(--lk-line); border-radius: .875rem; box-shadow: 0 1px 2px rgb(17 24 39 / .04); }
    /* Amendment 462-2: the profile card. */
    .cs-profile { overflow: hidden; }
    /* One flat colour: the site's brand blue (--lk-accent, #2563eb, Tailwind blue-600), the Save button's. */
    .cs-band { height: 5.5rem; background: var(--lk-accent); }
    .cs-pbody { padding: 0 1.25rem 1.25rem; }
    .cs-ptop { display: flex; flex-wrap: wrap; align-items: flex-end; gap: .5rem 1rem; }
    .cs-avatar { width: 6rem; height: 6rem; flex-shrink: 0; border-radius: 1.25rem; object-fit: contain; background: #fff;
      border: 4px solid #fff; box-shadow: 0 2px 8px -2px rgb(17 24 39 / .18); }
    .cs-ptop > .cs-avatar { margin-top: -3rem; }
    .cs-initials { display: grid; place-items: center; background: var(--lk-accent-soft); color: var(--lk-accent-ink); font-size: 2rem; font-weight: 700; letter-spacing: .01em; }
    .cs-pid { flex: 1; min-width: 12rem; padding-top: .75rem; }
    .cs-pname { margin: 0; font-size: 1.5rem; line-height: 1.2; font-weight: 700; letter-spacing: -.02em; color: var(--lk-ink); overflow-wrap: anywhere; }
    .cs-chips { display: flex; flex-wrap: wrap; gap: .375rem; margin-top: .5rem; }
    .cs-chip { display: inline-flex; align-items: center; height: 1.5rem; padding: 0 .625rem; border-radius: 9999px; background: #f3f4f6; color: var(--lk-text); font-size: .75rem; font-weight: 500; }
    .cs-ptext { max-width: 65ch; margin: 1rem 0 0; font-size: .9375rem; line-height: 1.55; color: var(--lk-text); white-space: pre-line; }
    .cs-ptext.cs-empty { color: var(--lk-faint); font-style: italic; }
    .cs-edit { width: 100%; justify-content: center; }
    .cs-btn-outline { display: inline-flex; align-items: center; gap: .5rem; height: 2.5rem; padding: 0 1rem; border: 1px solid #d1d5db; border-radius: .5rem; background: #fff;
      font-size: .875rem; font-weight: 600; color: var(--lk-ink); cursor: pointer; transition: background-color .15s, border-color .15s; }
    .cs-btn-outline:hover { background: #f9fafb; border-color: #9ca3af; }
    .cs-btn-outline:focus-visible, .cs-btn-ghost:focus-visible, .cs-btn:focus-visible, .cs-btn-text:focus-visible,
    #logo:focus-visible + .cs-btn-outline { outline: 2px solid var(--lk-accent); outline-offset: 2px; }
    .cs-btn-ghost { height: 2.5rem; padding: 0 1rem; border-radius: .5rem; font-size: .875rem; font-weight: 600; color: var(--lk-text); transition: background-color .15s; }
    .cs-btn-ghost:hover { background: #f3f4f6; }
    .cs-btn-text { height: 2.5rem; padding: 0 .5rem; font-size: .875rem; font-weight: 500; color: #b91c1c; border-radius: .5rem; }
    .cs-btn-text:hover { background: #fef2f2; }
    .cs-logo-row { display: flex; align-items: flex-end; gap: 1rem; }
    .cs-avatar-slot { position: relative; flex-shrink: 0; margin-top: -3rem; }
    .cs-logo-actions { min-width: 0; }
    .cs-logo-buttons { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem .5rem; }
    .cs-field-err { margin: .375rem 0 0; font-size: .8125rem; color: #b91c1c; }
    .cs-field input[aria-invalid="true"] { border-color: #f87171; }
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
      .cs-pbody { padding: 0 1.5rem 1.5rem; }
      .cs-band { height: 6.5rem; }
      .cs-edit { width: auto; align-self: center; margin-top: .75rem; }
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
      <div class="cs-msg cs-err" role="alert"><i class="fa-solid fa-circle-exclamation mt-0.5" aria-hidden="true"></i><span>Not saved. Check the fields marked below.</span></div>
    @endif

    @php
      $editing = $errors->any();
      $ind = old('industry', $industry);
    @endphp
    {{-- Amendment 462-2: the profile first, like a social profile; Edit profile turns the card into the form in place. --}}
    <section class="cs-panel cs-profile" data-company-card aria-label="Company profile"
      x-data="{ editing: {{ $editing ? 'true' : 'false' }}, preview: null, removeLogo: false, other: @js($ind === 'other'),
        pick(e) { const f = e.target.files[0]; if (!f) { this.preview = null; return; } this.removeLogo = false;
          const r = new FileReader(), self = this; r.onload = function () { self.preview = r.result; }; r.readAsDataURL(f); },
        cancel() { $refs.form.reset(); this.preview = null; this.removeLogo = false; this.other = @js($ind === 'other'); this.editing = false; } }">
      <div class="cs-band" data-profile-band aria-hidden="true"></div>
      <div class="cs-pbody">
        <div class="cs-pview" data-profile-view x-show="!editing" @if ($editing) x-cloak @endif>
          <div class="cs-ptop">
            @if ($logo)
              <img class="cs-avatar" data-company-logo src="{{ $logo }}" alt="{{ $name }} logo">
            @else
              <span class="cs-avatar cs-initials" data-company-initials aria-hidden="true">{{ $initials }}</span>
            @endif
            <div class="cs-pid">
              <h2 class="cs-pname" data-profile-name id="cs-company-name">{{ $name }}</h2>
              <div class="cs-chips">
                @if ($industryLabel !== '')
                  <span class="cs-chip" data-profile-chip="industry">{{ $industryLabel }}</span>
                @endif
                <span class="cs-chip" data-profile-chip="business_type">{{ $types[$businessType] ?? 'Orders' }}</span>
              </div>
            </div>
            <button type="button" class="cs-btn-outline cs-edit" data-edit-profile @click="editing = true"><i class="fa-solid fa-pen" aria-hidden="true"></i> Edit profile</button>
          </div>
          @if ($profile)
            <p class="cs-ptext" data-profile-text>{{ $profile }}</p>
          @else
            <p class="cs-ptext cs-empty" data-profile-text data-empty>No short profile yet</p>
          @endif
        </div>

        <form class="cs-pform" data-profile-form x-show="editing" @unless ($editing) x-cloak @endunless method="POST" action="{{ url('/company/profile') }}" enctype="multipart/form-data" x-ref="form">
          @csrf
          <div class="cs-logo-row">
            <div class="cs-avatar-slot">
              <img class="cs-avatar" x-show="preview" :src="preview" alt="New logo" x-cloak>
              @if ($logo)
                <img class="cs-avatar" x-show="!preview && !removeLogo" src="{{ $logo }}" alt="Current logo">
                <span class="cs-avatar cs-initials" x-show="!preview && removeLogo" x-cloak aria-hidden="true">{{ $initials }}</span>
              @else
                <span class="cs-avatar cs-initials" x-show="!preview" aria-hidden="true">{{ $initials }}</span>
              @endif
            </div>
            <div class="cs-logo-actions">
              <div class="cs-logo-buttons">
                <label class="cs-btn-outline" for="logo"><i class="fa-solid fa-image" aria-hidden="true"></i> Change logo</label>
                <input id="logo" type="file" name="logo" accept="image/png,image/jpeg,image/webp" class="sr-only" x-ref="logo" @change="pick($event)">
                @if ($logo)
                  <button type="button" class="cs-btn-text" data-remove-logo x-show="!removeLogo" @click="removeLogo = true; preview = null; $refs.logo.value = ''">Remove logo</button>
                  <span class="cs-note" x-show="removeLogo" x-cloak>The logo goes when you save.</span>
                @endif
              </div>
              <input type="hidden" name="remove_logo" value="0" :value="removeLogo ? 1 : 0">
              <p class="cs-note">PNG, JPG or WebP, up to 1 MB.</p>
              @error('logo')<p class="cs-field-err" data-field-error="logo">{{ $message }}</p>@enderror
            </div>
          </div>

          <div class="cs-field mt-5">
            <label for="name">Company name</label>
            <input type="text" id="name" name="name" value="{{ old('name', $name) }}" maxlength="80" required autocomplete="organization" @error('name') aria-invalid="true" @enderror>
            @error('name')<p class="cs-field-err" data-field-error="name">{{ $message }}</p>@enderror
          </div>
          <div class="cs-grid2 mt-4">
            <div class="cs-field">
              <label for="industry">Industry</label>
              <select id="industry" name="industry" @change="other = $event.target.value === 'other'">
                <option value="" data-suggest="orders">Not set</option>
                @foreach ($industries as $value => $label)
                  <option value="{{ $value }}" data-suggest="{{ in_array($value, $appointmentIndustries, true) ? 'appointments' : 'orders' }}" @selected($ind === $value)>{{ $label }}</option>
                @endforeach
              </select>
              @error('industry')<p class="cs-field-err" data-field-error="industry">{{ $message }}</p>@enderror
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
          <div class="cs-field mt-4" id="industry-other-box" x-show="other">
            <label for="industry_other">Your industry</label>
            <input type="text" id="industry_other" name="industry_other" maxlength="60" value="{{ old('industry_other', $industryOther) }}" @error('industry_other') aria-invalid="true" @enderror>
            @error('industry_other')<p class="cs-field-err" data-field-error="industry_other">{{ $message }}</p>@enderror
          </div>
          <div class="cs-field mt-4">
            <label for="profile">Short profile</label>
            <textarea id="profile" name="profile" rows="3" maxlength="500" placeholder="What the company does, in a sentence or two.">{{ old('profile', $profile) }}</textarea>
            @error('profile')<p class="cs-field-err" data-field-error="profile">{{ $message }}</p>@enderror
          </div>
          <div class="cs-actions">
            <button type="button" class="cs-btn-ghost" data-cancel-edit @click="cancel()">Cancel</button>
            <button type="submit" class="cs-btn">Save</button>
          </div>
        </form>
      </div>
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
</x-layout>
