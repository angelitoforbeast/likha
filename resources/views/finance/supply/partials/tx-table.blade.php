{{-- Transactions list (spec 365): orders and payments in one list, newest first. A table on wide screens, stacked
     rows on a phone; a click on a row opens its detail under it.
     Needs $tx (paginator of {kind, model}), $txFilters, $txHistory, $fileNames, $names, $can, $filterUrl and
     $showSupplier (false on a supplier page, where the list is that supplier's). Every value is escaped. --}}
@php
  $peso = fn ($n) => '₱' . number_format((float) $n, 2);
  $fmtDate = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('M j, Y') : '—';
  $showSupplier = $showSupplier ?? true;
  // The last column holds Count / Mark delivered / Restore: narrow for a View user, who has none.
  $act = $can['encode'] ? '8.75rem' : '1.5rem';
  $cols = $showSupplier
      ? 'xl:grid-cols-[6rem_6rem_minmax(0,1fr)_minmax(0,1.25fr)_7.25rem_7rem_2.75rem_minmax(0,0.8fr)_' . $act . ']'
      : 'xl:grid-cols-[6rem_6rem_minmax(0,2fr)_7.25rem_7rem_2.75rem_minmax(0,0.8fr)_' . $act . ']';
  $chips = ['all' => 'All', 'orders' => 'Orders', 'payments' => 'Payments', 'uncounted' => 'Not counted'];
  $statusPill = [
    'ordered'   => 'bg-gray-100 text-gray-700',
    'delivered' => 'bg-amber-100 text-amber-800',
    'counted'   => 'bg-emerald-100 text-emerald-800',
  ];
  $hasFilters = $txFilters['type'] !== 'all' || ($showSupplier && $txFilters['supplier']) || $txFilters['from'] || $txFilters['to'];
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

<div class="overflow-hidden rounded-xl border border-gray-200 bg-white" data-tx-list>
  {{-- Column heads (wide screens) --}}
  <div class="hidden gap-x-3 border-b border-gray-200 bg-gray-50 px-4 py-2.5 text-xs font-semibold uppercase tracking-wide text-gray-500 xl:grid {{ $cols }}">
    <div>Date</div><div>Type</div>
    @if ($showSupplier)<div>Supplier</div>@endif
    <div>Details</div><div class="text-right">Amount</div><div>Status</div><div class="text-center">Proof</div><div>Encoded by</div><div class="text-right"><span class="sr-only">Action</span></div>
  </div>

  @forelse ($tx as $r)
    @php
      $isOrder = $r->kind === 'order';
      $m = $r->model;
      $deleted = $m->deleted_at !== null;
      $key = $r->kind . '-' . $m->id;
      if ($isOrder) {
        $countedItems = $m->items->whereNotNull('received_qty');
        $rcvUnits = (int) $countedItems->sum('received_qty');
        $ordUnits = (int) $countedItems->sum('ordered_qty');   // counted lines only
        $var = $rcvUnits - $ordUnits;
        $inBalance = in_array($m->status, ['delivered', 'counted'], true);
        $proof = $m->reports->count();
        $canCount = $can['encode'] && !$deleted && $m->status === 'delivered';
        $canDeliver = $can['encode'] && !$deleted && $m->status === 'ordered';
        $encoder = $names[$m->created_by] ?? null;
      } else {
        $canCount = $canDeliver = false;
        $proof = $m->receipts->count() ?: ($m->receipt_path ? 1 : 0);
        $encoder = $names[$m->paid_by] ?? null;
        $methodLabel = ['cash' => 'Cash', 'gcash' => 'GCash', 'bank' => 'Bank transfer', 'check' => 'Check'][$m->method] ?? ($m->method ? ucfirst($m->method) : null);
      }
    @endphp
    <div id="tx-{{ $key }}" data-tx="{{ $key }}" class="border-b border-gray-100 last:border-b-0 {{ $deleted ? 'bg-gray-50' : '' }}"
         x-data="{ open: location.hash === '#tx-{{ $key }}', countOpen: false, editOpen: false }">
      <div role="button" tabindex="0" :aria-expanded="open" @click="open = !open" @keydown.enter.self="open = !open"
           class="grid cursor-pointer grid-cols-[2.25rem_minmax(0,1fr)_auto] gap-x-3 gap-y-1 px-4 py-3 text-sm hover:bg-gray-50 focus:bg-gray-50 focus:outline-none xl:items-center xl:gap-y-0 {{ $cols }} {{ $deleted ? 'opacity-60' : '' }}">

        {{-- Type --}}
        <div class="[grid-area:1/1/3/2] xl:order-2 xl:[grid-area:auto]">
          <span class="inline-flex items-center gap-2">
            <span class="grid h-9 w-9 shrink-0 place-items-center rounded-full {{ $isOrder ? 'bg-blue-50 text-blue-600' : 'bg-emerald-50 text-emerald-600' }}" aria-hidden="true">
              <i class="fa-solid {{ $isOrder ? 'fa-cart-flatbed' : 'fa-money-bill-wave' }} text-sm"></i></span>
            <span class="hidden font-medium text-gray-700 xl:inline">{{ $isOrder ? 'Order' : 'Payment' }}</span>
          </span>
        </div>

        {{-- Supplier (on a supplier page: the type, phone only) --}}
        @if ($showSupplier)
          <div class="min-w-0 [grid-area:1/2/2/3] xl:order-3 xl:[grid-area:auto]">
            <a href="{{ route('finance.supply.show', $m->supplier_id) }}" @click.stop class="block truncate font-semibold text-gray-900 hover:text-blue-700 hover:underline xl:whitespace-normal xl:break-words">{{ $m->supplier->name ?? '—' }}</a>
          </div>
        @else
          <div class="min-w-0 font-semibold text-gray-900 [grid-area:1/2/2/3] xl:hidden">{{ $isOrder ? 'Order' : 'Payment' }}</div>
        @endif

        {{-- Amount --}}
        <div class="whitespace-nowrap text-right [grid-area:1/3/2/4] xl:order-5 xl:[grid-area:auto]" data-amount>
          @if ($isOrder)
            @if ($inBalance)
              <span class="font-semibold text-gray-900">+{{ $peso($m->total_cost) }}</span>
            @else
              <span class="text-gray-400" title="Not delivered yet: not in the balance">{{ $peso($m->total_cost) }}</span>
            @endif
          @else
            <span class="font-semibold text-emerald-700">−{{ $peso($m->amount) }}</span>
          @endif
        </div>

        {{-- Details --}}
        <div class="min-w-0 truncate text-gray-600 xl:whitespace-normal xl:break-words [grid-area:2/2/3/3] xl:order-4 xl:[grid-area:auto]">
          @if ($isOrder)
            {{ $m->items->count() }} {{ $m->items->count() === 1 ? 'item' : 'items' }}@if ($m->order_no) · {{ $m->order_no }}@endif
          @else
            {{ $methodLabel ?? 'Payment' }}@if ($m->reference_no) · Ref {{ $m->reference_no }}@endif @if ($m->notes)· {{ $m->notes }}@endif
          @endif
          @if ($deleted)<span class="ml-1 rounded bg-red-100 px-1.5 py-0.5 text-xs font-semibold text-red-700">Deleted</span>@endif
        </div>

        {{-- Status --}}
        <div class="min-w-0 text-right [grid-area:2/3/3/4] xl:order-6 xl:text-left xl:[grid-area:auto]">
          @if ($isOrder)
            <span class="inline-flex flex-wrap items-center justify-end gap-x-1.5 gap-y-0.5 xl:justify-start">
              <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $statusPill[$m->status] ?? 'bg-gray-100 text-gray-700' }}">{{ ucfirst($m->status) }}</span>
              @if ($countedItems->isNotEmpty())
                <span class="text-xs text-gray-600" title="Received / ordered units (counted lines)">{{ $rcvUnits }} / {{ $ordUnits }}</span>
                @if ($var !== 0)
                  <span class="text-xs font-semibold {{ $var < 0 ? 'text-red-600' : 'text-amber-600' }}">{{ $var > 0 ? '+' . $var : '−' . abs($var) }}</span>
                @else
                  <i class="fa-solid fa-check text-xs text-emerald-600" aria-label="matches the order"></i>
                @endif
              @endif
            </span>
          @endif
        </div>

        {{-- Date, proof, encoded by: one line on a phone, three columns on a wide screen --}}
        <div class="flex min-w-0 flex-wrap items-center gap-x-3 text-xs text-gray-500 [grid-area:3/2/4/3] xl:contents xl:text-sm">
          <div class="whitespace-nowrap xl:order-1 xl:text-gray-700">{{ $fmtDate($isOrder ? $m->order_date : $m->paid_date) }}</div>
          <div class="xl:order-7 xl:text-center" data-report="{{ $isOrder ? ($proof > 0 ? 1 : 0) : '' }}"
               title="{{ $isOrder ? $proof . ' delivery report file(s)' : $proof . ' receipt(s)' }}">
            @if ($proof > 0)
              <span class="whitespace-nowrap text-gray-600"><i class="fa-solid fa-paperclip text-xs"></i> {{ $proof }}</span>
            @elseif ($isOrder && $m->status === 'counted')
              <span class="text-red-600">No report</span>
            @endif
          </div>
          <div class="min-w-0 truncate xl:order-8 xl:whitespace-normal xl:break-words xl:text-gray-600">{{ $encoder ?? '' }}</div>
        </div>

        {{-- Row action --}}
        <div class="flex items-center justify-end [grid-area:3/3/4/4] xl:order-9 xl:[grid-area:auto]" @click.stop>
          @if ($canCount)
            <button type="button" data-action="count" @click="open = true; countOpen = true; editOpen = false; $nextTick(() => $refs.countForm?.scrollIntoView({ block: 'nearest', behavior: 'smooth' }))"
                    class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-emerald-600 px-3 text-sm font-semibold text-emerald-700 hover:bg-emerald-50">
              <i class="fa-solid fa-clipboard-check text-xs"></i> Count</button>
          @elseif ($canDeliver)
            <form method="POST" action="{{ route('finance.supply.orders.deliver', $m->id) }}">
              @csrf
              <button data-action="deliver" class="inline-flex h-9 items-center gap-1.5 whitespace-nowrap rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50">
                <i class="fa-solid fa-truck-ramp-box text-xs"></i> Mark delivered</button>
            </form>
          @elseif ($deleted && $can['full'])
            <form method="POST" action="{{ $isOrder ? route('finance.supply.orders.restore', $m->id) : route('finance.supply.payments.restore', $m->id) }}">
              @csrf
              <button data-action="restore" class="inline-flex h-9 items-center rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50">Restore</button>
            </form>
          @else
            <i class="fa-solid fa-chevron-down text-xs text-gray-400 transition-transform" :class="open && 'rotate-180'" aria-hidden="true"></i>
          @endif
        </div>
      </div>

      <div x-show="open" x-cloak class="border-t border-gray-100 bg-gray-50/70 px-4 py-4 sm:px-6">
        @if ($isOrder)
          @include('finance.supply.partials.tx-order', ['o' => $m, 'deleted' => $deleted, 'logRows' => $txHistory->get('order:' . $m->id, collect())])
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
