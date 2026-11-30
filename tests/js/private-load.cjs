// Runner only: reads a render of /owner/private (argument 1), takes the inline script that defines privateUI(), and
// runs the component's load() against the fetch answers given on stdin as JSON ({answers: [{status, body} | {status,
// raw} | {reject: true}], steps: [...]}). An answer with {hold: "a"} waits for the step "release:a". After each step it
// records the state the page shows from: calculating, calcProgress(), loadError, rows, loading, whether the page
// reloaded, and since spec 334 the status line, every value given to rows and loading, and the saves. The steps:
// "load" (awaited), "start" (a load that isn't awaited), "timers" (runs the waiting timers), "retry", "refresh",
// "init", "range:<from>:<to>", "edit" (opens the RTS edit window), "save" and "start-save" (its Save button), "close",
// "note" and "note-close" (the action note window), "hide" and "show" (the tab), "leave" and "return" (the page),
// "snapshot" (its button's click), "release:<name>". Prints the records.
// "wait:<seconds>" moves the page's clock and runs its timers of at most 5 s, "pass:<seconds>" lets that time pass and
// runs each timer at its own time, "expand" opens a row's note in the table, "save-note:<text>" saves an action note on
// the first row and closes its window, "start-note:<text>" starts that save (the window stays open), "save-ceo:<text>"
// and "save-claude:<text>" save those notes, "change-row" changes a row on the page, "start-init" is "init" without waiting for it, "click-again" presses Load again, "copy" and "copy-item:<name>" the copy
// buttons, "load-hold" presses Load HOLD again, "pick-list:<key>" picks a sourcing list, "load-list" loads the list of /item/photo, "stock-edit:<item>" opens the stock editor in its row, "start-save:<rts,
// promo or cogs>" starts that save of the open edit window, "edit-other" opens the window for another row. "timers" also moves the clock by the longest timer. The timer that counts the waiting time (runClock) isn't
// in timers: it is in counting.
// Since the status lines of /item and /item/photo, more input: {component: "photoList"} (default "privateUI"), {only:
// "item-summary"} (the answers are only for these addresses, others get {} or {others: ...}), {vars: [...]} (more
// properties to record), {set: {...}} (properties set at the start), {named: {"/item/data": [{hold: "h", body}]}}
// (answers for other addresses, in order; also {raw} and {reject}), {evals: {name: "expression"}} (the page's own
// expressions, evaluated with row and G = the first item, as its templates do).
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
const copied = [];
const named = Object.fromEntries(Object.entries(input.named || {}).map(([k, v]) => [k, v.slice()]));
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
  const name = Object.keys(named).find((k) => String(url).includes(k) && named[k].length);
  if (name) {
    const a = named[name].shift();
    const answer = () => {
      if (a.reject) throw new TypeError('Failed to fetch');
      return { ok: (a.status || 200) < 300, status: a.status || 200, json: async () => (a.raw !== undefined ? JSON.parse(a.raw) : a.body) };
    };
    return a.hold ? new Promise((resolve) => { held[a.hold] = resolve; }).then(answer) : Promise.resolve().then(answer);
  }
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
  document: { addEventListener: (name, fn) => { (listeners[name] ||= []).push(fn); }, querySelector: () => null, querySelectorAll: () => [], getElementById: () => null, createElement: element, body: element(), documentElement: element() },
  localStorage: { getItem: () => null, setItem: noop, removeItem: noop },
  history: { replaceState: noop },
  console: { log: noop, warn: noop, error: noop, info: noop },
  URLSearchParams, URL, Date: Clock, Math, JSON, Object, Array, Number, String, Set, Map, Promise, RegExp, Intl, Error, TypeError, isNaN, isFinite, parseFloat, parseInt,
  fetch: fetchStub,
  setTimeout: (fn, ms) => { timers.push({ fn, ms, at: Clock.now() + (ms || 0), clock: String(fn).includes('runClock') }); return timers.length; }, clearTimeout: (id) => { if (timers[id - 1]) timers[id - 1].fn = null; },
  setInterval: () => 0, clearInterval: noop,
  ResizeObserver: class { observe() {} disconnect() {} }, MutationObserver: class { observe() {} disconnect() {} },
  navigator: { clipboard: { writeText: async (t) => { copied.push(String(t)); } } }, alert: (m) => { alerts.push(String(m)); }, confirm: () => true, encodeURIComponent,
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
  if (k === 'holdMap') { ui.loadHold = async () => {}; ui.holdState = 'loaded'; }   // keeps the HOLD items of the test
  ui[k] = v;
}
// Every value the page gives to rows and to loading, so an empty table or a spinner shows even for a moment.
for (const [name, log] of [['rows', (v) => rowSets.push(v.length)], ['loading', (v) => loadingSets.push(!!v)]]) {
  let value = ui[name];
  Object.defineProperty(ui, name, { get: () => value, set: (v) => { value = v; log(v); }, enumerable: true, configurable: true });
}
const settle = async () => { for (let i = 0; i < 5; i++) await new Promise((r) => setImmediate(r)); };

page.__eval = (expression) => {
  const group = typeof ui.itemGroups === 'function' ? ui.itemGroups()[0] : undefined;
  if (!group && /\b(row|G)\./.test(expression)) return null;   // no row, so its template isn't shown
  return vm.runInContext('(function (ui, row, G) { with (ui) { return (' + expression + '); } })', page)(ui, group, group);
};

const state = () => {
  const out = {
  evals: Object.fromEntries(Object.entries(input.evals || {}).map(([k, v]) => [k, page.__eval(v)])),
  calculating: !!ui.calculating,
  progress: typeof ui.calcProgress === 'function' ? ui.calcProgress() : null,
  loadError: ui.loadError || '',
  rows: (ui.rows || []).length,
  loading: !!ui.loading,
  reloaded,
  fetches: urls.length,
  lastUrl: urls[urls.length - 1] || '',
  timers: timers.filter((t) => t.fn && !t.clock).map((t) => t.ms),
  counting: timers.filter((t) => t.fn && t.clock).length,
  hasNumbers: typeof ui.hasNumbers === 'function' ? ui.hasNumbers() : null,
  copied: copied.slice(),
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
    if (step === 'start-init') { ui.init(); await settle(); }
    if (step === 'change-row') ui.rows[0].orders = 12345;
    if (step.startsWith('range:')) [, ui.startDate, ui.endDate] = step.split(':');
    if (step === 'edit') {
      ui.openEditModal({ page_name: 'Pahina Alpha', item_name: '1 x Zorblat Lamp', orders: 3, price: 599, rts_pct: 25 }, 'rts');
      ui.edit.comment = 'why';
    }
    if (step === 'save') await ui.submitScoped('rts');
    if (step === 'start-save') { ui.submitScoped('rts'); await settle(); }
    if (step.startsWith('start-save:')) {
      Object.assign(ui.edit, { comment: 'why', promo: 'NONE', unit_cost: '10' });
      ui.submitScoped(step.slice(11));
      await settle();
    }
    if (step === 'edit-other') ui.openEditModal({ page_name: 'Pahina Beta', item_name: '1 x Quillex Fan', orders: 3, price: 399, rts_pct: 20 }, null);
    if (step.startsWith('pick-list:')) ui.setWorklist(step.slice(10));
    if (step === 'load-list') { ui.loadAll(); await settle(); }
    if (step === 'load-hold') { ui.loadHold(); await settle(); }
    if (step.startsWith('stock-edit:')) ui.openStockEdit(step.slice(11), null);
    if (step === 'snapshot') await ui.saveSnapshot();
    if (step === 'close') await ui.closeEditModal();
    if (step === 'note') ui.openActionModal(ui.rows[0]);
    if (step === 'note-close') ui.actionModal.open = false;
    if (step === 'hide' || step === 'show') {
      page.document.hidden = step === 'hide';
      (listeners.visibilitychange || []).forEach((fn) => fn({}));
    }
    if (step === 'click-again') { if (!ui.canLoadAgain()) throw new Error('no Load again'); await ui.retryLoad(); }
    if (step === 'copy') await ui.copyAllItems();
    if (step.startsWith('copy-item:')) { const G = ui.itemGroups().find((g) => g.item_name === step.slice(10)); await ui.copyItem(G.item_name, G.hold); }
    if (step.startsWith('start-note:')) {
      ui.openActionModal(ui.rows[0]);
      ui.actionModal.comment = step.slice(11);
      ui.saveActionNote();
      await settle();
    }
    for (const [note, open, save] of [['ceo', 'openCeoModal', 'saveCeoNote'], ['claude', 'openClaudeModal', 'saveClaudeNote']]) {
      if (!step.startsWith('save-' + note + ':')) continue;
      ui[open](ui.rows[0], 'action');
      ui[note + 'Modal'].action = step.split(':')[1];
      await ui[save]();
      ui[note + 'Modal'].open = false;
    }
    if (step.startsWith('pass:')) {
      const end = moved + 1000 * Number(step.slice(5));
      for (;;) {
        const now = Clock.now();
        const next = timers.filter((t) => t.fn && t.at <= now + (end - moved)).sort((a, b) => a.at - b.at)[0];
        if (!next) break;
        moved += Math.max(0, next.at - now);
        const fn = next.fn;
        next.fn = null;
        fn();
        await settle();
      }
      moved = end;
      await settle();
    }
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
      const due = timers.filter((t) => t.fn && (step === 'timers' || t.ms <= 5000));
      moved += step === 'timers' ? Math.max(0, ...due.map((t) => t.ms || 0)) : 1000 * Number(step.slice(5));
      due.forEach((t) => {
        const fn = t.fn;
        if (!fn) return;   // another one of them has cleared it
        t.fn = null;
        if (!t.clock) out.push({ ran: t.ms });
        fn();
      });
      await settle();
    }
    out.push(state());
  }
  process.stdout.write(JSON.stringify(out));
})().catch((e) => { process.stderr.write(String(e && e.stack || e)); process.exit(1); });
