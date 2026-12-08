{{-- The New order / New payment / New supplier dialogs and the page scripts, included at the end of every Supply
     Finance page. Opened by a `supply-new` window event: { form: 'order'|'payment'|'supplier', supplier: id }.
     Needs $can, $supplierOptions, $itemNames; $defaultSupplier (id) on a supplier page. --}}
@php $defaultSupplier = $defaultSupplier ?? null; @endphp

<datalist id="moItemNames">
  @foreach ($itemNames as $nm)
    <option value="{{ $nm }}"></option>
  @endforeach
</datalist>

@if ($can['encode'])
<div x-data="{ dialog: null, supplier: @js($defaultSupplier ? (string) $defaultSupplier : '') }"
     @supply-new.window="dialog = $event.detail.form; if ($event.detail.supplier) supplier = String($event.detail.supplier); $nextTick(() => $refs['first_' + dialog]?.focus())"
     @keydown.escape.window="dialog = null">
  <div x-show="dialog" x-cloak class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-gray-900/40 p-4 sm:p-8" @click.self="dialog = null">

    {{-- New order --}}
    <section x-show="dialog === 'order'" role="dialog" aria-modal="true" aria-labelledby="dlg-order-title" data-dialog="order"
             class="w-full max-w-2xl rounded-xl bg-white shadow-xl"
             x-data="{ items: [{ item_name: '', ordered_qty: 1, unit_cost: 0 }],
                       addRow() { this.items.push({ item_name: '', ordered_qty: 1, unit_cost: 0 }); },
                       removeRow(i) { if (this.items.length > 1) this.items.splice(i, 1); },
                       get total() { return this.items.reduce((s, it) => s + (Number(it.ordered_qty) || 0) * (Number(it.unit_cost) || 0), 0); } }">
      <header class="flex items-center justify-between border-b border-gray-100 px-5 py-4">
        <h2 id="dlg-order-title" class="text-base font-semibold text-gray-900">New order</h2>
        <button type="button" @click="dialog = null" class="grid h-9 w-9 place-items-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
      </header>
      <form method="POST" action="{{ route('finance.supply.orders.store') }}" class="space-y-4 px-5 py-4">
        @csrf
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <label class="block text-sm font-medium text-gray-700">Supplier
            <select name="supplier_id" x-model="supplier" required x-ref="first_order" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
              <option value="">Choose a supplier…</option>
              @foreach ($supplierOptions as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach
            </select>
          </label>
          <label class="block text-sm font-medium text-gray-700">Order date
            <input name="order_date" type="date" required value="{{ \Illuminate\Support\Carbon::now('Asia/Manila')->toDateString() }}" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
          </label>
          <label class="block text-sm font-medium text-gray-700">PO / reference no. <span class="font-normal text-gray-400">(optional)</span>
            <input name="order_no" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
          </label>
          <label class="block text-sm font-medium text-gray-700">Expected delivery <span class="font-normal text-gray-400">(optional)</span>
            <input name="expected_delivery" type="date" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
          </label>
        </div>

        <div class="rounded-lg border border-gray-200">
          <div class="grid grid-cols-12 gap-2 border-b border-gray-100 bg-gray-50 px-3 py-2 text-xs font-semibold uppercase tracking-wide text-gray-500">
            <div class="col-span-6">Item</div><div class="col-span-2 text-right">Qty</div><div class="col-span-3 text-right">Unit cost</div><div class="col-span-1"></div>
          </div>
          <div class="space-y-2 p-3">
            <template x-for="(it, idx) in items" :key="idx">
              <div class="grid grid-cols-12 items-center gap-2">
                <input :name="`items[${idx}][item_name]`" x-model="it.item_name" placeholder="Item name" required autocomplete="off" list="moItemNames"
                       class="col-span-6 rounded-lg border border-gray-300 px-2 py-2 text-sm">
                <input :name="`items[${idx}][ordered_qty]`" x-model.number="it.ordered_qty" type="number" min="0" required inputmode="numeric"
                       class="no-spin col-span-2 rounded-lg border border-gray-300 px-2 py-2 text-right text-sm" aria-label="Quantity">
                <input :name="`items[${idx}][unit_cost]`" x-model.number="it.unit_cost" type="number" step="0.01" required inputmode="decimal"
                       title="A negative cost makes a discount line (e.g. -500)" aria-label="Unit cost"
                       class="no-spin col-span-3 rounded-lg border border-gray-300 px-2 py-2 text-right text-sm">
                <button type="button" @click="removeRow(idx)" class="col-span-1 grid h-9 place-items-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-600" aria-label="Remove line"><i class="fa-solid fa-xmark"></i></button>
              </div>
            </template>
          </div>
          <div class="flex items-center justify-between border-t border-gray-100 px-3 py-2">
            <button type="button" @click="addRow()" class="text-sm font-semibold text-blue-600 hover:underline"><i class="fa-solid fa-plus text-xs"></i> Add line</button>
            <div class="text-sm text-gray-600">Total <span class="ml-1 text-base font-semibold text-gray-900" x-text="supplyPeso(total)"></span></div>
          </div>
        </div>

        <label class="block text-sm font-medium text-gray-700">Notes <span class="font-normal text-gray-400">(optional)</span>
          <input name="notes" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
        </label>
        <div class="flex justify-end gap-2 border-t border-gray-100 pt-4">
          <button type="button" @click="dialog = null" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Cancel</button>
          <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">Save order</button>
        </div>
      </form>
    </section>

    {{-- New payment (Full, CEO) --}}
    @if ($can['full'])
      <section x-show="dialog === 'payment'" role="dialog" aria-modal="true" aria-labelledby="dlg-payment-title" data-dialog="payment"
               class="w-full max-w-lg rounded-xl bg-white shadow-xl">
        <header class="flex items-center justify-between border-b border-gray-100 px-5 py-4">
          <h2 id="dlg-payment-title" class="text-base font-semibold text-gray-900">New payment</h2>
          <button type="button" @click="dialog = null" class="grid h-9 w-9 place-items-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
        </header>
        <form method="POST" action="{{ route('finance.supply.payments.store') }}" enctype="multipart/form-data"
              x-data="fileDrop()" @paste.window="paste($event)" class="space-y-4 px-5 py-4">
          @csrf
          <label class="block text-sm font-medium text-gray-700">Supplier
            <select name="supplier_id" x-model="supplier" required x-ref="first_payment" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
              <option value="">Choose a supplier…</option>
              @foreach ($supplierOptions as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach
            </select>
          </label>
          <div class="grid grid-cols-2 gap-3">
            <label class="block text-sm font-medium text-gray-700">Amount (₱)
              <input name="amount" type="number" step="0.01" min="0.01" required inputmode="decimal" class="no-spin mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
            </label>
            <label class="block text-sm font-medium text-gray-700">Paid on
              <input name="paid_date" type="date" required value="{{ \Illuminate\Support\Carbon::now('Asia/Manila')->toDateString() }}" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
            </label>
            <label class="block text-sm font-medium text-gray-700">Method
              <select name="method" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                <option value="">—</option><option value="cash">Cash</option><option value="gcash">GCash</option>
                <option value="bank">Bank transfer</option><option value="check">Check</option>
              </select>
            </label>
            <label class="block text-sm font-medium text-gray-700">Reference no.
              <input name="reference_no" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
            </label>
          </div>
          <div>
            <div class="text-sm font-medium text-gray-700">Receipts <span class="font-normal text-gray-400">(optional, several allowed)</span></div>
            @include('finance.supply.partials.drop-zone', ['name' => 'receipts[]', 'hint' => 'Paste (Ctrl+V), drop or choose receipt images or PDFs'])
          </div>
          <label class="block text-sm font-medium text-gray-700">Notes <span class="font-normal text-gray-400">(optional)</span>
            <input name="notes" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
          </label>
          <div class="flex justify-end gap-2 border-t border-gray-100 pt-4">
            <button type="button" @click="dialog = null" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Cancel</button>
            <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">Record payment</button>
          </div>
        </form>
      </section>
    @endif

    {{-- New supplier (Encode and up; the opening balance is Full only) --}}
    <section x-show="dialog === 'supplier'" role="dialog" aria-modal="true" aria-labelledby="dlg-supplier-title" data-dialog="supplier"
             class="w-full max-w-lg rounded-xl bg-white shadow-xl">
      <header class="flex items-center justify-between border-b border-gray-100 px-5 py-4">
        <h2 id="dlg-supplier-title" class="text-base font-semibold text-gray-900">New supplier</h2>
        <button type="button" @click="dialog = null" class="grid h-9 w-9 place-items-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
      </header>
      <form method="POST" action="{{ route('finance.supply.suppliers.store') }}" class="space-y-4 px-5 py-4">
        @csrf
        <label class="block text-sm font-medium text-gray-700">Supplier name
          <input name="name" required x-ref="first_supplier" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
        </label>
        <div class="grid grid-cols-2 gap-3">
          <label class="block text-sm font-medium text-gray-700">Contact
            <input name="contact" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
          </label>
          <label class="block text-sm font-medium text-gray-700">Terms
            <input name="terms" placeholder="e.g. 7 days" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
          </label>
        </div>
        @if ($can['full'])
          <div class="grid grid-cols-2 gap-3">
            <label class="block text-sm font-medium text-gray-700">Opening balance (₱)
              <input name="opening_balance" type="number" step="0.01" value="0" class="no-spin mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
              <span class="mt-1 block text-xs font-normal text-gray-500">What was already owed before this page.</span>
            </label>
            <label class="block text-sm font-medium text-gray-700">Opening balance note
              <input name="opening_balance_note" placeholder="e.g. as of Jun 1, 2026" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
            </label>
          </div>
        @endif
        <label class="block text-sm font-medium text-gray-700">Notes <span class="font-normal text-gray-400">(optional)</span>
          <input name="notes" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
        </label>
        <div class="flex justify-end gap-2 border-t border-gray-100 pt-4">
          <button type="button" @click="dialog = null" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Cancel</button>
          <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">Save supplier</button>
        </div>
      </form>
    </section>
  </div>
</div>
@endif

<style>
  .no-spin::-webkit-outer-spin-button, .no-spin::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
  .no-spin { -moz-appearance: textfield; appearance: textfield; }
</style>
<script>
  function supplyPeso(n) {
    return '₱' + Number(n || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  // Free-input file picker: click, drag and drop, or Ctrl+V paste; several files. Backed by a DataTransfer so pasted
  // images go with the normal form submit.
  function fileDrop() {
    return {
      dt: new DataTransfer(),
      files: [],
      removed: [],   // ids of existing receipts to unlink (payment edit form)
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
        if (this.$el.offsetParent === null) return;   // a hidden form takes no paste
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
