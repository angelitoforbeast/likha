{{-- Spec 355: ang form ng isang source (bago o naka-save). Ang key ay hindi kailanman ibinabalik sa form: ang huling 4 lang. --}}
@php
    $v = fn (string $k, $d = '') => $s === null ? old($k, $d) : ($s[$k] ?? $d);
    $kind = $s['kind'] ?? old('kind', 'sheet');
    $fieldsText = $s === null ? old('fields', '') : implode("\n", array_map(fn ($f) => $f['column'] . ($f['path'] !== $f['column'] ? ' = ' . $f['path'] : ''), $s['fields'] ?? []));
    $input = 'mt-0.5 rounded border border-slate-300 px-1 py-1 text-sm text-gray-900';
@endphp
<form method="POST" action="{{ $action }}" class="grid grid-cols-1 gap-2 text-xs text-slate-600 sm:grid-cols-2" autocomplete="off" data-kind-form>
    @csrf
    <label class="flex min-w-0 flex-col">Name<input name="name" maxlength="{{ \App\Services\Chatbot\TableSources::MAX_NAME }}" value="{{ $v('name') }}" placeholder="e.g. Orders by waybill" class="{{ $input }}"></label>
    @if($s === null)
        <label class="flex min-w-0 flex-col">Kind
            <select name="kind" class="{{ $input }}">
                @foreach($kinds as $k => $label)<option value="{{ $k }}" @selected($kind === $k)>{{ $label }}</option>@endforeach
            </select>
        </label>
    @else
        <p class="flex flex-col">Kind<span class="mt-1 text-sm text-slate-800">{{ $kinds[$kind] }}</span><input type="hidden" name="kind" value="{{ $kind }}"></p>
    @endif

    @if($s === null || $kind === 'sheet')
    <div data-for="sheet" class="grid gap-2 sm:col-span-2 sm:grid-cols-2">
        <label class="flex min-w-0 flex-col">Google Sheet link or ID<input name="sheet" maxlength="300" value="{{ $v('sheet') }}" spellcheck="false" placeholder="https://docs.google.com/spreadsheets/d/…" class="{{ $input }} font-mono"></label>
        <label class="flex min-w-0 flex-col">Tab<input name="tab" maxlength="100" value="{{ $v('tab') }}" placeholder="e.g. Orders" class="{{ $input }}"></label>
    </div>
    @endif

    @if($s === null || $kind === 'table')
    <div data-for="table" class="grid gap-2 sm:col-span-2">
        <label class="flex min-w-0 flex-col">Table
            <select name="table" class="{{ $input }} font-mono">
                @foreach($usable as $t)<option value="{{ $t }}" @selected($v('table') === $t)>{{ $t }}</option>@endforeach
            </select>
        </label>
    </div>
    @endif

    @if($s === null || $kind === 'api')
    <div data-for="api" class="grid gap-2 sm:col-span-2 sm:grid-cols-2">
        <label class="flex min-w-0 flex-col sm:col-span-2">Link (https; may use @{{value}}, @{{column}}, @{{action}} after the host)<input name="url" maxlength="500" value="{{ $v('url') }}" spellcheck="false" placeholder="https://api.example.com/orders?waybill=@{{value}}" class="{{ $input }} font-mono"></label>
        <label class="flex min-w-0 flex-col">Method
            <select name="method" class="{{ $input }}">
                @foreach($methods as $m)<option value="{{ $m }}" @selected($v('method', 'GET') === $m)>{{ $m }}</option>@endforeach
            </select>
        </label>
        <label class="flex min-w-0 flex-col">Rows at (dot path in the answer; blank = the whole answer)<input name="rows_path" maxlength="200" value="{{ $v('rows_path') }}" spellcheck="false" placeholder="e.g. data.orders" class="{{ $input }} font-mono"></label>
        <label class="flex min-w-0 flex-col">Key header<input name="auth_header" maxlength="60" value="{{ $v('auth_header', 'Authorization') }}" spellcheck="false" class="{{ $input }} font-mono"></label>
        <label class="flex min-w-0 flex-col">Key<input name="key" type="password" maxlength="500" spellcheck="false" autocomplete="new-password" placeholder="{{ $s === null ? 'Paste the key (optional)' : (($s['last4'] ?? '') !== '' ? ($s['secret'] === '' ? 'cannot be read: paste it again' : '•••• ' . $s['last4'] . ' (leave blank to keep)') : 'no key (paste one to add it)') }}" class="{{ $input }} font-mono"></label>
        <label class="flex items-center gap-2"><input type="checkbox" name="auth_bearer" value="1" @checked($s === null ? old('auth_bearer', '1') : !empty($s['auth_bearer']))> Send the key as "Bearer …"</label>
        @if($s !== null && ($s['last4'] ?? '') !== '')<label class="flex items-center gap-2"><input type="checkbox" name="clear_key" value="1"> Remove the key</label>@endif
        <label class="flex min-w-0 flex-col sm:col-span-2">Body (JSON for POST, PUT, PATCH; placeholders inside strings: @{{value}}, @{{column}}, @{{action}}, @{{fields}}; blank = {"action", "column", "value", "fields"})<textarea name="body" rows="3" maxlength="5000" spellcheck="false" class="{{ $input }} font-mono">{{ $v('body') }}</textarea></label>
        <label class="flex min-w-0 flex-col sm:col-span-2">Fields (one per line: column = path in each row, e.g. status = shipment.status)<textarea name="fields" rows="4" spellcheck="false" class="{{ $input }} font-mono">{{ $fieldsText }}</textarea></label>
        <label class="flex items-center gap-2"><input type="checkbox" name="internal" value="1" @checked($s === null ? old('internal') : !empty($s['internal']))> Internal API (a trusted host below)</label>
        <label class="flex items-center gap-2"><input type="checkbox" name="lookup_only" value="1" @checked($s === null ? old('lookup_only') : !empty($s['lookup_only']))> Lookup only (Test may call it)</label>
    </div>
    @endif
    <div class="sm:col-span-2"><button class="cb-btn cb-btn-primary justify-center">{{ $button }}</button></div>
</form>
