<x-layout>
  <x-slot name="heading">Order encode: confirmation calls (TeleSMS)</x-slot>

  {{-- Ang top bar, filter at header ng table ay hindi gumagalaw; ang mga row lang ang nag-i-scroll (walang horizontal scroll). --}}
  <div class="flex flex-col" style="height: calc(100vh - 10rem)">
    <div class="sticky top-0 z-20 border-b border-gray-200 bg-white pb-2">
      <div class="mb-2 flex flex-wrap gap-2 text-sm">
        <a href="{{ route('order-encode.index') }}" class="rounded border px-3 py-1 text-gray-700">Sheet compare</a>
        <a href="{{ route('order-encode.final') }}" class="rounded border px-3 py-1 text-gray-700">All pages (vs final order)</a>
        <a href="{{ route('order-encode.notes') }}" class="rounded border px-3 py-1 text-gray-700">Address notes</a>
        <a href="{{ route('order-encode.forbeast') }}" class="rounded border px-3 py-1 text-gray-700">Forbeast sends</a>
        <a href="{{ route('order-encode.telesms') }}" class="rounded bg-blue-500 px-3 py-1 text-white">TeleSMS calls</a>
      </div>

      @if (session('status'))<div class="mb-2 rounded bg-green-100 px-3 py-2 text-sm text-green-800">{{ session('status') }}</div>@endif
      @if (session('error'))<div class="mb-2 rounded bg-red-100 px-3 py-2 text-sm text-red-800">{{ session('error') }}</div>@endif

      <p class="mb-2 text-sm text-gray-600">
        Each new order (Upload to macro, Encode order, Likha import, Macro import) on a page with <b>telesms.order_calls = on</b>
        is sent to TeleSMS, which calls the customer to confirm. Counts are by order day.
        @unless ($configured) <b>Not set up on this site:</b> TELESMS_URL or TELESMS_ORDER_FEED_KEY is empty. @endunless
        @if ($live) Sending since {{ $since }} (Manila). @else <b>Sending is off</b> (no go-live time is set). @endif
      </p>

      <form method="GET" action="{{ route('order-encode.telesms') }}" class="flex items-center gap-2 text-sm">
        <label for="days" class="text-gray-600">Days</label>
        <select id="days" name="days" class="rounded border px-2 py-1" onchange="this.form.submit()">
          @foreach (\App\Http\Controllers\OrderEncodeTelesmsController::DAYS as $d)
            <option value="{{ $d }}" @selected($d === $days)>Last {{ $d }} days</option>
          @endforeach
        </select>
        <noscript><button type="submit" class="rounded border px-2 py-1">Show</button></noscript>
      </form>
    </div>

    <div class="min-h-0 flex-1 overflow-y-auto overflow-x-hidden">
      {{-- Spec 422: the company's J&T waybills (from_jnts) copied to its TeleSMS every 5 minutes, new and changed rows. --}}
      <section id="telesms-waybills" class="mb-4 mt-2 rounded border border-gray-200 p-3 text-sm">
        <div class="flex flex-wrap items-center gap-3">
          <h3 class="font-semibold text-gray-700">Send J&amp;T waybills to TeleSMS</h3>
          @if ($waybills['enabled'])
            <span class="rounded bg-green-100 px-2 py-0.5 text-green-800">On</span>
          @else
            <span class="rounded bg-gray-100 px-2 py-0.5 text-gray-700">Off</span>
          @endif
          <form method="POST" action="{{ route('order-encode.telesms.waybills') }}">
            @csrf
            <input type="hidden" name="on" value="{{ $waybills['enabled'] ? '0' : '1' }}">
            <button type="submit" class="rounded border px-2 py-0.5 text-blue-700">{{ $waybills['enabled'] ? 'Turn off' : 'Turn on' }}</button>
          </form>
        </div>
        <p class="mt-1 text-gray-600">
          New and changed J&amp;T waybills are sent to this company's TeleSMS every 5 minutes (500 rows a batch), for its telemarketers.
          The first time it is turned on, it starts {{ (int) config('telesms.waybill_feed.start_days', 60) }} days back.
          @unless ($waybills['configured']) <b>Nothing is sent until the TeleSMS URL and key are set.</b> @endunless
        </p>
        <table class="mt-2 text-left text-sm"><tbody>
          <tr><th class="pr-4 font-normal text-gray-500">Last successful send</th><td>{{ $waybills['last_ok_at'] ?? 'never' }}</td></tr>
          <tr><th class="pr-4 font-normal text-gray-500">Rows sent today</th><td>{{ $waybills['sent_today'] }}</td></tr>
          <tr><th class="pr-4 font-normal text-gray-500">Copied up to</th><td>{{ $waybills['cursor_at'] ?? '-' }}</td></tr>
          <tr><th class="pr-4 align-top font-normal text-gray-500">Last error</th>
          <td class="break-words">
            @if ($waybills['last_error'])
              {{ $waybills['last_error']['at'] }}: @if ($waybills['last_error']['status'] !== null)HTTP {{ $waybills['last_error']['status'] }}, @endif{{ $waybills['last_error']['reason'] }}
            @else
              none
            @endif
          </td></tr>
          @if ($waybills['rejected'])
            <tr><th class="pr-4 align-top font-normal text-gray-500">Last rejected rows</th>
            <td class="break-words">
              {{ $waybills['rejected']['at'] }}: {{ $waybills['rejected']['count'] }} row(s)@foreach ($waybills['rejected']['first'] as $r); {{ $r['waybill_number'] }}: {{ $r['reason'] }}@endforeach
            </td></tr>
          @endif
        </tbody></table>
      </section>

      <table class="w-full table-fixed text-left text-sm" id="telesms-days">
        <thead class="sticky top-0 z-10 border-b border-gray-200 bg-white text-gray-500">
          <tr>
            <th class="w-28 py-1 pr-3">Day</th><th class="w-16 py-1 pr-3">Sent</th><th class="py-1 pr-3">Skipped</th>
            <th class="py-1 pr-3">Failed</th><th class="w-20 py-1 pr-3">Gave up</th><th class="w-28 py-1 pr-3">Queued / paused</th>
          </tr>
        </thead>
        <tbody>
          @forelse ($byDay as $d)
            <tr class="border-b align-top">
              <td class="py-1 pr-3 whitespace-nowrap">{{ $d['day'] }}</td>
              <td class="py-1 pr-3">{{ $d['sent'] }}</td>
              <td class="py-1 pr-3 break-words">@foreach ($d['skipped'] as $why => $n){{ $why }}: {{ $n }}@if (!$loop->last), @endif @endforeach</td>
              <td class="py-1 pr-3 break-words">@foreach ($d['failed'] as $code => $n)HTTP {{ $code }}: {{ $n }}@if (!$loop->last), @endif @endforeach</td>
              <td class="py-1 pr-3">{{ $d['gave_up'] }}</td>
              <td class="py-1 pr-3">{{ $d['waiting'] }}</td>
            </tr>
          @empty
            <tr><td colspan="6" class="py-2 text-gray-500">Nothing sent in these days.</td></tr>
          @endforelse
        </tbody>
      </table>

      <h3 class="mt-4 mb-1 text-sm font-semibold text-gray-700">Failed, given up or stuck</h3>
      <table class="w-full table-fixed text-left text-sm" id="telesms-failed">
        <thead class="sticky top-0 z-10 border-b border-gray-200 bg-white text-gray-500">
          <tr><th class="w-40 py-1 pr-3">Order</th><th class="py-1 pr-3">Page</th><th class="py-1 pr-3">Customer</th><th class="w-32 py-1 pr-3">Ordered</th><th class="py-1 pr-3">State</th><th class="w-24 py-1"></th></tr>
        </thead>
        <tbody>
          @forelse ($rows as $r)
            <tr class="border-b align-top">
              <td class="py-1 pr-3 font-mono break-all">{{ $r['ref'] }}</td>
              <td class="py-1 pr-3 break-words">{{ $r['page'] }}</td>
              <td class="py-1 pr-3 break-words">{{ $r['name'] }}</td>
              <td class="py-1 pr-3 whitespace-nowrap">{{ $r['ordered'] }}</td>
              <td class="py-1 pr-3 break-words">{{ $r['state'] }}</td>
              <td class="py-1">
                <form method="POST" action="{{ route('order-encode.telesms.resend', $r['id']) }}">
                  @csrf
                  <button type="submit" class="rounded border px-2 py-0.5 text-blue-700">Resend</button>
                </form>
              </td>
            </tr>
          @empty
            <tr><td colspan="6" class="py-2 text-gray-500">Nothing failed, given up or stuck.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>
</x-layout>
