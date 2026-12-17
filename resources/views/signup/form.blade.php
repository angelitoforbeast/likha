@extends('signup.layout')
@section('title', 'Create your company')
@section('body')
    <h1>Create your company</h1>
    <p class="sub">Signed in with Google as <strong>{{ $gmail }}</strong>. This Gmail becomes the Owner of the new company.
        A platform admin approves the company before you can use the site.</p>

    @if ($errors->any())
        <div class="errors" role="alert"><ul>@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
    @endif

    <form method="POST" action="{{ url('/signup/company') }}" enctype="multipart/form-data" novalidate>
        @csrf
        <label for="name">Company name</label>
        <input type="text" id="name" name="name" value="{{ old('name') }}" maxlength="80" required autofocus>

        <label for="logo">Logo <span class="hint">(optional; PNG, JPG or WebP, up to 1 MB)</span></label>
        <input type="file" id="logo" name="logo" accept="image/png,image/jpeg,image/webp">

        <div class="row">
            <div>
                <label for="industry">Industry</label>
                <select id="industry" name="industry">
                    <option value="" data-suggest="orders">Choose…</option>
                    @foreach ($industries as $value => $label)
                        <option value="{{ $value }}" data-suggest="{{ in_array($value, $appointmentIndustries, true) ? 'appointments' : 'orders' }}" @selected(old('industry') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="business_type">Business type</label>
                <select id="business_type" name="business_type">
                    @foreach ($types as $value => $label)
                        <option value="{{ $value }}" @selected(old('business_type', 'orders') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <div id="industry-other-box" @if (old('industry') !== 'other') hidden @endif>
            <label for="industry_other">Your industry</label>
            <input type="text" id="industry_other" name="industry_other" value="{{ old('industry_other') }}" maxlength="60">
        </div>
        <p class="muted" style="margin:6px 0 0">Orders: you sell and ship products. Appointments: customers book a time.</p>

        <label for="profile">Short profile <span class="hint">(optional, up to 500 characters)</span></label>
        <textarea id="profile" name="profile" maxlength="500">{{ old('profile') }}</textarea>

        <button type="submit" class="btn btn-primary">Send for approval</button>
    </form>

    <script>
        (function () {
            var industry = document.getElementById('industry'), type = document.getElementById('business_type'),
                other = document.getElementById('industry-other-box'), touched = false;
            type.addEventListener('change', function () { touched = true; });
            industry.addEventListener('change', function () {
                var opt = industry.options[industry.selectedIndex];
                if (!touched && opt) type.value = opt.getAttribute('data-suggest') || 'orders';
                other.hidden = industry.value !== 'other';
            });
        })();
    </script>
@endsection
