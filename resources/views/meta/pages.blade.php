<x-layout>
  <x-slot name="title">Meta pages</x-slot>
  <x-slot name="heading">Meta pages</x-slot>

  {{-- Spec 454: the company's pages on the server's own Meta app (the site answers them straight through Meta). --}}
  <style>
    .m-wrap { display:flex; flex-direction:column; gap:16px; }
    .m-card { background:#fff; border:1px solid #e5e7eb; border-radius:12px; }
    .m-head { padding:12px 16px; border-bottom:1px solid #f1f5f9; display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
    .m-title { font-size:15px; font-weight:700; flex:1; }
    .m-body { padding:12px 16px; font-size:13px; }
    .m-table { width:100%; border-collapse:collapse; } .m-table th, .m-table td { text-align:left; padding:8px; border-bottom:1px solid #f1f5f9; }
    .m-btn { display:inline-flex; border:0; border-radius:6px; padding:6px 12px; font-size:12.5px; font-weight:600; cursor:pointer; text-decoration:none; }
    .m-ok { background:#2563eb; color:#fff; } .m-no { background:#fff; color:#b91c1c; border:1px solid #fecaca; }
    .m-pill { padding:1px 8px; border-radius:999px; font-size:11px; font-weight:600; }
    .m-st-ok { background:#dcfce7; color:#166534; } .m-st-reconnect_needed { background:#fee2e2; color:#991b1b; } .m-st-not_connected { background:#f1f5f9; color:#475569; }
    .m-msg { padding:10px 14px; border-radius:8px; font-size:13px; } .m-msg-ok { background:#dcfce7; color:#166534; } .m-msg-err { background:#fee2e2; color:#991b1b; }
    .m-sub { font-size:12px; color:#64748b; }
  </style>

  <div class="m-wrap">
    @if (session('success'))<div class="m-msg m-msg-ok" role="status">{{ session('success') }}</div>@endif
    @if (session('error'))<div class="m-msg m-msg-err" role="alert">{{ session('error') }}</div>@endif
    @foreach ((array) session('results', []) as $r)
      <div class="m-msg {{ $r['ok'] ? 'm-msg-ok' : 'm-msg-err' }}" data-result>{{ $r['page'] }}: {{ $r['message'] }}</div>
    @endforeach

    @if (!$configured)
      <div class="m-msg m-msg-err">The server's Meta app is not set up yet, so no page can be connected here.</div>
    @endif

    @if ($pick !== null)
      <section class="m-card" data-pick>
        <div class="m-head"><div class="m-title">Pick the pages to connect</div></div>
        <form method="POST" action="{{ url('/meta/pages/connect') }}" class="m-body">
          @csrf
          @foreach ($pick as $p)
            <label style="display:block;padding:4px 0">
              <input type="checkbox" name="pages[]" value="{{ $p['id'] }}" @disabled($p['other'] || !$p['manage']) @checked(!$p['other'] && $p['manage'])>
              {{ $p['name'] }} <span class="m-sub">({{ $p['id'] }})</span>
              @if ($p['other'])<span class="m-sub">· used by another company</span>@elseif (!$p['manage'])<span class="m-sub">· you need full control of this page</span>@endif
            </label>
          @endforeach
          <button class="m-btn m-ok" type="submit" style="margin-top:8px">Connect selected pages</button>
        </form>
      </section>
    @endif

    <section class="m-card">
      <div class="m-head">
        <div class="m-title">Pages on Meta</div>
        @if ($configured)<a class="m-btn m-ok" href="{{ url('/meta/pages/connect') }}">Connect pages</a>@endif
      </div>
      <div class="m-body">
        @if ($rows === [])
          <p class="m-sub">No page is connected yet.</p>
        @else
          <table class="m-table">
            <thead><tr><th>Page</th><th>Facebook page ID</th><th>Status</th><th>Connected by</th><th></th></tr></thead>
            <tbody>
              @foreach ($rows as $r)
                <tr data-page="{{ $r['page'] }}">
                  <td>{{ $r['page'] }}</td><td>{{ $r['page_id'] }}</td>
                  <td><span class="m-pill m-st-{{ $r['status'] }}">{{ $r['label'] }}</span></td>
                  <td>{{ $r['by'] ?? '' }}</td>
                  <td style="display:flex;gap:6px">
                    @if ($configured && $r['status'] !== 'ok')<a class="m-btn m-ok" href="{{ url('/meta/pages/connect') }}">Reconnect page</a>@endif
                    <form method="POST" action="{{ url('/meta/pages/disconnect') }}" onsubmit="return confirm('Disconnect this page from Meta? Replies stop until it is connected again.')">
                      @csrf <input type="hidden" name="page" value="{{ $r['page'] }}">
                      <button class="m-btn m-no" type="submit">Disconnect</button>
                    </form>
                  </td>
                </tr>
              @endforeach
            </tbody>
          </table>
        @endif
      </div>
    </section>
  </div>
</x-layout>
