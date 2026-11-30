{{-- Isang page ng "Chatblast problems" ($p mula sa ChatblastNeedsSetup::screen()): status na salita, ang dalawang bilang, ang error at gagawin, at ang mga oras. --}}
@php($badge = ['Fix now' => 'border-red-700 bg-red-700 text-white', 'Watch' => 'border-amber-400 bg-amber-100 text-amber-900', 'Recovered' => 'border-green-400 bg-green-100 text-green-900'][$p['status']] ?? 'border-slate-400 bg-slate-100 text-slate-800')
<li class="space-y-1 py-2">
    <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
        <span class="font-medium [overflow-wrap:anywhere]">{{ $p['page'] }}</span>
        <span data-status="{{ $p['status'] }}" class="rounded-full border px-2 text-xs font-semibold {{ $badge }}">{{ $p['status'] }}</span>
    </div>
    @foreach($p['lines'] as $line)
        <p>{{ $line }}</p>
    @endforeach
    @if($p['error'] !== null)
        <p><span class="font-medium">{{ $p['error'] }}.</span> {{ $p['status'] === 'Recovered' ? 'The page is sending again.' : $p['action'] }}</p>
    @endif
    <p class="text-xs text-slate-600">Last failed: {{ $p['last_failed'] }} · Last sent: {{ $p['last_sent'] }}</p>
    <a href="{{ route('page-settings.index', ['q' => $p['page']]) }}" class="inline-block rounded text-xs font-medium text-blue-700 underline hover:text-blue-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-500">Open settings</a>
</li>
