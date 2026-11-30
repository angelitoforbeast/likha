// Runner only: reads a render of /owner/private (argument 1), takes the inline script that defines privateUI(), and
// runs the component's load() against the fetch answers given on stdin as JSON ({answers: [{status, body} | {status,
// raw} | {reject: true}], steps: [...]}). An answer with {hold: "a"} waits for the step "release:a". After each step it
// records the state the page shows from: calculating, calcProgress(), loadError, rows, loading, whether the page
// reloaded, and since spec 334 the status line, every value given to rows and loading, and the saves. The steps:
// "load" (awaited), "start" (a load that isn't awaited), "timers" (runs the waiting timers), "retry", "refresh",
// "init", "range:<from>:<to>", "edit" (opens the RTS edit window), "save" and "start-save" (its Save button), "close",
// "note" and "note-close" (the action note window), "hide" and "show" (the tab), "leave" and "return" (the page),
// "snapshot" (its button's click), "release:<name>". Prints the records.
// "wait:<seconds>" moves the page's clock and runs its timers of at most 5 s, "expand" opens a row's note in the table, "save-note:<text>"
// saves an action note on the first row.
// Since the status lines of /item and /item/photo, more input: {component: "photoList"} (default "privateUI"), {only:
// "item-summary"} (the answers are only for these addresses, others get {} or {others: ...}), {vars: [...]} (more
// properties to record), {set: {...}} (properties set at the start).
// No assertions here: the expected states live in the PHPUnit class that calls it.
const fs = require('fs');
const vm = require('vm');

const html = fs.readFileSync(process.argv[2], 'utf8');
const scripts = [...html.matchAll(/<script(?![^>]*\bsrc=)[^>]*>([\s\S]*?)<\/script>/g)].map((m) => m[1]);
const input = JSON.parse(fs.readFileSync(0, 'utf8'));
const component = input.component || 'privateUI';
const main = scripts.find((s) => s.includes('function ' + component));
if (!main) { process.stderr.write('no ' + component + ' script in ' + process.argv[2]); process.exit(1); }

const answers = input.answers.slice();
const urls = [];
const posts = [];
const postBodies = [];
const alerts = [];
const held = {};
const listeners = {};
const timers = [];
let reloaded = false;
let scrolls = 0;
let rowSets = [];
let loadingSets = [];

let moved = 0;
class Clock extends Date {
  constructor(...a) { if (a.length) super(...a); else super(Date.now() + moved); }

  static now() { return Date.now() + moved; }
}

const noop = () => {};
const element = () => ({ addEventListener: noop, querySelector: () => null, querySelectorAll: () => [], classList: { add: noop, remove: noop, toggle: noop, contains: () => false }, style: {}, dataset: {} });
const fetchStub = (url, options) => {
  if (String(url).includes('column-settings')) return Promise.resolve({ ok: true, status: 200, json: async () => ({}) });
  if (input.only && !String(url).includes(input.only)) return Promise.resolve({ ok: true, status: 200, json: async () => input.others || {} });
  (options && options.method === 'POST' ? posts : urls).push(String(url));
  if (options && options.method === 'POST' && typeof options.body === 'string') postBodies.push(JSON.parse(options.body));
  const a = answers.shift() || { status: 200, body: { rows: [] } };
  const answer = () => {
    if (a.reject) throw new TypeError('Failed to fetch');
    return {
      ok: a.status >= 200 && a.status < 300,
      status: a.status,
      json: async () => (a.raw !== undefined ? JSON.parse(a.raw) : a.body),
    };
  };
  if (a.hold) return new Promise((resolve) => { held[a.hold] = resolve; }).then(answer);
  return Promise.resolve().then(answer);
};
const page = {
  window: { location: { search: '', pathname: '/owner/private', href: '', reload: () => { reloaded = true; } }, addEventListener: (name, fn) => { (listeners[name] ||= []).push(fn); }, scrollTo: () => { scrolls++; }, matchMedia: () => ({ matches: false, addEventListener: noop }), innerWidth: 1366 },
  document: { addEventListener: noop, querySelector: () => null, querySelectorAll: () => [], getElementById: () => null, createElement: element, body: element(), documentElement: element() },
  localStorage: { getItem: () => null, setItem: noop, removeItem: noop },
  history: { replaceState: noop },
  console: { log: noop, warn: noop, error: noop, info: noop },
  URLSearchParams, URL, Date: Clock, Math, JSON, Object, Array, Number, String, Set, Map, Promise, RegExp, Intl, Error, TypeError, isNaN, isFinite, parseFloat, parseInt,
  fetch: fetchStub,
  setTimeout: (fn, ms) => { timers.push({ fn, ms }); return timers.length; }, clearTimeout: (id) => { if (timers[id - 1]) timers[id - 1].fn = null; },
  setInterval: () => 0, clearInterval: noop,
  ResizeObserver: class { observe() {} disconnect() {} }, MutationObserver: class { observe() {} disconnect() {} },
  navigator: {}, alert: (m) => { alerts.push(String(m)); }, confirm: () => true, encodeURIComponent,
  FormData: class { constructor() { this.d = {}; } append(k, v) { this.d[k] = v; } get(k) { return this.d[k]; } },
};
page.self = page;
page.location = page.window.location;
page.window.localStorage = page.localStorage;
page.window.document = page.document;
page.window.history = page.history;
vm.createContext(page);
vm.runInContext(main + '\n;self.__ui = ' + component + '();', page);
const ui = page.__ui;
ui.$nextTick = (fn) => fn && fn();
for (const [k, v] of Object.entries(input.set || {})) {
  if (k === 'holdMap') ui.loadHold = async () => {};   // keeps the HOLD items of the test
  ui[k] = v;
}
// Every value the page gives to rows and to loading, so an empty table or a spinner shows even for a moment.
for (const [name, log] of [['rows', (v) => rowSets.push(v.length)], ['loading', (v) => loadingSets.push(!!v)]]) {
  let value = ui[name];
  Object.defineProperty(ui, name, { get: () => value, set: (v) => { value = v; log(v); }, enumerable: true, configurable: true });
}
const settle = async () => { for (let i = 0; i < 5; i++) await new Promise((r) => setImmediate(r)); };

const state = () => {
  const out = {
  calculating: !!ui.calculating,
  progress: typeof ui.calcProgress === 'function' ? ui.calcProgress() : null,
  loadError: ui.loadError || '',
  rows: (ui.rows || []).length,
  loading: !!ui.loading,
  reloaded,
  fetches: urls.length,
  lastUrl: urls[urls.length - 1] || '',
  timers: timers.filter((t) => t.fn).map((t) => t.ms),
  text: typeof ui.updText === 'function' ? ui.updText() : null,
  tryAgain: typeof ui.canTryAgain === 'function' ? ui.canTryAgain() : ui.updState === 'failed',
  names: (ui.rows || []).map((r) => r.page_name),
  urls: urls.slice(),
  posts: posts.length,
  postBodies: postBodies.slice(),
  alerts: alerts.slice(),
  note: typeof ui.updNote === 'function' ? ui.updNote() : null,
  loadAgain: typeof ui.canLoadAgain === 'function' ? ui.canLoadAgain() : null,
  snapshotUntil: ui.snapId ? ui.snapUntil : '',
  snapshotWhy: typeof ui.snapshotWhy === 'function' ? ui.snapshotWhy() : null,
  vars: Object.fromEntries((input.vars || []).map((k) => [k, typeof ui[k] === 'function' ? ui[k]() : ui[k]])),
  saveMsg: ui.saveMsg || '',
  editOpen: !!(ui.edit && ui.edit.open),
  scrolls, rowSets, loadingSets,
  };
  rowSets = [];
  loadingSets = [];
  return out;
};

(async () => {
  const out = [];
  for (const step of input.steps) {
    if (step === 'load') await ui.load();
    if (step === 'retry') await ui.retryLoad();
    if (step === 'start') { ui.load(); await settle(); }
    if (step === 'refresh') await ui.forceRefresh();
    if (step === 'init') await ui.init();
    if (step.startsWith('range:')) [, ui.startDate, ui.endDate] = step.split(':');
    if (step === 'edit') {
      ui.openEditModal({ page_name: 'Pahina Alpha', item_name: '1 x Zorblat Lamp', orders: 3, price: 599, rts_pct: 25 }, 'rts');
      ui.edit.comment = 'why';
    }
    if (step === 'save') await ui.submitScoped('rts');
    if (step === 'start-save') { ui.submitScoped('rts'); await settle(); }
    if (step === 'snapshot') await ui.saveSnapshot();
    if (step === 'close') await ui.closeEditModal();
    if (step === 'note') ui.openActionModal(ui.rows[0]);
    if (step === 'note-close') ui.actionModal.open = false;
    if (step === 'hide' || step === 'show') page.document.hidden = step === 'hide';
    if (step === 'leave') { (listeners.pagehide || []).forEach((fn) => fn({})); await settle(); }
    if (step === 'return') { (listeners.pageshow || []).forEach((fn) => fn({ persisted: true })); await settle(); }
    if (step.startsWith('release:')) { held[step.slice(8)](); await settle(); }
    if (step === 'expand') ui.rows[0]._actionOpen = true;
    if (step.startsWith('save-note:')) {
      ui.openActionModal(ui.rows[0]);
      ui.actionModal.comment = step.slice(10);
      await ui.saveActionNote();
      ui.actionModal.open = false;
    }
    if (step === 'timers' || step.startsWith('wait:')) {
      if (step !== 'timers') moved += 1000 * Number(step.slice(5));
      const due = timers.filter((t) => t.fn && (step === 'timers' || t.ms <= 5000));
      due.forEach((t) => { const fn = t.fn; t.fn = null; out.push({ ran: t.ms }); fn(); });
      await settle();
    }
    out.push(state());
  }
  process.stdout.write(JSON.stringify(out));
})().catch((e) => { process.stderr.write(String(e && e.stack || e)); process.exit(1); });
