<x-layout>
  <x-slot name="title">Suppliers — Supply Finance</x-slot>
  <x-slot name="heading">Supply Finance</x-slot>

  @php
    $peso = fn ($n) => '₱' . number_format((float) $n, 2);
    $cols = 'lg:grid-cols-[minmax(0,1.6fr)_minmax(0,0.8fr)_9rem_minmax(0,1fr)_7.5rem_5rem_6rem]';
  @endphp

  <div data-page="suppliers" x-data>
    @include('finance.supply.partials.shell')

    <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
      <p class="text-sm text-gray-500">{{ $rows->count() }} {{ $rows->count() === 1 ? 'supplier' : 'suppliers' }}, highest balance first.</p>
      <p class="text-sm text-gray-600">Total payable <span class="ml-1 text-lg font-semibold {{ $totalPayable > 0 ? 'text-red-600' : 'text-gray-900' }}">{{ $peso($totalPayable) }}</span></p>
    </div>

    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white" data-supplier-list>
      <div class="hidden gap-x-4 border-b border-gray-200 bg-gray-50 px-4 py-2.5 text-xs font-semibold uppercase tracking-wide text-gray-500 lg:grid {{ $cols }}">
        <div>Supplier</div><div>Terms</div><div class="text-right">Balance</div><div>Paid</div><div>Last delivery</div><div class="text-right">Orders</div><div></div>
      </div>
      @forelse ($rows as $r)
        @php $idle = $r['orders'] === 0 && $r['payments'] === 0; @endphp
        <div data-supplier-row="{{ $r['id'] }}" @if ($idle) data-idle @endif
             class="grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 gap-y-1 border-b border-gray-100 px-4 py-3 text-sm last:border-b-0 lg:items-center {{ $cols }} {{ $idle ? 'bg-gray-50/60 text-gray-400' : '' }}">
          <div class="min-w-0">
            <a href="{{ route('finance.supply.show', $r['id']) }}" class="block truncate font-semibold {{ $idle ? 'text-gray-500' : 'text-gray-900' }} hover:text-blue-700 hover:underline">{{ $r['name'] }}</a>
            <div class="truncate text-xs {{ $idle ? 'text-gray-400' : 'text-gray-500' }}">{{ $r['contact'] ?: 'No contact' }}<span class="lg:hidden">@if ($r['terms']) · {{ $r['terms'] }}@endif</span></div>
          </div>
          <div class="hidden truncate lg:block {{ $idle ? '' : 'text-gray-600' }}">{{ $r['terms'] ?: '—' }}</div>
          <div class="text-right" data-balance>
            @if (round($r['balance'], 2) > 0)
              <span class="text-base font-semibold text-red-600">{{ $peso($r['balance']) }}</span>
            @elseif (round($r['balance'], 2) == 0.0)
              <span class="inline-flex items-center gap-1.5 font-medium {{ $idle ? 'text-gray-400' : 'text-emerald-700' }}"><i class="fa-solid fa-circle-check"></i> {{ $peso(0) }}</span>
            @else
              <span class="font-semibold text-blue-700" title="Paid more than delivered: the supplier owes this back or it is credit">{{ $peso($r['balance']) }}</span>
            @endif
          </div>
          <div class="col-span-2 lg:col-span-1">
            @if ($r['paid_share'] !== null)
              @php $pct = $r['paid_share'] * 100; @endphp
              <div class="flex items-center gap-2" title="Paid {{ $peso($r['paid']) }} of {{ $peso($r['delivered'] + $r['opening']) }} (delivered + opening)">
                <div class="h-2 flex-1 overflow-hidden rounded-full bg-gray-100"><div class="h-2 rounded-full bg-emerald-500" style="width: {{ min(100, max(0, round($pct))) }}%"></div></div>
                <span class="w-11 shrink-0 text-right text-xs font-medium text-gray-600">{{ number_format($pct, 0) }}%</span>
              </div>
            @else
              <span class="text-xs">Nothing delivered yet</span>
            @endif
          </div>
          <div class="text-xs lg:text-sm {{ $idle ? '' : 'text-gray-600' }}"><span class="lg:hidden">Last delivery </span>{{ $r['last_delivery'] ? $r['last_delivery']->format('M j, Y') : '—' }}</div>
          <div class="text-right text-xs lg:text-sm {{ $idle ? '' : 'text-gray-600' }}">{{ $r['orders'] }}<span class="lg:hidden"> {{ $r['orders'] === 1 ? 'order' : 'orders' }}</span></div>
          <div class="col-span-2 flex justify-end lg:col-span-1">
            @if ($can['full'])
              <button type="button" data-pay="{{ $r['id'] }}" @click="$dispatch('supply-new', { form: 'payment', supplier: {{ $r['id'] }} })"
                      class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50">
                <i class="fa-solid fa-money-bill-wave text-xs"></i> Pay</button>
            @endif
          </div>
        </div>
      @empty
        <div class="px-4 py-12 text-center">
          <i class="fa-solid fa-truck text-2xl text-gray-300"></i>
          <p class="mt-2 text-sm font-medium text-gray-700">No suppliers yet.</p>
          @if ($can['encode'])<p class="mt-1 text-sm text-gray-500">Use <b>New</b> → New supplier to add one.</p>@endif
        </div>
      @endforelse
    </div>

    @include('finance.supply.partials.new-forms')
  </div>
</x-layout>
