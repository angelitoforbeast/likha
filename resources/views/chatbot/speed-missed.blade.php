@extends('layouts.chatblast')

@section('title', 'Chatbot · Missed replies')
@section('heading', 'Missed replies')

@section('description')
    Customers whose message got no reply (the reply failed or never went out), for example during a bot outage. Choose the window and the pages, look at the preview, then send: each customer gets the Main Flow again (from Start, or the question that never reached them), 200 customers a minute, the least time left first. Nobody outside Messenger's 24-hour window is messaged.
@endsection

@php
    $cols = ['unanswered' => 'Unanswered'] + \App\Services\Chatbot\MissedReplies::BUCKETS;
    $running = $current && $current['status'] === 'running';
@endphp

@section('content')
<div class="shrink-0 space-y-5 pb-6">
    <nav class="flex flex-wrap items-center gap-2 text-sm" aria-label="Back"><a href="{{ route('chatbot.speed') }}" class="cb-btn">← Speed</a></nav>

    @if($notice)<p class="text-sm text-slate-700" role="status" data-mr-notice>{{ $notice }}</p>@endif

    @if($current)
    <section aria-labelledby="h-mr-job">
        <h2 id="h-mr-job" class="mb-1 text-base font-semibold">{{ $running ? 'Sending now' : 'Last send' }}</h2>
        <div class="cb-card p-3" data-mr-progress="{{ route('chatbot.speed.missed.progress', ['job' => $current['id']]) }}" data-mr-status="{{ $current['status'] }}">
            @include('chatbot.partials.speed-missed-progress', ['job' => $current])
        </div>
        @if($running)
        <form method="POST" action="{{ route('chatbot.speed.missed.stop') }}" class="mt-2" data-mr-stop onsubmit="return confirm('Stop this send? Customers not reached yet get nothing.');">
            @csrf
            <input type="hidden" name="job" value="{{ $current['id'] }}">
            <button class="cb-btn">Stop</button>
            <span class="ml-2 text-xs text-slate-500">This refreshes every 5 seconds until the send is done. You can leave or reload the page: the send goes on.</span>
        </form>
        @endif
    </section>
    @endif

    <form method="GET" action="{{ route('chatbot.speed.missed') }}" class="cb-filters space-y-3 text-sm" aria-label="Window">
        <div class="flex flex-wrap items-end gap-3">
            <label class="flex flex-col text-xs">From (Manila)<input type="datetime-local" name="from" value="{{ $form['from'] }}" required class="border px-2 py-1 text-sm text-gray-900"></label>
            <label class="flex flex-col text-xs">To (Manila)<input type="datetime-local" name="to" value="{{ $form['to'] }}" required class="border px-2 py-1 text-sm text-gray-900"></label>
            <button class="cb-btn cb-btn-primary">Preview</button>
        </div>
        <fieldset class="text-xs">
            <legend class="mb-1">Pages (at most a 48-hour window)</legend>
            <label class="mr-3 inline-flex items-center gap-1 font-medium"><input type="checkbox" data-mr-all> All pages</label>
            @foreach($pages as $name => $id)
                <label class="mr-3 inline-flex items-center gap-1"><input type="checkbox" name="pages[]" value="{{ $id }}" data-mr-page @checked(in_array((string) $id, $form['pages'], true))> {{ $name }}</label>
            @endforeach
        </fieldset>
    </form>

    @if($error)<p class="text-sm text-red-700" role="alert" data-mr-error>{{ $error }}</p>@endif

    @if($preview)
    <section aria-labelledby="h-mr-preview">
        <h2 id="h-mr-preview" class="mb-1 text-base font-semibold">Preview</h2>
        <p class="text-sm" data-mr-first-close>
            @if($preview['total']['first_close'])First window closes at {{ $preview['total']['first_close'] }} (Manila). Sending stops 1 hour before each customer's window closes.
            @else No customer is still within 24 hours. @endif
        </p>
        <div class="cb-card mt-2 overflow-x-auto">
            <table class="cb-table min-w-[56rem]" data-table="missed">
                <thead><tr><th>Page</th>@foreach($cols as $c)<th class="!text-right">{{ $c }}</th>@endforeach<th class="!text-right">First window closes</th></tr></thead>
                <tbody>
                @foreach($preview['pages'] as $r)
                    <tr data-mr-page-row="{{ $r['page_id'] }}"><td>{{ $r['page'] }}</td>@foreach($cols as $k => $c)<td class="text-right tabular-nums" data-mr-col="{{ $k }}">{{ number_format($r[$k]) }}</td>@endforeach<td class="text-right tabular-nums">{{ $r['first_close'] ?? '—' }}</td></tr>
                @endforeach
                </tbody>
                <tfoot><tr class="font-semibold" data-mr-page-row="total"><td>Total</td>@foreach($cols as $k => $c)<td class="text-right tabular-nums" data-mr-col="{{ $k }}">{{ number_format($preview['total'][$k]) }}</td>@endforeach<td class="text-right tabular-nums">{{ $preview['total']['first_close'] ?? '—' }}</td></tr></tfoot>
            </table>
        </div>
        <p class="mt-1 text-xs text-slate-500">Each customer is counted once, under the first of these that applies, left to right. Only "Still within 24h" is sent. A customer who got a reply to a later message is still counted (a double is fine); one who ordered is not.</p>
        @php $n = (int) $preview['total']['within']; @endphp
        <form method="POST" action="{{ route('chatbot.speed.missed.send') }}" class="mt-3" data-mr-send onsubmit="if (!confirm('Send the Main Flow to {{ number_format($n) }} customers now?')) return false; this.querySelector('button').disabled = true;">
            @csrf
            <input type="hidden" name="from" value="{{ $form['from'] }}">
            <input type="hidden" name="to" value="{{ $form['to'] }}">
            @foreach($form['pages'] as $id)<input type="hidden" name="pages[]" value="{{ $id }}">@endforeach
            <button class="cb-btn cb-btn-primary" @disabled($n === 0 || $running)>Send to {{ number_format($n) }} customers</button>
            @if($running)<span class="ml-2 text-xs text-slate-500">A send is running: wait for it to finish.</span>@endif
        </form>
    </section>
    @endif

    @php $past = array_values(array_filter($jobs, fn ($j) => $j['status'] !== 'running')); @endphp
    @if($past)
    <section aria-labelledby="h-mr-jobs">
        <h2 id="h-mr-jobs" class="mb-1 text-base font-semibold">Past sends</h2>
        <div class="cb-card overflow-x-auto">
            <table class="cb-table min-w-[56rem]" data-table="missed-jobs">
                <thead><tr><th>Started</th><th>By</th><th>Window</th><th>Pages</th><th class="!text-right">Customers</th><th class="!text-right">Sent</th><th class="!text-right">Failed</th><th class="!text-right">Skipped</th><th>Status</th></tr></thead>
                <tbody>
                @foreach($past as $j)
                    <tr data-mr-job="{{ $j['id'] }}">
                        <td class="tabular-nums">{{ substr($j['started_at'], 0, 16) }}</td><td>{{ $j['by'] }}</td><td class="tabular-nums">{{ $j['from'] }} to {{ $j['to'] }}</td>
                        <td>{{ implode(', ', array_values((array) $j['pages'])) }}</td>
                        <td class="text-right tabular-nums">{{ number_format($j['total']) }}</td><td class="text-right tabular-nums">{{ number_format($j['sent']) }}</td>
                        <td class="text-right tabular-nums">{{ number_format($j['failed']) }}</td><td class="text-right tabular-nums">{{ number_format($j['skipped']) }}</td>
                        <td>{{ ucfirst($j['status']) }}@if($j['stop_reason']): {{ $j['stop_reason'] }}@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </section>
    @endif
</div>
@endsection

@push('scripts')
<script>
(() => {
    const all = document.querySelector('[data-mr-all]');
    const boxes = [...document.querySelectorAll('[data-mr-page]')];
    if (all) {
        all.checked = boxes.length > 0 && boxes.every(b => b.checked);
        all.addEventListener('change', () => boxes.forEach(b => { b.checked = all.checked; }));
    }
    // The running send's numbers, every 5 s until it is done; then the page reloads to list it with the past sends.
    const box = document.querySelector('[data-mr-progress]');
    if (!box || box.dataset.mrStatus !== 'running') return;
    const load = async () => {
        try {
            const r = await fetch(box.dataset.mrProgress, { headers: { Accept: 'application/json' } });
            const j = await r.json();
            if (j.html) box.innerHTML = j.html;
            if (j.job && j.job.status === 'running') setTimeout(load, 5000); else location.reload();
        } catch (e) {
            setTimeout(load, 10000);
        }
    };
    setTimeout(load, 5000);
})();
</script>
@endpush
