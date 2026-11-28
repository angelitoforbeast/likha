@extends('layouts.chatblast')

@section('title', 'Chatbot · Webhooks')
@section('heading', 'Webhooks')

@section('description')
    Where the flow's Webhook step posts an order. Each destination has a name, an https link, a key and a format. A flow's Webhook step picks one by name; nobody else sees its link or key. Only the last 4 characters of a key are ever shown.
@endsection

@section('actions')
    <a href="{{ route('chatbot.pages.index') }}" class="text-slate-600 hover:text-slate-900">Page settings</a>
@endsection

@section('content')
{{-- Spec 321: ang mga destination ng Webhook step (CEO lang). Ang TeleSMS ay mula sa server settings, hindi nababago rito. --}}
<div class="space-y-4">
    @if(session('status'))<p class="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800" role="status">{{ session('status') }}</p>@endif
    @if(session('error'))<p class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">{{ session('error') }}</p>@endif
    @if($errors->any())
        <div class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">
            @foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach
        </div>
    @endif

    <section class="cb-card p-3 text-sm">
        <h2 class="mb-1 font-semibold text-slate-900">TeleSMS <span class="ml-1 rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-600">Built in</span></h2>
        <dl class="grid grid-cols-[6rem_minmax(0,1fr)] gap-x-2 gap-y-0.5 text-xs text-slate-700">
            <dt class="text-slate-500">Format</dt><dd>{{ $formats['telesms'] }}</dd>
            <dt class="text-slate-500">Link</dt><dd class="break-all">{{ $telesms['url'] !== '' ? $telesms['url'] : 'not set' }}</dd>
            <dt class="text-slate-500">Key</dt><dd>{{ $telesms['last4'] !== '' ? '•••• ' . $telesms['last4'] : 'not set' }}</dd>
        </dl>
        <p class="mt-2 text-xs text-slate-500">Read-only: the link and key are the server's TeleSMS settings. The step posts through the same send as the automatic TeleSMS calls, so an order is posted once, whichever comes first. To move a page to the step: put a Webhook step (TeleSMS) in its flow where the order should go (for example after Encode order with "Wait for the result"), publish, then set the page's telesms.order_calls to off.</p>
    </section>

    @foreach($destinations as $d)
        <section class="cb-card p-3 text-sm">
            <form method="POST" action="{{ route('chatbot.webhooks.update', $d['id']) }}" class="grid grid-cols-1 gap-2 text-xs text-slate-600 sm:grid-cols-[12rem_minmax(0,1fr)_10rem] sm:items-end" autocomplete="off">
                @csrf
                <label class="flex min-w-0 flex-col">Name<input name="name" maxlength="60" value="{{ $d['name'] }}" class="mt-0.5 rounded border border-slate-300 px-1 py-1 text-sm text-gray-900"></label>
                <label class="flex min-w-0 flex-col">Link (https)<input name="url" maxlength="500" value="{{ $d['url'] }}" spellcheck="false" class="mt-0.5 rounded border border-slate-300 px-1 py-1 font-mono text-sm text-gray-900"></label>
                <label class="flex min-w-0 flex-col">Format
                    <select name="format" class="mt-0.5 rounded border border-slate-300 px-1 py-1 text-sm text-gray-900">
                        @foreach($formats as $k => $label)<option value="{{ $k }}" @selected($d['format'] === $k)>{{ $label }}</option>@endforeach
                    </select>
                </label>
                <label class="flex min-w-0 flex-col sm:col-span-2">Key<input name="key" type="password" maxlength="500" spellcheck="false" autocomplete="new-password" placeholder="{{ $d['secret'] === '' ? 'cannot be read: paste it again' : '•••• ' . $d['last4'] . ' (leave blank to keep)' }}" class="mt-0.5 rounded border border-slate-300 px-1 py-1 font-mono text-sm text-gray-900"></label>
                <button class="cb-btn cb-btn-primary justify-center">Save</button>
            </form>
            <form method="POST" action="{{ route('chatbot.webhooks.destroy', $d['id']) }}" class="mt-2" onsubmit="return confirm('Delete this destination? A flow step that posts to it goes to failed with &quot;Destination missing&quot;.')">
                @csrf @method('DELETE')
                <button class="cb-btn cb-btn-sm text-red-700">Delete</button>
            </form>
        </section>
    @endforeach

    @if(count($destinations) < $max)
        <section class="cb-card p-3 text-sm">
            <h2 class="mb-2 font-semibold text-slate-900">Add a destination</h2>
            <form method="POST" action="{{ route('chatbot.webhooks.store') }}" class="grid grid-cols-1 gap-2 text-xs text-slate-600 sm:grid-cols-[12rem_minmax(0,1fr)_10rem] sm:items-end" autocomplete="off">
                @csrf
                <label class="flex min-w-0 flex-col">Name<input name="name" maxlength="60" value="{{ old('name') }}" placeholder="e.g. Courier booking" class="mt-0.5 rounded border border-slate-300 px-1 py-1 text-sm text-gray-900"></label>
                <label class="flex min-w-0 flex-col">Link (https)<input name="url" maxlength="500" value="{{ old('url') }}" spellcheck="false" placeholder="https://…" class="mt-0.5 rounded border border-slate-300 px-1 py-1 font-mono text-sm text-gray-900"></label>
                <label class="flex min-w-0 flex-col">Format
                    <select name="format" class="mt-0.5 rounded border border-slate-300 px-1 py-1 text-sm text-gray-900">
                        @foreach($formats as $k => $label)<option value="{{ $k }}" @selected(old('format', 'order_json') === $k)>{{ $label }}</option>@endforeach
                    </select>
                </label>
                <label class="flex min-w-0 flex-col sm:col-span-2">Key (sent as "Authorization: Bearer …")<input name="key" type="password" maxlength="500" spellcheck="false" autocomplete="new-password" placeholder="Paste the key" class="mt-0.5 rounded border border-slate-300 px-1 py-1 font-mono text-sm text-gray-900"></label>
                <button class="cb-btn cb-btn-primary justify-center">Add</button>
            </form>
            <p class="mt-2 text-xs text-slate-500">Order JSON posts the order's external_id, source, shop_name, customer_name, customer_phone, item, cod_amount, province, city, barangay, address, details and ordered_at, with a 10 s timeout and one try; a failure goes out the step's failed port. Each order is posted at most once to each destination when it succeeds. The link must be https and must not point to a private or local address.</p>
        </section>
    @endif
</div>
@endsection
