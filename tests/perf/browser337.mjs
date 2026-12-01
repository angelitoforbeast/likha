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
    window.__t = {mode: {list: 'pass', stats: 'hold', checks: 'hold', new_ads: 'hold', check: 'hold', post: 'pass'}, answer: {}, calls: [], posts: [],
        set(mode) { Object.assign(this.mode, mode); for (const w of waiting.splice(0)) w(); }, waiting: () => waiting.length};
    window.fetch = async (u, o = {}) => {
        if ((o.method || 'GET') === 'POST') __t.posts.push([new URL(u, location.href).pathname, o.body]);
        // A person's Check again (POST /chatbot/check): a made-up answer, or one that the server can't give.
        if ((o.method || 'GET') === 'POST' && new URL(u, location.href).pathname === '/chatbot/check' && __t.mode.post === 'answer') return new Response(JSON.stringify(__t.answer.post), {status: 200, headers: {'Content-Type': 'application/json'}});
        if ((o.method || 'GET') === 'POST' && new URL(u, location.href).pathname === '/chatbot/check' && __t.mode.post === 'fail') return new Response('{"message":"made-up failure"}', {status: 500});
        const q = new URL(u, location.href), what = q.pathname === '/chatbot/data/extra' ? q.searchParams.get('part') : q.pathname === '/chatbot/check' && (o.method || 'GET') === 'GET' ? 'check' : null;
        __t.calls.push(what || q.pathname + q.search);
        // The list is asked for at once, and its answer waits: what it says is from before any later edit.
        if (q.pathname === '/chatbot/data' && __t.mode.list === 'hold') {
            const res = await real(u, o);
            while (__t.mode.list === 'hold') await new Promise(ok => waiting.push(ok));
            return res;
        }
        if (!what) return real(u, o);
        while (__t.mode[what] === 'hold') {
            await new Promise((ok, no) => { waiting.push(ok); o.signal?.addEventListener('abort', () => no(new DOMException('aborted', 'AbortError'))); });
        }
        if (__t.answer[what]) return new Response(JSON.stringify(__t.answer[what]), {status: 200, headers: {'Content-Type': 'application/json'}});
        if (__t.mode[what] === '429') return new Response('{"message":"made-up limit"}', {status: 429});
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

    // The data has no saved Check, so a page stays on Calculating... until its own Check runs. Where a Check must arrive, the
    // checks part gets a made-up answer (canned).
    const result = (status, reasons = []) => ({status, reasons, warnings: [], notes: [], content: null, unchecked: 0, checked_at: '2026-12-01 08:00'});
    const names = n => Array.from({length: n}, (_, i) => 'Perf Page ' + String(i + 1).padStart(3, '0'));
    const ALL = names(180);
    const canned = fn => JSON.stringify(Object.fromEntries(ALL.map((p, i) => [p, fn(i)])));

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
    await page.ev(`(() => { __t.answer.checks = ${canned(() => result('ok'))}; __t.set({stats: 'pass', checks: 'pass'}); return true; })()`);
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

    // 5. Amendment 1: an image-link editor and the text dialog are open while the Checks arrive (A3).
    const edit = await open();
    await edit.ev(`(() => { __t.answer.checks = ${canned(() => result('ok'))}; ${row(PAGE)}.querySelector('td[data-key="picture"] .cb-edit').click(); return true; })()`);
    const box0 = await edit.ev(`(() => { const b = ${row(PAGE)}.querySelector('td[data-key="picture"] input'); window.__box = b; return {open: !!b, focus: document.activeElement === b}; })()`);
    await edit.ev(`__t.set({checks: 'pass'})`);
    await edit.waitFor(`${row(PAGE)}.querySelector('td[data-check]').innerText.includes('All values pass')`);
    const box1 = await edit.ev(`({same: ${row(PAGE)}.querySelector('td[data-key="picture"] input') === window.__box, focus: document.activeElement === window.__box})`);
    await edit.send('Input.dispatchKeyEvent', {type: 'keyDown', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27});
    await edit.send('Input.dispatchKeyEvent', {type: 'keyUp', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27});
    await sleep(500);
    const box2 = await edit.ev(`({left: !!${row(PAGE)}.querySelector('td[data-key="picture"] input'), pencil: !!${row(PAGE)}.querySelector('td[data-key="picture"] .cb-edit')})`);
    await edit.ev(`(() => { __t.posts.length = 0; ${row(PAGE)}.querySelector('td[data-key="picture"] .cb-edit').click(); return true; })()`);
    await edit.send('Input.insertText', {text: 'https://example.test/after-the-check.jpg'});
    await edit.waitFor(`__t.posts.some(([p, b]) => p === '/chatbot/cell' && b.includes('after-the-check'))`, 15000).catch(() => {});
    const cellPosts = await edit.ev(`__t.posts.filter(([p]) => p === '/chatbot/cell').length`);
    check('an image-link editor open while the Checks arrive: it stays, Escape closes it, and a new edit is saved', box0.open && box0.focus && box1.same && box1.focus && !box2.left && box2.pencil && cellPosts > 0, [box0, box1, box2, cellPosts]);
    const dlg = await open();
    await dlg.ev(`(() => { __t.answer.checks = ${canned(() => result('ok'))}; ${row(PAGE)}.querySelector('td[data-key="price"] .cb-edit').click(); return true; })()`);
    await dlg.waitFor('!document.querySelector("#long").classList.contains("hidden")');
    const d1 = await dlg.ev(`(() => { window.__r = ${row(PAGE)}; return document.activeElement.value; })()`);
    await dlg.ev(`__t.set({checks: 'pass'})`);
    await dlg.waitFor(`${row(PAGE)}.querySelector('td[data-check]').innerText.includes('All values pass')`);
    const d2 = await dlg.ev(`({value: document.activeElement.value, id: document.activeElement.id, open: !document.querySelector('#long').classList.contains('hidden'), same: window.__r === ${row(PAGE)}})`);
    check('the text dialog open while the Checks arrive: the dialog, its text, the focus and the row stay', d2.open && d2.value === d1 && d2.id === 'long-text' && d2.same, [d1, d2]);

    // 6. Amendment 1: a person's Check fails, and then a save must be sent (A1).
    const broken = await open();
    await broken.ev(`(() => { __t.answer.checks = ${canned(() => result('ok'))}; __t.set({checks: 'pass', stats: 'pass', new_ads: 'pass'}); return true; })()`);
    await broken.waitFor(`${row(PAGE)}.querySelector('td[data-check]').innerText.includes('Check again')`, 60000);
    await broken.ev(`(() => { __t.mode.post = 'fail'; [...${row(PAGE)}.querySelectorAll('td[data-check] button')].find(b => b.textContent === 'Check again').click(); return true; })()`);
    await broken.waitFor(`${row(PAGE)}.querySelector('td[data-check]').innerText.includes('Could not check')`, 15000).catch(() => {});
    const err = await broken.ev(`(() => { const t = ${row(PAGE)}.querySelector('td[data-check]').innerText; __t.mode.post = 'pass'; __t.posts.length = 0; ${row('Perf Page 002')}.querySelector('td[data-key="price"] .cb-edit').click(); return t; })()`);
    await broken.waitFor('!document.querySelector("#long").classList.contains("hidden")');
    await broken.send('Input.insertText', {text: '7'});
    await broken.waitFor(`__t.posts.some(([p]) => p === '/chatbot/cell')`, 15000).catch(() => {});
    const sent = await broken.ev(`__t.posts.filter(([p]) => p === '/chatbot/cell').length`);
    await broken.ev(`(() => { const q = document.querySelector('#f-q'); q.value = 'Page 17'; q.dispatchEvent(new Event('input', {bubbles: true})); return true; })()`);
    await sleep(300);
    const visibleRows = await broken.ev(`[...document.querySelectorAll('#cb-table tbody tr[data-page]')].filter(t => !t.hidden).length`);
    check('a failed Check: its error and Check again are shown, the next save is sent, and search hides rows', err.includes('Could not check (500)') && err.includes('Check again') && sent > 0 && visibleRows === 10, [err, sent, visibleRows]);

    // 7. Amendment 1: Select all during a reload with a Check filter on (A4).
    const filter = await open();
    await filter.ev(`(() => { __t.answer.checks = ${canned(i => i === 0 || i === 5 ? result('x', ['Missing: Price']) : result('ok'))}; __t.set({checks: 'pass', stats: 'pass', new_ads: 'pass'}); return true; })()`);
    await filter.waitFor(`${row(PAGE)}.querySelector('td[data-check]').innerText.length > 0 && !${row(PAGE)}.querySelector('td[data-check]').innerText.includes('Calculating')`, 60000);
    await filter.ev(`(() => { document.querySelector('button[aria-label="Filter Check"]').click(); return true; })()`);
    await filter.ev(`(() => { for (let n = 0; n < 12; n++) { const l = [...document.querySelectorAll('#hf-list label')].find(x => x.querySelector('input').checked !== (x.textContent === 'x')); if (!l) break; l.querySelector('input').click(); } document.querySelector('#hf-close').click(); return true; })()`);
    const listed = `[...document.querySelectorAll('#cb-table tbody tr[data-page]')].filter(t => !t.hidden && !t.classList.contains('ag-sub')).map(t => t.dataset.page)`;
    await filter.waitFor(`(${listed}).length === 2`, 15000).catch(() => {});
    const before7 = await filter.ev(listed);
    // A pasted value is saved, which reloads the list; the parts are held back again.
    await filter.ev(`(() => { __t.set({checks: 'hold', stats: 'hold', new_ads: 'hold'}); __t.calls.length = 0; const td = ${row(PAGE)}.querySelector('td[data-key="quantity"]'); td.click();
        const data = new DataTransfer(); data.setData('text/plain', String(Date.now() % 90 + 2)); td.dispatchEvent(new ClipboardEvent('paste', {clipboardData: data, bubbles: true, cancelable: true})); document.querySelector('#bar-save').click(); return true; })()`);
    await filter.waitFor(`__t.calls.includes('checks') && ${row(PAGE)}.querySelector('td[data-check]').innerText.includes('Calculating')`, 60000);
    const during7 = await filter.ev(listed);
    await filter.ev(`document.querySelector('#sel-all').click()`);
    await sleep(300);
    const picked7 = await filter.ev(`({apply: document.querySelector('#bulk-apply').textContent, ticked: [...document.querySelectorAll('.cb-pick')].filter(b => b.checked).map(b => b.closest('tr').dataset.page)})`);
    await shot(filter, '337-6-select-all-while-checks-load.png');
    check('Select all during a reload with a Check filter on: only the pages that matched', JSON.stringify(before7) === JSON.stringify([ALL[0], ALL[5]]) && JSON.stringify(during7) === JSON.stringify(before7)
        && picked7.apply === 'Apply to 2 selected' && JSON.stringify(picked7.ticked.sort()) === JSON.stringify([ALL[0], ALL[5]]), [before7, during7, picked7]);

    // 8. Amendment 2 (N1): paste, Save, the pencil and a typed link, and then the list arrives before the link's autosave.
    const nested = await open();
    const LINK = 'Perf Page 002', NOCHECK = 'Perf Page 004';
    await nested.ev(`(() => { __t.answer.checks = ${canned(i => i === 3 ? null : result('ok'))}; __t.set({stats: 'pass', checks: 'pass', new_ads: 'pass'}); return true; })()`);
    await nested.waitFor(`${row(LINK)}.querySelector('td[data-check]').innerText.includes('Check again') && ![...document.querySelectorAll('[data-new-ads]')].some(e => e.textContent)`, 120000);
    await nested.ev(`(() => { __t.set({list: 'hold'}); __t.calls.length = 0; __t.posts.length = 0; const td = ${row(PAGE)}.querySelector('td[data-key="quantity"]'); td.click();
        const data = new DataTransfer(); data.setData('text/plain', String(Date.now() % 90 + 2)); td.dispatchEvent(new ClipboardEvent('paste', {clipboardData: data, bubbles: true, cancelable: true})); document.querySelector('#bar-save').click(); return true; })()`);
    await nested.waitFor(`__t.calls.some(c => String(c).startsWith('/chatbot/data?')) && __t.waiting() > 0`, 60000);
    const at8 = nested.errors.length;
    await nested.ev(`(() => { __t.posts.length = 0; ${row(LINK)}.querySelector('td[data-key="picture"] .cb-edit').click(); document.activeElement.select(); return true; })()`);
    await nested.send('Input.insertText', {text: 'https://example.test/typed-before-the-list.jpg'});
    const typed8 = await nested.ev(`(() => { const a = document.activeElement, r = {tag: a.tagName, value: a.value, posts: __t.posts.filter(([p]) => p === '/chatbot/cell').length};
        __t.blurs = 0; a.addEventListener('blur', () => { __t.blurs++; __t.blurConnected = a.isConnected; }); __t.answer.check = ${JSON.stringify(result('ok'))}; __t.set({list: 'pass', check: 'pass'}); return r; })()`);
    await nested.waitFor(`__t.posts.some(([p, b]) => p === '/chatbot/cell' && b.includes('typed-before-the-list')) && __t.calls.includes('stats') && __t.calls.includes('checks')`, 20000).catch(() => {});
    await nested.waitFor(`__t.calls.includes('check') && !/Calculating|Checking/.test(document.querySelector('#cb-table').innerText)`, 120000).catch(() => {});
    const done8 = await nested.ev(`({post: __t.posts.filter(([p, b]) => p === '/chatbot/cell' && b.includes('typed-before-the-list')).length, calls: __t.calls.filter(c => ['stats', 'checks', 'new_ads', 'check'].includes(c)),
        left: (document.querySelector('#cb-table').innerText.match(/Calculating/g) || []).length, unavailable: (document.querySelector('#cb-table').innerText.match(/Unavailable/g) || []).length,
        auto: ${row(NOCHECK)}.querySelector('td[data-check]').innerText, ads: ${row(AD)}.querySelector('[data-ag-toggle]').innerText, blurs: __t.blurs, blurConnected: __t.blurConnected})`);
    const errors8 = nested.errors.splice(at8), expected8 = errors8.filter(e => /NotFoundError/.test(e) && /no longer a child|not a child/.test(e));
    console.log('     N1 in this Chrome: ' + JSON.stringify({blurs: done8.blurs, stillInThePageAtTheBlur: done8.blurConnected ?? null, errors: errors8.map(e => e.split('\n')[0])}));
    check('a link typed when the list arrives: the edit is sent, stats, checks and new ads are asked for, and Check, new ads and the automatic Check finish', typed8.tag === 'INPUT' && typed8.value === 'https://example.test/typed-before-the-list.jpg'
        && typed8.posts === 0 && done8.post === 1 && ['stats', 'checks', 'new_ads', 'check'].every(c => done8.calls.includes(c)) && done8.left === 0 && done8.unavailable === 0 && done8.auto.includes('All values pass')
        && /\d+ new/.test(done8.ads), [typed8, done8]);
    check('that page: no error except the one that the nested render gives at base too', errors8.length === expected8.length && expected8.length <= 1, errors8);
    await shot(nested, '337-7-link-typed-when-the-list-arrives.png');

    // 9. Amendment 2 (N5): the popup is open only because Check again in it has the focus, and the cell is painted again.
    const focus = await open();
    await focus.ev(`(() => { __t.answer.checks = ${canned(() => result('x', ['Missing: Price', 'Missing: Landing page']))}; __t.set({checks: 'pass', stats: 'pass'}); return true; })()`);
    await focus.waitFor(`${row(PAGE)}.querySelector('[data-chk="again"]') !== null`, 60000);
    const popup = `(() => { const td = ${row(PAGE)}.querySelector('td[data-check]'), pop = td.querySelector('.cb-chk-pop'), a = document.activeElement;
        return {chk: a.dataset.chk || a.tagName, inCell: td.contains(a), shown: !!pop && getComputedStyle(pop).display !== 'none', open: !!td.querySelector('.cb-chk-open'), hover: td.matches(':hover'), inPopup: !!a.closest('.cb-chk-pop')}; })()`;
    // As the keyboard does it: the toggle shows the popup by its focus, and Tab goes into it.
    await focus.ev(`${row(PAGE)}.querySelector('[data-chk="toggle"]').focus()`);
    for (let i = 0; i < 5 && (await focus.ev(popup)).chk !== 'again'; i++) {
        await focus.send('Input.dispatchKeyEvent', {type: 'keyDown', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9});
        await focus.send('Input.dispatchKeyEvent', {type: 'keyUp', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9});
    }
    const p1 = await focus.ev(`(() => { window.__again = document.activeElement; return ${popup}; })()`);
    // A 429 on the new ads starts a hold, which paints every Check cell again.
    await focus.ev(`(() => { __t.set({new_ads: '429'}); return true; })()`);
    await focus.waitFor('!window.__again.isConnected', 20000).catch(() => {});
    const p2 = await focus.ev(`({...${popup}, replaced: !window.__again.isConnected})`);
    // Enter on it, as the keyboard does: "Checking…" has no such control, so the cell has the focus until the result is there.
    await focus.ev(`(() => { window.__again = document.activeElement; __t.mode.post = 'answer'; __t.answer.post = {page: '${PAGE}', ...${JSON.stringify(result('x', ['Missing: Price']))}}; document.activeElement.click(); return true; })()`);
    await focus.waitFor(`!window.__again.isConnected && ${row(PAGE)}.querySelector('[data-chk="again"]') !== null`, 20000).catch(() => {});
    const p3 = await focus.ev(`({...${popup}, replaced: !window.__again.isConnected})`);
    console.log('     N5 in this Chrome: before ' + JSON.stringify(p1) + ', after the repaint ' + JSON.stringify(p2) + ', after Check again ' + JSON.stringify(p3));
    check('Check again itself: when the new result is there, it has the focus again in a visible popup', p3.replaced && p3.chk === 'again' && p3.inCell && p3.shown && !p3.open, p3);
    check('Check again in a popup that only its focus keeps open: after the cell is painted again it has the focus, the popup is visible, and cb-chk-open is not left on', p1.chk === 'again' && p1.inPopup && p1.shown && !p1.open && !p1.hover
        && p2.replaced && p2.chk === 'again' && p2.inCell && p2.shown && !p2.open && !p2.hover, [p1, p2]);
    await shot(focus, '337-8-popup-kept-by-its-focus.png');

    const errors = [page, failed, phone, edit, dlg, broken, filter, nested, focus].flatMap(p => p.errors).filter(e => !/tailwind|alpine/i.test(e));
    check('no script errors', errors.length === 0, errors.slice(0, 3));
    cdp.close();
    stop();
    await sleep(1000);
    rmSync(profile, {recursive: true, force: true});
    console.log(`${results.filter(r => r[1]).length} of ${results.length} passed`);
}

main().then(() => process.exit(results.every(r => r[1]) ? 0 : 1), e => { console.error(e); process.exit(1); });
