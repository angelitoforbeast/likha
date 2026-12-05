@extends('layouts.chatblast')

@section('title', 'Chatbot · Table steps')
@section('heading', 'Table steps')

@section('description')
    What the flow's Get row, Insert row, Update row and Upsert steps may use: which of our tables and columns they may read or write, the sources a step picks from, and the hosts of our own APIs. Nothing is allowed unless it is turned on here. A key is never shown: only its last 4 characters.
@endsection

@section('actions')
    <a href="{{ route('chatbot.pages.index') }}" class="text-slate-600 hover:text-slate-900">Page settings</a>
@endsection

@section('content')
{{-- Spec 355: CEO lang. Ang allowlist, ang mga source at ang mga trusted host ay mga row ng page_settings ("_all", table_steps). --}}
<div class="space-y-4" id="table-steps">
    @if(session('status'))<p class="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800" role="status">{{ session('status') }}</p>@endif
    @if(session('error'))<p class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">{{ session('error') }}</p>@endif
    @if($errors->any())
        <div class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">
            @foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach
        </div>
    @endif

    <section class="cb-card p-3 text-sm">
        <h2 class="mb-1 font-semibold text-slate-900">Our tables</h2>
        <p class="mb-2 text-xs text-slate-500">Tick what a step may <b>read</b> (Get row, and the column it finds a row by) and what it may <b>write</b> (Insert, Update, Upsert). A step can find rows only by a readable column with an index (marked "index"), so a lookup never reads the whole table. Phone and address columns stay off unless you tick them. Writing starts off.</p>
        @forelse(array_merge($tables, $adding ? [$adding] : []) as $t)
            <form method="POST" action="{{ route('chatbot.table-steps.tables') }}" class="mb-3 rounded-md border border-slate-200 p-2" data-table="{{ $t['name'] }}">
                @csrf
                <input type="hidden" name="table" value="{{ $t['name'] }}">
                <div class="mb-1 flex flex-wrap items-center justify-between gap-2">
                    <h3 class="font-mono text-sm font-semibold text-slate-800">{{ $t['name'] }} @if($adding && $t['name'] === $adding['name'])<span class="ml-1 rounded-full bg-amber-100 px-2 py-0.5 font-sans text-xs font-medium text-amber-800">not saved yet</span>@endif</h3>
                    <span class="flex gap-2"><button class="cb-btn cb-btn-sm cb-btn-primary">Save {{ $t['name'] }}</button>
                        @if(!$adding || $t['name'] !== $adding['name'])<button name="off" value="1" class="cb-btn cb-btn-sm text-red-700" formaction="{{ route('chatbot.table-steps.tables') }}" onclick="if (!confirm('Turn off every column of {{ $t['name'] }}? Steps that use it go to failed.')) return false; this.form.querySelectorAll('input[type=checkbox]').forEach(c => c.checked = false); return true;">Turn off</button>@endif
                    </span>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-xs">
                        <thead><tr class="text-left text-slate-500"><th class="py-1 pr-2 font-medium">Column</th><th class="px-2 font-medium">Read</th><th class="px-2 font-medium">Write</th><th class="px-2 font-medium"></th></tr></thead>
                        <tbody>
                        @foreach($t['columns'] as $col)
                            @php($blocked = \App\Services\Chatbot\TableSettings::neverColumn($col))
                            <tr class="border-t border-slate-100">
                                <td class="py-1 pr-2 font-mono text-slate-800">{{ $col }}</td>
                                <td class="px-2"><input type="checkbox" name="read[]" value="{{ $col }}" aria-label="Read {{ $col }}" @checked(in_array($col, $t['read'], true)) @disabled($blocked)></td>
                                <td class="px-2"><input type="checkbox" name="write[]" value="{{ $col }}" aria-label="Write {{ $col }}" @checked(in_array($col, $t['write'], true)) @disabled($blocked || in_array($col, $never, true))></td>
                                <td class="px-2 text-slate-500">{{ in_array($col, $t['indexed'], true) ? 'index' : '' }}{{ $blocked ? 'never (keys and logins)' : '' }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </form>
        @empty
            <p class="mb-2 text-xs text-slate-600">No table is allowed. A step can still use Google Sheets and APIs.</p>
        @endforelse
        <form method="GET" action="{{ route('chatbot.table-steps') }}" class="flex flex-wrap items-end gap-2 text-xs text-slate-600">
            <label class="flex flex-col">Add a table
                <select name="add" class="mt-0.5 rounded border border-slate-300 px-1 py-1 text-sm text-gray-900">
                    @foreach($listing as $name)<option value="{{ $name }}">{{ $name }}</option>@endforeach
                </select>
            </label>
            <button class="cb-btn cb-btn-sm">Show its columns</button>
        </form>
    </section>

    <section class="cb-card p-3 text-sm">
        <h2 class="mb-1 font-semibold text-slate-900">Sources</h2>
        <p class="mb-2 text-xs text-slate-500">A step picks one of these by name. Google Sheet: a tab shared with {{ \App\Services\Chatbot\ChatbotSheet::SHARE_EMAIL }} as Editor; row 1 holds the column names. Our table: one of the tables above. API: an https link that answers JSON.</p>
        @foreach($sources as $s)
            <div class="mb-3 rounded-md border border-slate-200 p-2" data-source="{{ $s['id'] }}">
                @include('chatbot.partials.table-source-form', ['s' => $s, 'action' => route('chatbot.table-steps.update', $s['id']), 'button' => 'Save'])
                <form method="POST" action="{{ route('chatbot.table-steps.destroy', $s['id']) }}" class="mt-2" onsubmit="return confirm('Delete this source? A flow step that uses it goes to failed with &quot;{{ \App\Services\Chatbot\TableStep::MISSING }}&quot;.')">
                    @csrf @method('DELETE')
                    <button class="cb-btn cb-btn-sm text-red-700">Delete</button>
                </form>
            </div>
        @endforeach
        @if(count($sources) < $max)
            <div class="rounded-md border border-dashed border-slate-300 p-2">
                <h3 class="mb-1 text-sm font-semibold text-slate-800">Add a source</h3>
                @include('chatbot.partials.table-source-form', ['s' => null, 'action' => route('chatbot.table-steps.store'), 'button' => 'Add'])
            </div>
        @endif
    </section>

    <section class="cb-card p-3 text-sm">
        <h2 class="mb-1 font-semibold text-slate-900">Trusted internal API hosts</h2>
        <p class="mb-2 text-xs text-slate-500">The hosts of our own systems (Likha, Incepxion.pro, incepxionbot, TeleSMS) that an "internal API" source may call. One per line. Every API link must still be https and reach a public address.</p>
        <form method="POST" action="{{ route('chatbot.table-steps.hosts') }}" class="flex flex-col gap-2 text-xs text-slate-600 sm:flex-row sm:items-end">
            @csrf
            <label class="flex min-w-0 flex-1 flex-col">Hosts<textarea name="hosts" rows="3" spellcheck="false" class="mt-0.5 rounded border border-slate-300 px-1 py-1 font-mono text-sm text-gray-900" placeholder="likha.example.com">{{ old('hosts', implode("\n", $hosts)) }}</textarea></label>
            <button class="cb-btn cb-btn-primary justify-center">Save hosts</button>
        </form>
    </section>
</div>
<script>
// Ang mga field ng napiling uri lang ang nakikita (walang JS: lahat ay nakikita, may label ang bawat grupo).
document.querySelectorAll('[data-kind-form]').forEach(f => {
    const pick = f.querySelector('[name=kind]');
    const show = () => f.querySelectorAll('[data-for]').forEach(g => g.style.display = g.dataset.for === pick.value ? '' : 'none');
    if (pick) { pick.addEventListener('change', show); show(); }
});
</script>
@endsection
