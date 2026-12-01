// Pinapatakbo sa Node ang sariling script ng editor ng flow (chatbot/editor.blade.php) sa maliit na DOM (dom-stub.cjs):
// open(html, buttonsJs, data) = ang render ng page, ang path ng chatbot-buttons.js, at ang JSON ng /graph. Walang server:
// ang fetch ay sumasagot ng data, at itinatabi ang bawat naka-save na graph. Walang assertion dito: nasa PHPUnit iyon.
'use strict';
const vm = require('vm');
const {El, settle} = require('./dom-stub.cjs');

// Ang kulang sa dom-stub na ginagamit ng editor: class sa selector, listahan, ":scope > a > b", closest, dataset, toggle.
const one = (e, sel) => {
  const m = /^([a-z0-9]*)((?:\.[a-z0-9_-]+)*)((?:\[[^\]]+\])*)$/i.exec(sel.trim());
  if (!m) throw new Error('selector not supported: ' + sel);
  return (!m[1] || e.tagName === m[1].toUpperCase())
    && m[2].split('.').filter(Boolean).every(c => e.className.split(/\s+/).includes(c))
    && (m[3].match(/\[[^\]]+\]/g) || []).every(a => {
      const [, k, v] = /^\[([a-z0-9-]+)(?:="(.*)")?\]$/i.exec(a);
      return k in e.attrs && (v === undefined || e.attrs[k] === v);
    });
};
El.prototype._matches = function (sel) { return sel.split(',').some(s => one(this, s)); };
const all = El.prototype.querySelectorAll;
El.prototype.querySelectorAll = function (sel) {
  if (!sel.startsWith(':scope > ')) return all.call(this, sel);
  return sel.slice(9).split(' > ').reduce((from, s) => from.flatMap(e => e.children.filter(c => c._matches(s))), [this]);
};
El.prototype.closest = function (sel) { for (let e = this; e && e.nodeType === 1; e = e.parentNode) if (e._matches(sel)) return e; return null; };
El.prototype.getBoundingClientRect = () => ({left: 0, top: 0, width: 1000, height: 600});
El.prototype.setPointerCapture = () => {};
Object.assign(El.prototype, {offsetLeft: 0, offsetTop: 0, offsetHeight: 60, offsetWidth: 220, clientWidth: 0, clientHeight: 0});
Object.defineProperty(El.prototype, 'parentElement', {get() { return this.parentNode; }});
Object.defineProperty(El.prototype, 'firstElementChild', {get() { return this.children[0] || null; }});
Object.defineProperty(El.prototype, 'dataset', {get() {
  const name = k => 'data-' + k.replace(/[A-Z]/g, c => '-' + c.toLowerCase());
  return new Proxy(this, {get: (e, k) => e.attrs[name(k)], set: (e, k, v) => { e.setAttribute(name(k), v); return true; }});
}});
// Gaya ng browser: ang select ay may value ng napiling option.
Object.defineProperty(El.prototype, 'value', {
  get() { if (this._value !== undefined || this.tagName !== 'SELECT') return this._value ?? ''; const o = this.options; return (o.find(x => 'selected' in x.attrs) || o[0])?.attrs.value ?? ''; },
  set(v) { this._value = v === '' && this.tagName === 'SELECT' ? undefined : String(v); },
});
const make = tag => {
  const e = new El(tag), own = e._value;
  delete e.value; e._value = own;
  const has = c => e.className.split(/\s+/).includes(c);
  e.classList.remove = (...c) => { e.className = e.className.split(/\s+/).filter(x => x && !c.includes(x)).join(' '); };
  e.classList.toggle = (c, on = !has(c)) => { on ? e.classList.add(c) : e.classList.remove(c); return on; };
  e.dispatchEvent = ev => { e.dispatch(ev.type); };
  return e;
};

async function open(html, buttonsJs, data) {
  const ids = {}, saved = [], windowEvents = {}, close = make('button'); // close = ang Cancel ng form
  const byId = id => ids[id] = ids[id] || Object.assign(make(id === 'minimap' ? 'canvas' : 'div'), {attrs: {id}});
  const adds = [...html.matchAll(/<button[^>]*data-add="([a-z_]+)"[^>]*>([^<]*)<\/button>/g)].map(m => {
    const b = make('button');
    b.setAttribute('data-add', m[1]); b.textContent = m[2];
    return b;
  });
  const dom = global.document;
  dom.createElement = make;
  dom.createElementNS = (ns, tag) => make(tag);
  dom.createTextNode = t => t;
  dom.getElementById = byId;
  dom.addEventListener = () => {};
  dom.querySelector = s => s.startsWith('meta') ? {content: 'csrf'} : null;
  dom.querySelectorAll = s => s === '[data-add]' ? adds : s === '[data-form-close]' ? [close] : [];
  dom.elementFromPoint = () => dom.under || null;
  byId('cv').append(byId('world'));
  byId('form-box').append(make('div'));
  byId('form-box').firstElementChild.setAttribute('id', 'form-panel');
  ids['form-panel'] = byId('form-box').firstElementChild;
  byId('form-panel').className = 'max-w-2xl';
  byId('form-panel').append(byId('form-title'), byId('form-body'), byId('vars-search'), byId('vars'), byId('form-apply'), byId('form-duplicate'), byId('form-delete'));
  Object.assign(byId('ed').dataset, {graphUrl: '/graph', saveUrl: '/save', textOnlyPages: '[]', encodeModels: '{}', maxColumns: '50'});
  Object.assign(global, {
    self: global, getSelection: () => null, confirm: () => true, requestAnimationFrame: () => 0, cancelAnimationFrame: () => {},
    localStorage: {getItem: () => null, setItem: () => {}}, location: {href: '', reload() {}}, Event: class { constructor(type) { this.type = type; } },
    addEventListener: (t, f) => { (windowEvents[t] = windowEvents[t] || []).push(f); }, devicePixelRatio: 1,
    fetch: async (url, o) => {
      const body = o && o.body ? JSON.parse(o.body) : null;
      if (body) saved.push(body.graph);
      return {ok: true, status: 200, json: async () => JSON.parse(JSON.stringify(body ? {version: saved.length, status: 'draft', saved_at: '10:00'} : data))};
    },
  });
  require(buttonsJs);
  const script = [...html.matchAll(/<script(?![^>]*\bsrc=)[^>]*>([\s\S]*?)<\/script>/g)].map(m => m[1]).find(s => s.includes("const ed = document.getElementById('ed')"));
  vm.runInThisContext(script, {filename: 'editor.js'});
  await settle();

  const card = id => byId('world').querySelector(`.nd[data-id="${id}"]`);
  const body = () => byId('form-body');
  const pointer = (type, target, extra = {}) => byId('cv').dispatch(type, Object.assign({target, type, pointerId: 1, pointerType: 'mouse', button: 0, clientX: 5, clientY: 5}, extra));
  return {
    $: byId, card, body, settle,
    edit: id => card(id).dispatch('keydown', {key: 'Enter'}),
    add: type => adds.find(b => b.dataset.add === type).click(),
    done: () => byId('form-apply').click(),
    cancel: () => close.click(),
    // Ang nakikita sa canvas: ang buod at ang mga port ng card.
    shown: id => ({summary: card(id).querySelector('.nd-b')?.textContent ?? '', ports: card(id).querySelectorAll('.nd-p').map(p => [p.querySelector('.dot').dataset.port, p.children[0].textContent])}),
    // Ang control sa form ayon sa label nito (ang ika-n kapag maraming row), at ang pagsulat dito.
    control: (text, n = 0) => body().querySelectorAll('label').filter(l => l.children[0] && l.children[0].textContent === text).map(l => l.children[1])[n],
    type(control, value) { control.focus(); control.dispatch('focus'); control.value = value; control.dispatch('input'); if (control.tagName === 'SELECT') control.dispatch('change'); },
    hidden: e => { for (let x = e; x && x !== body(); x = x.parentNode) if (x.className && x.className.split(/\s+/).includes('hidden')) return true; return false; },
    // Isang wire mula sa port ng isang step papunta sa iba, gamit ang pointer gaya ng tao.
    wire(from, port, to) {
      document.under = card(to);
      pointer('pointerdown', card(from).querySelector(`.dot[data-port="${port}"]`));
      pointer('pointerup', card(to));
    },
    // Ang graph na ipinapadala sa server ngayon.
    async save() { byId('save-draft').click(); await settle(); return saved[saved.length - 1]; },
  };
}

module.exports = {open};
