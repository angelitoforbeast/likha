{{-- Spec 368c amendment 4: the pages of an upload that are not in the company's page list. Their rows are saved, under
     an earlier row's name or "Page <page id>"; adding the page in page settings gives them its name at the next sync.
     Spec 373: "add it in page settings" is said only for a page id; the rows without one get their own line, with the
     names they were saved under, and the ads Meta was not asked about (or whose lookup failed) another. --}}
@php
  use App\Services\MetaAds\AdPages;
  $withId = array_values(array_filter($pages, fn ($m) => ($m['page_id'] ?? null) !== null));
  $none = array_values(array_filter($pages, fn ($m) => ($m['page_id'] ?? null) === null && empty($m['not_asked'])));
  $unknown = array_values(array_filter($pages, fn ($m) => ($m['page_id'] ?? null) === null && !empty($m['not_asked'])));
@endphp
<div data-missing-pages="{{ count($pages) }}">
  @if ($withId)
    <details class="cursor-pointer mt-1">
      <summary class="text-amber-700 font-medium">{{ AdPages::MISSING }} ({{ count($withId) }})</summary>
      <div class="mt-1 space-y-0.5 text-[10px] text-gray-700">
        @foreach ($withId as $m)
          <div class="font-mono break-words">page {{ $m['page_id'] }} · saved as "{{ $m['page_name'] ?? '' }}": {{ (int) ($m['rows'] ?? 0) }} {{ (int) ($m['rows'] ?? 0) === 1 ? 'row' : 'rows' }}</div>
        @endforeach
      </div>
    </details>
  @endif
  @if ($none)
    <div class="mt-1 text-[10px] text-amber-700 font-medium break-words">{{ AdPages::noPageIdLine($none, 'No page id in the file or from Meta') }}</div>
  @endif
  @if ($unknown)
    <div class="mt-1 text-[10px] text-amber-700 font-medium break-words">{{ AdPages::noPageIdLine($unknown, AdPages::NOT_ASKED) }}</div>
  @endif
</div>
