<x-layout>
  <x-slot name="title">Default flow history</x-slot>
  <x-slot name="heading">Default flow</x-slot>

  {{-- Spec 441: every change of one business type's default flow, newest first. --}}
  <style>
    .h-card { background:#fff; border:1px solid #e5e7eb; border-radius:12px; box-shadow:0 1px 2px rgba(0,0,0,0.04); }
    .h-head { padding:12px 16px; border-bottom:1px solid #f1f5f9; }
    .h-title { font-size:14px; font-weight:700; color:#0f172a; } .h-sub { font-size:12px; color:#64748b; margin-top:2px; }
    .h-row { padding:12px 16px; border-bottom:1px solid #f1f5f9; font-size:12.5px; }
    .h-meta { display:flex; flex-wrap:wrap; gap:8px; align-items:center; color:#475569; }
    .h-pill { display:inline-block; padding:1px 8px; border-radius:999px; font-size:10.5px; font-weight:600; background:#f1f5f9; color:#475569; }
    .h-in_use { background:#dcfce7; color:#166534; } .h-scheduled { background:#e0e7ff; color:#3730a3; } .h-removed { background:#fee2e2; color:#991b1b; }
  </style>
  @php $states = ['in_use' => 'In use', 'scheduled' => 'Scheduled', 'earlier' => 'Replaced by a later date', 'replaced' => 'Saved again', 'removed' => 'Removed']; @endphp

  <div style="display:flex;flex-direction:column;gap:16px">
    @include('platform._menu', ['current' => 'page-defaults'])
    <section class="h-card">
      <div class="h-head">
        <a href="{{ url('/platform/page-defaults#t-' . $type) }}" style="font-size:12px;color:#1d4ed8">Back to Default flow</a>
        <div class="h-title" style="margin-top:4px">History: default flow of {{ $types[$type] }} pages</div>
        <div class="h-sub">Every change, newest first.</div>
      </div>
      @forelse ($versions as $v)
        <div class="h-row" data-version="{{ $v['id'] }}">
          <div class="h-meta"><span class="h-pill h-{{ $v['state'] }}">{{ $states[$v['state']] ?? $v['state'] }}</span>
            <b style="color:#0f172a">{{ $v['flow'] }}</b>
            <span>From <b>{{ $v['from'] }}</b></span><span>Saved {{ $v['saved_at'] }}{{ $v['saved_by'] ? ' by ' . $v['saved_by'] : '' }}</span>
            @if ($v['ended_at'])<span>Ended {{ $v['ended_at'] }}{{ $v['ended_by'] ? ' by ' . $v['ended_by'] : '' }}</span>@endif</div>
        </div>
      @empty
        <div class="h-row" style="color:#64748b">No default flow saved yet.</div>
      @endforelse
    </section>
  </div>
</x-layout>
