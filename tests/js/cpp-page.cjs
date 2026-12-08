// Runs /ads_manager/cpp in Node as the browser does, without a browser (spec 342): the HTML from the server is read into
// the small DOM of dom-stub.cjs, then public/js/cpp-sort.js and the page's own whole script run on it, then onload.
// Only what would leave the page is replaced: the charts, fetch, the clipboard, going to another address, and storage.
// There is no layout here, so a test gives the sizes and then says that they changed (resized). open(html, sortFile, opts) returns the page; every open() is a new visit.
//   opts.data: {rawData, allDates, adGroupRows, freshness} in place of the server's
//   opts.pages: the picked pages; opts.storage: a Map that visits can share, or 'blocked', 'missing', 'full' or 'readonly'
'use strict';
const fs = require('fs');
const vm = require('vm');
const {El, Text} = require('./dom-stub.cjs');

const VOID = new Set(['area', 'base', 'br', 'col', 'hr', 'img', 'input', 'link', 'meta', 'source', 'wbr']);
const RAW = new Set(['script', 'style', 'textarea', 'title']);
const ENTITIES = {amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' '};
const decode = s => s.replace(/&(?:#x([0-9a-f]+)|#(\d+)|([a-z]+));/gi, (all, hex, dec, name) =>
  hex ? String.fromCodePoint(parseInt(hex, 16)) : dec ? String.fromCodePoint(+dec) : name in ENTITIES ? ENTITIES[name] : all);
const encode = s => s.replace(/&/g, '&amp;').replace(/ /g, '&nbsp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const list = n => n.className.split(/\s+/).filter(Boolean);

class Node extends El {
  constructor(tag) {
    super(tag);
    Object.assign(this.classList, {
      remove: (...c) => { this.className = list(this).filter(x => !c.includes(x)).join(' '); },
      toggle: (c, on) => { this.classList[on ?? !this.classList.contains(c) ? 'add' : 'remove'](c); },
    });
  }
  get dataset() { return Object.fromEntries(Object.entries(this.attrs).filter(([k]) => k.startsWith('data-')).map(([k, v]) => [k.slice(5), v])); }
  get parentElement() { return this.parentNode; }
  get nextElementSibling() { const all = this.parentNode ? this.parentNode.children : []; return all[all.indexOf(this) + 1] || null; }
  contains(n) { for (; n; n = n.parentNode) if (n === this) return true; return false; }
  closest(sel) { for (let n = this; n && n._matches; n = n.parentNode) if (n._matches(sel)) return n; return null; }
  appendChild(n) { this.append(n); return n; }
  getContext() { return {}; }
  set id(v) { this.attrs.id = String(v); }
  get id() { return this.attrs.id || ''; }
  // tag, #id, .class and [attr="value"] together, with spaces for "inside" and commas for "or".
  _matches(sel) {
    return sel.split(',').some(one => {
      const parts = one.trim().split(/\s+/);
      if (!this._is(parts.pop())) return false;
      let n = this.parentNode;
      while (parts.length) {
        while (n && !(n._is && n._is(parts[parts.length - 1]))) n = n.parentNode;
        if (!n) return false;
        parts.pop();
        n = n.parentNode;
      }
      return true;
    });
  }
  _is(simple) {
    const m = /^([a-z0-9]*)((?:[#.][\w-]+|\[[\w-]+(?:="[^"]*")?\])*)$/i.exec(simple);
    if (!m) throw new Error('selector not supported: ' + simple);
    if (m[1] && this.tagName !== m[1].toUpperCase()) return false;
    return (m[2].match(/[#.][\w-]+|\[[^\]]+\]/g) || []).every(p => {
      if (p[0] === '#') return this.id === p.slice(1);
      if (p[0] === '.') return list(this).includes(p.slice(1));
      const [, name, value] = /^\[([\w-]+)(?:="([^"]*)")?\]$/.exec(p);
      return name in this.attrs && (value === undefined || this.attrs[name] === value);
    });
  }
  get innerHTML() { return this.childNodes.map(html).join(''); }
  set innerHTML(v) {
    this.written = String(v);
    this.replaceChildren();
    parse(this.written, this);
    let top = this;
    while (top.parentNode) top = top.parentNode;
    (top.drawn = top.drawn || []).push(...all(this));
  }
}

/** Every element inside this one. */
const all = n => n.children.flatMap(c => [c, ...all(c)]);

/** The element or text as HTML, the way a browser writes it. */
function html(n) {
  if (n.nodeType === 3) return encode(n.data);
  const tag = n.tagName.toLowerCase();
  const attrs = Object.entries(n.attrs).map(([k, v]) => ` ${k}="${v.replace(/&/g, '&amp;').replace(/"/g, '&quot;')}"`).join('');
  return `<${tag}${attrs}>` + (VOID.has(tag) ? '' : `${n.innerHTML}</${tag}>`);
}

function parse(src, root) {
  const token = /<!--[\s\S]*?-->|<![^>]*>|<\/([a-z][\w:-]*)\s*>|<([a-z][\w:-]*)((?:"[^"]*"|'[^']*'|[^"'>])*)>/gi;
  let at = root, pos = 0, m;
  const text = s => { if (s) at.append(new Text(decode(s))); };
  while ((m = token.exec(src))) {
    text(src.slice(pos, m.index));
    pos = token.lastIndex;
    if (m[1]) {
      let n = at;
      while (n !== root && n.tagName !== m[1].toUpperCase()) n = n.parentNode;
      if (n !== root) at = n.parentNode;
    } else if (m[2]) {
      const tag = m[2].toLowerCase(), el = new Node(tag);
      for (const a of m[3].matchAll(/([^\s"'=<>\/]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'>]+)))?/g)) {
        el.setAttribute(a[1].toLowerCase(), decode(a[2] ?? a[3] ?? a[4] ?? ''));
      }
      at.append(el);
      if (RAW.has(tag)) {
        const end = src.toLowerCase().indexOf('</' + tag, pos), stop = end < 0 ? src.length : end;
        if (stop > pos) el.append(new Text(src.slice(pos, stop)));
        pos = token.lastIndex = src.indexOf('>', stop) + 1 || src.length;
      } else if (!VOID.has(tag) && !/\/$/.test(m[3])) at = el;
    }
  }
  text(src.slice(pos));
}

function open(source, sortFile, opts = {}) {
  const root = new Node('document');
  parse(source, root);
  const calls = {fetch: [], went: [], copied: [], charts: [], destroyed: 0, errors: []};
  const on = {};
  const observers = [];
  const document = {
    body: root.querySelector('body'),
    createElement: tag => new Node(tag),
    getElementById: id => root.querySelector('#' + id),
    querySelector: s => root.querySelector(s),
    querySelectorAll: s => root.querySelectorAll(s),
    addEventListener: (type, f) => { (on[type] = on[type] || []).push(f); },
  };
  const window = {
    document, URL, setTimeout: () => 0, clearTimeout() {}, alert() {},
    console: {log() {}, warn() {}, error: (...a) => calls.errors.push(a.join(' '))},
    location: {origin: 'http://localhost', assign: url => calls.went.push(url)},
    navigator: {clipboard: {writeText: t => { calls.copied.push(t); return Promise.resolve(); }}},
    fetch: (url, o) => { calls.fetch.push([url, (o || {}).method, (o || {}).body]); return Promise.resolve({json: async () => ({ok: true, snapshot_bucket: '10AM', pages_saved: 1})}); },
    Chart: class { constructor(ctx, config) { calls.charts.push(config.data); } destroy() { calls.destroyed++; } },
    ChartDataLabels: {},
    ResizeObserver: class {
      constructor(callback) { this.callback = callback; this.targets = new Set(); observers.push(this); }
      observe(el) { this.targets.add(el); }
      unobserve(el) { this.targets.delete(el); }
      disconnect() { this.targets.clear(); }
    },
  };
  const store = opts.storage instanceof Map ? opts.storage : new Map();
  const denied = () => { throw new Error('storage is blocked'); };
  const storage = {
    getItem: k => (opts.storage === 'full' ? denied() : store.has(k) ? store.get(k) : null),
    setItem: (k, v) => { if (opts.storage === 'full' || opts.storage === 'readonly') denied(); store.set(k, String(v)); },
    removeItem: k => { store.delete(k); },
  };
  if (opts.storage !== 'missing') Object.defineProperty(window, 'localStorage', {get: () => (opts.storage === 'blocked' ? denied() : storage)});
  window.window = window.self = window;
  if (opts.pages) document.getElementById('pageHidden').value = opts.pages.join(',');

  let script = root.querySelectorAll('script').map(s => s.textContent).filter(s => s.includes('const rawData'));
  if (script.length !== 1) throw new Error('the page script was found ' + script.length + ' times');
  script = script[0];
  for (const [name, value] of Object.entries(opts.data || {})) {
    const line = new RegExp(`^(\\s*const ${name}\\s*=).*;`, 'm');
    if (!line.test(script)) throw new Error('not in the page: const ' + name);
    script = script.replace(line, (all, start) => `${start} ${JSON.stringify(value)};`);
  }
  const context = vm.createContext(window);
  vm.runInContext(fs.readFileSync(sortFile, 'utf8'), context);
  vm.runInContext(script, context);
  window.onload();

  const page = {
    calls, document,
    run: code => vm.runInContext(code, context),
    box: () => root.querySelectorAll('label').filter(l => l.textContent.trim() === 'Show other items').map(l => l.querySelector('input[type="checkbox"]') || document.getElementById(l.getAttribute('for')))[0] || null,
    /** Every element the script has drawn from HTML, with the ones it has replaced since: a browser may already have run them (spec 345). */
    drawn: () => root.drawn || [],
    /** Every element on the page now, with the server's. */
    all: () => all(root),
    /** A click on the choice with this exact value in the item filter. */
    choose: value => {
      const menu = document.getElementById('itemDdList');
      const choice = menu.children.find(c => c.getAttribute('data-value') === value);
      if (!choice) throw new Error('not in the item filter: ' + JSON.stringify(value));
      menu.dispatch('click', {target: choice});
    },
    /** A click on the checkbox. */
    tick: () => { const b = page.box(); if (!b) throw new Error('there is no "Show other items" checkbox'); b.checked = !b.checked; b.dispatch('change'); },
    table: () => document.getElementById('summaryOfAdsTable'),
    right: () => document.getElementById('rightTableContainer'),
    rows: () => page.table().querySelector('tbody').children,
    /** [first cell, the text the cell shows as on the base, the other names] of every row, in the order on the page. */
    items: () => page.rows().map(tr => {
      const cell = tr.children[7], extra = cell.children.filter(n => list(n).includes('cpp-other-items'));
      return [tr.children[0].textContent, cell.childNodes.filter(n => !extra.includes(n)).map(n => n.textContent).join(''), extra.flatMap(n => n.children.map(c => c.textContent))];
    }),
    /** The prices of "Show other items" in every row, in the order on the page: [first cell, [[other name, its price text], ...]]. */
    otherPrices: () => page.rows().map(tr => {
      const lines = (cell, type) => cell.children.filter(n => list(n).includes(type)).flatMap(n => n.children.map(c => c.textContent));
      const names = lines(tr.children[7], 'cpp-other-items'), prices = lines(tr.children[8], 'cpp-other-prices');
      return [tr.children[0].textContent, Array.from({length: Math.max(names.length, prices.length)}, (_, i) => [names[i] ?? null, prices[i] ?? null])];
    }),
    /** The elements whose size the script watches. */
    watched: () => observers.flatMap(o => [...o.targets]),
    /** What the browser does when the watched elements change size, and when the script starts to watch them. */
    resized: () => observers.filter(o => o.targets.size).forEach(o => o.callback([...o.targets].map(target => ({target})), o)),
    others: () => Object.fromEntries(page.items().map(([name, , others]) => [name, others])),
    sort: label => page.table().querySelectorAll('th').filter(th => th.textContent === label)[0].click(),
    /** What Copy Table copies on the one-page view. */
    copyOnePage: () => { page.run('copySinglePageTable()'); return calls.copied[calls.copied.length - 1]; },
    /** What is copied, after the clipboard and the snapshot request. */
    copy: async groups => { page.run(`copySummaryOfAds(${groups ? 'true' : ''})`); await new Promise(r => setTimeout(r, 5)); return calls.copied[calls.copied.length - 1]; },
  };
  return page;
}

// Spec 363 added a last column, "Days running" (cells with data-days-running), to the by-page table. The base pins of
// specs 342 to 346 were taken before it: noDaysRunning() takes the column out of the drawn HTML (each such cell and the
// line break before it) or of a copied text (the last field of every line, when the header has it), so the rest can
// still be compared byte for byte. daysRunningCells() counts the cells taken out.
const DAYS_RUNNING_CELL = /\n[ \t]*<t([hd])(?: [\w-]+="[^"]*")* data-days-running="[^"]*"(?: [\w-]+="[^"]*")*>[^<]*<\/t\1>/g;
function noDaysRunning(x) {
  if (typeof x !== 'string') return x;
  if (/^Page Name\t.*\tDays running$/m.test(x.split('\n')[0])) return x.split('\n').map(line => line.replace(/\t[^\t]*$/, '')).join('\n');
  return x.replace(DAYS_RUNNING_CELL, '');
}
const daysRunningCells = html => (html.match(DAYS_RUNNING_CELL) || []).length;

module.exports = {open, html, noDaysRunning, daysRunningCells};
