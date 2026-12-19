@extends('layouts.chatblast')

@section('title', 'Chatbot · ' . $flow->name)
@section('heading', $flow->name)

@section('description')
    Drag from a port (the dot on the right of a step) to another step to wire them. Click a step to edit it; drag it to move it. Drag the empty canvas to pan, scroll or pinch to zoom. Changes save to a draft by themselves; customers get them only after you press Publish.
@endsection

@section('actions')
    <a href="{{ route('chatbot.index') }}" class="text-blue-700 hover:underline">← All flows</a>
@endsection

@push('styles')
<style>
    /* Ang canvas lang ang gumagalaw (pan at zoom sa loob ng kahon); ang page ay hindi patagilid. */
    #cv { height: calc(100vh - 17rem); min-height: 22rem; touch-action: none; background-color: #f8fafc;
          background-image: radial-gradient(#cbd5e1 1px, transparent 1px); background-size: 20px 20px; }
    #world { position: absolute; left: 0; top: 0; transform-origin: 0 0; }
    /* Habang nagda-drag o nagpa-pan: walang napi-piling text (ang mga form sa modal ay nasa labas ng #cv, kaya pwede pa rin doon). */
    #cv.moving, #cv.moving * { user-select: none; -webkit-user-select: none; cursor: grabbing !important; }
    /* Ang posisyon ay transform lang (walang layout habang nagda-drag); ang buong card ang hawakan. */
    .nd { position: absolute; left: 0; top: 0; width: 220px; background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; box-shadow: 0 1px 2px rgb(0 0 0 / .06); font-size: 12px; }
    #cv .nd { cursor: grab; } /* mas tiyak kaysa sa [role=button] { cursor: pointer } ng Tailwind */
    .nd.dragging { box-shadow: 0 8px 20px rgb(0 0 0 / .15); z-index: 1; will-change: transform; }
    .nd.sel { border-color: #2563eb; box-shadow: 0 0 0 2px #bfdbfe; }
    .nd-h { cursor: grab; padding: 6px 10px; border-bottom: 1px solid #e2e8f0; border-radius: 10px 10px 0 0; font-weight: 600; display: flex; justify-content: space-between; gap: 6px; }
    .nd-b { padding: 6px 10px; color: #475569; max-height: 5.5em; overflow: hidden; white-space: pre-line; word-break: break-word; }
    /* Ang Set field: ang mga linya ng value ay nakikita, hanggang 3 linya. */
    .t-set .nd-b { display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 3; padding-bottom: 0; margin-bottom: 6px; }
    /* Ang Condition + Set field: ang buod nito ay ilang linya lang (ChatbotButtons.rowSummary), kaya buo itong nakikita. */
    .t-condition_set .nd-b { max-height: none; }
    .nd-p { display: flex; justify-content: flex-end; align-items: center; gap: 6px; padding: 2px 0 2px 10px; color: #334155; }
    /* Ang button, quick reply o link na walang exit: ipinapakita lang. Nasa kaliwa, walang dugtungan, at buo ang title. */
    .nd-t { display: flex; align-items: baseline; gap: 6px; padding: 2px 10px; }
    .nd-tt { min-width: 0; overflow-wrap: anywhere; padding: 0 6px; border: 1px solid #e2e8f0; border-radius: 6px; background: #f8fafc; color: #334155; }
    .nd-tk { flex: none; color: #64748b; font-size: 10px; }
    .nd-n { padding: 2px 10px 6px; color: #64748b; font-size: 11px; line-height: 1.35; }
    /* Ang mga wire na inalis ng Done: hindi natatakpan ng autosave, at nakikita kahit naka-scroll ang page. */
    #old-script:empty { display: none; }
    #wire-note { position: sticky; top: 0; z-index: 40; }
    #wire-note ul { max-height: 8rem; overflow-y: auto; overflow-wrap: anywhere; }
    .dot { width: 14px; height: 14px; border-radius: 999px; border: 2px solid #64748b; background: #fff; margin-right: -8px; cursor: crosshair; flex: none; }
    .dot.on { background: #64748b; }
    .in { position: absolute; left: -8px; top: 9px; width: 14px; height: 14px; border-radius: 999px; border: 2px solid #64748b; background: #fff; }
    #wires path { fill: none; stroke: #64748b; stroke-width: 2; pointer-events: none; transition: opacity .12s; }
    #wires path.hit { stroke: transparent; stroke-width: 12; pointer-events: stroke; cursor: pointer; }
    #wires path.sel { stroke: #2563eb; stroke-width: 3; }
    /* Naka-hover sa step: ang mga wire nito lang ang malinaw. */
    #cv.hovering #wires path.w:not(.hl) { opacity: .15; }
    #wires path.hl { stroke: #2563eb; stroke-width: 2.5; }
    #wires .x { cursor: pointer; pointer-events: all; }
    #minimap { position: absolute; right: 8px; bottom: 8px; width: 180px; height: 120px; background: rgb(255 255 255 / .92); border: 1px solid #cbd5e1; border-radius: 8px; cursor: pointer; touch-action: none; }
    @media (max-width: 640px) { #minimap { width: 120px; height: 80px; } }
    .t-start .nd-h { background: #ecfdf5; } .t-condition .nd-h { background: #fef3c7; } .t-condition_set .nd-h { background: #fef3c7; } .t-send .nd-h { background: #eff6ff; }
    .t-set .nd-h { background: #f5f3ff; } .t-ai .nd-h { background: #fdf2f8; } .t-clear_ai .nd-h { background: #fff1f2; } .t-sheet .nd-h { background: #f0fdf4; } .t-encode_order .nd-h { background: #ecfeff; } .t-upload_macro .nd-h { background: #ecfeff; } .t-encode_macro .nd-h { background: #cffafe; } .t-webhook .nd-h { background: #fef9c3; } .t-get_row .nd-h, .t-insert_row .nd-h, .t-update_row .nd-h, .t-upsert_row .nd-h { background: #e0f2fe; } .t-booking_open_times .nd-h, .t-booking_book .nd-h, .t-booking_change .nd-h { background: #dcfce7; } .t-end .nd-h { background: #f1f5f9; }
</style>
@endpush

@section('content')
@include('chatbot.partials.switch', ['repliesOn' => $repliesOn])

<div id="ed" data-graph-url="{{ route('chatbot.flows.graph', $flow->id) }}" data-save-url="{{ route('chatbot.flows.save', $flow->id) }}"
     data-publish-url="{{ route('chatbot.flows.publish', $flow->id) }}" data-discard-url="{{ route('chatbot.flows.discard', $flow->id) }}"
     data-versions-url="{{ route('chatbot.flows.versions', $flow->id) }}" data-restore-url="{{ route('chatbot.flows.restore', [$flow->id, 0]) }}"
     data-test-url="{{ route('chatbot.test', ['flow' => $flow->id, 'version' => 'draft']) }}"
     data-sheet-url="{{ route('chatbot.sheet.info') }}" data-sheet-customers-url="{{ route('chatbot.flows.sheet-customers', $flow->id) }}"
     data-sheet-preview-url="{{ route('chatbot.flows.sheet-preview', $flow->id) }}" data-max-columns="{{ \App\Services\Chatbot\FlowGraph::MAX_COLUMNS }}"
     data-encode-models="{{ json_encode($encodeModels) }}" data-encode-url="{{ \Illuminate\Support\Facades\Route::has('order-encode.index') ? route('order-encode.index') : '' }}"
     data-text-only-pages="{{ json_encode($textOnlyPages) }}" data-table-columns-url="{{ route('chatbot.table-sources.columns', 'SOURCE') }}"
     data-table-steps-url="{{ \App\Http\Controllers\ChatbotTableStepsController::allowed() ? route('chatbot.table-steps') : '' }}">
    <div id="old-script" class="mb-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert"></div>
    {{-- Ang draft: ang mga pagbabago ay hindi live hanggang Publish. --}}
    <div class="mb-2 flex flex-wrap items-center gap-2 text-sm">
        <span id="chip" class="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700" aria-live="polite">…</span>
        <button type="button" class="cb-btn cb-btn-sm" id="undo" title="Undo (Ctrl+Z)" disabled>Undo</button>
        <button type="button" class="cb-btn cb-btn-sm" id="redo" title="Redo (Ctrl+Shift+Z or Ctrl+Y)" disabled>Redo</button>
        <span class="mx-1 text-slate-300">|</span>
        <button type="button" class="cb-btn cb-btn-sm" id="save-draft">Save draft</button>
        <button type="button" class="cb-btn cb-btn-sm cb-btn-primary" id="publish">Publish</button>
        <button type="button" class="cb-btn cb-btn-sm" id="discard" disabled>Discard draft</button>
        <button type="button" class="cb-btn cb-btn-sm" id="history">History</button>
        <a href="{{ route('chatbot.test', ['flow' => $flow->id, 'version' => 'draft']) }}" class="cb-btn cb-btn-sm" id="preview">Preview / Test</a>
        <button type="button" class="cb-btn cb-btn-sm" id="code-open" aria-expanded="false" aria-controls="code-box">Template code</button>
        <span id="status" class="text-xs text-slate-500" aria-live="polite"></span>
    </div>
    {{-- Ang template code: ipinapaste ng Forbeast user para itali ang page niya sa flow na ito (nakatali, hindi kopya). --}}
    <div id="code-box" class="mb-2 hidden rounded-md border border-slate-200 bg-white px-3 py-2 text-sm"
         data-url="{{ route('chatbot.flows.code', $flow->id) }}" data-code="{{ $flow->template_code ?? '' }}">
        <p class="mb-2 text-xs text-slate-500">A Forbeast user pastes this code to give their page this flow. The page follows every publish of this flow. Revoke or regenerate stops the code for new pages; pages already on this flow keep it.</p>
        <div class="flex flex-wrap items-center gap-2">
            <code id="code-value" class="rounded bg-slate-100 px-2 py-0.5 font-mono text-sm">{{ $flow->template_code ?? 'No code' }}</code>
            <button type="button" class="cb-btn cb-btn-sm" data-code-act="copy">Copy</button>
            <button type="button" class="cb-btn cb-btn-sm" data-code-act="create">Create code</button>
            <button type="button" class="cb-btn cb-btn-sm" data-code-act="regenerate">Regenerate</button>
            <button type="button" class="cb-btn cb-btn-sm text-red-700" data-code-act="revoke">Revoke</button>
            <span id="code-note" class="text-xs" aria-live="polite"></span>
        </div>
    </div>
    <div id="conflict" class="mb-2 hidden flex-wrap items-center gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert">
        <span>This draft changed since you opened it. Reload, or overwrite?</span>
        <button type="button" class="cb-btn cb-btn-sm" id="c-reload">Reload</button>
        <button type="button" class="cb-btn cb-btn-sm text-red-700" id="c-overwrite">Overwrite</button>
    </div>

    <div class="mb-2 flex flex-wrap items-center gap-2 text-sm">
        <span class="text-xs text-slate-500">Add:</span>
        <button type="button" class="cb-btn cb-btn-sm" data-add="condition">Condition</button>
        <button type="button" class="cb-btn cb-btn-sm" data-add="condition_set" title="Each row sets a field (all of these leave through one shared exit) or goes to its own exit.">Condition + Set field</button>
        <button type="button" class="cb-btn cb-btn-sm" data-add="send">Send message</button>
        <button type="button" class="cb-btn cb-btn-sm" data-add="set">Set field</button>
        <button type="button" class="cb-btn cb-btn-sm" data-add="ai">AI</button>
        <button type="button" class="cb-btn cb-btn-sm" data-add="clear_ai">Clear AI memory</button>
        <button type="button" class="cb-btn cb-btn-sm" data-add="sheet">Google Sheet</button>
        <button type="button" class="cb-btn cb-btn-sm" data-add="upload_macro" title="Saves the order to the orders (macro output) first: a new row (Insert) or the open row of the customer (Update).">Upload to macro</button>
        <button type="button" class="cb-btn cb-btn-sm" data-add="encode_macro" title="Encodes the order row in the background (the row Upload to macro saved, or the customer's open row) and goes on at once. Read the result later with the order_* variables.">Encode order</button>
        <button type="button" class="cb-btn cb-btn-sm" data-add="webhook" title="Posts the order row of this run to a webhook: TeleSMS, or a destination saved on Webhooks.">Webhook</button>
        {{-- Spec 355: ang mga table step, sa isang source na inayos ng CEO sa Table steps. --}}
        <button type="button" class="cb-btn cb-btn-sm" data-add="get_row" title="Finds one row (a sheet, our table or an API) and saves its columns into the customer's fields: found, not found or failed.">Get row</button>
        <button type="button" class="cb-btn cb-btn-sm" data-add="insert_row" title="Adds one row to a source.">Insert row</button>
        <button type="button" class="cb-btn cb-btn-sm" data-add="update_row" title="Changes the chosen cells of one row found by a column.">Update row</button>
        <button type="button" class="cb-btn cb-btn-sm" data-add="upsert_row" title="Updates the row found by a key column, or adds it when there is none.">Upsert</button>
        {{-- Amendment 412-3: the booking steps, shown for an Appointments company (booking_steps.on). --}}
        <button type="button" class="cb-btn cb-btn-sm hidden" data-add="booking_open_times" data-booking-add title="Reads the open times of a day for a service from this site's bookings: open, none or failed.">Booking: open times</button>
        <button type="button" class="cb-btn cb-btn-sm hidden" data-add="booking_book" data-booking-add title="Books a time for this customer: booked, taken or failed.">Booking: book</button>
        <button type="button" class="cb-btn cb-btn-sm hidden" data-add="booking_change" data-booking-add title="Reschedules, cancels or confirms this customer's booking: changed, taken, not found or failed.">Booking: change</button>
        {{-- Spec 441: asks the chosen service's custom fields one at a time (the generic booking flow). --}}
        <button type="button" class="cb-btn cb-btn-sm hidden" data-add="booking_fields" data-booking-add title="Asks the custom fields of the chosen service one at a time: ask, done or failed.">Booking: custom fields</button>
        {{-- Walang button para sa lumang Encode order (encode_order): tumatakbo at nae-edit pa sa mga naka-save na flow, pero hindi na idinadagdag. --}}
        <button type="button" class="cb-btn cb-btn-sm" data-add="sequence">Sequence</button>
        <button type="button" class="cb-btn cb-btn-sm" data-add="end">End</button>
        <span class="mx-1 text-slate-300">|</span>
        <button type="button" class="cb-btn cb-btn-sm" id="arrange">Arrange</button>
        <button type="button" class="cb-btn cb-btn-sm" id="zoom-out" aria-label="Zoom out">−</button>
        <button type="button" class="cb-btn cb-btn-sm" id="zoom-in" aria-label="Zoom in">+</button>
        <button type="button" class="cb-btn cb-btn-sm" id="fit">Fit</button>
        <label class="flex items-center gap-1 text-xs text-slate-600" title="Drop steps on a 16 px grid"><input type="checkbox" id="snap" checked> Snap</label>
        <button type="button" class="cb-btn cb-btn-sm" id="minimap-toggle" aria-pressed="true" aria-controls="minimap">Map</button>
        <button type="button" class="cb-btn cb-btn-sm hidden" id="del-wire">Remove wire</button>
    </div>

    {{-- Ang mga wire na inalis ng Done (laging nasa page para mabasa ng screen reader). --}}
    <div id="wire-note" aria-live="polite"></div>
    <div id="cv" class="cb-card relative overflow-hidden">
        <div id="world">
            <svg id="wires" style="position:absolute; left:0; top:0; overflow:visible" width="1" height="1"></svg>
        </div>
        <canvas id="minimap" role="img" aria-label="Map of the whole flow; click to move there"></canvas>
    </div>

    {{-- Ang form ng isang step: modal sa gitna. --}}
    <div id="form-box" class="fixed inset-0 z-50 hidden overflow-y-auto bg-slate-900/30 p-4 sm:p-8" role="dialog" aria-modal="true" aria-labelledby="form-title">
        <div id="form-panel" class="mx-auto w-full max-w-2xl rounded-xl bg-white p-5 text-sm shadow-lg">
            <div class="mb-3 flex items-center justify-between gap-3">
                <div id="form-title" class="font-semibold"></div>
                <button type="button" data-form-close class="px-2 text-slate-500 hover:text-slate-800" aria-label="Close">✕</button>
            </div>
            <div id="form-body" class="space-y-3"></div>
            <div class="mt-4">
                <div class="mb-1 flex flex-wrap items-center justify-between gap-2">
                    <div class="text-xs text-slate-500">Variables (click to put one in the last field you were in):</div>
                    <input id="vars-search" type="search" placeholder="Search variables" aria-label="Search variables" class="w-full rounded-md border border-slate-300 px-2 py-1 text-xs sm:w-48">
                </div>
                <div id="vars" class="space-y-2"></div>
            </div>
            <div class="mt-4 flex flex-wrap gap-2">
                <button type="button" id="form-apply" class="cb-btn cb-btn-primary">Done</button>
                <button type="button" data-form-close class="cb-btn">Cancel</button>
                <button type="button" id="form-duplicate" class="cb-btn ml-auto">Duplicate step</button>
                <button type="button" id="form-delete" class="cb-btn text-red-700">Delete step</button>
            </div>
        </div>
    </div>

    {{-- Publish: kumpirma, ilang page ang gumagamit, at isang note para sa History. --}}
    <div id="pub-box" class="fixed inset-0 z-50 hidden overflow-y-auto bg-slate-900/30 p-4 sm:p-8" role="dialog" aria-modal="true" aria-labelledby="pub-title">
        <div class="mx-auto w-full max-w-md rounded-xl bg-white p-5 text-sm shadow-lg">
            <div id="pub-title" class="mb-2 font-semibold">Publish this flow?</div>
            <p id="pub-pages" class="mb-3 text-slate-700"></p>
            <label class="block text-xs text-slate-600"><span class="mb-0.5 block">Note (optional, shown in History)</span>
                <input id="pub-note" maxlength="200" autocomplete="off" class="w-full rounded-md border border-slate-300 px-2 py-1 text-sm" placeholder="e.g. New price reply">
            </label>
            <p id="pub-error" class="mt-2 hidden rounded-md bg-red-50 px-2 py-1 text-red-700" role="alert"></p>
            <div class="mt-4 flex flex-wrap gap-2">
                <button type="button" id="pub-go" class="cb-btn cb-btn-primary">Publish now</button>
                <button type="button" data-pub-close class="cb-btn">Cancel</button>
            </div>
        </div>
    </div>

    {{-- History: ang huling 20 Publish; ang Restore ay sa draft lang. --}}
    <div id="hist-box" class="fixed inset-0 z-50 hidden bg-slate-900/30" role="dialog" aria-modal="true" aria-labelledby="hist-title">
        <aside class="ml-auto flex h-full w-full max-w-sm flex-col bg-white p-4 text-sm shadow-lg">
            <div class="mb-2 flex items-center justify-between gap-3">
                <div id="hist-title" class="font-semibold">History</div>
                <button type="button" data-hist-close class="px-2 text-slate-500 hover:text-slate-800" aria-label="Close">✕</button>
            </div>
            <p class="text-xs text-slate-500">The last 20 publishes. Restore puts a version in the draft; it goes live only when you publish.</p>
            <ol id="hist-list" class="mt-3 min-h-0 flex-1 space-y-2 overflow-y-auto"></ol>
        </aside>
    </div>
</div>

<script src="{{ asset('js/chatbot-buttons.js') }}?v={{ substr(md5_file(public_path('js/chatbot-buttons.js')), 0, 10) }}"></script>
<script>
(function () {
    const ed = document.getElementById('ed'), $ = id => document.getElementById(id);
    // Bagong page na may lumang script (hal. habang inilalabas ang bago): hindi binubuksan ang flow, kaya walang mae-edit o mase-save.
    if (typeof ChatbotButtons === 'undefined' || !ChatbotButtons.cardRows || !ChatbotButtons.droppedWires) {
        $('old-script').textContent = 'The editor was updated. Reload this page to continue.';
        ed.querySelectorAll('button, input').forEach(b => { b.disabled = true; });
        return;
    }
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const cv = $('cv'), world = $('world'), svg = $('wires');
    const W = 220, NS = 'http://www.w3.org/2000/svg';
    const OPEN = String.fromCharCode(123, 123), CLOSE = String.fromCharCode(125, 125); // hindi isinusulat nang buo: may sariling echo ang Blade
    const LABEL = {start: 'Start', condition: 'Condition', condition_set: 'Condition + Set field', send: 'Send message', set: 'Set field', ai: 'AI', clear_ai: 'Clear AI memory', sheet: 'Google Sheet', encode_order: 'Encode order (legacy)', upload_macro: 'Upload to macro', encode_macro: 'Encode order', webhook: 'Webhook', get_row: 'Get row', insert_row: 'Insert row', update_row: 'Update row', upsert_row: 'Upsert', sequence: 'Sequence', end: 'End',
        booking_open_times: 'Booking: open times', booking_book: 'Booking: book', booking_change: 'Booking: change', booking_fields: 'Booking: custom fields'};
    const PORT_LABEL = {next: 'next', continue: 'continue', reply: 'reply', skipped: 'skipped (no reply in time)', set: 'field set', no: 'no match', success: 'success', failed: 'failed', timeout: 'timeout (no result in time)', found: 'found', not_found: 'not found',
        open: 'open times', none: 'no open times', booked: 'booked', taken: 'time taken', changed: 'changed', ask: 'ask a field', done: 'all answered'};
    let graph = {nodes: [], edges: []}, variables = [], variableGroups = [], rules = {}, sequences = [], webhooks = [], tableSources = [];
    // Amendment 412-3: the booking steps as the server describes them (BookingSteps::forEditor): inputs, outputs, exits.
    let bookingSteps = {on: false, types: {}, find: {}, actions: {}, fields: []};
    let view = {x: 40, y: 40, z: 1}, selWire = null, saveTimer = null, lastField = null;
    // Ang draft: version (para sa check ng dalawang nag-e-edit), kalagayan, at kung may lokal na pagbabagong hindi pa naise-save.
    let version = 0, state = 'published', pages = [], dirty = false, conflict = false, leaving = false, pending = Promise.resolve();
    // Undo/Redo: mga snapshot (JSON) ng graph, sa browser lang.
    const HISTORY = 100;
    let undoStack = [], redoStack = [], current = null;

    function el(tag, attrs = {}, children = []) {
        const e = document.createElement(tag);
        for (const [k, v] of Object.entries(attrs)) {
            if (v == null || v === false) continue;
            if (k === 'class') e.className = v; else if (k === 'text') e.textContent = v; else e.setAttribute(k, v === true ? '' : v);
        }
        for (const c of [].concat(children)) if (c != null) e.append(c);
        return e;
    }
    const status = (t, cls = 'text-slate-500') => { $('status').className = 'text-xs ' + cls; $('status').textContent = t; };

    // ---- ports (kapareho ng FlowGraph::ports) ----
    function ports(n) {
        const c = n.config || {};
        switch (n.type) {
            case 'start': case 'set': case 'sequence': case 'clear_ai': return ['next'];
            case 'condition': return [...(c.rows || []).map((_, i) => 'row_' + (i + 1)), 'no'];
            case 'condition_set': return ChatbotButtons.rowPorts(c.rows);
            case 'send': return c.wait ? ['reply', ...ChatbotButtons.tapPorts(c.items).map(t => t.port), ...(skipMinutes(c) ? ['skipped'] : [])] : ['continue'];
            case 'ai': return ['success', 'failed'];
            case 'sheet': case 'encode_order': case 'upload_macro': case 'webhook': return ['next', 'failed'];
            case 'encode_macro': return ['next', ...(c.wait_result ? ['timeout'] : []), 'failed'];
            case 'get_row': return ['found', 'not_found', 'failed'];
            case 'insert_row': case 'update_row': case 'upsert_row': return ['next', 'failed'];
            case 'booking_open_times': return ['open', 'none', 'failed'];
            case 'booking_book': return ['booked', 'taken', 'failed'];
            case 'booking_change': return ['changed', 'taken', 'not_found', 'failed'];
            case 'booking_fields': return ['ask', 'done', 'failed'];
            default: return [];
        }
    }
    // Kapareho ng FlowGraph::skipMinutes at skipLabel.
    const skipMinutes = c => c.skip_after && parseInt(c.skip_after.amount, 10) >= 1 ? parseInt(c.skip_after.amount, 10) * (c.skip_after.unit === 'hours' ? 60 : 1) : 0;
    const skipLabel = m => [Math.floor(m / 60) ? Math.floor(m / 60) + ' h' : '', m % 60 ? m % 60 + ' min' : ''].filter(Boolean).join(' ');
    const rowLabel = r => (r.variable || '?') + ' ' + (rules[r.rule] || r.rule || '') + (r.value ? ' ' + r.value.split(/\r?\n/)[0].slice(0, 18) : '');
    function portLabel(n, p) {
        if (p.startsWith('row_')) return rowLabel((n.config.rows || [])[parseInt(p.slice(4), 10) - 1] || {});
        if (p.startsWith('exit_')) return rowLabel((n.config.rows || []).find(r => 'exit_' + r.id === p) || {});
        if (p.startsWith('tap_')) return (ChatbotButtons.tapPorts(n.config.items).find(t => t.port === p) || {}).title || '(no title)';
        return PORT_LABEL[p] || p;
    }
    function summary(n) {
        const c = n.config || {};
        switch (n.type) {
            case 'send': return (c.items || []).map(i => (i.type === 'image' ? '🖼 ' : '') + (i.value || '')).join('\n') + (c.wait ? '\n⏳ waits for reply' + (c.save_to ? ' → ' + c.save_to : '') + (skipMinutes(c) ? ', skips after ' + skipLabel(skipMinutes(c)) : '') : '');
            case 'set': return (c.ops || []).map(o => o.op === 'clear_all' ? 'clear all fields' : o.op + ' ' + (o.field || '?') + (o.op === 'set' || o.op === 'append' ? ' = ' + (o.value || '') : '')).join('\n');
            case 'ai': return (c.model || 'gpt-4o-mini') + (c.save_to ? ' → ' + c.save_to : '') + (c.send ? ', sends the answer' : '');
            case 'clear_ai': return 'Forgets the conversation so far' + ((c.fields || []).filter(Boolean).length ? '\nclears ' + c.fields.filter(Boolean).join(', ') : '');
            case 'sheet': return (c.tab || 'Sheet1') + ': ' + (c.columns || []).length + ' column(s)';
            case 'encode_order': return 'Encodes the order in Likha' + (c.also_sheet ? ' + writes the sheet' : '') + '\nOn failure: ' + (c.on_failure === 'continue' ? 'continue without saving' : 'write to the sheet');
            case 'upload_macro': return c.mode === 'update' ? 'Updates the open row of the customer\nNo open row: ' + (c.if_not_found === 'skip' ? 'skip' : 'insert') : 'Inserts a new order row';
            case 'encode_macro': return (c.wait_result ? 'Encodes the order row and waits for the result' : 'Encodes the order row in the background') + (c.astra === false ? '' : '\nAstra when it does not PROCEED')
                + (c.wait_result ? '\n⏳ waits up to ' + (c.max_wait || 180) + ' s' : '');
            case 'sequence': {
                const s = sequences.find(x => x.id === c.sequence_id);
                const name = c.sequence_id ? (s ? s.name : 'a deleted sequence') : (c.action === 'unsubscribe' ? 'all sequences' : 'Pick a sequence');
                return (c.action === 'unsubscribe' ? 'Unsubscribe from ' : 'Subscribe to ') + name;
            }
            case 'webhook': {
                const d = webhooks.find(x => x.id === c.destination);
                return c.destination ? (d ? 'Posts the order to ' + d.name + ' (' + d.format + ')' : 'Posts to a deleted destination') : 'Pick a destination';
            }
            case 'get_row': case 'insert_row': case 'update_row': case 'upsert_row': return tableSummary(n.type, c);
            case 'booking_open_times': case 'booking_book': case 'booking_change': case 'booking_fields': return bookingSummary(n.type, c);
            case 'condition': return (c.rows || []).length ? '' : 'Add rows to check';
            case 'condition_set': return ChatbotButtons.rowSummary(c.rows);
            default: return '';
        }
    }

    // ---- render ----
    function applyView() { world.style.transform = `translate(${view.x}px, ${view.y}px) scale(${view.z})`; drawMap(); }
    function nodeEl(n) { return world.querySelector(`.nd[data-id="${n.id}"]`); }
    const place = (card, n) => card.style.transform = `translate(${n.x}px, ${n.y}px)`;
    // Ang taas ng bawat card at ang puwesto ng mga port nito: sinusukat isang beses kada render, hindi habang nagda-drag.
    let box = {};
    function measure() {
        box = {};
        world.querySelectorAll('.nd').forEach(c => {
            const ports = {};
            c.querySelectorAll('.dot').forEach(d => ports[d.dataset.port] = {x: d.offsetLeft + 7, y: d.offsetTop + 7});
            box[c.dataset.id] = {h: c.offsetHeight, ports};
        });
    }
    // Ang ginagawa ng tap kapag walang exit ang button (nasa card at form).
    const TAP_NOTE = 'A tap answers a question the customer\'s main flow is waiting on, or starts that flow (their ad group\'s flow, if it has one).';
    // Ang mensahe ng isang Done (mga inalis na wire): hanggang sa susunod na pagbabago ng flow o Dismiss, at hindi na bumabalik.
    // Kaya habang nakikita ito, ang unang Undo ang nagbabalik ng wire. Isinusulat lang kapag iba ang text (binabasa ito ng
    // screen reader).
    let noteText = '';
    function setNote(wires = [], hint = '') {
        const text = [...wires, hint].join('\n').trim();
        if (text === noteText) return;
        noteText = text;
        if (text === '') return $('wire-note').replaceChildren();
        const close = el('button', {type: 'button', class: 'cb-btn cb-btn-sm', text: 'Dismiss'});
        close.addEventListener('click', () => setNote());
        $('wire-note').replaceChildren(el('div', {class: 'mb-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900'}, [
            el('ul', {}, wires.map(w => el('li', {class: 'wire-gone', text: w}))),
            el('div', {class: 'mt-1 flex flex-wrap items-center gap-2 text-xs'}, [hint ? el('span', {text: hint}) : null, close])]));
    }
    // Ang isang linya ng card: ang exit (may dugtungan), o ang button, quick reply o link na ipinapakita lang.
    function rowEls(n) {
        const exit = p => el('div', {class: 'nd-p'}, [el('span', {class: 'truncate', text: portLabel(n, p)}),
            el('span', {class: 'dot' + (graph.edges.some(e => e.from === n.id && e.port === p) ? ' on' : ''), 'data-port': p, title: 'Drag to the next step'})]);
        if (n.type !== 'send') return ports(n).map(exit);
        const rows = ChatbotButtons.cardRows(ports(n), n.config.items).map(r => r.port ? exit(r.port)
            : el('div', {class: 'nd-t'}, [el('span', {class: 'nd-tt', text: r.title}), el('span', {class: 'nd-tk', text: r.kind})]));
        if (!n.config.wait && ChatbotButtons.needsWait(n.config.items)) rows.push(el('div', {class: 'nd-n', text: TAP_NOTE}));
        return rows;
    }
    function render() {
        world.querySelectorAll('.nd').forEach(e => e.remove());
        for (const n of graph.nodes) {
            const card = el('div', {class: 'nd t-' + n.type, 'data-id': n.id, style: `transform: translate(${n.x}px, ${n.y}px)`, tabindex: '0', role: 'button', 'aria-label': LABEL[n.type] + ' step'}, [
                n.type === 'start' ? null : el('span', {class: 'in'}),
                el('div', {class: 'nd-h'}, [el('span', {text: LABEL[n.type]}), el('span', {class: 'font-mono text-[10px] text-slate-400', text: n.id})]),
                summary(n) ? el('div', {class: 'nd-b', text: summary(n)}) : null,
                ...rowEls(n),
            ]);
            card.addEventListener('keydown', ev => { if (ev.key === 'Enter') openForm(n); });
            world.append(card);
        }
        measure();
        drawWires();
    }
    function portPos(n, p) {
        const card = nodeEl(n), dot = card?.querySelector(`.dot[data-port="${p}"]`);
        if (!dot) return {x: n.x + W, y: n.y + 20};
        return {x: n.x + W, y: n.y + dot.offsetTop + dot.offsetHeight / 2 + dot.parentElement.offsetTop - dot.parentElement.offsetTop};
    }
    function dotPos(n, p) {
        const q = box[n.id]?.ports[p];
        return q ? {x: n.x + q.x, y: n.y + q.y} : {x: n.x + W, y: n.y + 20};
    }
    // Bezier mula sa gilid ng port papunta sa input ng step; ang wire na pabalik (sa kaliwa) ay umiikot nang mas malapad.
    const ctrl = (a, b) => { const d = b.x < a.x + 40 ? Math.max(120, Math.abs(b.y - a.y) / 2) : Math.max(40, (b.x - a.x) / 2); return [a, {x: a.x + d, y: a.y}, {x: b.x - d, y: b.y}, b]; };
    const curve = (a, b) => { const [, c1, c2] = ctrl(a, b); return `M${a.x},${a.y} C${c1.x},${c1.y} ${c2.x},${c2.y} ${b.x},${b.y}`; };
    const ends = e => { const a = graph.nodes.find(n => n.id === e.from), b = graph.nodes.find(n => n.id === e.to); return a && b ? [dotPos(a, e.port), {x: b.x, y: b.y + 16}] : null; };
    const svgEl = (tag, attrs) => { const x = document.createElementNS(NS, tag); for (const [k, v] of Object.entries(attrs)) x.setAttribute(k, v); return x; };
    let wires = [], hoverId = null;
    // Ang napiling wire ay puwesto sa listahan: kapag nagbago ang listahan, walang napili (kung hindi, iba na ang matatanggal).
    function unpick() { selWire = null; $('del-wire').classList.add('hidden'); }
    function drawWires(temp) {
        svg.replaceChildren(); wires = [];
        graph.edges.forEach((e, i) => {
            const ab = ends(e);
            if (!ab) return;
            const d = curve(...ab), p = svgEl('path', {d, class: 'w' + (selWire === i ? ' sel' : ''), 'data-from': e.from, 'data-to': e.to}), hit = svgEl('path', {d, class: 'hit'});
            hit.addEventListener('pointerdown', ev => { ev.stopPropagation(); selWire = i; $('del-wire').classList.remove('hidden'); drawWires(); });
            svg.append(p, hit); wires.push({e, i, p, hit});
        });
        // Ang napiling wire: may "×" sa gitna para tanggalin (kapareho ng Remove wire).
        const s = wires.find(w => w.i === selWire);
        if (s) {
            const [a, c1, c2, b] = ctrl(...ends(s.e)), m = {x: (a.x + 3 * c1.x + 3 * c2.x + b.x) / 8, y: (a.y + 3 * c1.y + 3 * c2.y + b.y) / 8};
            const x = svgEl('g', {class: 'x', transform: `translate(${m.x},${m.y})`}); // pang-pointer lang; sa keyboard ay ang Delete key at ang Remove wire
            x.append(svgEl('circle', {r: 9, fill: '#fff', stroke: '#2563eb', 'stroke-width': 1.5}), svgEl('path', {d: 'M-3.5,-3.5 L3.5,3.5 M3.5,-3.5 L-3.5,3.5', style: 'stroke:#2563eb; stroke-width:1.5'}));
            x.addEventListener('pointerdown', ev => { ev.stopPropagation(); $('del-wire').click(); });
            svg.append(x);
        }
        if (temp) { const p = svgEl('path', {d: curve(temp.a, temp.b), 'stroke-dasharray': '5 4'}); svg.append(p); /* walang pointer-events: hindi sasaluhin ang pagbitaw */ }
        hover(); drawMap();
    }
    /** Habang dina-drag ang isang step: ang mga wire lang nito ang ginagalaw. */
    function moveWires(n) {
        for (const w of wires) if (w.e.from === n.id || w.e.to === n.id) { const d = curve(...ends(w.e)); w.p.setAttribute('d', d); w.hit.setAttribute('d', d); }
    }
    function hover() {
        cv.classList.toggle('hovering', !!hoverId);
        for (const w of wires) w.p.classList.toggle('hl', !!hoverId && (w.e.from === hoverId || w.e.to === hoverId));
    }
    cv.addEventListener('pointerover', ev => { if (drag) return; const id = ev.target.closest('.nd')?.dataset.id || null; if (id !== hoverId) { hoverId = id; hover(); } });
    cv.addEventListener('pointerleave', () => { if (drag) return; hoverId = null; hover(); });

    // ---- pointer: pan, drag a step (ang buong card), wire from a port, pinch ----
    const ZMIN = 0.2, ZMAX = 2, GRID = 16, SLOP = 4;
    const clampZ = z => Math.min(ZMAX, Math.max(ZMIN, z));
    const toWorld = (cx, cy, r = cv.getBoundingClientRect()) => ({x: (cx - r.left - view.x) / view.z, y: (cy - r.top - view.y) / view.z});
    const unselect = () => { const s = getSelection(); if (s && s.rangeCount && !s.isCollapsed) s.removeAllRanges(); };
    const pts = new Map();
    let drag = null;
    // Walang pagpili ng text na nagsisimula habang may hawak sa canvas (pati double-click).
    cv.addEventListener('selectstart', ev => { if (drag) ev.preventDefault(); });
    cv.addEventListener('pointerdown', ev => {
        if (ev.pointerType === 'mouse' && ev.button !== 0) return;
        cv.setPointerCapture(ev.pointerId);
        pts.set(ev.pointerId, {x: ev.clientX, y: ev.clientY});
        if (pts.size === 2) { endDrag(); drag = pinch(); return; }
        if (pts.size > 2 || drag) return;
        const dot = ev.target.closest('.dot'), card = ev.target.closest('.nd'), r = cv.getBoundingClientRect(), id = ev.pointerId;
        if (dot) {
            drag = {kind: 'wire', id, r, n: graph.nodes.find(x => x.id === card.dataset.id), port: dot.dataset.port};
        } else if (card) {
            const n = graph.nodes.find(x => x.id === card.dataset.id), w = toWorld(ev.clientX, ev.clientY, r);
            drag = {kind: 'move', id, r, n, card, sx: ev.clientX, sy: ev.clientY, dx: w.x - n.x, dy: w.y - n.y, moved: false};
        } else {
            drag = {kind: 'pan', id, sx: ev.clientX - view.x, sy: ev.clientY - view.y};
            cv.classList.add('moving');
            if (selWire !== null) { selWire = null; $('del-wire').classList.add('hidden'); drawWires(); }
        }
    });
    cv.addEventListener('pointermove', ev => {
        if (pts.has(ev.pointerId)) pts.set(ev.pointerId, {x: ev.clientX, y: ev.clientY});
        if (!drag) return;
        if (drag.kind === 'pinch') return pinchMove();
        if (ev.pointerId !== drag.id) return;
        if (drag.kind === 'pan') { unselect(); view.x = ev.clientX - drag.sx; view.y = ev.clientY - drag.sy; applyView(); }
        else if (drag.kind === 'move') {
            // Kaunting galaw muna (SLOP) bago maging drag, para ang click ay nagbubukas pa rin ng step.
            if (!drag.moved) {
                if (Math.hypot(ev.clientX - drag.sx, ev.clientY - drag.sy) < SLOP) return;
                drag.moved = true; cv.classList.add('moving'); drag.card.classList.add('dragging');
            }
            unselect();
            const w = toWorld(ev.clientX, ev.clientY, drag.r);
            drag.n.x = Math.round(w.x - drag.dx); drag.n.y = Math.round(w.y - drag.dy);
            place(drag.card, drag.n); moveWires(drag.n); drawMap();
        }
        else if (drag.kind === 'wire') { drawWires({a: dotPos(drag.n, drag.port), b: toWorld(ev.clientX, ev.clientY, drag.r)}); }
    });
    /** Ibinaba ang step: sa grid kung naka-Snap, saka isang hakbang na mababawi. */
    function drop(d) {
        d.card.classList.remove('dragging');
        if ($('snap').checked) { d.n.x = Math.round(d.n.x / GRID) * GRID; d.n.y = Math.round(d.n.y / GRID) * GRID; place(d.card, d.n); }
        drawWires(); changed();
    }
    /** Ang hawak ay pinutol (pangalawang daliri, o kinansela ng browser): ang nagalaw na ay nananatili. */
    function endDrag() {
        const d = drag; drag = null; cv.classList.remove('moving');
        if (d?.kind === 'move' && d.moved) drop(d); else if (d?.kind === 'wire') drawWires();
    }
    function release(ev) {
        pts.delete(ev.pointerId);
        const d = drag;
        if (!d) return;
        if (d.kind === 'pinch') {
            // Isang daliri ang natira: ito na ang nagpa-pan.
            if (pts.size === 1) { const [[id, q]] = pts; drag = {kind: 'pan', id, sx: q.x - view.x, sy: q.y - view.y}; }
            else if (!pts.size) { drag = null; cv.classList.remove('moving'); }
            return;
        }
        if (ev.pointerId !== d.id) return;
        if (ev.type === 'pointercancel') return endDrag();
        drag = null; cv.classList.remove('moving');
        if (d.kind === 'move') { if (d.moved) drop(d); else openForm(d.n); }
        else if (d.kind === 'wire') {
            // Ang linyang ipinapakita lang ay hindi tumatanggap ng wire: magmumukhang nakakabit ito sa button.
            const at = document.elementFromPoint(ev.clientX, ev.clientY), hit = at?.closest('.nd-t, .nd-n') ? null : at?.closest('.nd');
            const to = hit && graph.nodes.find(x => x.id === hit.dataset.id);
            if (to && to.id !== d.n.id && to.type !== 'start') {
                graph.edges = graph.edges.filter(e => !(e.from === d.n.id && e.port === d.port));
                graph.edges.push({from: d.n.id, port: d.port, to: to.id});
                unpick(); render(); changed();
            } else drawWires();
        }
    }
    cv.addEventListener('pointerup', release);
    cv.addEventListener('pointercancel', release);
    // Dalawang daliri: ang puntong nasa gitna nila ay nananatili sa ilalim nila habang nag-zoom at nagpa-pan.
    const two = () => { const [p, q] = [...pts.values()]; return {d: Math.hypot(p.x - q.x, p.y - q.y) || 1, x: (p.x + q.x) / 2, y: (p.y + q.y) / 2}; };
    function pinch() {
        const r = cv.getBoundingClientRect(), t = two();
        cv.classList.add('moving');
        return {kind: 'pinch', r, d0: t.d, z0: view.z, w: toWorld(t.x, t.y, r)};
    }
    function pinchMove() {
        const t = two(), z = clampZ(drag.z0 * t.d / drag.d0);
        view.z = z; view.x = t.x - drag.r.left - drag.w.x * z; view.y = t.y - drag.r.top - drag.w.y * z; applyView();
    }
    const zoomAt = (mx, my, f) => { const z = clampZ(view.z * f); view.x = mx - (mx - view.x) * z / view.z; view.y = my - (my - view.y) * z / view.z; view.z = z; applyView(); };
    // Wheel at trackpad: zoom sa puwesto ng pointer; ang pinch ng trackpad (Ctrl+wheel) ay mas pino ang hakbang.
    cv.addEventListener('wheel', ev => {
        ev.preventDefault();
        const r = cv.getBoundingClientRect(), dy = ev.deltaY * (ev.deltaMode === 1 ? 33 : ev.deltaMode === 2 ? 400 : 1);
        zoomAt(ev.clientX - r.left, ev.clientY - r.top, Math.exp(-Math.max(-100, Math.min(100, dy)) * (ev.ctrlKey ? 0.01 : 0.002)));
    }, {passive: false});
    const zoomBy = f => { const r = cv.getBoundingClientRect(); zoomAt(r.width / 2, r.height / 2, f); };
    $('zoom-in').addEventListener('click', () => zoomBy(1.2));
    $('zoom-out').addEventListener('click', () => zoomBy(1 / 1.2));
    function fit() {
        if (!graph.nodes.length) return;
        const xs = graph.nodes.map(n => n.x), ys = graph.nodes.map(n => n.y), r = cv.getBoundingClientRect();
        // 30 px na gilid sa screen sa bawat panig (hindi sa world, para kasya rin kapag maliit ang zoom).
        const minX = Math.min(...xs), minY = Math.min(...ys), w = Math.max(...xs) + W - minX, h = Math.max(...graph.nodes.map(n => n.y + (box[n.id]?.h || 200))) - minY;
        view.z = Math.min(1.2, clampZ(Math.min((r.width - 60) / w, (r.height - 60) / h)));
        view.x = 30 - minX * view.z; view.y = 30 - minY * view.z; applyView();
    }
    $('fit').addEventListener('click', fit);
    // Snap at Map: naaalala ng browser.
    const remembered = (k, v) => { try { if (v === undefined) return localStorage.getItem(k); localStorage.setItem(k, v); } catch (e) { return null; } };
    $('snap').checked = remembered('chatbot.snap') !== '0';
    $('snap').addEventListener('change', () => remembered('chatbot.snap', $('snap').checked ? '1' : '0'));
    $('del-wire').addEventListener('click', () => { if (selWire === null) return; graph.edges.splice(selWire, 1); selWire = null; $('del-wire').classList.add('hidden'); render(); changed(); });
    document.addEventListener('keydown', ev => {
        if ((ev.key === 'Delete' || ev.key === 'Backspace') && selWire !== null && !$('form-box').contains(document.activeElement) && document.activeElement?.tagName !== 'INPUT') {
            graph.edges.splice(selWire, 1); selWire = null; $('del-wire').classList.add('hidden'); render(); changed();
        }
        if (ev.key === 'Escape' && !$('form-box').classList.contains('hidden')) closeForm();
        if (ev.key === 'Escape') { closePublish(); closeHistory(); }
        // Ctrl+Z, Ctrl+Shift+Z, Ctrl+Y; hindi sa loob ng field o ng bukas na kahon (doon ang sariling undo ng browser).
        const typing = ['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName);
        const boxOpen = ['form-box', 'pub-box', 'hist-box'].some(id => !$(id).classList.contains('hidden'));
        if ((ev.ctrlKey || ev.metaKey) && !ev.altKey && !typing && !boxOpen) {
            const k = ev.key.toLowerCase();
            if (k === 'z' && !ev.shiftKey) { ev.preventDefault(); undo(); }
            else if ((k === 'z' && ev.shiftKey) || k === 'y') { ev.preventDefault(); redo(); }
        }
    });

    // ---- auto-arrange: kaliwa pakanan ayon sa takbo mula sa Start; ang mga sanga ay patong-patong, walang nagsasapawan ----
    $('arrange').addEventListener('click', () => {
        const start = graph.nodes.find(n => n.type === 'start');
        if (!start) return;
        const byId = Object.fromEntries(graph.nodes.map(n => [n.id, n])), into = new Set(graph.edges.map(e => e.to));
        const out = n => graph.edges.filter(e => e.from === n.id && byId[e.to]).sort((a, b) => ports(n).indexOf(a.port) - ports(n).indexOf(b.port));
        const depth = {}, parent = {}, order = [];
        // Mula sa Start muna; saka ang mga step na walang pumapasok na wire, at ang natira (mga ikot na hiwalay sa Start).
        for (const root of [start, ...graph.nodes.filter(n => !into.has(n.id)), ...graph.nodes]) {
            if (root.id in depth) continue;
            depth[root.id] = 0; order.push(root.id);
            for (let i = order.length - 1; i < order.length; i++) {
                out(byId[order[i]]).forEach(e => { if (!(e.to in depth)) { depth[e.to] = depth[order[i]] + 1; parent[e.to] = order[i]; order.push(e.to); } });
            }
        }
        // Bawat hanay: ang step ay kapantay ng pinanggalingan nito kung may puwang, kung wala ay sa ilalim ng huli sa hanay.
        const COL = 20 * GRID, GAP = 2 * GRID, top = 3 * GRID, bottom = {};
        for (const id of order) {
            const n = byId[id], d = depth[id], want = parent[id] ? byId[parent[id]].y : top;
            n.x = top + d * COL;
            n.y = Math.ceil(Math.max(want, bottom[d] ?? top) / GRID) * GRID;
            bottom[d] = n.y + (box[id]?.h || 120) + GAP;
        }
        render(); fit(); changed();
    });

    // ---- minimap: ang buong flow at ang kasalukuyang tanaw; ang click ay lilipat doon ----
    const map = $('minimap');
    let mapQueued = false;
    function drawMap() { if (mapQueued) return; mapQueued = true; requestAnimationFrame(() => { mapQueued = false; paintMap(); }); }
    function mapFrame() {
        const vw = {x: -view.x / view.z, y: -view.y / view.z, w: cv.clientWidth / view.z, h: cv.clientHeight / view.z};
        let x0 = vw.x, y0 = vw.y, x1 = vw.x + vw.w, y1 = vw.y + vw.h;
        for (const n of graph.nodes) { x0 = Math.min(x0, n.x); y0 = Math.min(y0, n.y); x1 = Math.max(x1, n.x + W); y1 = Math.max(y1, n.y + (box[n.id]?.h || 60)); }
        const mw = map.clientWidth, mh = map.clientHeight, s = Math.min((mw - 8) / (x1 - x0), (mh - 8) / (y1 - y0));
        return {vw, mw, mh, s, ox: (mw - (x1 - x0) * s) / 2 - x0 * s, oy: (mh - (y1 - y0) * s) / 2 - y0 * s};
    }
    function paintMap() {
        if (map.classList.contains('hidden') || !map.clientWidth) return;
        const f = mapFrame(), dpr = window.devicePixelRatio || 1, g = map.getContext('2d');
        map.width = f.mw * dpr; map.height = f.mh * dpr; g.setTransform(dpr, 0, 0, dpr, 0, 0);
        for (const n of graph.nodes) {
            g.fillStyle = n.type === 'start' ? '#10b981' : '#94a3b8';
            g.fillRect(f.ox + n.x * f.s, f.oy + n.y * f.s, Math.max(2, W * f.s), Math.max(2, (box[n.id]?.h || 60) * f.s));
        }
        g.fillStyle = 'rgb(37 99 235 / .08)'; g.strokeStyle = '#2563eb'; g.lineWidth = 1.5;
        g.fillRect(f.ox + f.vw.x * f.s, f.oy + f.vw.y * f.s, f.vw.w * f.s, f.vw.h * f.s);
        g.strokeRect(f.ox + f.vw.x * f.s, f.oy + f.vw.y * f.s, f.vw.w * f.s, f.vw.h * f.s);
    }
    let mapDrag = null;
    const mapGo = ev => {
        const r = map.getBoundingClientRect(), f = mapDrag, wx = (ev.clientX - r.left - f.ox) / f.s, wy = (ev.clientY - r.top - f.oy) / f.s;
        view.x = cv.clientWidth / 2 - wx * view.z; view.y = cv.clientHeight / 2 - wy * view.z; applyView();
    };
    map.addEventListener('pointerdown', ev => { ev.stopPropagation(); map.setPointerCapture(ev.pointerId); mapDrag = mapFrame(); mapGo(ev); });
    map.addEventListener('pointermove', ev => { if (mapDrag) mapGo(ev); });
    map.addEventListener('pointerup', () => mapDrag = null);
    map.addEventListener('pointercancel', () => mapDrag = null);
    const showMap = on => { map.classList.toggle('hidden', !on); $('minimap-toggle').setAttribute('aria-pressed', String(on)); remembered('chatbot.minimap', on ? '1' : '0'); drawMap(); };
    $('minimap-toggle').addEventListener('click', () => showMap(map.classList.contains('hidden')));
    showMap(remembered('chatbot.minimap') !== '0');
    window.addEventListener('resize', drawMap);

    // ---- add a step ----
    const DEFAULTS = {
        condition: {rows: [{variable: 'last_input', rule: 'contains', value: ''}]},
        condition_set: {rows: [{variable: 'last_input', rule: 'contains', value: '', then: 'set', field: '', text: ''}]}, send: {items: [{type: 'text', value: ''}], wait: false, save_to: ''},
        set: {ops: [{op: 'set', field: '', value: '', separator: ', '}]}, ai: {model: 'gpt-4o-mini', system: '', user: OPEN + 'last_input' + CLOSE, history: 100, max_tokens: 250, save_to: '', send: false},
        clear_ai: {fields: []}, sheet: {sheet: '', tab: '', columns: []},
        encode_order: {date: '', page: '', name: '', phone: '', input: '', shop: '', extracted: '', price: '', also_sheet: false, sheet: '', tab: '', on_failure: 'sheet'},
        upload_macro: {date: '', page: '', name: '', phone: '', input: '', shop: '', extracted: '', price: '', ad_id: OPEN + 'ad_id' + CLOSE, mode: 'insert', if_not_found: 'insert', counts_order: true},
        encode_macro: {astra: true}, webhook: {destination: ''},
        get_row: {source: '', column: '', value: '', pick: 'newest', match: 'exact', save: [{column: '', field: ''}]}, insert_row: {source: '', values: [{column: '', value: ''}]},
        update_row: {source: '', column: '', value: '', pick: 'newest', match: 'exact', values: [{column: '', value: ''}], empty: 'skip'},
        upsert_row: {source: '', column: '', value: '', pick: 'newest', match: 'exact', values: [{column: '', value: ''}], empty: 'skip'}, sequence: {action: 'subscribe', sequence_id: 0}, end: {},
    };
    document.querySelectorAll('[data-add]').forEach(b => b.addEventListener('click', () => {
        const next = 1 + Math.max(0, ...graph.nodes.map(n => parseInt(n.id.slice(1), 10) || 0));
        const r = cv.getBoundingClientRect(), c = toWorld(r.left + r.width / 2, r.top + r.height / 3);
        const n = {id: 'n' + next, type: b.dataset.add, x: Math.round(c.x - W / 2), y: Math.round(c.y), config: b.dataset.add.startsWith('booking_') ? bookingDefaults(b.dataset.add) : JSON.parse(JSON.stringify(DEFAULTS[b.dataset.add]))};
        if (n.type === 'encode_order' || n.type === 'upload_macro') prefillEncode(n.config);
        if (n.type === 'condition_set') n.config.rows.forEach(r => r.id = ChatbotButtons.newId());
        graph.nodes.push(n); render(); changed(); openForm(n);
    }));

    // ---- the form of a step ----
    let editing = null;
    const input = (attrs, value) => { const i = el(attrs.tag || 'input', Object.assign({class: 'w-full rounded-md border border-slate-300 px-2 py-1 text-sm'}, attrs, {tag: null})); i.value = value ?? ''; i.addEventListener('focus', () => lastField = i); return i; };
    // Textarea na lumalaki ayon sa dami ng linya (2 hanggang 8).
    const grow = t => { const fit = () => t.rows = Math.min(8, Math.max(2, t.value.split('\n').length)); fit(); t.addEventListener('input', fit); return t; };
    const label = (text, control) => el('label', {class: 'block text-xs text-slate-600'}, [el('span', {class: 'mb-0.5 block', text}), control]);
    const listId = 'var-list';
    function rowsEditor(items, make, max, addText, drawn = () => {}) {
        const box = el('div', {class: 'space-y-2'});
        const draw = () => {
            box.replaceChildren(...items.map((it, i) => el('div', {class: 'rounded-md border border-slate-200 p-2'}, [make(it, i),
                el('button', {type: 'button', class: 'mt-1 text-xs text-red-700 hover:underline', text: 'Remove'})])));
            // Ang sariling Remove lang ng bawat row (hindi ang mga button sa loob ng row, hal. ang + Button ng Send message).
            box.querySelectorAll(':scope > div > button').forEach((b, i) => b.addEventListener('click', () => { items.splice(i, 1); draw(); }));
            if (items.length < max) {
                const add = el('button', {type: 'button', class: 'cb-btn cb-btn-sm', text: addText});
                add.addEventListener('click', () => { items.push(make.blank()); draw(); });
                box.append(add);
            }
            drawn();
        };
        draw();
        return box;
    }
    // Ang IF ng isang row: pareho sa Condition at sa Condition + Set field.
    const ifRow = r => el('div', {class: 'grid gap-2 sm:grid-cols-3'}, [
        label('Variable', bind(input({list: listId, maxlength: 100}, r.variable), v => r.variable = v)),
        label('Rule', bind(el('select', {class: 'w-full rounded-md border border-slate-300 px-2 py-1 text-sm'}, Object.entries(rules).map(([k, t]) => el('option', {value: k, text: t, selected: r.rule === k}))), v => r.rule = v)),
        label('Value (contains any of: one per line or comma)', bind(input({tag: 'textarea', rows: 2, maxlength: 2000}, r.value), v => r.value = v)),
    ]);
    function openForm(n) {
        editing = {n, c: JSON.parse(JSON.stringify(n.config || {}))};
        const c = editing.c, body = $('form-body');
        $('form-title').textContent = LABEL[n.type] + ' · ' + n.id;
        $('form-delete').classList.toggle('hidden', n.type === 'start');
        $('form-duplicate').classList.toggle('hidden', n.type === 'start');
        // Ang IF at THEN na magkatabi ay mas malapad; ang ibang step ay gaya ng dati.
        $('form-panel').classList.toggle('max-w-2xl', n.type !== 'condition_set');
        $('form-panel').classList.toggle('max-w-6xl', n.type === 'condition_set');
        body.replaceChildren();
        body.append(el('datalist', {id: listId}, variables.map(v => el('option', {value: v}))));
        if (n.type === 'start') body.append(el('p', {class: 'text-slate-600', text: 'Every chat that is not waiting for a reply starts here.'}));
        if (n.type === 'end') body.append(el('p', {class: 'text-slate-600', text: 'The run stops here.'}));
        if (n.type === 'condition') {
            const make = r => ifRow(r);
            make.blank = () => ({variable: 'last_input', rule: 'contains', value: ''});
            // Ang exit ay ayon sa puwesto ng row, kaya ang wire ay sumasama sa row mismo: ang object nito sa bukas na form, hindi ang
            // text o puwesto (spec 340). Ang bagong exit ng isang exit na nasa card, o null kapag tinanggal ang row. Hindi naise-save.
            const had = [...(c.rows = c.rows || [])];
            editing.exit = port => {
                const at = c.rows.indexOf(had.find((_, i) => port === 'row_' + (i + 1)));
                return port === 'no' ? port : at < 0 ? null : 'row_' + (at + 1);
            };
            body.append(el('p', {class: 'text-xs text-slate-500', text: 'The first row that matches wins; none matches → "no match".'}), rowsEditor(c.rows, make, 20, '+ Row'));
        }
        if (n.type === 'condition_set') {
            const head = text => el('div', {class: 'mb-1 text-xs font-semibold text-slate-600', text});
            const make = r => {
                const values = el('div', {class: 'grid gap-2'}, [
                    label('Customer field', bind(input({list: listId, maxlength: 100, placeholder: 'e.g. address question'}, r.field), v => r.field = v)),
                    label('Text (variables allowed)', bind(grow(input({tag: 'textarea', rows: 2, maxlength: 2000}, r.text)), v => r.text = v)),
                ]);
                const then = el('div');
                // Ang naisulat na field at text ay naiiwan sa row kapag lumipat sa sariling exit at bumalik.
                const paint = () => {
                    const exit = r.then === 'exit';
                    values.classList.toggle('hidden', exit);
                    then.className = 'min-w-0 space-y-2 rounded-md border p-2 ' + (exit ? 'border-green-200 bg-green-50' : 'border-blue-200 bg-blue-50');
                };
                const pick = el('select', {class: 'w-full rounded-md border border-slate-300 px-2 py-1 text-sm'},
                    [el('option', {value: 'set', text: 'Set field', selected: r.then !== 'exit'}), el('option', {value: 'exit', text: 'Go to its own exit', selected: r.then === 'exit'})]);
                then.append(label('Then', bind(pick, v => { r.then = v; paint(); })), values);
                paint();
                return el('div', {class: 'grid gap-2 lg:grid-cols-[minmax(0,1fr)_1.25rem_minmax(0,1fr)]'}, [
                    el('div', {class: 'min-w-0'}, [head('IF'), ifRow(r)]),
                    el('div', {class: 'hidden self-center text-center text-lg font-bold text-sky-600 lg:block', 'aria-hidden': 'true', text: '→'}),
                    el('div', {class: 'min-w-0'}, [head('THEN'), then]),
                ]);
            };
            make.blank = () => ({id: ChatbotButtons.newId(), variable: 'last_input', rule: 'contains', value: '', then: 'set', field: '', text: ''});
            body.append(el('p', {class: 'text-xs text-slate-500', text: 'The first row that matches wins. Every "Set field" row leaves through one shared exit: "field set". None matches → "no match".'}),
                rowsEditor(c.rows = c.rows || [], make, 20, '+ Row'));
        }
        if (n.type === 'send') {
            // Ang AI-output variable: ang save_to ng mga AI step; ang mensaheng may ganito ay sariling sagot ng AI ang naaalala nito.
            const aiOutputIn = text => { const outs = graph.nodes.filter(x => x.type === 'ai' && x.config?.save_to).map(x => x.config.save_to.toLowerCase().replace(/[\s_]+/g, ' ').trim()); return [...String(text || '').matchAll(/\{\{\s*([^{}]{1,100}?)\s*\}\}/g)].some(m => outs.includes(m[1].toLowerCase().replace(/[\s_]+/g, ' ').trim())); };
            // Ang mga button (Text lang) at quick reply (huling mensahe lang) ng isang mensahe: ChatbotButtons ang mga patakaran.
            const B = ChatbotButtons, textOnly = JSON.parse(ed.dataset.textOnlyPages || '[]');
            const waitBox = el('input', {type: 'checkbox', checked: !!c.wait});
            // Ang button ay hindi nagbubukas o nagsasara ng Wait (spec 338): ang form ay nagsasabi lang kung saan napupunta ang tap.
            const hint = text => el('p', {class: 'hidden text-xs text-slate-600', text});
            const offNote = hint('Wait is off: the flow goes on right away. ' + TAP_NOTE + ' It\'s the same in a sequence.');
            const onNote = hint('In a sequence, this step doesn\'t wait: a tap goes to the customer\'s main flow (their ad group\'s flow, if it has one), not to this step\'s exits.');
            const quickNote = hint('Quick replies can disappear when the next message arrives. If this step goes on right away, use buttons so the customer can still tap them.');
            const tapNotes = () => {
                const taps = ChatbotButtons.needsWait(c.items), quick = (c.items || []).some(it => (it.quick_replies || []).length);
                offNote.classList.toggle('hidden', !taps || !!c.wait);
                onNote.classList.toggle('hidden', !taps || !c.wait);
                quickNote.classList.toggle('hidden', !quick || !!c.wait);
            };
            // Habang nagta-type, ang mga paalala at limit lang ang binabago (refresh), hindi ang mga control. Kapag umalis sa field
            // dahil pinindot ang isang control, walang napapalitan o gumagalaw sa pagitan ng pagpindot at pagbitaw (spec 338).
            const tapRow = (it, key, t, refresh, removed) => {
                const follows = () => !t.payload || t.payload === B.payloadFor(t.title);
                let follow = follows(); // ang payload ay sumusunod sa title hanggang baguhin
                const title = input({placeholder: key === 'buttons' ? 'e.g. Yes' : 'e.g. Medium', 'aria-label': key === 'buttons' ? 'Button title' : 'Quick reply title'}, t.title);
                const payload = input({maxlength: 1000, 'aria-label': 'Payload'}, t.payload);
                const url = input({type: 'url', maxlength: 2000, placeholder: 'https://…', 'aria-label': 'Link (https://)'}, t.url);
                title.addEventListener('input', () => {
                    const v = B.clampTitle(title.value);
                    if (v !== title.value) title.value = v; // hanggang 20 letra (ang emoji ay isa)
                    t.title = v;
                    if (follow && t.type !== 'web_url') payload.value = t.payload = B.payloadFor(v);
                });
                payload.addEventListener('input', () => { t.payload = payload.value; follow = false; });
                url.addEventListener('input', () => { t.url = url.value; });
                [title, payload, url].forEach(f => f.addEventListener('input', refresh)); // ang mga paalala ay binabasa ulit
                [title, payload].forEach(f => f.addEventListener('change', () => { follow = follows(); })); // walang binabago sa page
                const cell = (text, control) => el('div', {class: 'w-full min-w-0 sm:w-40'}, label(text, control));
                const parts = [cell(key === 'buttons' ? 'Button title' : 'Quick reply title', title)];
                const valueCell = () => t.type === 'web_url' ? cell('Link (https://)', url) : cell('Payload', payload);
                let value = valueCell();
                if (key === 'buttons') {
                    const type = el('select', {class: 'w-full rounded-md border border-slate-300 px-2 py-1 text-sm', 'aria-label': 'Button type'},
                        [el('option', {value: 'postback', text: 'Postback (sends a tap)', selected: t.type !== 'web_url'}), el('option', {value: 'web_url', text: 'Link (opens a page)', selected: t.type === 'web_url'})]);
                    type.addEventListener('change', () => {
                        t.type = type.value;
                        if (t.type === 'web_url') { delete t.payload; t.url = t.url || ''; } else { delete t.url; t.payload = t.payload || B.payloadFor(t.title); }
                        payload.value = t.payload ?? ''; url.value = t.url ?? ''; follow = follows();
                        // Ang field lang ang pinapalitan: ang listahan (at ang focus nito) ay naiiwan.
                        const next = valueCell();
                        value.replaceWith(next); value = next;
                        refresh();
                    });
                    parts.push(cell('Type', type));
                }
                parts.push(value);
                const remove = el('button', {type: 'button', class: 'text-xs text-red-700 hover:underline', text: key === 'buttons' ? 'Remove button' : 'Remove quick reply'});
                remove.addEventListener('click', () => {
                    const at = (it[key] || []).indexOf(t);
                    if (at < 0) return; // naalis na ito
                    it[key].splice(at, 1); if (!it[key].length) delete it[key];
                    removed();
                });
                return el('div', {class: 'flex flex-wrap items-end gap-2 min-w-0'}, [...parts, remove]);
            };
            const taps = (it, i) => {
                const box = el('div', {class: 'min-w-0 space-y-1 sm:col-span-2', role: 'group', 'aria-label': 'Buttons and quick replies', tabindex: '-1'});
                const addB = el('button', {type: 'button', class: 'cb-btn cb-btn-sm', text: '+ Button'});
                const addQ = el('button', {type: 'button', class: 'cb-btn cb-btn-sm', text: '+ Quick reply'});
                const info = el('div', {class: 'space-y-1'});
                // Ang mga limit at paalala ngayon, sa parehong mga button.
                const refresh = () => {
                    const cb = B.canAddButton(it), cq = B.canAddQuick(c.items, i), any = (it.buttons || []).length + (it.quick_replies || []).length;
                    addB.disabled = !cb.ok; addB.title = cb.why || ''; addB.classList.toggle('hidden', it.type === 'image');
                    addQ.disabled = !cq.ok; addQ.title = cq.why || '';
                    const notes = B.notes(c.items, i).map(t => el('p', {class: 'text-xs text-red-700', text: t}));
                    const why = [cb, cq].filter(x => !x.ok && x.why && !(it.type === 'image' && x === cb)).map(x => el('p', {class: 'text-xs text-slate-500', text: x.why}));
                    const warn = any && textOnly.length ? el('p', {class: 'text-xs text-amber-700', text: 'Botcake pages get the text only (no buttons or quick replies): ' + textOnly.join(', ')}) : null;
                    info.replaceChildren(...[...(any || it.type === 'image' ? [] : why), ...notes, warn].filter(Boolean));
                    info.classList.toggle('hidden', !info.firstElementChild);
                    tapNotes();
                };
                const bar = el('div', {class: 'flex flex-wrap gap-2'}, [addB, addQ]);
                // Pagkatapos ng Remove, ang focus ay nasa grupo: ang Enter na nakadiin pa ay walang napipindot o naisusulat.
                const removed = () => { draw(); box.focus({preventScroll: true}); };
                const draw = () => {
                    const rows = [...(it.buttons || []).map(b => tapRow(it, 'buttons', b, refresh, removed)), ...(it.quick_replies || []).map(q => tapRow(it, 'quick_replies', q, refresh, removed))];
                    box.replaceChildren(...rows, bar, info);
                    refresh();
                    return rows;
                };
                // Ang limit ay sinusuri ulit sa mismong click; ang focus ay sa title ng bago.
                const add = (can, push) => {
                    if (!can().ok) return refresh();
                    push();
                    draw().pop().querySelector('input').focus();
                };
                addB.addEventListener('click', () => add(() => B.canAddButton(it), () => (it.buttons = it.buttons || []).push({title: '', type: 'postback', payload: '', id: B.newId()})));
                addQ.addEventListener('click', () => add(() => B.canAddQuick(c.items, i), () => (it.quick_replies = it.quick_replies || []).push({title: '', payload: '', id: B.newId()})));
                box.draw = draw;
                box.refresh = refresh;
                draw();
                return box;
            };
            const make = (it, i) => {
                const note = el('p', {class: 'text-xs text-slate-500 sm:col-span-2', text: 'The AI remembers only its own answer here'});
                const box = el('label', {class: 'flex items-center gap-2 text-xs text-slate-600 sm:col-span-2'}, [bind(el('input', {type: 'checkbox', checked: it.ai === true}), v => { if (v) it.ai = true; else delete it.ai; }, true), 'Show this message to the AI']);
                const sync = () => { const own = aiOutputIn(it.value); note.classList.toggle('hidden', !own); box.classList.toggle('hidden', own); };
                sync();
                const tapsBox = taps(it, i), typeNote = el('p', {class: 'text-xs text-amber-700 sm:col-span-2'});
                const text = input({tag: 'textarea', rows: 3, maxlength: 2000}, it.value);
                return el('div', {class: 'grid gap-2 sm:grid-cols-[8rem_1fr]'}, [
                    label('Type', bind(el('select', {class: 'w-full rounded-md border border-slate-300 px-2 py-1 text-sm'}, [el('option', {value: 'text', text: 'Text', selected: it.type !== 'image'}), el('option', {value: 'image', text: 'Image link', selected: it.type === 'image'})]), v => { if (v === (it.type === 'image' ? 'image' : 'text')) return; typeNote.textContent = B.setType(it, v); tapsBox.draw(); })), // isang beses bawat pili (input at change)
                    // Ang text na may button ay hanggang 640 letra sa Messenger.
                    label('Text or image link (variables allowed)', bind(text, v => { const w = B.clampText(it, v); if (w !== v) text.value = w; it.value = w; sync(); tapsBox.refresh(); })),
                    note, box, typeNote, tapsBox,
                ]);
            };
            make.blank = () => ({type: 'text', value: ''});
            body.append(rowsEditor(c.items = c.items || [], make, 10, '+ Message', tapNotes));
            body.append(el('label', {class: 'flex items-center gap-2 text-sm'}, [bind(waitBox, v => { c.wait = v; tapNotes(); }, true), 'Wait for the reply (exits on "reply")']), offNote, onNote, quickNote);
            // Skip: walang sagot sa takdang oras → "skipped". Hanggang 23 oras (ang padala ay nasa 24 oras ng Messenger pa).
            const skip = c.skip_after || {amount: '', unit: 'hours'};
            const amount = input({type: 'number', min: 1, max: skip.unit === 'hours' ? 23 : 1380, placeholder: 'never', 'aria-label': 'Skip after', class: 'w-24 rounded-md border border-slate-300 px-2 py-1 text-sm'}, skip.amount);
            const unit = el('select', {class: 'rounded-md border border-slate-300 px-2 py-1 text-sm', 'aria-label': 'Unit'}, [el('option', {value: 'minutes', text: 'minutes', selected: skip.unit === 'minutes'}), el('option', {value: 'hours', text: 'hours', selected: skip.unit !== 'minutes'})]);
            const setSkip = () => { amount.max = unit.value === 'hours' ? 23 : 1380; c.skip_after = parseInt(amount.value, 10) >= 1 ? {amount: parseInt(amount.value, 10), unit: unit.value} : null; };
            amount.addEventListener('input', setSkip); unit.addEventListener('change', setSkip);
            body.append(el('div', {class: 'text-sm'}, [el('div', {class: 'flex flex-wrap items-center gap-2'}, [el('span', {text: 'Skip if no reply after'}), amount, unit]),
                el('p', {class: 'mt-0.5 text-xs text-slate-500', text: 'Only with "Wait for the reply". Empty = wait forever. Up to 23 hours; then it exits on "skipped".'})]));
            body.append(label('Save the reply into the customer field', bind(input({list: listId, maxlength: 100, placeholder: 'e.g. FORM REPLY'}, c.save_to), v => c.save_to = v)));
        }
        if (n.type === 'set') {
            const make = o => el('div', {class: 'grid gap-2 sm:grid-cols-[8rem_1fr_1fr_5rem]'}, [
                label('Do', bind(el('select', {class: 'w-full rounded-md border border-slate-300 px-2 py-1 text-sm'}, [['set', 'Set'], ['append', 'Append'], ['clear', 'Clear'], ['clear_all', 'Clear all fields']].map(([k, t]) => el('option', {value: k, text: t, selected: o.op === k}))), v => o.op = v)),
                label('Customer field', bind(input({list: listId, maxlength: 100}, o.field), v => o.field = v)),
                label('Value', bind(grow(input({tag: 'textarea', rows: 2, maxlength: 2000}, o.value)), v => o.value = v)),
                label('Separator', bind(input({maxlength: 10}, o.separator ?? ', '), v => o.separator = v)),
            ]);
            make.blank = () => ({op: 'set', field: '', value: '', separator: ', '});
            body.append(rowsEditor(c.ops = c.ops || [], make, 20, '+ Operation'));
        }
        if (n.type === 'ai') {
            body.append(el('p', {class: 'rounded-md bg-amber-50 px-2 py-1 text-xs text-amber-900', text: 'Calls OpenAI with the server\'s key (also in Test).'}));
            body.append(label('Model', bind(input({maxlength: 60}, c.model || 'gpt-4o-mini'), v => c.model = v)));
            body.append(label('System prompt (e.g. ' + OPEN + 'Prompt 1' + CLOSE + ')', bind(input({tag: 'textarea', rows: 4, maxlength: 10000}, c.system), v => c.system = v)));
            body.append(label('User message', bind(input({tag: 'textarea', rows: 2, maxlength: 10000}, c.user || OPEN + 'last_input' + CLOSE), v => c.user = v)));
            body.append(el('div', {class: 'grid gap-2 sm:grid-cols-3'}, [
                label('Remember the last N messages of this customer on this page (0 = off, max 100)', bind(input({type: 'number', min: 0, max: 100}, c.history ?? 0), v => c.history = parseInt(v, 10) || 0)),
                label('Max tokens', bind(input({type: 'number', min: 1, max: 4000}, c.max_tokens ?? 250), v => c.max_tokens = parseInt(v, 10) || 250)),
                label('Save the answer into', bind(input({list: listId, maxlength: 100, placeholder: 'e.g. GPT INPUT'}, c.save_to), v => c.save_to = v)),
            ]));
            body.append(el('label', {class: 'flex items-center gap-2 text-sm'}, [bind(el('input', {type: 'checkbox', checked: !!c.send}), v => c.send = v, true), 'Send the answer to the customer']));
        }
        if (n.type === 'clear_ai') {
            body.append(el('p', {class: 'text-slate-600', text: 'The AI forgets this customer\'s conversation so far: AI steps and ' + OPEN + 'ALL USER INPUT' + CLOSE + ' only see messages after this step. Nothing is deleted from the Inbox or Chats.'}));
            const make = (f, i) => label('Customer field', bind(input({list: listId, maxlength: 100, placeholder: 'e.g. GPT INPUT'}, f), v => c.fields[i] = v));
            make.blank = () => '';
            body.append(el('p', {class: 'text-xs text-slate-500', text: 'Also clear these fields (optional):'}), rowsEditor(c.fields = c.fields || [], make, 20, '+ Field'));
        }
        if (n.type === 'sheet') sheetForm(c, body);
        if (n.type === 'encode_order') encodeForm(c, body);
        if (n.type === 'upload_macro') uploadForm(c, body);
        if (n.type === 'encode_macro') encodeMacroForm(c, body);
        if (n.type === 'webhook') webhookForm(c, body);
        if (['get_row', 'insert_row', 'update_row', 'upsert_row'].includes(n.type)) tableForm(n, c, body);
        if (n.type.startsWith('booking_')) bookingForm(n, c, body);
        if (n.type === 'sequence') {
            const pick = el('select', {class: 'w-full rounded-md border border-slate-300 px-2 py-1 text-sm'});
            const fill = () => {
                const opts = (c.action === 'unsubscribe' ? [[0, 'All sequences']] : [[0, '— Pick a sequence —']]).concat(sequences.map(s => [s.id, s.name]));
                pick.replaceChildren(...opts.map(([id, t]) => el('option', {value: id, text: t, selected: id === c.sequence_id})));
            };
            fill();
            body.append(label('Do', bind(el('select', {class: 'w-full rounded-md border border-slate-300 px-2 py-1 text-sm'},
                [['subscribe', 'Subscribe to a sequence'], ['unsubscribe', 'Unsubscribe']].map(([k, t]) => el('option', {value: k, text: t, selected: c.action === k}))), v => { c.action = v; fill(); })));
            body.append(label('Sequence', bind(pick, v => c.sequence_id = parseInt(v, 10) || 0)));
            body.append(el('p', {class: 'text-xs text-slate-500', text: 'Subscribing while the customer is already in it does nothing; after an unsubscribe it starts again from step 1. Sequences are made in Chatbot → Sequences.'}));
        }
        // Results: ang order ay binibilang kapag dumaan ang takbo sa step na ito (isa kada customer kada 24 oras).
        if (['send', 'set', 'sheet', 'encode_order', 'upload_macro'].includes(n.type)) {
            body.append(el('div', {class: 'border-t border-slate-200 pt-2 text-sm'}, [
                el('label', {class: 'flex items-center gap-2'}, [bind(el('input', {type: 'checkbox', checked: !!c.counts_order}), v => c.counts_order = v, true), 'Counts as an order']),
                el('p', {class: 'mt-0.5 text-xs text-slate-500', text: 'When a customer passes this step, Chatbot → Results counts one order (once per customer per 24 hours).'})]));
        }
        $('vars-search').value = '';
        drawVars();
        $('form-box').classList.remove('hidden');
        body.querySelector('input, textarea, select')?.focus();
    }
    // ---- ang listahan ng variable: System, Botfields, Customer fields; may kulay at tooltip kung saan galing, "!" kapag
    // nasa dalawang grupo ang pangalan, at ang Seq / Seq Img ay nakatiklop sa "Sequences" ----
    const VAR_GROUPS = [
        ['system', 'System', 'bg-slate-100 text-slate-700 hover:bg-slate-200'],
        ['botfield', 'Botfields · per page', 'bg-purple-100 text-purple-800 hover:bg-purple-200'],
        ['customer', 'Customer fields · per customer', 'bg-teal-100 text-teal-800 hover:bg-teal-200'],
        ['order', 'Order · latest order row', 'bg-cyan-100 text-cyan-900 hover:bg-cyan-200'],
    ];
    const SEQ_VAR = /^Seq (Img )?\d+$/;
    let seqOpen = false;
    function putVar(v) {
        if (!lastField) return;
        const s = lastField.selectionStart ?? lastField.value.length;
        lastField.value = lastField.value.slice(0, s) + OPEN + v + CLOSE + lastField.value.slice(s); lastField.dispatchEvent(new Event('input')); lastField.focus();
    }
    function drawVars() {
        const q = $('vars-search').value.trim().toLowerCase();
        const chip = (v, cls) => {
            const b = el('button', {type: 'button', class: 'rounded px-1.5 py-0.5 font-mono text-[11px] ' + cls, title: v.tip, 'data-var': v.name},
                [OPEN + v.name + CLOSE, v.also.length ? el('span', {class: 'ml-0.5 font-sans font-bold text-amber-600', text: '!'}) : null]);
            b.addEventListener('click', () => putVar(v.name));
            return b;
        };
        const boxes = VAR_GROUPS.map(([g, title, cls]) => {
            const list = variableGroups.filter(v => v.group === g && (!q || v.name.toLowerCase().includes(q)));
            if (!list.length) return null;
            // Habang naghahanap, kita agad ang tugmang Seq; kung hindi, nakatiklop hanggang i-click.
            const seq = q ? [] : list.filter(v => g === 'botfield' && SEQ_VAR.test(v.name));
            const row = el('div', {class: 'flex flex-wrap gap-1'}, list.filter(v => !seq.includes(v)).map(v => chip(v, cls)));
            if (seq.length) {
                const t = el('button', {type: 'button', 'data-seq-toggle': true, 'aria-expanded': String(seqOpen), class: 'rounded border border-purple-200 px-1.5 py-0.5 text-[11px] text-purple-800 hover:bg-purple-50',
                    text: (seqOpen ? '▾ ' : '▸ ') + 'Sequences (' + seq.length + ')'});
                t.addEventListener('click', () => { seqOpen = !seqOpen; drawVars(); $('vars').querySelector('[data-seq-toggle]')?.focus(); });
                row.append(t, ...(seqOpen ? seq.map(v => chip(v, cls)) : []));
            }
            return el('div', {}, [el('div', {class: 'mb-0.5 text-[11px] font-semibold uppercase tracking-wide text-slate-500', text: title + ' (' + list.length + ')'}), row]);
        }).filter(Boolean);
        $('vars').replaceChildren(...(boxes.length ? boxes : [el('p', {class: 'text-xs text-slate-500', text: 'No variable matches.'})]));
    }
    $('vars-search').addEventListener('input', drawVars);
    // ---- the Google Sheet step: ang pangalan, ang mga tab, ang row 1 bilang header, at ang preview ng row ----
    // Ang naka-save ay ang dati pa ring listahan ng columns (A, B, C …; blangko = walang laman ang cell).
    const MAX_COLUMNS = parseInt(ed.dataset.maxColumns, 10) || 50;
    const colLetter = i => { let s = ''; for (let k = i + 1; k > 0; k = Math.floor((k - 1) / 26)) s = String.fromCharCode(65 + (k - 1) % 26) + s; return s; };
    let customers = null; // isang basa kada bukas ng editor
    function sheetForm(c, body) {
        c.columns = Array.isArray(c.columns) ? c.columns : [];
        let info = null, headers = [], extra = 0, cells = null, timer = null, seq = 0;
        const box = el('div', {class: 'space-y-1'}), note = el('div', {class: 'text-xs', 'aria-live': 'polite'});
        const link = bind(input({maxlength: 300, placeholder: 'https://docs.google.com/spreadsheets/d/…'}, c.sheet), v => { c.sheet = v; clearTimeout(timer); timer = setTimeout(() => load(false), 600); });
        const refresh = el('button', {type: 'button', class: 'cb-btn cb-btn-sm', text: 'Refresh', title: 'Read the sheet again (skips the 5-minute cache)'});
        refresh.addEventListener('click', () => load(true));
        const tabBox = el('div'), table = el('div'), preview = el('div', {class: 'flex flex-wrap items-center gap-2'});
        box.append(label('Spreadsheet link or ID', el('div', {class: 'flex gap-2'}, [link, refresh])), note);
        body.append(box, tabBox, table, preview);

        async function load(fresh) {
            clearTimeout(timer);
            const mine = ++seq;
            if (!(c.sheet || '').trim()) { info = null; headers = []; note.replaceChildren(); drawTab(); drawTable(); return; }
            note.className = 'text-xs text-slate-500'; note.textContent = 'Reading the sheet…';
            const q = new URLSearchParams({sheet: c.sheet, tab: c.tab || ''});
            if (fresh) q.set('refresh', '1');
            const r = await fetch(ed.dataset.sheetUrl + '?' + q, {headers: {'Accept': 'application/json'}}).then(async r => ({ok: r.ok, data: await r.json().catch(() => ({}))})).catch(() => ({ok: false, data: {}}));
            if (mine !== seq || !editing || editing.c !== c) return; // may mas bagong basa, o sarado na ang form
            if (r.ok) {
                info = r.data; headers = r.data.tab ? r.data.tab.headers : [];
                note.className = 'text-xs text-slate-700';
                note.replaceChildren(el('span', {class: 'text-slate-500', text: 'Spreadsheet: '}), el('b', {class: 'break-words', text: info.title || '(no name)'}));
            } else {
                info = null; headers = [];
                note.className = 'text-xs';
                note.replaceChildren(r.data.share ? shareBox(r.data.email) : el('span', {class: 'text-red-700', text: r.data.error || 'Could not read the sheet.'}));
            }
            drawTab(); drawTable();
        }
        function shareBox(email) {
            const copy = el('button', {type: 'button', class: 'cb-btn cb-btn-sm', text: 'Copy email'});
            const again = el('button', {type: 'button', class: 'cb-btn cb-btn-sm', text: 'Check again'});
            const mail = el('b', {class: 'break-all font-mono text-[11px]', text: email});
            copy.addEventListener('click', () => {
                const done = () => { copy.textContent = 'Copied'; setTimeout(() => copy.textContent = 'Copy email', 1500); };
                const fallback = () => { getSelection().selectAllChildren(mail); document.execCommand('copy'); done(); }; // http: walang navigator.clipboard
                if (navigator.clipboard) navigator.clipboard.writeText(email).then(done, fallback); else fallback();
            });
            again.addEventListener('click', () => load(true));
            return el('div', {class: 'space-y-1 rounded-md border border-amber-300 bg-amber-50 p-2 text-amber-900', role: 'alert'}, [
                el('div', {}, ['Google won\'t open this sheet. Share this sheet with ', mail, ' as Editor (Share → paste the email → Editor), then press Check again.']),
                el('div', {class: 'flex flex-wrap items-center gap-2'}, [copy, again]),
            ]);
        }
        function drawTab() {
            if (!info) {
                tabBox.replaceChildren(label('Tab', bind(input({maxlength: 100, placeholder: 'Sheet1'}, c.tab), v => c.tab = v)));
                return;
            }
            // Gaya ng takbo at ng server, ang tab ay tinatanggalan ng espasyo sa dulo bago hanapin.
            const tab = (c.tab || '').trim(), names = info.tabs.map(t => t.title), missing = !!tab && !names.includes(tab);
            const opts = (tab ? [] : [['', '— Pick a tab —']]).concat(missing ? [[tab, tab + ' (missing)']] : [], names.map(t => [t, t]));
            const sel = el('select', {class: 'w-full rounded-md border px-2 py-1 text-sm ' + (missing ? 'border-red-400 text-red-700' : 'border-slate-300')},
                opts.map(([v, t]) => el('option', {value: v, text: t, selected: v === tab})));
            sel.addEventListener('change', () => { c.tab = sel.value; cells = null; load(false); }); // change lang: isang basa kada pili
            tabBox.replaceChildren(...[label('Tab', sel), missing ? el('p', {class: 'mt-0.5 text-xs text-red-700', text: 'The tab "' + tab + '" is missing from this sheet. Pick another tab.'}) : null].filter(Boolean));
        }
        function drawTable() {
            const rows = Math.min(MAX_COLUMNS, Math.max(headers.length, c.columns.length, 1) + extra);
            const th = (t, cls = '') => el('th', {class: 'px-1 py-1 text-left font-medium ' + cls, text: t});
            const head = el('tr', {class: 'text-xs text-slate-500'}, [th('', 'w-8'), th('Header (row 1)', 'w-[30%]'), th('Template'), cells ? th('Preview', 'w-[30%]') : null]);
            const trs = [];
            for (let i = 0; i < rows; i++) {
                const tpl = bind(input({maxlength: 2000, 'aria-label': 'Column ' + colLetter(i) + ' template'}, c.columns[i]), v => { while (c.columns.length < i) c.columns.push(''); c.columns[i] = v; });
                trs.push(el('tr', {class: 'border-t border-slate-100 align-top'}, [
                    el('td', {class: 'px-1 py-1.5 font-mono text-xs text-slate-500', text: colLetter(i)}),
                    el('td', {class: 'break-words px-1 py-1.5 text-xs ' + (headers[i] ? 'text-slate-800' : 'text-slate-400'), text: headers[i] || '—'}),
                    el('td', {class: 'px-1 py-1'}, tpl),
                    cells ? el('td', {class: 'break-words px-1 py-1.5 font-mono text-[11px] text-slate-700', text: cells[i] ?? ''}) : null,
                ]));
            }
            const add = rows < MAX_COLUMNS ? el('button', {type: 'button', class: 'cb-btn cb-btn-sm mt-1', text: '+ Column'}) : null;
            add?.addEventListener('click', () => { extra++; drawTable(); });
            table.replaceChildren(...[el('div', {class: 'mb-0.5 text-xs text-slate-600', text: 'Columns: the template of each column (A, B, C …). A cell with a variable is never a formula; empty = the cell stays empty.'}),
                el('table', {class: 'w-full table-fixed text-sm'}, [el('thead', {}, head), el('tbody', {}, trs)]), add,
                headers.length > MAX_COLUMNS ? el('p', {class: 'text-xs text-slate-500', text: 'This tab has ' + headers.length + ' headers; a step writes at most ' + MAX_COLUMNS + ' columns (A to ' + colLetter(MAX_COLUMNS - 1) + ').'}) : null].filter(Boolean));
        }
        function drawPreview() {
            const btn = el('button', {type: 'button', class: 'cb-btn cb-btn-sm', text: 'Preview row', disabled: !customers || !customers.length});
            const pick = el('select', {class: 'w-full rounded-md border border-slate-300 px-2 py-1 text-sm sm:w-auto sm:min-w-0 sm:flex-1', 'aria-label': 'Customer for the preview'},
                (customers || []).map(x => el('option', {value: x.chat_id, text: x.label})));
            const msg = el('span', {class: 'text-xs text-slate-500', 'aria-live': 'polite', text: customers === null ? 'Loading customers…' : (customers.length ? 'Preview only: nothing is written.' : 'No chats yet on the pages that use this flow.')});
            btn.addEventListener('click', async () => {
                msg.textContent = 'Filling…';
                const r = await send(ed.dataset.sheetPreviewUrl, 'POST', {chat_id: parseInt(pick.value, 10), columns: c.columns}).catch(() => ({ok: false, data: {}}));
                if (!editing || editing.c !== c) return;
                if (!r.ok) { msg.textContent = r.data.error || 'Could not make the preview.'; return; }
                cells = r.data.cells; msg.textContent = 'Preview only: nothing is written.'; drawTable();
            });
            preview.replaceChildren(...[customers && customers.length ? pick : null, btn, msg].filter(Boolean));
        }
        drawTab(); drawTable(); drawPreview(); load(false);
        if (customers === null) fetch(ed.dataset.sheetCustomersUrl, {headers: {'Accept': 'application/json'}}).then(r => r.ok ? r.json() : {customers: []})
            .then(d => { customers = d.customers || []; if (editing && editing.c === c) drawPreview(); }).catch(() => { customers = []; });
    }
    // ---- the Encode order step: ang mga cell A..H ng order (parehong variable chips ng Sheet step), ang kasabay na sulat sa sheet at ang gagawin kapag pumalya ----
    const ENCODE_FIELDS = [['date', 'Date (A)'], ['page', 'Page (B)'], ['name', 'Name: FB name (C)'], ['phone', 'Phone (D)'], ['input', 'All user input (E)'],
        ['shop', 'Shop details (F)'], ['extracted', 'Extracted details (G)'], ['price', 'Price (H)']];
    const SHEET_OK = s => /^[a-zA-Z0-9_-]{20,}$/.test((s || '').trim()) || /\/spreadsheets\/d\/[a-zA-Z0-9_-]{20,}/.test(s || '');
    // Ang bagong step ay may laman na ang mga variable ng Sheet step ng "All Orders" ng flow na ito (A..H), kung may ganoon; kung wala, blangko.
    function prefillEncode(c) {
        const s = graph.nodes.find(x => x.type === 'sheet' && ((x.config || {}).tab || '').trim().toLowerCase() === 'all orders');
        if (!s) return;
        const cols = Array.isArray(s.config.columns) ? s.config.columns : [];
        ENCODE_FIELDS.forEach(([k], i) => c[k] = cols[i] || '');
        c.sheet = s.config.sheet || ''; c.tab = s.config.tab || '';
        if (s.config.counts_order) c.counts_order = true; // Results ay patuloy na nagbibilang kapag ito ang pumalit sa Sheet step
    }
    function encodeForm(c, body) {
        body.append(el('p', {class: 'rounded-md bg-cyan-50 px-2 py-1 text-xs text-cyan-900', text: 'Encodes and checks the order in Likha and saves it to the orders (macro output). Replaces the Google Sheet step.'}));
        body.append(el('p', {class: 'text-xs text-slate-500', text: 'The order (A to H of the row the Google Sheet step would write). The flow goes on at once; the encode runs in the background.'}));
        body.append(el('div', {class: 'grid gap-2 sm:grid-cols-2'}, ENCODE_FIELDS.map(([k, t]) => label(t, bind(grow(input({tag: 'textarea', rows: 2, maxlength: 2000}, c[k])), v => c[k] = v)))));
        const m = JSON.parse(ed.dataset.encodeModels || '{}');
        body.append(el('div', {class: 'rounded-md border border-slate-200 px-2 py-1 text-xs text-slate-600'}, [
            el('div', {text: 'Models in use (read only): extract ' + (m.extract || '?') + ', checker ' + (m.checker || '?')}),
            el('div', {}, ['Set in app_settings (order_encode_model_extract, order_encode_model_checker). Watch the results on ', el('a', {href: ed.dataset.encodeUrl, class: 'text-blue-700 underline', target: '_blank', rel: 'noopener', text: 'Order encode'}), '.'])]));
        const sheetBox = el('div', {class: 'space-y-1'}), hint = el('p', {class: 'text-xs text-red-700', role: 'alert'});
        const need = () => c.on_failure !== 'continue' || !!c.also_sheet;
        const drawHint = () => { hint.textContent = need() && !SHEET_OK(c.sheet) ? 'A Google Sheet link is needed here, or the flow cannot be published. Pick "Continue without saving" and leave "Also write" off to go without a sheet.' : ''; };
        const drawSheet = () => {
            sheetBox.replaceChildren(...(need() ? [
                label('Google Sheet link or ID', bind(input({maxlength: 300, placeholder: 'https://docs.google.com/spreadsheets/d/…'}, c.sheet), v => { c.sheet = v; drawHint(); })),
                label('Tab', bind(input({maxlength: 100, placeholder: 'All Orders'}, c.tab), v => c.tab = v)),
            ] : []));
            drawHint();
        };
        body.append(el('label', {class: 'flex items-center gap-2 text-sm'}, [bind(el('input', {type: 'checkbox', checked: !!c.also_sheet}), v => { c.also_sheet = v; drawSheet(); }, true), 'Also write to Google Sheet (while changing over)']));
        body.append(label('If the encode fails', bind(el('select', {class: 'w-full rounded-md border border-slate-300 px-2 py-1 text-sm'},
            [['sheet', 'Write to Google Sheet instead'], ['continue', 'Continue without saving (shows a warning)']].map(([k, t]) => el('option', {value: k, text: t, selected: (c.on_failure || 'sheet') === k}))), v => { c.on_failure = v; drawSheet(); })));
        body.append(sheetBox, hint);
        drawSheet();
    }
    const pickOne = (opts, cur) => el('select', {class: 'w-full rounded-md border border-slate-300 px-2 py-1 text-sm'}, opts.map(([k, t]) => el('option', {value: k, text: t, selected: cur === k})));
    // ---- Upload to macro: ang hilaw na order row (Insert o Update), parehong mga cell A..H ng Encode order ----
    function uploadForm(c, body) {
        body.append(el('p', {class: 'rounded-md bg-cyan-50 px-2 py-1 text-xs text-cyan-900', text: 'Saves the order to the orders (macro output) right away, without encoding it. Put an Encode order step after it.'}));
        const notFound = label('If there is no open row', bind(pickOne([['insert', 'Insert a new row'], ['skip', 'Skip (go on with next)']], c.if_not_found || 'insert'), v => c.if_not_found = v));
        const drawNotFound = () => notFound.classList.toggle('hidden', c.mode !== 'update');
        body.append(label('Mode', bind(pickOne([['insert', 'Insert: always a new row'], ['update', 'Update: the open row of the customer (no status yet, last 24 hours)']], c.mode || 'insert'), v => { c.mode = v; drawNotFound(); })));
        body.append(notFound, el('p', {class: 'text-xs text-slate-500', text: 'Update adds the new messages of this order to the open row. A PROCEED or waybill row is never changed, and staff edits are kept.'}));
        drawNotFound();
        // Ang lumang step na walang ad_id key ay ang ad_id variable ang gamit (FlowEngine); ang binura ay walang ad id.
        const ad = label('Ad ID (I)', bind(grow(input({tag: 'textarea', rows: 2, maxlength: 2000}, 'ad_id' in c ? c.ad_id : OPEN + 'ad_id' + CLOSE)), v => c.ad_id = v));
        body.append(el('div', {class: 'grid gap-2 sm:grid-cols-2'}, ENCODE_FIELDS.map(([k, t]) => label(t, bind(grow(input({tag: 'textarea', rows: 2, maxlength: 2000}, c[k])), v => c[k] = v))).concat([ad])));
        body.append(el('p', {class: 'text-xs text-slate-500', text: 'Ad ID: the ad that brought the customer (' + OPEN + 'ad_id' + CLOSE + '). Saved only when it is digits; on Update only when the row has none. Leave it empty to save no ad id.'}));
    }
    // ---- Encode order: ine-queue ang encode ng order row sa background; ang resulta ay binabasa sa order_* variables. Kapag
    // naka-on ang "Wait for the result" (spec 315), naghihintay ang takbo rito hanggang sa max wait (30 hanggang 180 s) ----
    function encodeMacroForm(c, body) {
        body.append(el('p', {class: 'rounded-md bg-cyan-50 px-2 py-1 text-xs text-cyan-900', text: 'Encodes the row Upload to macro saved in this run (or else the customer\'s open order row). Failed only when there is no order row.'}));
        body.append(el('label', {class: 'flex items-center gap-2 text-sm'}, [bind(el('input', {type: 'checkbox', checked: c.astra !== false}), v => c.astra = v, true), 'Run Astra when the encode does not PROCEED']));
        const waitBox = el('div', {class: 'space-y-1'});
        const clamp = v => Math.max(30, Math.min(180, parseInt(v, 10) || 180));
        const drawWait = () => waitBox.replaceChildren(...(c.wait_result ? [label('Max wait (seconds, 30 to 180)',
            bind(input({type: 'number', min: 30, max: 180, step: 1}, c.max_wait || 180), v => c.max_wait = clamp(v)))] : []));
        body.append(el('label', {class: 'flex items-center gap-2 text-sm'}, [bind(el('input', {type: 'checkbox', checked: !!c.wait_result}), v => {
            c.wait_result = v;
            if (v) c.max_wait = clamp(c.max_wait); else delete c.max_wait;
            drawWait();
        }, true), 'Wait for the result (and Astra)']), waitBox);
        drawWait();
        body.append(el('p', {class: 'text-xs text-slate-500', text: 'Off: runs in the background and goes on with next at once. On: the run waits here until the encode (and Astra, when it runs) is finished, then goes on with next, so the next steps see the result; after the max wait it goes on with timeout (or next when timeout has no wire) and the encode goes on in the background. While it waits, new messages of the customer wait too, as after an AI step. Works in a main flow and in a sequence step.'}));
        body.append(el('p', {class: 'text-xs text-slate-500', text: 'Read the result with the order_* variables (after the wait, or later, e.g. a Condition in a sequence step after a delay): order_status (PROCEED, CANNOT PROCEED or blank), order_hold_reason (address, duplicate, name, phone, price, other), order_missing (barangay, city, province, address_line, full_address, barangay_address_line, city_address_line, province_address_line, full_address_address_line or blank), order_encode_state (none, queued, running, done, failed), order_province, order_city, order_barangay, order_address, order_name, order_phone, order_checker (the APP SCRIPT CHECKER code, e.g. Address Line or Barangay and Address Line), order_row_id.'}));
    }
    // ---- Webhook (spec 321): ang destination lang ang pinipili; ang link at ang key ay nasa Webhooks (CEO), hindi rito ----
    function webhookForm(c, body) {
        body.append(el('p', {class: 'rounded-md bg-yellow-50 px-2 py-1 text-xs text-yellow-900', text: "Posts this run's order row (the row Upload to macro saved, or else the customer's open order row) to the destination."}));
        const known = webhooks.some(d => d.id === c.destination);
        const opts = [['', '— Pick a destination —']].concat(webhooks.map(d => [d.id, d.name + ' (' + d.format + ')'])).concat(c.destination && !known ? [[c.destination, 'A deleted destination']] : []);
        body.append(label('Destination', bind(el('select', {class: 'w-full rounded-md border border-slate-300 px-2 py-1 text-sm'},
            opts.map(([id, t]) => el('option', {value: id, text: t, selected: id === (c.destination || '')}))), v => c.destination = v)));
        body.append(el('p', {class: 'text-xs text-slate-500', text: 'next: posted, or nothing to post (no order row, or posted before). failed: the post failed or was refused, or the destination was deleted. TeleSMS posts through the same send as the automatic TeleSMS calls, so an order is called once whichever comes first; on a page whose telesms.order_calls is off only this step posts it. Place it after Encode order with "Wait for the result" to post the encoded address. The Test tab never posts: it shows the order and the fields it would send.'}));
        body.append(el('p', {class: 'text-xs text-slate-500', text: 'Destinations (link, key, format) are added on Chatbot → Page settings → Webhooks, by the CEO.'}));
    }
    // ---- Booking steps (amendment 412-3): every input, every output and every exit, as BookingSteps describes them ----
    function bookingDefaults(type) {
        const t = bookingSteps.types[type] || {inputs: [], outputs: []}, c = {inputs: {}, outputs: {}};
        t.inputs.forEach(i => c.inputs[i.key] = i.default);
        t.outputs.forEach(o => c.outputs[o.key] = o.default);
        if (type === 'booking_book') c.fields = bookingSteps.fields.map(f => ({key: f.key, value: OPEN + 'booking_' + f.key + CLOSE}));
        if (type === 'booking_change') { c.find = 'next'; c.action = 'reschedule'; }
        return c;
    }
    function bookingSummary(type, c) {
        const t = bookingSteps.types[type];
        if (!t) return '';
        const ins = c.inputs || {}, outs = c.outputs || {};
        // Three lines fit a card: the first two, then how many more inputs and how many outputs are saved (the form shows all).
        const parts = t.inputs.filter(i => (ins[i.key] || '').trim() !== '').map(i => i.label + ': ' + ins[i.key]);
        if (type === 'booking_change') parts.unshift((bookingSteps.actions[c.action] || c.action || '').split(' (')[0] + ' · ' + (c.find === 'id' ? 'by booking number' : 'next booking'));
        const saved = t.outputs.filter(o => (outs[o.key] || '') !== '').length, shown = parts.slice(0, 2), more = parts.length - shown.length;
        shown.push((more ? '+' + more + ' more input' + (more === 1 ? '' : 's') + ' · ' : '') + 'saves ' + saved + ' field' + (saved === 1 ? '' : 's'));
        return shown.join('\n');
    }
    function bookingForm(n, c, body) {
        const t = bookingSteps.types[n.type];
        if (!t) { body.append(el('p', {class: 'text-red-700', text: 'Reload the page to edit this step.'})); return; }
        c.inputs = c.inputs || {}; c.outputs = c.outputs || {};
        t.inputs.forEach(i => { if (!(i.key in c.inputs)) c.inputs[i.key] = i.default; });
        t.outputs.forEach(o => { if (!(o.key in c.outputs)) c.outputs[o.key] = o.default; });
        const head = text => el('div', {class: 'border-t border-slate-200 pt-2 text-xs font-semibold uppercase tracking-wide text-slate-600', text});
        const sel = (opts, value) => el('select', {class: 'w-full rounded-md border border-slate-300 px-2 py-1 text-sm'}, Object.entries(opts).map(([k, v]) => el('option', {value: k, text: v, selected: k === value})));
        body.append(el('p', {class: 'rounded-md bg-green-50 px-2 py-1 text-xs text-green-900', text: t.help + ' It reads and writes the bookings of this site directly (no API).'}));
        if (!bookingSteps.on) body.append(el('p', {class: 'rounded-md bg-amber-50 px-2 py-1 text-xs text-amber-900', role: 'alert', text: 'Your company is not an Appointments company: this step goes to "failed". Set the business type on Bookings setup.'}));
        if (n.type === 'booking_change') {
            c.find = c.find || 'next'; c.action = c.action || 'reschedule';
            body.append(el('div', {class: 'grid gap-2 sm:grid-cols-2'}, [
                label('Which booking', bind(sel(bookingSteps.find, c.find), v => c.find = v)),
                label('Do', bind(sel(bookingSteps.actions, c.action), v => c.action = v)),
            ]));
        }
        body.append(head('Inputs'));
        body.append(el('div', {class: 'space-y-1 rounded-md bg-slate-50 px-2 py-1'}, t.fixed.map(f => el('div', {class: 'flex flex-wrap gap-x-2 text-xs'}, [
            el('span', {class: 'font-medium text-slate-700', text: f.label}), el('span', {class: 'text-slate-500', text: f.value + ' (set by the chat)'})]))));
        body.append(el('div', {class: 'grid gap-2 sm:grid-cols-2'}, t.inputs.map(i => el('div', {class: 'min-w-0'}, [
            label(i.label + (i.required ? ' (required)' : ' (optional)'), bind(input({list: listId, maxlength: 2000, 'data-input': i.key, placeholder: i.default || ''}, c.inputs[i.key]), v => c.inputs[i.key] = v)),
            el('p', {class: 'mt-0.5 text-xs text-slate-500', text: i.help + (i.default ? ' Default: ' + i.default : '')}),
        ]))));
        if (n.type === 'booking_book') {
            const keys = 'booking-field-keys';
            const make = r => el('div', {class: 'grid gap-2 sm:grid-cols-2'}, [
                label('Custom field key (Bookings setup)', bind(input({list: keys, maxlength: 40, placeholder: 'e.g. preferred_branch'}, r.key), v => r.key = v.trim().toLowerCase())),
                label('Value (variables allowed)', bind(input({list: listId, maxlength: 2000}, r.value), v => r.value = v)),
            ]);
            make.blank = () => ({key: '', value: ''});
            const known = bookingSteps.fields.map(f => f.key + ' (' + f.label + ')').join(', ');
            body.append(el('datalist', {id: keys}, bookingSteps.fields.map(f => el('option', {value: f.key, text: f.label}))),
                el('p', {class: 'text-xs text-slate-500', text: 'Custom fields the service asks (optional input rows; a required one left empty goes to "failed"). ' + (known ? 'Your services ask: ' + known + '.' : 'Your services ask none yet.')}),
                rowsEditor(c.fields = c.fields || [], make, 20, '+ Custom field'));
        }
        body.append(head('Outputs'), el('p', {class: 'text-xs text-slate-500', text: 'Each output is saved into the customer field named here, to use later as a variable (e.g. ' + OPEN + 'booking_times' + CLOSE + '). Empty = not saved.'}));
        body.append(el('div', {class: 'grid gap-2 sm:grid-cols-2'}, t.outputs.map(o => label(o.label + ' · ' + o.key,
            bind(input({list: listId, maxlength: 100, 'data-output': o.key, placeholder: 'not saved'}, c.outputs[o.key]), v => c.outputs[o.key] = v)))));
        body.append(head('Exits'), el('ul', {class: 'space-y-1 text-xs text-slate-600'}, t.ports.map(p => el('li', {}, [el('span', {class: 'font-semibold', text: (PORT_LABEL[p.port] || p.port) + ': '}), p.help]))));
        body.append(el('p', {class: 'text-xs text-slate-500', text: 'In Test it really reads the open times; book and change save nothing (they are tried and undone) and show the exit and the outputs they would give.'}));
    }
    // ---- Table steps (spec 355): ang source lang ang pinipili (ang link, key at sheet ay nasa Table steps, CEO); ang mga column ay ang pinapayagan lang ----
    const TABLE_HELP = {
        get_row: 'found: a row matched; its chosen columns are saved into the customer\'s fields. not_found: no row matched, or the value is empty (nothing is read, the fields stay as they are). failed: the source did not answer or refused (an outage is never "no such row"). In Test it really reads, into the test customer\'s fields.',
        insert_row: 'next: the row was added. failed: the source refused or did not answer. A retry of the same run adds nothing twice. In Test nothing is written: it says what it would insert.',
        update_row: 'next: the chosen cells of one row changed (the others stay). failed: no row found, more rows than the step allows, or the source failed. An empty value to look for writes nothing. On an API source, the API chooses the row. In Test nothing is written.',
        upsert_row: 'next: the row found by the key was updated, or a new row with the key was added (the run says which). failed: the key is empty or the source failed. On our tables the key matches exactly. On an API source, the API chooses the row. In Test nothing is written.',
    };
    function tableSummary(type, c) {
        const s = tableSources.find(x => x.id === c.source);
        if (!c.source) return 'Pick a source';
        if (!s) return '⚠ Source missing: pick another one';
        const find = c.column ? c.column + ' = ' + (c.value || '?') : 'pick a column';
        const cols = (type === 'get_row' ? c.save || [] : c.values || []).map(r => r.column).filter(Boolean);
        if (type === 'get_row') return 'Find in ' + s.name + ': ' + find + (cols.length ? '\nsaves ' + cols.join(', ') : '');
        if (type === 'insert_row') return 'Insert into ' + s.name + (cols.length ? ': ' + cols.join(', ') : '');
        return (type === 'upsert_row' ? 'Upsert in ' : 'Update in ') + s.name + ': ' + find + (cols.length ? '\nsets ' + cols.join(', ') : '');
    }
    function tableForm(n, c, body) {
        const select = (opts, value, set, aria) => {
            const known = opts.some(([v]) => v === (value || ''));
            const all = known || !value ? opts : opts.concat([[value, value + ' (not allowed or not found)']]);
            return bind(el('select', {class: 'w-full rounded-md border border-slate-300 px-2 py-1 text-sm', 'aria-label': aria}, all.map(([v, t]) => el('option', {value: v, text: t, selected: v === (value || '')}))), set);
        };
        const opts = list => [['', '— Pick a column —']].concat((list || []).map(x => [x, x]));
        let cols = null, colsNote = el('p', {class: 'text-xs text-slate-500'});
        const box = el('div', {class: 'space-y-3'});
        const draw = () => {
            const s = tableSources.find(x => x.id === c.source);
            const parts = [];
            if (c.source && !s) parts.push(el('p', {class: 'rounded-md bg-red-50 px-2 py-1 text-xs text-red-800', role: 'alert', text: 'This source was deleted: the step goes to failed with "Source missing". Pick another one.'}));
            if (!s) { box.replaceChildren(...parts); return; }
            const read = cols ? cols.read : [], write = cols ? cols.write : [], lookup = cols ? cols.lookup : [];
            if (n.type !== 'insert_row') {
                parts.push(el('div', {class: 'grid gap-2 sm:grid-cols-3'}, [
                    label(n.type === 'upsert_row' ? 'Key column' : 'Find the row where', select(opts(n.type === 'upsert_row' ? lookup.filter(x => write.includes(x)) : lookup), c.column, v => c.column = v, 'Column to find the row by')),
                    label('equals (variables allowed)', bind(input({list: listId, maxlength: 2000, placeholder: 'e.g. ' + OPEN + 'waybill' + CLOSE}, c.value), v => c.value = v)),
                    label('Match', select(Object.entries(n.type === 'upsert_row' && s.kind === 'table' ? {exact: 'Exact'} : {exact: 'Exact', loose: 'Ignore case and extra spaces'}), c.match || 'exact', v => c.match = v, 'Match')),
                ]));
                if (s.kind !== 'api' || n.type === 'get_row') parts.push(label('When more than one row matches, use', select(Object.entries({newest: 'The newest (last) row', oldest: 'The oldest (first) row', error: 'None: go to failed'}), c.pick || 'newest', v => c.pick = v, 'Many matches')));
            }
            if (n.type === 'get_row') {
                const make = (r, i) => el('div', {class: 'grid gap-2 sm:grid-cols-2'}, [
                    label('Column', select(opts(read), r.column, v => r.column = v, 'Column to save')),
                    label('Save into customer field', bind(input({list: listId, maxlength: 100, placeholder: 'e.g. order status'}, r.field), v => r.field = v)),
                ]);
                make.blank = () => ({column: '', field: ''});
                parts.push(el('p', {class: 'text-xs text-slate-500', text: 'Save these columns of the row (optional; with none, the step only tells found from not found):'}), rowsEditor(c.save = c.save || [], make, 50, '+ Column'));
            } else {
                const make = (r, i) => el('div', {class: 'grid gap-2 sm:grid-cols-2'}, [
                    label('Column', select(opts(write), r.column, v => r.column = v, 'Column to write')),
                    label('Value (variables allowed)', bind(input({list: listId, maxlength: 2000}, r.value), v => r.value = v)),
                ]);
                make.blank = () => ({column: '', value: ''});
                parts.push(el('p', {class: 'text-xs text-slate-500', text: n.type === 'insert_row' ? 'The new row:' : 'Set these columns:'}), rowsEditor(c.values = c.values || [], make, 50, '+ Column'));
                if (n.type !== 'insert_row') parts.push(label('An empty value', select(Object.entries({skip: 'Leave the cell as it is', clear: 'Clear the cell'}), c.empty || 'skip', v => c.empty = v, 'Empty value')));
            }
            if (s.kind === 'api' && n.type !== 'get_row' && n.type !== 'insert_row') parts.push(el('p', {class: 'text-xs text-slate-500', text: 'For an API, the API chooses the row, not this step: one call is sent (action ' + (n.type === 'upsert_row' ? 'upsert' : 'update') + ') with the column and value, and the API decides which row it changes (or adds). The "more than one row" option does not apply. An answer of 404 means no row found.'}));
            if (s.kind === 'api' && n.type === 'get_row' && !s.lookup_only) parts.push(el('p', {class: 'text-xs text-amber-700', text: 'In Test this API is not called (it is not marked "lookup only"): the step goes to failed there.'}));
            parts.push(colsNote);
            box.replaceChildren(...parts);
        };
        const load = async () => {
            const s = tableSources.find(x => x.id === c.source);
            cols = s && s.columns ? s.columns : null;
            colsNote.textContent = s && !cols ? 'Loading the columns…' : '';
            draw();
            if (!s || cols) return;
            try {
                const r = await fetch(ed.dataset.tableColumnsUrl.replace('SOURCE', encodeURIComponent(s.id)), {headers: {'Accept': 'application/json'}});
                const data = await r.json().catch(() => ({}));
                if (editing?.c !== c) return; // ibang form na
                if (!r.ok) { colsNote.className = 'text-xs text-red-700'; colsNote.textContent = data.error || 'Could not read the columns.'; cols = {read: [], write: [], lookup: []}; draw(); return; }
                cols = data.columns; s.columns = cols; colsNote.textContent = ''; draw();
            } catch (e) { colsNote.className = 'text-xs text-red-700'; colsNote.textContent = 'No connection: the columns could not be read.'; }
        };
        const known = tableSources.some(s => s.id === c.source);
        const sourceOpts = [['', '— Pick a source —']].concat(tableSources.map(s => [s.id, s.name + ' (' + s.kind_label + ')'])).concat(c.source && !known ? [[c.source, '⚠ A deleted source']] : []);
        body.append(el('p', {class: 'rounded-md bg-sky-50 px-2 py-1 text-xs text-sky-900', text: TABLE_HELP[n.type]}));
        body.append(label('Source', bind(el('select', {class: 'w-full rounded-md border border-slate-300 px-2 py-1 text-sm'},
            sourceOpts.map(([id, t]) => el('option', {value: id, text: t, selected: id === (c.source || '')}))), v => { c.source = v; load(); })));
        body.append(box);
        body.append(el('p', {class: 'text-xs text-slate-500', text: 'Sources, the tables and columns a step may use, and API keys are set on Chatbot → Page settings → Table steps, by the CEO. Only the columns allowed there are offered here.'}));
        load();
    }
    function bind(control, set, checkbox = false) {
        const fire = () => set(checkbox ? control.checked : control.value);
        control.addEventListener(checkbox ? 'change' : 'input', fire);
        if (control.tagName === 'SELECT') control.addEventListener('change', fire);
        return control;
    }
    function closeForm() { editing = null; $('form-box').classList.add('hidden'); }
    document.querySelectorAll('[data-form-close]').forEach(b => b.addEventListener('click', closeForm));
    $('form-apply').addEventListener('click', () => {
        if (!editing) return;
        const exit = editing.exit; // sa Condition lang
        // Napalitan ang flow habang bukas ang form (Undo, Discard): wala na rito ang step na ito, kaya hindi ginagalaw ang mga wire.
        if (exit && !graph.nodes.includes(editing.n)) return closeForm();
        const was = Object.assign({}, editing.n); // ang step bago ang Done: ang mga exit nito na nakita sa card
        editing.n.config = editing.c;
        const keep = exit ? ports(was).filter(p => exit(p)) : ports(editing.n);
        const dropped = ChatbotButtons.droppedWires(graph.edges, editing.n.id, keep), many = dropped.length > 1;
        const wires = dropped.map(e => 'Removed wire: ' + e.from + ' "' + portLabel(was, e.port) + '" → ' + e.to);
        const hint = !dropped.length ? '' : many ? 'Their exits are gone. Undo brings them back.' : 'Its exit is gone. Undo brings it back.';
        graph.edges = graph.edges.filter(e => e.from !== editing.n.id || keep.includes(e.port)); // ang nawalang port ay walang wire
        // Ang mga wire ng mga natirang row ay sabay-sabay na lumilipat kasama nila.
        if (exit) graph.edges = graph.edges.map(e => e.from === editing.n.id ? {...e, port: exit(e.port)} : e);
        unpick(); closeForm(); render(); changed(wires, hint);
    });
    $('form-duplicate').addEventListener('click', () => {
        if (!editing || editing.n.type === 'start') return;
        const src = editing.n, next = 1 + Math.max(0, ...graph.nodes.map(n => parseInt(n.id.slice(1), 10) || 0));
        const n = {id: 'n' + next, type: src.type, x: src.x + 40, y: src.y + 40, config: JSON.parse(JSON.stringify(src.config || {}))}; // walang wire
        graph.nodes.push(n); closeForm(); render(); changed();
    });
    $('form-delete').addEventListener('click', () => {
        if (!editing || editing.n.type === 'start' || !confirm('Delete this step and its wires?')) return;
        const id = editing.n.id;
        graph.nodes = graph.nodes.filter(n => n.id !== id);
        graph.edges = graph.edges.filter(e => e.from !== id && e.to !== id);
        unpick(); closeForm(); render(); changed();
    });

    // ---- undo / redo ----
    const snapshot = () => JSON.stringify(graph);
    function updateUndo() { $('undo').disabled = !undoStack.length; $('redo').disabled = !redoStack.length; }
    /** Ang bagong graph ay isang hakbang na mababawi (pagbabago sa canvas, Discard, Restore). */
    function remember() {
        const now = snapshot();
        if (now === current) return false;
        if (current !== null) { undoStack.push(current); if (undoStack.length > HISTORY) undoStack.shift(); }
        redoStack = []; current = now; updateUndo();
        return true;
    }
    function jump(from, to) {
        if (!from.length) return;
        setNote();
        to.push(current); current = from.pop(); graph = JSON.parse(current);
        selWire = null; $('del-wire').classList.add('hidden');
        render(); updateUndo(); schedule();
    }
    const undo = () => jump(undoStack, redoStack), redo = () => jump(redoStack, undoStack);
    $('undo').addEventListener('click', undo);
    $('redo').addEventListener('click', redo);

    // ---- the draft: autosave, Save draft, Publish, Discard, History ----
    const CHIP = {
        never: ['Never published', 'bg-slate-100 text-slate-700'],
        draft: ['Draft (unpublished changes)', 'bg-amber-100 text-amber-900'],
        published: ['Published', 'bg-green-100 text-green-800'],
    };
    function setState(data) {
        if (data.version != null) version = data.version;
        if (data.status) state = data.status;
        if (data.pages) pages = data.pages;
        const [text, cls] = CHIP[state] || CHIP.draft;
        $('chip').className = 'rounded-full px-2 py-0.5 text-xs font-medium ' + cls;
        $('chip').textContent = text;
        $('chip').title = data.published_at ? 'Last published ' + data.published_at : '';
        $('discard').disabled = state === 'never' || (state !== 'draft' && !dirty); // walang published na mababalikan
    }
    const send = (url, method, body) => fetch(url, {method, headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf}, body: JSON.stringify(body)})
        .then(async r => ({ok: r.ok, code: r.status, data: await r.json().catch(() => ({}))}));
    function showConflict(on) { conflict = on; $('conflict').classList.toggle('hidden', !on); $('conflict').classList.toggle('flex', on); }

    /** Nagbago ang flow: ang mensahe ng naunang Done ay napapalitan (ng mensahe ng Done na ito, kung mayroon). */
    function changed(...note) { if (remember()) { setNote(...note); schedule(); } }
    function schedule() { dirty = true; setState({}); status('Unsaved…'); clearTimeout(saveTimer); saveTimer = setTimeout(() => save(), 800); }
    /** Iisang save sa isang pagkakataon, sunod-sunod; ang huling graph ang ipinapadala. */
    function save(overwrite = false) { clearTimeout(saveTimer); saveTimer = null; pending = pending.then(() => saveNow(overwrite)); return pending; }
    async function saveNow(overwrite) {
        if ((!dirty && !overwrite) || (conflict && !overwrite)) return;
        const body = snapshot();
        status('Saving…');
        try {
            const {ok, code, data} = await send(ed.dataset.saveUrl, 'PUT', {graph: JSON.parse(body), version, overwrite});
            if (ok) {
                showConflict(false);
                dirty = snapshot() !== body;
                setState(data);
                status(dirty ? 'Unsaved…' : 'Draft saved ' + data.saved_at + (data.missing ? '. Still missing: ' + data.missing.join(' ') : ''), dirty ? 'text-slate-500' : (data.missing ? 'text-amber-700' : 'text-green-700'));
            } else if (code === 409) { showConflict(true); status('Not saved', 'text-red-600'); }
            else status('Not saved: ' + (data.error || data.message || code), 'text-red-600');
        } catch (e) { status('Not saved: no connection', 'text-red-600'); }
    }
    $('save-draft').addEventListener('click', () => { if (!dirty) return status('No changes to save.'); save(); });
    $('c-reload').addEventListener('click', () => { leaving = true; location.reload(); });
    $('c-overwrite').addEventListener('click', () => save(true));
    window.addEventListener('beforeunload', ev => { if (!leaving && (dirty || saveTimer)) { ev.preventDefault(); ev.returnValue = ''; } });

    /** Isang bagong graph mula sa server (Discard, Restore): mababawi ng Undo, at naka-save na. */
    function replaceGraph(g) {
        setNote();
        graph = g; ChatbotButtons.withIds(graph); graph.nodes.forEach(n => n.config = n.config && !Array.isArray(n.config) ? n.config : {});
        remember(); dirty = false; selWire = null; $('del-wire').classList.add('hidden'); render();
    }

    function closePublish() { $('pub-box').classList.add('hidden'); }
    $('publish').addEventListener('click', () => {
        $('pub-pages').textContent = pages.length
            ? 'Live customers on ' + pages.length + ' page' + (pages.length === 1 ? '' : 's') + ' (' + pages.join(', ') + ') get this version right away.'
            : 'No page uses this flow yet. It goes live once a page picks it.';
        $('pub-note').value = ''; $('pub-error').classList.add('hidden'); $('pub-go').disabled = false;
        $('pub-box').classList.remove('hidden'); $('pub-note').focus();
    });
    document.querySelectorAll('[data-pub-close]').forEach(b => b.addEventListener('click', closePublish));
    $('pub-go').addEventListener('click', async () => {
        const fail = t => { $('pub-error').textContent = t; $('pub-error').classList.remove('hidden'); $('pub-go').disabled = false; };
        $('pub-go').disabled = true;
        await save();
        if (conflict) return fail('This draft changed since you opened it. Reload, or overwrite, then publish.');
        if (dirty) return fail('The draft is not saved yet. Try again.');
        const {ok, code, data} = await send(ed.dataset.publishUrl, 'POST', {version, note: $('pub-note').value});
        if (code === 409) { showConflict(true); return fail(data.error); }
        if (!ok) return fail(data.error || data.message || 'Not published.');
        setState(data); closePublish();
        status('Published ' + (data.published_at || '').slice(11) + (data.notice ? '. Note: ' + data.notice : ''), data.notice ? 'text-amber-700' : 'text-green-700');
    });

    $('discard').addEventListener('click', async () => {
        if (!confirm('Discard the draft and go back to the published version?')) return;
        clearTimeout(saveTimer); saveTimer = null; await pending;
        const {ok, code, data} = await send(ed.dataset.discardUrl, 'POST', {version});
        if (code === 409) return showConflict(true);
        if (!ok) return status('Not discarded: ' + (data.error || data.message || code), 'text-red-600');
        replaceGraph(data.graph); setState(data); status('Draft discarded', 'text-green-700');
    });

    function closeHistory() { $('hist-box').classList.add('hidden'); }
    document.querySelectorAll('[data-hist-close]').forEach(b => b.addEventListener('click', closeHistory));
    $('hist-box').addEventListener('click', ev => { if (ev.target === $('hist-box')) closeHistory(); });
    $('history').addEventListener('click', async () => {
        $('hist-list').replaceChildren(el('li', {class: 'text-xs text-slate-500', text: 'Loading…'}));
        $('hist-box').classList.remove('hidden');
        try {
            const data = await fetch(ed.dataset.versionsUrl, {headers: {'Accept': 'application/json'}}).then(r => r.json());
            const list = data.versions || [];
            $('hist-list').replaceChildren(...(list.length ? list.map(v => {
                const b = el('button', {type: 'button', class: 'cb-btn cb-btn-sm mt-1', text: 'Restore'});
                b.addEventListener('click', () => restore(v));
                return el('li', {class: 'rounded-md border border-slate-200 p-2'}, [
                    el('div', {class: 'font-medium', text: v.at || ''}), el('div', {class: 'text-xs text-slate-500', text: v.by || 'Unknown'}),
                    v.note ? el('div', {class: 'break-words text-slate-700', text: v.note}) : null, b]);
            }) : [el('li', {class: 'text-xs text-slate-500', text: 'No publishes yet.'})]));
            $('hist-list').querySelector('button')?.focus();
        } catch (e) { $('hist-list').replaceChildren(el('li', {class: 'text-xs text-red-700', text: 'Could not load the history.'})); }
    });
    async function restore(v) {
        if (!confirm('Put the version of ' + v.at + ' in the draft? It goes live only when you publish.')) return;
        clearTimeout(saveTimer); saveTimer = null; await pending;
        const {ok, code, data} = await send(ed.dataset.restoreUrl.replace(/\/versions\/0\/restore$/, '/versions/' + v.id + '/restore'), 'POST', {version});
        if (code === 409) { closeHistory(); return showConflict(true); }
        if (!ok) return status('Not restored: ' + (data.error || data.message || code), 'text-red-600');
        replaceGraph(data.graph); setState(data); closeHistory(); fit();
        status('Version of ' + v.at + ' restored to the draft', 'text-green-700');
    }

    $('preview').addEventListener('click', async ev => {
        ev.preventDefault();
        await save();
        if (dirty || conflict) return status('Save the draft first, then test it.', 'text-red-600');
        leaving = true; location.href = ed.dataset.testUrl;
    });

    fetch(ed.dataset.graphUrl, {headers: {'Accept': 'application/json'}}).then(r => r.json()).then(data => {
        graph = data.graph; variables = data.variables || []; variableGroups = data.variable_groups || []; rules = data.rules || {}; sequences = data.sequences || []; webhooks = data.webhooks || []; tableSources = data.table_sources || [];
        bookingSteps = data.booking_steps || bookingSteps;
        document.querySelectorAll('[data-booking-add]').forEach(b => b.classList.toggle('hidden', !bookingSteps.on));
        graph.nodes.forEach(n => n.config = n.config && !Array.isArray(n.config) ? n.config : {});
        // Ang button na walang id (naka-save bago ang mga exit ng tap) ay binibigyan dito; naiimbak sa susunod na save.
        ChatbotButtons.withIds(graph);
        current = snapshot(); setState(data);
        applyView(); render(); fit();
    }).catch(() => status('Could not load the flow.', 'text-red-600'));
})();
</script>
<script>
// Ang template code: hiwalay sa canvas (walang draft o version), isang tawag bawat pindot.
(function () {
    const box = document.getElementById('code-box'), open = document.getElementById('code-open');
    const value = document.getElementById('code-value'), note = document.getElementById('code-note');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    let code = box.dataset.code || '';
    const say = (t, cls) => { note.className = 'text-xs ' + cls; note.textContent = t; };
    const paint = () => {
        value.textContent = code || 'No code';
        box.querySelector('[data-code-act="copy"]').hidden = !code;
        box.querySelector('[data-code-act="create"]').hidden = !!code;
        box.querySelector('[data-code-act="regenerate"]').hidden = !code;
        box.querySelector('[data-code-act="revoke"]').hidden = !code;
    };
    open.addEventListener('click', () => {
        const shown = box.classList.toggle('hidden') === false;
        open.setAttribute('aria-expanded', shown ? 'true' : 'false');
    });
    box.querySelectorAll('[data-code-act]').forEach(b => b.addEventListener('click', async () => {
        const act = b.dataset.codeAct;
        if (act === 'copy') {
            try { await navigator.clipboard.writeText(code); say('Copied.', 'text-green-700'); } catch (e) { say('Select the code and copy it.', 'text-slate-600'); }
            return;
        }
        if (act === 'regenerate' && !confirm('Make a new code? ' + code + ' stops working for new pages. Pages already on this flow keep it.')) return;
        if (act === 'revoke' && !confirm('Revoke ' + code + '? It stops working for new pages. Pages already on this flow keep it.')) return;
        b.disabled = true;
        try {
            const r = await fetch(box.dataset.url, {method: act === 'revoke' ? 'DELETE' : 'POST', headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': csrf}});
            const data = await r.json().catch(() => ({}));
            if (!r.ok) { say(data.error || data.message || 'Not done.', 'text-red-600'); return; }
            code = data.code || '';
            say(act === 'revoke' ? 'Revoked.' : 'New code ready.', 'text-green-700');
            paint();
        } catch (e) { say('No connection: not changed.', 'text-red-600'); } finally { b.disabled = false; }
    }));
    paint();
})();
</script>
@endsection
