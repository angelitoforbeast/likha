<x-layout>
  <x-slot name="title">No company</x-slot>
  <x-slot name="heading">No company</x-slot>

  <div class="max-w-6xl mx-auto mt-6 space-y-6">
    <div class="bg-white shadow rounded p-4 text-sm text-gray-700 space-y-1">
      @if ($hides)
        <p>Two or more companies are active on this server ({{ implode(', ', $active) }}). The Pancake rows below belong to no company: no company's staff sees them. Link each page id to a page with a company to give them back. The J&amp;T list is a mapping check only: those rows belong to the company that uploaded them.</p>
      @else
        <p>One company is active on this server ({{ $server }}). The Pancake rows below are counted as {{ $server }}'s for now; they will belong to no company once a second company is active. The J&amp;T list is a mapping check only: those rows belong to the company that uploaded them.</p>
      @endif
      <p class="text-gray-500">Counted over the newest {{ number_format($rowsRead) }} rows of each table; at most {{ $limit }} entries per list.</p>
    </div>

    <div class="bg-white shadow rounded p-4">
      <h2 class="font-semibold mb-2">Pancake page ids</h2>
      @if (count($pancake) === 0)
        <p class="text-sm text-gray-500">None.</p>
      @else
        <table class="min-w-full text-sm">
          <thead><tr class="text-left border-b"><th class="py-1 pr-4">Page id</th><th class="py-1 pr-4">Page</th><th class="py-1 pr-4">Why</th><th class="py-1 pr-4 text-right">Conversations</th><th class="py-1">Last seen</th></tr></thead>
          <tbody>
            @foreach ($pancake as $r)
              <tr class="border-b"><td class="py-1 pr-4 font-mono">{{ $r['page_id'] }}</td><td class="py-1 pr-4">{{ $r['page'] ?? '' }}</td><td class="py-1 pr-4">{{ $r['why'] }}</td><td class="py-1 pr-4 text-right">{{ number_format($r['rows']) }}</td><td class="py-1">{{ $r['last_seen'] ?? '' }}</td></tr>
            @endforeach
          </tbody>
        </table>
        <p class="text-xs text-gray-500 mt-2">Link a page id on <a class="underline" href="/pancake/page-id-mapping">Pancake Page ID Mapping</a>.</p>
      @endif
    </div>

    <div class="bg-white shadow rounded p-4">
      <h2 class="font-semibold mb-2">J&amp;T senders with no page mapping (rows still belong to the uploading company)</h2>
      @if (count($senders) === 0)
        <p class="text-sm text-gray-500">None.</p>
      @else
        <table class="min-w-full text-sm">
          <thead><tr class="text-left border-b"><th class="py-1 pr-4">Sender</th><th class="py-1 pr-4">Page</th><th class="py-1 pr-4">Why</th><th class="py-1 pr-4 text-right">J&amp;T rows</th><th class="py-1">Last seen</th></tr></thead>
          <tbody>
            @foreach ($senders as $r)
              <tr class="border-b"><td class="py-1 pr-4">{{ $r['sender'] }}</td><td class="py-1 pr-4">{{ $r['page'] ?? '' }}</td><td class="py-1 pr-4">{{ $r['why'] }}</td><td class="py-1 pr-4 text-right">{{ number_format($r['rows']) }}</td><td class="py-1">{{ $r['last_seen'] ?? '' }}</td></tr>
            @endforeach
          </tbody>
        </table>
        <p class="text-xs text-gray-500 mt-2">Link a sender to a page on the sender mapping screen.</p>
      @endif
    </div>
  </div>
</x-layout>
