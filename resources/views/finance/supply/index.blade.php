<x-layout>
  <x-slot name="title">Supply Finance</x-slot>
  <x-slot name="heading">Supply Finance — Suppliers &amp; Payments</x-slot>

  @php
    $peso = fn ($n) => '₱' . number_format((float) $n, 2);
    $statusClass = fn ($s) => $s === 'counted' ? 'bg-emerald-100 text-emerald-700' : ($s === 'delivered' ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-600');
    $levelLabel = ['view' => 'View', 'encode' => 'Encode', 'full' => 'Full'];
  @endphp

  <div class="max-w-6xl mx-auto p-4" x-data="{ showAddSupplier: false }">

    @if (session('success'))
      <div class="mb-3 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-green-800">{{ session('success') }}</div>
    @endif
    @if (session('error'))
      <div class="mb-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-red-800">{{ session('error') }}</div>
    @endif
    @if ($errors->any())
      <div class="mb-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-red-800 text-sm">
        <ul class="list-disc list-inside">
          @foreach ($errors->all() as $e) <li>{{ $e }}</li> @endforeach
        </ul>
      </div>
    @endif

    {{-- ── Summary cards ───────────────────────────────────────────── --}}
    <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-5">
      <div class="rounded-xl border border-red-200 bg-red-50 p-4">
        <div class="text-[11px] font-semibold uppercase tracking-wide text-red-700">Total Payable (Utang)</div>
        <div class="mt-1 text-2xl font-bold text-red-700">{{ $peso($totalPayable) }}</div>
      </div>
      <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4">
        <div class="text-[11px] font-semibold uppercase tracking-wide text-emerald-700">Paid This Month</div>
        <div class="mt-1 text-2xl font-bold text-emerald-700">{{ $peso($paidThisMonth) }}</div>
      </div>
      <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
        <div class="text-[11px] font-semibold uppercase tracking-wide text-slate-600">Total Ordered</div>
        <div class="mt-1 text-2xl font-bold text-slate-700">{{ $peso($totalOrdered) }}</div>
        <div class="text-[10px] text-slate-400">delivered (utang basis): {{ $peso($totalDelivered) }}</div>
      </div>
      <div class="rounded-xl border border-amber-200 bg-amber-50 p-4">
        <div class="text-[11px] font-semibold uppercase tracking-wide text-amber-700">Opening Balances</div>
        <div class="mt-1 text-2xl font-bold text-amber-700">{{ $peso($totalOpening) }}</div>
      </div>
    </div>

    {{-- Section links --}}
    <div class="mb-4 flex flex-wrap items-center gap-2 border-b border-slate-200 pb-2 text-sm">
      <a href="#deliveries" class="rounded-md px-3 py-1.5 font-semibold text-slate-700 hover:bg-slate-100">Deliveries</a>
      <a href="#suppliers" class="rounded-md px-3 py-1.5 font-semibold text-slate-700 hover:bg-slate-100">Suppliers</a>
      @if ($can['manage'])
        <a href="#access" class="rounded-md px-3 py-1.5 font-semibold text-slate-700 hover:bg-slate-100">Access</a>
      @endif
      @if ($can['full'])
        <a href="{{ route('finance.supply.log') }}" class="rounded-md px-3 py-1.5 font-semibold text-indigo-600 hover:bg-indigo-50">Log →</a>
      @endif
      <span class="ml-auto text-[11px] text-slate-400">Access mo: {{ $can['level'] === 'ceo' ? 'Full (CEO)' : ($levelLabel[$can['level']] ?? '—') }}</span>
    </div>

    {{-- ── Deliveries: every order across suppliers ────────────────── --}}
    <section id="deliveries" data-section="deliveries" class="mb-8">
      <div class="mb-2 flex flex-wrap items-end justify-between gap-2">
        <h2 class="text-lg font-semibold text-slate-800">Deliveries</h2>
        <form method="GET" action="{{ route('finance.supply.index') }}" class="flex flex-wrap items-end gap-2 text-xs">
          <label class="flex flex-col gap-0.5 text-slate-500">Supplier
            <select name="supplier" class="rounded border border-slate-300 px-2 py-1.5 text-sm">
              <option value="">Lahat</option>
              @foreach ($suppliers as $s)
                <option value="{{ $s->id }}" @selected($filters['supplier'] === $s->id)>{{ $s->name }}</option>
              @endforeach
            </select>
          </label>
          <label class="flex flex-col gap-0.5 text-slate-500">Status
            <select name="status" class="rounded border border-slate-300 px-2 py-1.5 text-sm">
              <option value="">Lahat</option>
              @foreach (['ordered', 'delivered', 'counted'] as $st)
                <option value="{{ $st }}" @selected($filters['status'] === $st)>{{ $st }}</option>
              @endforeach
            </select>
          </label>
          <label class="flex flex-col gap-0.5 text-slate-500">Mula
            <input type="date" name="from" value="{{ $filters['from'] }}" class="rounded border border-slate-300 px-2 py-1 text-sm">
          </label>
          <label class="flex flex-col gap-0.5 text-slate-500">Hanggang
            <input type="date" name="to" value="{{ $filters['to'] }}" class="rounded border border-slate-300 px-2 py-1 text-sm">
          </label>
          <button class="rounded-md bg-slate-700 px-3 py-1.5 text-sm font-semibold text-white hover:bg-slate-800">Filter</button>
          @if (array_filter($filters))
            <a href="{{ route('finance.supply.index') }}" class="px-1 py-1.5 text-indigo-600 hover:underline">clear</a>
          @endif
        </form>
      </div>

      <div class="overflow-x-auto rounded-xl border border-slate-200">
        <table class="min-w-full text-sm">
          <thead class="bg-slate-100 text-slate-600">
            <tr>
              <th class="px-3 py-2 text-left font-semibold">Date</th>
              <th class="px-3 py-2 text-left font-semibold">Supplier</th>
              <th class="px-3 py-2 text-right font-semibold">Items</th>
              <th class="px-3 py-2 text-right font-semibold">Ordered total</th>
              <th class="px-3 py-2 text-left font-semibold">Status</th>
              <th class="px-3 py-2 text-right font-semibold" title="Natanggap / in-order (units)">Received / ordered</th>
              <th class="px-3 py-2 text-center font-semibold">Report</th>
              <th class="px-3 py-2 text-left font-semibold">Encoded by</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            @forelse ($deliveries as $o)
              @php
                $counted = $o->items->whereNotNull('received_qty');
                $receivedUnits = (int) $counted->sum('received_qty');
                // Counted lines only: a line left blank in the count (e.g. a discount line) is not compared.
                $orderedUnits = (int) $counted->sum('ordered_qty');
                $variance = $receivedUnits - $orderedUnits;
              @endphp
              <tr class="hover:bg-slate-50">
                <td class="px-3 py-2 whitespace-nowrap text-slate-700">{{ \Illuminate\Support\Carbon::parse($o->order_date)->format('M j, Y') }}
                  @if ($o->order_no)<span class="text-[11px] text-slate-400">· {{ $o->order_no }}</span>@endif
                </td>
                <td class="px-3 py-2"><a href="{{ route('finance.supply.show', $o->supplier_id) }}#order-{{ $o->id }}" class="text-indigo-600 hover:underline">{{ $o->supplier->name ?? '—' }}</a></td>
                <td class="px-3 py-2 text-right text-slate-600">{{ $o->items->count() }}</td>
                <td class="px-3 py-2 text-right font-semibold text-slate-700 whitespace-nowrap">{{ $peso($o->total_cost) }}</td>
                <td class="px-3 py-2"><span class="text-[10px] uppercase font-semibold px-2 py-0.5 rounded-full {{ $statusClass($o->status) }}">{{ $o->status }}</span></td>
                <td class="px-3 py-2 text-right whitespace-nowrap">
                  @if ($counted->isEmpty())
                    <span class="text-slate-300">—</span>
                  @else
                    <span class="text-slate-700">{{ $receivedUnits }} / {{ $orderedUnits }}</span>
                    @if ($variance !== 0)
                      <span class="ml-1 text-[11px] font-semibold {{ $variance < 0 ? 'text-red-600' : 'text-amber-600' }}">{{ $variance > 0 ? '+' . $variance : '−' . abs($variance) }}</span>
                    @else
                      <span class="ml-1 text-[11px] text-emerald-600">✓</span>
                    @endif
                  @endif
                </td>
                <td class="px-3 py-2 text-center" data-report="{{ $o->reports_count > 0 ? 1 : 0 }}">
                  @if ($o->reports_count > 0)
                    <span title="{{ $o->reports_count }} delivery report file(s)" class="text-emerald-600">📎<span class="text-[10px]">{{ $o->reports_count }}</span></span>
                  @else
                    <span class="text-slate-300">—</span>
                  @endif
                </td>
                <td class="px-3 py-2 text-slate-500">{{ $encoders[$o->created_by] ?? '—' }}</td>
              </tr>
            @empty
              <tr><td colspan="8" class="px-3 py-8 text-center text-slate-400">Walang order sa filter na ito.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
      @if ($deliveries->hasPages())
        <div class="mt-2">{{ $deliveries->links() }}</div>
      @endif
    </section>

    {{-- ── Suppliers table ─────────────────────────────────────────── --}}
    <section id="suppliers" data-section="suppliers" class="mb-8">
      <div class="mb-2 flex items-center justify-between gap-2">
        <h2 class="text-lg font-semibold text-slate-800">Suppliers</h2>
        @if ($can['encode'])
          <button @click="showAddSupplier = !showAddSupplier"
                  class="inline-flex items-center rounded-lg bg-indigo-600 px-3 py-2 text-sm font-semibold text-white hover:bg-indigo-700">
            + Add Supplier
          </button>
        @endif
      </div>

      {{-- Add supplier form (collapsible). The opening balance is Full only. --}}
      @if ($can['encode'])
        <div x-show="showAddSupplier" x-cloak x-transition class="mb-4 rounded-xl border border-indigo-200 bg-indigo-50 p-4">
          <form method="POST" action="{{ route('finance.supply.suppliers.store') }}" class="grid grid-cols-1 md:grid-cols-3 gap-3">
            @csrf
            <div>
              <label class="block text-[11px] font-semibold text-indigo-900 mb-1">Supplier name *</label>
              <input name="name" required class="w-full border border-indigo-300 rounded px-3 py-2 text-sm bg-white">
            </div>
            <div>
              <label class="block text-[11px] font-semibold text-indigo-900 mb-1">Contact</label>
              <input name="contact" class="w-full border border-indigo-300 rounded px-3 py-2 text-sm bg-white">
            </div>
            <div>
              <label class="block text-[11px] font-semibold text-indigo-900 mb-1">Terms (e.g. 7 days)</label>
              <input name="terms" class="w-full border border-indigo-300 rounded px-3 py-2 text-sm bg-white">
            </div>
            @if ($can['full'])
              <div>
                <label class="block text-[11px] font-semibold text-indigo-900 mb-1">Existing utang (opening balance)</label>
                <input name="opening_balance" type="number" step="0.01" value="0"
                       class="w-full border border-indigo-300 rounded px-3 py-2 text-sm bg-white">
              </div>
              <div class="md:col-span-2">
                <label class="block text-[11px] font-semibold text-indigo-900 mb-1">Opening balance note (optional)</label>
                <input name="opening_balance_note" placeholder="hal. as of Jun 1, 2026"
                       class="w-full border border-indigo-300 rounded px-3 py-2 text-sm bg-white">
              </div>
            @endif
            <div class="md:col-span-3">
              <label class="block text-[11px] font-semibold text-indigo-900 mb-1">Notes</label>
              <input name="notes" class="w-full border border-indigo-300 rounded px-3 py-2 text-sm bg-white">
            </div>
            <div class="md:col-span-3 flex justify-end">
              <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">Save supplier</button>
            </div>
          </form>
        </div>
      @endif

      <div class="overflow-x-auto rounded-xl border border-slate-200">
        <table class="min-w-full text-sm">
          <thead class="bg-slate-100 text-slate-600">
            <tr>
              <th class="px-3 py-2 text-left font-semibold">Supplier</th>
              <th class="px-3 py-2 text-left font-semibold">Contact</th>
              <th class="px-3 py-2 text-left font-semibold">Terms</th>
              <th class="px-3 py-2 text-right font-semibold">Opening</th>
              <th class="px-3 py-2 text-right font-semibold">Ordered</th>
              <th class="px-3 py-2 text-right font-semibold">Delivered</th>
              <th class="px-3 py-2 text-right font-semibold">Paid</th>
              <th class="px-3 py-2 text-right font-semibold">Balance</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            @forelse ($rows as $r)
              <tr class="hover:bg-slate-50">
                <td class="px-3 py-2 font-medium text-slate-800">
                  <a href="{{ route('finance.supply.show', $r['id']) }}" class="text-indigo-600 hover:underline">{{ $r['name'] }}</a>
                </td>
                <td class="px-3 py-2 text-slate-500">{{ $r['contact'] ?: '—' }}</td>
                <td class="px-3 py-2 text-slate-500">{{ $r['terms'] ?: '—' }}</td>
                <td class="px-3 py-2 text-right text-slate-500 whitespace-nowrap">{{ $peso($r['opening']) }}</td>
                <td class="px-3 py-2 text-right text-slate-400 whitespace-nowrap">{{ $peso($r['ordered']) }}</td>
                <td class="px-3 py-2 text-right text-slate-700 whitespace-nowrap">{{ $peso($r['delivered']) }}</td>
                <td class="px-3 py-2 text-right text-emerald-700 whitespace-nowrap">{{ $peso($r['paid']) }}</td>
                <td class="px-3 py-2 text-right font-bold whitespace-nowrap {{ $r['balance'] > 0 ? 'text-red-600' : 'text-slate-400' }}">{{ $peso($r['balance']) }}</td>
              </tr>
            @empty
              <tr><td colspan="8" class="px-3 py-8 text-center text-slate-400">Wala pang supplier.</td></tr>
            @endforelse
          </tbody>
          @if ($rows->count())
            <tfoot class="bg-slate-50 font-semibold text-slate-700">
              <tr>
                <td class="px-3 py-2" colspan="3">TOTAL</td>
                <td class="px-3 py-2 text-right whitespace-nowrap">{{ $peso($totalOpening) }}</td>
                <td class="px-3 py-2 text-right text-slate-400 whitespace-nowrap">{{ $peso($totalOrdered) }}</td>
                <td class="px-3 py-2 text-right whitespace-nowrap">{{ $peso($totalDelivered) }}</td>
                <td class="px-3 py-2 text-right text-emerald-700 whitespace-nowrap">{{ $peso($rows->sum('paid')) }}</td>
                <td class="px-3 py-2 text-right text-red-600 whitespace-nowrap">{{ $peso($totalPayable) }}</td>
              </tr>
            </tfoot>
          @endif
        </table>
      </div>
    </section>

    {{-- ── Access (CEO only) ───────────────────────────────────────── --}}
    @if ($can['manage'] && $access)
      <section id="access" data-section="access" class="mb-8 rounded-xl border border-slate-200 p-4">
        <div class="mb-1 flex items-center justify-between">
          <h2 class="text-lg font-semibold text-slate-800">Access</h2>
          <span class="text-[11px] text-slate-400">View = tingin lang · Encode = + order, deliver, count, report · Full = + payments, opening, delete/restore, log</span>
        </div>
        <div class="overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead class="text-[11px] uppercase text-slate-400">
              <tr>
                <th class="py-1.5 text-left font-semibold">User</th>
                <th class="py-1.5 text-left font-semibold">Role</th>
                <th class="py-1.5 text-left font-semibold">Level</th>
                <th class="py-1.5"></th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              @foreach ($access['ceos'] as $u)
                <tr>
                  <td class="py-2 text-slate-700">{{ $u->name }}</td>
                  <td class="py-2 text-slate-500">{{ $u->role }}</td>
                  <td class="py-2"><span class="rounded-full bg-indigo-100 px-2 py-0.5 text-[11px] font-semibold text-indigo-700">Full (CEO, fixed)</span></td>
                  <td></td>
                </tr>
              @endforeach
              @foreach ($access['grants'] as $g)
                <tr>
                  <td class="py-2 text-slate-700">{{ $g['name'] }}</td>
                  <td class="py-2 text-slate-500">{{ $g['role'] ?? '—' }}</td>
                  <td class="py-2">
                    <form method="POST" action="{{ route('finance.supply.access.store') }}" class="flex items-center gap-2">
                      @csrf
                      <input type="hidden" name="user_id" value="{{ $g['id'] }}">
                      <select name="level" class="rounded border border-slate-300 px-2 py-1 text-sm">
                        @foreach ($levelLabel as $value => $label)
                          <option value="{{ $value }}" @selected($g['level'] === $value)>{{ $label }}</option>
                        @endforeach
                      </select>
                      <button class="text-xs font-semibold text-indigo-600 hover:underline">Change level</button>
                    </form>
                  </td>
                  <td class="py-2 text-right">
                    <form method="POST" action="{{ route('finance.supply.access.destroy', $g['id']) }}" onsubmit="return confirm('Alisin ang access ng user na ito?')">
                      @csrf @method('DELETE')
                      <button class="text-xs text-red-500 hover:underline">Remove</button>
                    </form>
                  </td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
        <form method="POST" action="{{ route('finance.supply.access.store') }}" class="mt-3 flex flex-wrap items-end gap-2 rounded-lg bg-slate-50 p-3">
          @csrf
          <label class="flex flex-col gap-0.5 text-[11px] font-semibold text-slate-600">User
            <select name="user_id" required class="min-w-[16rem] rounded border border-slate-300 px-2 py-1.5 text-sm font-normal">
              <option value="">Pumili…</option>
              @foreach ($access['candidates'] as $u)
                <option value="{{ $u->id }}">{{ $u->name }}{{ $u->role ? ' — ' . $u->role : '' }}</option>
              @endforeach
            </select>
          </label>
          <label class="flex flex-col gap-0.5 text-[11px] font-semibold text-slate-600">Level
            <select name="level" class="rounded border border-slate-300 px-2 py-1.5 text-sm font-normal">
              @foreach ($levelLabel as $value => $label)
                <option value="{{ $value }}">{{ $label }}</option>
              @endforeach
            </select>
          </label>
          <button class="rounded-md bg-indigo-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-indigo-700">Add user</button>
        </form>
      </section>
    @endif

  </div>
</x-layout>
