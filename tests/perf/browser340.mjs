#!/usr/bin/env node
// Spec 340: rows of a Condition step deleted in the real flow editor, in the installed Chrome (headless), with real mouse,
// touch and keyboard input, on the made-up flows of Seed340Test.php and serve340.php. Every host except 127.0.0.1 is
// blocked. As in browser338.mjs, a small stand-in style is used for Tailwind: colors, spacing and fonts are only close.
//   node tests/perf/browser340.mjs [--shots=folder]
//   node tests/perf/browser340.mjs --requests=file    only records the exact save requests, to compare with other code
// It makes its own SQLite file, web server (port 8340), Chrome (port 9340) and profile, then stops and deletes them.
import {spawn, spawnSync} from 'node:child_process';
import {existsSync, mkdirSync, rmSync, writeFileSync} from 'node:fs';
import {DatabaseSync} from 'node:sqlite';
import {join, dirname} from 'node:path';
import {fileURLToPath} from 'node:url';
import {Cdp, Page, sleep} from './cdp.mjs';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const work = join(root, 'storage', 'framework', 'testing', '340'), db = join(work, 'db.sqlite');
const shots = (process.argv.find(a => a.startsWith('--shots=')) || '').slice(8);
const requestsFile = (process.argv.find(a => a.startsWith('--requests=')) || '').slice(11);
const PHP = process.env.PHP || 'C:/Users/Forbeast/.config/herd/bin/php84/php.exe';
const CHROME = process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const BASE = 'http://127.0.0.1:8340';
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
@media(min-width:640px){.sm\\:grid-cols-3{grid-template-columns:repeat(3,minmax(0,1fr))}.sm\\:hidden{display:none}.sm\\:w-40{width:160px}.sm\\:w-48{width:192px}.sm\\:p-8{padding:32px}.sm\\:px-6{padding-inline:24px}.sm\\:grid-cols-\\[8rem_1fr\\]{grid-template-columns:8rem 1fr}.sm\\:col-span-2{grid-column:span 2}}
@media(max-width:639px){.sm\\:inline{display:none}}.hidden{display:none!important}`;

const results = [];
const check = (name, ok, detail = '') => { results.push(!!ok); console.log((ok ? 'ok   ' : 'FAIL ') + name + (ok || detail === '' ? '' : ': ' + JSON.stringify(detail).slice(0, 700))); };
/** The row of a flow in the SQLite file, read-only. */
const flowRow = id => { const d = new DatabaseSync(db, {readOnly: true}); try { return d.prepare('SELECT * FROM chatbot_flows WHERE id = ?').get(id); } finally { d.close(); } };
/** The saved rows with their steps ("blue>n4"), then "no", of the draft or (live = true) the published flow. */
const answersOf = (id, live = false) => {
    const f = flowRow(id), g = JSON.parse((!live && f.draft_graph) || f.graph), out = g.edges.filter(e => e.from === 'n2'), to = p => out.filter(e => e.port === p).map(e => e.to).join('+') || '-';
    return [...g.nodes.find(n => n.id === 'n2').config.rows.map((r, i) => r.value + '>' + to('row_' + (i + 1))), 'no>' + to('no'), out.length].join();
};
const ALL = 'red>n3,blue>n4,green>n5,no>n6,4', NO_RED = 'blue>n4,green>n5,no>n6,3', NO_BLUE = 'red>n3,green>n5,no>n6,3';

// ---- what the checks read from the page ----
const REMOVE = n => `[...document.querySelectorAll('#form-body button')].filter(b => b.textContent === 'Remove')[${n}]`;
const ADD = `[...document.querySelectorAll('#form-body button')].find(b => b.textContent === '+ Row')`;
const VALUE = n => `document.querySelectorAll('#form-body textarea')[${n}]`;
const DONE = 'document.querySelector("#form-apply")';
const CANCEL = 'document.querySelector("#form-box [data-form-close].cb-btn")';
const id = name => `document.querySelector('#${name}')`;
const card = n => `document.querySelector('.nd[data-id="${n}"]')`;
const head = n => card(n) + '.querySelector(".nd-h")';
const FORM_OPEN = '!document.querySelector("#form-box").classList.contains("hidden")';
const NOTE = `document.querySelector('#wire-note').innerText.replace(/\\s*\\n\\s*/g, '|')`;
// What is drawn: for each wire of n2, the text of the row whose dot it starts at (the nearest one), and the step it ends at.
const DRAWN = `(() => {
    const svg = document.querySelector('#wires'), m = svg.getScreenCTM(), near = (p, q) => Math.hypot(p.x - q.x, p.y - q.y), slack = 4 * Math.max(1, m.a);
    return [...svg.querySelectorAll('path.w[data-from="n2"]')].map(p => {
        const a = p.getPointAtLength(0).matrixTransform(m), b = p.getPointAtLength(p.getTotalLength()).matrixTransform(m);
        const dots = [...document.querySelectorAll('.nd[data-id="n2"] .dot')].map(d => { const r = d.getBoundingClientRect(); return {d, far: near(a, {x: r.left + r.width / 2, y: r.top + r.height / 2})}; }).sort((x, y) => x.far - y.far);
        const to = [...document.querySelectorAll('.nd')].find(c => { const r = c.getBoundingClientRect(); return near(b, {x: r.left, y: r.top + 16 * m.a}) <= slack; });
        return dots[0].far <= slack && to ? dots[0].d.parentElement.querySelector('.truncate').textContent.split(' ').pop() + '>' + to.dataset.id : 'not connected';
    }).join();
})()`;
const drawn = answers => answers.split(',').slice(0, -1).filter(a => !a.endsWith('>-')).map(a => a.replace(/^no>/, 'match>')).sort().join();

async function open(cdp, size, phone, outside) {
    const page = await Page.open(cdp, size);
    page.writes = [];
    page.bodies = [];
    if (phone) {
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
            return void page.send('Fetch.continueRequest', {requestId}).catch(() => {});
        }
        outside.add(new URL(request.url).host);
        if (request.url.startsWith('https://cdn.tailwindcss.com')) page.send('Fetch.fulfillRequest', {requestId, responseCode: 200,
            responseHeaders: [{name: 'Content-Type', value: 'application/javascript'}], body: Buffer.from(js).toString('base64')}).catch(() => {});
        else page.send('Fetch.failRequest', {requestId, errorReason: 'BlockedByClient'}).catch(() => {});
    });
    Object.assign(page, {
        async flow(n) { await page.goto(BASE + '/chatbot/flows/' + n); await page.waitFor('document.querySelector(".nd")'); await sleep(150); },
        // The middle of an element; at() scrolls it into view first, spot() doesn't (for the canvas).
        at: expr => page.ev(`(() => { const e = ${expr}; if (!e) throw new Error('not found'); e.scrollIntoView({block: 'nearest'}); const r = e.getBoundingClientRect(); return {x: r.left + r.width / 2, y: r.top + r.height / 2}; })()`),
        spot: expr => page.ev(`(() => { const r = (${expr}).getBoundingClientRect(); return {x: r.left + r.width / 2, y: r.top + r.height / 2}; })()`),
        async clickAt(p) { for (const type of ['mousePressed', 'mouseReleased']) await page.send('Input.dispatchMouseEvent', {type, x: p.x, y: p.y, button: 'left', buttons: type === 'mousePressed' ? 1 : 0, clickCount: 1}); await sleep(60); },
        async click(expr) { await page.clickAt(await page.at(expr)); },
        async openStep(n) { await page.clickAt(await page.spot(head(n))); await page.waitFor(FORM_OPEN, 3000); },
        async tap(expr, scroll = true) {
            const p = await (scroll ? page.at(expr) : page.spot(expr));
            await page.send('Input.dispatchTouchEvent', {type: 'touchStart', touchPoints: [{x: p.x, y: p.y, id: 0}]});
            await page.send('Input.dispatchTouchEvent', {type: 'touchEnd', touchPoints: []});
            await sleep(200);
        },
        async key(key, code, vk, modifiers = 0) {
            for (const type of ['keyDown', 'keyUp']) await page.send('Input.dispatchKeyEvent', {type, key, code, modifiers, windowsVirtualKeyCode: vk, ...(key === 'Enter' && type === 'keyDown' ? {text: '\r'} : {})});
            await sleep(60);
        },
        enter: () => page.key('Enter', 'Enter', 13),
        /** Press Tab (or Shift+Tab) until this element has the focus, as a keyboard user would. */
        async tabTo(expr, back = false) {
            for (let i = 0; i < 120; i++) { if (await page.ev(`document.activeElement === (${expr})`)) return i; await page.key('Tab', 'Tab', 9, back ? 8 : 0); }
            throw new Error('Tab never reached ' + expr);
        },
        text: value => page.send('Input.insertText', {text: value}),
        async saved() { await page.waitFor('/^Draft saved/.test(document.querySelector("#status").textContent)', 8000); await sleep(50); },
        // Only the page's own part (not the app bar above it), or the whole screen when a form is open.
        async shot(name) {
            if (!shots) return;
            const clip = await page.ev(`${FORM_OPEN} ? {x: 0, y: 0, width: innerWidth, height: innerHeight} : (() => { const t = document.querySelector('main').getBoundingClientRect().top; return {x: 0, y: t, width: innerWidth, height: innerHeight - t}; })()`);
            const {data} = await page.send('Page.captureScreenshot', {format: 'png', clip: {...clip, scale: 1}});
            writeFileSync(join(shots, name), Buffer.from(data, 'base64'));
        },
        /** The saved wires and the drawn wires, now and after a reload. */
        async right(name, flow, want) {
            const now = [answersOf(flow), (await page.ev(DRAWN)).split(',').sort().join()];
            await page.flow(flow);
            const later = [answersOf(flow), (await page.ev(DRAWN)).split(',').sort().join()];
            check(name, [now, later].every(x => x[0] === want && x[1] === drawn(want)), {now, later, want});
        },
    });
    return page;
}

/** The same checks at both sizes: $first is the first of the 8 flows they use. */
async function both(page, size, first, files) {
    const f = i => first + i, desktop = size === 'desktop';
    // 1. The mouse: delete the first row.
    await page.flow(f(0));
    check(`${size}: before, each wire is drawn from its own row`, (await page.ev(DRAWN)).split(',').sort().join() === drawn(ALL), await page.ev(DRAWN));
    await page.openStep('n2');
    await page.shot(files[0]);
    await page.click(REMOVE(0));
    await page.click(DONE);
    await page.saved();
    const note = await page.ev(NOTE);
    check(`${size}, mouse: Done names only the wire of the deleted row`, note === 'Removed wire: n2 "color is red" → n3|Its exit is gone. Undo brings it back.|Dismiss', note);
    await page.shot(files[1]);
    await page.right(`${size}, mouse: the first row deleted; saved, drawn, and the same after a reload`, f(0), NO_RED);

    // 2. The keyboard: Enter opens the step, Tab to the second Remove and to Done; then Ctrl+Z and Ctrl+Y.
    await page.flow(f(1));
    await page.ev(card('n2') + '.focus()');
    await page.enter();
    await page.waitFor(FORM_OPEN, 3000);
    await page.tabTo(REMOVE(1));
    await page.enter();
    const left = await page.ev(`document.querySelectorAll('#form-body textarea').length`);
    await page.tabTo(DONE);
    await page.enter();
    await page.saved();
    const keys = [left, answersOf(f(1)), await page.ev(NOTE)];
    await page.ev('document.activeElement.blur()');
    await page.key('z', 'KeyZ', 90, 2); await sleep(1300); await page.saved();
    keys.push(answersOf(f(1)), (await page.ev(DRAWN)).split(',').sort().join());
    await page.key('y', 'KeyY', 89, 2); await sleep(1300); await page.saved();
    keys.push(answersOf(f(1)));
    check(`${size}, keyboard: the middle row deleted; Ctrl+Z and Ctrl+Y bring the row and its wire back and remove them together`,
        keys.join(';') === [2, NO_BLUE, 'Removed wire: n2 "color is blue" → n4|Its exit is gone. Undo brings it back.|Dismiss', ALL, drawn(ALL), NO_BLUE].join(';'), keys);
    await page.right(`${size}, keyboard: saved, drawn, and the same after a reload`, f(1), NO_BLUE);

    // 3. Delete the last row, add one and type its text; then two more deletes, with a changed text, before one Done.
    await page.flow(f(2));
    await page.openStep('n2');
    await page.click(REMOVE(2));
    await page.click(ADD);
    await page.click(VALUE(2));
    await page.text('yellow');
    await page.click(DONE);
    await page.saved();
    await page.shot(files[2]);
    await page.right(`${size}: the last row deleted and a new one added: the new row has no wire`, f(2), 'red>n3,blue>n4,yellow>-,no>n6,3');
    await page.openStep('n2');
    await page.click(VALUE(1));
    await page.ev(VALUE(1) + '.select()');
    await page.text('red'); // the same text as the row that is deleted
    await page.click(REMOVE(2));
    await page.click(REMOVE(0));
    await page.click(DONE);
    await page.saved();
    await page.right(`${size}: a row with the same text as a deleted one keeps its own wire`, f(2), 'red>n4,no>n6,2');

    // 4. Cancel, the ✕ and Escape after changes, and Done without a change: nothing is sent.
    await page.flow(f(3));
    page.writes.length = 0;
    for (const close of [() => page.click(CANCEL), () => page.click('document.querySelector("#form-box [data-form-close]")'), () => page.key('Escape', 'Escape', 27)]) {
        await page.openStep('n2');
        await page.click(REMOVE(0));
        await page.click(ADD);
        await close();
        if (await page.ev(FORM_OPEN)) throw new Error('the form is still open');
    }
    await page.openStep('n2');
    await page.click(DONE);
    await sleep(1300);
    check(`${size}: Cancel, ✕ and Escape after changes, and Done without a change: nothing is sent or drawn differently`,
        !page.writes.length && answersOf(f(3)) === ALL && (await page.ev(DRAWN)).split(',').sort().join() === drawn(ALL) && await page.ev(NOTE) === '', [page.writes, answersOf(f(3))]);

    // 5. Undo reached with the keyboard while the form is open, then Done.
    await page.openStep('n2');
    await page.click(REMOVE(0));
    await page.click(DONE);
    await page.saved();
    await page.openStep('n2');
    await page.click(REMOVE(0));
    await page.tabTo(id('undo'), true);
    await page.enter();
    await page.click(DONE);
    await sleep(1300);
    await page.saved();
    check(`${size}: Undo reached with Shift+Tab behind the open form, then Done: every row and wire is as before the edit`, !(await page.ev(FORM_OPEN)) && answersOf(f(3)) === ALL && await page.ev(NOTE) === '', [answersOf(f(3)), await page.ev(NOTE)]);
    await page.right(`${size}: the same after a reload`, f(3), ALL);

    // 6. Publish, another edit, Discard, History and Restore.
    await page.flow(f(4));
    await page.openStep('n2');
    await page.click(REMOVE(0));
    await page.click(DONE);
    await page.saved();
    await page.click(id('publish'));
    await page.click(id('pub-go'));
    await page.waitFor('document.querySelector("#status").textContent.startsWith("Published")', 8000);
    const published = [answersOf(f(4), true), flowRow(f(4)).draft_graph];
    await page.openStep('n2');
    await page.click(REMOVE(0));
    await page.click(DONE);
    await page.saved();
    const edited = answersOf(f(4));
    await page.click(id('discard'));
    await page.waitFor('document.querySelector("#status").textContent === "Draft discarded"', 8000);
    const discarded = [answersOf(f(4)), (await page.ev(DRAWN)).split(',').sort().join()];
    await page.click(id('history'));
    await page.waitFor('document.querySelectorAll("#hist-list button").length === 2', 8000);
    await page.click('document.querySelectorAll("#hist-list button")[1]'); // the first version
    await page.waitFor('/restored to the draft$/.test(document.querySelector("#status").textContent)', 8000);
    check(`${size}: Publish, Discard and Restore each have matching rows and wires`, published.join(';') === NO_RED + ';' && edited === 'green>n5,no>n6,2' && discarded.join(';') === NO_RED + ';' + drawn(NO_RED)
        && answersOf(f(4)) === ALL && answersOf(f(4), true) === NO_RED, {published, edited, discarded, now: answersOf(f(4))});
    await page.right(`${size}: the restored draft is drawn right, also after a reload`, f(4), ALL);

    // 7. A duplicated step has no wires, and the first one keeps its own.
    await page.flow(f(5));
    await page.openStep('n2');
    await page.click(id('form-duplicate'));
    await page.saved();
    await page.openStep('n7');
    await page.click(REMOVE(0));
    await page.click(DONE);
    await page.saved();
    const g = JSON.parse(flowRow(f(5)).draft_graph), copy = [g.nodes.find(n => n.id === 'n7').config.rows.map(r => r.value).join(), g.edges.filter(e => e.from === 'n7').length];
    check(`${size}: a row deleted in a duplicated step: it has no wires, and the first step keeps its own`, copy.join(';') === 'blue,green;0' && answersOf(f(5)) === ALL, [copy, answersOf(f(5))]);

    // 8. Only on the phone: taps.
    if (!desktop) {
        await page.flow(f(6));
        await page.tap(head('n2'), false);
        await page.waitFor(FORM_OPEN, 3000);
        await page.tap(REMOVE(1));
        await page.tap(DONE);
        await page.saved();
        const seen = await page.ev(`(() => { const e = document.querySelector('.wire-gone'), r = e.getBoundingClientRect(); return {text: e.textContent, on: r.top >= 0 && r.bottom <= innerHeight && r.right <= innerWidth && e.contains(document.elementFromPoint(r.left + 5, r.top + 5)), wide: document.documentElement.scrollWidth > innerWidth}; })()`);
        check('phone, touch: the middle row deleted; the message is on the screen, and the page is not wider than it', seen.text === 'Removed wire: n2 "color is blue" → n4' && seen.on && !seen.wide, seen);
        await page.right('phone, touch: saved, drawn, and the same after a reload', f(6), NO_BLUE);
    }
    check(`${size}: no script error`, !page.errors.length, page.errors);
}
const desktop = page => both(page, 'desktop', 1, ['340-1-form.png', '340-2-first-row-deleted.png', '340-3-new-row-no-wire.png']);
const phone = page => both(page, 'phone', 9, ['340-4-phone-form.png', '340-5-phone-first-row-deleted.png', '340-6-phone-new-row-no-wire.png']);

// --requests: the exact save requests, one flow each. The first five are the same before and after spec 340; the last one isn't.
async function requests(page) {
    const other = async () => {
        await page.openStep('n3');
        await page.click(`[...document.querySelectorAll('#form-body label')].find(l => l.textContent.startsWith('Save the reply into')).querySelector('input')`);
        await page.text('ANSWER');
        await page.click(DONE);
    };
    const parts = [
        async () => { await page.openStep('n2'); await page.click(DONE); await other(); },
        async () => { await page.openStep('n2'); await page.click(REMOVE(0)); await page.click(CANCEL); await other(); },
        async () => { await page.openStep('n2'); await page.click(VALUE(1)); await page.text('navy '); await page.click(DONE); },
        async () => { await page.openStep('n2'); await page.click(ADD); await page.click(DONE); },
        async () => { await page.openStep('n2'); await page.click(REMOVE(2)); await page.click(DONE); },
        async () => { await page.openStep('n2'); await page.click(REMOVE(0)); await page.click(DONE); },
    ];
    for (const [i, part] of parts.entries()) { await page.flow(i + 1); await part(); await page.saved(); }
    check('6 save requests were recorded', page.bodies.length === 6 && page.bodies.every(b => typeof b === 'string' && b.startsWith('{"graph":')), page.writes);
    writeFileSync(requestsFile, page.bodies.join('\n') + '\n');
}

async function main() {
    if (existsSync(work)) rmSync(work, {recursive: true});
    mkdirSync(join(work, 'tmp'), {recursive: true});
    mkdirSync(join(work, 'sessions'));
    writeFileSync(db, '');
    // PHP and Chrome also keep their temporary files in this folder.
    const env = {...process.env, TEMP: join(work, 'tmp'), TMP: join(work, 'tmp')};
    const seed = spawnSync(PHP, ['-d', 'memory_limit=2G', 'vendor/phpunit/phpunit/phpunit', '--colors=never', '--do-not-cache-result', 'tests/perf/Seed340Test.php'],
        {cwd: root, encoding: 'utf8', env: {...env, DB_CONNECTION: 'sqlite', DB_DATABASE: db.replace(/\\/g, '/')}});
    if (seed.status !== 0) throw new Error('seed: ' + String(seed.stdout).slice(-600));
    started.push(spawn(PHP, ['-S', '127.0.0.1:8340', '-t', 'public', 'tests/perf/serve340.php'], {cwd: root, stdio: 'ignore', env}));
    started.push(spawn(CHROME, ['--headless=new', '--remote-debugging-port=9340', '--user-data-dir=' + join(work, 'chrome'), '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1',
        '--disable-background-networking', '--disable-component-update', '--disable-sync', '--disable-extensions', '--no-first-run', '--no-default-browser-check', '--disable-default-apps', 'about:blank'], {stdio: 'ignore', env}));
    await up(BASE + '/chatbot/flows/1');
    const cdp = await Cdp.connect((await (await up('http://127.0.0.1:9340/json/version')).json()).webSocketDebuggerUrl), outside = new Set();
    // Each part also runs when an earlier one stops.
    for (const [part, size, small] of requestsFile ? [[requests, {width: 1400, height: 1000}, false]] : [[desktop, {width: 1400, height: 1000}, false], [phone, {width: 390, height: 844}, true]]) {
        try { await part(await open(cdp, size, small, outside)); } catch (e) { check(part.name + ' stopped: ' + (e.stack || e).split('\n').slice(0, 6).join(' | '), false); }
    }
    check('the only outside host asked for was the Tailwind CDN, and it was answered here', [...outside].join() === 'cdn.tailwindcss.com', [...outside]);
    cdp.close();
}

try { await main(); } catch (e) { check('stopped: ' + (e.stack || e), false); }
stop();
for (let i = 0; i < 20 && existsSync(work); i++) { try { rmSync(work, {recursive: true, force: true}); } catch (e) { await sleep(500); } }
console.log(`${results.filter(Boolean).length} passed, ${results.filter(r => !r).length} failed; temporary folder deleted: ${!existsSync(work)}`);
process.exit(results.includes(false) ? 1 : 0);
