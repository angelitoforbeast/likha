<x-layout>
  <x-slot name="title">{{ $supplier->name }} — Supply Finance</x-slot>
  <x-slot name="heading">{{ $supplier->name }}</x-slot>

  {{-- Number inputs na walang up/down spinner — free-text itsura, numero lang. --}}
  <style>
    .no-spin::-webkit-outer-spin-button,
    .no-spin::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
    .no-spin { -moz-appearance: textfield; appearance: textfield; }
  </style>

  @php
    $peso = fn ($n) => '₱' . number_format((float) $n, 2);
    $statusClass = fn ($s) => $s === 'counted' ? 'bg-emerald-100 text-emerald-700' : ($s === 'delivered' ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-600');
    $fmtDate = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('M j, Y') : '—';
    $variance = function ($rcv, $ord) {
        $d = (int) $rcv - (int) $ord;
        return $d === 0 ? '' : ($d > 0 ? '+' . $d : '−' . abs($d));
    };
    $fileUrl = fn ($f) => \Illuminate\Support\Facades\Storage::disk('public')->url($f->path);
    $isPdf = fn ($f) => str_ends_with(strtolower((string) $f->path), '.pdf');
  @endphp

  {{-- Item-name suggestions (macro_output base). Simpleng native datalist —
       server-rendered options, gumagana sa lahat ng item input (create + edit).
       Sanitized na ang $itemNames (valid UTF-8) sa controller. --}}
  <datalist id="moItemNames">
    @foreach ($itemNames as $nm)
      <option value="{{ $nm }}"></option>
    @endforeach
  </datalist>

  <div class="max-w-6xl mx-auto p-4"
       x-data="{
         tab: (location.hash === '#history' ? 'history' : 'orders'),
         showEdit: false,
         showAddOrder: false,
         showAddPayment: false,
         items: [{ item_name: '', ordered_qty: 1, unit_cost: 0 }],
         addRow()    { this.items.push({ item_name:'', ordered_qty:1, unit_cost:0 }); },
         removeRow(i){ if (this.items.length > 1) this.items.splice(i,1); },
         get grandTotal(){ return this.items.reduce((s,it)=> s + (Number(it.ordered_qty)||0)*(Number(it.unit_cost)||0), 0); },
         peso(n){ return '₱' + Number(n||0).toLocaleString('en-PH',{minimumFractionDigits:2, maximumFractionDigits:2}); }
       }">

    <div class="mb-3 flex items-center justify-between">
      <a href="{{ route('finance.supply.index') }}" class="text-sm text-indigo-600 hover:underline">← Back to all suppliers</a>
      @if ($can['full'])
        <a href="{{ route('finance.supply.show', $supplier->id) }}{{ $showDeleted ? '' : '?deleted=1' }}"
           class="text-xs text-slate-500 hover:underline">{{ $showDeleted ? 'Hide deleted' : 'Show deleted' }}</a>
      @endif
    </div>

    @if (session('success'))
      <div class="mb-3 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-green-800">{{ session('success') }}</div>
    @endif
    @if (session('error'))
      <div class="mb-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-red-800">{{ session('error') }}</div>
    @endif
    @if ($errors->any())
      <div class="mb-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-red-800 text-sm">
        <ul class="list-disc list-inside">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
      </div>
    @endif

    {{-- ── Balance summary ─────────────────────────────────────────── --}}
    <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-2">
      <div class="rounded-xl border border-amber-200 bg-amber-50 p-3">
        <div class="text-[11px] font-semibold uppercase text-amber-700">Opening Utang</div>
        <div class="mt-1 text-xl font-bold text-amber-700">{{ $peso($bal['opening']) }}</div>
        @if ($supplier->opening_balance_note)<div class="text-[10px] text-amber-600">{{ $supplier->opening_balance_note }}</div>@endif
      </div>
      <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
        <div class="text-[11px] font-semibold uppercase text-slate-600">Delivered (utang basis)</div>
        <div class="mt-1 text-xl font-bold text-slate-700">{{ $peso($bal['delivered']) }}</div>
        <div class="text-[10px] text-slate-400">ordered (lahat): {{ $peso($bal['ordered']) }}</div>
      </div>
      <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-3">
        <div class="text-[11px] font-semibold uppercase text-emerald-700">Total Paid</div>
        <div class="mt-1 text-xl font-bold text-emerald-700">{{ $peso($bal['paid']) }}</div>
      </div>
      <div class="rounded-xl border border-red-200 bg-red-50 p-3">
        <div class="text-[11px] font-semibold uppercase text-red-700">Balance (Utang)</div>
        <div class="mt-1 text-xl font-bold text-red-700">{{ $peso($bal['balance']) }}</div>
      </div>
    </div>
    <div class="text-[11px] text-slate-400 mb-4">
      Balance = Opening ({{ $peso($bal['opening']) }}) + Delivered ({{ $peso($bal['delivered']) }}) − Paid ({{ $peso($bal['paid']) }})
      · Orders na "ordered" pa lang (di pa dumating) = HINDI pa kasama sa utang.
    </div>

    {{-- Supplier meta + edit (Full) --}}
    <div class="mb-4 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-slate-500">
      <span>📞 {{ $supplier->contact ?: '—' }}</span>
      <span>🗓 Terms: {{ $supplier->terms ?: '—' }}</span>
      @if ($can['full'])
        <button @click="showEdit = !showEdit" class="text-indigo-600 hover:underline text-xs">edit supplier</button>
      @endif
    </div>
    @if ($can['full'])
      <div x-show="showEdit" x-cloak x-transition class="mb-5 rounded-xl border border-indigo-200 bg-indigo-50 p-4">
        <form method="POST" action="{{ route('finance.supply.suppliers.update', $supplier->id) }}" class="grid grid-cols-1 md:grid-cols-3 gap-3">
          @csrf @method('PUT')
          <div><label class="block text-[11px] font-semibold text-indigo-900 mb-1">Name *</label>
            <input name="name" value="{{ $supplier->name }}" required class="w-full border border-indigo-300 rounded px-3 py-2 text-sm bg-white"></div>
          <div><label class="block text-[11px] font-semibold text-indigo-900 mb-1">Contact</label>
            <input name="contact" value="{{ $supplier->contact }}" class="w-full border border-indigo-300 rounded px-3 py-2 text-sm bg-white"></div>
          <div><label class="block text-[11px] font-semibold text-indigo-900 mb-1">Terms</label>
            <input name="terms" value="{{ $supplier->terms }}" class="w-full border border-indigo-300 rounded px-3 py-2 text-sm bg-white"></div>
          <div><label class="block text-[11px] font-semibold text-indigo-900 mb-1">Opening balance (existing utang)</label>
            <input name="opening_balance" type="number" step="0.01" value="{{ $supplier->opening_balance }}" class="w-full border border-indigo-300 rounded px-3 py-2 text-sm bg-white"></div>
          <div class="md:col-span-2"><label class="block text-[11px] font-semibold text-indigo-900 mb-1">Opening note</label>
            <input name="opening_balance_note" value="{{ $supplier->opening_balance_note }}" class="w-full border border-indigo-300 rounded px-3 py-2 text-sm bg-white"></div>
          <div class="md:col-span-3"><label class="block text-[11px] font-semibold text-indigo-900 mb-1">Notes</label>
            <input name="notes" value="{{ $supplier->notes }}" class="w-full border border-indigo-300 rounded px-3 py-2 text-sm bg-white"></div>
          <div class="md:col-span-3 flex justify-end"><button class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">Save</button></div>
        </form>
      </div>
    @endif

    {{-- Tabs --}}
    <div class="mb-4 flex gap-1 border-b border-slate-200 text-sm">
      <button type="button" data-tab="orders" @click="tab='orders'"
              :class="tab==='orders' ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-700'"
              class="-mb-px border-b-2 px-3 py-2 font-semibold">Orders &amp; Payments</button>
      @if ($can['full'])
        <button type="button" data-tab="history" @click="tab='history'"
                :class="tab==='history' ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-700'"
                class="-mb-px border-b-2 px-3 py-2 font-semibold">History <span class="text-[11px] text-slate-400">({{ $history->count() }})</span></button>
      @endif
    </div>

    {{-- ── ORDERS + PAYMENTS ──────────────────────────────────────── --}}
    <div x-show="tab==='orders'" class="grid grid-cols-1 lg:grid-cols-3 gap-5">

      {{-- LEFT: orders (2/3) --}}
      <div class="lg:col-span-2 min-w-0">
        <div class="mb-2 flex items-center justify-between">
          <h2 class="text-lg font-semibold text-slate-800">Supply Orders <span class="text-sm font-normal text-slate-400">({{ $orders->whereNull('deleted_at')->count() }})</span></h2>
          @if ($can['encode'])
            <button @click="showAddOrder = !showAddOrder"
                    class="inline-flex items-center rounded-lg bg-indigo-600 px-3 py-2 text-sm font-semibold text-white hover:bg-indigo-700">+ New Order</button>
          @endif
        </div>

        {{-- Add order form --}}
        @if ($can['encode'])
          <div x-show="showAddOrder" x-cloak x-transition class="mb-4 rounded-xl border border-indigo-200 bg-indigo-50 p-4">
            <form method="POST" action="{{ route('finance.supply.orders.store') }}">
              @csrf
              <input type="hidden" name="supplier_id" value="{{ $supplier->id }}">
              <div class="grid grid-cols-1 md:grid-cols-3 gap-3 mb-3">
                <div><label class="block text-[11px] font-semibold text-indigo-900 mb-1">Order date *</label>
                  <input name="order_date" type="date" required value="{{ \Illuminate\Support\Carbon::now('Asia/Manila')->toDateString() }}" class="w-full border border-indigo-300 rounded px-3 py-2 text-sm bg-white"></div>
                <div><label class="block text-[11px] font-semibold text-indigo-900 mb-1">PO / ref no.</label>
                  <input name="order_no" class="w-full border border-indigo-300 rounded px-3 py-2 text-sm bg-white"></div>
                <div><label class="block text-[11px] font-semibold text-indigo-900 mb-1">Expected delivery</label>
                  <input name="expected_delivery" type="date" class="w-full border border-indigo-300 rounded px-3 py-2 text-sm bg-white"></div>
              </div>

              {{-- dynamic item rows --}}
              <div class="rounded-lg border border-indigo-200 bg-white p-2 mb-3">
                <div class="grid grid-cols-12 gap-2 px-1 pb-1 text-[10px] font-semibold uppercase text-slate-400">
                  <div class="col-span-6">Item</div>
                  <div class="col-span-2 text-right">Qty</div>
                  <div class="col-span-3 text-right">Unit Cost</div>
                  <div class="col-span-1"></div>
                </div>
                <template x-for="(it, idx) in items" :key="idx">
                  <div class="grid grid-cols-12 gap-2 mb-1 items-center">
                    <div class="col-span-6">
                      <input :name="`items[${idx}][item_name]`" x-model="it.item_name" placeholder="Item name" required autocomplete="off"
                             list="moItemNames" class="w-full border border-slate-300 rounded px-2 py-1.5 text-sm">
                    </div>
                    <input :name="`items[${idx}][ordered_qty]`" x-model.number="it.ordered_qty" type="number" min="0" required inputmode="numeric"
                           class="no-spin col-span-2 border border-slate-300 rounded px-2 py-1.5 text-sm text-right">
                    <input :name="`items[${idx}][unit_cost]`" x-model.number="it.unit_cost" type="number" step="0.01" required
                           inputmode="decimal" title="Pwedeng negative para sa discount line (hal. -500)"
                           class="no-spin col-span-3 border border-slate-300 rounded px-2 py-1.5 text-sm text-right">
                    <button type="button" @click="removeRow(idx)" class="col-span-1 text-red-500 hover:text-red-700 text-lg leading-none">×</button>
                  </div>
                </template>
                <div class="flex items-center justify-between mt-2 pt-2 border-t border-slate-100">
                  <button type="button" @click="addRow()" class="text-xs font-semibold text-indigo-600 hover:underline">+ add item</button>
                  <div class="text-sm font-bold text-slate-700">Total: <span x-text="peso(grandTotal)"></span></div>
                </div>
              </div>

              <div class="mb-3">
                <label class="block text-[11px] font-semibold text-indigo-900 mb-1">Notes</label>
                <input name="notes" class="w-full border border-indigo-300 rounded px-3 py-2 text-sm bg-white">
              </div>
              <div class="flex justify-end"><button class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">Save order</button></div>
            </form>
          </div>
        @endif

        {{-- order rows: one line each, expand for items, reports and actions --}}
        <div class="overflow-x-auto rounded-xl border border-slate-200">
          <table class="min-w-full text-sm">
            <thead class="bg-slate-100 text-[11px] uppercase text-slate-500">
              <tr>
                <th class="px-3 py-2 text-left font-semibold">Date</th>
                <th class="px-3 py-2 text-right font-semibold">Items</th>
                <th class="px-3 py-2 text-right font-semibold">Total</th>
                <th class="px-3 py-2 text-left font-semibold">Status</th>
                <th class="px-3 py-2 text-right font-semibold">Received</th>
                <th class="px-3 py-2 text-center font-semibold">Report</th>
                <th class="px-3 py-2"></th>
              </tr>
            </thead>
            @forelse ($orders as $o)
              @php
                $deleted = $o->deleted_at !== null;
                $countedItems = $o->items->whereNotNull('received_qty');
                $rcvUnits = (int) $countedItems->sum('received_qty');
                $ordUnits = (int) $o->items->sum('ordered_qty');
                $var = $countedItems->isEmpty() ? '' : $variance($rcvUnits, (int) $countedItems->sum('ordered_qty'));
                $eSeed = $o->items->map(fn ($it) => [
                  'id'          => $it->id,
                  'item_name'   => $it->item_name,
                  'ordered_qty' => (int) $it->ordered_qty,
                  'unit_cost'   => (float) $it->unit_cost,
                ])->values();
                // Clipboard text para sa "Copy" — DATE tapos ITEM - COUNT per line.
                $copyText = $fmtDate($o->order_date) . "\n"
                  . $o->items->map(fn ($it) => $it->item_name . ' - ' . (int) $it->ordered_qty)->implode("\n");
                $editable = $can['encode'] && !$deleted;
              @endphp
              <tbody id="order-{{ $o->id }}" class="border-t border-slate-100 {{ $deleted ? 'opacity-50 bg-slate-50' : '' }}"
                     x-data="{
                       open: location.hash === '#order-{{ $o->id }}',
                       countOpen: false,
                       editOpen: false,
                       eItems: @js($eSeed),
                       eRemoved: [],
                       eAdd(){ this.eItems.push({id:null,item_name:'',ordered_qty:1,unit_cost:0}); },
                       eRemove(i){ if(this.eItems[i].id) this.eRemoved.push(this.eItems[i].id); this.eItems.splice(i,1); },
                       get eTotal(){ return this.eItems.reduce((s,it)=> s+(Number(it.ordered_qty)||0)*(Number(it.unit_cost)||0), 0); }
                     }">
                <tr class="cursor-pointer hover:bg-slate-50" @click="open = !open">
                  <td class="px-3 py-2 whitespace-nowrap">
                    <span class="font-semibold text-slate-800">{{ $fmtDate($o->order_date) }}</span>
                    @if ($o->order_no)<span class="text-[11px] text-slate-400">· {{ $o->order_no }}</span>@endif
                    @if ($deleted)<span class="ml-1 rounded bg-red-100 px-1.5 text-[10px] font-semibold uppercase text-red-600">deleted</span>@endif
                  </td>
                  <td class="px-3 py-2 text-right text-slate-600">{{ $o->items->count() }}</td>
                  <td class="px-3 py-2 text-right font-semibold text-slate-700 whitespace-nowrap">{{ $peso($o->total_cost) }}</td>
                  <td class="px-3 py-2"><span class="text-[10px] uppercase font-semibold px-2 py-0.5 rounded-full {{ $statusClass($o->status) }}">{{ $o->status }}</span></td>
                  <td class="px-3 py-2 text-right whitespace-nowrap">
                    @if ($countedItems->isEmpty())
                      <span class="text-slate-300">—</span>
                    @else
                      <span class="text-slate-700">{{ $rcvUnits }} / {{ $ordUnits }}</span>
                      @if ($var !== '')<span class="ml-1 text-[11px] font-semibold {{ str_starts_with($var, '+') ? 'text-amber-600' : 'text-red-600' }}">{{ $var }}</span>@endif
                    @endif
                  </td>
                  <td class="px-3 py-2 text-center">
                    @if ($o->reports->count())<span class="text-emerald-600" title="{{ $o->reports->count() }} delivery report file(s)">📎{{ $o->reports->count() }}</span>@else<span class="text-slate-300">—</span>@endif
                  </td>
                  <td class="px-3 py-2 text-right text-slate-400"><span x-text="open ? '▾' : '▸'">▸</span></td>
                </tr>
                <tr x-show="open" x-cloak>
                  <td colspan="7" class="bg-slate-50/60 px-3 pb-3 pt-1">
                    <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] text-slate-500 mb-2">
                      @if ($o->expected_delivery)<span>expected: {{ $fmtDate($o->expected_delivery) }}</span>@endif
                      <span>encoded by: {{ $names[$o->created_by] ?? '—' }}</span>
                      @if ($o->counted_at)<span>counted: {{ $o->counted_at->timezone('Asia/Manila')->format('M j, Y g:i A') }}</span>@endif
                      @if ($deleted)<span class="text-red-500">deleted: {{ $o->deleted_at->timezone('Asia/Manila')->format('M j, Y g:i A') }} ni {{ $names[$o->deleted_by] ?? ('#' . $o->deleted_by) }}</span>@endif
                      <button type="button" title="Copy order (date + item - count)"
                              @click.stop="navigator.clipboard.writeText(@js($copyText)).then(()=>{ $el.textContent='✓ Copied'; setTimeout(()=>{ $el.textContent='📋 Copy'; }, 1500); }).catch(()=>alert('Copy failed'))"
                              class="font-semibold text-indigo-600 hover:underline">📋 Copy</button>
                    </div>

                    {{-- items with variance --}}
                    <table class="min-w-full text-sm bg-white rounded border border-slate-200">
                      <thead class="text-[10px] uppercase text-slate-400">
                        <tr>
                          <th class="px-2 py-1 text-left font-semibold">Item</th>
                          <th class="px-2 py-1 text-right font-semibold">Ordered</th>
                          <th class="px-2 py-1 text-right font-semibold">Unit Cost</th>
                          <th class="px-2 py-1 text-right font-semibold">Subtotal</th>
                          <th class="px-2 py-1 text-right font-semibold">Received</th>
                        </tr>
                      </thead>
                      <tbody class="divide-y divide-slate-50">
                        @foreach ($o->items as $it)
                          <tr>
                            <td class="px-2 py-1 text-slate-700">{{ $it->item_name }}</td>
                            <td class="px-2 py-1 text-right text-slate-600">{{ $it->ordered_qty }}</td>
                            <td class="px-2 py-1 text-right text-slate-500">{{ $peso($it->unit_cost) }}</td>
                            <td class="px-2 py-1 text-right text-slate-700">{{ $peso($it->line_total) }}</td>
                            <td class="px-2 py-1 text-right font-semibold
                              {{ is_null($it->received_qty) ? 'text-slate-300' : ((int) $it->received_qty === (int) $it->ordered_qty ? 'text-emerald-600' : 'text-red-600') }}">
                              @if (is_null($it->received_qty))
                                —
                              @else
                                {{ $it->received_qty }}
                                @if ((int) $it->received_qty !== (int) $it->ordered_qty)
                                  <span class="text-[10px]">({{ $variance($it->received_qty, $it->ordered_qty) }})</span>
                                @endif
                              @endif
                            </td>
                          </tr>
                        @endforeach
                      </tbody>
                    </table>
                    @if ($o->notes)<div class="mt-2 text-xs text-slate-500">📝 {{ $o->notes }}</div>@endif

                    {{-- delivery report files --}}
                    <div class="mt-3">
                      <div class="text-[11px] font-semibold text-slate-600 mb-1">Delivery report</div>
                      <div class="flex flex-wrap gap-2">
                        @forelse ($o->reports as $f)
                          <div class="relative">
                            <a href="{{ $fileUrl($f) }}" target="_blank" rel="noopener" title="Buksan nang buo">
                              @if ($isPdf($f))
                                <span class="flex h-16 w-16 items-center justify-center rounded border border-slate-200 bg-white text-[10px] text-indigo-600">📎 PDF</span>
                              @else
                                <img src="{{ $fileUrl($f) }}" alt="delivery report" class="h-16 w-16 object-cover rounded border border-slate-200 hover:ring-2 hover:ring-indigo-300">
                              @endif
                            </a>
                            @if ($can['full'])
                              <form method="POST" action="{{ route('finance.supply.files.unlink', $f->id) }}" onsubmit="return confirm('Alisin ang file sa order? (Naka-save pa rin ang file.)')" class="absolute -top-1.5 -right-1.5">
                                @csrf @method('DELETE')
                                <button class="bg-red-500 text-white rounded-full w-4 h-4 text-[10px] leading-none flex items-center justify-center" title="Alisin sa order">×</button>
                              </form>
                            @endif
                          </div>
                        @empty
                          <span class="text-[11px] text-slate-400">Wala pang delivery report.</span>
                        @endforelse
                      </div>
                      @if ($editable)
                        <form method="POST" action="{{ route('finance.supply.orders.files.store', $o->id) }}" enctype="multipart/form-data"
                              x-data="fileDrop()" @paste.window="paste($event)" class="mt-2 flex flex-wrap items-center gap-2">
                          @csrf
                          <div @dragover.prevent @drop.prevent="add($event.dataTransfer.files)" @click="$refs.fileInput.click()"
                               class="border-2 border-dashed border-slate-300 rounded-lg px-3 py-1.5 text-[11px] text-slate-600 bg-white cursor-pointer hover:bg-slate-100">
                            📎 Magdagdag ng report: click / drag / <b>Ctrl+V</b>
                          </div>
                          <input type="file" name="reports[]" multiple accept=".jpg,.jpeg,.png,.webp,.pdf" x-ref="fileInput" class="hidden" @change="add($event.target.files)">
                          <template x-for="(f,i) in files" :key="i">
                            <div class="relative">
                              <template x-if="isImg(f)"><img :src="thumb(f)" class="h-10 w-10 object-cover rounded border border-slate-200"></template>
                              <template x-if="!isImg(f)"><div class="h-10 w-10 rounded border border-slate-200 flex items-center justify-center text-[9px] text-slate-500 bg-slate-50">PDF</div></template>
                              <button type="button" @click.stop="remove(i)" class="absolute -top-1.5 -right-1.5 bg-red-500 text-white rounded-full w-4 h-4 text-[10px] leading-none flex items-center justify-center">×</button>
                            </div>
                          </template>
                          <button x-show="files.length" x-cloak class="rounded-md bg-slate-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-800">Upload</button>
                        </form>
                      @endif
                    </div>

                    {{-- lifecycle actions --}}
                    @if ($editable || ($can['full'] && $deleted))
                      <div class="mt-3 flex flex-wrap items-center gap-2 pt-2 border-t border-slate-200">
                        @if ($deleted)
                          <form method="POST" action="{{ route('finance.supply.orders.restore', $o->id) }}">
                            @csrf
                            <button class="rounded-md bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700">Restore</button>
                          </form>
                        @else
                          @if ($o->status === 'ordered')
                            <form method="POST" action="{{ route('finance.supply.orders.deliver', $o->id) }}">
                              @csrf
                              <button class="rounded-md bg-amber-500 px-3 py-1.5 text-xs font-semibold text-white hover:bg-amber-600">Mark Delivered</button>
                            </form>
                          @endif
                          <button @click="countOpen = !countOpen"
                                  class="rounded-md bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700">
                            {{ $o->status === 'counted' ? 'Re-count / Edit' : 'Count / Receive (stock-in)' }}
                          </button>
                          <button @click="editOpen = !editOpen"
                                  class="rounded-md bg-slate-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-700">Edit order</button>
                          @if ($can['full'])
                            <form method="POST" action="{{ route('finance.supply.orders.delete', $o->id) }}" onsubmit="return confirm('Burahin ang order na ito? (Puwedeng i-restore.)')" class="ml-auto">
                              @csrf @method('DELETE')
                              <button class="text-xs text-red-500 hover:underline">delete</button>
                            </form>
                          @endif
                        @endif
                      </div>
                    @endif

                    @if ($editable)
                      {{-- count form: received per item + at least one delivery report --}}
                      <div x-show="countOpen" x-cloak x-transition class="mt-3 rounded-lg border border-emerald-200 bg-emerald-50 p-3">
                        <div class="text-[11px] font-semibold text-emerald-900 mb-2">Ilagay ang AKTWAL na natanggap (checking + stock-in):</div>
                        <form method="POST" action="{{ route('finance.supply.orders.count', $o->id) }}" enctype="multipart/form-data"
                              x-data="fileDrop()" @paste.window="paste($event)">
                          @csrf
                          <div class="space-y-1">
                            @foreach ($o->items as $it)
                              <div class="grid grid-cols-12 gap-2 items-center text-sm">
                                <span class="col-span-6 text-slate-700">{{ $it->item_name }}</span>
                                <span class="col-span-3 text-right text-[11px] text-slate-400">ordered: {{ $it->ordered_qty }}</span>
                                <input type="number" min="0" name="received[{{ $it->id }}]"
                                       value="{{ $it->received_qty ?? $it->ordered_qty }}"
                                       class="col-span-3 border border-emerald-300 rounded px-2 py-1.5 text-sm text-right bg-white">
                              </div>
                            @endforeach
                          </div>
                          <div class="mt-3">
                            <label class="block text-[11px] font-semibold text-emerald-900 mb-1">
                              📎 Delivery report {{ $o->reports->count() ? '(may naka-attach na; opsyonal ang dagdag)' : '* (kailangan, kahit isa)' }}
                            </label>
                            <div @dragover.prevent @drop.prevent="add($event.dataTransfer.files)" @click="$refs.fileInput.click()"
                                 class="border-2 border-dashed border-emerald-300 rounded-lg p-3 text-center text-[11px] text-emerald-700 bg-white cursor-pointer hover:bg-emerald-100">
                              📎 I-click, i-drag, o <b>Ctrl+V</b> para mag-paste ng screenshot ng delivery report
                            </div>
                            <input type="file" name="reports[]" multiple accept=".jpg,.jpeg,.png,.webp,.pdf" x-ref="fileInput" class="hidden" @change="add($event.target.files)">
                            <div class="flex flex-wrap gap-2 mt-2" x-show="files.length" x-cloak>
                              <template x-for="(f,i) in files" :key="i">
                                <div class="relative">
                                  <template x-if="isImg(f)"><img :src="thumb(f)" class="h-14 w-14 object-cover rounded border border-slate-200"></template>
                                  <template x-if="!isImg(f)"><div class="h-14 w-14 rounded border border-slate-200 flex items-center justify-center text-[9px] text-slate-500 bg-slate-50">PDF</div></template>
                                  <button type="button" @click.stop="remove(i)" class="absolute -top-1.5 -right-1.5 bg-red-500 text-white rounded-full w-4 h-4 text-[10px] leading-none flex items-center justify-center">×</button>
                                </div>
                              </template>
                            </div>
                          </div>
                          <div class="flex justify-end mt-3">
                            <button class="rounded-md bg-emerald-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700">Save count (stock-in)</button>
                          </div>
                        </form>
                      </div>

                      {{-- edit-order form (header + items; preserve received counts) --}}
                      <div x-show="editOpen" x-cloak x-transition class="mt-3 rounded-lg border border-slate-300 bg-slate-50 p-3">
                        <div class="text-[11px] font-semibold text-slate-600 mb-2">I-edit ang order (kung mali ang na-order/na-deliver na bilang o presyo):</div>
                        <form method="POST" action="{{ route('finance.supply.orders.update', $o->id) }}">
                          @csrf @method('PUT')
                          <div class="grid grid-cols-1 md:grid-cols-3 gap-2 mb-2">
                            <div><label class="block text-[10px] font-semibold text-slate-500 mb-1">Order date *</label>
                              <input name="order_date" type="date" required value="{{ \Illuminate\Support\Carbon::parse($o->order_date)->toDateString() }}" class="w-full border border-slate-300 rounded px-2 py-1.5 text-sm bg-white"></div>
                            <div><label class="block text-[10px] font-semibold text-slate-500 mb-1">PO / ref</label>
                              <input name="order_no" value="{{ $o->order_no }}" class="w-full border border-slate-300 rounded px-2 py-1.5 text-sm bg-white"></div>
                            <div><label class="block text-[10px] font-semibold text-slate-500 mb-1">Expected delivery</label>
                              <input name="expected_delivery" type="date" value="{{ $o->expected_delivery ? \Illuminate\Support\Carbon::parse($o->expected_delivery)->toDateString() : '' }}" class="w-full border border-slate-300 rounded px-2 py-1.5 text-sm bg-white"></div>
                          </div>

                          <div class="rounded-lg border border-slate-200 bg-white p-2 mb-2">
                            <div class="grid grid-cols-12 gap-2 px-1 pb-1 text-[10px] font-semibold uppercase text-slate-400">
                              <div class="col-span-6">Item</div><div class="col-span-2 text-right">Qty</div><div class="col-span-3 text-right">Unit Cost</div><div class="col-span-1"></div>
                            </div>
                            <template x-for="(it, idx) in eItems" :key="idx">
                              <div class="grid grid-cols-12 gap-2 mb-1 items-center">
                                <input type="hidden" :name="`items[${idx}][id]`" :value="it.id ?? ''">
                                <div class="col-span-6">
                                  <input :name="`items[${idx}][item_name]`" x-model="it.item_name" placeholder="Item name" required autocomplete="off"
                                         list="moItemNames" class="w-full border border-slate-300 rounded px-2 py-1.5 text-sm">
                                </div>
                                <input :name="`items[${idx}][ordered_qty]`" x-model.number="it.ordered_qty" type="number" min="0" required inputmode="numeric"
                                       class="no-spin col-span-2 border border-slate-300 rounded px-2 py-1.5 text-sm text-right">
                                <input :name="`items[${idx}][unit_cost]`" x-model.number="it.unit_cost" type="number" step="0.01" required inputmode="decimal" title="Pwedeng negative para sa discount line (hal. -500)"
                                       class="no-spin col-span-3 border border-slate-300 rounded px-2 py-1.5 text-sm text-right">
                                <button type="button" @click="eRemove(idx)" class="col-span-1 text-red-500 hover:text-red-700 text-lg leading-none">×</button>
                              </div>
                            </template>
                            <div class="flex items-center justify-between mt-2 pt-2 border-t border-slate-100">
                              <button type="button" @click="eAdd()" class="text-xs font-semibold text-indigo-600 hover:underline">+ add item</button>
                              <div class="text-sm font-bold text-slate-700">Total: <span x-text="peso(eTotal)"></span></div>
                            </div>
                          </div>

                          <template x-for="rid in eRemoved" :key="rid"><input type="hidden" name="remove_ids[]" :value="rid"></template>

                          <div class="mb-2"><label class="block text-[10px] font-semibold text-slate-500 mb-1">Notes</label>
                            <input name="notes" value="{{ $o->notes }}" class="w-full border border-slate-300 rounded px-2 py-1.5 text-sm bg-white"></div>
                          <div class="flex justify-end gap-3 items-center">
                            <button type="button" @click="editOpen=false" class="text-xs text-slate-500 hover:underline">cancel</button>
                            <button class="rounded-md bg-slate-700 px-4 py-1.5 text-xs font-semibold text-white hover:bg-slate-800">Save changes</button>
                          </div>
                        </form>
                      </div>
                    @endif
                  </td>
                </tr>
              </tbody>
            @empty
              <tbody><tr><td colspan="7" class="px-3 py-8 text-center text-slate-400">Wala pang order.</td></tr></tbody>
            @endforelse
          </table>
        </div>
      </div>

      {{-- RIGHT: payments + stock-in (1/3) --}}
      <div class="lg:col-span-1 min-w-0">
        <div class="mb-2 flex items-center justify-between">
          <h2 class="text-lg font-semibold text-slate-800">Payments</h2>
          @if ($can['full'])
            <button @click="showAddPayment = !showAddPayment"
                    class="inline-flex items-center rounded-lg bg-emerald-600 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-700">+ Pay</button>
          @endif
        </div>

        @if ($can['full'])
          <div x-show="showAddPayment" x-cloak x-transition class="mb-4 rounded-xl border border-emerald-200 bg-emerald-50 p-4">
            <form method="POST" action="{{ route('finance.supply.payments.store') }}" enctype="multipart/form-data"
                  x-data="fileDrop()" @paste.window="paste($event)">
              @csrf
              <input type="hidden" name="supplier_id" value="{{ $supplier->id }}">
              <div class="mb-2"><label class="block text-[11px] font-semibold text-emerald-900 mb-1">Amount * (partial OK)</label>
                <input name="amount" type="number" step="0.01" min="0.01" required class="w-full border border-emerald-300 rounded px-3 py-2 text-sm bg-white"></div>
              <div class="mb-2"><label class="block text-[11px] font-semibold text-emerald-900 mb-1">Paid date *</label>
                <input name="paid_date" type="date" required value="{{ \Illuminate\Support\Carbon::now('Asia/Manila')->toDateString() }}" class="w-full border border-emerald-300 rounded px-3 py-2 text-sm bg-white"></div>
              <div class="mb-2"><label class="block text-[11px] font-semibold text-emerald-900 mb-1">Method</label>
                <select name="method" class="w-full border border-emerald-300 rounded px-3 py-2 text-sm bg-white">
                  <option value="">—</option>
                  <option value="cash">Cash</option>
                  <option value="gcash">GCash</option>
                  <option value="bank">Bank transfer</option>
                  <option value="check">Check</option>
                </select></div>
              <div class="mb-2"><label class="block text-[11px] font-semibold text-emerald-900 mb-1">Reference no.</label>
                <input name="reference_no" class="w-full border border-emerald-300 rounded px-3 py-2 text-sm bg-white"></div>
              <div class="mb-2">
                <label class="block text-[11px] font-semibold text-emerald-900 mb-1">📎 Resibo (multiple — click / drag / Ctrl+V)</label>
                <div @dragover.prevent @drop.prevent="add($event.dataTransfer.files)" @click="$refs.fileInput.click()"
                     class="border-2 border-dashed border-emerald-300 rounded-lg p-3 text-center text-[11px] text-emerald-700 bg-white cursor-pointer hover:bg-emerald-100">
                  📎 I-click, i-drag, o <b>Ctrl+V</b> para mag-paste ng resibo
                </div>
                <input type="file" name="receipts[]" multiple accept=".jpg,.jpeg,.png,.webp,.pdf" x-ref="fileInput" class="hidden" @change="add($event.target.files)">
                <div class="flex flex-wrap gap-2 mt-2" x-show="files.length" x-cloak>
                  <template x-for="(f,i) in files" :key="i">
                    <div class="relative">
                      <template x-if="isImg(f)"><img :src="thumb(f)" class="h-14 w-14 object-cover rounded border border-slate-200"></template>
                      <template x-if="!isImg(f)"><div class="h-14 w-14 rounded border border-slate-200 flex items-center justify-center text-[9px] text-slate-500 bg-slate-50">PDF</div></template>
                      <button type="button" @click.stop="remove(i)" class="absolute -top-1.5 -right-1.5 bg-red-500 text-white rounded-full w-4 h-4 text-[10px] leading-none flex items-center justify-center">×</button>
                    </div>
                  </template>
                </div>
              </div>
              <div class="mb-3"><label class="block text-[11px] font-semibold text-emerald-900 mb-1">Notes</label>
                <input name="notes" class="w-full border border-emerald-300 rounded px-3 py-2 text-sm bg-white"></div>
              <div class="flex justify-end"><button class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700">Record payment</button></div>
            </form>
          </div>
        @endif

        <div class="rounded-xl border border-slate-200 divide-y divide-slate-100">
          @forelse ($payments as $p)
            @php $rcpts = $p->receipt_list ?? []; $pDeleted = $p->deleted_at !== null; @endphp
            <div class="p-3 {{ $pDeleted ? 'opacity-50 bg-slate-50' : '' }}" x-data="{ editOpen:false }">
              <div class="flex items-center justify-between gap-2">
                <div class="font-bold text-emerald-700">{{ $peso($p->amount) }}
                  @if ($pDeleted)<span class="ml-1 rounded bg-red-100 px-1.5 text-[10px] font-semibold uppercase text-red-600">deleted</span>@endif
                </div>
                <div class="text-[11px] text-slate-400">{{ $fmtDate($p->paid_date) }}</div>
              </div>
              <div class="flex items-center justify-between gap-2 mt-0.5">
                <div class="text-[11px] text-slate-500 min-w-0 truncate">
                  @if ($p->method)<span class="uppercase">{{ $p->method }}</span>@endif
                  @if ($p->reference_no)<span>· {{ $p->reference_no }}</span>@endif
                  @if ($p->notes)<span class="text-slate-400">· 📝 {{ $p->notes }}</span>@endif
                </div>
                @if (count($rcpts))
                  <div class="flex shrink-0 gap-1">
                    @foreach ($rcpts as $rc)
                      <a href="{{ $rc['url'] }}" target="_blank" rel="noopener" title="View receipt">
                        @if ($rc['pdf'])
                          <span class="flex h-9 w-9 items-center justify-center rounded border border-slate-200 text-[9px] text-indigo-600">PDF</span>
                        @else
                          <img src="{{ $rc['url'] }}" alt="receipt" class="h-9 w-9 object-cover rounded border border-slate-200 hover:ring-2 hover:ring-indigo-300">
                        @endif
                      </a>
                    @endforeach
                  </div>
                @else
                  <span class="text-[10px] text-slate-300">no receipt</span>
                @endif
              </div>

              @if ($can['full'])
                <div class="flex items-center justify-end gap-3 mt-1">
                  @if ($pDeleted)
                    <form method="POST" action="{{ route('finance.supply.payments.restore', $p->id) }}">
                      @csrf
                      <button class="text-[11px] font-semibold text-indigo-600 hover:underline">Restore</button>
                    </form>
                  @else
                    <button @click="editOpen=!editOpen" class="text-[11px] text-indigo-600 hover:underline">edit</button>
                    <form method="POST" action="{{ route('finance.supply.payments.delete', $p->id) }}" onsubmit="return confirm('Burahin ang payment? (Puwedeng i-restore.)')">
                      @csrf @method('DELETE')
                      <button class="text-[11px] text-red-400 hover:underline">delete</button>
                    </form>
                  @endif
                </div>

                @unless ($pDeleted)
                  {{-- Edit form (fields + unlink existing receipts + add new via paste/drop/click) --}}
                  <div x-show="editOpen" x-cloak x-transition class="mt-2 rounded-lg border border-indigo-200 bg-indigo-50 p-3"
                       x-data="fileDrop()" @paste.window="paste($event)">
                    <form method="POST" action="{{ route('finance.supply.payments.update', $p->id) }}" enctype="multipart/form-data">
                      @csrf @method('PUT')
                      <div class="grid grid-cols-2 gap-2 mb-2">
                        <div><label class="block text-[10px] font-semibold text-indigo-900 mb-1">Amount *</label>
                          <input name="amount" type="number" step="0.01" min="0.01" required value="{{ $p->amount }}" class="w-full border border-indigo-300 rounded px-2 py-1.5 text-sm bg-white"></div>
                        <div><label class="block text-[10px] font-semibold text-indigo-900 mb-1">Date *</label>
                          <input name="paid_date" type="date" required value="{{ \Illuminate\Support\Carbon::parse($p->paid_date)->toDateString() }}" class="w-full border border-indigo-300 rounded px-2 py-1.5 text-sm bg-white"></div>
                      </div>
                      <div class="grid grid-cols-2 gap-2 mb-2">
                        <div><label class="block text-[10px] font-semibold text-indigo-900 mb-1">Method</label>
                          <select name="method" class="w-full border border-indigo-300 rounded px-2 py-1.5 text-sm bg-white">
                            <option value="">—</option>
                            <option value="cash"  @selected($p->method==='cash')>Cash</option>
                            <option value="gcash" @selected($p->method==='gcash')>GCash</option>
                            <option value="bank"  @selected($p->method==='bank')>Bank transfer</option>
                            <option value="check" @selected($p->method==='check')>Check</option>
                          </select></div>
                        <div><label class="block text-[10px] font-semibold text-indigo-900 mb-1">Ref</label>
                          <input name="reference_no" value="{{ $p->reference_no }}" class="w-full border border-indigo-300 rounded px-2 py-1.5 text-sm bg-white"></div>
                      </div>
                      <div class="mb-2"><label class="block text-[10px] font-semibold text-indigo-900 mb-1">Notes</label>
                        <input name="notes" value="{{ $p->notes }}" class="w-full border border-indigo-300 rounded px-2 py-1.5 text-sm bg-white"></div>

                      @php $existing = array_values(array_filter($rcpts, fn ($r) => ($r['id'] ?? 0) > 0)); @endphp
                      @if (count($existing))
                        <div class="mb-2">
                          <div class="text-[10px] font-semibold text-indigo-900 mb-1">Existing receipts (× = alisin sa payment; naka-save pa rin ang file):</div>
                          <div class="flex flex-wrap gap-1.5">
                            @foreach ($existing as $rc)
                              <div class="relative" :class="isRemoved({{ $rc['id'] }}) ? 'opacity-30' : ''">
                                @if ($rc['pdf'])
                                  <span class="flex h-12 w-12 items-center justify-center rounded border border-slate-200 bg-white text-[9px] text-indigo-600">PDF</span>
                                @else
                                  <img src="{{ $rc['url'] }}" alt="receipt" class="h-12 w-12 object-cover rounded border border-slate-200">
                                @endif
                                <button type="button" @click="toggleRemove({{ $rc['id'] }})"
                                        class="absolute -top-1.5 -right-1.5 bg-red-500 text-white rounded-full w-4 h-4 text-[10px] leading-none flex items-center justify-center"
                                        x-text="isRemoved({{ $rc['id'] }}) ? '↺' : '×'"></button>
                              </div>
                            @endforeach
                          </div>
                        </div>
                      @endif
                      <template x-for="id in removed" :key="id"><input type="hidden" name="remove_receipt_ids[]" :value="id"></template>

                      <div class="mb-2">
                        <div class="text-[10px] font-semibold text-indigo-900 mb-1">Magdagdag ng resibo (click / drag / Ctrl+V):</div>
                        <div @dragover.prevent @drop.prevent="add($event.dataTransfer.files)" @click="$refs.fileInput.click()"
                             class="border-2 border-dashed border-indigo-300 rounded-lg p-2 text-center text-[10px] text-indigo-700 bg-white cursor-pointer hover:bg-indigo-100">
                          📎 click / drag / <b>Ctrl+V</b>
                        </div>
                        <input type="file" name="receipts[]" multiple accept=".jpg,.jpeg,.png,.webp,.pdf" x-ref="fileInput" class="hidden" @change="add($event.target.files)">
                        <div class="flex flex-wrap gap-2 mt-2" x-show="files.length" x-cloak>
                          <template x-for="(f,i) in files" :key="i">
                            <div class="relative">
                              <template x-if="isImg(f)"><img :src="thumb(f)" class="h-12 w-12 object-cover rounded border border-slate-200"></template>
                              <template x-if="!isImg(f)"><div class="h-12 w-12 rounded border border-slate-200 flex items-center justify-center text-[9px] text-slate-500 bg-slate-50">PDF</div></template>
                              <button type="button" @click.stop="remove(i)" class="absolute -top-1.5 -right-1.5 bg-red-500 text-white rounded-full w-4 h-4 text-[10px] leading-none flex items-center justify-center">×</button>
                            </div>
                          </template>
                        </div>
                      </div>

                      <div class="flex justify-end gap-2">
                        <button type="button" @click="editOpen=false" class="text-xs text-slate-500 hover:underline">cancel</button>
                        <button class="rounded-md bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700">Save changes</button>
                      </div>
                    </form>
                  </div>
                @endunless
              @endif
            </div>
          @empty
            <div class="p-6 text-center text-slate-400 text-sm">Wala pang bayad.</div>
          @endforelse
        </div>

        {{-- ── Stock-in summary ─────────────────────────────────────── --}}
        <h3 class="text-sm font-semibold text-slate-700 mt-6 mb-2">Stock-In (counted)</h3>
        <div class="rounded-lg border border-slate-200 overflow-hidden">
          <table class="min-w-full text-sm">
            <thead class="bg-slate-100 text-[10px] uppercase text-slate-500">
              <tr><th class="px-2 py-1.5 text-left">Item</th><th class="px-2 py-1.5 text-right">Units</th><th class="px-2 py-1.5 text-right">Cost</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-50">
              @forelse ($stockIn as $si)
                <tr><td class="px-2 py-1.5 text-slate-700">{{ $si->item_name }}</td>
                  <td class="px-2 py-1.5 text-right font-semibold text-slate-700">{{ (int) $si->units }}</td>
                  <td class="px-2 py-1.5 text-right text-slate-500">{{ $peso($si->cost) }}</td></tr>
              @empty
                <tr><td colspan="3" class="px-2 py-4 text-center text-slate-400 text-xs">Wala pang na-count na order.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
      </div>
    </div>

    {{-- ── HISTORY (Full / CEO) ───────────────────────────────────── --}}
    @if ($can['full'])
      <div x-show="tab==='history'" x-cloak>
        <div class="mb-2 flex items-center justify-between">
          <h2 class="text-lg font-semibold text-slate-800">History</h2>
          <a href="{{ route('finance.supply.log', ['supplier' => $supplier->id]) }}" class="text-xs text-indigo-600 hover:underline">Buong log ng supplier →</a>
        </div>
        @include('finance.supply.partials.log-table', ['logRows' => $history, 'names' => $names, 'supplierNames' => [$supplier->id => $supplier->name]])
      </div>
    @endif
  </div>

  {{-- Free-input file uploader: click / drag-drop / Ctrl+V paste, multiple files.
       DataTransfer-backed kaya kasama lahat (kahit pasted blobs) sa native form submit. --}}
  <script>
    function fileDrop() {
      return {
        dt: new DataTransfer(),
        files: [],
        removed: [],   // existing receipt ids na aalisin (edit form)
        add(list) {
          for (const f of (list || [])) {
            if (f && (f.type.startsWith('image/') || f.type === 'application/pdf')) this.dt.items.add(f);
          }
          this.sync();
        },
        sync() {
          if (this.$refs.fileInput) this.$refs.fileInput.files = this.dt.files;
          this.files = Array.from(this.dt.files);
        },
        remove(i) {
          const n = new DataTransfer();
          Array.from(this.dt.files).forEach((f, idx) => { if (idx !== i) n.items.add(f); });
          this.dt = n; this.sync();
        },
        paste(e) {
          if (this.$el.offsetParent === null) return;   // skip kapag hidden ang form
          const items = e.clipboardData ? e.clipboardData.items : [];
          let got = false;
          for (const it of items) {
            if (it.type && it.type.startsWith('image/')) {
              const b = it.getAsFile();
              if (b) { this.dt.items.add(b); got = true; }
            }
          }
          if (got) { e.preventDefault(); this.sync(); }
        },
        thumb(f) { return URL.createObjectURL(f); },
        isImg(f) { return f.type.startsWith('image/'); },
        toggleRemove(id) {
          const i = this.removed.indexOf(id);
          if (i >= 0) this.removed.splice(i, 1); else this.removed.push(id);
        },
        isRemoved(id) { return this.removed.includes(id); },
      };
    }
  </script>
</x-layout>
