{{-- Transactions list (spec 365; spec 423: the owner's sheet). One row per order item line and one per payment, newest
     first: Date | Item | Supplier | Qty | Boxes | Pcs/box | Price/pc | Total | Status | Payment. A table on wide
     screens (xl) with a header that sticks under the top bar; stacked rows on a phone. A click on any line of an order
     opens the order's detail under its lines.
     Needs $tx (paginator of {kind, model}), $txRows (SupplyLines::rows of the page), $txFilters, $txHistory,
     $fileNames, $names, $can, $filterUrl and $showSupplier (false on a supplier page, where the list is that
     supplier's). Every value is escaped. --}}
@php
  // A negative amount (a discount line) shows as −₱x, in the rows and the detail alike.
  $peso = fn ($n) => ((float) $n < 0 ? '−' : '') . '₱' . number_format(abs((float) $n), 2);
  $fmtDate = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('M j, Y') : '—';
  $num = fn ($v) => \App\Services\SupplyFinance\SupplyLines::number($v === null ? null : (float) $v);
  $showSupplier = $showSupplier ?? true;
  $cols = $showSupplier
      ? 'xl:grid-cols-[6.25rem_minmax(0,2.2fr)_minmax(0,1.3fr)_4.5rem_4.5rem_4.5rem_6.5rem_7.5rem_minmax(6.5rem,0.8fr)_minmax(8.5rem,1fr)]'
      : 'xl:grid-cols-[6.25rem_minmax(0,2.6fr)_4.5rem_4.5rem_4.5rem_6.5rem_7.5rem_minmax(6.5rem,0.8fr)_minmax(8.5rem,1fr)]';
  $chips = ['all' => 'All', 'orders' => 'Orders', 'payments' => 'Payments', 'uncounted' => 'Not counted'];
  $statusPill = [
    'ordered'   => 'bg-gray-100 text-gray-700',
    'delivered' => 'bg-amber-100 text-amber-800',
    'counted'   => 'bg-emerald-100 text-emerald-800',
  ];
  $payPill = [
    'paid'    => 'bg-emerald-100 text-emerald-800',
    'partial' => 'bg-amber-100 text-amber-800',
    'unpaid'  => 'bg-red-100 text-red-700',
    'not_due' => 'bg-gray-100 text-gray-600',
  ];
  $hasFilters = $txFilters['type'] !== 'all' || ($showSupplier && $txFilters['supplier']) || $txFilters['from'] || $txFilters['to'];
  $rowsByRecord = collect($txRows)->groupBy('record');
  $today = \Illuminate\Support\Carbon::now('Asia/Manila')->toDateString();
@endphp

{{-- Filters: chips, supplier, date range; all kept in the URL. --}}
<div class="mb-3 flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between" data-tx-filters>
  <div class="no-scrollbar -mx-1 flex gap-1.5 overflow-x-auto px-1" role="group" aria-label="Show">
    @foreach ($chips as $key => $label)
      <a href="{{ request()->fullUrlWithQuery(['type' => $key === 'all' ? null : $key, 'page' => null]) }}" data-chip="{{ $key }}"
         @if ($txFilters['type'] === $key) aria-current="true" @endif
         class="inline-flex h-9 shrink-0 items-center rounded-full border px-4 text-sm font-medium
                {{ $txFilters['type'] === $key ? 'border-gray-900 bg-gray-900 text-white' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50' }}">{{ $label }}</a>
    @endforeach
  </div>

  <form method="GET" action="{{ $filterUrl }}" class="flex flex-wrap items-end gap-2">
    @if ($txFilters['type'] !== 'all')<input type="hidden" name="type" value="{{ $txFilters['type'] }}">@endif
    @if ($txFilters['deleted'])<input type="hidden" name="deleted" value="1">@endif
    @if ($showSupplier)
      <label class="flex flex-col text-xs font-medium text-gray-500">Supplier
        <select name="supplier" class="mt-1 h-9 min-w-[10rem] rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-800">
          <option value="">All suppliers</option>
          @foreach ($supplierOptions as $s)
            <option value="{{ $s->id }}" @selected($txFilters['supplier'] === $s->id)>{{ $s->name }}</option>
          @endforeach
        </select>
      </label>
    @endif
    <label class="flex flex-col text-xs font-medium text-gray-500">From
      <input type="date" name="from" value="{{ $txFilters['from'] }}" class="mt-1 h-9 rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-800">
    </label>
    <label class="flex flex-col text-xs font-medium text-gray-500">To
      <input type="date" name="to" value="{{ $txFilters['to'] }}" class="mt-1 h-9 rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-800">
    </label>
    <button class="h-9 rounded-lg border border-gray-300 bg-white px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50">Apply</button>
    @if ($hasFilters)
      <a href="{{ $filterUrl }}{{ $txFilters['deleted'] ? '?deleted=1' : '' }}" class="h-9 px-1 text-sm leading-9 text-blue-600 hover:underline">Clear</a>
    @endif
    @if ($can['full'])
      <a href="{{ request()->fullUrlWithQuery(['deleted' => $txFilters['deleted'] ? null : 1, 'page' => null]) }}" data-show-deleted
         class="h-9 px-1 text-sm leading-9 text-gray-500 hover:text-gray-800 hover:underline">
        <i class="fa-regular {{ $txFilters['deleted'] ? 'fa-eye-slash' : 'fa-eye' }} text-xs"></i> {{ $txFilters['deleted'] ? 'Hide deleted' : 'Show deleted' }}</a>
    @endif
  </form>
</div>

{{-- No overflow on this box: an overflow box would be the header's scroll container and the header could not stick. --}}
<div class="rounded-xl border border-gray-200 bg-white" data-tx-list>
  {{-- Column heads (wide screens): stuck under the fixed top bar (4rem) while the list scrolls. --}}
  <div class="sticky top-16 z-20 hidden gap-x-3 rounded-t-xl border-b border-gray-200 bg-gray-50 px-4 py-2.5 text-xs font-semibold uppercase tracking-wide text-gray-500 shadow-[0_1px_0_rgb(229_231_235)] xl:grid {{ $cols }}" data-tx-head>
    <div>Date</div><div>Item</div>
    @if ($showSupplier)<div>Supplier</div>@endif
    <div class="text-right">Qty</div><div class="text-right">Boxes</div><div class="text-right">Pcs/box</div><div class="text-right">Price/pc</div>
    <div class="text-right">Total</div><div>Status</div><div>Payment</div>
  </div>

  @forelse ($tx as $r)
    @php
      $isOrder = $r->kind === 'order';
      $m = $r->model;
      $deleted = $m->deleted_at !== null;
      $key = $r->kind . '-' . $m->id;
      $lines = $rowsByRecord->get($key, collect());
    @endphp
    {{-- One record: its lines, then its detail. scroll-mt keeps an anchored record clear of the sticky header. --}}
    <div id="tx-{{ $key }}" data-tx="{{ $key }}" class="scroll-mt-32 border-b border-gray-100 last:rounded-b-xl last:border-b-0 {{ $deleted ? 'bg-gray-50' : '' }}"
         x-data="{ open: location.hash === '#tx-{{ $key }}', countOpen: false, editOpen: false }">
      @foreach ($lines as $i => $l)
        @php
          $isPay = $l['kind'] === 'payment';
          $state = $l['payment_state'];
        @endphp
        <div role="button" tabindex="0" :aria-expanded="open" @click="open = !open" @keydown.enter.self="open = !open" data-line="{{ $l['kind'] }}"
             class="grid cursor-pointer grid-cols-[minmax(0,1fr)_auto] gap-x-3 gap-y-0.5 px-4 py-2.5 text-sm hover:bg-gray-50 focus:bg-gray-50 focus:outline-none xl:items-center xl:gap-y-0 {{ $cols }} {{ $i > 0 ? 'border-t border-dashed border-gray-100' : '' }} {{ $deleted ? 'opacity-60' : '' }}">

          {{-- Item --}}
          <div class="min-w-0 [grid-area:1/1/2/2] xl:order-2 xl:[grid-area:auto]">
            @if ($isPay)
              <span class="inline-flex items-center gap-1.5 font-medium text-emerald-700"><i class="fa-solid fa-money-bill-wave text-xs" aria-hidden="true"></i>Payment</span>
              <span class="break-words text-gray-600">@if ($l['method']) · {{ $l['method'] }}@endif @if ($l['reference_no'])· Ref {{ $l['reference_no'] }}@endif @if ($l['notes'] ?? null)· {{ $l['notes'] }}@endif</span>
            @elseif ($l['kind'] === 'no_items')
              <span class="italic text-gray-500">(no items)</span>
            @else
              <span class="break-words font-medium text-gray-900">{{ $l['item'] }}</span>
            @endif
            @if ($isOrder && $i === 0 && $l['order_no'])<span class="ml-1 text-xs text-gray-500">{{ $l['order_no'] }}</span>@endif
            @if ($deleted && $i === 0)<span class="ml-1 rounded bg-red-100 px-1.5 py-0.5 text-xs font-semibold text-red-700">Deleted</span>@endif
          </div>

          {{-- Total --}}
          <div class="whitespace-nowrap text-right [grid-area:1/2/2/3] xl:order-8 xl:[grid-area:auto]" data-amount>
            @if ($isPay)
              <span class="font-semibold text-emerald-700">−{{ $peso($l['total']) }}</span>
            @elseif ($l['status'] === 'ordered')
              <span class="text-gray-400" title="Not delivered yet: not in the balance">{{ $peso($l['total']) }}</span>
            @else
              <span class="font-semibold text-gray-900">{{ $peso($l['total']) }}</span>
            @endif
          </div>

          {{-- Date, supplier, qty, boxes, pcs/box, price: one line on a phone, six columns on a wide screen --}}
          <div class="flex min-w-0 flex-wrap items-center gap-x-2 text-xs text-gray-500 [grid-area:2/1/3/2] xl:contents xl:text-sm">
            <div class="whitespace-nowrap xl:order-1 xl:text-gray-700">{{ $fmtDate($l['date']) }}</div>
            @if ($showSupplier)
              <div class="min-w-0 xl:order-3">
                <a href="{{ route('finance.supply.show', $l['supplier_id']) }}" @click.stop class="break-words font-medium text-gray-700 hover:text-blue-700 hover:underline xl:text-gray-900">{{ $l['supplier'] ?? '—' }}</a>
              </div>
            @endif
            <div class="whitespace-nowrap xl:order-4 xl:text-right xl:text-gray-800" data-qty>@if ($l['qty'] !== null)<span class="xl:hidden">Qty</span> {{ number_format($l['qty']) }}@endif</div>
            <div class="whitespace-nowrap xl:order-5 xl:text-right xl:text-gray-800" data-boxes>@if ($l['boxes'] !== null)<span class="xl:hidden">· Boxes</span> {{ $num($l['boxes']) }}@endif</div>
            <div class="whitespace-nowrap xl:order-6 xl:text-right xl:text-gray-600" data-pcs>@if ($l['pcs_per_box'] !== null)<span class="xl:hidden">({{ $l['pcs_per_box'] }}/box)</span><span class="hidden xl:inline">{{ number_format($l['pcs_per_box']) }}</span>@endif</div>
            <div class="whitespace-nowrap xl:order-7 xl:text-right xl:text-gray-600" data-price>@if ($l['price'] !== null)<span class="xl:hidden">@</span> {{ $peso($l['price']) }}@endif</div>
          </div>

          {{-- Status and payment: under the total on a phone, two columns on a wide screen --}}
          <div class="flex flex-wrap items-center justify-end gap-x-1.5 gap-y-0.5 [grid-area:2/2/3/3] xl:contents">
            <div class="min-w-0 xl:order-9" data-status>
              @if ($isPay)
                <span class="text-xs text-gray-500">Payment</span>
              @else
                <span class="inline-flex flex-wrap items-center gap-x-1.5 gap-y-0.5">
                  <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $statusPill[$l['status']] ?? 'bg-gray-100 text-gray-700' }}">{{ ucfirst($l['status']) }}</span>
                  @if ($l['received'] !== null)
                    <span class="text-xs text-gray-600" title="Received / ordered">{{ $l['received'] }} / {{ $l['qty'] }}</span>
                    @if ($l['variance'] !== 0)
                      <span class="text-xs font-semibold {{ $l['variance'] < 0 ? 'text-red-600' : 'text-amber-600' }}" data-variance>{{ $l['variance'] > 0 ? '+' . $l['variance'] : '−' . abs($l['variance']) }}</span>
                    @else
                      <i class="fa-solid fa-check text-xs text-emerald-600" aria-label="matches the order"></i>
                    @endif
                  @endif
                </span>
              @endif
              {{-- Proof (spec 364): on the record's first row, the delivery report or receipt files it has. --}}
              @if ($i === 0)
                @php $proof = count($l['files']); @endphp
                <span class="text-xs" data-report="{{ $isOrder ? ($proof > 0 ? 1 : 0) : '' }}" title="{{ $isOrder ? $proof . ' delivery report file(s)' : $proof . ' receipt(s)' }}">
                  @if ($proof > 0)
                    <span class="whitespace-nowrap text-gray-500"><i class="fa-solid fa-paperclip"></i> {{ $proof }}</span>
                  @elseif ($isOrder && $l['status'] === 'counted')
                    <span class="text-red-600">No report</span>
                  @endif
                </span>
              @endif
            </div>
            <div class="min-w-0 xl:order-10" data-payment="{{ $state }}">
              @if ($isPay)
                @if ($l['tag_order_id'])<span class="text-xs text-gray-500">For order #{{ $l['tag_order_id'] }}</span>@endif
              @elseif (isset($payPill[$state]))
                <span class="whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-semibold {{ $payPill[$state] }}">{{ $l['payment_label'] }}</span>
              @else
                <span class="text-gray-400">—</span>
              @endif
            </div>
          </div>
        </div>
      @endforeach

      <div x-show="open" x-cloak class="border-t border-gray-100 bg-gray-50/70 px-4 py-4 sm:px-6" data-detail>
        @if ($isOrder)
          @include('finance.supply.partials.tx-order', ['o' => $m, 'deleted' => $deleted, 'logRows' => $txHistory->get('order:' . $m->id, collect()),
            'linePcs' => $lines->pluck('pcs_per_box', 'line_id')->all(), 'today' => $today])
        @else
          @include('finance.supply.partials.tx-payment', ['p' => $m, 'deleted' => $deleted, 'logRows' => $txHistory->get('payment:' . $m->id, collect())])
        @endif
      </div>
    </div>
  @empty
    <div class="px-4 py-12 text-center">
      <i class="fa-solid fa-receipt text-2xl text-gray-300"></i>
      <p class="mt-2 text-sm font-medium text-gray-700">{{ $hasFilters ? 'No transactions match these filters.' : 'No orders or payments yet.' }}</p>
      @if (!$hasFilters && $can['encode'])<p class="mt-1 text-sm text-gray-500">Use <b>New</b> to add the first order.</p>@endif
    </div>
  @endforelse
</div>

@if ($tx->hasPages())
  <div class="mt-3">{{ $tx->onEachSide(1)->links() }}</div>
@endif
