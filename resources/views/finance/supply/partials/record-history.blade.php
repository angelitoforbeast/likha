{{-- History of one order or payment (Full, CEO): its supply_finance_logs rows, newest first. $logRows, $names.
     Every value is untrusted text and printed escaped. --}}
@php
  $actionLabel = [
    'order_created' => 'Order added', 'order_updated' => 'Order edited', 'order_delivered' => 'Marked delivered',
    'order_counted' => 'Counted', 'order_deleted' => 'Deleted', 'order_restored' => 'Restored',
    'payment_created' => 'Payment added', 'payment_updated' => 'Payment edited', 'payment_deleted' => 'Deleted',
    'payment_restored' => 'Restored', 'file_added' => 'File added', 'file_removed' => 'File removed',
  ];
  $events = collect($logRows)->groupBy(fn ($r) => $r->action . '|' . $r->created_at . '|' . $r->user_id);
@endphp
<section data-record-history>
  <h3 class="text-sm font-semibold text-gray-900">History</h3>
  @if ($events->isEmpty())
    <p class="mt-2 text-sm text-gray-500">No changes recorded.</p>
  @else
    <ol class="mt-2 space-y-3 border-l border-gray-200 pl-4">
      @foreach ($events as $rows)
        @php $first = $rows->first(); @endphp
        <li class="relative text-sm">
          <span class="absolute -left-[1.3rem] top-1.5 h-2 w-2 rounded-full bg-gray-300"></span>
          <div class="text-gray-800"><span class="font-semibold">{{ $actionLabel[$first->action] ?? $first->action }}</span>
            <span class="text-gray-500">by {{ $names[$first->user_id] ?? ($first->user_id ? '#' . $first->user_id : '—') }}</span></div>
          <div class="text-xs text-gray-500">{{ $first->created_at ? \Illuminate\Support\Carbon::parse($first->created_at)->timezone('Asia/Manila')->format('M j, Y g:i A') : '' }}</div>
          <ul class="mt-1 space-y-0.5 text-xs text-gray-600">
            @foreach ($rows as $r)
              @continue($r->field === '-' || ($r->old_value === null && $r->new_value === null))
              <li class="break-words"><span class="text-gray-400">{{ str_starts_with($r->field, 'file:') ? 'file' : $r->field }}:</span>
                @if ($r->old_value !== null)<span class="text-red-600 line-through decoration-red-300">{{ $r->old_value }}</span>@endif
                @if ($r->old_value !== null && $r->new_value !== null)<span class="text-gray-400">→</span>@endif
                @if ($r->new_value !== null)<span class="text-emerald-700">{{ $r->new_value }}</span>@endif
              </li>
            @endforeach
          </ul>
        </li>
      @endforeach
    </ol>
  @endif
</section>
