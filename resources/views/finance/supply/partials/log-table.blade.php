{{-- Rows of supply_finance_logs: $logRows (iterable), $names [user_id => name], $supplierNames [supplier_id => name].
     Every value is untrusted text (names, notes, file names) and is printed escaped. --}}
@php
  $actionLabel = [
    'supplier_created' => 'Supplier added', 'supplier_updated' => 'Supplier edited',
    'order_created' => 'Order added', 'order_updated' => 'Order edited', 'order_delivered' => 'Marked delivered',
    'order_counted' => 'Counted', 'order_deleted' => 'Order deleted', 'order_restored' => 'Order restored',
    'payment_created' => 'Payment added', 'payment_updated' => 'Payment edited', 'payment_deleted' => 'Payment deleted',
    'payment_restored' => 'Payment restored', 'file_added' => 'File added', 'file_removed' => 'File removed',
    'access_granted' => 'Access given', 'access_changed' => 'Access changed', 'access_removed' => 'Access removed',
  ];
  $actionClass = fn ($a) => str_contains($a, 'deleted') || str_contains($a, 'removed') ? 'bg-red-100 text-red-700'
      : (str_contains($a, 'created') || str_contains($a, 'added') || str_contains($a, 'granted') ? 'bg-emerald-100 text-emerald-700'
      : (str_contains($a, 'restored') ? 'bg-indigo-100 text-indigo-700' : 'bg-slate-100 text-slate-700'));
@endphp
<div class="overflow-x-auto rounded-xl border border-slate-200">
  <table class="min-w-full text-sm">
    <thead class="bg-slate-100 text-[11px] uppercase text-slate-500">
      <tr>
        <th class="px-3 py-2 text-left font-semibold">When</th>
        <th class="px-3 py-2 text-left font-semibold">Who</th>
        <th class="px-3 py-2 text-left font-semibold">Action</th>
        <th class="px-3 py-2 text-left font-semibold">Record</th>
        <th class="px-3 py-2 text-left font-semibold">Field</th>
        <th class="px-3 py-2 text-left font-semibold">Old → New</th>
      </tr>
    </thead>
    <tbody class="divide-y divide-slate-100">
      @forelse ($logRows as $r)
        <tr class="align-top">
          <td class="px-3 py-1.5 whitespace-nowrap text-slate-500">{{ $r->created_at ? \Illuminate\Support\Carbon::parse($r->created_at)->timezone('Asia/Manila')->format('M j, Y g:i A') : '—' }}</td>
          <td class="px-3 py-1.5 whitespace-nowrap">
            <div class="text-slate-700">{{ $names[$r->user_id] ?? ($r->user_id ? '#' . $r->user_id : '—') }}</div>
            @if ($r->role)<div class="text-[10px] text-slate-400">{{ $r->role }}</div>@endif
          </td>
          <td class="px-3 py-1.5 whitespace-nowrap"><span class="rounded-full px-2 py-0.5 text-[10px] font-semibold {{ $actionClass($r->action) }}">{{ $actionLabel[$r->action] ?? $r->action }}</span></td>
          <td class="px-3 py-1.5">
            @if ($r->entity === 'access')
              <span class="text-slate-700">user: {{ $names[$r->entity_id] ?? '#' . $r->entity_id }}</span>
            @else
              <span class="text-slate-500">{{ $r->entity }} #{{ $r->entity_id }}</span>
              @if ($r->supplier_id)
                <div class="text-[11px]"><a href="{{ route('finance.supply.show', $r->supplier_id) }}" class="text-indigo-600 hover:underline">{{ $supplierNames[$r->supplier_id] ?? ('supplier #' . $r->supplier_id) }}</a></div>
              @endif
            @endif
          </td>
          <td class="px-3 py-1.5 text-slate-600">{{ str_starts_with($r->field, 'file:') ? 'file' : $r->field }}</td>
          <td class="px-3 py-1.5 text-slate-700 break-words max-w-[22rem]">
            @if ($r->old_value !== null)<span class="text-red-600 line-through decoration-red-300">{{ $r->old_value }}</span>@endif
            @if ($r->old_value !== null && $r->new_value !== null)<span class="text-slate-400"> → </span>@endif
            @if ($r->new_value !== null)<span class="text-emerald-700">{{ $r->new_value }}</span>@endif
          </td>
        </tr>
      @empty
        <tr><td colspan="6" class="px-3 py-8 text-center text-slate-400">Wala pang naitalang pagbabago.</td></tr>
      @endforelse
    </tbody>
  </table>
</div>
