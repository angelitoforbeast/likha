{{-- resources/views/ads_manager/daily_output.blade.php (spec 266, 268): ano ang ginawa sa ads sa isang araw, may item, promo at larawan --}}
@php
  use App\Http\Controllers\AdsDailyOutputController as Output;
  $peso = fn ($v) => '₱' . number_format((float) $v, 2);
  // Spec 351: a ratio without a divisor (null) or an unread count is a dash, never 0.
  $ratio = fn ($v) => $v === null ? '—' : $peso($v);
  $count = fn ($v) => $v === null ? '—' : number_format((int) $v);
  $resultCols = [
    'spend' => ['Spend', null], 'messages' => ['Messages', null], 'orders' => ['Orders', null], 'purchases' => ['Purchases (Meta)', null],
    'cpp-orders' => ['CPP (Orders)', 'Spend ÷ orders (macro_output, by the ad id on the order)'],
    'cpp-meta' => ['CPP (Meta)', 'Spend ÷ purchases (Meta)'],
    'cpm' => ['CPM', 'Cost per message = spend ÷ messaging conversations started'],
  ];
  $budget = fn ($v) => $v === null ? '—' : '₱' . number_format((float) $v, 0);
  $dayLabel = \Carbon\Carbon::parse($day)->format('D, M j, Y');
  $tileDefs = [
    'new' => ['New', 'bagong ads', 'text-green-700'],
    'off' => ['Turned off', 'ads', 'text-red-700'],
    'on' => ['Back on', 'ads', 'text-blue-700'],
    'budget_up' => ['Budget up', 'ad sets', 'text-emerald-700'],
    'budget_down' => ['Budget down', 'ad sets', 'text-amber-700'],
  ];
@endphp
<x-layout>
  <x-slot name="title">Ads Daily Output</x-slot>
  <x-slot name="heading">
    <div class="text-xl font-bold">📣 Ads Daily Output</div>
  </x-slot>

  <form method="GET" action="{{ route('ads_manager.daily_output') }}" class="mt-4 mb-4 px-4 flex gap-3 flex-wrap items-end">
    <a href="{{ route('ads_manager.daily_output', ['day' => $prevDay]) }}" class="border rounded px-3 py-2 bg-white hover:bg-gray-100" data-test="prev-day">‹ {{ \Carbon\Carbon::parse($prevDay)->format('M j') }}</a>
    <div>
      <label class="text-sm font-medium" for="day">Araw</label>
      <input id="day" type="date" name="day" value="{{ $day }}" class="border rounded px-2 py-1" />
    </div>
    <button type="submit" class="bg-gray-700 text-white px-4 py-2 rounded hover:bg-gray-800">Tingnan</button>
    @if ($nextDay)
      <a href="{{ route('ads_manager.daily_output', ['day' => $nextDay]) }}" class="border rounded px-3 py-2 bg-white hover:bg-gray-100" data-test="next-day">{{ \Carbon\Carbon::parse($nextDay)->format('M j') }} ›</a>
    @endif
    <div class="text-sm">
      <div class="font-semibold">{{ $dayLabel }}@if ($isToday) <span class="text-xs text-gray-500">(ngayon)</span>@endif</div>
      <div class="text-xs text-gray-600" data-test="last-sync">Huling sync: <span class="font-mono">{{ $syncedAt ? \Carbon\Carbon::parse($syncedAt)->format('M j H:i') : '—' }}</span>
        @if ($isToday) · hindi pa buo ang araw @endif</div>
    </div>
  </form>

  {{-- Summary tiles --}}
  <div class="mx-4 mb-4 flex flex-wrap gap-3 text-sm" data-test="tiles">
    @foreach ($tileDefs as $key => [$label, $unit, $color])
      <div class="rounded border bg-white px-4 py-2 min-w-[8rem]" data-tile="{{ $key }}">
        <div class="text-xs uppercase tracking-wide text-gray-500">{{ $label }}</div>
        <div class="text-2xl font-bold {{ $color }}" data-test="count">{{ $tiles[$key] }}</div>
        <div class="text-xs text-gray-500">{{ $unit }}@if ($key === 'off' && $tiles['off']) sa {{ $tiles['off_campaigns'] }} campaigns @endif</div>
      </div>
    @endforeach
    <div class="rounded border bg-white px-4 py-2 min-w-[8rem]" data-tile="running">
      <div class="text-xs uppercase tracking-wide text-gray-500">Running</div>
      <div class="text-2xl font-bold" data-test="count">{{ $tiles['running_ads'] }}</div>
      <div class="text-xs text-gray-500">ads sa <span data-test="pages">{{ $tiles['running_pages'] }}</span> pages</div>
    </div>
  </div>
  <p class="mx-4 mb-3 text-xs text-gray-500">Mula sa gastos (spend) ng bawat ad: <b>Turned off</b> = may gastos kahapon, wala ngayon; <b>Back on</b> = walang gastos kahapon, may gastos ngayon (lumang ad); <b>New</b> = ginawa sa Ads Manager ngayon, gumastos man o hindi (kung hindi pa alam ang araw ng pagkagawa: unang nakita ngayon); <b>Budget</b> = iba ang ad set budget kaysa kahapon. Hindi naka-tala kung sino ang gumawa.</p>

  {{-- 14 araw --}}
  <div class="mx-4 mb-6 overflow-x-auto">
    <table class="text-sm border" data-test="mini">
      <thead class="bg-gray-200">
        <tr>
          <th class="border px-3 py-1 text-left">Araw</th>
          <th class="border px-3 py-1 text-right">New</th>
          <th class="border px-3 py-1 text-right">Off</th>
          <th class="border px-3 py-1 text-right">Back on</th>
          <th class="border px-3 py-1 text-right">Budget changes</th>
        </tr>
      </thead>
      <tbody>
        @foreach ($mini as $m)
          <tr data-mini="{{ $m['day'] }}" class="{{ $m['day'] === $day ? 'bg-yellow-50 font-semibold' : '' }}">
            <td class="border px-3 py-1 whitespace-nowrap"><a class="text-blue-700 hover:underline" href="{{ route('ads_manager.daily_output', ['day' => $m['day']]) }}">{{ \Carbon\Carbon::parse($m['day'])->format('D, M j') }}</a></td>
            <td class="border px-3 py-1 text-right" data-col="new">{{ $m['new'] }}</td>
            <td class="border px-3 py-1 text-right" data-col="off">{{ $m['off'] }}</td>
            <td class="border px-3 py-1 text-right" data-col="on">{{ $m['on'] }}</td>
            <td class="border px-3 py-1 text-right" data-col="budget">{{ $m['budget_up'] + $m['budget_down'] }}
              @if ($m['budget_up'] + $m['budget_down'])<span class="text-xs text-gray-500">(▲{{ $m['budget_up'] }} ▼{{ $m['budget_down'] }})</span>@endif
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>

  {{-- Spec 351: the creative preview modal's styles, the same rules as /owner/private's (which keeps its own). --}}
  <style>
    .spin{display:inline-block;width:15px;height:15px;border:2px solid #475569;border-top-color:#60a5fa;border-radius:50%;animation:rot .7s linear infinite;vertical-align:middle;}
    @keyframes rot{to{transform:rotate(360deg);}}
    .ow-modal-backdrop{position:fixed;inset:0;background:rgba(15,23,42,0.5);z-index:80;display:flex;align-items:center;justify-content:center;padding:1rem;}
    .ow-modal-card{background:#fff;border-radius:8px;box-shadow:0 10px 25px rgba(0,0,0,0.2);max-width:480px;width:100%;max-height:90vh;overflow:auto;font-size:13px;}
    .ow-modal-card .ow-modal-section{padding:14px 18px;border-bottom:1px solid #f1f5f9;}
    .ow-modal-card .ow-modal-section:last-of-type{border-bottom:0;}
    .creative-modal-grid{display:grid;grid-template-columns:1fr 1fr 1fr;align-items:stretch;}
    .creative-modal-grid > .ow-modal-section{border-top:1px solid #e2e8f0;border-right:1px solid #e2e8f0;border-bottom:0;min-width:0;}
    .creative-modal-grid > .ow-modal-section:last-child{border-right:0;}
    @media (max-width: 900px){
      .creative-modal-grid{grid-template-columns:1fr;}
      .creative-modal-grid > .ow-modal-section{border-right:0;border-bottom:1px solid #e2e8f0;}
    }
  </style>

  {{-- Spec 352: the lists fit the content area. This page alone drops the layout's max-w-7xl; long text wraps within a
       set width, headers may take two lines, cells are tighter and the picture smaller. No column, number or format
       changes; text stays at 12 px or more. Below 1024 px a table may still scroll inside its own box. --}}
  <style data-352>
    main > div:has([data-page-352]) { max-width: none; }
    .do-table { font-size: 12px; line-height: 1.25; }
    .do-table th, .do-table td { padding: 2px 3px; }
    .do-table th { font-weight: 600; white-space: normal; }
    .do-table .do-num { white-space: nowrap; font-variant-numeric: tabular-nums; }
    /* Amendment 352-1: the Araw value (13 px) over the Lifetime value (12 px, gray). */
    .do-table .do-day { font-size: 13px; }
    .do-table .do-life { font-size: 12px; color: #6b7280; }
    .do-table .do-life-label { color: #6b7280; font-weight: 500; }
    .do-wrap { white-space: normal; overflow-wrap: anywhere; }
    .do-table [data-col="page"] { width: 5.5rem; min-width: 4rem; }
    .do-table [data-col="campaign"] { width: 9rem; min-width: 5rem; }
    .do-table [data-col="item"] { width: 6.5rem; min-width: 4.5rem; }
    .do-table [data-col="promo"] { width: 6.5rem; min-width: 4.5rem; }
    .do-table [data-col="ad-set"] { width: 8rem; min-width: 5.5rem; }
  </style>

  {{-- Isang listahan bawat uri: page → campaign → ad set --}}
  <div class="px-4 pb-8 space-y-6" x-data="adsDailyOutputVideo()" data-page-352>
    @foreach (Output::KINDS as $kind => $label)
      @php
        $isBudget = str_starts_with($kind, 'budget');
        // Spec 351: the list's own day (Turned off = D-1, the ads' last spending day). Spec 356: lifetime ends at the
        // latest day with data ($lifeEnd), whatever D is.
        $listDay = \Carbon\Carbon::parse($kind === 'off' ? $prevDay : $day)->format('M j');
      @endphp
      <section data-list="{{ $kind }}">
        <h2 class="text-lg font-semibold mb-2">{{ $label }} <span class="text-sm font-normal text-gray-500">({{ $tiles[$kind] }})</span></h2>
        @if (!$lists[$kind])
          <div class="text-sm text-gray-500 italic" data-test="empty">Walang galaw</div>
        @else
          <div class="do-scroll overflow-x-auto">
            <table class="do-table min-w-full border">
              <thead class="bg-gray-100">
                <tr>
                  <th rowspan="2" class="border text-left" data-col="page">Page</th>
                  <th rowspan="2" class="border text-left">Picture</th>
                  <th rowspan="2" class="border text-left" data-col="campaign">Campaign</th>
                  <th rowspan="2" class="border text-left" data-col="item">Item</th>
                  <th rowspan="2" class="border text-left" data-col="promo">Promo</th>
                  <th rowspan="2" class="border text-left" data-col="ad-set">Ad set</th>
                  <th rowspan="2" class="border text-right">Ads</th>
                  @if ($isBudget)<th rowspan="2" class="border text-right">Budget</th>@endif
                  <th rowspan="2" class="border text-right">Spend kahapon</th>
                  <th rowspan="2" class="border text-right">Spend ngayon</th>
                  {{-- Amendment 352-1: one group; each cell has the Araw value, and the Lifetime value under it (gray). --}}
                  <th colspan="7" class="border text-center bg-sky-100" data-group="day-life">Araw <span class="text-xs font-normal text-gray-600">({{ $listDay }})</span> / <span class="do-life-label">Lifetime <span class="text-xs font-normal">(hanggang {{ \Carbon\Carbon::parse($lifeEnd)->format('M j') }})</span></span></th>
                </tr>
                <tr>
                  @foreach ($resultCols as $col => [$colLabel, $tip])
                    <th class="border text-right bg-sky-50" data-sub="day-life"@if ($tip) title="{{ $tip }}"@endif>{{ $colLabel }}</th>
                  @endforeach
                </tr>
              </thead>
              <tbody>
                @foreach ($lists[$kind] as $page => $campaigns)
                  @foreach ($campaigns as $campaign => $c)
                    @php
                      // Ang main item ng page ay mula sa benta; kung wala pang row ang araw, ang naunang araw (may tanda).
                      $itemNote = null;
                      if ($c['item'] !== null && $c['item_from'] === 'main') {
                        $itemNote = 'main item';
                        if ($c['item_day'] !== $c['item_target']) {
                          $itemNote .= $c['item_day'] === \Carbon\Carbon::parse($c['item_target'])->subDay()->toDateString()
                            ? ', kahapon' : ', ' . \Carbon\Carbon::parse($c['item_day'])->format('M j');
                        }
                      }
                    @endphp
                    @foreach ($c['rows'] as $i => $r)
                      <tr data-page="{{ $page }}" data-campaign="{{ $campaign }}" data-ad-set-row="{{ $r['ad_set_id'] }}" class="align-top">
                        <td class="border do-wrap" data-col="page">{{ $page }}</td>
                        <td class="border" data-col="picture">
                          @if ($c['picture'] !== null)
                            <a href="{{ $c['picture'] }}" target="_blank" rel="noopener noreferrer" title="Buksan ang buong larawan">
                              <img src="{{ $c['picture'] }}" alt="Main flow picture ng {{ $page }}" width="40" height="40" loading="lazy" referrerpolicy="no-referrer" style="width:40px;height:40px;object-fit:cover;border-radius:6px" class="border" data-test="picture" />
                            </a>
                          @else
                            <div style="width:40px;height:40px;border-radius:6px" class="bg-gray-200" title="Walang main flow picture" data-test="no-picture"></div>
                          @endif
                        </td>
                        <td class="border do-wrap" data-col="campaign">{{ $campaign }}</td>
                        <td class="border do-wrap" data-col="item">
                          @if ($c['item'] !== null)
                            {{ $c['item'] }}@if ($itemNote)<div class="text-xs text-gray-500" data-test="item-note">({{ $itemNote }})</div>@endif
                          @else
                            —
                          @endif
                        </td>
                        <td class="border do-wrap" data-col="promo">
                          @if ($c['promo'] !== null)
                            {{ $c['promo'] }}
                          @elseif ($c['item'] !== null)
                            <span class="text-xs text-gray-500 italic">walang promo na naka-set</span>
                          @else
                            —
                          @endif
                        </td>
                        <td class="border do-wrap" data-col="ad-set">
                          {{ $r['ad_set'] }}
                          @if ($r['ad_set_id'] !== '')
                            {{-- Spec 351: the ad set's creatives, as on /owner/private (level=adset). Values go through data-*, never into the script. --}}
                            <button type="button" class="ml-1 inline-flex items-center gap-1 rounded border border-blue-300 bg-white px-1.5 py-0.5 text-xs text-blue-700 hover:bg-blue-50 whitespace-nowrap"
                                    data-test="video" data-ad-set-id="{{ $r['ad_set_id'] }}" data-ad-set-name="{{ $r['ad_set'] }}" data-page="{{ $page }}"
                                    @click="openCreativePreview('adset', $el.dataset.adSetId, $el.dataset.adSetName, $el.dataset.page)"
                                    title="Buksan ang video at creative ng ad set">▶ Video</button>
                          @endif
                        </td>
                        <td class="border text-right do-num" data-col="ads">{{ $r['ads'] }}</td>
                        @if ($isBudget)
                          {{-- Spec 352: may wrap at the spaces around the arrow only; an amount has no space, so it stays whole. --}}
                          <td class="border text-right" style="font-variant-numeric:tabular-nums" data-col="budget">{{ $budget($r['prev_budget']) }} → {{ $budget($r['budget']) }}</td>
                        @endif
                        <td class="border text-right do-num" data-col="prev-spend">{{ $peso($r['prev_spend']) }}</td>
                        <td class="border text-right do-num" data-col="spend">{{ $peso($r['spend']) }}</td>
                        {{-- Amendment 352-1: Araw on the first line, Lifetime under it (smaller, gray); same values and formats as 351. --}}
                        @foreach (['spend' => $peso, 'messages' => $count, 'orders' => $count, 'purchases' => $count, 'cpp-orders' => $ratio, 'cpp-meta' => $ratio, 'cpm' => $ratio] as $col => $fmt)
                          @php $key = str_replace('-', '_', $col); @endphp
                          <td class="border text-right" data-res="{{ $col }}">
                            <div class="do-num do-day" data-col="day-{{ $col }}">{{ $fmt($r['day'][$key]) }}</div>
                            <div class="do-num do-life" data-col="life-{{ $col }}">{{ $fmt($r['life'][$key]) }}@if ($col === 'orders' && $r['life']['since_mark'])
                              <span class="mt-0.5 block whitespace-normal rounded bg-amber-100 px-1 text-xs font-sans text-amber-800" data-test="since-oct17" title="Ang ad id sa order ay naitatala mula 2026-10-17 lang: kulang ang orders bago noon">since Oct 17</span>@endif</div>
                          </td>
                        @endforeach
                      </tr>
                    @endforeach
                  @endforeach
                @endforeach
              </tbody>
            </table>
          </div>
        @endif
      </section>
    @endforeach

    {{-- Spec 351 S-351.5 --}}
    <p class="text-xs text-gray-600" data-test="orders-note"><b>Orders</b>: Orders are counted by the ad id on the order, which has been recorded since 2026-10-17. For ads that ran before that, lifetime orders are low and lifetime CPP (Orders) is high. Orders without an ad id are not in any row. <b>CPP (Orders)</b> = spend ÷ orders (all statuses); <b>CPP (Meta)</b> = spend ÷ purchases (Meta); <b>CPM</b> = spend ÷ messages. <b>Araw</b> = the list's own day (Turned off: the day before); <b>Lifetime</b> = every day of the ad set up to {{ \Carbon\Carbon::parse($lifeEnd)->format('M j') }} (the latest day with data), for all its ads.</p>

    @include('ads_manager._creative_preview_modal')
  </div>

  <script>
    // Spec 351: the Video button's Alpine scope: the creative preview state and helpers shared with /owner/private.
    function adsDailyOutputVideo() {
      return {
      @include('ads_manager._creative_preview_alpine')
      };
    }
  </script>
</x-layout>
