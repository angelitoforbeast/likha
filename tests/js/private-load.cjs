// Runner only: reads a render of /owner/private (argument 1), takes the inline script that defines privateUI(), and
// runs the component's load() against the fetch answers given on stdin as JSON ({answers: [{status, body} | {status,
// raw} | {reject: true}], steps: ["load" | "timers" | "retry"]}). After each step it records the state the page shows
// from: calculating, calcProgress(), loadError, rows, loading, and whether the page reloaded. Prints the records.
// No assertions here: the expected states live in the PHPUnit class that calls it.
const fs = require('fs');
const vm = require('vm');

const html = fs.readFileSync(process.argv[2], 'utf8');
const scripts = [...html.matchAll(/<script(?![^>]*\bsrc=)[^>]*>([\s\S]*?)<\/script>/g)].map((m) => m[1]);
const main = scripts.find((s) => s.includes('function privateUI'));
if (!main) { process.stderr.write('no privateUI script in ' + process.argv[2]); process.exit(1); }

const input = JSON.parse(fs.readFileSync(0, 'utf8'));
const answers = input.answers.slice();
const urls = [];
const timers = [];
let reloaded = false;

const noop = () => {};
const element = () => ({ addEventListener: noop, querySelector: () => null, querySelectorAll: () => [], classList: { add: noop, remove: noop, toggle: noop, contains: () => false }, style: {}, dataset: {} });
const fetchStub = (url) => {
  urls.push(String(url));
  const a = answers.shift() || { status: 200, body: { rows: [] } };
  if (a.reject) return Promise.reject(new TypeError('Failed to fetch'));
  return Promise.resolve({
    ok: a.status >= 200 && a.status < 300,
    status: a.status,
    json: async () => (a.raw !== undefined ? JSON.parse(a.raw) : a.body),
  });
};
const page = {
  window: { location: { search: '', pathname: '/owner/private', href: '', reload: () => { reloaded = true; } }, addEventListener: noop, matchMedia: () => ({ matches: false, addEventListener: noop }), innerWidth: 1366 },
  document: { addEventListener: noop, querySelector: () => null, querySelectorAll: () => [], getElementById: () => null, createElement: element, body: element(), documentElement: element() },
  localStorage: { getItem: () => null, setItem: noop, removeItem: noop },
  history: { replaceState: noop },
  console: { log: noop, warn: noop, error: noop, info: noop },
  URLSearchParams, URL, Date, Math, JSON, Object, Array, Number, String, Set, Map, Promise, RegExp, Intl, Error, TypeError, isNaN, isFinite, parseFloat, parseInt,
  fetch: fetchStub,
  setTimeout: (fn, ms) => { timers.push({ fn, ms }); return timers.length; }, clearTimeout: (id) => { if (timers[id - 1]) timers[id - 1].fn = null; },
  setInterval: () => 0, clearInterval: noop,
  ResizeObserver: class { observe() {} disconnect() {} }, MutationObserver: class { observe() {} disconnect() {} },
  navigator: {}, alert: noop, confirm: () => true,
};
page.self = page;
page.location = page.window.location;
page.window.localStorage = page.localStorage;
page.window.document = page.document;
page.window.history = page.history;
vm.createContext(page);
vm.runInContext(main + '\n;self.__ui = privateUI();', page);
const ui = page.__ui;
ui.$nextTick = (fn) => fn && fn();

const state = () => ({
  calculating: !!ui.calculating,
  progress: typeof ui.calcProgress === 'function' ? ui.calcProgress() : null,
  loadError: ui.loadError || '',
  rows: (ui.rows || []).length,
  loading: !!ui.loading,
  reloaded,
  fetches: urls.length,
  lastUrl: urls[urls.length - 1] || '',
  timers: timers.filter((t) => t.fn).map((t) => t.ms),
});

(async () => {
  const out = [];
  for (const step of input.steps) {
    if (step === 'load') await ui.load();
    if (step === 'retry') await ui.retryLoad();
    if (step === 'timers') {
      const due = timers.filter((t) => t.fn);
      due.forEach((t) => { const fn = t.fn; t.fn = null; out.push({ ran: t.ms }); fn(); });
      await new Promise((r) => setImmediate(r));
      await new Promise((r) => setImmediate(r));
    }
    out.push(state());
  }
  process.stdout.write(JSON.stringify(out));
})().catch((e) => { process.stderr.write(String(e && e.stack || e)); process.exit(1); });
