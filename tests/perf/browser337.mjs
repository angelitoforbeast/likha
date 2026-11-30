#!/usr/bin/env node
// Spec 337: the chatbot pages screen in the installed Chrome (headless), with the throwaway database of pages336.php and
// serve337.php. The later parts are held back, failed or let through in the browser, so each moment can be looked at. No
// outside host can be reached: every name except 127.0.0.1 fails, and the CDN stylesheet is replaced by a small stand-in
// (the real Tailwind isn't installed here), so the look is only approximate.
//   node tests/perf/browser337.mjs [--shots=folder]
// It starts and stops its own web server (port 8337) and its own Chrome (port 9377).
import {spawn, spawnSync} from 'node:child_process';
import {mkdirSync, rmSync, writeFileSync} from 'node:fs';
import {join, dirname} from 'node:path';
import {fileURLToPath} from 'node:url';
import {Cdp, Page, sleep} from './cdp.mjs';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const work = join(root, 'storage', 'framework', 'testing', 'perf336');
const shots = (process.argv.find(a => a.startsWith('--shots=')) || '').slice(8);
const PHP = process.env.PHP || 'C:/Users/Forbeast/.config/herd/bin/php84/php.exe';
const CHROME = process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const BASE = 'http://127.0.0.1:8337';
const started = [];
const stop = () => { for (const p of started.splice(0)) spawnSync('taskkill', ['/pid', String(p.pid), '/T', '/F'], {stdio: 'ignore'}); };
process.on('exit', stop);
const up = async url => { for (let i = 0; i < 120; i++) { try { const r = await fetch(url); if (r.ok) return r; } catch (e) { /* not yet */ } await sleep(250); } throw new Error('not up: ' + url); };

// A small stand-in for the utilities this screen needs to lay out.
const CSS = `*{box-sizing:border-box}body{margin:0;font:14px system-ui;color:#111}.hidden{display:none!important}.fixed{position:fixed}.absolute{position:absolute}.relative{position:relative}.inset-0{inset:0}.z-50{z-index:50}
.flex{display:flex}.inline-flex{display:inline-flex}.block{display:block}.flex-wrap{flex-wrap:wrap}.flex-col{flex-direction:column}.items-start{align-items:flex-start}.items-center{align-items:center}.items-end{align-items:flex-end}.gap-1{gap:4px}.gap-2{gap:8px}.gap-3{gap:12px}
.min-w-0{min-width:0}.flex-1{flex:1}.shrink-0{flex-shrink:0}.break-words{overflow-wrap:anywhere}.truncate{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.w-full{width:100%}.h-4{height:16px}.w-4{width:16px}
.text-xs{font-size:12px}.text-slate-400,.text-slate-500{color:#64748b}.text-blue-700{color:#1d4ed8}.underline{text-decoration:underline}.font-medium{font-weight:500}.ml-1{margin-left:4px}.mb-2{margin-bottom:8px}.mb-3{margin-bottom:12px}.mt-1{margin-top:4px}.px-3{padding-left:12px;padding-right:12px}.py-2{padding-top:8px;padding-bottom:8px}
.bg-white{background:#fff}.bg-blue-600{background:#2563eb}.text-white{color:#fff}.rounded{border-radius:4px}.align-top{vertical-align:top}.text-left{text-align:left}
.cb-page{display:flex;flex-direction:column;height:80vh}.cb-scroll{flex:1;min-height:16rem;overflow:auto;border:1px solid #e2e8f0}.cb-btn{border:1px solid #cbd5e1;padding:4px 8px;background:#fff}#pe,#long{background:rgba(0,0,0,.3)}`;

// Before the page's own scripts: later parts (and automatic Checks) wait until they are let through, and every call is listed.
const HOLD = `(() => {
    const real = window.fetch.bind(window), waiting = [];
    window.__t = {mode: {stats: 'hold', checks: 'hold', new_ads: 'hold', check: 'hold'}, calls: [],
        set(mode) { Object.assign(this.mode, mode); for (const w of waiting.splice(0)) w(); }, waiting: () => waiting.length};
    window.fetch = async (u, o = {}) => {
        const q = new URL(u, location.href), what = q.pathname === '/chatbot/data/extra' ? q.searchParams.get('part') : q.pathname === '/chatbot/check' && (o.method || 'GET') === 'GET' ? 'check' : null;
        __t.calls.push(what || q.pathname + q.search);
        if (!what) return real(u, o);
        while (__t.mode[what] === 'hold') {
            await new Promise((ok, no) => { waiting.push(ok); o.signal?.addEventListener('abort', () => no(new DOMException('aborted', 'AbortError'))); });
        }
        return __t.mode[what] === 'fail' ? new Response('{"message":"made-up failure"}', {status: 500}) : real(u, o);
    };
})();`;

const results = [];
const check = (name, ok, detail = '') => { results.push([name, ok]); console.log((ok ? 'ok   ' : 'FAIL ') + name + (ok || !detail ? '' : ': ' + JSON.stringify(detail))); };

async function main() {
    const profile = join(work, 'chrome-' + Date.now());
    mkdirSync(profile, {recursive: true});
    started.push(spawn(PHP, ['-S', '127.0.0.1:8337', '-t', 'public', 'tests/perf/serve337.php'], {cwd: root, stdio: 'ignore'}));
    started.push(spawn(CHROME, ['--headless=new', '--remote-debugging-port=9377', `--user-data-dir=${profile}`, '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1',
        '--disable-background-networking', '--disable-component-update', '--disable-sync', '--disable-extensions', '--no-first-run', '--no-default-browser-check', '--disable-default-apps', 'about:blank'], {stdio: 'ignore'}));
    await up(BASE + '/chatbot/pages');
    const cdp = await Cdp.connect((await (await up('http://127.0.0.1:9377/json/version')).json()).webSocketDebuggerUrl);
    const shot = async (page, name) => {
        if (!shots) return;
        // Only the chatbot panel: the header above it shows this computer's real disk space.
        const clip = await page.ev(`(() => { const b = document.querySelector('#cbot').getBoundingClientRect(); return {x: 0, y: Math.max(0, b.top), width: Math.min(innerWidth, document.documentElement.clientWidth), height: Math.min(b.bottom, innerHeight) - Math.max(0, b.top), scale: 1}; })()`);
        const {data} = await page.send('Page.captureScreenshot', {format: 'png', clip});
        writeFileSync(join(shots, name), Buffer.from(data, 'base64'));
    };
    const open = async (size = {width: 1400, height: 800}) => {
        const page = await Page.open(cdp, size);
        await page.send('Page.addScriptToEvaluateOnNewDocument', {source: HOLD});
        await page.send('Fetch.enable', {patterns: [{urlPattern: '*cdn.tailwindcss.com*'}]});
        const js = 'document.head.append(Object.assign(document.createElement("style"), {textContent: ' + JSON.stringify(CSS) + '}));';
        cdp.on(m => { if (m.sessionId === page.sid && m.method === 'Fetch.requestPaused') page.send('Fetch.fulfillRequest', {requestId: m.params.requestId, responseCode: 200,
            responseHeaders: [{name: 'Content-Type', value: 'application/javascript'}], body: Buffer.from(js).toString('base64')}).catch(() => {}); });
        await page.goto(BASE + '/chatbot/pages');
        await page.waitFor('document.querySelector("td[data-today]") && __t.waiting() >= 2');
        return page;
    };
    const row = p => `document.querySelector('tr[data-page="${p}"]')`;
    const look = (page, p) => page.ev(`(() => { const r = ${row(p)}; return r && {today: r.querySelector('td[data-today]')?.textContent, last: r.querySelector('td[data-last-chat]')?.textContent,
        check: r.querySelector('td[data-check]')?.innerText, ads: r.querySelector('[data-new-ads]')?.textContent ?? null, button: r.querySelector('[data-ag-toggle]')?.getAttribute('aria-label') ?? null}; })()`);
    const AD = 'Perf Page 003', PAGE = 'Perf Page 001';

    // 1. Every part is held back: the table is there, and it can be edited.
    const page = await open();
    const held = [await look(page, PAGE), await look(page, AD)];
    check('held back: the four values say Calculating...', held[0].today === 'Calculating...' && held[0].last === 'Calculating...' && held[0].check.startsWith('Calculating...') && held[0].ads === null
        && held[1].ads === 'New ads: Calculating...' && held[1].button.includes('new ads: Calculating...'), held);
    check('held back: nothing on the screen says undefined or null', !(await page.ev('/\\b(undefined|null|NaN)\\b/.test(document.querySelector("#cb-table").innerText)')));
    await shot(page, '337-1-held-back.png');

    // 2. Someone edits (a text dialog, then an image cell), has a page ticked, scrolled the table, and opened the Ad groups.
    await page.ev(`(() => { const b = document.querySelector('#cb-box'); window.__row = ${row(PAGE)}; __row.querySelector('.cb-pick').click(); __row.querySelector('td[data-key="price"] .cb-edit').click(); return true; })()`);
    await page.waitFor('!document.querySelector("#long").classList.contains("hidden")');
    await page.send('Input.insertText', {text: 'typed while the parts load '});
    // The dialog saves by itself 0.8 s after the typing, and a save builds that page's row again, as it always did (when the
    // save starts, and when its "Saved" mark goes away after 2.5 s). Only after that is the row marked and the parts let
    // through, so a new row can only come from a part.
    await page.waitFor(`__t.calls.includes('/chatbot/cell')`, 20000);
    await sleep(4500);
    const saved = await page.ev(`(() => { const r = ${row(PAGE)}, was = window.__row !== r; window.__row = r; return was; })()`);
    check('control: the save of the typed text, not a part, built the row again', saved && (await look(page, PAGE)).today === 'Calculating...', [saved, await look(page, PAGE)]);
    const before = await page.ev(`({focus: document.activeElement.id || document.activeElement.tagName, text: document.activeElement.value})`);
    await page.ev(`__t.set({stats: 'pass', checks: 'pass'})`);
    await page.waitFor(`${row(PAGE)}.querySelector('td[data-today]').textContent !== 'Calculating...' && !${row(PAGE)}.querySelector('td[data-check]').innerText.startsWith('Calculating')`, 60000);
    const after = await page.ev(`({focus: document.activeElement.id || document.activeElement.tagName, text: document.activeElement.value, same: window.__row === ${row(PAGE)}, picked: ${row(PAGE)}.querySelector('.cb-pick').checked,
        open: !document.querySelector('#long').classList.contains('hidden')})`);
    check('typing in the dialog while stats and checks arrive: text, focus, the dialog, the row and the tick stay', before.text.includes('typed while') && after.text === before.text
        && after.focus === before.focus && after.same && after.picked && after.open, [before, after]);
    await page.ev(`document.querySelector('#long-close, #long button')?.click()`);
    await sleep(300);
    await page.ev(`(() => { const t = [...${row(AD)}.querySelectorAll('button')].find(b => b.hasAttribute('data-ag-toggle')); t.click(); return true; })()`);
    await page.waitFor(`${row(AD)}.querySelector('[data-ag-toggle]').getAttribute('aria-expanded') === 'true' && document.querySelectorAll('tr.ag-sub').length > 0`, 30000);
    await page.ev(`(() => { const b = document.querySelector('#cb-box'); b.scrollTop = 40; b.scrollLeft = 120; window.__ad = ${row(AD)}; window.__subs = document.querySelectorAll('tr.ag-sub').length;
        const img = [...__ad.querySelectorAll('td[data-key]')].find(td => td.dataset.key === 'picture'); img.querySelector('.cb-edit').click(); return true; })()`);
    await page.send('Input.insertText', {text: 'https://example.test/typed.jpg'});
    const b2 = await page.ev(`({value: document.activeElement.value, tag: document.activeElement.tagName, top: document.querySelector('#cb-box').scrollTop, left: document.querySelector('#cb-box').scrollLeft})`);
    await page.ev(`clearTimeout(0) || __t.set({new_ads: 'pass'})`);
    await page.waitFor(`!${row(AD)}.querySelector('[data-new-ads]').textContent`, 120000);
    const a2 = await page.ev(`({value: document.activeElement.value, tag: document.activeElement.tagName, top: document.querySelector('#cb-box').scrollTop, left: document.querySelector('#cb-box').scrollLeft,
        same: window.__ad === ${row(AD)}, open: ${row(AD)}.querySelector('[data-ag-toggle]').getAttribute('aria-expanded'), subs: document.querySelectorAll('tr.ag-sub').length === window.__subs, badge: ${row(AD)}.querySelector('[data-ag-toggle]').innerText})`);
    check('typing in a cell with the Ad groups open while the new ads arrive: text, focus, scroll, panel and row stay', b2.tag === 'INPUT' && a2.tag === 'INPUT' && a2.value === b2.value && a2.top === b2.top
        && a2.left === b2.left && a2.same && a2.open === 'true' && a2.subs, [b2, a2]);
    check('the new ads of the page are shown', /\d+ new/.test(a2.badge), a2.badge);
    await shot(page, '337-2-typing-when-ads-arrive.png');
    const order = await page.ev('__t.calls');
    const first = order.findIndex(c => String(c).startsWith('/chatbot/data'));
    check('the order: the list with first=1, then stats and checks, then new ads', String(order[first]).includes('first=1') && order.indexOf('stats') > first && order.indexOf('checks') > first
        && order.indexOf('new_ads') > Math.max(order.indexOf('stats'), order.indexOf('checks')), order.slice(0, 8));
    await page.ev('document.activeElement.blur()');

    // 3. Every part fails: Unavailable, one line each with Retry, no Check by itself, and the list still works.
    const failed = await open();
    await failed.ev(`__t.set({stats: 'fail', checks: 'fail', new_ads: 'fail'})`);
    await failed.waitFor(`document.querySelectorAll('#list-parts button').length === 3`, 120000);
    const f = await look(failed, AD);
    check('failed parts: the four values say Unavailable', f.today === 'Unavailable' && f.last === 'Unavailable' && f.check.startsWith('Unavailable') && f.ads === 'New ads: UnavailableRetry', f);
    check('failed parts: no Check runs by itself', !(await failed.ev(`__t.calls.includes('check')`)));
    check('failed parts: the messages show no details', !(await failed.ev(`document.body.innerText.includes('made-up failure')`)));
    check('failed parts: the filter still works', await failed.ev(`(() => { const q = document.querySelector('#f-q'); q.value = 'Page 17'; q.dispatchEvent(new Event('input', {bubbles: true})); return document.querySelector('#count').textContent; })()`)
        .then(t => t.startsWith('10 of 180')), await failed.ev(`document.querySelector('#count').textContent`));
    await failed.ev(`(() => { const q = document.querySelector('#f-q'); q.value = ''; q.dispatchEvent(new Event('input', {bubbles: true})); return true; })()`);
    await shot(failed, '337-3-failed.png');
    await failed.ev(`(() => { __t.set({stats: 'pass'}); const b = document.querySelector('#list-parts button[data-part="stats"]'); b.focus(); b.click(); return true; })()`);
    await failed.waitFor(`document.querySelectorAll('#list-parts button').length === 2 && /^\\d+$/.test(${row(PAGE)}.querySelector('td[data-today]').textContent)`, 60000);
    check('Retry of one part: its values appear, the others stay Unavailable, the focus stays in the box', (await look(failed, PAGE)).check.startsWith('Unavailable') && await failed.ev(`document.querySelector('#list-parts').contains(document.activeElement)`),
        [await look(failed, PAGE), await failed.ev('document.activeElement.outerHTML.slice(0, 150)')]);

    // 4. A phone's width (390 px), with the parts held back and then failed.
    const phone = await open({width: 390, height: 800});
    const toValues = () => phone.ev(`(() => { const b = document.querySelector('#cb-box'), td = b.querySelector('td[data-check]'); b.scrollLeft += td.getBoundingClientRect().left - b.getBoundingClientRect().left - 10; return true; })()`);
    await toValues();
    await shot(phone, '337-4-phone-held-back.png');
    await phone.ev(`__t.set({stats: 'fail', checks: 'fail', new_ads: 'fail'})`);
    await phone.waitFor(`document.querySelectorAll('#list-parts button').length === 3`, 120000);
    const box = await phone.ev(`(() => { const b = document.querySelector('#list-parts').getBoundingClientRect(); return {left: b.left, right: b.right, wide: window.innerWidth, scroll: document.querySelector('#list-parts').scrollWidth <= Math.ceil(b.width)}; })()`);
    check('390 px: the failed-part lines fit the screen', box.left >= 0 && box.right <= box.wide && box.scroll, box);
    await toValues();
    await shot(phone, '337-5-phone-failed.png');

    const errors = [page, failed, phone].flatMap(p => p.errors).filter(e => !/tailwind|alpine/i.test(e));
    check('no script errors', errors.length === 0, errors.slice(0, 3));
    cdp.close();
    stop();
    await sleep(1000);
    rmSync(profile, {recursive: true, force: true});
    console.log(`${results.filter(r => r[1]).length} of ${results.length} passed`);
}

main().then(() => process.exit(results.every(r => r[1]) ? 0 : 1), e => { console.error(e); process.exit(1); });
