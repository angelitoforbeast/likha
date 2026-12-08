{{-- Detail of one payment in the Transactions list: receipts, edit / delete / restore (Full, CEO) and its history.
     Inside the row's x-data (open, editOpen). --}}
@php
  $fileUrl = fn ($path) => \Illuminate\Support\Facades\Storage::disk('public')->url($path);
  $isPdf = fn ($path) => str_ends_with(strtolower((string) $path), '.pdf');
  // Several receipts per payment; the legacy single receipt_path when there are none.
  $rcpts = $p->receipts->map(fn ($r) => ['id' => $r->id, 'path' => $r->path, 'name' => $fileNames['file:' . $r->id] ?? basename((string) $r->path)])->values()->all();
  if (!$rcpts && $p->receipt_path) $rcpts = [['id' => 0, 'path' => $p->receipt_path, 'name' => basename((string) $p->receipt_path)]];
  $methods = ['cash' => 'Cash', 'gcash' => 'GCash', 'bank' => 'Bank transfer', 'check' => 'Check'];
@endphp

<div class="grid gap-5 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
  <div class="min-w-0 space-y-4">
    <dl class="grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-3">
      <div><dt class="text-gray-400">Amount</dt><dd class="font-semibold text-gray-900">{{ $peso($p->amount) }}</dd></div>
      <div><dt class="text-gray-400">Paid on</dt><dd class="text-gray-800">{{ $fmtDate($p->paid_date) }}</dd></div>
      <div><dt class="text-gray-400">Method</dt><dd class="text-gray-800">{{ $methods[$p->method] ?? ($p->method ?: '—') }}</dd></div>
      <div><dt class="text-gray-400">Reference no.</dt><dd class="text-gray-800">{{ $p->reference_no ?: '—' }}</dd></div>
      <div><dt class="text-gray-400">Recorded by</dt><dd class="text-gray-800">{{ $names[$p->paid_by] ?? '—' }}</dd></div>
      @if ($p->notes)<div class="col-span-2 sm:col-span-3"><dt class="text-gray-400">Note</dt><dd class="text-gray-800">{{ $p->notes }}</dd></div>@endif
      @if ($deleted)<div class="col-span-2 text-red-700 sm:col-span-3">Deleted {{ $p->deleted_at->timezone('Asia/Manila')->format('M j, Y g:i A') }} by {{ $names[$p->deleted_by] ?? ('#' . $p->deleted_by) }}</div>@endif
    </dl>

    @if ($can['full'])
      <div class="flex flex-wrap items-center gap-2">
        @if ($deleted)
          <form method="POST" action="{{ route('finance.supply.payments.restore', $p->id) }}">@csrf
            <button class="h-9 rounded-lg border border-gray-300 bg-white px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50">Restore</button></form>
        @else
          <button type="button" @click="editOpen = !editOpen" class="h-9 rounded-lg border border-gray-300 bg-white px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50">Edit payment</button>
          <form method="POST" action="{{ route('finance.supply.payments.delete', $p->id) }}" onsubmit="return confirm('Delete this payment? You can restore it later.')" class="ml-auto">
            @csrf @method('DELETE')
            <button class="h-9 rounded-lg px-3 text-sm font-semibold text-red-600 hover:bg-red-50">Delete</button>
          </form>
        @endif
      </div>

      @unless ($deleted)
        <div x-show="editOpen" x-cloak class="rounded-lg border border-gray-300 bg-white p-4" x-data="fileDrop()" @paste.window="paste($event)">
          <h3 class="text-sm font-semibold text-gray-900">Edit payment</h3>
          <form method="POST" action="{{ route('finance.supply.payments.update', $p->id) }}" enctype="multipart/form-data" class="mt-3 space-y-3">
            @csrf @method('PUT')
            <div class="grid grid-cols-2 gap-3">
              <label class="block text-sm font-medium text-gray-700">Amount (₱)
                <input name="amount" type="number" step="0.01" min="0.01" required value="{{ $p->amount }}" class="no-spin mt-1 w-full rounded-lg border border-gray-300 px-2 py-2 text-sm"></label>
              <label class="block text-sm font-medium text-gray-700">Paid on
                <input name="paid_date" type="date" required value="{{ \Illuminate\Support\Carbon::parse($p->paid_date)->toDateString() }}" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-2 text-sm"></label>
              <label class="block text-sm font-medium text-gray-700">Method
                <select name="method" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-2 text-sm">
                  <option value="">—</option>
                  @foreach ($methods as $value => $label)<option value="{{ $value }}" @selected($p->method === $value)>{{ $label }}</option>@endforeach
                </select></label>
              <label class="block text-sm font-medium text-gray-700">Reference no.
                <input name="reference_no" value="{{ $p->reference_no }}" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-2 text-sm"></label>
            </div>
            <label class="block text-sm font-medium text-gray-700">Notes
              <input name="notes" value="{{ $p->notes }}" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-2 text-sm"></label>

            @php $existing = array_values(array_filter($rcpts, fn ($r) => $r['id'] > 0)); @endphp
            @if (count($existing))
              <div>
                <div class="text-sm font-medium text-gray-700">Receipts <span class="font-normal text-gray-400">(× removes it from this payment; the file itself is kept)</span></div>
                <div class="mt-2 flex flex-wrap gap-2">
                  @foreach ($existing as $rc)
                    <div class="relative" :class="isRemoved({{ $rc['id'] }}) ? 'opacity-30' : ''">
                      @if ($isPdf($rc['path']))
                        <span class="grid h-14 w-14 place-items-center rounded-lg border border-gray-200 bg-white text-xs text-blue-600">PDF</span>
                      @else
                        <img src="{{ $fileUrl($rc['path']) }}" alt="Receipt {{ $rc['name'] }}" class="h-14 w-14 rounded-lg border border-gray-200 object-cover">
                      @endif
                      <button type="button" @click="toggleRemove({{ $rc['id'] }})" :aria-label="isRemoved({{ $rc['id'] }}) ? 'Keep this receipt' : 'Remove this receipt'"
                              class="absolute -right-2 -top-2 grid h-6 w-6 place-items-center rounded-full bg-red-500 text-xs text-white shadow" x-text="isRemoved({{ $rc['id'] }}) ? '↺' : '×'"></button>
                    </div>
                  @endforeach
                </div>
              </div>
            @endif
            <template x-for="id in removed" :key="id"><input type="hidden" name="remove_receipt_ids[]" :value="id"></template>
            <div>
              <div class="text-sm font-medium text-gray-700">Add receipts</div>
              @include('finance.supply.partials.drop-zone', ['name' => 'receipts[]', 'hint' => 'Paste (Ctrl+V), drop or choose files'])
            </div>
            <div class="flex justify-end gap-2">
              <button type="button" @click="editOpen = false" class="h-9 rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50">Cancel</button>
              <button class="h-9 rounded-lg bg-gray-900 px-4 text-sm font-semibold text-white hover:bg-gray-800">Save changes</button>
            </div>
          </form>
        </div>
      @endunless
    @endif
  </div>

  <div class="min-w-0 space-y-4">
    <section>
      <h3 class="text-sm font-semibold text-gray-900">Receipts</h3>
      <div class="mt-2 flex flex-wrap gap-3">
        @forelse ($rcpts as $rc)
          <figure class="w-24">
            <a href="{{ $fileUrl($rc['path']) }}" target="_blank" rel="noopener" title="Open {{ $rc['name'] }}" class="block">
              @if ($isPdf($rc['path']))
                <span class="grid h-24 w-24 place-items-center rounded-lg border border-gray-200 bg-white text-sm font-semibold text-blue-600"><span><i class="fa-regular fa-file-pdf"></i> PDF</span></span>
              @else
                <img src="{{ $fileUrl($rc['path']) }}" alt="Receipt {{ $rc['name'] }}" class="h-24 w-24 rounded-lg border border-gray-200 object-cover hover:ring-2 hover:ring-blue-300">
              @endif
            </a>
            <figcaption class="mt-1 truncate text-xs text-gray-500" title="{{ $rc['name'] }}">{{ $rc['name'] }}</figcaption>
          </figure>
        @empty
          <p class="text-sm text-gray-500">No receipt attached.</p>
        @endforelse
      </div>
    </section>

    @if ($can['full'])
      @include('finance.supply.partials.record-history', ['logRows' => $logRows])
    @endif
  </div>
</div>
