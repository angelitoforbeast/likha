// Spec 337 (amendment 1): ang BUONG script ng /chatbot/pages sa Node, walang browser at walang pamalit sa kahit anong
// function nito: ang HTML na ni-render ng server ay nagiging totoong tree, saka pinapatakbo ang inline na script ng page,
// ang chatbot-paste.js at ang chatbot-adgroups.js. Ginagaya ang mga asal ng browser na mahalaga rito: bubbling at capture,
// focus, at ang blur na ipinapadala ng Chrome kapag inaalis ang element na may focus (at ang NotFoundError kapag inalis na
// ito ng handler ng blur). Walang layout: ang sukat ay ibinibigay ng test (rectOf). Peke ang orasan, at ang bawat request
// ay naghihintay sa sent hanggang sagutin ng test.
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const {URL: NodeURL} = require('url');

const VOID = new Set(['AREA', 'BASE', 'BR', 'COL', 'EMBED', 'HR', 'IMG', 'INPUT', 'LINK', 'META', 'SOURCE', 'WBR']);
const decode = s => s.replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&nbsp;/g, '\u00A0').replace(/&amp;/g, '&');

function dom(hooks) {
    class Node {
        constructor(type) { this.nodeType = type; this.parentNode = null; this.childNodes = []; }
        get isConnected() { let n = this; while (n.parentNode) n = n.parentNode; return n === document; }
        get parentElement() { return this.parentNode && this.parentNode.nodeType === 1 ? this.parentNode : null; }
        contains(x) { for (; x; x = x.parentNode) if (x === this) return true; return false; }
        remove() { if (this.parentNode) detach(this); }
        _sib(step, elements) {
            if (!this.parentNode) return null;
            const list = elements ? this.parentNode.children : this.parentNode.childNodes;
            return list[list.indexOf(this) + step] || null;
        }
        get nextSibling() { return this._sib(1); }
        get nextElementSibling() { return this._sib(1, true); }
        get previousElementSibling() { return this._sib(-1, true); }
        before(...ns) { const p = this.parentNode; for (const n of ns) p.insertBefore(wrap(n), this); }
        after(...ns) { const p = this.parentNode, at = this.nextSibling; for (const n of ns) p.insertBefore(wrap(n), at); }
        replaceWith(...ns) {
            const p = this.parentNode;
            if (!p) return;
            let at = this.nextSibling;
            while (at && ns.includes(at)) at = at.nextSibling;
            detach(this);
            for (const n of ns) p.insertBefore(wrap(n), at);
        }
    }
    class Text extends Node {
        constructor(t) { super(3); this.data = String(t); }
        get textContent() { return this.data; }
    }
    const wrap = n => n instanceof Node ? n : new Text(n);

    /** Inaalis ang node. Ang may focus sa loob nito ay nawawalan muna ng focus (blur), gaya ng sa Chrome. */
    function detach(n) {
        const p = n.parentNode;
        if (document.activeElement !== document.body && n.contains(document.activeElement) && n.isConnected) {
            const was = document.activeElement;
            document._active = null;
            fire(was, 'blur', {bubbles: false});
            fire(was, 'focusout');
            if (n.parentNode !== p) {
                const e = new Error("The node to be removed is no longer a child of this node. Perhaps it was moved in a 'blur' event handler?");
                e.name = 'NotFoundError';
                throw e;
            }
        }
        p.childNodes = p.childNodes.filter(x => x !== n);
        n.parentNode = null;
    }

    /**
     * Hindi makukuha ng element ang focus kung ito o ang anumang magulang nito ay hidden, inert o display: none: ang class na
     * hidden (maliban kung may sm:, md: o lg: na nagpapakita nito), at ang nakasarang listahan ng Check. Bukas lang iyon
     * (gaya ng CSS ng page) kapag cb-chk-open ang .cb-chk o nasa loob nito ang focus, at hindi cb-chk-shut.
     */
    function canShow(el) {
        for (let n = el; n && n.nodeType === 1; n = n.parentNode) {
            if (n.hidden || n.inert || (n.classList.contains('hidden') && !/\b(sm|md|lg):(block|inline|inline-block|flex|inline-flex|grid)\b/.test(n.className))) return false;
            if (n.classList.contains('cb-chk-pop')) {
                const box = n.closest('.cb-chk');
                if (box && (box.classList.contains('cb-chk-shut') || !(box.classList.contains('cb-chk-open') || box.contains(document.activeElement)))) return false;
            }
        }
        return true;
    }

    const kebab = s => s.replace(/[A-Z]/g, c => '-' + c.toLowerCase());
    class El extends Node {
        constructor(tag) {
            super(1);
            this.tagName = tag.toUpperCase();
            this.attrs = {};
            this._on = [];
            this._disabled = false;
            this.checked = false;
            this.indeterminate = false;
            this.inert = false;
            this.scrollTop = 0;
            this.scrollLeft = 0;
            const style = {};
            this.style = new Proxy(style, {get: (o, k) => k === 'setProperty' ? (a, b) => { o[a] = String(b); } : k === 'getPropertyValue' ? a => o[a] || '' : o[k] ?? ''});
            this.dataset = new Proxy({}, {
                get: (o, k) => typeof k === 'string' ? this.attrs['data-' + kebab(k)] : undefined,
                set: (o, k, v) => { this.attrs['data-' + kebab(k)] = String(v); return true; },
                has: (o, k) => 'data-' + kebab(k) in this.attrs,
                deleteProperty: (o, k) => delete this.attrs['data-' + kebab(k)],
            });
            const names = () => (this.attrs.class || '').split(/\s+/).filter(Boolean);
            this.classList = {
                contains: c => names().includes(c),
                add: (...cs) => { this.attrs.class = [...new Set([...names(), ...cs])].join(' '); },
                remove: (...cs) => { this.attrs.class = names().filter(c => !cs.includes(c)).join(' '); },
                toggle: (c, force) => { const on = force === undefined ? !names().includes(c) : !!force; if (on) this.classList.add(c); else this.classList.remove(c); return on; },
            };
        }
        get id() { return this.attrs.id || ''; }
        get className() { return this.attrs.class || ''; }
        set className(v) { this.attrs.class = String(v); }
        get hidden() { return 'hidden' in this.attrs; }
        set hidden(v) { if (v) this.attrs.hidden = ''; else delete this.attrs.hidden; }
        get tabIndex() { return 'tabindex' in this.attrs ? Number(this.attrs.tabindex) : (/^(BUTTON|INPUT|SELECT|TEXTAREA)$/.test(this.tagName) || (this.tagName === 'A' && 'href' in this.attrs) ? 0 : -1); }
        set tabIndex(v) { this.attrs.tabindex = String(v); }
        get disabled() { return this._disabled; }
        set disabled(v) { this._disabled = !!v; }
        get children() { return this.childNodes.filter(n => n.nodeType === 1); }
        get firstElementChild() { return this.children[0] || null; }
        get lastElementChild() { return this.children.at(-1) || null; }
        get firstChild() { return this.childNodes[0] || null; }
        get textContent() { return this.childNodes.map(n => n.textContent).join(''); }
        set textContent(v) { this.replaceChildren(...(v === '' || v == null ? [] : [String(v)])); }
        get innerText() { return this.textContent; }
        set innerHTML(v) { this.replaceChildren(); } // nakapirming SVG lang ang gumagamit nito
        get options() { return this.querySelectorAll('option'); }
        get selectedIndex() { return this.options.findIndex(o => o.value === this.value); }
        get value() {
            if (this.tagName === 'SELECT') { const all = this.options.map(o => o.value); return all.includes(this._value) ? this._value : (all[0] ?? ''); }
            if (this.tagName === 'OPTION') return this.attrs.value ?? this.textContent;
            return this._value ?? this.attrs.value ?? (this.tagName === 'TEXTAREA' ? this.textContent : '');
        }
        set value(v) { if (this.tagName === 'OPTION') this.attrs.value = String(v); else this._value = String(v ?? ''); }
        get tHead() { return this.children.find(c => c.tagName === 'THEAD') || null; }
        get offsetHeight() { return 20; } get offsetWidth() { return 100; } get clientWidth() { return 1000; } get clientHeight() { return 600; }
        get scrollHeight() { return 20; } get scrollWidth() { return 100; }
        setAttribute(k, v) { this.attrs[k] = String(v); if (k === 'checked') this.checked = true; if (k === 'disabled') this._disabled = true; }
        getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
        hasAttribute(k) { return k in this.attrs; }
        removeAttribute(k) { delete this.attrs[k]; if (k === 'disabled') this._disabled = false; }
        insertBefore(n, at) {
            n = wrap(n);
            if (n === at) return n;
            if (n.parentNode) detach(n);
            const i = at ? this.childNodes.indexOf(at) : this.childNodes.length;
            if (i < 0) throw new Error('insertBefore: the reference node is not a child');
            this.childNodes.splice(i, 0, n);
            n.parentNode = this;
            return n;
        }
        append(...ns) { for (const n of ns) this.insertBefore(n, null); }
        appendChild(n) { return this.insertBefore(n, null); }
        prepend(...ns) { const at = this.childNodes[0] || null; for (const n of ns) this.insertBefore(n, at); }
        replaceChildren(...ns) { for (const n of [...this.childNodes]) if (n.parentNode === this) detach(n); this.append(...ns); }
        matches(sel) { return select(sel).some(s => hit(this, s)); }
        closest(sel) { for (let n = this; n && n.nodeType === 1; n = n.parentNode) if (n.matches(sel)) return n; return null; }
        querySelectorAll(sel) {
            const parsed = select(sel), out = [];
            (function walk(n) { for (const c of n.childNodes) if (c.nodeType === 1) { if (parsed.some(s => hit(c, s))) out.push(c); walk(c); } })(this);
            return out;
        }
        querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
        addEventListener(type, f, o) { this._on.push({type, f, capture: o === true || !!(o && o.capture), once: !!(o && o.once)}); }
        removeEventListener(type, f) { this._on = this._on.filter(l => l.type !== type || l.f !== f); }
        dispatchEvent(e) { return !fire(this, e.type, e).defaultPrevented; }
        getBoundingClientRect() { return hooks.rectOf(this); }
        scrollIntoView() {}
        setSelectionRange() {}
        select() {}
        focus() {
            if (!this.isConnected || this._disabled || !canShow(this) || !('tabindex' in this.attrs || this.tabIndex >= 0) || document.activeElement === this) return;
            const was = document.activeElement;
            document._active = this;
            if (was !== document.body) { fire(was, 'blur', {bubbles: false}); fire(was, 'focusout'); }
            if (document.activeElement === this) { fire(this, 'focus', {bubbles: false}); fire(this, 'focusin'); }
        }
        blur() {
            if (document.activeElement !== this) return;
            document._active = null;
            fire(this, 'blur', {bubbles: false});
            fire(this, 'focusout');
        }
        click() {
            if (this._disabled) return;
            const box = this.tagName === 'INPUT' && this.attrs.type === 'checkbox', was = this.checked;
            if (box) { this.checked = !was; this.indeterminate = false; }
            const e = fire(this, 'click');
            if (box && e.defaultPrevented) this.checked = was;
            else if (box) { fire(this, 'input'); fire(this, 'change'); }
        }
    }

    // ---- selectors: tag, #id, .class, [attr], [attr="v"], :not(x), "a b", "a > b", "a, b" ----
    const parsedSelectors = new Map();
    function select(sel) {
        if (!parsedSelectors.has(sel)) parsedSelectors.set(sel, parse(sel));
        return parsedSelectors.get(sel);
    }
    function parse(sel) {
        const out = [];
        let parts = [], cur = null, rest = sel.trim(), comb = ' ';
        const end = () => { if (cur) { parts.push({...cur, comb}); cur = null; } };
        while (rest) {
            let m;
            if ((m = /^\s*,\s*/.exec(rest))) { end(); out.push(parts); parts = []; comb = ' '; }
            else if ((m = /^\s*>\s*/.exec(rest))) { end(); comb = '>'; }
            else if ((m = /^\s+/.exec(rest))) { end(); comb = ' '; }
            else {
                cur ??= {tests: []};
                if ((m = /^\*/.exec(rest))) { /* any */ }
                else if ((m = /^[a-z][a-z0-9]*/i.exec(rest))) { const t = m[0].toUpperCase(); cur.tests.push(e => e.tagName === t); }
                else if ((m = /^#([\w-]+)/.exec(rest))) { const v = m[1]; cur.tests.push(e => e.attrs.id === v); }
                else if ((m = /^\.([\w-]+)/.exec(rest))) { const v = m[1]; cur.tests.push(e => e.classList.contains(v)); }
                else if ((m = /^\[([\w-]+)(?:="((?:[^"\\]|\\.)*)")?\]/.exec(rest))) {
                    const k = m[1], v = m[2] === undefined ? undefined : m[2].replace(/\\(.)/gs, '$1');
                    cur.tests.push(e => k in e.attrs && (v === undefined || e.attrs[k] === v));
                } else if ((m = /^:not\(([^)]*)\)/.exec(rest))) { const inner = parse(m[1]); cur.tests.push(e => !inner.some(s => hit(e, s))); }
                else throw new Error('selector not supported: ' + sel);
            }
            rest = rest.slice(m[0].length);
        }
        end();
        out.push(parts);
        return out;
    }
    function hit(e, parts, i = parts.length - 1) {
        if (!e || e.nodeType !== 1 || !parts[i].tests.every(t => t(e))) return false;
        if (i === 0) return true;
        if (parts[i].comb === '>') return hit(e.parentNode, parts, i - 1);
        for (let p = e.parentNode; p && p.nodeType === 1; p = p.parentNode) if (hit(p, parts, i - 1)) return true;
        return false;
    }

    // ---- events ----
    function fire(target, type, extra = {}) {
        const e = Object.assign({bubbles: true, detail: 0, shiftKey: false, ctrlKey: false, metaKey: false, key: ''}, extra, {
            type, target, defaultPrevented: false, _stop: false, preventDefault() { this.defaultPrevented = true; }, stopPropagation() { this._stop = true; },
            stopImmediatePropagation() { this._stop = this._now = true; },
        });
        const way = [];
        for (let n = target; n; n = n.parentNode) way.push(n);
        if (way.at(-1) === document) way.push(hooks.window);
        const run = (n, want) => {
            e.currentTarget = n;
            for (const l of [...(n._on || [])]) {
                if (l.type !== type || !want(l) || e._now) continue;
                if (l.once) n._on = n._on.filter(x => x !== l);
                l.f.call(n, e);
            }
        };
        for (const n of way.slice(1).reverse()) { if (!e._stop) run(n, l => l.capture); }
        if (!e._stop) run(target, () => true);
        if (e.bubbles) for (const n of way.slice(1)) { if (e._stop) break; run(n, l => !l.capture); }
        return e;
    }

    const document = new El('#document');
    document.nodeType = 9;
    document._active = null;
    document.createElement = t => new El(t);
    document.createElementNS = (ns, t) => new El(t);
    document.createTextNode = t => new Text(t);
    document.getElementById = id => document.querySelector('#' + id);
    Object.defineProperty(document, 'body', {get: () => document.querySelector('body')});
    Object.defineProperty(document, 'activeElement', {get: () => document._active && document._active.isConnected ? document._active : document.body});

    /** Ang HTML ng page bilang tree (sapat para sa sariling HTML natin). Ang mga script at style ay hindi kasama. */
    function load(html) {
        let at = document;
        const re = /<!--[\s\S]*?-->|<!doctype[^>]*>|<(script|style)\b[^>]*>[\s\S]*?<\/\1>|<\/([a-z][a-z0-9-]*)\s*>|<([a-z][a-z0-9-]*)((?:\s+[^\s"'>/=]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s"'>]+))?)*)\s*(\/?)>|[^<]+|</gi;
        for (const m of html.matchAll(re)) {
            if (m[3]) {
                const e = new El(m[3]);
                for (const a of (m[4] || '').matchAll(/([^\s"'>/=]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'>]+)))?/g)) e.setAttribute(a[1], decode(a[2] ?? a[3] ?? a[4] ?? ''));
                at.insertBefore(e, null);
                if (!VOID.has(e.tagName) && !m[5]) at = e;
            } else if (m[2]) {
                const t = m[2].toUpperCase();
                let n = at;
                while (n !== document && n.tagName !== t) n = n.parentNode;
                if (n !== document) at = n.parentNode;
            } else if (!m[1] && !m[0].startsWith('<!') && m[0].trim()) at.insertBefore(new Text(decode(m[0])), null);
        }
    }

    return {document, El, fire, load, canShow};
}

/**
 * Buksan ang page. $file: ang HTML mula sa server. opts: random (Math.random), wide (false = mas makitid sa 1024 px),
 * rectOf (ang sukat ng isang element), confirm. Para sa ibang page: marker (text na nasa script nito lang), libs (ang mga
 * script ng public/js), path at search; at intervals: true para tumakbo rin ang setInterval sa pekeng orasan.
 */
function open(file, opts = {}) {
    const html = fs.readFileSync(file, 'utf8');
    const clock = {t: 0, id: 0, timers: [], errors: []};
    const sent = [];
    const onScreen = {top: 0, bottom: 20, left: 0, right: 100, width: 100, height: 20};
    const window = {_on: []};
    const hooks = {window, rectOf: el => el.hidden ? {top: 0, bottom: 0, left: 0, right: 0, width: 0, height: 0} : (opts.rectOf && opts.rectOf(el)) || onScreen};
    const {document, El, fire, load, canShow} = dom(hooks);
    load(html);

    const settle = async () => { for (let i = 0; i < 6; i++) await new Promise(r => setImmediate(r)); };
    const timer = (f, ms, args) => { clock.timers.push({id: ++clock.id, at: clock.t + Math.max(0, Number(ms) || 0), f, args}); return clock.id; };
    /** Ang oras ay umaandar nang ms; ang bawat timer ay tumatakbo sa sarili nitong oras. */
    async function advance(ms) {
        const end = clock.t + ms;
        for (;;) {
            await settle();
            const next = clock.timers.filter(x => x.at <= end).sort((a, b) => a.at - b.at || a.id - b.id)[0];
            if (!next) break;
            clock.timers = clock.timers.filter(x => x !== next);
            clock.t = Math.max(clock.t, next.at);
            try { next.f(...next.args); } catch (e) { clock.errors.push(e); }
        }
        clock.t = end;
        await settle();
    }
    const fetch = (u, o = {}) => new Promise((ok, fail) => {
        const q = new NodeURL(u, 'http://x' + (opts.path || '/chatbot/pages'));
        const s = {path: q.pathname, part: q.searchParams.get('part'), pages: q.searchParams.getAll('pages[]'), page: q.searchParams.get('page_name'), first: q.searchParams.get('first'),
            method: (o.method || 'GET').toUpperCase(), body: o.body ? JSON.parse(o.body) : null, url: u, at: clock.t, open: true, aborted: false};
        s.answer = async (data, status = 200) => {
            s.open = false;
            ok({ok: status >= 200 && status < 300, status, json: async () => { if (data === undefined) throw new SyntaxError('not JSON'); return structuredClone(data); }});
            await settle();
        };
        s.fail = async () => { s.open = false; fail(new TypeError('Failed to fetch')); await settle(); };
        if (o.signal) o.signal.addEventListener('abort', () => { s.aborted = true; if (!opts.ignoreAbort) { s.open = false; const e = new Error('aborted'); e.name = 'AbortError'; fail(e); } });
        sent.push(s);
    });

    const media = [];
    Object.assign(window, {
        document, fetch, console, URL, URLSearchParams, AbortController, structuredClone,
        addEventListener: El.prototype.addEventListener, removeEventListener: El.prototype.removeEventListener,
        setTimeout: (f, ms, ...args) => timer(f, ms, args), clearTimeout: id => { clock.timers = clock.timers.filter(x => x.id !== id); },
        setInterval: (f, ms) => { if (!opts.intervals) return 0; const again = () => { timer(again, ms, []); f(); }; return timer(again, ms, []); }, clearInterval: () => {},
        requestAnimationFrame: f => timer(() => f(clock.t), 0, []), cancelAnimationFrame: () => {},
        performance: {now: () => clock.t}, confirm: opts.confirm || (() => true), alert: () => {}, prompt: () => null,
        matchMedia: q => { const m = {media: q, matches: opts.wide !== false, _on: [], addEventListener: El.prototype.addEventListener}; media.push(m); return m; },
        innerHeight: 800, innerWidth: 1400, location: {search: opts.search || '', href: 'http://x' + (opts.path || '/chatbot/pages') + (opts.search || ''), reload: () => {}}, navigator: {},
        localStorage: {getItem: () => null, setItem: () => {}}, CSS: {escape: s => String(s).replace(/["\\]/g, '\\$&')},
    });
    window.window = window.self = window.globalThis = window;
    vm.createContext(window);
    if (opts.random) { window.__random = opts.random; vm.runInContext('Math.random = __random', window); }
    const root = path.join(__dirname, '..', '..');
    for (const js of opts.libs || ['chatbot-paste.js', 'chatbot-adgroups.js']) vm.runInContext(fs.readFileSync(path.join(root, 'public', 'js', js), 'utf8'), window, {filename: js});
    const script = [...html.matchAll(/<script(?![^>]*\bsrc=)[^>]*>([\s\S]*?)<\/script>/g)].map(m => m[1]).find(s => s.includes(opts.marker || '// list-load:start'));
    if (!script) throw new Error('the script of the page was not found');
    const rejections = [];
    process.on('unhandledRejection', e => rejections.push(String(e && e.message)));
    vm.runInContext(script, window, {filename: 'chatbot-pages.js'});

    const S = {window, document, clock, sent, settle, advance, fire, media, rejections};
    S.$ = id => document.getElementById(id);
    S.q = (sel, from = document) => from.querySelector(sel);
    S.qa = (sel, from = document) => from.querySelectorAll(sel);
    S.open = (p, part) => sent.filter(s => s.open && s.path === p && (part === undefined || s.part === part));
    S.one = (p, part) => { const l = S.open(p, part); if (l.length !== 1) throw new Error((part || p) + ': ' + l.length + ' open, not 1'); return l[0]; };
    /** Ang row ng page na kita (hindi hidden, hindi pinapalitan). */
    S.row = page => S.qa('tr[data-page]').find(tr => tr.attrs['data-page'] === page && !tr.hidden && !tr.inert && !tr.classList.contains('ag-sub')) || null;
    S.shown = () => S.qa('#cb-table tbody tr[data-page]').filter(tr => !tr.hidden && !tr.classList.contains('ag-sub')).map(tr => tr.attrs['data-page']);
    S.cell = (page, key) => { const row = S.row(page); return row && row.querySelector('td[data-key="' + key + '"]'); };
    S.check = page => S.row(page)?.querySelector('td[data-check]')?.textContent;
    S.today = page => S.row(page)?.querySelector('td[data-today]')?.textContent;
    S.ads = page => S.row(page)?.querySelector('[data-new-ads]')?.textContent;
    S.button = (text, from = document) => S.qa('button', from).find(b => b.textContent === text) || null;
    S.key = (target, key, extra = {}) => fire(target, 'keydown', {key, ...extra});
    S.type = (input, text) => { input.value = text; fire(input, 'input'); };
    /** Ang pindot ng mouse: ang down, ang focus, at (sa release) ang click kung nasa parehong element pa. */
    S.press = el => {
        fire(el, 'pointerdown'); fire(el, 'mousedown');
        let f = el;
        while (f && f.nodeType === 1 && !('tabindex' in f.attrs || f.tabIndex >= 0)) f = f.parentNode;
        if (f && f.nodeType === 1) f.focus(); else if (document.activeElement !== document.body) document.activeElement.blur();
        return {release: (over = el) => { fire(over, 'pointerup'); fire(over, 'mouseup'); if (over === el && el.isConnected && !el.hidden) el.click(); return over === el && el.isConnected; }};
    };
    /**
     * Ang tap sa touch screen: ang pointerdown at pointerup agad, pero ang click ay mamaya pa (hanggang mga 300 ms). Ang
     * click() ay pumipindot sa element na nasa ilalim ng daliri sa sandaling iyon: ang at() ang nagsasabi kung alin.
     */
    S.tap = (el, at = () => el) => {
        fire(el, 'pointerdown', {pointerType: 'touch', buttons: 1});
        return {
            up: () => fire(el, 'pointerup', {pointerType: 'touch', buttons: 0}),
            click: () => { const hit = at(); fire(hit, 'mousedown'); fire(hit, 'mouseup'); hit.click(); return hit; },
        };
    };
    S.canShow = canShow;
    S.paste = (target, text) => fire(target, 'paste', {clipboardData: {getData: () => text}});
    S.search = text => S.type(S.$('f-q'), text);
    /** Ang filter ng Check: ang mga uri na ito lang ang naka-check. */
    S.filterCheck = kinds => {
        S.qa('button').find(b => b.getAttribute('aria-label') === 'Filter Check').click();
        for (const label of S.qa('#hf-list label')) { const box = label.querySelector('input'); if (box.checked !== kinds.includes(label.textContent)) box.click(); }
        // Ang listahan ay pinipinta ulit sa bawat pindot: ulitin hanggang tama ang lahat.
        for (let i = 0; i < 10; i++) {
            const wrong = S.qa('#hf-list label').find(l => l.querySelector('input').checked !== kinds.includes(l.textContent));
            if (!wrong) break;
            wrong.querySelector('input').click();
        }
        S.$('hf-close').click();
    };
    /** Ang naka-tick na mga page (checkbox ng row), at ang hindi pa naka-save na mga cell. */
    S.picked = () => S.qa('.cb-pick').filter(b => b.checked).map(b => b.closest('tr').attrs['data-page']);
    S.pending = () => S.qa('td.cb-pending').map(td => td.closest('tr').attrs['data-page'] + '.' + td.attrs['data-key']);
    S.selected = () => [...new Set(S.qa('td.cb-sel').map(td => td.closest('tr').attrs['data-page']))];
    return S;
}

module.exports = {open};
