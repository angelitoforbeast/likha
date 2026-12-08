<x-layout>
  <x-slot name="title">Log — Supply Finance</x-slot>
  <x-slot name="heading">Supply Finance — Log</x-slot>

  <div class="max-w-6xl mx-auto p-4">
    <div class="mb-3 flex items-center justify-between">
      <a href="{{ route('finance.supply.index') }}" class="text-sm text-indigo-600 hover:underline">← Supply Finance</a>
      <span class="text-[11px] text-slate-400">Bawat pagbabago, pinakabago sa taas. Hindi nae-edit o nabubura ang log.</span>
    </div>

    <form method="GET" action="{{ route('finance.supply.log') }}" class="mb-3 flex flex-wrap items-end gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs">
      <label class="flex flex-col gap-0.5 text-slate-500">User
        <select name="user" class="rounded border border-slate-300 px-2 py-1.5 text-sm">
          <option value="">Lahat</option>
          @foreach ($users as $id => $name)
            <option value="{{ $id }}" @selected($filters['user'] === (int) $id)>{{ $name }}</option>
          @endforeach
        </select>
      </label>
      <label class="flex flex-col gap-0.5 text-slate-500">Supplier
        <select name="supplier" class="rounded border border-slate-300 px-2 py-1.5 text-sm">
          <option value="">Lahat</option>
          @foreach ($suppliers as $id => $name)
            <option value="{{ $id }}" @selected($filters['supplier'] === (int) $id)>{{ $name }}</option>
          @endforeach
        </select>
      </label>
      <label class="flex flex-col gap-0.5 text-slate-500">Action
        <select name="action" class="rounded border border-slate-300 px-2 py-1.5 text-sm">
          <option value="">Lahat</option>
          @foreach ($actions as $a)
            <option value="{{ $a }}" @selected($filters['action'] === $a)>{{ $a }}</option>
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
        <a href="{{ route('finance.supply.log') }}" class="px-1 py-1.5 text-indigo-600 hover:underline">clear</a>
      @endif
      <span class="ml-auto self-center text-slate-400">{{ number_format($rows->total()) }} row(s)</span>
    </form>

    @include('finance.supply.partials.log-table', ['logRows' => $rows, 'names' => $names, 'supplierNames' => $suppliers])

    @if ($rows->hasPages())
      <div class="mt-3">{{ $rows->links() }}</div>
    @endif
  </div>
</x-layout>
