// Spec 421: /chatbot/pages, the list of pages. One request for the list (summaries only: no long text), then search,
// filters, sort and pages of 50 in the browser. Row actions: Open, Copy values, and ⋯ (Paste values into…, Preview,
// Connections, History). Ticked pages get the bulk bar (Bot on/off, Replies via, Copy values, Paste into selected, Generate).
// Every write goes through the API (PageSettingsApi), which checks the person's rights and pages.
// The bot's copy of this screen (its React page) mounts the same code: CbPagesList.mount(element) gives the unmount.
(function () {
  'use strict';

  // Spec 457: the lines of the pricing check cell, from the row's `pricing` (PromoAi::pricing on the site): each amount
  // with its quote as the hover, where the SF or misc fee is first shown, the red checks and when it was analysed.
  // tone: '' | 'red' | 'muted'. A row without `pricing` (an older answer) reads as not analysed yet.
  function pricingLines(pr) {
    pr = pr || {status: 'none'};
    if (pr.status === 'failed') {
      return [{text: pr.text || 'Analysis failed', tone: 'red', title: pr.error || ''}].concat(pr.at ? [{text: 'Tried ' + pr.at, tone: 'muted', title: ''}] : []);
    }
    if (pr.status !== 'ok') return [{text: pr.text || 'Not analysed yet', tone: 'muted', title: ''}];
    var out = [];
    [['price', 'Price'], ['sf', 'SF'], ['misc_fee', 'Misc'], ['total', 'Total']].forEach(function (k) {
      var a = pr[k[0]] || {}, text = a.text || '—', q = a.quote || '';
      var title = q ? (/^\(.*\)$/.test(q) ? q : '"' + q + '"') : (text === '—' ? 'Not stated' : 'No quote');
      out.push({text: k[1] + ' ' + text, tone: '', title: title});
    });
    out.push({text: 'First shown: ' + (pr.first_shown_label || 'Not shown'), tone: '', title: 'The first of Main flow, Loop 1, Loop 2 and Loop 3 that states the SF or a misc fee amount'});
    (pr.checks || []).forEach(function (c) { out.push({text: c, tone: 'red', title: ''}); });
    // Amendment 457-1: the stage-to-stage line is a warning (amber), not a red check.
    (pr.warnings || []).forEach(function (w) { out.push({text: w, tone: 'amber', title: 'Different amounts in different stages (per piece and bundle prices can both be right)'}); });
    if (pr.at) out.push({text: 'Analysed ' + pr.at, tone: 'muted', title: ''});
    return out;
  }

  function mount(root) {
  var U = window.CbUi, P = window.ChatbotPaste, esc = U.esc, ic = U.ic, D = U.D;
  var cfg = root.dataset;
  var offs = [];
  var on = function (t, ev, fn, o) { t.addEventListener(ev, fn, o); offs.push(function () { t.removeEventListener(ev, fn, o); }); };
  var api = U.makeApi(cfg.api);
  var PER = 50;
  // Spec 421b: the whole window wide; Bot type after Bot; flow and product wrap to two lines instead of being cut.
  // The minimums fit a 1440 window with the bot's sidebar (about 1100 px); Open / Copy / More show over the row's end.
  // Spec 457: the pricing check column after Product, its lines wrap (no fixed width).
  var COLS = 'grid grid-cols-[32px_minmax(140px,1.5fr)_64px_minmax(92px,0.6fr)_minmax(76px,0.7fr)_minmax(104px,1.3fr)_minmax(124px,1fr)_minmax(140px,1.3fr)_minmax(108px,1fr)_minmax(68px,0.5fr)_minmax(96px,0.8fr)_24px] items-center gap-x-3';

  // st.f: the column filters (spec 421b amendment 1 B), applied by the site; in the address as f_<name>=….
  var st = {data: null, q: '', filter: 'all', level: '', sort: 'active', page: 1, selected: new Set(), error: '', f: U.filterRead(location.search)};

  var editorUrl = function (p) { return cfg.base + '/' + encodeURIComponent(p.page_id || p.page); };
  var tableUrl = function (q) { return cfg.tableUrl ? cfg.tableUrl + (q ? '?' + q : '') : null; };
  var canSetUp = function () { return !!(st.data && st.data.can_set_up); };

  // The column filters as the list call's parameters (a list stays comma-joined with each item URL-encoded).
  function filterParams() {
    var o = {};
    U.filterQuery(st.f).split('&').forEach(function (kv) {
      if (!kv) return;
      var i = kv.indexOf('='), k = kv.slice(0, i), raw = kv.slice(i + 1);
      o[k] = U.FILTERS[k.slice(2)] ? raw : decodeURIComponent(raw);
    });
    return o;
  }
  function syncUrl() {
    var rest = location.search.replace(/^\?/, '').split('&').filter(function (kv) { return kv && kv.indexOf('f_') !== 0; });
    var q = rest.concat(U.filterQuery(st.f) ? [U.filterQuery(st.f)] : []).join('&');
    history.replaceState(null, '', location.pathname + (q ? '?' + q : '') + location.hash);
  }
  function setFilter(name, value) {
    if (value === undefined || value === null || value === '' || (Array.isArray(value) && !value.length)) delete st.f[name]; else st.f[name] = value;
    syncUrl();
    st.page = 1;
    st.data = st.data ? Object.assign({}, st.data, {loading: true}) : null;
    render();
    load();
  }

  // Amendment 421b-2: only the latest list call is shown; an older answer that comes back later is dropped.
  var loads = 0;
  function load() {
    var mine = ++loads;
    return api('list', 'GET', filterParams()).then(function (r) {
      if (mine !== loads) return;
      if (!r.ok) { st.error = r.data.error || 'The pages could not be loaded (' + r.status + ').'; render(); return; }
      st.data = r.data; st.error = '';
      if (typeof r.data.generate === 'boolean') cfg.generate = r.data.generate && window.CbGenerate ? '1' : '0';
      var known = new Set(r.data.pages.map(function (p) { return p.page; }));
      st.selected.forEach(function (p) { if (!known.has(p)) st.selected.delete(p); });
      render();
    });
  }

  // ---- Filtering ----
  var hasProblem = function (p) { return p.status && p.status.count > 0; };
  function matches(p, skip) {
    var q = st.q.trim().toLowerCase();
    if (q) {
      var hay = [p.page, p.page_id, p.product && p.product.name, p.flow, p.team].join(' ').toLowerCase();
      if (q.split(/\s+/).some(function (w) { return hay.indexOf(w) === -1; })) return false;
    }
    if (skip !== 'filter') {
      if (st.filter === 'on' && !p.active) return false;
      if (st.filter === 'off' && p.active) return false;
      if (st.filter === 'problems' && (!hasProblem(p) || (st.level && !(p.status.lines || []).some(function (l) { return l.level === st.level; })))) return false;
    }
    return true;
  }
  var SORTS = {
    active: ['Active first, then name', function (a, b) { return (b.active - a.active) || a.page.localeCompare(b.page, undefined, {sensitivity: 'base'}); }],
    name: ['Name A-Z', function (a, b) { return a.page.localeCompare(b.page, undefined, {sensitivity: 'base'}); }],
    chats: ['Most chats today', function (a, b) { return (b.today - a.today) || a.page.localeCompare(b.page); }],
    edited: ['Last edited', function (a, b) { return String((b.edited || {}).at || '').localeCompare(String((a.edited || {}).at || '')); }],
    problems: ['Problems first', function (a, b) { return ((b.status || {}).count > 0) - ((a.status || {}).count > 0) || a.page.localeCompare(b.page); }]
  };
  function shown() {
    var list = st.data.pages.filter(function (p) { return matches(p); });
    return list.sort(SORTS[st.sort][1]);
  }

  // ---- Render ----
  function chip(id, label, count, active, cls, extra) {
    return '<button type="button" data-chip="' + id + '" aria-pressed="' + (active ? 'true' : 'false') + '" class="inline-flex shrink-0 items-center gap-1.5 h-8 rounded-full border px-3 text-[13px] font-medium whitespace-nowrap '
      + (active ? 'border-gray-900 bg-gray-900 text-white' : (cls || 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50')) + '">' + label
      + (count !== '' ? '<span class="opacity-70">' + count + '</span>' : '') + (extra || '') + '</button>';
  }

  function render() {
    if (!st.data) {
      root.innerHTML = head(null) + (st.error ? '<p class="mt-6 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700" role="alert">' + esc(st.error) + ' <button type="button" data-retry class="ml-2 font-medium underline">Try again</button></p>'
        : '<div class="mt-6 rounded-2xl border border-gray-200 bg-white p-10 text-center text-sm text-gray-500">Loading pages…</div>');
      return;
    }
    var all = st.data.pages, list = shown();
    var base = all.filter(function (p) { return matches(p, 'filter'); });
    var counts = {all: base.length, on: base.filter(function (p) { return p.active; }).length, off: base.filter(function (p) { return !p.active; }).length,
      prob: base.filter(hasProblem).length};
    var last = Math.max(1, Math.ceil(list.length / PER));
    st.page = Math.min(st.page, last);
    var from = (st.page - 1) * PER, rows = list.slice(from, from + PER);
    var pageSel = rows.length && rows.every(function (p) { return st.selected.has(p.page); }), someSel = rows.some(function (p) { return st.selected.has(p.page); });

    var probLabel = '<span class="w-2 h-2 rounded-full bg-orange-500 ring-2 ring-orange-200"></span>Has problems' + (st.level ? ': ' + esc(st.level) : '');
    var html = head(all.length)
      + '<div class="mt-5 flex flex-col gap-3 lg:flex-row lg:items-center">'
      + '<div class="relative w-full lg:w-[300px] shrink-0"><span class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400">' + ic(D.search) + '</span>'
      + '<input id="cbp-q" type="search" value="' + esc(st.q) + '" aria-label="Search pages" class="w-full h-11 lg:h-10 rounded-xl border border-gray-300 bg-white pl-9 pr-3 text-[15px] lg:text-sm shadow-sm shadow-gray-900/[.02] placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500/30" placeholder="Search name, page ID or item"></div>'
      + '<div class="flex items-center gap-1.5 overflow-x-auto -mx-4 px-4 lg:mx-0 lg:px-0 pb-0.5" role="group" aria-label="Filter">'
      + chip('all', 'All', counts.all, st.filter === 'all')
      + chip('on', '<span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>Bot on', counts.on, st.filter === 'on')
      + chip('off', '<span class="w-1.5 h-1.5 rounded-full bg-gray-400"></span>Bot off', counts.off, st.filter === 'off')
      + chip('problems', probLabel, counts.prob, st.filter === 'problems', 'border-orange-200 bg-orange-50 text-orange-800 hover:bg-orange-100',
        '<span data-level-menu aria-haspopup="menu" aria-label="Pick a severity" role="button" tabindex="0" class="-mr-1 ' + (st.filter === 'problems' ? 'text-white/70' : 'text-orange-400') + '">' + ic(D.chev, 'w-3.5 h-3.5') + '</span>')
      + '<button type="button" data-colf="team" aria-haspopup="dialog" class="inline-flex shrink-0 items-center gap-1.5 h-8 rounded-full border px-3 text-[13px] font-medium whitespace-nowrap ' + (st.f.team ? 'border-gray-900 bg-gray-900 text-white' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50') + '">'
      + 'Team' + ic(D.chev, 'w-3.5 h-3.5') + '</button>'
      + '</div>'
      + '<div class="hidden lg:flex ml-auto items-center gap-2">' + actionsHtml() + '</div>'
      + '</div>'
      + filterChips()
      + '<div class="mt-4 flex items-center text-[13px] text-gray-500"><span>' + (st.data.loading ? 'Filtering…' : list.length ? 'Showing ' + (from + 1) + '-' + (from + rows.length) + ' of ' + list.length + (st.data.total > all.length ? ' (filtered from ' + st.data.total + ')' : '') : 'No page matches') + '</span>'
      + '<button type="button" data-sort aria-haspopup="menu" class="ml-auto inline-flex items-center gap-1.5 hover:text-gray-800">' + ic(D.sort, 'w-3.5 h-3.5') + '<span class="hidden sm:inline">Sort</span><span class="inline-flex items-center gap-1 font-medium text-gray-800">' + esc(SORTS[st.sort][0]) + ic(D.chev, 'w-3.5 h-3.5') + '</span></button></div>';

    // Desktop table.
    html += '<div class="hidden lg:block mt-2.5 rounded-2xl border border-gray-200 bg-white shadow-sm shadow-gray-900/[.03]" role="table" aria-label="Pages">'
      + '<div role="row" class="' + COLS + ' h-11 px-4 border-b border-gray-200 bg-gray-50/70 rounded-t-2xl text-[11.5px] font-semibold uppercase tracking-wide text-gray-500">'
      + '<span class="pl-1" role="columnheader"><button type="button" data-select-page aria-label="Select the pages shown">' + U.cbx(pageSel, !pageSel && someSel) + '</button></span>'
      + '<span role="columnheader">' + sortHead('name', 'Page') + '</span><span role="columnheader" class="flex items-center">' + sortHead('active', 'Bot') + colf('active', 'Bot') + '</span>'
      + '<span role="columnheader" class="flex items-center">Type' + colf('page_type', 'Type') + '</span>'
      + '<span role="columnheader" class="flex items-center whitespace-nowrap">Bot type' + colf('type', 'Bot type') + '</span><span role="columnheader" class="flex items-center">Flow' + colf('flow', 'Flow') + '</span>'
      + '<span role="columnheader" class="flex items-center">' + sortHead('problems', 'Status') + colf('status', 'Status') + '</span><span role="columnheader" class="flex items-center">Product' + colf('product', 'Product') + '</span>'
      + '<span role="columnheader" class="flex items-center" title="From the stored AI analysis of the page (no AI call here)">Pricing (AI)</span>'
      + '<span role="columnheader" class="flex items-center justify-end text-right">' + sortHead('chats', 'Chats today') + colf('today', 'Chats today') + '</span><span role="columnheader" class="flex items-center">' + sortHead('edited', 'Last edited') + colf('edited', 'Last edited') + '</span><span></span></div>'
      + (rows.length ? rows.map(row).join('') : '<div class="px-6 py-10 text-center text-sm text-gray-500">No page matches the search and filters.</div>')
      + '</div>';

    // Phone cards.
    html += '<div class="lg:hidden mt-3 space-y-3">' + (rows.length ? rows.map(card).join('') : '<div class="rounded-2xl border border-gray-200 bg-white px-4 py-8 text-center text-sm text-gray-500">No page matches the search and filters.</div>') + '</div>';

    if (last > 1) {
      html += '<div class="mt-4 flex items-center justify-center gap-2 text-sm">'
        + '<button type="button" data-goto="' + (st.page - 1) + '" class="' + U.btn.ghost + '" ' + (st.page <= 1 ? 'disabled' : '') + '>' + ic(D.back) + 'Previous</button>'
        + '<span class="px-2 text-gray-500">Page ' + st.page + ' of ' + last + '</span>'
        + '<button type="button" data-goto="' + (st.page + 1) + '" class="' + U.btn.ghost + '" ' + (st.page >= last ? 'disabled' : '') + '>Next' + ic(D.right) + '</button></div>';
    }
    var hadFocus = document.activeElement && document.activeElement.id === 'cbp-q', caret = hadFocus ? document.activeElement.selectionStart : 0;
    root.innerHTML = html;
    if (hadFocus) { var q = document.getElementById('cbp-q'); q.focus(); try { q.setSelectionRange(caret, caret); } catch (e) { /* type=search */ } }
    bulkBar();
  }

  // ---- Column filters (spec 421b amendment 1 B) ----
  var FUNNEL = '<svg viewBox="0 0 20 20" fill="currentColor" class="w-3.5 h-3.5" aria-hidden="true"><path d="M3 4h14l-5.5 6.5V16l-3 1.5v-7z"/></svg>';
  var STATUS = {ready: 'Ready', problem: 'Has problems', no_flow: 'No flow'};
  var statusLabel = function (v) { return STATUS[v] || (v.charAt(0).toUpperCase() + v.slice(1)); };
  // Spec 424: the page's type, Orders or Appointments.
  var typeLabel = function (v) { return ((st.data && st.data.page_types) || {orders: 'Orders', appointments: 'Appointments'})[v] || v; };
  var typePill = function (v) { return '<span class="inline-flex items-center rounded-full px-1.5 py-0.5 text-[12px] font-medium whitespace-nowrap ' + (v === 'appointments' ? 'bg-violet-50 text-violet-700 ring-1 ring-violet-200' : 'bg-gray-100 text-gray-700 ring-1 ring-gray-200') + '">' + esc(typeLabel(v || 'orders')) + '</span>'; };
  var colOn = function (col) { return col === 'today' ? ('today_min' in st.f || 'today_max' in st.f) : col === 'edited' ? ('by' in st.f || 'since' in st.f) : col in st.f; };
  function colf(col, label) {
    return '<button type="button" data-colf="' + col + '" aria-haspopup="dialog" aria-label="Filter ' + esc(label) + '" title="Filter ' + esc(label) + '" class="ml-1 w-6 h-6 grid place-items-center rounded-md hover:bg-gray-200/70 ' + (colOn(col) ? 'text-blue-700 bg-blue-100' : 'text-gray-400') + '">' + FUNNEL + '</button>';
  }
  function filterChips() {
    var f = st.f, chips = [];
    var add = function (key, text) { chips.push('<button type="button" data-fclear="' + key + '" aria-label="Remove the filter ' + esc(text) + '" class="inline-flex shrink-0 items-center gap-1.5 h-7 rounded-full border border-blue-200 bg-blue-50 pl-3 pr-2 text-[12.5px] font-medium text-blue-800 hover:bg-blue-100">' + esc(text) + '<span aria-hidden="true" class="text-blue-500">×</span></button>'); };
    if (f.active) add('active', 'Bot: ' + f.active);
    if (f.page_type) add('page_type', 'Type: ' + typeLabel(f.page_type));
    if (f.type) add('type', 'Bot type: ' + f.type.join(', '));
    if (f.flow) add('flow', 'Flow: ' + f.flow.join(', '));
    if (f.status) add('status', 'Status: ' + statusLabel(f.status));
    if (f.product) add('product', 'Product: ' + f.product);
    if (f.team) add('team', 'Team: ' + f.team.join(', '));
    if (f.today_min || f.today_max) add('today', 'Chats today: ' + (f.today_min || '0') + (f.today_max ? '-' + f.today_max : '+'));
    if (f.by) add('by', 'Edited by: ' + f.by);
    if (f.since) add('since', 'Edited since: ' + f.since);
    if (!chips.length) return '';
    return '<div class="mt-3 flex flex-wrap items-center gap-1.5" aria-label="Column filters">' + chips.join('')
      + (chips.length > 1 ? '<button type="button" data-fclear="all" class="ml-1 text-[12.5px] font-medium text-gray-500 hover:text-gray-800 underline">Clear all</button>' : '') + '</div>';
  }
  function clearFilter(key) {
    if (key === 'all') { st.f = {}; setFilter('active', null); return; }
    if (key === 'today') { delete st.f.today_min; setFilter('today_max', null); return; }
    setFilter(key, null);
  }
  function colFilter(col) {
    var fc = st.data.facets || {}, f = st.f, body = '';
    var picks = function (name, list) {
      var cur = f[name] || [];
      return list.length ? '<div class="max-h-[50vh] overflow-y-auto space-y-1">' + list.map(function (v) {
        return '<label class="flex items-center gap-2.5 rounded-lg px-2 py-1.5 hover:bg-gray-50 text-sm"><input type="checkbox" data-fv="' + esc(v) + '"' + (cur.indexOf(v) !== -1 ? ' checked' : '') + ' class="w-4 h-4"><span class="break-words">' + esc(v) + '</span></label>';
      }).join('') + '</div>' : '<p class="text-sm text-gray-500">Nothing to pick.</p>';
    };
    var radios = function (name, list) {
      return '<div class="space-y-1">' + [['', 'Any']].concat(list).map(function (o) {
        return '<label class="flex items-center gap-2.5 rounded-lg px-2 py-1.5 hover:bg-gray-50 text-sm"><input type="radio" name="fr" data-fv="' + esc(o[0]) + '"' + ((f[name] || '') === o[0] ? ' checked' : '') + ' class="w-4 h-4">' + esc(o[1]) + '</label>';
      }).join('') + '</div>';
    };
    var input = function (attr, type, value, label) { return '<label class="block text-[13px] font-medium text-gray-700">' + label + '<input ' + attr + ' type="' + type + '" value="' + esc(value || '') + '" class="mt-1 w-full h-10 rounded-lg border border-gray-300 px-3 text-sm"></label>'; };
    var title = {active: 'Bot', page_type: 'Type', type: 'Bot type', flow: 'Flow', status: 'Status', product: 'Product', team: 'Team', today: 'Chats today', edited: 'Last edited'}[col];
    if (col === 'active') body = radios('active', [['on', 'Bot on'], ['off', 'Bot off']]);
    if (col === 'page_type') body = radios('page_type', [['orders', typeLabel('orders')], ['appointments', typeLabel('appointments')]]);
    if (col === 'type' || col === 'flow' || col === 'team') body = picks(col, fc[col] || []);
    if (col === 'status') body = radios('status', (fc.status || ['ready', 'problem', 'no_flow']).map(function (v) { return [v, statusLabel(v)]; }));
    if (col === 'product') body = input('data-ft="product"', 'search', f.product, 'Name, price or item contains');
    if (col === 'today') body = '<div class="grid grid-cols-2 gap-3">' + input('data-ft="today_min" min="0"', 'number', f.today_min, 'At least') + input('data-ft="today_max" min="0"', 'number', f.today_max, 'At most') + '</div>';
    if (col === 'edited') body = '<label class="block text-[13px] font-medium text-gray-700">By<select data-ft="by" class="mt-1 w-full h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm"><option value="">Anyone</option>'
      + (fc.by || []).map(function (n) { return '<option' + (f.by === n ? ' selected' : '') + '>' + esc(n) + '</option>'; }).join('') + '</select></label><div class="mt-3">' + input('data-ft="since"', 'date', f.since, 'Since') + '</div>';
    var d = U.dialog(U.dialogHead(FUNNEL.replace('w-3.5 h-3.5', 'w-5 h-5'), 'Filter: ' + title, 'Combines with the search, the chips and the other filters.')
      + '<div class="p-5">' + body + '</div><div class="flex items-center gap-2 border-t border-gray-200 px-5 py-3"><button type="button" data-fclr class="' + U.btn.ghost + '">Clear</button>'
      + '<button type="button" data-close class="' + U.btn.ghost + ' ml-auto">Cancel</button><button type="button" data-fapply class="' + U.btn.primary + '">Apply</button></div>', {width: 'max-w-[420px]'});
    d.box.querySelector('[data-fclr]').addEventListener('click', function () { d.close(); clearFilter(col === 'edited' ? 'by' : col); if (col === 'edited') clearFilter('since'); });
    d.box.querySelector('[data-fapply]').addEventListener('click', function () {
      var q = function (sel) { return d.box.querySelector(sel); };
      if (col === 'type' || col === 'flow' || col === 'team') st.f[col] = Array.prototype.filter.call(d.box.querySelectorAll('[data-fv]'), function (b) { return b.checked; }).map(function (b) { return b.dataset.fv; });
      if (col === 'active' || col === 'status' || col === 'page_type') { var r = d.box.querySelector('[data-fv]:checked'); st.f[col] = r ? r.dataset.fv : ''; }
      ['product', 'today_min', 'today_max', 'by', 'since'].forEach(function (k) { if (q('[data-ft="' + k + '"]')) st.f[k] = q('[data-ft="' + k + '"]').value.trim(); });
      Object.keys(st.f).forEach(function (k) { if (st.f[k] === '' || (Array.isArray(st.f[k]) && !st.f[k].length)) delete st.f[k]; });
      d.close();
      setFilter('__none', null);
    });
  }

  function sortHead(key, label) {
    return '<button type="button" data-sort-by="' + key + '" class="inline-flex items-center gap-1 uppercase ' + (st.sort === key ? 'text-gray-800' : '') + '">' + label + (st.sort === key ? ic(D.down, 'w-3 h-3') : '') + '</button>';
  }

  function actionsHtml() {
    return (canSetUp() && cfg.tableUrl ? '<a href="' + esc(tableUrl('open=add-page')) + '" class="' + U.btn.primary + '">' + ic(D.plus) + 'Page</a>' : '')
      + '<button type="button" data-tools aria-haspopup="menu" class="' + U.btn.ghost + '">' + ic(D.dots) + 'Tools</button>';
  }

  function head(n) {
    return '<div class="flex items-center gap-3">'
      + '<h1 class="text-[22px] lg:text-[26px] font-semibold tracking-tight">Page settings</h1>'
      + (n != null ? '<span class="rounded-full bg-gray-200/70 px-2.5 py-0.5 text-[13px] font-medium text-gray-600">' + n + '<span class="hidden sm:inline"> pages</span></span>' : '')
      + '<button type="button" data-help aria-haspopup="dialog" aria-label="Help" class="w-6 h-6 grid place-items-center rounded-full border border-gray-300 bg-white text-[12px] font-semibold text-gray-500 hover:bg-gray-50">?</button>'
      + '<div class="lg:hidden ml-auto flex gap-2">' + (n != null ? actionsHtml() : '') + '</div>'
      + '</div>';
  }

  function product(p) {
    var pr = p.product || {};
    if (!pr.name && !pr.price) return '<span class="text-[13px] text-gray-400">Not set</span>';
    return '<div class="min-w-0"><div class="line-clamp-2 break-words text-[13px] font-medium text-gray-800" title="' + esc(pr.name || '') + '">' + esc(pr.name || '-') + '</div><div class="truncate text-xs text-gray-500">' + esc(pr.price || '')
      + (pr.options > 1 ? '<span class="text-gray-300"> · </span>' + pr.options + ' options' : '') + '</div></div>';
  }
  // Spec 457: the pricing check cell (read only; red lines are the checks, the hover of an amount is its quote).
  function pricingCell(pr) {
    return '<div class="min-w-0 text-[12px] leading-[1.35]">' + pricingLines(pr).map(function (l) {
      return '<div class="break-words ' + (l.tone === 'red' ? 'font-medium text-red-700' : l.tone === 'amber' ? 'text-amber-800' : l.tone === 'muted' ? 'text-gray-400' : 'text-gray-700') + '"' + (l.title ? ' title="' + esc(l.title) + '"' : '') + '>' + esc(l.text) + '</div>';
    }).join('') + '</div>';
  }
  function maxToday() { return Math.max(1, Math.max.apply(null, st.data.pages.map(function (p) { return p.today || 0; }))); }

  function row(p) {
    var sel = st.selected.has(p.page), pct = Math.round((p.today || 0) / maxToday() * 100);
    var ed = p.edited || {};
    return '<div role="row" data-row="' + esc(p.page) + '" class="group relative ' + COLS + ' min-h-[60px] py-2 px-4 border-b border-gray-100 last:border-0 cursor-pointer ' + (sel ? 'bg-blue-50/70' : 'hover:bg-gray-50') + '">'
      + (sel ? '<span class="absolute left-0 inset-y-0 w-[3px] bg-blue-600"></span>' : '')
      + '<span class="pl-1" role="cell"><button type="button" data-select="' + esc(p.page) + '" aria-pressed="' + sel + '" aria-label="Select ' + esc(p.page) + '">' + U.cbx(sel) + '</button></span>'
      + '<div role="cell" class="flex items-center gap-3 min-w-0">' + U.avatar(p.page)
      + '<div class="min-w-0"><div class="flex items-start gap-1.5"><a href="' + esc(editorUrl(p)) + '" title="' + esc(p.page) + '" class="line-clamp-2 break-words text-[14px] font-semibold text-gray-900 hover:underline decoration-gray-300 underline-offset-2">' + esc(p.page) + '</a>' + (p.page_id ? U.fb('w-3.5 h-3.5') : '') + '</div>'
      + '<div class="text-[11.5px] text-gray-400 font-mono tracking-tight whitespace-nowrap">' + esc(p.page_id || 'No page ID') + '</div></div></div>'
      + '<span role="cell">' + U.botPill(p.active) + '</span>'
      + '<span role="cell" class="min-w-0">' + typePill(p.page_type) + '</span>'
      + '<span role="cell" class="min-w-0 text-[13px] text-gray-700 break-words">' + esc(p.bot_type || p.replies_via || '-') + '</span>'
      + '<span role="cell" class="flex min-w-0 items-start gap-1.5 text-[13px] ' + (p.flow ? 'text-gray-700' : 'text-gray-400') + '">' + (p.flow ? '<span class="mt-0.5 text-gray-400">' + ic(D.flow, 'w-3.5 h-3.5') + '</span><span class="line-clamp-2 break-words" title="' + esc(p.flow) + '">' + esc(p.flow) + '</span>' : 'None') + '</span>'
      + '<span role="cell" class="min-w-0">' + U.statusCell(p.status, p.active) + '</span>'
      + '<div role="cell" class="min-w-0">' + product(p) + '</div>'
      + '<div role="cell" class="min-w-0">' + pricingCell(p.pricing) + U.pricingHistoryLink(p) + '</div>'
      + '<div role="cell" class="text-right">' + (p.today ? '<div class="text-[14px] font-semibold tabular-nums text-gray-900">' + p.today + '</div><div class="ml-auto mt-1 h-1 w-14 rounded-full bg-gray-100 overflow-hidden"><div class="h-full rounded-full bg-emerald-400" style="width:' + pct + '%"></div></div>' : '<span class="text-[14px] text-gray-300">0</span>') + '</div>'
      + '<div role="cell" class="min-w-0 text-[13px] text-gray-700">' + (ed.at ? esc(U.ago(ed.at)) + '<div class="truncate text-xs text-gray-400">by ' + esc(ed.by) + '</div>' : '<span class="text-gray-400">-</span>') + '</div>'
      + '<div role="cell" class="flex items-center justify-end">'
      + '<span class="text-gray-300 group-hover:hidden group-focus-within:hidden">' + ic(D.right) + '</span>'
      + '<span class="absolute right-3 top-1/2 -translate-y-1/2 hidden group-hover:flex group-focus-within:flex items-center gap-1.5 rounded-xl bg-white/95 pl-2 py-1 shadow-sm ring-1 ring-gray-200">'
      + '<a href="' + esc(editorUrl(p)) + '" class="inline-flex items-center h-8 px-3 rounded-lg bg-gray-900 text-white text-[13px] font-medium hover:bg-gray-700">Open</a>'
      + '<button type="button" data-copy="' + esc(p.page) + '" title="Copy values" aria-label="Copy values of ' + esc(p.page) + '" class="w-8 h-8 grid place-items-center rounded-lg text-gray-500 border border-gray-200 bg-white hover:bg-gray-50">' + ic(D.copy) + '</button>'
      + '<button type="button" data-more="' + esc(p.page) + '" aria-haspopup="menu" title="More" aria-label="More for ' + esc(p.page) + '" class="w-8 h-8 grid place-items-center rounded-lg text-gray-500 border border-gray-200 bg-white hover:bg-gray-100">' + ic(D.dots) + '</button>'
      + '</span></div></div>';
  }

  function card(p) {
    var ed = p.edited || {}, sel = st.selected.has(p.page), prob = p.status && p.status.count > 0;
    return '<div data-row="' + esc(p.page) + '" class="rounded-2xl border ' + (sel ? 'border-blue-400 ring-2 ring-blue-100' : prob ? 'border-orange-200' : 'border-gray-200') + ' bg-white p-4 shadow-sm shadow-gray-900/[.03]">'
      + '<div class="flex items-center gap-3"><button type="button" data-select="' + esc(p.page) + '" aria-pressed="' + sel + '" aria-label="Select ' + esc(p.page) + '" class="-ml-1 p-1">' + U.cbx(sel) + '</button>'
      + U.avatar(p.page, 'w-10 h-10 text-[13px] rounded-xl')
      + '<a href="' + esc(editorUrl(p)) + '" class="min-w-0 flex-1"><div class="flex items-center gap-1.5"><span class="truncate text-[15px] font-semibold">' + esc(p.page) + '</span>' + (p.page_id ? U.fb('w-3.5 h-3.5') : '') + '</div><div class="text-[11.5px] text-gray-400 font-mono">' + esc(p.page_id || 'No page ID') + '</div></a>'
      + U.botPill(p.active) + '</div>'
      + (prob ? '<div class="mt-3">' + U.statusCell(p.status, p.active) + '</div>' : '')
      + '<a href="' + esc(editorUrl(p)) + '" class="mt-3 grid grid-cols-2 gap-x-4 gap-y-2.5 pt-3 border-t border-gray-100 text-[13px]">'
      + '<div class="min-w-0"><div class="text-[11px] uppercase tracking-wide text-gray-400 font-semibold">Flow</div><div class="line-clamp-2 break-words ' + (p.flow ? 'text-gray-800' : 'text-gray-400') + '">' + esc(p.flow || 'None') + '</div></div>'
      + '<div class="min-w-0"><div class="text-[11px] uppercase tracking-wide text-gray-400 font-semibold">Type</div><div class="mt-0.5">' + typePill(p.page_type) + '</div></div>'
      + '<div class="min-w-0"><div class="text-[11px] uppercase tracking-wide text-gray-400 font-semibold">Bot type</div><div class="truncate text-gray-800">' + esc(p.bot_type || p.replies_via || '-') + '</div></div>'
      + '<div class="min-w-0"><div class="text-[11px] uppercase tracking-wide text-gray-400 font-semibold">Product</div><div class="truncate text-gray-800">' + esc((p.product || {}).price || (p.product || {}).name || 'Not set') + '</div></div>'
      + '<div><div class="text-[11px] uppercase tracking-wide text-gray-400 font-semibold">Chats today</div><div class="font-semibold tabular-nums ' + (p.today ? 'text-gray-900' : 'text-gray-300') + '">' + (p.today || 0) + '</div></div>'
      + '<div class="min-w-0"><div class="text-[11px] uppercase tracking-wide text-gray-400 font-semibold">Last edited</div><div class="truncate text-gray-700">' + (ed.at ? esc(U.ago(ed.at)) + ' <span class="text-gray-400">by ' + esc(ed.by) + '</span>' : '-') + '</div></div>'
      + '</a>'
      + '<div class="mt-2.5 min-w-0"><div class="text-[11px] uppercase tracking-wide text-gray-400 font-semibold">Pricing (AI)</div>' + pricingCell(p.pricing) + U.pricingHistoryLink(p) + '</div>'
      + '<div class="mt-3 flex gap-2"><button type="button" data-copy="' + esc(p.page) + '" class="' + U.btn.ghost + ' flex-1 justify-center">' + ic(D.copy) + 'Copy values</button>'
      + '<button type="button" data-more="' + esc(p.page) + '" aria-haspopup="menu" aria-label="More for ' + esc(p.page) + '" class="' + U.btn.ghost + ' px-2.5">' + ic(D.dots) + '</button></div>'
      + '</div>';
  }

  var bar = null;
  function bulkBar() {
    var n = st.selected.size;
    if (!n) { if (bar) { bar.remove(); bar = null; } return; }
    if (!bar) { bar = document.createElement('div'); document.body.appendChild(bar); }
    var b = function (attr, t) { return '<button type="button" ' + attr + ' class="inline-flex items-center gap-1.5 h-9 px-3 rounded-lg whitespace-nowrap text-[13px] font-medium text-white/90 hover:bg-white/10 disabled:opacity-40">' + t + '</button>'; };
    var sep = '<span class="w-px h-5 bg-white/15 mx-1 shrink-0"></span>';
    bar.className = 'fixed bottom-4 lg:bottom-6 left-1/2 -translate-x-1/2 z-40 flex max-w-[calc(100vw-1rem)] items-center gap-1 overflow-x-auto rounded-2xl bg-gray-900 pl-4 pr-2 py-2 shadow-2xl shadow-gray-900/40 ring-1 ring-white/10';
    bar.setAttribute('role', 'toolbar');
    bar.setAttribute('aria-label', 'Selected pages');
    bar.innerHTML = '<span class="whitespace-nowrap text-[13px] font-semibold text-white mr-2">' + n + ' selected</span>' + sep
      + (canSetUp() ? b('data-bulk="on"', '<span class="w-1.5 h-1.5 rounded-full bg-emerald-400"></span>Bot on') + b('data-bulk="off"', '<span class="w-1.5 h-1.5 rounded-full bg-gray-400"></span>Bot off') : '')
      + b('data-bulk="via" aria-haspopup="menu"', 'Replies via' + ic(D.chev, 'w-3.5 h-3.5')) + sep
      + b('data-bulk="copy"', ic(D.copy) + 'Copy values') + b('data-bulk="paste"', ic(D.paste) + 'Paste into selected') + sep
      + (window.CbGenerate && cfg.generate === '1' ? b('data-bulk="generate"', '<span aria-hidden="true">✨</span>Generate') + sep : '')
      + '<button type="button" data-bulk="clear" aria-label="Clear the selection" class="w-9 h-9 shrink-0 grid place-items-center rounded-lg text-white/70 hover:bg-white/10">' + ic(D.x) + '</button>';
  }

  // ---- Actions ----
  var byName = function (name) { return st.data.pages.find(function (p) { return p.page === name; }); };

  function copyRows(pages) {
    // Amendment 421-4: two calls at a time at most, under the bot's limit of calls a minute, with progress; rows in order.
    var rows = [], fail = 0;
    var tell = pages.length > 3 ? function (n, all) { U.toast('Reading ' + n + ' of ' + all + ' pages' + String.fromCharCode(8230)); } : null;
    return U.pool(pages, function (p) { return api('row', 'GET', {page: p.page_id || p.page}); }, {progress: tell}).then(function (answers) {
      answers.forEach(function (r) { if (r && r.ok) rows.push(r.data.text); else fail++; });
      if (!rows.length) { U.toast('Nothing was copied.', 'error'); return; }
      return U.copyText(rows.join('\n')).then(function (ok) {
        if (!ok) { U.toast('The browser did not allow copying.', 'error'); return; }
        U.toast('Copied ' + U.plural(rows.length, 'row') + (fail ? ' (' + fail + ' could not be read)' : '') + '. Paste in Google Sheets or in Paste values.');
      });
    });
  }

  function connections(p) {
    if (cfg.tableUrl) { location.href = tableUrl('connections=' + encodeURIComponent(p.page)); return; }
    location.href = editorUrl(p) + '#overview';
  }

  function more(anchor, p) {
    U.menu(anchor, [
      {icon: ic(D.paste), label: 'Paste values into…', href: editorUrl(p) + '?paste=1'},
      {icon: ic(D.eye), label: 'Preview', run: function () { U.previewDialog(api, p); }},
      canSetUp() ? {icon: ic(D.link), label: 'Connections', run: function () { connections(p); }} : null,
      {icon: ic(D.hist), label: 'History', run: function () { U.historyDialog(api, p); }}
    ].filter(function (x, i, a) { return x !== null || false; }), {width: 'w-60'});
  }

  function tools(anchor) {
    var t = function (q) { return tableUrl(q); };
    var items = [
      {icon: ic(D.plus), label: 'Column', run: addColumn},
      t('changes=') ? {icon: ic(D.hist), label: 'Changes', href: t('changes=')} : null,
      null,
      t('open=ai-site') ? {icon: ic(D.sparkle), label: 'AI default', href: t('open=ai-site')} : null,
      t('open=ai-compare') ? {icon: ic(D.eye), label: 'Compare AI', href: t('open=ai-compare')} : null,
      cfg.aiKeysUrl ? {icon: ic(D.key), label: 'AI keys', href: cfg.aiKeysUrl} : null,
      null,
      cfg.webhooksUrl ? {icon: ic(D.hook), label: 'Webhooks', href: cfg.webhooksUrl} : null,
      cfg.tableStepsUrl ? {icon: ic(D.list), label: 'Table steps', href: cfg.tableStepsUrl} : null,
      cfg.promos === '1' && t('open=promos') ? {icon: ic(D.tag), label: 'Re-analyse promos', note: st.data.pages.length + ' pages', href: t('open=promos')} : null,
      t('') ? {icon: ic(D.table), label: 'Table view (old grid)', href: t('')} : null
    ];
    // No empty groups, no divider first or last, no two dividers together.
    var out = [];
    items.forEach(function (it) { if (it === null) { if (out.length && out[out.length - 1] !== null) out.push(null); } else out.push(it); });
    if (out[out.length - 1] === null) out.pop();
    U.menu(anchor, out, {width: 'w-72'});
  }

  // Spec 424: a new column has a Used for (Orders, Appointments or Both): the editor shows it on pages of that type.
  // Amendment 424-1: a name that exists is left as it is; the CEO or Owner changes its Used for with the Change button
  // (this company only).
  function addColumn() {
    var USED = {both: 'Both', orders: 'Orders', appointments: 'Appointments'};
    var d = U.dialog(U.dialogHead(ic(D.plus, 'w-5 h-5'), 'Add a column', 'Added to every page, empty. Fill it in on each page (Overview tab).')
      + '<div class="p-5 space-y-4"><label class="block text-[13px] font-medium text-gray-700">Name<input data-cname maxlength="100" class="mt-1 w-full h-10 rounded-lg border border-gray-300 px-3 text-sm"></label>'
      + '<label class="block text-[13px] font-medium text-gray-700">Used for<select data-cused class="mt-1 w-full h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm"><option value="both">Both</option><option value="orders">Orders pages</option><option value="appointments">Appointments pages</option></select></label>'
      + '<p data-cnote class="text-xs text-gray-500">The page editor shows the column on pages of that type. Used for is your company\'s own choice.</p></div>'
      + '<div class="flex items-center gap-2 border-t border-gray-200 px-5 py-3"><button type="button" data-close class="' + U.btn.ghost + ' ml-auto">Cancel</button>'
      + '<button type="button" data-cchange hidden class="' + U.btn.primary + '">Change Used for</button>'
      + '<button type="button" data-cadd class="' + U.btn.primary + '">' + ic(D.plus) + 'Add column</button></div>', {width: 'max-w-[440px]'});
    var nameEl = d.box.querySelector('[data-cname]'), note = d.box.querySelector('[data-cnote]'), change = d.box.querySelector('[data-cchange]'), add = d.box.querySelector('[data-cadd]');
    nameEl.focus();
    nameEl.addEventListener('input', function () { change.hidden = true; add.hidden = false; });
    d.box.querySelector('[data-cadd]').addEventListener('click', function () {
      var name = nameEl.value.trim(), used = d.box.querySelector('[data-cused]').value;
      if (!name) { nameEl.focus(); return; }
      api('column', 'POST', {name: name, used_for: used}).then(function (r) {
        if (!r.ok) { U.toast(r.data.error || 'The column was not added.', 'error'); return; }
        if (r.data.exists) {
          // Already a column: nothing changed.
          note.className = 'text-xs text-amber-800 bg-amber-50 rounded-lg px-3 py-2';
          note.textContent = '"' + (r.data.label || name) + '" is already a column, used for ' + USED[r.data.used_for || 'both'] + '. Nothing was changed.'
            + (canSetUp() ? ' To make it ' + USED[used] + ', press Change Used for.' : ' Only the CEO or Owner can change what it is used for.');
          change.hidden = !canSetUp() || r.data.used_for === used;
          add.hidden = !change.hidden;
          return;
        }
        d.close();
        U.toast('Column "' + (r.data.label || name) + '" (' + USED[r.data.used_for || used] + ') added. Fill it in on each page (Overview tab).');
        load();
      });
    });
    change.addEventListener('click', function () {
      var name = nameEl.value.trim(), used = d.box.querySelector('[data-cused]').value;
      api('column', 'POST', {name: name, used_for: used, change: true}).then(function (r) {
        if (!r.ok) { U.toast(r.data.error || 'Nothing was changed.', 'error'); return; }
        d.close();
        U.toast('"' + (r.data.label || name) + '" is now used for ' + USED[r.data.used_for || used] + '.');
        load();
      });
    });
  }
  function help(anchor) {
    var d = U.dialog(U.dialogHead(ic(D.doc, 'w-5 h-5'), 'Page settings', 'What the bot of each page says and does') +
      '<div class="p-6 space-y-3 text-sm leading-relaxed text-gray-700">'
      + '<p>Each row is a Facebook page with a Botcake ID and token. <b>On</b> with a flow: the bot answers. On without a flow: chats are only received. <b>Off</b>: chats are not kept.</p>'
      + '<p><b>Open</b> a page to edit its product, messages, follow-ups, after order, comments and AI prompts. Nothing goes live until you press Save there; every change is kept in History with who made it.</p>'
      + '<p><b>Copy values</b> copies the whole row for Google Sheets. <b>Paste values</b> takes a Sheets row or a copied row, or values from another page, and shows each change before it is applied.</p>'
      + '<p><b>Pricing (AI)</b> is what the page tells the customer about money: price, SF, misc fee and total, and the first of Main flow, Loop 1, 2 and 3 that states the SF or a misc fee. Red lines: the total is not the page\'s COD (PRICE), the amounts do not add up, or stages state different amounts. It is read from the stored AI analysis (daily, and after a save), never asked when the list opens.</p>'
      + '<p>Tick pages for the bulk bar: Bot on or off, Replies via, Copy values and Paste into selected. Tools has the old wide table and the AI and webhook settings.</p>'
      + '<p>You see the pages of your company' + (cfg.teamScoped === '1' ? ' that your team handles' : '') + '.</p></div>', {width: 'max-w-[560px]'});
    return d;
  }

  function bulk(kind, anchor) {
    var pages = st.data.pages.filter(function (p) { return st.selected.has(p.page); });
    if (kind === 'clear') { st.selected.clear(); render(); return; }
    if (kind === 'copy') { copyRows(pages); return; }
    if (kind === 'paste') { pasteInto(pages); return; }
    if (kind === 'generate') { window.CbGenerate.bulk(api, pages, editorUrl); return; }
    if (kind === 'via') {
      U.menu(anchor, Object.keys(st.data.providers || {}).map(function (k) {
        return {label: st.data.providers[k], run: function () { setVia(pages, k); }};
      }), {width: 'w-56'});
      return;
    }
    if (kind === 'on' || kind === 'off') setActive(pages, kind === 'on');
  }

  function setActive(pages, on) {
    if (!window.confirm((on ? 'Switch the bot on for ' : 'Switch the bot off for ') + U.plural(pages.length, 'page') + '?' + (on ? ' This writes the chat block of each page.' : ''))) return;
    var done = 0, errors = [];
    pages.reduce(function (chain, p) {
      return chain.then(function () {
        return api('active', 'POST', {page: p.page_id || p.page, on: on}).then(function (r) {
          if (r.status === 409 && r.data.needs_confirm) {
            if (!window.confirm(p.page + ': ' + (r.data.message || r.data.error || 'This page is used by another site. Switch on anyway?'))) { errors.push(p.page + ': skipped'); return; }
            return api('active', 'POST', {page: p.page_id || p.page, on: on, confirm: true}).then(function (r2) { if (r2.ok && !r2.data.error) done++; else errors.push(p.page + ': ' + (r2.data.error || r2.status)); });
          }
          if (r.ok && !r.data.error) done++; else errors.push(p.page + ': ' + (r.data.error || r.status));
        });
      });
    }, Promise.resolve()).then(function () {
      U.toast((on ? 'Bot on' : 'Bot off') + ' for ' + U.plural(done, 'page') + (errors.length ? '. Not changed: ' + errors.join('; ') : '.'), errors.length ? 'error' : null);
      load();
    });
  }

  function setVia(pages, provider, confirm) {
    api('provider', 'POST', {pages: pages.map(function (p) { return p.page; }), provider: provider, confirm: !!confirm}).then(function (r) {
      if (r.status === 409 && (r.data.needs_confirm || r.data.confirm_block)) {
        if (window.confirm(r.data.message || r.data.error || 'Continue?')) setVia(pages, provider, true);
        return;
      }
      if (!r.ok) { U.toast(r.data.error || 'Replies via was not changed.', 'error'); return; }
      U.toast('Replies via ' + st.data.providers[provider] + ' for ' + U.plural(pages.length, 'page') + '.');
      load();
    });
  }

  /**
   * Paste into selected: one row for every ticked page, or one row per page (in the order shown, or matched by the
   * page name / page ID in the first columns of a copied row). Shows what changes, then saves through the bulk save
   * of the old grid (every value of every page or none), with the history kept.
   */
  function pasteInto(pages) {
    var cols = st.data.row_columns || [];
    var d = U.dialog(U.dialogHead(ic(D.paste, 'w-5 h-5'), 'Paste into selected', 'Into ' + U.plural(pages.length, 'page') + '. You see every change before it is saved.')
      + '<div class="flex-1 min-h-0 overflow-y-auto px-6 py-5 space-y-4">'
      + '<label class="block text-[13px] font-medium text-gray-700">Paste rows copied from Google Sheets or from Copy values<textarea data-text rows="5" class="mt-1.5 w-full rounded-xl border border-gray-300 px-3.5 py-3 font-mono text-[12px] focus:outline-none focus:ring-2 focus:ring-blue-500/30" placeholder="One row for every page, or one row per page"></textarea></label>'
      + '<div class="flex flex-wrap items-center gap-x-8 gap-y-3"><label class="flex items-center gap-2.5 text-[13px] font-medium text-gray-700">Starting at field<select data-start class="h-9 rounded-lg border border-gray-300 bg-white px-2 text-sm">'
      + '<option value="auto" selected>Auto</option>' + cols.map(function (c) { return '<option value="' + esc(c.key) + '">' + esc(c.key === '_page' ? 'Page name (column A)' : c.label) + '</option>'; }).join('') + '</select></label>'
      + '<label class="flex items-center gap-2 text-[13px] text-gray-700"><input type="checkbox" data-blanks class="rounded border-gray-300"> Paste blanks as empty</label></div>'
      + '<div data-plan class="text-sm text-gray-500"></div></div>'
      + '<div class="flex items-center gap-3 px-6 h-16 border-t border-gray-200 shrink-0"><span data-note class="min-w-0 truncate text-[13px] text-gray-500">Saved at once, with the history kept.</span>'
      + '<button type="button" data-close class="' + U.btn.ghost + ' ml-auto">Cancel</button><button type="button" data-apply class="' + U.btn.primary + '" disabled>' + ic(D.check) + 'Save changes</button></div>', {width: 'max-w-[900px]', height: 'h-[80vh]'});
    var box = d.box, current = {}, plan = null, loaded = 0, failed = 0, ready = false;
    // Amendment 421-4: the preview is drawn again once every page's values are in (redo is a function declaration, so
    // it is there before the reads start), and nothing can be saved before that preview is shown.
    function redo() {
      var text = box.querySelector('[data-text]').value, out = box.querySelector('[data-plan]');
      plan = null;
      box.querySelector('[data-apply]').disabled = true;
      if (!ready) { out.innerHTML = '<p class="text-[13px] text-gray-500">Reading the values of the pages: ' + loaded + ' of ' + pages.length + String.fromCharCode(8230) + '</p>'; return; }
      if (failed) { out.innerHTML = '<p class="text-red-600">The values of ' + U.plural(failed, 'page') + ' could not be read, so nothing can be pasted. Close this and try again.</p>'; return; }
      if (!text.trim()) { out.textContent = ''; return; }
      var rows = P.parseTsv(text);
      var targets = pages.map(function (p) { return {page: p.page, cells: current[p.page] || {}}; });
      // Rows of Copy values name their page: put each on its page when every row names a ticked one.
      var names = function (r, p) { return r[0] === p.page || (p.page_id && (r[0] === p.page_id || r[1] === p.page_id)); };
      var named = rows.length > 1 && rows.every(function (r) { return pages.some(function (p) { return names(r, p); }); });
      if (named) targets = rows.map(function (r) { var p = pages.find(function (x) { return names(r, x); }); return {page: p.page, cells: current[p.page] || {}}; });
      var start = box.querySelector('[data-start]').value;
      if (start === 'auto') start = P.autoStart(text, pages, cols);
      var res = P.plan({text: text, columns: cols, targets: targets, startKey: start, blanksEmpty: box.querySelector('[data-blanks]').checked});
      if (res.error) { out.innerHTML = '<p class="text-red-600">' + esc(res.error) + '</p>'; return; }
      var skip = function (k) { return k.charAt(0) === '_' || k === 'flow' || k === 'shop_details'; };
      var ch = res.changes.filter(function (c) { return !skip(c.key); });
      var changed = ch.filter(function (c) { return c.status === 'changed'; }), flagged = ch.filter(function (c) { return c.status === 'flagged'; });
      plan = changed;
      out.innerHTML = '<p class="mb-2 text-[13px] text-gray-600"><b class="font-semibold text-gray-900">' + U.plural(changed.length, 'value') + '</b> will change on ' + U.plural(new Set(changed.map(function (c) { return c.page; })).size, 'page') + '.'
        + (flagged.length ? ' <span class="text-red-600">' + U.plural(flagged.length, 'value') + ' skipped: not an image link.</span>' : '') + (res.dropped ? ' ' + res.dropped + ' cells past the last field are left out.' : '') + '</p>'
        + '<div class="rounded-xl border border-gray-200 divide-y divide-gray-100">' + changed.slice(0, 200).map(function (c) {
          var segs = U.diff(c.old, c.value);
          return '<div class="grid grid-cols-[160px_1fr_1fr] gap-4 px-4 py-2"><div><div class="text-[13px] font-medium text-gray-900">' + esc(c.label) + '</div><div class="text-[11px] text-gray-400">' + esc(c.page) + '</div></div>'
            + '<div class="text-[13px] text-gray-500 line-clamp-2">' + U.diffHtml(segs, 'was') + '</div><div class="text-[13px] text-gray-800 line-clamp-2">' + U.diffHtml(segs, 'new') + '</div></div>';
        }).join('') + '</div>';
      box.querySelector('[data-apply]').disabled = !changed.length;
      box.querySelector('[data-apply]').innerHTML = ic(D.check) + 'Save ' + U.plural(changed.length, 'change');
    }
    // The current values of the ticked pages, for the "what changes" list: two reads at a time, with progress.
    redo();
    U.pool(pages, function (p) { return api('values', 'GET', {page: p.page_id || p.page}); }, {progress: function (n) { loaded = n; redo(); }}).then(function (answers) {
      answers.forEach(function (r, i) { if (r && r.ok) current[pages[i].page] = r.data.values; else failed++; });
      ready = true;
      redo();
    });
    box.addEventListener('input', redo);
    box.addEventListener('change', redo);
    box.querySelector('[data-apply]').addEventListener('click', function () {
      if (!ready || !plan || !plan.length) return;
      var b = this;
      b.disabled = true;
      api('cells', 'POST', {changes: plan.map(function (c) { return {page_name: c.page, key: c.key, value: c.value}; }), blanks_empty: true}).then(function (r) {
        if (!r.ok) { box.querySelector('[data-note]').innerHTML = '<span class="text-red-600">' + esc(r.data.error || 'Nothing was saved.') + '</span>'; b.disabled = false; return; }
        d.close();
        U.toast('Saved ' + U.plural(r.data.saved || 0, 'value') + ' on ' + U.plural(r.data.pages || 0, 'page') + '.');
        load();
      });
    });
  }

  // ---- Events ----
  root.addEventListener('input', function (e) {
    if (e.target.id === 'cbp-q') { st.q = e.target.value; st.page = 1; render(); }
  });
  root.addEventListener('click', function (e) {
    // Spec 421b (bug 4): U.hit, never closest(): the screen's own box carries data-generate and other settings.
    var t = e.target, x;
    if (U.hit(root, t, '[data-retry]')) { load(); return; }
    if ((x = U.hit(root, t, '[data-level-menu]'))) {
      e.stopPropagation();
      var lv = (st.data.levels || []);
      U.menu(x, [{label: 'Every problem', run: function () { st.filter = 'problems'; st.level = ''; st.page = 1; render(); }}].concat(lv.map(function (l) {
        var n = st.data.pages.filter(function (p) { return matches(p, 'filter') && (p.status.lines || []).some(function (z) { return z.level === l; }); }).length;
        return {icon: '<span class="inline-block w-2 h-2 rounded-full ' + ({red: 'bg-red-500', orange: 'bg-orange-500', yellow: 'bg-yellow-400', white: 'bg-gray-300'}[l] || 'bg-gray-300') + '"></span>', label: l.charAt(0).toUpperCase() + l.slice(1), note: String(n),
          run: function () { st.filter = 'problems'; st.level = l; st.page = 1; render(); }};
      })), {alignLeft: true, width: 'w-52'});
      return;
    }
    if ((x = U.hit(root, t, '[data-chip]'))) { st.filter = x.dataset.chip; if (st.filter !== 'problems') st.level = ''; st.page = 1; render(); return; }
    if ((x = U.hit(root, t, '[data-colf]'))) { if (st.data) colFilter(x.dataset.colf); return; }
    if ((x = U.hit(root, t, '[data-fclear]'))) { clearFilter(x.dataset.fclear); return; }
    if ((x = U.hit(root, t, '[data-sort]'))) {
      U.menu(x, Object.keys(SORTS).map(function (k) { return {label: SORTS[k][0], icon: st.sort === k ? ic(D.check) : '', run: function () { st.sort = k; render(); }}; }), {width: 'w-56'});
      return;
    }
    if ((x = U.hit(root, t, '[data-sort-by]'))) { st.sort = x.dataset.sortBy; render(); return; }
    if ((x = U.hit(root, t, '[data-goto]'))) { st.page = +x.dataset.goto; render(); window.scrollTo(0, 0); (root.closest('main') || window).scrollTo(0, 0); return; }
    if ((x = U.hit(root, t, '[data-tools]'))) { tools(x); return; }
    if (U.hit(root, t, '[data-help]')) { help(); return; }
    if ((x = U.hit(root, t, '[data-select-page]'))) {
      var list = shown().slice((st.page - 1) * PER, st.page * PER), all = list.every(function (p) { return st.selected.has(p.page); });
      list.forEach(function (p) { if (all) st.selected.delete(p.page); else st.selected.add(p.page); });
      render();
      return;
    }
    if ((x = U.hit(root, t, '[data-select]'))) { var n = x.dataset.select; if (st.selected.has(n)) st.selected.delete(n); else st.selected.add(n); render(); return; }
    if ((x = U.hit(root, t, '[data-pricing-history]'))) { e.preventDefault(); U.pricingHistoryDialog(api, byName(x.dataset.pricingHistory), pricingLines); return; }
    if ((x = U.hit(root, t, '[data-copy]'))) { copyRows([byName(x.dataset.copy)]); return; }
    if ((x = U.hit(root, t, '[data-more]'))) { more(x, byName(x.dataset.more)); return; }
    if (U.hit(root, t, 'a, button, input, select, textarea')) return;
    // A click elsewhere on a desktop row opens the page.
    if ((x = U.hit(root, t, '[role=row][data-row]'))) location.href = editorUrl(byName(x.dataset.row));
  });
  on(document, 'click', function (e) {
    var x = e.target.closest('[data-bulk]');
    if (x && bar && bar.contains(x)) bulk(x.dataset.bulk, x);
  });

  render();
  load();
  return function () { offs.forEach(function (f) { f(); }); if (bar) bar.remove(); U.closeMenus(); };
  }

  window.CbPagesList = {mount: mount, pricingLines: pricingLines};
  var el = document.getElementById('cbp-list');
  if (el && el.dataset.mount !== 'manual') mount(el);
})();
