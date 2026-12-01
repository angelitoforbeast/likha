#!/usr/bin/env node
// Spec 338, release 1: the real flow editor in the installed Chrome (headless), with real mouse, touch and keyboard input,
// on the made-up flows of Seed338Test.php and serve338.php. Every host except 127.0.0.1 is blocked. The layout's Tailwind
// comes from a CDN, so a small stand-in style is used: colors, spacing and fonts are only close to the real site. The
// styles of the canvas, cards, rows and the place of the removed-wire message are the page's own.
//   node tests/perf/browser338.mjs [--shots=folder]
//   node tests/perf/browser338.mjs --requests=file    only records the exact save requests, to compare with other code
// It makes its own SQLite file, web server (port 8338), Chrome (port 9378) and profile, then stops and deletes them.
import {spawn, spawnSync} from 'node:child_process';
import {existsSync, mkdirSync, rmSync, writeFileSync} from 'node:fs';
import {DatabaseSync} from 'node:sqlite';
import {join, dirname} from 'node:path';
import {fileURLToPath} from 'node:url';
import {Cdp, Page, sleep} from './cdp.mjs';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const work = join(root, 'storage', 'framework', 'testing', '338'), db = join(work, 'db.sqlite');
const shots = (process.argv.find(a => a.startsWith('--shots=')) || '').slice(8);
const requestsFile = (process.argv.find(a => a.startsWith('--requests=')) || '').slice(11);
const PHP = process.env.PHP || 'C:/Users/Forbeast/.config/herd/bin/php84/php.exe';
const CHROME = process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const BASE = 'http://127.0.0.1:8338';
const started = [];
const stop = () => { for (const p of started.splice(0)) spawnSync('taskkill', ['/pid', String(p.pid), '/T', '/F'], {stdio: 'ignore'}); };
process.on('exit', stop);
const up = async url => { for (let i = 0; i < 80; i++) { try { const r = await fetch(url); if (r.ok) return r; } catch (e) { /* not yet */ } await sleep(250); } throw new Error('not up: ' + url); };

// A small stand-in for the Tailwind classes that the editor needs to lay out.
const CSS = `*,*::before,*::after{box-sizing:border-box;border:0 solid #e5e7eb}body{margin:0;font:14px/1.5 system-ui,sans-serif;color:#111827}
button,input,select,textarea{font:inherit;color:inherit;margin:0}h1,p,ol,ul{margin:0;padding:0;list-style:none;font-size:inherit}button{background:none;padding:0;cursor:pointer}
textarea,input,select{padding:4px 8px;border:1px solid #cbd5e1}input[type=checkbox]{flex:none}svg:not(#wires){display:block}
.truncate{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.flex{display:flex}.inline-flex{display:inline-flex}.grid{display:grid}.block{display:block}.flex-col{flex-direction:column}
.flex-wrap{flex-wrap:wrap}.flex-1{flex:1 1 0%}.shrink-0{flex-shrink:0}.min-h-0{min-height:0}.min-w-0{min-width:0}.h-screen{height:100vh}.h-full{height:100%}.h-14{height:56px}.w-full{width:100%}
.h-4{height:16px}.w-4{width:16px}.h-7{height:28px}.w-7{width:28px}.items-center{align-items:center}.items-start{align-items:flex-start}.items-end{align-items:flex-end}
.justify-between{justify-content:space-between}.justify-center{justify-content:center}.gap-1{gap:4px}.gap-2{gap:8px}.gap-3{gap:12px}.ml-auto{margin-left:auto}.mx-auto{margin-inline:auto}
.mb-1{margin-bottom:4px}.mb-2{margin-bottom:8px}.mb-3{margin-bottom:12px}.mt-1{margin-top:4px}.mt-4{margin-top:16px}.mx-1{margin-inline:4px}.p-2{padding:8px}.p-4{padding:16px}.p-5{padding:20px}
.px-2{padding-inline:8px}.px-3{padding-inline:12px}.px-4{padding-inline:16px}.py-1{padding-block:4px}.py-2{padding-block:8px}.py-4{padding-block:16px}
.space-y-1>*+*{margin-top:4px}.space-y-2>*+*{margin-top:8px}.space-y-3>*+*{margin-top:12px}.relative{position:relative}.absolute{position:absolute}.fixed{position:fixed}.inset-0{inset:0}.z-50{z-index:50}
.overflow-hidden{overflow:hidden}.overflow-y-auto{overflow-y:auto}.overflow-x-auto{overflow-x:auto}.max-w-2xl{max-width:42rem}.max-w-md{max-width:28rem}.max-w-sm{max-width:24rem}
.rounded-md{border-radius:6px}.rounded-lg,.cb-card{border-radius:8px}.rounded-xl{border-radius:12px}.rounded-full{border-radius:999px}.border,.cb-card{border-width:1px}.border-b{border-bottom-width:1px}
.border-amber-300{border-color:#fcd34d}.border-slate-200{border-color:#e2e8f0}.bg-white,.cb-card{background:#fff}.bg-slate-50{background:#f8fafc}.bg-slate-100{background:#f1f5f9}
.bg-amber-50{background:#fffbeb}.bg-amber-100{background:#fef3c7}.bg-green-100{background:#dcfce7}.bg-slate-900\\/30{background:rgb(15 23 42/.3)}.text-xs{font-size:12px}.text-sm{font-size:14px}
.text-2xl{font-size:24px}.font-semibold{font-weight:600}.font-medium{font-weight:500}.text-slate-300{color:#cbd5e1}.text-slate-400{color:#94a3b8}.text-slate-500{color:#64748b}
.text-slate-600{color:#475569}.text-amber-700{color:#b45309}.text-amber-900{color:#78350f}.text-red-700{color:#b91c1c}.text-green-700{color:#15803d}.text-green-800{color:#166534}.text-blue-700{color:#1d4ed8}
.shadow-lg{box-shadow:0 10px 15px rgb(0 0 0/.1)}.cb-btn{display:inline-flex;align-items:center;border:1px solid #cbd5e1;border-radius:6px;background:#fff;padding:6px 12px}.cb-btn:disabled{opacity:.5}
.cb-btn-sm{padding:2px 8px;font-size:12px}.cb-btn-primary{background:#2563eb;color:#fff}
@media(min-width:640px){.sm\\:hidden{display:none}.sm\\:w-40{width:160px}.sm\\:w-48{width:192px}.sm\\:p-8{padding:32px}.sm\\:px-6{padding-inline:24px}.sm\\:grid-cols-\\[8rem_1fr\\]{grid-template-columns:8rem 1fr}.sm\\:col-span-2{grid-column:span 2}}
@media(max-width:639px){.sm\\:inline{display:none}}.hidden{display:none!important}`;

const results = [];
const check = (name, ok, detail = '') => { results.push(!!ok); console.log((ok ? 'ok   ' : 'FAIL ') + name + (ok || detail === '' ? '' : ': ' + JSON.stringify(detail).slice(0, 700))); };
/** The row of a flow in the SQLite file, read-only. */
const flowRow = id => { const d = new DatabaseSync(db, {readOnly: true}); try { return d.prepare('SELECT * FROM chatbot_flows WHERE id = ?').get(id); } finally { d.close(); } };
const draft = id => { const f = flowRow(id); return JSON.parse(f.draft_graph || f.graph); };
const wiresOf = (id, from) => draft(id).edges.filter(e => e.from === from).map(e => e.port + '>' + e.to).sort().join();

// ---- what the checks read from the page ----
const btn = (text, n = 0) => `[...document.querySelectorAll('#form-body button')].filter(b => b.textContent === ${JSON.stringify(text)})[${n}]`;
const WAIT = `[...document.querySelectorAll('#form-body label')].find(l => l.textContent.startsWith('Wait for the reply')).querySelector('input')`;
const DONE = 'document.querySelector("#form-apply")';
const card = id => `document.querySelector('.nd[data-id="${id}"]')`;
const head = id => card(id) + '.querySelector(".nd-h")';
const row = (id, i) => `${card(id)}.querySelectorAll('.nd-t, .nd-n')[${i}]`;
const ROWS = id => `[...${card(id)}.children].filter(c => /^nd-[pt]$/.test(c.className)).map(c => c.className === 'nd-p' ? '>' + c.querySelector('.truncate').textContent
    : c.querySelector('.nd-tt').textContent + ' (' + c.querySelector('.nd-tk').textContent + ')').join('|')`;
const NOTES = `[...document.querySelectorAll('#form-body p')].filter(p => p.offsetParent && /^(Wait is off|In a sequence|Quick replies can)/.test(p.textContent)).map(p => p.textContent.split(' ').slice(0, 3).join(' ')).join('|')`;
const GONE = `[...document.querySelectorAll('.wire-gone')].map(x => x.textContent).join('|')`;
const FORM_OPEN = '!document.querySelector("#form-box").classList.contains("hidden")';
// Each wire starts in the middle of a connected dot of its step and ends at its target's entry, on the screen (any zoom).
const WIRES = `(() => {
    const svg = document.querySelector('#wires'), m = svg.getScreenCTM(), bad = [], paths = [...svg.querySelectorAll('path.w')];
    for (const p of paths) {
        const a = p.getPointAtLength(0).matrixTransform(m), b = p.getPointAtLength(p.getTotalLength()).matrixTransform(m);
        const r = document.querySelector('.nd[data-id="' + p.dataset.to + '"]').getBoundingClientRect();
        const dots = [...document.querySelectorAll('.nd[data-id="' + p.dataset.from + '"] .dot.on')].map(d => { const q = d.getBoundingClientRect(); return Math.hypot(q.left + q.width / 2 - a.x, q.top + q.height / 2 - a.y); });
        const start = Math.min(...dots), end = Math.hypot(b.x - r.left, b.y - (r.top + 16 * m.a)), slack = 4 * Math.max(1, m.a);
        if (start > slack || end > slack) bad.push([p.dataset.from, p.dataset.to, Math.round(start * 10) / 10, Math.round(end * 10) / 10]);
    }
    return {n: paths.length, bad, zoom: Math.round(m.a * 100) / 100};
})()`;
// Every row is inside its card, and no row title is cut. cutExits: exit titles shortened with "…", as before.
const FIT = id => `(() => {
    const c = ${card(id)}, r = c.getBoundingClientRect(), out = {n: 0, cut: [], outside: [], cutExits: []};
    for (const e of c.querySelectorAll('.nd-t, .nd-n, .nd-p')) {
        out.n++;
        const q = e.getBoundingClientRect(), t = e.querySelector('.nd-tt'), x = e.querySelector('.truncate');
        if (q.left < r.left - 1 || q.right > r.right + 1 || q.bottom > r.bottom + 1 || q.height < 4) out.outside.push(e.textContent);
        if (t && (t.scrollWidth > t.clientWidth + 1 || t.getBoundingClientRect().right > r.right)) out.cut.push(t.textContent);
        if (x && x.scrollWidth > x.clientWidth) out.cutExits.push(x.textContent);
    }
    return out;
})()`;

async function open(cdp, size, touch, outside) {
    const page = await Page.open(cdp, size);
    page.writes = [];
    page.bodies = [];
    if (touch) {
        await page.send('Emulation.setDeviceMetricsOverride', {...size, deviceScaleFactor: 1, mobile: true});
        await page.send('Emulation.setTouchEmulationEnabled', {enabled: true, maxTouchPoints: 2});
    }
    await page.send('Fetch.enable', {patterns: [{urlPattern: '*'}]});
    const js = 'document.head.prepend(Object.assign(document.createElement("style"), {textContent: ' + JSON.stringify(CSS) + '}));';
    cdp.on(m => {
        if (m.sessionId !== page.sid || m.method !== 'Fetch.requestPaused') return;
        const {requestId, request} = m.params;
        if (request.url.startsWith(BASE + '/') || request.url.startsWith('data:')) {
            if (request.method !== 'GET') { page.writes.push(request.method + ' ' + request.url.slice(BASE.length)); page.bodies.push(request.postData); }
            if (page.oldScript && request.url.includes('/js/chatbot-buttons.js')) return void page.send('Fetch.fulfillRequest', {requestId, responseCode: 200,
                responseHeaders: [{name: 'Content-Type', value: 'application/javascript'}], body: Buffer.from(page.oldScript).toString('base64')}).catch(() => {});
            return void page.send('Fetch.continueRequest', {requestId}).catch(() => {});
        }
        outside.add(new URL(request.url).host);
        if (request.url.startsWith('https://cdn.tailwindcss.com')) page.send('Fetch.fulfillRequest', {requestId, responseCode: 200,
            responseHeaders: [{name: 'Content-Type', value: 'application/javascript'}], body: Buffer.from(js).toString('base64')}).catch(() => {});
        else page.send('Fetch.failRequest', {requestId, errorReason: 'BlockedByClient'}).catch(() => {});
    });
    Object.assign(page, {
        async flow(id) { await page.goto(BASE + '/chatbot/flows/' + id); await page.waitFor('document.querySelector(".nd")'); await sleep(150); },
        // The middle of an element; at() scrolls it into view first, spot() doesn't (for the canvas).
        at: expr => page.ev(`(() => { const e = ${expr}; if (!e) throw new Error('not found'); e.scrollIntoView({block: 'nearest'}); const r = e.getBoundingClientRect(); return {x: r.left + r.width / 2, y: r.top + r.height / 2}; })()`),
        spot: expr => page.ev(`(() => { const r = (${expr}).getBoundingClientRect(); return {x: r.left + r.width / 2, y: r.top + r.height / 2}; })()`),
        mouse: (type, p, buttons) => page.send('Input.dispatchMouseEvent', {type, x: p.x, y: p.y, button: 'left', buttons, clickCount: 1}),
        async clickAt(p) { await page.mouse('mousePressed', p, 1); await page.mouse('mouseReleased', p, 0); await sleep(60); },
        async click(expr) { await page.clickAt(await page.at(expr)); },
        async openStep(id) { await page.clickAt(await page.spot(head(id))); await page.waitFor(FORM_OPEN, 3000); },
        async drag(a, b) {
            await page.mouse('mousePressed', a, 1);
            for (let i = 1; i <= 8; i++) await page.mouse('mouseMoved', {x: a.x + (b.x - a.x) * i / 8, y: a.y + (b.y - a.y) * i / 8}, 1);
            await page.mouse('mouseReleased', b, 0);
            await sleep(120);
        },
        touch: (type, points) => page.send('Input.dispatchTouchEvent', {type, touchPoints: points.map((p, i) => ({x: p.x, y: p.y, id: i}))}),
        async tapAt(p) { await page.touch('touchStart', [p]); await page.touch('touchEnd', []); await sleep(200); },
        async swipe(a, b) {
            await page.touch('touchStart', [a]);
            for (let i = 1; i <= 8; i++) await page.touch('touchMove', [{x: a.x + (b.x - a.x) * i / 8, y: a.y + (b.y - a.y) * i / 8}]);
            await page.touch('touchEnd', []);
            await sleep(150);
        },
        async key(key, code, vk, modifiers = 0) {
            for (const type of ['keyDown', 'keyUp']) await page.send('Input.dispatchKeyEvent', {type, key, code, modifiers, windowsVirtualKeyCode: vk, ...(key === 'Enter' && type === 'keyDown' ? {text: '\r'} : {})});
            await sleep(80);
        },
        // It leaves the field at the end, so the parts that use it also run on code that loses a click right after typing.
        // clicks() below never leaves a field first.
        async type(label, n, value) { await page.click(`document.querySelectorAll('#form-body [aria-label="${label}"]')[${n}]`); await page.send('Input.insertText', {text: value}); await page.leave(); },
        leave: () => page.ev('document.activeElement.blur()'),
        async saved() { await page.waitFor('/^Draft saved/.test(document.querySelector("#status").textContent)', 8000); await sleep(50); },
        status: start => page.waitFor(`document.querySelector("#status").textContent.startsWith(${JSON.stringify(start)})`, 8000),
        // Only the page's own part (not the app bar above it), or the whole screen when a form is open.
        async shot(name) {
            if (!shots) return;
            const clip = await page.ev(`${FORM_OPEN} ? {x: 0, y: 0, width: innerWidth, height: innerHeight} : (() => { const t = document.querySelector('main').getBoundingClientRect().top; return {x: 0, y: t, width: innerWidth, height: innerHeight - t}; })()`);
            const {data} = await page.send('Page.captureScreenshot', {format: 'png', clip: {...clip, scale: 1}});
            writeFileSync(join(shots, name), Buffer.from(data, 'base64'));
        },
    });
    return page;
}

async function desktop(page) {
    // 1. Opening and closing without a change (flow 4 was saved before buttons had ids).
    for (const id of [1, 2, 3, 4]) {
        const before = JSON.stringify(flowRow(id));
        await page.flow(id);
        await sleep(1200);
        await page.openStep('n2');
        await page.click('document.querySelector("#form-box [data-form-close].cb-btn")');
        await page.openStep('n2');
        await page.click(DONE);
        await sleep(1200);
        check(`flow ${id}: opened, a step closed with Cancel and with Done, no change: nothing is sent or saved`,
            !page.writes.length && JSON.stringify(flowRow(id)) === before && !(await page.ev(GONE)), page.writes);
    }
    await page.goto('about:blank');
    check('leaving the page asks nothing', page.dialogs === 0);

    // 2. Enter opens the step. With Wait off, add a button, a link, a button with no title and a quick reply; save, reload.
    await page.flow(1);
    await page.ev(card('n2') + '.focus()');
    await page.key('Enter', 'Enter', 13);
    check('keyboard: Enter on the card only opens the step', await page.ev(FORM_OPEN) && !page.writes.length);
    await page.click(btn('+ Button'));
    const first = [await page.ev(WAIT + '.checked'), await page.ev(NOTES)];
    await page.type('Button title', 0, 'Order na');
    await page.click(btn('+ Button'));
    await page.ev(`(() => { const s = document.querySelectorAll('#form-body [aria-label="Button type"]')[1]; s.value = 'web_url'; s.dispatchEvent(new Event('change', {bubbles: true})); })()`);
    await page.type('Button title', 1, 'Shop');
    await page.type('Link (https://)', 0, 'https://shop.example.test/');
    await page.click(btn('+ Button')); // no title
    await page.click(btn('+ Message'));
    await page.click(`document.querySelectorAll('#form-body textarea')[1]`);
    await page.send('Input.insertText', {text: 'Pick a size'});
    await page.leave();
    await page.click(btn('+ Quick reply', 1));
    await page.type('Quick reply title', 0, 'Small');
    const form = [await page.ev(WAIT + '.checked'), await page.ev(NOTES)], text = await page.ev('document.querySelector("#form-body").innerText');
    check('adding a button, a link and a quick reply never turns Wait on', !first[0] && !form[0] && !text.includes('Wait turned on'), [first, form]);
    check('the form says what a tap does, and warns about quick replies', first[1] === 'Wait is off:' && form[1] === 'Wait is off:|Quick replies can', [first, form]);
    check('the Botcake warning is still there', text.includes('Botcake pages get the text only (no buttons or quick replies): Made-up Botcake Page'));
    await page.ev(WAIT + '.scrollIntoView({block: "center"})');
    await page.shot('338-1-form-wait-off.png');
    await page.click(DONE);
    await page.saved();
    const want = '>continue|Order na (button)|Shop (link)|(no title) (button)|Small (quick reply)', shown = await page.ev(ROWS('n2'));
    await page.flow(1);
    const again = await page.ev(ROWS('n2')), dots = await page.ev(`[...${card('n2')}.querySelectorAll('.dot')].map(d => d.dataset.port).join()`);
    check('every button, link and quick reply is on the card in form order, also after a reload', shown === want && again === want, [shown, again]);
    check('only continue has a connector, and the step is saved with Wait off', dots === 'continue' && draft(1).nodes.find(n => n.id === 'n2').config.wait === false && wiresOf(1, 'n2') === 'continue>n3', dots);
    await page.shot('338-2-card-wait-off.png');

    // 3. A row can't be dragged from or dropped on. Dragging from a row moves the card, with its wires.
    const n = await page.ev(`${card('n2')}.querySelectorAll('.nd-t, .nd-n').length`), edges = JSON.stringify(draft(1).edges);
    let moved = 0;
    for (let i = 0; i < n; i++) {
        const from = await page.spot(row('n2', i)), to = await page.spot(head('n3')), was = await page.spot(head('n2'));
        await page.drag(from, to);
        const now = await page.spot(head('n2'));
        if (Math.hypot(now.x - was.x, now.y - was.y) > 50) moved++;
        await page.click('document.querySelector("#undo")'); // back: the two cards would cover each other
        await page.drag(await page.spot(card('n1') + '.querySelector(".dot")'), await page.spot(row('n2', i)));
    }
    await page.saved();
    check('mouse: no row (4 rows and the line about taps) can be dragged from or dropped on; dragging one moves the card', n === 5 && moved === n && JSON.stringify(draft(1).edges) === edges, {n, moved, edges: draft(1).edges});
    const after = await page.ev(WIRES);
    check('after the moves, the wires start at their dots and end at their steps', after.n === 2 && !after.bad.length, after);

    // 4. Wait on with continue connected: the message, then the Undo button.
    await page.flow(1);
    await page.openStep('n2');
    await page.click(WAIT);
    const onNotes = await page.ev(NOTES);
    await page.click(DONE);
    await page.saved();
    const on = [await page.ev(GONE), wiresOf(1, 'n2'), await page.ev(ROWS('n2'))];
    await page.click('document.querySelector("#undo")');
    await page.saved();
    const back = [await page.ev(GONE), wiresOf(1, 'n2')];
    check('Wait on: the form says a sequence doesn\'t use these exits', onNotes === 'In a sequence,', onNotes);
    check('Wait on: the removed continue wire is named, also after the autosave; Undo brings it back', on[0] === 'Removed wire: n2 "continue" → n3' && on[1] === '' && back.join() === ',continue>n3', [on, back]);
    check('Wait on: buttons and quick replies have exits, and the link is a row in form order', on[2] === '>reply|>Order na|Shop (link)|>(no title)|>Small', on[2]);

    // 5. Wait off with four connected exits: the message, then Ctrl+Z and Ctrl+Y.
    await page.flow(2);
    const four = wiresOf(2, 'n2');
    await page.openStep('n2');
    await page.click(WAIT);
    await page.click(DONE);
    await page.saved();
    const gone = 'Removed wire: n2 "reply" → n3|Removed wire: n2 "Order na" → n4|Removed wire: n2 "Magtanong" → n5|Removed wire: n2 "skipped (no reply in time)" → n6';
    const states = [[await page.ev(GONE), wiresOf(2, 'n2')]];
    await page.shot('338-3-removed-wires.png');
    for (const [key, code, vk] of [['z', 'KeyZ', 90], ['y', 'KeyY', 89], ['z', 'KeyZ', 90]]) {
        await page.key(key, code, vk, 2);
        await page.saved();
        states.push([await page.ev(GONE), wiresOf(2, 'n2')]);
    }
    check('Wait off: all four removed wires are named. Ctrl+Z brings them back and clears the message, and it doesn\'t come back with Ctrl+Y', four.split(',').length === 4
        && JSON.stringify(states) === JSON.stringify([[gone, ''], ['', four], ['', ''], ['', four]]), states);

    // 6. 3 buttons, a link and 13 quick replies in three messages; long, emoji and empty titles; zoom, Fit, Arrange, the map.
    await page.flow(3);
    const off = await page.ev(FIT('n2')), waits = await page.ev(FIT('n4')), list = (await page.ev(ROWS('n2'))).split('|');
    check('Wait off, many buttons: 17 rows in form order, inside the card, no title cut', off.n === 19 && !off.cut.length && !off.outside.length && list.length === 18 && list[17] === 'Size 13 (quick reply)'
        && list.slice(0, 6).join('|') === '>continue|WWWWWWWWWWWWWWWWWWWW (button)|😊🎉👍 Order na po! (button)|(no title) (button)|Our made-up shop (link)|Size 1 (quick reply)', [off, list]);
    check('Wait on, many buttons: every exit and the link are inside the card', waits.n === 19 && !waits.cut.length && !waits.outside.length, waits);
    console.log('     exit titles shortened with "…", as before: ' + JSON.stringify(waits.cutExits));
    await page.shot('338-4-many-buttons.png');
    const zooms = [];
    for (const id of ['fit', 'zoom-in', 'zoom-in', 'zoom-in', 'zoom-out', 'zoom-out', 'zoom-out', 'zoom-out', 'zoom-out']) {
        await page.click(`document.querySelector("#${id}")`);
        zooms.push(await page.ev(WIRES));
    }
    check('wires start at their dots and end at their steps at every zoom (' + [...new Set(zooms.map(z => z.zoom))].join(', ') + ')', zooms.every(z => z.n === 5 && !z.bad.length), zooms);
    await page.click('document.querySelector("#arrange")');
    await page.saved();
    const laid = await page.ev(`(() => { const r = [...document.querySelectorAll('.nd')].map(e => [e.dataset.id, e.getBoundingClientRect()]), cv = document.querySelector('#cv').getBoundingClientRect(), over = [];
        r.forEach(([a, p], i) => r.slice(i + 1).forEach(([b, q]) => { if (p.left < q.right && q.left < p.right && p.top < q.bottom && q.top < p.bottom) over.push(a + b); }));
        return {over, outside: r.filter(([, p]) => p.left < cv.left || p.right > cv.right || p.top < cv.top || p.bottom > cv.bottom).map(([a]) => a)}; })()`);
    check('Arrange and Fit use the taller cards: no card overlaps another, and all are in view', !laid.over.length && !laid.outside.length && !(await page.ev(WIRES)).bad.length, laid);
    const VIEW = 'document.querySelector("#world").style.transform';
    const map = await page.ev(`(() => { const m = document.querySelector('#minimap'), d = m.getContext('2d').getImageData(0, 0, m.width, m.height).data; let cards = 0; for (let i = 0; i < d.length; i += 4) if (d[i + 3] > 200 && d[i] > 120 && d[i] < 190) cards++; return {cards, view: ${VIEW}}; })()`);
    const middle = await page.at('document.querySelector("#minimap")'); // it can be below the screen
    await page.clickAt({x: middle.x + 30, y: middle.y});
    check('the map shows the cards, and a click on it moves the view', map.cards > 100 && map.view !== await page.ev(VIEW), map);

    // 7. A wire still connects to a card, can be selected; Duplicate copies the rows.
    await page.flow(2);
    await page.drag(await page.spot(card('n1') + '.querySelector(".dot")'), await page.spot(head('n2')));
    await page.clickAt(await page.ev(`(() => { const s = document.querySelector('#wires'), p = [...s.querySelectorAll('path.w')].find(x => x.dataset.to === 'n2'), q = p.getPointAtLength(p.getTotalLength() / 2).matrixTransform(s.getScreenCTM()); return {x: q.x, y: q.y}; })()`));
    const picked = await page.ev('!document.querySelector("#del-wire").classList.contains("hidden")');
    await page.openStep('n2');
    await page.click('document.querySelector("#form-duplicate")');
    await page.saved();
    check('a wire still connects to a card and can be selected; Duplicate copies the rows without wires', picked && wiresOf(2, 'n1') === 'next>n2'
        && await page.ev(ROWS('n7')) === await page.ev(ROWS('n2')) && wiresOf(2, 'n7') === '', {picked});

    // 8. Publish, change, Discard, and Restore from History (native questions are answered yes).
    await page.flow(1);
    await page.openStep('n2');
    await page.click(btn('Remove button', 2)); // no title: Publish refuses it, as before
    await page.click(DONE);
    await page.saved();
    const kept = await page.ev(ROWS('n2'));
    await page.click('document.querySelector("#publish")');
    await page.click('document.querySelector("#pub-go")');
    await page.status('Published');
    await page.openStep('n2');
    await page.click(WAIT);
    await page.click(DONE);
    await page.saved();
    const changed = await page.ev(GONE);
    await page.click('document.querySelector("#discard")');
    await page.status('Draft discarded');
    const discarded = [await page.ev(ROWS('n2')), await page.ev(GONE), wiresOf(1, 'n2')];
    await page.openStep('n2');
    await page.click(btn('Remove button'));
    await page.click(DONE);
    await page.saved();
    const less = await page.ev(ROWS('n2'));
    await page.click('document.querySelector("#history")');
    await page.waitFor('document.querySelector("#hist-list button")', 8000);
    await page.click('document.querySelector("#hist-list button")');
    await page.status('Version of');
    const restored = await page.ev(ROWS('n2'));
    check('Discard brings back the rows and the wire and clears the message; Restore from History brings back the rows', kept === '>continue|Order na (button)|Shop (link)|Small (quick reply)'
        && changed === 'Removed wire: n2 "continue" → n3' && discarded.join(';') === kept + ';;continue>n3' && less !== kept && restored === kept, {kept, changed, discarded, less, restored});
    check('no script error (desktop)', !page.errors.length, page.errors);
}

async function phone(page) {
    const sideways = () => page.ev('Math.max(document.documentElement.scrollWidth, document.body.scrollWidth, document.querySelector("main").scrollWidth) > 390');
    const zoom = () => page.ev('new DOMMatrix(getComputedStyle(document.querySelector("#world")).transform).a');
    await page.flow(3);
    await page.ev('document.querySelector("#cv").scrollIntoView({block: "end"})');
    for (let i = 0; i < 12 && await zoom() < 0.75; i++) await page.tapAt(await page.ev('(() => { const r = document.querySelector("#zoom-in").getBoundingClientRect(); document.querySelector("#zoom-in").click(); return {x: 2, y: 2}; })()'));
    // Pan on the empty canvas until the step is at its top left.
    for (let i = 0; i < 8; i++) {
        const to = await page.ev(`(() => { const r = ${card('n2')}.getBoundingClientRect(), c = document.querySelector('#cv').getBoundingClientRect(); let free = null;
            for (let y = c.bottom - 12; y > c.top + 5 && !free; y -= 15) for (let x = 190; x < 380 && !free; x += 15) if (document.elementFromPoint(x, y)?.id === 'cv') free = {x, y};
            return {free, dx: 60 - r.left, dy: c.top + 30 - r.top}; })()`);
        if (!to.free || (Math.abs(to.dx) < 8 && Math.abs(to.dy) < 8)) break;
        await page.swipe(to.free, {x: to.free.x + Math.max(-180, Math.min(180, to.dx)), y: to.free.y + Math.max(-200, Math.min(200, to.dy))});
    }
    const fit = await page.ev(FIT('n2')), wires = await page.ev(WIRES);
    check('phone: the rows fit the card, the wires fit, and nothing scrolls sideways', fit.n === 19 && !fit.cut.length && !fit.outside.length && !wires.bad.length && !(await sideways()), {fit, wires, zoom: await zoom()});
    await page.shot('338-5-phone-card.png');

    const edges = JSON.stringify(draft(3).edges), inView = i => `(() => { const c = document.querySelector('#cv').getBoundingClientRect(), e = ${row('n2', i)}, r = e.getBoundingClientRect(), x = r.left + r.width / 2, y = r.top + r.height / 2;
        return x > 5 && x < 385 && y > c.top && y < Math.min(c.bottom, innerHeight) && document.elementFromPoint(x, y)?.closest('.nd-t, .nd-n') === e; })()`;
    let tried = 0;
    for (let i = 0; i < 4; i++) {
        if (!(await page.ev(inView(i)))) continue;
        const p = await page.spot(row('n2', i));
        await page.swipe(p, {x: p.x + 70, y: p.y + 20});
        const q = await page.spot(row('n2', i));
        await page.swipe(q, p);
        await page.swipe(await page.spot(card('n2') + '.querySelector(".dot")'), await page.spot(row('n2', i)));
        tried++;
    }
    await sleep(1300);
    check(`phone: touch can't connect a row (${tried} tried)`, tried >= 3 && JSON.stringify(draft(3).edges) === edges, {tried, edges: draft(3).edges});

    await page.tapAt(await page.spot(row('n2', 0)));
    const opened = await page.ev(FORM_OPEN);
    await page.ev(WAIT + '.scrollIntoView({block: "center"})');
    const wide = await page.ev('document.querySelector("#form-box").scrollWidth'), notes = await page.ev(NOTES);
    check('phone: a tap on a row opens the step; the form shows both notes and doesn\'t scroll sideways', opened && wide <= 390 && notes === 'Wait is off:|Quick replies can', {opened, wide, notes});
    await page.shot('338-6-phone-form.png');
    await page.tapAt(await page.at(WAIT));
    await page.tapAt(await page.at(DONE));
    await page.saved();
    const seen = await page.ev(`(() => { const e = document.querySelector('.wire-gone'); if (!e) return null; const r = e.getBoundingClientRect();
        return {text: e.textContent, top: r.top, bottom: r.bottom, right: r.right, onTop: !!document.elementFromPoint(r.left + 20, r.top + r.height / 2)?.closest('#wire-note')}; })()`);
    check('phone: the message is on the screen right after Done, without scrolling', seen && seen.text === 'Removed wire: n2 "continue" → n3' && seen.top >= 0 && seen.bottom <= 844 && seen.right <= 390 && seen.onTop && !(await sideways()), seen);
    await page.shot('338-7-phone-removed-wire.png');
    await page.tapAt(await page.at('[...document.querySelectorAll("#wire-note button")].find(b => b.textContent === "Dismiss")'));
    const left = await page.ev(GONE);
    await page.tapAt(await page.at('document.querySelector("#undo")'));
    await page.saved();
    check('phone: Dismiss hides the message, and Undo still brings back the wire', left === '' && wiresOf(3, 'n2') === 'continue>n3', [left, wiresOf(3, 'n2')]);
    check('no script error (phone)', !page.errors.length, page.errors);
}

// Clicks straight from a field that was just typed in: real presses and releases (or touches, or keys), with nothing between.
const FIELD = (label, n = 0) => `document.querySelectorAll('#form-body [aria-label="${label}"]')[${n}]`;
const AREA = n => `document.querySelectorAll('#form-body textarea')[${n}]`;
const COUNT = `['Button title', 'Quick reply title'].map(l => document.querySelectorAll('#form-body [aria-label="' + l + '"]').length).join()`; // at first "2,1"
async function clicks(page, how) {
    const touch = how === 'touch';
    const press = async expr => {
        const p = await page.at(expr);
        if (touch) return page.tapAt(p);
        await page.mouse('mousePressed', p, 1); await sleep(40); await page.mouse('mouseReleased', p, 0); await sleep(100);
    };
    const fresh = async (id = 5) => {
        await page.send('Page.bringToFront');
        await page.flow(id);
        if (touch) { await page.ev('document.querySelector("#cv").scrollIntoView({block: "end"})'); await page.tapAt(await page.spot(head('n2'))); await page.waitFor(FORM_OPEN, 3000); } else await page.openStep('n2');
    };
    const write = async (field, value) => {
        await press(field);
        if (await page.ev(`document.activeElement !== ${field}`)) throw new Error('the field did not get the focus: ' + field);
        await page.ev('document.activeElement.select()');
        if (value === '') await page.key('Backspace', 'Backspace', 8); else await page.send('Input.insertText', {text: value});
    };
    const after = async (name, field, value, control, want, got = COUNT) => {
        await fresh();
        await write(field, value);
        await press(control);
        const result = await page.ev(got);
        check(`${how}: ${name}`, result === want, {want, result});
    };
    const add = btn('+ Button'), quick = btn('+ Quick reply', 1);
    for (const [where, field, value] of [['a title', FIELD('Button title'), 'Two'], ['a payload', FIELD('Payload'), 'OTHER'], ['a link', FIELD('Link (https://)'), 'https://new.example.test/'],
        ['the message text', AREA(0), 'Pick one please'], ['a title made empty', FIELD('Button title'), '']]) await after(`+ Button right after typing in ${where} adds one`, field, value, add, '3,1');
    for (const [where, field, value] of [['a title', FIELD('Quick reply title'), 'Large'], ['a payload', FIELD('Payload', 1), 'OTHER'], ['the message text', AREA(1), 'Pick a size please'],
        ['a title made empty in the message above (its note moves this one)', FIELD('Button title'), '']]) await after(`+ Quick reply right after typing in ${where} adds one`, field, value, quick, '2,2');
    await after('Remove button right after typing a title removes one', FIELD('Button title'), 'Two', btn('Remove button'), '1,1');
    await after('Remove button right after typing the message text removes one', AREA(0), 'Pick one please', btn('Remove button', 1), '1,1');
    await after('Remove quick reply right after typing its title removes one', FIELD('Quick reply title'), 'Large', btn('Remove quick reply'), '2,0');
    await after('Remove (the second message) right after making a title empty above it removes one message', FIELD('Button title'), '', btn('Remove', 1), '2,0');
    await after('Done right after making a title empty closes the form', FIELD('Button title'), '', DONE, false, FORM_OPEN);

    // The 640 limit: typed past it, and back to exactly 640.
    await fresh(6);
    await write(AREA(0), 'x'.repeat(641));
    const over = [await page.ev(add + '.disabled'), await page.ev('document.querySelector("#form-body").innerText.includes("A message with buttons can have at most 640 characters.")')];
    await press(add);
    over.push(await page.ev(COUNT));
    await write(AREA(0), 'x'.repeat(640));
    await press(add);
    check(`${how}: at 641 characters + Button is off, says why and adds nothing; at 640 the first click adds one`, JSON.stringify(over) === '[true,true,"0,0"]' && await page.ev(COUNT) === '1,0', [over, await page.ev(COUNT)]);
    check(`${how}: the focus is in the new title`, await page.ev(`document.activeElement === ${FIELD('Button title')}`));

    if (!touch) {
        // The Type list: still the same control after the press, and it keeps the focus (Escape closes the list).
        await fresh();
        await write(FIELD('Button title'), 'Two');
        await page.ev(`window.__type = ${FIELD('Button type')}`);
        const p = await page.at('__type');
        await page.mouse('mousePressed', p, 1); await sleep(40); await page.mouse('mouseReleased', p, 0); await sleep(100);
        const held = await page.ev('__type.isConnected && document.activeElement === __type');
        await page.key('Escape', 'Escape', 27);
        check('mouse: the Type list pressed right after typing a title is still there, with the focus', held);

        // Keys: Tab from the field that was typed in, then Enter or Space. Enter is also held down (5 repeats).
        const tab = () => page.key('Tab', 'Tab', 9);
        const hit = async key => {
            const e = key === 'Space' ? {key: ' ', code: 'Space', windowsVirtualKeyCode: 32, text: ' '} : {key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, text: '\r'};
            for (let i = 0; i < (key === 'Enter held' ? 6 : 1); i++) { await page.send('Input.dispatchKeyEvent', {type: 'keyDown', ...e, autoRepeat: i > 0}); await sleep(30); }
            await page.send('Input.dispatchKeyEvent', {type: 'keyUp', ...e, text: undefined});
            await sleep(100);
        };
        const WHERE = `(() => { const a = document.activeElement; return a.tagName + ' ' + (a.getAttribute('aria-label') || a.textContent.slice(0, 20)) + (a.value ? ' = ' + a.value : ''); })()`;
        const TEXT = 'document.querySelectorAll("#form-body textarea")[0].value';
        for (const key of ['Enter', 'Space', 'Enter held']) {
            for (const [name, field, tabs, want, end] of [['+ Button', FIELD('Link (https://)'), 2, '3,1', 'INPUT Button title'], ['Remove button', FIELD('Link (https://)'), 1, '1,1', 'DIV Buttons and quick replies'],
                ['+ Quick reply', FIELD('Payload', 1), 2, '2,2', 'INPUT Quick reply title'], ['Remove quick reply', FIELD('Payload', 1), 1, '2,0', 'DIV Buttons and quick replies']]) {
                await fresh();
                await write(field, field.includes('Link') ? 'https://new.example.test/' : 'OTHER');
                for (let i = 0; i < tabs; i++) await tab();
                const on = await page.ev('document.activeElement.textContent');
                await hit(key);
                const result = [on, await page.ev(COUNT), await page.ev(WHERE), await page.ev(TEXT)];
                check(`keyboard: type, Tab to ${name}, ${key}: exactly once, and the focus is in a safe place`, JSON.stringify(result) === JSON.stringify([name, want, end, 'Pick one']), result);
            }
        }
        // The Type list changed with the keyboard keeps the focus.
        await fresh();
        await page.ev(FIELD('Button type') + '.focus()');
        await page.key('ArrowDown', 'ArrowDown', 40);
        check('keyboard: changing the Type list keeps its focus and shows the link field', await page.ev(WHERE) === 'SELECT Button type = web_url' && await page.ev(`document.querySelectorAll('#form-body [aria-label="Link (https://)"]').length`) === 2, await page.ev(WHERE));
    }
    check(`${how}: nothing was saved by these clicks, and no script error`, !page.writes.length && !page.errors.length, [page.writes, page.errors]);
}
const mouseAndKeys = page => clicks(page, 'mouse'), touches = page => clicks(page, 'touch');

// The fixes after the independent review, on flow 7.
async function review(page) {
    const NOTE = `(() => { const b = document.querySelector('#wire-note > div'); return b ? b.innerText.replace(/\\s*\\n\\s*/g, '|') : ''; })()`;
    const UNDO = 'document.querySelector("#undo")', SELECTED = `document.querySelectorAll('#wires path.sel').length + ',' + !document.querySelector('#del-wire').classList.contains('hidden')`;
    const wait = async id => { await page.openStep(id); await page.click(WAIT); await page.click(DONE); await page.saved(); };
    const middle = (from, to) => page.ev(`(() => { const s = document.querySelector('#wires'), p = [...s.querySelectorAll('path.w')].find(x => x.dataset.from === '${from}' && x.dataset.to === '${to}'), q = p.getPointAtLength(p.getTotalLength() / 2).matrixTransform(s.getScreenCTM()); return {x: q.x, y: q.y}; })()`);

    // A selected wire, then a Wait change that removes it. Remove wire and Delete must not remove another one.
    await page.flow(7);
    await page.clickAt(await middle('n7', 'n8'));
    const before = await page.ev(SELECTED), others = draft(7).edges.filter(e => e.from !== 'n7');
    await wait('n7');
    const after = await page.ev(SELECTED), note = await page.ev(NOTE);
    await page.key('Delete', 'Delete', 46);
    await sleep(1200);
    check('a selected wire that Done removes: nothing else is selected, and Delete removes nothing', before === '1,true' && after === '0,false' && JSON.stringify(draft(7).edges) === JSON.stringify(others), {before, after, edges: draft(7).edges});
    check('its message: the wire, the reason and Undo', note === 'Removed wire: n7 "continue" → n8|Its exit is gone. Undo brings it back.|Dismiss', note);
    await page.click(UNDO);
    await page.saved();
    check('the first Undo brings that wire back and clears the message', wiresOf(7, 'n7') === 'continue>n8' && await page.ev(NOTE) === '', [wiresOf(7, 'n7'), await page.ev(NOTE)]);

    // Two Undos: back to before the wire was made.
    await page.flow(7);
    await page.drag(await page.spot(card('n7') + '.querySelector(".dot")'), await page.spot(head('n9')));
    await page.saved();
    await wait('n7');
    const shown = await page.ev(NOTE);
    await page.click(UNDO); await page.click(UNDO);
    await page.saved();
    check('after two Undos, the message isn\'t there and Undo is off', shown.startsWith('Removed wire: n7 "continue" → n9|') && await page.ev(NOTE) === '' && await page.ev(UNDO + '.disabled') && wiresOf(7, 'n7') === 'continue>n8', [shown, await page.ev(NOTE)]);

    // An unrelated change clears it for good; so does Undo and Redo after that.
    await wait('n7');
    const again = await page.ev(NOTE), at = await page.spot(head('n6'));
    await page.drag(at, {x: at.x + 60, y: at.y + 30});
    const notes = [await page.ev(NOTE)];
    for (const id of ['undo', 'undo', 'redo', 'redo']) { await page.click(`document.querySelector("#${id}")`); notes.push(await page.ev(NOTE)); }
    check('an unrelated change (moving a card) clears the message, and Undo and Redo don\'t bring it back', again !== '' && notes.join('') === '', [again, notes]);
    await page.saved();

    // A deleted Condition row: the wires stay on their numbers, as before.
    await page.flow(7);
    await page.openStep('n2');
    await page.click(btn('Remove'));
    await page.click(DONE);
    await page.saved();
    const rows = await page.ev(NOTE);
    check('a deleted Condition row: the removed wire by step and target, and that rows moved up; not that an exit is gone',
        rows === 'Removed wire: n2 → n5|Rows moved up after a row was deleted. Check every exit\'s wire.|Undo brings it back.|Dismiss' && wiresOf(7, 'n2') === 'no>n6,row_1>n3,row_2>n4', [rows, wiresOf(7, 'n2')]);
    await page.shot('338-8-condition-rows.png');

    // Text to Image: the message about its buttons stays. Cancel, so nothing is saved.
    await page.flow(5);
    await page.openStep('n2');
    await page.ev(`(() => { const s = document.querySelector('#form-body select'); s.value = 'image'; s.dispatchEvent(new Event('input', {bubbles: true})); s.dispatchEvent(new Event('change', {bubbles: true})); })()`);
    check('Text to Image: the message that its buttons were removed stays', (await page.ev('document.querySelector("#form-body").innerText')).includes('Buttons removed: an Image link can have quick replies only.'));
    check('no script error (review)', !page.errors.length, page.errors);

    // The new page with the script from before spec 338.
    page.oldScript = spawnSync('git', ['show', '1c9350510448389dcda723e38a2db2929f69bceb:public/js/chatbot-buttons.js'], {cwd: root, encoding: 'utf8'}).stdout;
    if (!page.oldScript.includes('needsWait') || page.oldScript.includes('cardRows')) throw new Error('not the old script');
    page.writes.length = 0;
    const row = JSON.stringify(flowRow(1));
    await page.goto(BASE + '/chatbot/flows/1');
    await sleep(500);
    const cv = await page.ev('(() => { const r = document.querySelector("#cv").getBoundingClientRect(); return {x: r.left + 100, y: r.top + 50}; })()'); // where Start is drawn
    await page.drag(cv, {x: cv.x + 200, y: cv.y + 60});
    for (const id of ['undo', 'save-draft', 'publish', 'discard', 'history', 'arrange', 'c-overwrite', 'form-apply', 'pub-go']) await page.ev(`document.querySelector('#${id}').click()`);
    await page.ev('document.querySelectorAll("[data-add]").forEach(b => b.click())');
    await page.key('z', 'KeyZ', 90, 2);
    await page.key('Delete', 'Delete', 46);
    await sleep(1500);
    const old = await page.ev(`({text: document.querySelector('#old-script').innerText, cards: document.querySelectorAll('.nd').length, on: [...document.querySelectorAll('#ed button, #ed input')].filter(b => !b.disabled).length})`);
    check('an old script: it says to reload, nothing can be edited, and nothing is sent or saved', old.text === 'The editor was updated. Reload this page to continue.' && old.cards === 0 && old.on === 0 && !page.writes.length && JSON.stringify(flowRow(1)) === row, {old, writes: page.writes});
    await page.shot('338-9-old-script.png');
    page.oldScript = null;
    await page.flow(1);
    check('after a reload with the new script, the flow opens', await page.ev('document.querySelector("#old-script").innerText === "" && document.querySelectorAll(".nd").length > 0'));
}

// --requests: one small edit per flow that doesn't depend on the layout, and a deleted Condition row. New ids aren't random here.
async function requests(page) {
    await page.send('Page.addScriptToEvaluateOnNewDocument', {source: 'let __n = 0; crypto.getRandomValues = a => { for (let i = 0; i < a.length; i++) a[i] = (__n++ * 7) % 256; return a; };'});
    const SAVE_TO = `[...document.querySelectorAll('#form-body label')].find(l => l.textContent.startsWith('Save the reply into')).querySelector('input')`;
    for (const id of [1, 2, 3, 4, 5, 6, 7]) {
        await page.flow(id);
        await page.openStep(id === 7 ? 'n7' : 'n2');
        await page.click(SAVE_TO);
        await page.send('Input.insertText', {text: 'ANSWER'});
        await page.click(DONE);
        await page.saved();
    }
    await page.flow(7);
    await page.openStep('n2');
    await page.click(btn('Remove'));
    await page.click(DONE);
    await page.saved();
    check('8 save requests were recorded', page.bodies.length === 8 && page.bodies.every(b => typeof b === 'string' && b.startsWith('{"graph":')), page.writes);
    writeFileSync(requestsFile, page.bodies.join('\n') + '\n');
}

async function main() {
    if (existsSync(work)) rmSync(work, {recursive: true});
    mkdirSync(join(work, 'sessions'), {recursive: true});
    writeFileSync(db, '');
    const seed = spawnSync(PHP, ['-d', 'memory_limit=2G', 'vendor/phpunit/phpunit/phpunit', '--colors=never', 'tests/perf/Seed338Test.php'],
        {cwd: root, encoding: 'utf8', env: {...process.env, DB_CONNECTION: 'sqlite', DB_DATABASE: db.replace(/\\/g, '/')}});
    if (seed.status !== 0) throw new Error('seed: ' + String(seed.stdout).slice(-600));
    started.push(spawn(PHP, ['-S', '127.0.0.1:8338', '-t', 'public', 'tests/perf/serve338.php'], {cwd: root, stdio: 'ignore'}));
    started.push(spawn(CHROME, ['--headless=new', '--remote-debugging-port=9378', '--user-data-dir=' + join(work, 'chrome'), '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1',
        '--disable-background-networking', '--disable-component-update', '--disable-sync', '--disable-extensions', '--no-first-run', '--no-default-browser-check', '--disable-default-apps', 'about:blank'], {stdio: 'ignore'}));
    await up(BASE + '/chatbot/flows/1');
    const cdp = await Cdp.connect((await (await up('http://127.0.0.1:9378/json/version')).json()).webSocketDebuggerUrl), outside = new Set();
    // Each part also runs when an earlier one stops.
    for (const [part, size, touch] of requestsFile ? [[requests, {width: 1400, height: 1000}, false]] : [[desktop, {width: 1400, height: 1000}, false], [phone, {width: 390, height: 844}, true],
        [mouseAndKeys, {width: 1400, height: 1000}, false], [touches, {width: 390, height: 844}, true], [review, {width: 1400, height: 1000}, false]]) {
        try { await part(await open(cdp, size, touch, outside)); } catch (e) { check(part.name + ' stopped: ' + (e.stack || e).split('\n').slice(0, 6).join(' | '), false); }
    }
    check('the only outside host asked for was the Tailwind CDN, and it was answered here', [...outside].join() === 'cdn.tailwindcss.com', [...outside]);
    cdp.close();
}

try { await main(); } catch (e) { check('stopped: ' + (e.stack || e), false); }
stop();
for (let i = 0; i < 20 && existsSync(work); i++) { try { rmSync(work, {recursive: true, force: true}); } catch (e) { await sleep(500); } }
console.log(`${results.filter(Boolean).length} passed, ${results.filter(r => !r).length} failed; temporary folder deleted: ${!existsSync(work)}`);
process.exit(results.includes(false) ? 1 : 0);
