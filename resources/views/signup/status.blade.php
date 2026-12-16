@extends('signup.layout')
@section('title', $req['status'] === 'rejected' ? 'Request not approved' : ($req['status'] === 'approved' ? 'Company approved' : 'Waiting for approval'))
@section('body')
    @if ($req['status'] === 'pending')
        <h1>Waiting for approval</h1>
        <p class="sub">Your company request was sent. A platform admin checks it; sign in with Google again later to see if it is approved.</p>
        <span class="pill pill-wait">Waiting for approval</span>
    @elseif ($req['status'] === 'rejected')
        <h1>Your request was not approved</h1>
        <p class="sub">A platform admin did not approve this company. The reason:</p>
        <div class="reason">{{ $req['reason'] }}</div>
    @else
        <h1>Your company is approved</h1>
        <p class="sub">Sign in with Google with this Gmail to open your company.</p>
        <span class="pill pill-ok">Approved</span>
    @endif

    <table class="facts">
        @if (!empty($req['logo']))
            <tr><th>Logo</th><td><img class="logo" src="{{ url('/signup/logo') }}" alt="Company logo"></td></tr>
        @endif
        <tr><th>Company name</th><td>{{ $req['name'] }}</td></tr>
        <tr><th>Gmail</th><td>{{ $req['gmail'] }}</td></tr>
        <tr><th>Industry</th><td>{{ $industry !== '' ? $industry : 'Not set' }}</td></tr>
        <tr><th>Business type</th><td>{{ $types[$req['business_type']] ?? 'Orders' }}</td></tr>
        @if (!empty($req['profile']))
            <tr><th>Profile</th><td>{{ $req['profile'] }}</td></tr>
        @endif
        <tr><th>Sent</th><td>{{ \Illuminate\Support\Carbon::parse($req['created_at'])->timezone('Asia/Manila')->format('M j, Y g:i A') }}</td></tr>
    </table>

    @if ($req['status'] === 'pending')
        <form method="POST" action="{{ url('/signup/cancel') }}" onsubmit="return confirm('Cancel this request?');">
            @csrf
            <button type="submit" class="btn btn-light">Cancel request</button>
        </form>
    @elseif ($req['status'] === 'rejected')
        <a class="btn btn-primary" style="text-align:center" href="{{ url('/signup/company') }}">Send a new request</a>
    @else
        <a class="btn btn-primary" style="text-align:center" href="{{ url('/login') }}">Go to sign in</a>
    @endif
@endsection
