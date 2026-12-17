<x-layout>
  <x-slot name="title">{{ $supplier->name }} — Supply Finance</x-slot>
  <x-slot name="heading">Supply Finance</x-slot>

  @php $peso = fn ($n) => '₱' . number_format((float) $n, 2); @endphp

  <div data-page="supplier" x-data="{ sub: (location.hash === '#history' ? 'history' : (location.hash === '#stock-in' ? 'stock-in' : 'transactions')), showEdit: false }">
    @include('finance.supply.partials.shell')

    {{-- Supplier header: who, the four numbers, how the balance is made. --}}
    <div class="mb-6 rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
          <a href="{{ route('finance.supply.suppliers') }}" class="text-sm text-gray-500 hover:text-gray-800"><i class="fa-solid fa-arrow-left text-xs"></i> Suppliers</a>
          <h2 class="mt-1 truncate text-xl font-semibold text-gray-900">{{ $supplier->name }}</h2>
          <div class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-sm text-gray-600">
            <span><i class="fa-solid fa-phone text-xs text-gray-400"></i> {{ $supplier->contact ?: 'No contact' }}</span>
            <span><i class="fa-regular fa-calendar text-xs text-gray-400"></i> Terms: {{ $supplier->terms ?: '—' }}</span>
          </div>
        </div>
        @if ($can['full'])
          <div class="flex gap-2">
            <button type="button" @click="showEdit = !showEdit" class="h-9 rounded-lg border border-gray-300 bg-white px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50">Edit supplier</button>
            <button type="button" data-pay="{{ $supplier->id }}" @click="$dispatch('supply-new', { form: 'payment', supplier: {{ $supplier->id }} })"
                    class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50"><i class="fa-solid fa-money-bill-wave text-xs"></i> Pay</button>
          </div>
        @endif
      </div>

      @if ($can['full'])
        <form x-show="showEdit" x-cloak method="POST" action="{{ route('finance.supply.suppliers.update', $supplier->id) }}"
              class="mt-4 grid grid-cols-1 gap-3 rounded-lg border border-gray-200 bg-gray-50 p-4 sm:grid-cols-3">
          @csrf @method('PUT')
          <label class="block text-sm font-medium text-gray-700">Name
            <input name="name" value="{{ $supplier->name }}" required class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"></label>
          <label class="block text-sm font-medium text-gray-700">Contact
            <input name="contact" value="{{ $supplier->contact }}" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"></label>
          <label class="block text-sm font-medium text-gray-700">Terms
            <input name="terms" value="{{ $supplier->terms }}" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"></label>
          <label class="block text-sm font-medium text-gray-700">Opening balance (₱)
            <input name="opening_balance" type="number" step="0.01" value="{{ $supplier->opening_balance }}" class="no-spin mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"></label>
          <label class="block text-sm font-medium text-gray-700 sm:col-span-2">Opening balance note
            <input name="opening_balance_note" value="{{ $supplier->opening_balance_note }}" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"></label>
          <label class="block text-sm font-medium text-gray-700 sm:col-span-3">Notes
            <input name="notes" value="{{ $supplier->notes }}" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"></label>
          <div class="flex justify-end gap-2 sm:col-span-3">
            <button type="button" @click="showEdit = false" class="h-9 rounded-lg border border-gray-300 bg-white px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50">Cancel</button>
            <button class="h-9 rounded-lg bg-gray-900 px-4 text-sm font-semibold text-white hover:bg-gray-800">Save supplier</button>
          </div>
        </form>
      @endif

      <dl class="mt-4 grid grid-cols-2 gap-3 lg:grid-cols-4" data-supplier-numbers>
        <div class="rounded-lg bg-gray-50 p-3">
          <dt class="text-sm text-gray-500">Opening balance</dt>
          <dd class="mt-1 text-xl font-semibold text-gray-900">{{ $peso($bal['opening']) }}</dd>
          @if ($supplier->opening_balance_note)<dd class="truncate text-xs text-gray-500">{{ $supplier->opening_balance_note }}</dd>@endif
        </div>
        <div class="rounded-lg bg-gray-50 p-3">
          <dt class="text-sm text-gray-500">Delivered</dt>
          <dd class="mt-1 text-xl font-semibold text-gray-900">{{ $peso($bal['delivered']) }}</dd>
        </div>
        <div class="rounded-lg bg-gray-50 p-3">
          <dt class="text-sm text-gray-500">Paid</dt>
          <dd class="mt-1 text-xl font-semibold text-emerald-700">{{ $peso($bal['paid']) }}</dd>
        </div>
        <div class="rounded-lg p-3 {{ $bal['balance'] > 0 ? 'bg-red-50' : 'bg-emerald-50' }}">
          <dt class="text-sm {{ $bal['balance'] > 0 ? 'text-red-700' : 'text-emerald-700' }}">Balance</dt>
          <dd class="mt-1 text-xl font-semibold {{ $bal['balance'] > 0 ? 'text-red-700' : 'text-emerald-700' }}">{{ $peso($bal['balance']) }}</dd>
        </div>
      </dl>
      <p class="mt-3 text-sm text-gray-600" data-formula>
        Balance {{ $peso($bal['balance']) }} = opening {{ $peso($bal['opening']) }} + delivered {{ $peso($bal['delivered']) }} − paid {{ $peso($bal['paid']) }}.
        @if (round($bal['ordered'] - $bal['delivered'], 2) != 0.0)
          Orders not delivered yet ({{ $peso($bal['ordered'] - $bal['delivered']) }}) are not in the balance.
        @endif
      </p>
      {{-- Spec 423: what the payments left on the opening balance, or the money paid beyond every order owed. --}}
      @if (round($supplierState['opening_left'], 2) > 0)
        <p class="mt-1 text-sm font-semibold text-amber-700" data-opening-left>Opening balance {{ $peso($supplierState['opening_left']) }} left</p>
      @endif
      @if (round($supplierState['credit'], 2) > 0)
        <p class="mt-1 text-sm font-semibold text-emerald-700" data-credit>Credit {{ $peso($supplierState['credit']) }}</p>
      @endif
    </div>

    {{-- Sub-tabs of the supplier --}}
    <div class="mb-4 flex gap-1 border-b border-gray-200 text-sm" role="tablist">
      <button type="button" role="tab" data-tab="transactions" @click="sub = 'transactions'; history.replaceState(null, '', location.pathname + location.search)" :aria-selected="sub === 'transactions'"
              :class="sub === 'transactions' ? 'border-gray-900 text-gray-900' : 'border-transparent text-gray-500 hover:text-gray-800'"
              class="-mb-px border-b-2 px-3 py-2.5 font-semibold">Transactions</button>
      <button type="button" role="tab" data-tab="stock-in" @click="sub = 'stock-in'; history.replaceState(null, '', '#stock-in')" :aria-selected="sub === 'stock-in'"
              :class="sub === 'stock-in' ? 'border-gray-900 text-gray-900' : 'border-transparent text-gray-500 hover:text-gray-800'"
              class="-mb-px border-b-2 px-3 py-2.5 font-semibold">Stock-in</button>
      @if ($can['full'])
        <button type="button" role="tab" data-tab="history" @click="sub = 'history'; history.replaceState(null, '', '#history')" :aria-selected="sub === 'history'"
                :class="sub === 'history' ? 'border-gray-900 text-gray-900' : 'border-transparent text-gray-500 hover:text-gray-800'"
                class="-mb-px border-b-2 px-3 py-2.5 font-semibold">History <span class="font-normal text-gray-400">{{ $history->count() }}</span></button>
      @endif
    </div>

    <div x-show="sub === 'transactions'">
      @include('finance.supply.partials.tx-table', ['filterUrl' => route('finance.supply.show', $supplier->id), 'showSupplier' => false])
    </div>

    <div x-show="sub === 'stock-in'" x-cloak>
      <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white">
        <table class="min-w-full text-sm">
          <thead class="bg-gray-50 text-xs font-semibold uppercase tracking-wide text-gray-500">
            <tr><th class="px-4 py-2.5 text-left">Item</th><th class="px-4 py-2.5 text-right">Units received</th><th class="px-4 py-2.5 text-right">Cost</th></tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            @forelse ($stockIn as $si)
              <tr><td class="px-4 py-2.5 text-gray-800">{{ $si->item_name }}</td>
                <td class="px-4 py-2.5 text-right font-semibold text-gray-900">{{ number_format((int) $si->units) }}</td>
                <td class="whitespace-nowrap px-4 py-2.5 text-right text-gray-600">{{ $peso($si->cost) }}</td></tr>
            @empty
              <tr><td colspan="3" class="px-4 py-10 text-center text-sm text-gray-500">Nothing counted from this supplier yet.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
      <p class="mt-2 text-sm"><a href="{{ route('finance.supply.stock-in', ['supplier' => $supplier->id]) }}" class="text-blue-600 hover:underline">See every counted line in Stock-in →</a></p>
    </div>

    @if ($can['full'])
      <div x-show="sub === 'history'" x-cloak>
        <div class="mb-2 flex justify-end">
          <a href="{{ route('finance.supply.log', ['supplier' => $supplier->id]) }}" class="text-sm text-blue-600 hover:underline">Open in the Activity log →</a>
        </div>
        @include('finance.supply.partials.log-table', ['logRows' => $history, 'names' => $names, 'supplierNames' => [$supplier->id => $supplier->name]])
      </div>
    @endif

    @include('finance.supply.partials.new-forms', ['defaultSupplier' => $supplier->id])
  </div>
</x-layout>
