{{-- Detail of one order in the Transactions list: items, delivery report files, actions, the count and edit forms,
     and (Full, CEO) its history. Inside the row's x-data (open, countOpen, editOpen).
     Spec 423: the row actions (Mark delivered with its date, Count, Restore) live here; pcs/box per line (Encode and
     up); the delivered date (Full, CEO) in the edit form. $linePcs: [line id => pcs/box], $today: Manila Y-m-d. --}}
@php
  $editable = $can['encode'] && !$deleted;
  $linePcs = $linePcs ?? [];
  $today = $today ?? \Illuminate\Support\Carbon::now('Asia/Manila')->toDateString();
  $boxes = fn ($qty, $per) => $per ? \App\Services\SupplyFinance\SupplyLines::number(round($qty / $per, 2)) : '';
  $fileUrl = fn ($f) => \Illuminate\Support\Facades\Storage::disk('public')->url($f->path);
  $isPdf = fn ($f) => str_ends_with(strtolower((string) $f->path), '.pdf');
  $copyText = $fmtDate($o->order_date) . "\n" . $o->items->map(fn ($it) => $it->item_name . ' - ' . (int) $it->ordered_qty)->implode("\n");
@endphp

<div class="grid gap-5 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
  <div class="min-w-0 space-y-4">
    <dl class="flex flex-wrap gap-x-6 gap-y-1 text-sm text-gray-600">
      <div><dt class="inline text-gray-400">Order date</dt> <dd class="inline text-gray-800">{{ $fmtDate($o->order_date) }}</dd></div>
      @if ($o->order_no)<div><dt class="inline text-gray-400">PO / ref</dt> <dd class="inline text-gray-800">{{ $o->order_no }}</dd></div>@endif
      @if ($o->expected_delivery)<div><dt class="inline text-gray-400">Expected</dt> <dd class="inline text-gray-800">{{ $fmtDate($o->expected_delivery) }}</dd></div>@endif
      @if ($o->delivered_at)<div><dt class="inline text-gray-400">Delivered</dt> <dd class="inline text-gray-800">{{ $o->delivered_at->timezone('Asia/Manila')->format('M j, Y') }}</dd></div>@endif
      @if ($o->counted_at)<div><dt class="inline text-gray-400">Counted</dt> <dd class="inline text-gray-800">{{ $o->counted_at->timezone('Asia/Manila')->format('M j, Y g:i A') }}</dd></div>@endif
      <div><dt class="inline text-gray-400">Encoded by</dt> <dd class="inline text-gray-800">{{ $names[$o->created_by] ?? '—' }}</dd></div>
      @if ($deleted)<div class="text-red-700">Deleted {{ $o->deleted_at->timezone('Asia/Manila')->format('M j, Y g:i A') }} by {{ $names[$o->deleted_by] ?? ('#' . $o->deleted_by) }}</div>@endif
    </dl>

    <div class="overflow-x-auto rounded-lg border border-gray-200 bg-white">
      <table class="min-w-full text-sm">
        <thead class="bg-gray-50 text-xs font-semibold uppercase tracking-wide text-gray-500">
          <tr>
            <th class="px-3 py-2 text-left">Item</th><th class="px-3 py-2 text-right">Ordered</th><th class="px-3 py-2 text-right">Unit cost</th>
            <th class="px-3 py-2 text-right">Subtotal</th><th class="px-3 py-2 text-right">Received</th>
            <th class="px-3 py-2 text-right">Pcs/box</th><th class="px-3 py-2 text-right">Boxes</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-gray-100">
          @foreach ($o->items as $it)
            @php
              $d = is_null($it->received_qty) ? null : (int) $it->received_qty - (int) $it->ordered_qty;
              $per = $linePcs[$it->id] ?? null;
            @endphp
            <tr>
              <td class="px-3 py-2 text-gray-800">{{ $it->item_name }}</td>
              <td class="px-3 py-2 text-right text-gray-700">{{ $it->ordered_qty }}</td>
              <td class="whitespace-nowrap px-3 py-2 text-right text-gray-600">{{ $peso($it->unit_cost) }}</td>
              <td class="whitespace-nowrap px-3 py-2 text-right text-gray-800">{{ $peso($it->line_total) }}</td>
              <td class="whitespace-nowrap px-3 py-2 text-right font-semibold {{ $d === null ? 'text-gray-400' : ($d === 0 ? 'text-emerald-700' : 'text-red-600') }}">
                @if ($d === null) <span class="font-normal">Not counted</span>
                @else {{ $it->received_qty }} @if ($d !== 0)<span class="text-xs">({{ $d > 0 ? '+' . $d : '−' . abs($d) }})</span>@endif
                @endif
              </td>
              <td class="whitespace-nowrap px-3 py-1.5 text-right text-gray-700">
                @if ($editable)
                  {{-- A current setting of the item (every order of it, old ones too). Blank clears it. --}}
                  <form method="POST" action="{{ route('finance.supply.items.pcs') }}" class="flex items-center justify-end gap-1" data-pcs-form @click.stop>
                    @csrf
                    <input type="hidden" name="item_id" value="{{ $it->id }}">
                    <input type="number" name="pcs_per_box" min="1" max="100000" step="1" inputmode="numeric" value="{{ $per }}" placeholder="—"
                           aria-label="Pcs per box of {{ $it->item_name }}" class="no-spin h-8 w-16 rounded-lg border border-gray-300 px-2 text-right text-sm">
                    <button class="h-8 rounded-lg px-2 text-xs font-semibold text-blue-600 hover:bg-blue-50">Save</button>
                  </form>
                @else
                  {{ $per ?? '' }}
                @endif
              </td>
              <td class="whitespace-nowrap px-3 py-2 text-right text-gray-700">{{ $boxes((int) $it->ordered_qty, $per) }}</td>
            </tr>
          @endforeach
        </tbody>
        <tfoot class="border-t border-gray-200 bg-gray-50 text-sm">
          <tr><td class="px-3 py-2 font-semibold text-gray-700" colspan="3">Total</td><td class="whitespace-nowrap px-3 py-2 text-right font-semibold text-gray-900">{{ $peso($o->total_cost) }}</td><td colspan="3"></td></tr>
        </tfoot>
      </table>
    </div>
    @if ($o->notes)<p class="text-sm text-gray-600"><i class="fa-regular fa-note-sticky text-gray-400"></i> {{ $o->notes }}</p>@endif

    {{-- Actions --}}
    <div class="flex flex-wrap items-center gap-2">
      @if ($deleted)
        @if ($can['full'])
          <form method="POST" action="{{ route('finance.supply.orders.restore', $o->id) }}">@csrf
            <button data-action="restore" class="h-9 rounded-lg border border-gray-300 bg-white px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50">Restore</button></form>
        @endif
      @elseif ($editable)
        @if ($o->status === 'ordered')
          {{-- Spec 423: the day it arrived (today by default, never a future day). --}}
          <form method="POST" action="{{ route('finance.supply.orders.deliver', $o->id) }}" class="flex flex-wrap items-center gap-2" data-deliver-form>@csrf
            <label class="flex items-center gap-2 text-sm text-gray-600">Delivered on
              <input type="date" name="delivered_on" required value="{{ $today }}" max="{{ $today }}" class="h-9 rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-800"></label>
            <button data-action="deliver" class="inline-flex h-9 items-center gap-1.5 whitespace-nowrap rounded-lg border border-gray-300 bg-white px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50">
              <i class="fa-solid fa-truck-ramp-box text-xs"></i> Mark delivered</button></form>
        @endif
        <button type="button" @if ($o->status === 'delivered') data-action="count" @endif
                @click="countOpen = !countOpen; editOpen = false; $nextTick(() => countOpen && $refs.countForm?.scrollIntoView({ block: 'nearest', behavior: 'smooth' }))"
                class="h-9 rounded-lg border border-emerald-600 bg-white px-3 text-sm font-semibold text-emerald-700 hover:bg-emerald-50">
          {{ $o->status === 'counted' ? 'Re-count' : 'Count delivery' }}</button>
        <button type="button" @click="editOpen = !editOpen; countOpen = false"
                class="h-9 rounded-lg border border-gray-300 bg-white px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50">Edit order</button>
      @endif
      <button type="button" title="Copy the date and each item with its quantity"
              @click="navigator.clipboard.writeText(@js($copyText)).then(() => { $el.textContent = 'Copied'; setTimeout(() => { $el.textContent = 'Copy items'; }, 1500); }).catch(() => alert('Copy failed'))"
              class="h-9 rounded-lg px-3 text-sm font-semibold text-blue-600 hover:bg-blue-50">Copy items</button>
      @if ($can['full'] && !$deleted)
        <form method="POST" action="{{ route('finance.supply.orders.delete', $o->id) }}" onsubmit="return confirm('Delete this order? You can restore it later.')" class="ml-auto">
          @csrf @method('DELETE')
          <button class="h-9 rounded-lg px-3 text-sm font-semibold text-red-600 hover:bg-red-50">Delete</button>
        </form>
      @endif
    </div>

    @if ($editable)
      {{-- Count: received quantity per line + at least one delivery report file --}}
      <div x-show="countOpen" x-cloak x-ref="countForm" class="scroll-mt-32 rounded-lg border border-emerald-200 bg-white p-4" data-count-form>
        <h3 class="text-sm font-semibold text-gray-900">Count this delivery</h3>
        <p class="mt-0.5 text-sm text-gray-500">Enter what actually arrived, and attach the stock delivery report.</p>
        <form method="POST" action="{{ route('finance.supply.orders.count', $o->id) }}" enctype="multipart/form-data"
              x-data="fileDrop()" @paste.window="paste($event)" class="mt-3 space-y-3">
          @csrf
          <div class="divide-y divide-gray-100 rounded-lg border border-gray-200">
            @foreach ($o->items as $it)
              <label class="grid grid-cols-[minmax(0,1fr)_auto_6rem] items-center gap-3 px-3 py-2 text-sm">
                <span class="min-w-0 truncate text-gray-800">{{ $it->item_name }}</span>
                <span class="whitespace-nowrap text-xs text-gray-500">ordered {{ $it->ordered_qty }}</span>
                <input type="number" min="0" inputmode="numeric" name="received[{{ $it->id }}]" value="{{ $it->received_qty ?? $it->ordered_qty }}"
                       aria-label="Received {{ $it->item_name }}" class="no-spin h-9 rounded-lg border border-gray-300 px-2 text-right text-sm">
              </label>
            @endforeach
          </div>
          <div>
            <div class="text-sm font-medium text-gray-700">Delivery report
              <span class="font-normal {{ $o->reports->count() ? 'text-gray-400' : 'text-red-600' }}">{{ $o->reports->count() ? '(already attached; more is optional)' : '(required: at least one file)' }}</span>
            </div>
            @include('finance.supply.partials.drop-zone', ['name' => 'reports[]', 'hint' => 'Paste a screenshot (Ctrl+V), drop or choose files'])
          </div>
          <div class="flex justify-end gap-2">
            <button type="button" @click="countOpen = false" class="h-9 rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50">Cancel</button>
            <button class="h-9 rounded-lg bg-emerald-600 px-4 text-sm font-semibold text-white hover:bg-emerald-700">Save count</button>
          </div>
        </form>
      </div>

      {{-- Edit order: header and lines (received counts stay) --}}
      <div x-show="editOpen" x-cloak data-edit-form class="scroll-mt-32 rounded-lg border border-gray-300 bg-white p-4"
           x-data="{ eItems: @js($o->items->map(fn ($it) => ['id' => $it->id, 'item_name' => $it->item_name, 'ordered_qty' => (int) $it->ordered_qty, 'unit_cost' => (float) $it->unit_cost])->values()),
                     eRemoved: [],
                     eAdd() { this.eItems.push({ id: null, item_name: '', ordered_qty: 1, unit_cost: 0 }); },
                     eRemove(i) { if (this.eItems[i].id) this.eRemoved.push(this.eItems[i].id); this.eItems.splice(i, 1); },
                     get eTotal() { return this.eItems.reduce((s, it) => s + (Number(it.ordered_qty) || 0) * (Number(it.unit_cost) || 0), 0); } }">
        <h3 class="text-sm font-semibold text-gray-900">Edit order</h3>
        <form method="POST" action="{{ route('finance.supply.orders.update', $o->id) }}" class="mt-3 space-y-3">
          @csrf @method('PUT')
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <label class="block text-sm font-medium text-gray-700">Order date
              <input name="order_date" type="date" required value="{{ \Illuminate\Support\Carbon::parse($o->order_date)->toDateString() }}" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-2 text-sm"></label>
            <label class="block text-sm font-medium text-gray-700">PO / ref
              <input name="order_no" value="{{ $o->order_no }}" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-2 text-sm"></label>
            <label class="block text-sm font-medium text-gray-700">Expected delivery
              <input name="expected_delivery" type="date" value="{{ $o->expected_delivery ? \Illuminate\Support\Carbon::parse($o->expected_delivery)->toDateString() : '' }}" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-2 text-sm"></label>
            @if ($can['full'] && in_array($o->status, ['delivered', 'counted'], true))
              {{-- Spec 423: Full and the CEO fix the day it arrived. --}}
              <label class="block text-sm font-medium text-gray-700">Delivered on
                <input name="delivered_on" type="date" value="{{ $o->delivered_at ? $o->delivered_at->timezone('Asia/Manila')->toDateString() : '' }}" max="{{ $today }}" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-2 text-sm"></label>
            @endif
          </div>
          <div class="space-y-2 rounded-lg border border-gray-200 p-3">
            <template x-for="(it, idx) in eItems" :key="idx">
              <div class="grid grid-cols-12 items-center gap-2">
                <input type="hidden" :name="`items[${idx}][id]`" :value="it.id ?? ''">
                <input :name="`items[${idx}][item_name]`" x-model="it.item_name" placeholder="Item name" required autocomplete="off" list="moItemNames"
                       class="col-span-6 rounded-lg border border-gray-300 px-2 py-2 text-sm">
                <input :name="`items[${idx}][ordered_qty]`" x-model.number="it.ordered_qty" type="number" min="0" required inputmode="numeric" aria-label="Quantity"
                       class="no-spin col-span-2 rounded-lg border border-gray-300 px-2 py-2 text-right text-sm">
                <input :name="`items[${idx}][unit_cost]`" x-model.number="it.unit_cost" type="number" step="0.01" required inputmode="decimal" aria-label="Unit cost"
                       title="A negative cost makes a discount line (e.g. -500)" class="no-spin col-span-3 rounded-lg border border-gray-300 px-2 py-2 text-right text-sm">
                <button type="button" @click="eRemove(idx)" class="col-span-1 grid h-9 place-items-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-600" aria-label="Remove line"><i class="fa-solid fa-xmark"></i></button>
              </div>
            </template>
            <div class="flex items-center justify-between border-t border-gray-100 pt-2">
              <button type="button" @click="eAdd()" class="text-sm font-semibold text-blue-600 hover:underline"><i class="fa-solid fa-plus text-xs"></i> Add line</button>
              <div class="text-sm text-gray-600">Total <span class="ml-1 font-semibold text-gray-900" x-text="supplyPeso(eTotal)"></span></div>
            </div>
          </div>
          <template x-for="rid in eRemoved" :key="rid"><input type="hidden" name="remove_ids[]" :value="rid"></template>
          <label class="block text-sm font-medium text-gray-700">Notes
            <input name="notes" value="{{ $o->notes }}" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-2 text-sm"></label>
          <div class="flex justify-end gap-2">
            <button type="button" @click="editOpen = false" class="h-9 rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50">Cancel</button>
            <button class="h-9 rounded-lg bg-gray-900 px-4 text-sm font-semibold text-white hover:bg-gray-800">Save changes</button>
          </div>
        </form>
      </div>
    @endif
  </div>

  <div class="min-w-0 space-y-4">
    {{-- Delivery report files --}}
    <section>
      <h3 class="text-sm font-semibold text-gray-900">Delivery report</h3>
      <div class="mt-2 flex flex-wrap gap-3">
        @forelse ($o->reports as $f)
          @php $fname = $fileNames['file:' . $f->id] ?? basename((string) $f->path); @endphp
          <figure class="relative w-24">
            <a href="{{ $fileUrl($f) }}" target="_blank" rel="noopener" title="Open {{ $fname }}" class="block">
              @if ($isPdf($f))
                <span class="grid h-24 w-24 place-items-center rounded-lg border border-gray-200 bg-white text-sm font-semibold text-blue-600"><span><i class="fa-regular fa-file-pdf"></i> PDF</span></span>
              @else
                <img src="{{ $fileUrl($f) }}" alt="Delivery report {{ $fname }}" class="h-24 w-24 rounded-lg border border-gray-200 object-cover hover:ring-2 hover:ring-blue-300">
              @endif
            </a>
            <figcaption class="mt-1 truncate text-xs text-gray-500" title="{{ $fname }}">{{ $fname }}</figcaption>
            @if ($can['full'])
              <form method="POST" action="{{ route('finance.supply.files.unlink', $f->id) }}" onsubmit="return confirm('Remove this file from the order? The file itself is kept.')" class="absolute -right-2 -top-2">
                @csrf @method('DELETE')
                <button class="grid h-6 w-6 place-items-center rounded-full bg-red-500 text-xs text-white shadow" title="Remove from the order" aria-label="Remove file from the order"><i class="fa-solid fa-xmark"></i></button>
              </form>
            @endif
          </figure>
        @empty
          <p class="text-sm text-gray-500">No delivery report yet.</p>
        @endforelse
      </div>
      @if ($editable)
        <form method="POST" action="{{ route('finance.supply.orders.files.store', $o->id) }}" enctype="multipart/form-data"
              x-data="fileDrop()" @paste.window="if (!countOpen) paste($event)" x-show="!countOpen" class="mt-3">
          @csrf
          @include('finance.supply.partials.drop-zone', ['name' => 'reports[]', 'hint' => 'Add report files: paste, drop or choose'])
          <div class="mt-2 flex justify-end" x-show="files.length" x-cloak>
            <button class="h-9 rounded-lg bg-gray-900 px-4 text-sm font-semibold text-white hover:bg-gray-800">Upload</button>
          </div>
        </form>
      @endif
    </section>

    @if ($can['full'])
      @include('finance.supply.partials.record-history', ['logRows' => $logRows])
    @endif
  </div>
</div>
