{{-- Supply Finance header (spec 365): flash messages, the tab bar and the New menu. Every page of /finance/supply
     includes it first. Needs $tab (transactions|suppliers|stock-in|settings) and $can (SupplyAccess::abilities). --}}
@php
  $tabs = [
    'transactions' => ['Transactions', route('finance.supply.index'), 'fa-arrow-right-arrow-left'],
    'suppliers'    => ['Suppliers', route('finance.supply.suppliers'), 'fa-truck'],
    'stock-in'     => ['Stock-in', route('finance.supply.stock-in'), 'fa-boxes-stacked'],
  ];
  if ($can['full']) $tabs['settings'] = ['Settings', $can['manage'] ? route('finance.supply.settings') : route('finance.supply.log'), 'fa-gear'];
  $levelLabel = ['ceo' => 'Full (CEO)', 'full' => 'Full', 'encode' => 'Encode', 'view' => 'View only'];
@endphp

<div class="mb-5 flex flex-col-reverse gap-2 border-b border-gray-200 sm:flex-row sm:items-end sm:gap-3">
  <nav class="no-scrollbar -mb-px flex min-w-0 flex-1 justify-between gap-0.5 overflow-x-auto sm:justify-start sm:gap-1" aria-label="Supply Finance" data-supply-tabs>
    @foreach ($tabs as $key => [$label, $url, $icon])
      <a href="{{ $url }}" data-tab-link="{{ $key }}" @if ($tab === $key) aria-current="page" @endif
         class="inline-flex shrink-0 items-center gap-2 whitespace-nowrap border-b-2 px-2 py-3 text-[13px] font-semibold sm:px-4 sm:text-sm
                {{ $tab === $key ? 'border-blue-600 text-blue-700' : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-800' }}">
        <i class="fa-solid {{ $icon }} hidden text-xs sm:inline"></i>{{ $label }}
      </a>
    @endforeach
  </nav>

  <span class="mb-3 hidden shrink-0 text-xs text-gray-500 lg:inline" title="Your access level on Supply Finance">Your access: {{ $levelLabel[$can['level']] ?? '—' }}</span>

  @if ($can['encode'])
    <div class="relative mt-1 shrink-0 self-end sm:mb-2 sm:mt-0 sm:self-auto" x-data="{ menu: false }" @click.outside="menu = false" @keydown.escape.window="menu = false">
      <button type="button" @click="menu = !menu" :aria-expanded="menu" aria-haspopup="menu" data-new-menu
              class="inline-flex h-10 items-center gap-2 rounded-lg bg-blue-600 px-4 text-sm font-semibold text-white shadow-sm hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2">
        <i class="fa-solid fa-plus text-xs"></i> New <i class="fa-solid fa-chevron-down text-[10px] opacity-80"></i>
      </button>
      <div x-show="menu" x-cloak x-transition.origin.top.right role="menu"
           class="absolute right-0 z-30 mt-2 w-56 overflow-hidden rounded-lg border border-gray-200 bg-white py-1 text-sm shadow-lg">
        <button type="button" role="menuitem" data-new="order" @click="menu = false; $dispatch('supply-new', { form: 'order' })"
                class="flex w-full items-center gap-3 px-4 py-2.5 text-left text-gray-700 hover:bg-gray-50">
          <i class="fa-solid fa-cart-flatbed w-4 text-gray-400"></i> New order</button>
        @if ($can['full'])
          <button type="button" role="menuitem" data-new="payment" @click="menu = false; $dispatch('supply-new', { form: 'payment' })"
                  class="flex w-full items-center gap-3 px-4 py-2.5 text-left text-gray-700 hover:bg-gray-50">
            <i class="fa-solid fa-money-bill-wave w-4 text-gray-400"></i> New payment</button>
        @endif
        <button type="button" role="menuitem" data-new="supplier" @click="menu = false; $dispatch('supply-new', { form: 'supplier' })"
                class="flex w-full items-center gap-3 px-4 py-2.5 text-left text-gray-700 hover:bg-gray-50">
          <i class="fa-solid fa-truck w-4 text-gray-400"></i> New supplier</button>
      </div>
    </div>
  @endif
</div>

@if (session('success'))
  <div class="mb-4 flex items-start gap-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800" role="status">
    <i class="fa-solid fa-circle-check mt-0.5"></i><span>{{ session('success') }}</span>
  </div>
@endif
@if (session('error'))
  <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">{{ session('error') }}</div>
@endif
@if ($errors->any())
  <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
    <ul class="list-inside list-disc space-y-0.5">
      @foreach ($errors->all() as $e) <li>{{ $e }}</li> @endforeach
    </ul>
  </div>
@endif
