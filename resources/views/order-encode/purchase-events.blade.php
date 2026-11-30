<x-layout>
  <x-slot name="heading">Order encode: Purchase events</x-slot>

  @php
    $labels = ['sent' => 'Sent', 'queued' => 'Queued', 'waiting' => 'Waiting to try', 'paused' => 'Waiting (page paused)', 'sending' => 'Sending now',
      'failed:unconfirmed' => 'Not confirmed', 'failed:setup' => 'Failed: page setup', 'failed' => 'Failed', 'skipped:no_value' => 'Skipped: no clear COD',
      'skipped:no_gateway' => 'Skipped: no gateway', 'skipped:off' => 'Skipped: turned off'];
    $wait = $panel['oldest_wait'];
  @endphp

  {{-- Ang top bar at header ng table ay hindi gumagalaw; ang mga row lang ang nag-i-scroll (walang horizontal scroll). --}}
  <div class="flex flex-col" style="height: calc(100vh - 10rem)">
    <div class="sticky top-0 z-20 border-b border-gray-200 bg-white pb-2">
      <div class="mb-2 flex flex-wrap gap-2 text-sm">
        <a href="{{ route('order-encode.index') }}" class="rounded border px-3 py-1 text-gray-700">Sheet compare</a>
        <a href="{{ route('order-encode.final') }}" class="rounded border px-3 py-1 text-gray-700">All pages (vs final order)</a>
        <a href="{{ route('order-encode.notes') }}" class="rounded border px-3 py-1 text-gray-700">Address notes</a>
        <a href="{{ route('order-encode.forbeast') }}" class="rounded border px-3 py-1 text-gray-700">Forbeast sends</a>
        <a href="{{ route('order-encode.telesms') }}" class="rounded border px-3 py-1 text-gray-700">TeleSMS calls</a>
        <a href="{{ route('order-encode.purchase-events') }}" class="rounded bg-blue-500 px-3 py-1 text-white">Purchase events</a>
      </div>

      <p class="text-sm text-gray-600">
        Each new chat order on a page with <b>meta.purchase_events = on</b> is sent to the page's gateway, which reports it to
        Meta as a Purchase. If it isn't clear that Meta got it, it is never sent again. Counts are by the time the order was made, and problems by the time they happened (Manila).
        @if ($panel['since']) Sending since {{ $panel['since'] }} (Manila). @else <b>Sending is off</b> (no go-live time, or it is in the future). @endif
      </p>
      <p class="mt-1 text-sm text-gray-600">
        Pages on: <b>{{ $panel['pages_on'] }}</b>.
        Oldest waiting order:
        <b>@if ($wait === null)None waiting @elseif ($wait >= 86400){{ intdiv($wait, 86400) }} d {{ intdiv($wait % 86400, 3600) }} h @elseif ($wait >= 3600){{ intdiv($wait, 3600) }} h {{ intdiv($wait % 3600, 60) }} min @else{{ intdiv($wait, 60) }} min @endif</b>
      </p>
      @if ($panel['holds'])
        <p class="mt-1 text-sm text-gray-600" id="purchase-holds">
          Gateway addresses on hold: <b>{{ $panel['holds']['addresses'] }}</b>. Next try: <b>{{ $panel['holds']['next'] }}</b>.
          After unclear results, one order tries each address first. The other orders for it wait.
        </p>
      @endif
      @if ($panel['unconfirmed'])
        <p class="mt-1 text-sm text-gray-600" id="purchase-unconfirmed">
          Not confirmed: <b>{{ $panel['unconfirmed']['today'] }}</b> today, <b>{{ $panel['unconfirmed']['week'] }}</b> in the last 7 days,
          last at <b>{{ $panel['unconfirmed']['last'] }}</b>. May or may not have been counted. Not sent again.
        </p>
      @endif
    </div>

    <div class="min-h-0 flex-1 overflow-y-auto overflow-x-hidden">
      <table class="w-full table-fixed text-left text-sm" id="purchase-counts">
        <thead class="sticky top-0 z-10 border-b border-gray-200 bg-white text-gray-500">
          <tr><th class="py-1 pr-3">State</th><th class="w-24 py-1 pr-3">Today</th><th class="w-28 py-1 pr-3">Last 7 days</th></tr>
        </thead>
        <tbody>
          @forelse ($panel['counts'] as $state => $n)
            <tr class="border-b">
              <td class="py-1 pr-3">{{ $labels[$state] ?? $state }}</td>
              <td class="py-1 pr-3">{{ $n['today'] }}</td>
              <td class="py-1 pr-3">{{ $n['week'] }}</td>
            </tr>
          @empty
            <tr><td colspan="3" class="py-2 text-gray-500">No orders in these days.</td></tr>
          @endforelse
        </tbody>
      </table>

      <h3 class="mt-4 mb-1 text-sm font-semibold text-gray-700">Pages with problems (last 7 days, newest failure first, up to 50; waiting orders included)</h3>
      <table class="w-full table-fixed text-left text-sm" id="purchase-problems">
        <thead class="sticky top-0 z-10 border-b border-gray-200 bg-white text-gray-500">
          <tr><th class="py-1 pr-3">Page</th><th class="py-1 pr-3">Cause</th><th class="w-20 py-1 pr-3">Orders</th><th class="w-36 py-1">Last failure</th></tr>
        </thead>
        <tbody>
          @forelse ($panel['problems'] as $p)
            <tr class="border-b align-top">
              <td class="py-1 pr-3 break-words">{{ $p['page'] }}</td>
              <td class="py-1 pr-3 break-words">{{ $p['cause'] }}</td>
              <td class="py-1 pr-3">{{ $p['count'] }}</td>
              <td class="py-1 whitespace-nowrap">{{ $p['last'] }}</td>
            </tr>
          @empty
            <tr><td colspan="4" class="py-2 text-gray-500">No problems in the last 7 days.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>
</x-layout>
