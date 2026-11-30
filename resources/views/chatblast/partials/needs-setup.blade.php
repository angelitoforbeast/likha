{{-- "Chatblast problems" (spec 330): ang mga page na hindi napapadalhan at alin ang aayusin ngayon ($needsSetup: ang box ng ChatblastNeedsSetup::screen()). Wala kapag walang ipapakita. --}}
@if(!empty($needsSetup))
    {{-- Pula at alert lang kapag may aayusin ngayon. --}}
    @php($fix = $needsSetup['counts']['Fix now'] > 0)
    @php($again = array_filter($needsSetup['pages'], fn ($p) => $p['status'] === 'Recovered'))
    @php($now = array_filter($needsSetup['pages'], fn ($p) => $p['status'] !== 'Recovered'))
    <section id="needs-setup" class="mb-3 rounded-md border px-4 py-3 text-sm {{ $fix ? 'border-red-300 bg-red-50 text-red-900' : 'border-slate-200 bg-white text-slate-700' }}" @if($fix) role="alert" @endif aria-labelledby="needs-setup-title">
        {{-- Spec 271 amendment 1: laging nakatago muna (isang linya na may bilang), sa /chatblast at sa page settings; bumubukas sa click. --}}
        <h2 id="needs-setup-title"><button id="needs-setup-toggle" type="button" aria-expanded="false" aria-controls="needs-setup-body" class="flex w-full flex-wrap items-baseline gap-x-2 rounded text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-500">
            <span class="font-semibold"><span id="needs-setup-chevron" aria-hidden="true" class="inline-block transition-transform">&#9656;</span> {{ $needsSetup['title'] }}</span>
            <span class="text-xs">{{ $needsSetup['others'] }}</span>
        </button></h2>
        <div id="needs-setup-body" hidden class="mt-1 space-y-2">
        <p class="text-xs">Messages created in the last {{ \App\Services\ChatblastNeedsSetup::DAYS }} days. The status uses the last 24 hours. "Open settings" only opens the page's settings; it changes nothing.</p>
        @if($now)
            <ul class="divide-y divide-slate-200 rounded border border-slate-200 bg-white px-3 text-slate-800">
                @foreach($now as $p)
                    @include('chatblast.partials.needs-setup-page', ['p' => $p])
                @endforeach
            </ul>
        @endif
        @if($again)
            <details class="rounded border border-slate-200 bg-white px-3 py-2 text-slate-800">
                <summary class="cursor-pointer rounded font-medium focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-500">Recovered ({{ number_format(count($again)) }})</summary>
                <ul class="divide-y divide-slate-200">
                    @foreach($again as $p)
                        @include('chatblast.partials.needs-setup-page', ['p' => $p])
                    @endforeach
                </ul>
            </details>
        @endif
        @if($needsSetup['setup'])
            <details class="rounded border border-slate-200 bg-white px-3 py-2 text-slate-800">
                <summary class="cursor-pointer rounded font-medium focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-500">Not set up ({{ number_format($needsSetup['setup_pages']) }})</summary>
                <ul class="mt-1 space-y-1">
                    @foreach($needsSetup['setup'] as $row)
                        <li class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
                            <span class="font-medium [overflow-wrap:anywhere]">{{ $row['page'] }}</span>
                            <span class="[overflow-wrap:anywhere]">· {{ $row['group'] }}</span>
                            <span class="text-xs text-slate-600">· {{ number_format($row['count']) }} unsent, latest {{ $row['latest'] }}</span>
                            <a href="{{ route('page-settings.index', ['q' => $row['page']]) }}" class="rounded text-xs font-medium text-blue-700 underline hover:text-blue-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-500">Open settings</a>
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif
        </div>
    </section>
    <script>
        (() => {
            const btn = document.getElementById('needs-setup-toggle'), body = document.getElementById('needs-setup-body'), chev = document.getElementById('needs-setup-chevron');
            btn.addEventListener('click', () => {
                const open = body.hidden;
                body.hidden = !open;
                btn.setAttribute('aria-expanded', open ? 'true' : 'false');
                chev.style.transform = open ? 'rotate(90deg)' : '';
            });
        })();
    </script>
@endif
{{-- Hindi maabot ang customer (Facebook #551/#100: na-block, deactivated): impormasyon lang, hindi setup, kaya walang Fix. --}}
@if(!empty($unreachable))
    @php($unreachTotal = array_sum(array_column($unreachable, 'count')))
    <p id="unreachable-info" class="mb-3 text-xs text-gray-500">
        Hindi na maabot ang customer (na-block / deactivated), {{ number_format($unreachTotal) }} sa huling {{ \App\Services\ChatblastNeedsSetup::DAYS }} araw:
        @foreach(array_slice($unreachable, 0, 5) as $u){{ $u['page'] }} {{ number_format($u['count']) }}{{ !$loop->last ? ',' : '' }} @endforeach
        @if(count($unreachable) > 5)
            <details class="inline"><summary class="inline cursor-pointer underline">+{{ count($unreachable) - 5 }} pa</summary>
                @foreach(array_slice($unreachable, 5) as $u){{ $u['page'] }} {{ number_format($u['count']) }}{{ !$loop->last ? ',' : '' }} @endforeach
            </details>
        @endif
    </p>
@endif
