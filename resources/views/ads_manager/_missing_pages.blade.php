{{-- Spec 368c amendment 4: the pages of an upload that are not in the company's page list. Their rows are saved, under
     an earlier row's name or "Page <page id>"; adding the page in page settings gives them its name at the next sync. --}}
@php use App\Services\MetaAds\AdPages; @endphp
<details class="cursor-pointer mt-1" data-missing-pages="{{ count($pages) }}">
  <summary class="text-amber-700 font-medium">{{ AdPages::MISSING }} ({{ count($pages) }})</summary>
  <div class="mt-1 space-y-0.5 text-[10px] text-gray-700">
    @foreach ($pages as $m)
      <div class="font-mono break-words">{{ ($m['page_id'] ?? null) === null ? 'no page id' : 'page ' . $m['page_id'] }} · saved as "{{ $m['page_name'] ?? '' }}": {{ (int) ($m['rows'] ?? 0) }} {{ (int) ($m['rows'] ?? 0) === 1 ? 'row' : 'rows' }}</div>
    @endforeach
  </div>
</details>
