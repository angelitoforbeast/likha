// Runs the component of /summary/overall (overallUI()) with a stand-in for the browser's address bar, history, storage and
// fetch. Argument 1: the rendered page. stdin: {now, search, storage, rows, steps}; a step is [method, ...args],
// ['set', key, value] (a checkbox: x-model, then its change), ['pick', from, to] (the date picker closes), ['back'],
// ['forward'], ['open'] (the current address loaded again), ['hold'] (answers wait) or ['release', ...order] (they come in
// that order). Prints the state after the first load and after each step. No assertion here: PHPUnit has them.
const fs = require('fs');
const vm = require('vm');

const html = fs.readFileSync(process.argv[2], 'utf8');
const main = [...html.matchAll(/<script(?![^>]*\bsrc=)[^>]*>([\s\S]*?)<\/script>/g)].map((m) => m[1]).find((s) => s.includes('function overallUI'));
if (!main) throw new Error('overallUI script not found');
const input = JSON.parse(fs.readFileSync(0, 'utf8'));

const RealDate = Date;
class FixedDate extends RealDate { constructor(...a) { if (a.length) super(...a); else super(input.now); } }

const entries = [input.search || ''];
let at = 0;
let popstate = [];
let requests = [];
let late = [];
let hold = false;
const store = { ...(input.storage || {}) };
const location = { pathname: '/summary/overall', get search() { return entries[at]; } };
const toSearch = (url) => { const i = url.indexOf('?'); return i < 0 ? '' : url.slice(i); };
const history = {
  pushState(_s, _t, url) { entries.splice(at + 1); entries.push(toSearch(url)); at++; },
  replaceState(_s, _t, url) { entries[at] = toSearch(url); },
};
let picker = null;
const window = {
  location,
  history,
  addEventListener: (type, fn) => { if (type === 'popstate') popstate.push(fn); },
  flatpickr: (_sel, options) => { picker = { options, input: {}, setDate() {} }; options.onReady([], '', picker); return picker; },
};
const answer = (query) => {
  const p = Object.fromEntries(new URLSearchParams(query));
  if (input.fail) throw new Error('network');
  const rows = (input.rows || {})[p.page_name + (p.view ? '|' + p.view : '')] || [];
  return { ok: true, headers: { get: () => '2026-10-20T10:00:00+08:00' }, json: async () => ({ ads_daily: JSON.parse(JSON.stringify(rows)) }) };
};
const ctx = {
  window, URLSearchParams, Date: FixedDate, console: { error: () => {} },
  document: { querySelector: () => ({ _flatpickr: picker }) },
  localStorage: { getItem: (k) => store[k] ?? null, setItem: (k, v) => { store[k] = String(v); } },
  fetch: async (url) => {
    const query = url.slice(url.indexOf('?') + 1);
    requests.push(query);
    if (hold) await new Promise((resolve) => late.push(resolve));
    return answer(query);
  },
};

const settle = () => new Promise((r) => setTimeout(r, 0));
let ui;
const open = async () => {
  popstate = [];
  vm.runInNewContext(main + '\nthis.__ui = overallUI(true, false);', ctx);
  ui = ctx.__ui;
  ui.$nextTick = (fn) => fn();
  ui.init();
  await settle();
};
const state = () => {
  const s = {
    address: entries[at], entries: entries.length, requests, page: ui.filters.page_name, view: ui.filters.view, start: ui.filters.start_date, end: ui.filters.end_date,
    items: ui.selectedItems, allColumns: ui.showAllColumns, allRows: ui.showAllRows, sort: ui.sortCol, dir: ui.sortDir, preset: ui.activePreset,
    picker: picker.input.value, dateLabel: ui.dateLabel, columns: ui.activeColumns(ui.showAllColumns ? 'full' : 'limited').map((c) => c.key),
    shown: ui.filteredRows().map((r) => r.date + ' ' + r.page), loading: ui.isLoading, frozen: ui.frozen(),
  };
  requests = [];
  return JSON.parse(JSON.stringify(s));
};

(async () => {
  await open();
  const out = [state()];
  for (const [step, ...args] of input.steps || []) {
    if (step === 'back' || step === 'forward') {
      at += step === 'back' ? -1 : 1;
      if (at < 0 || at >= entries.length) throw new Error('no such history entry');
      popstate.forEach((fn) => fn({}));
    } else if (step === 'open') await open();
    else if (step === 'set') { ui[args[0]] = args[1]; ui.writeAddress(); }
    else if (step === 'pick') picker.options.onClose(args.map((d) => new RealDate(d + 'T00:00:00')));
    else if (step === 'hold') hold = true;
    else if (step === 'fail') input.fail = args[0];
    else if (step === 'release') { hold = false; for (const i of args) { late[i](); await settle(); } }
    else if (step === 'drag') { ui._modalDragIdx = args[0]; ui.modalDrop({ target: { closest: () => null } }, args[1]); }
    else ui[step](...args);
    await settle();
    out.push(state());
  }
  process.stdout.write(JSON.stringify(out));
})().catch((e) => { process.stderr.write(String((e && e.stack) || e)); process.exit(1); });
