@extends('layouts.chatblast')

@section('title', 'Chatbot · Failover')
@section('heading', 'Gateway failover')

@section('description')
    A gateway send that finally fails is sent once on Botcake at once (per class below). The page moves to Botcake after N failures of the same error in a row spanning M minutes; one reply every probe interval goes through the gateway, and the return count of probes sent in a row brings it back. The next send follows any change here.
@endsection

@section('actions')
    <a href="{{ route('chatbot.health') }}" class="text-blue-700 hover:underline">Health</a>
@endsection

@section('content')
<div class="space-y-6">
    @if(session('status'))<p class="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800" role="status">{{ session('status') }}</p>@endif
    @if($errors->any())
        <div class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">
            @foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach
            <p>Nothing was saved.</p>
        </div>
    @endif

    <form method="POST" action="{{ route('chatbot.failover.save') }}" class="space-y-6">
        @csrf
        <section aria-labelledby="h-numbers" class="space-y-2">
            <h2 id="h-numbers" class="text-lg font-semibold">Numbers</h2>
            <table class="cb-table cb-card">
                <thead><tr><th>Setting</th><th>Value</th></tr></thead>
                <tbody>
                <tr>
                    <td>Failover</td>
                    <td>
                        @if($isCeo)
                            <select name="enabled" class="border px-2 py-1 text-sm" aria-label="Failover on or off">
                                <option value="1" @selected($on)>On</option>
                                <option value="0" @selected(!$on)>Off (the watcher as before spec 324)</option>
                            </select>
                        @else{{ $on ? 'On' : 'Off' }}@endif
                    </td>
                </tr>
                @foreach($labels as $key => $label)
                    <tr data-number="{{ $key }}">
                        <td>{{ $label }}</td>
                        <td>
                            @if($isCeo)<input type="number" min="1" step="1" name="numbers[{{ $key }}]" value="{{ old('numbers.' . $key, $numbers[$key]) }}" class="w-24 border px-2 py-1 text-sm" aria-label="{{ $label }}">
                            @else{{ $numbers[$key] }}@endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </section>

        <section aria-labelledby="h-classes" class="space-y-2">
            <h2 id="h-classes" class="text-lg font-semibold">Error classes</h2>
            <p class="text-xs text-slate-500">The most exact match wins: code and subcode, then any code with the subcode, then the code with any subcode, else "unknown". #2022-type classes are tried on Botcake once: Botcake sends = only the gateway is blocked (counted); Botcake refuses with #2022 or "restricted" = a known page block (follow-ups held, no Botcake try until the date, the owner is alerted).</p>
            <table class="cb-table cb-card">
                <thead><tr><th>Code</th><th>Subcode</th><th>Meaning</th><th>Class</th><th>Try on Botcake</th><th>Counts toward switch</th></tr></thead>
                <tbody>
                @foreach($rules as $id => $r)
                    @php([$code, $sub] = \App\Services\Chatbot\GatewayFailover::idLabel($id))
                    <tr data-class="{{ $id }}">
                        <td class="font-mono text-xs">{{ $code }}</td>
                        <td class="font-mono text-xs">{{ $sub }}</td>
                        @if($isCeo)
                            <td><input type="text" maxlength="200" name="rules[{{ $id }}][meaning]" value="{{ $r['meaning'] }}" class="w-96 max-w-full border px-2 py-1 text-xs" aria-label="Meaning of {{ $id }}"></td>
                            <td><select name="rules[{{ $id }}][class]" class="border px-1 py-1 text-xs" aria-label="Class of {{ $id }}">@foreach($classes as $c => $cl)<option value="{{ $c }}" @selected($r['class'] === $c)>{{ $cl }}</option>@endforeach</select></td>
                            <td><select name="rules[{{ $id }}][botcake]" class="border px-1 py-1 text-xs" aria-label="Try {{ $id }} on Botcake"><option value="1" @selected($r['botcake'])>yes</option><option value="0" @selected(!$r['botcake'])>no</option></select></td>
                            <td><select name="rules[{{ $id }}][counts]" class="border px-1 py-1 text-xs" aria-label="{{ $id }} counts toward the switch"><option value="1" @selected($r['counts'])>yes</option><option value="0" @selected(!$r['counts'])>no</option></select></td>
                        @else
                            <td class="text-xs">{{ $r['meaning'] }}</td>
                            <td class="text-xs">{{ $classes[$r['class']] ?? $r['class'] }}</td>
                            <td>{{ $r['botcake'] ? 'yes' : 'no' }}</td>
                            <td>{{ $r['counts'] ? 'yes' : 'no' }}</td>
                        @endif
                    </tr>
                @endforeach
                @if($isCeo)
                    <tr data-class="add">
                        <td colspan="2"><input type="text" name="add[id]" value="{{ old('add.id') }}" placeholder="e.g. 4567.9876543" class="w-40 border px-2 py-1 font-mono text-xs" aria-label="New class: code.subcode"></td>
                        <td><input type="text" maxlength="200" name="add[meaning]" value="{{ old('add.meaning') }}" placeholder="Meaning" class="w-96 max-w-full border px-2 py-1 text-xs" aria-label="New class meaning"></td>
                        <td><select name="add[class]" class="border px-1 py-1 text-xs" aria-label="New class">@foreach($classes as $c => $cl)<option value="{{ $c }}" @selected($c === 'unknown')>{{ $cl }}</option>@endforeach</select></td>
                        <td><select name="add[botcake]" class="border px-1 py-1 text-xs" aria-label="New class tried on Botcake"><option value="1">yes</option><option value="0">no</option></select></td>
                        <td><select name="add[counts]" class="border px-1 py-1 text-xs" aria-label="New class counts toward the switch"><option value="1">yes</option><option value="0">no</option></select></td>
                    </tr>
                @endif
                </tbody>
            </table>
        </section>

        @if($isCeo)<button class="cb-btn cb-btn-primary">Save failover rules</button>
        @else<p class="text-xs text-slate-500">Only the CEO can change the failover rules.</p>@endif
    </form>

    <section aria-labelledby="h-new" class="space-y-2">
        <h2 id="h-new" class="text-lg font-semibold">New codes</h2>
        <p class="text-xs text-slate-500">Codes no class names yet: they are tried on Botcake and counted ("unknown") until you add a class for them above. The owner is alerted once per code. Meta's text is shown cut, with ids masked.</p>
        @if($newCodes)
            <table class="cb-table cb-card">
                <thead><tr><th>Status</th><th>Code</th><th>Class id</th><th>Seen</th><th>First page</th><th>First seen</th><th>Meta's text</th></tr></thead>
                <tbody>
                @foreach($newCodes as $n)
                    <tr data-new="{{ $n['id'] }}">
                        <td><span class="rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-800">New</span></td>
                        <td class="font-mono text-xs">{{ $n['label'] }}</td>
                        <td class="font-mono text-xs">{{ $n['id'] }}</td>
                        <td>{{ $n['count'] }}</td>
                        <td>{{ $n['page'] }}</td>
                        <td class="text-xs">{{ $n['at'] ? \Carbon\Carbon::parse($n['at'])->timezone('Asia/Manila')->format('Y-m-d H:i') : '—' }}</td>
                        <td class="text-xs text-slate-600">{{ $n['message'] ?? '—' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @else
            <p class="text-sm text-slate-500">No new codes.</p>
        @endif
    </section>
</div>
@endsection
