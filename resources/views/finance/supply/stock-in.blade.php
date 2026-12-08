<x-layout>
  <x-slot name="title">Stock-in — Supply Finance</x-slot>
  <x-slot name="heading">Supply Finance</x-slot>

  @php
    $peso = fn ($n) => '₱' . number_format((float) $n, 2);
    $hasFilters = (bool) array_filter($filters);
    $totalVar = (int) $totals->received - (int) $totals->ordered;
  @endphp

  <div data-page="stock-in" x-data>
    @include('finance.supply.partials.shell')

    <form method="GET" action="{{ route('finance.supply.stock-in') }}" class="mb-3 flex flex-wrap items-end gap-2">
      <label class="flex flex-col text-xs font-medium text-gray-500">Supplier
        <select name="supplier" class="mt-1 h-9 min-w-[10rem] rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-800">
          <option value="">All suppliers</option>
          @foreach ($supplierOptions as $s)
            <option value="{{ $s->id }}" @selected($filters['supplier'] === $s->id)>{{ $s->name }}</option>
          @endforeach
        </select>
      </label>
      <label class="flex flex-col text-xs font-medium text-gray-500">Counted from
        <input type="date" name="from" value="{{ $filters['from'] }}" class="mt-1 h-9 rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-800">
      </label>
      <label class="flex flex-col text-xs font-medium text-gray-500">To
        <input type="date" name="to" value="{{ $filters['to'] }}" class="mt-1 h-9 rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-800">
      </label>
      <button class="h-9 rounded-lg border border-gray-300 bg-white px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50">Apply</button>
      @if ($hasFilters)<a href="{{ route('finance.supply.stock-in') }}" class="h-9 px-1 text-sm leading-9 text-blue-600 hover:underline">Clear</a>@endif
      <span class="ml-auto self-center text-sm text-gray-500">{{ number_format((int) $totals->lines) }} counted {{ (int) $totals->lines === 1 ? 'line' : 'lines' }}</span>
    </form>

    @if ((int) $totals->lines === 0)
      <div class="rounded-xl border border-gray-200 bg-white px-4 py-12 text-center" data-empty>
        <i class="fa-solid fa-boxes-stacked text-2xl text-gray-300"></i>
        <p class="mt-2 text-sm font-medium text-gray-700">{{ $hasFilters ? 'No counted lines match these filters.' : 'Nothing has been counted yet.' }}</p>
        @unless ($hasFilters)<p class="mt-1 text-sm text-gray-500">A delivery shows here once someone counts it in Transactions.</p>@endunless
      </div>
    @else
      <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white" data-stock-in>
        <table class="min-w-[52rem] w-full text-sm">
          <thead class="bg-gray-50 text-xs font-semibold uppercase tracking-wide text-gray-500">
            <tr>
              <th class="px-4 py-2.5 text-left">Counted</th><th class="px-4 py-2.5 text-left">Supplier</th><th class="px-4 py-2.5 text-left">Item</th>
              <th class="px-4 py-2.5 text-right">Ordered</th><th class="px-4 py-2.5 text-right">Received</th><th class="px-4 py-2.5 text-right">Variance</th>
              <th class="px-4 py-2.5 text-right">Unit cost</th><th class="px-4 py-2.5 text-right">Line total</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            @foreach ($lines as $l)
              @php $v = (int) $l->received_qty - (int) $l->ordered_qty; @endphp
              <tr>
                <td class="whitespace-nowrap px-4 py-2.5 text-gray-700">{{ $l->counted_at ? \Illuminate\Support\Carbon::parse($l->counted_at, config('app.timezone'))->timezone('Asia/Manila')->format('M j, Y') : '—' }}</td>
                <td class="px-4 py-2.5"><a href="{{ route('finance.supply.show', $l->supplier_id) }}#tx-order-{{ $l->order_id }}" class="text-gray-900 hover:text-blue-700 hover:underline">{{ $l->supplier_name }}</a></td>
                <td class="px-4 py-2.5 text-gray-800">{{ $l->item_name }}</td>
                <td class="px-4 py-2.5 text-right text-gray-600">{{ number_format((int) $l->ordered_qty) }}</td>
                <td class="px-4 py-2.5 text-right font-semibold text-gray-900">{{ number_format((int) $l->received_qty) }}</td>
                <td class="px-4 py-2.5 text-right font-semibold {{ $v === 0 ? 'text-emerald-700' : ($v < 0 ? 'text-red-600' : 'text-amber-600') }}">
                  @if ($v === 0)<i class="fa-solid fa-check text-xs" aria-label="matches"></i>@else{{ $v > 0 ? '+' . $v : '−' . abs($v) }}@endif</td>
                <td class="whitespace-nowrap px-4 py-2.5 text-right text-gray-600">{{ $peso($l->unit_cost) }}</td>
                <td class="whitespace-nowrap px-4 py-2.5 text-right text-gray-900">{{ $peso($l->line_total) }}</td>
              </tr>
            @endforeach
          </tbody>
          <tfoot class="border-t border-gray-200 bg-gray-50 font-semibold text-gray-900" data-totals>
            <tr>
              <td class="px-4 py-3" colspan="3">Total{{ $lines->hasPages() ? ' (all pages)' : '' }}</td>
              <td class="px-4 py-3 text-right">{{ number_format((int) $totals->ordered) }}</td>
              <td class="px-4 py-3 text-right">{{ number_format((int) $totals->received) }}</td>
              <td class="px-4 py-3 text-right {{ $totalVar === 0 ? 'text-emerald-700' : ($totalVar < 0 ? 'text-red-600' : 'text-amber-600') }}">{{ $totalVar === 0 ? '0' : ($totalVar > 0 ? '+' . $totalVar : '−' . abs($totalVar)) }}</td>
              <td></td>
              <td class="whitespace-nowrap px-4 py-3 text-right">{{ $peso($totals->total) }}</td>
            </tr>
          </tfoot>
        </table>
      </div>
      @if ($lines->hasPages())<div class="mt-3">{{ $lines->onEachSide(1)->links() }}</div>@endif
    @endif

    @include('finance.supply.partials.new-forms')
  </div>
</x-layout>
