{{-- Spec 368c amendment 2: the rows of an upload that were not saved because they have no page id of the company's page list. --}}
<details class="cursor-pointer mt-1" data-unresolved="{{ $un['count'] }}">
  <summary class="text-red-700 font-medium">{{ $un['count'] }} {{ $un['count'] === 1 ? 'row' : 'rows' }} not saved: no page from your page list</summary>
  <div class="mt-1 space-y-0.5 text-[10px] text-gray-700">
    <div class="text-gray-500">Add the page (its Facebook page ID) in Page Settings, then upload the file again.</div>
    @foreach ($un['rows'] as $x)
      <div class="font-mono break-words">{{ $x['day'] ?? '' }} {{ ($x['page_name'] ?? '') !== '' ? $x['page_name'] : 'ad ' . $x['ad_id'] }}@if (($x['page_name'] ?? '') !== '') · ad {{ $x['ad_id'] }}@endif @if (!empty($x['page_id'])) · page {{ $x['page_id'] }}@endif: {{ $x['reason'] }}</div>
    @endforeach
    @if ($un['count'] > count($un['rows']))
      <div class="text-gray-500">… and {{ $un['count'] - count($un['rows']) }} more</div>
    @endif
  </div>
</details>
