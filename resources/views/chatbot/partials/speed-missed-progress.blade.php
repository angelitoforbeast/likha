{{-- Spec 325: the numbers of one Missed replies send; the page refreshes this block while the send runs. --}}
@php
    $status = ['running' => 'Running', 'done' => 'Done', 'stopped' => 'Stopped'][$job['status']] ?? ucfirst((string) $job['status']);
    $left = max(0, (int) $job['total'] - (int) $job['pos']);
@endphp
<p class="text-sm" data-mr="status">
    <strong>{{ $status }}</strong> · started by {{ $job['by'] }} at {{ substr($job['started_at'], 0, 16) }}@if($job['finished_at']) · finished at {{ substr($job['finished_at'], 0, 16) }}@endif
    · window {{ $job['from'] }} to {{ $job['to'] }} · {{ implode(', ', array_values((array) $job['pages'])) }}
</p>
@if($job['stop_reason'])<p class="mt-1 text-sm text-red-700" role="alert" data-mr="stop">{{ $job['stop_reason'] }}</p>@endif
<dl class="mt-2 grid grid-cols-2 gap-2 text-sm sm:grid-cols-6">
    <div><dt class="text-xs text-slate-500">Customers</dt><dd data-mr="total">{{ number_format($job['total']) }}</dd></div>
    <div><dt class="text-xs text-slate-500">Sent</dt><dd data-mr="sent">{{ number_format($job['sent']) }}</dd></div>
    <div><dt class="text-xs text-slate-500">Failed</dt><dd data-mr="failed">{{ number_format($job['failed']) }}</dd></div>
    <div><dt class="text-xs text-slate-500">Skipped</dt><dd data-mr="skipped">{{ number_format($job['skipped']) }}</dd></div>
    <div><dt class="text-xs text-slate-500">Sending (waiting for the result)</dt><dd data-mr="sending">{{ number_format($job['sending']) }}</dd></div>
    <div><dt class="text-xs text-slate-500">Not reached yet</dt><dd data-mr="left">{{ number_format($left) }}</dd></div>
</dl>
@foreach(['failed_reasons' => 'Failed because', 'skipped_reasons' => 'Skipped because'] as $key => $label)
    @if(!empty($job[$key]))
    <div class="mt-2 text-sm" data-mr="{{ $key }}">
        <p class="text-xs text-slate-500">{{ $label }}</p>
        <ul class="list-disc pl-5">
            @foreach(collect($job[$key])->sortDesc() as $why => $n)<li>{{ $why }}: {{ number_format($n) }}</li>@endforeach
        </ul>
    </div>
    @endif
@endforeach
