<x-layout>
  <x-slot name="title">Transactions — Supply Finance</x-slot>
  <x-slot name="heading">Supply Finance</x-slot>

  @php $peso = fn ($n) => '₱' . number_format((float) $n, 2); @endphp

  <div data-page="transactions" x-data>
    @include('finance.supply.partials.shell')

    {{-- Summary strip: what is owed, what still needs a count, what was paid this month. --}}
    <div class="mb-6 grid grid-cols-1 gap-3 sm:grid-cols-3" data-summary>
      <div class="rounded-xl border border-gray-200 bg-white p-4">
        <div class="text-sm font-medium text-gray-500">Payable now</div>
        <div class="mt-1 text-2xl font-semibold tracking-tight {{ $totalPayable > 0 ? 'text-red-600' : 'text-gray-900' }}" data-number="payable">{{ $peso($totalPayable) }}</div>
        <div class="mt-1 truncate text-sm text-gray-500">
          @if ($payableHolder) All of it to {{ $payableHolder }} @elseif ($totalPayable > 0) Across {{ collect($rows)->filter(fn ($r) => round($r['balance'], 2) != 0.0)->count() }} suppliers @else Nothing owed @endif
        </div>
      </div>
      <a href="{{ route('finance.supply.index', ['type' => 'uncounted']) }}" class="group rounded-xl border p-4 hover:border-amber-300 {{ $notCountedCount > 0 ? 'border-amber-200 bg-amber-50' : 'border-gray-200 bg-white' }}">
        <div class="text-sm font-medium {{ $notCountedCount > 0 ? 'text-amber-800' : 'text-gray-500' }}">Not counted</div>
        <div class="mt-1 text-2xl font-semibold tracking-tight {{ $notCountedCount > 0 ? 'text-amber-900' : 'text-gray-900' }}" data-number="not-counted">{{ $notCountedCount }} {{ $notCountedCount === 1 ? 'delivery' : 'deliveries' }}</div>
        <div class="mt-1 text-sm {{ $notCountedCount > 0 ? 'text-amber-800' : 'text-gray-500' }}">
          @if ($notCountedCount > 0) {{ $peso($notCountedAmount) }} delivered, waiting for a count <span class="group-hover:underline">→</span> @else Every delivery is counted @endif
        </div>
      </a>
      <div class="rounded-xl border border-gray-200 bg-white p-4">
        <div class="text-sm font-medium text-gray-500">Paid this month</div>
        <div class="mt-1 text-2xl font-semibold tracking-tight text-emerald-700" data-number="paid-month">{{ $peso($paidThisMonth) }}</div>
        <div class="mt-1 text-sm text-gray-500">{{ \Illuminate\Support\Carbon::now('Asia/Manila')->format('F Y') }}</div>
      </div>
    </div>

    @include('finance.supply.partials.tx-table', ['filterUrl' => route('finance.supply.index'), 'showSupplier' => true])

    @include('finance.supply.partials.new-forms')
  </div>
</x-layout>
