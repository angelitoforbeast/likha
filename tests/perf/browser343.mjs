#!/usr/bin/env node
// Spec 343: Copy and its paste in the real chatbot pages screen, in the installed Chrome (headless), at desktop and phone
// widths, with mouse, touch and keyboard input, on the made-up pages of Seed343Test.php and serve343.php. Every host
// except 127.0.0.1 is blocked. A small stand-in style is used for Tailwind: colors, spacing and fonts are only close.
// The clipboard of this computer is never used: Copy writes into the page (window.__copied), and Ctrl+V is a paste event.
//   node tests/perf/browser343.mjs [--shots=folder]
// It makes its own SQLite file, web server (port 8343), Chrome (port 9383) and profile, then stops and deletes them.
import {spawn, spawnSync} from 'node:child_process';
import {existsSync, mkdirSync, rmSync, writeFileSync} from 'node:fs';
import {DatabaseSync} from 'node:sqlite';
import {join, dirname} from 'node:path';
import {fileURLToPath} from 'node:url';
import {Cdp, Page, sleep} from './cdp.mjs';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const work = join(root, 'storage', 'framework', 'testing', '343'), db = join(work, 'db.sqlite');
const shots = (process.argv.find(a => a.startsWith('--shots=')) || '').slice(8);
const PHP = process.env.PHP || 'C:/Users/Forbeast/.config/herd/bin/php84/php.exe';
const CHROME = process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const BASE = 'http://127.0.0.1:8343';
const started = [];
const stop = () => { for (const p of started.splice(0)) spawnSync('taskkill', ['/pid', String(p.pid), '/T', '/F'], {stdio: 'ignore'}); };
process.on('exit', stop);
const up = async url => { for (let i = 0; i < 80; i++) { try { const r = await fetch(url); if (r.ok) return r; } catch (e) { /* not yet */ } await sleep(250); } throw new Error('not up: ' + url); };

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
@media(max-width:639px){.sm\\:inline{display:none}}.max-w-lg{max-width:32rem}.max-h-40{max-height:160px}.max-h-24{max-height:96px}.max-h-60{max-height:240px}.z-30{z-index:30}.inset-x-0{left:0;right:0}.bottom-0{bottom:0}.p-3{padding:12px}.px-1{padding-inline:4px}.px-1\\.5{padding-inline:6px}.py-0\\.5{padding-block:2px}.pt-3{padding-top:12px}
.rounded{border-radius:4px}.break-words{overflow-wrap:break-word}.font-mono{font-family:monospace}.font-normal{font-weight:400}.underline{text-decoration:underline}.text-left{text-align:left}.align-top{vertical-align:top}.gap-x-4{column-gap:16px}.gap-y-1{row-gap:4px}.gap-x-3{column-gap:12px}
.border-red-300{border-color:#fca5a5}.bg-red-50{background:#fef2f2}.text-red-800{color:#991b1b}.text-red-600{color:#dc2626}.border-green-300{border-color:#86efac}.bg-green-50{background:#f0fdf4}.text-slate-800{color:#1e293b}.text-amber-800{color:#92400e}.border-slate-300{border-color:#cbd5e1}
.divide-y>*+*{border-top:1px solid #f1f5f9}.whitespace-pre-line{white-space:pre-line}.empty\\:hidden:empty{display:none}.invisible{visibility:hidden}.object-cover{object-fit:cover}.h-10{height:40px}.w-10{width:40px}.mt-2{margin-top:8px}.space-y-0\\.5>*+*{margin-top:2px}
.cb-page{display:flex;flex-direction:column;height:82vh}.cb-scroll{flex:1;min-height:16rem;overflow:auto}
@media(min-width:640px){.sm\\:inline{display:inline!important}.sm\\:rounded-xl{border-radius:12px}}.hidden{display:none!important}@media(min-width:640px){.hidden.sm\\:inline{display:inline!important}}`;

const results = [];
const check = (name, ok, detail = '') => { results.push(!!ok); console.log((ok ? 'ok   ' : 'FAIL ') + name + (ok || detail === '' ? '' : ': ' + JSON.stringify(detail).slice(0, 900))); };
/** The saved value of a page or group field in the SQLite file, read-only. */
const saved = (page, key, provider = 'chatbot') => { const d = new DatabaseSync(db, {readOnly: true}); try { return d.prepare('SELECT value FROM page_settings WHERE page_name = ? AND provider = ? AND "key" = ? AND active = 1').get(page, provider, key)?.value ?? null; } finally { d.close(); } };

/** The whole active row of a page field, to see that nothing of it changed. */
const rowOf = (page, key) => { const d = new DatabaseSync(db, {readOnly: true}); try { return JSON.stringify(d.prepare('SELECT * FROM page_settings WHERE page_name = ? AND provider = \'chatbot\' AND "key" = ? ORDER BY id').all(page, key)); } finally { d.close(); } };

const SERUM = 'Made-up Serum Shop', SOAP = 'Made-up Soap Shop', SECRET = 'Made-up Secret Shop';
const label = t => '[...document.querySelectorAll("button")].find(b => b.getAttribute("aria-label") === ' + JSON.stringify(t) + ' && b.getClientRects().length)';
const field = k => 'document.querySelector("#pe-fields [data-key=\\"' + k + '\\"] .pe-in")';
const id = n => 'document.getElementById("' + n + '")';
const MSG = '(document.getElementById("copy-msg").classList.contains("hidden") ? "" : document.getElementById("copy-msg-text").textContent)';

async function open(cdp, size, phone, outside) {
    const page = await Page.open(cdp, size);
    page.writes = [];
    if (phone) {
        await page.send('Emulation.setDeviceMetricsOverride', {...size, deviceScaleFactor: 1, mobile: true});
        await page.send('Emulation.setTouchEmulationEnabled', {enabled: true, maxTouchPoints: 2});
    }
    await page.send('Page.addScriptToEvaluateOnNewDocument', {source: 'window.__copied = null; Object.defineProperty(navigator, "clipboard", {value: {writeText: async t => { if (window.__blocked) throw new Error("blocked"); window.__copied = t; }}});'});
    await page.send('Fetch.enable', {patterns: [{urlPattern: '*'}]});
    const js = 'document.head.prepend(Object.assign(document.createElement("style"), {textContent: ' + JSON.stringify(CSS) + '}));';
    cdp.on(m => {
        if (m.sessionId !== page.sid || m.method !== 'Fetch.requestPaused') return;
        const {requestId, request} = m.params;
        if (request.url.startsWith(BASE + '/') || request.url.startsWith('data:')) {
            if (request.method !== 'GET') page.writes.push(request.url.slice(BASE.length));
            return void page.send('Fetch.continueRequest', {requestId}).catch(() => {});
        }
        outside.add(new URL(request.url).host);
        if (request.url.startsWith('https://cdn.tailwindcss.com')) page.send('Fetch.fulfillRequest', {requestId, responseCode: 200,
            responseHeaders: [{name: 'Content-Type', value: 'application/javascript'}], body: Buffer.from(js).toString('base64')}).catch(() => {});
        else page.send('Fetch.failRequest', {requestId, errorReason: 'BlockedByClient'}).catch(() => {});
    });
    const at = expr => page.ev('(() => { const e = ' + expr + '; if (!e) throw new Error("not found: " + ' + JSON.stringify(expr) + '); e.scrollIntoView({block: "center", inline: "nearest"}); const r = e.getBoundingClientRect(), x = r.left + r.width / 2, y = r.top + r.height / 2, hit = document.elementFromPoint(x, y); if (!hit || (hit !== e && !e.contains(hit))) throw new Error("covered by " + (hit && (hit.id || hit.className || hit.tagName)) + ": " + ' + JSON.stringify(expr) + '); return {x, y}; })()');
    Object.assign(page, {
        async press(expr) {
            const p = await at(expr);
            if (phone) {
                await page.send('Input.dispatchTouchEvent', {type: 'touchStart', touchPoints: [{x: p.x, y: p.y, id: 0}]});
                await page.send('Input.dispatchTouchEvent', {type: 'touchEnd', touchPoints: []});
            } else for (const type of ['mousePressed', 'mouseReleased']) await page.send('Input.dispatchMouseEvent', {type, x: p.x, y: p.y, button: 'left', buttons: type === 'mousePressed' ? 1 : 0, clickCount: 1});
            await sleep(250);
        },
        async enter() { for (const type of ['keyDown', 'keyUp']) await page.send('Input.dispatchKeyEvent', {type, key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, ...(type === 'keyDown' ? {text: '\r'} : {})}); await sleep(250); },
        /** Ctrl+V of the copied text: a real paste event, with the default typing when nothing stopped it. */
        async paste(expr) {
            await page.ev('(() => { const e = ' + expr + ', d = new DataTransfer(); d.setData("text/plain", window.__copied); e.focus(); if (e.dispatchEvent(new ClipboardEvent("paste", {clipboardData: d, bubbles: true, cancelable: true}))) document.execCommand("insertText", false, window.__copied); })()');
            await sleep(900); // longer than the wait before the AI mapping
        },
        async load() { await page.goto(BASE + '/chatbot/pages'); await page.waitFor(label('Copy the values of ' + SERUM), 15000); await sleep(600); },
        async shot(name) { if (shots) { const {data} = await page.send('Page.captureScreenshot', {format: 'png'}); writeFileSync(join(shots, name), Buffer.from(data, 'base64')); } },
    });
    return page;
}

/** The message is whole, inside the screen, and on top of everything. */
const msgShown = 'JSON.stringify((() => { const r = document.getElementById("copy-msg").getBoundingClientRect(); return [r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight + 1, document.getElementById("copy-msg").contains(document.elementFromPoint(r.left + 20, r.top + r.height / 2))]; })())';
/** Is the middle of this element on the screen and not covered. */
const free = expr => '(() => { const e = ' + expr + ', r = e.getBoundingClientRect(), hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); return !!hit && (e === hit || e.contains(hit)); })()';

async function both(page, size, shot) {
    const phone = size === 'phone';
    await page.load();
    await page.press('document.querySelector("[data-ag-toggle]")');
    await page.waitFor(label('Copy the values of Summer ads of ' + SOAP), 8000);
    // Sideways: the page itself never scrolls, and the table is as wide with the Copy buttons as without them.
    const wide = await page.ev('(() => { const b = document.getElementById("cb-box"), w = [document.documentElement.scrollWidth <= innerWidth, b.scrollWidth], all = [...document.querySelectorAll("button")].filter(x => (x.getAttribute("aria-label") || "").startsWith("Copy the values of ")); all.forEach(x => x.style.display = "none"); w.push(b.scrollWidth, all.length); all.forEach(x => x.style.display = ""); return w; })()');
    check(size + ': Copy on 3 pages and 2 groups adds no sideways scrolling', wide[0] && wide[1] === wide[2] && wide[3] === 5, wide);
    const inside = await page.ev('[...document.querySelectorAll("button")].filter(x => (x.getAttribute("aria-label") || "").startsWith("Copy the values of ")).every(x => { const r = x.getBoundingClientRect(), c = x.closest("td").getBoundingClientRect(); return r.width > 20 && r.height > 14 && r.left >= c.left - 1 && r.right <= c.right + 1; })');
    check(size + ': every Copy button is inside its cell', inside);

    // Copy with a click or tap, and with the keyboard.
    const before = page.writes.length;
    await page.press(label('Copy the values of ' + SERUM));
    const first = [await page.ev('window.__copied'), await page.ev(MSG), await page.ev(msgShown)];
    check(size + ': Copy of a page copies and confirms on the screen', first[0]?.includes('Glow Serum') && first[1].startsWith('Copied ') && first[2] === '[true,true]', first);
    await page.shot(shot[0]);
    await page.ev('window.__copied = null; ' + label('Copy the values of Summer ads of ' + SOAP) + '.focus()');
    await page.enter();
    const group = [await page.ev('window.__copied'), await page.ev(MSG)];
    check(size + ', keyboard: Enter on a group\'s Copy copies only its own values', group[0]?.includes('Summer hello') && !group[0].includes('Rice Soap') && group[1].includes('"Summer ads" of ' + SOAP), group);
    await page.ev('window.__blocked = true');
    await page.press(label('Copy the values of ' + SERUM));
    const blocked = await page.ev(MSG);
    check(size + ': a blocked clipboard is said', blocked.startsWith('Nothing was copied: the browser blocked the clipboard'), blocked);
    await page.ev('window.__blocked = false');
    await page.press(label('Copy the values of ' + SERUM));

    // The wrong place: a cell of the grid.
    await page.ev('(() => { const td = document.querySelector(\'tr[data-page="' + SERUM + '"] td[data-key="price"]\'); td.click(); })()');
    await page.paste('document.querySelector(\'tr[data-page="' + SERUM + '"] td[data-key="price"]\')');
    const grid = [await page.ev(MSG), await page.ev('document.querySelectorAll("td.cb-pending").length'), await page.ev(msgShown)];
    check(size + ': in the grid it fills no cell and says where to paste', grid[0].startsWith('This is a copy of page or ad group values.') && grid[1] === 0 && grid[2] === '[true,true]', grid);
    await page.shot(shot[1]);

    // The Edit window of another page.
    await page.press(label('Edit ' + SOAP));
    await page.waitFor(field('price'));
    check(size + ': the message is gone, so it does not cover the window', (await page.ev(MSG)) === '');
    await page.paste(id('pe-paste'));
    const edit = await page.ev('({price: ' + field('price') + '.value, seq: ' + field('seq_1') + '.value, flow: ' + field('main_flow') + '.value, count: ' + id('pe-copy-count') + '.textContent, item: ' + id('pe-copy-item') + '.textContent, save: ' + id('pe-save') + '.textContent, was: document.querySelector("#pe-fields [data-key=seq_1] .pe-was").textContent, wide: ' + id('pe') + '.scrollWidth <= innerWidth && ' + id('pe-fields') + '.scrollWidth <= ' + id('pe-fields') + '.clientWidth})');
    check(size + ': each value is in its field, blanks are cleared, and the counts, the old value and the other item are shown',
        edit.price === '499' && edit.seq === '' && edit.flow.startsWith('Hello po!\nGlow Serum') && edit.count === 'Save will change 6 fields, and 1 of them will be cleared.'
        && edit.item.includes('Glow Serum') && edit.item.includes('Rice Soap') && edit.save === 'Save 6 changes' && edit.was === 'Was: Old follow-up' && edit.wide, edit);
    const room = [await page.ev(free(id('pe-save'))), await page.ev(free(id('pe-cancel'))), await page.ev(id('pe-fields') + '.clientHeight')];
    check(size + ': Save and Cancel can be pressed, and the fields have room to scroll', room[0] && room[1] && room[2] >= 150, room);
    await page.shot(shot[2]);
    check(size + ': nothing was sent so far, so no AI mapping and no save', !page.writes.slice(before).some(w => /paste-map|column|cells?$|ad-groups\//.test(w)), page.writes.slice(before));
    await page.press(id('pe-cancel'));
    check(size + ': Cancel saves nothing', saved(SOAP, 'price') === '199' && saved(SOAP, 'seq_1') === 'Old follow-up');

    // A copy hidden behind an invisible character, typed into the paste box: no AI mapping.
    await page.press(label('Edit ' + SOAP));
    await page.ev('(() => { const b = ' + id('pe-paste') + '; b.value = "\\u202A[[CHATBOT-VALUES-COPY]]"; b.dispatchEvent(new Event("input", {bubbles: true})); })()');
    await sleep(900);
    const hidden = [await page.ev(id('pe-notes') + '.textContent'), page.writes.filter(w => /paste-map/.test(w)).length, await page.ev(field('price') + '.value')];
    check(size + ': a hidden copy in the paste box is refused and never goes to the AI', hidden[0].startsWith('Nothing was pasted. This copy is broken') && hidden[1] === 0 && hidden[2] === '199', hidden);
    await page.press(id('pe-cancel'));

    // Secret fields on the target, and a target group.
    const rows = [rowOf(SECRET, 'prompt_1'), rowOf(SECRET, 'item_name_in_jnt_dashboard')];
    await page.press(label('Edit ' + SECRET));
    await page.ev('(() => { const f = ' + field('prompt_1') + '; f.value = "typed before the paste"; f.dispatchEvent(new Event("input", {bubbles: true})); })()');
    await page.paste(id('pe-paste'));
    const secret = await page.ev('({skip: ' + id('pe-copy-skip') + '.textContent, count: ' + id('pe-copy-count') + '.textContent, item: ' + id('pe-copy-item') + '.textContent, save: ' + id('pe-save') + '.textContent, notes: ' + id('pe-notes') + '.textContent, price: ' + field('price') + '.value, prompt: ' + field('prompt_1') + '.value, own: ' + field('item_name_in_jnt_dashboard') + '.value})');
    check(size + ': secret fields are skipped and named, the rest is pasted, and the counts leave them out', secret.skip === 'Skipped fields stay as they are. Secret on ' + SECRET + ': ITEM NAME IN JNT DASHBOARD, Prompt 1. Unsaved text in them was removed.'
        && secret.count === 'Save will change 4 fields, and 0 of them will be cleared.' && secret.save === 'Save 4 changes' && secret.price === '499' && secret.prompt === 'made-up secret\ntext' && secret.own === 'Hidden Toner', secret);
    check(size + ': the item warning is shown without the secret item, and no message shows a secret', secret.item.startsWith("The pasted texts mention Glow Serum; this page's item is different. It is not shown")
        && !/Hidden|Toner|made-up secret/.test([secret.skip, secret.count, secret.item, secret.save, secret.notes].join()), secret);
    const fits = [await page.ev(free(id('pe-save'))), await page.ev(id('pe-fields') + '.clientHeight'), await page.ev(id('pe') + '.scrollWidth <= innerWidth')];
    check(size + ': with those messages, Save can be pressed and the fields still have room', fits[0] && fits[1] >= 150 && fits[2], fits);
    await page.shot(shot[3]);
    if (phone) {
        await page.press(id('pe-cancel'));
        check('phone: Cancel leaves the secret page as it was', saved(SECRET, 'price') === '299' && rowOf(SECRET, 'prompt_1') === rows[0]);
    } else {
        await page.press(id('pe-save'));
        await sleep(2500);
        const kept = [saved(SECRET, 'price'), saved(SECRET, 'promo_text'), rowOf(SECRET, 'prompt_1') === rows[0], rowOf(SECRET, 'item_name_in_jnt_dashboard') === rows[1]];
        check('desktop: the other fields are saved, and the rows of the secret fields are exactly the same', JSON.stringify(kept) === '["499","Buy 1 take 1",true,true]', kept);
        // On desktop, also save: a page, then a group.
        await page.press(label('Copy the values of ' + SERUM));
        await page.press(label('Edit Payday ads of ' + SOAP));
        await page.paste(id('pe-paste'));
        await page.press(id('pe-save'));
        await sleep(1500);
        check('desktop: saved in the group, and its page is unchanged', saved(SOAP, 'g2.price', 'adgroup') === '499' && saved(SOAP, 'g2.promo_text', 'adgroup') === 'Buy 1 take 1' && saved(SOAP, 'g2.ads', 'adgroup') === '222' && saved(SOAP, 'price') === '199',
            [saved(SOAP, 'g2.price', 'adgroup'), saved(SOAP, 'g2.promo_text', 'adgroup'), saved(SOAP, 'price')]);
        await page.press(label('Copy the values of Summer ads of ' + SOAP));
        await page.press(label('Edit ' + SERUM));
        await page.paste(id('pe-paste'));
        await page.press(id('pe-save'));
        await sleep(2500);
        const made = [saved(SERUM, 'price'), saved(SERUM, 'main_flow'), saved(SERUM, 'quantity'), saved(SERUM, 'promo_text')];
        check('desktop: the group is saved on the page, and its blanks cleared the fields', JSON.stringify(made) === '["149","Summer hello",null,null]', made);
        await page.press(id('bar-undo'));
        await sleep(2500);
        check('desktop: Undo brings the page\'s old values back', saved(SERUM, 'price') === '499' && saved(SERUM, 'quantity') === '2' && saved(SERUM, 'promo_text') === 'Buy 1 take 1');
        check('desktop: no AI mapping and no new column', !page.writes.some(w => /paste-map|column/.test(w)), page.writes);
    }
    check(size + ': no script error', !page.errors.length, page.errors);
}
const phone = page => both(page, 'phone', ['343-4-phone-copied.png', '343-5-phone-wrong-place.png', '343-6-phone-pasted.png', '343-7-phone-secret.png']);
const desktop = page => both(page, 'desktop', ['343-1-copied.png', '343-2-wrong-place.png', '343-3-pasted.png', '343-8-secret.png']);

async function main() {
    if (existsSync(work)) rmSync(work, {recursive: true});
    mkdirSync(join(work, 'tmp'), {recursive: true});
    mkdirSync(join(work, 'sessions'));
    writeFileSync(db, '');
    // PHP and Chrome also keep their temporary files in this folder.
    const env = {...process.env, TEMP: join(work, 'tmp'), TMP: join(work, 'tmp')};
    const seed = spawnSync(PHP, ['-d', 'memory_limit=2G', 'vendor/phpunit/phpunit/phpunit', '--colors=never', '--do-not-cache-result', 'tests/perf/Seed343Test.php'],
        {cwd: root, encoding: 'utf8', env: {...env, DB_CONNECTION: 'sqlite', DB_DATABASE: db.replace(/\\/g, '/')}});
    if (seed.status !== 0) throw new Error('seed: ' + String(seed.stdout).slice(-900));
    started.push(spawn(PHP, ['-S', '127.0.0.1:8343', '-t', 'public', 'tests/perf/serve343.php'], {cwd: root, stdio: 'ignore', env}));
    started.push(spawn(CHROME, ['--headless=new', '--remote-debugging-port=9383', '--user-data-dir=' + join(work, 'chrome'), '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1',
        '--disable-background-networking', '--disable-component-update', '--disable-sync', '--disable-extensions', '--no-first-run', '--no-default-browser-check', '--disable-default-apps', 'about:blank'], {stdio: 'ignore', env}));
    await up(BASE + '/chatbot/pages');
    const cdp = await Cdp.connect((await (await up('http://127.0.0.1:9383/json/version')).json()).webSocketDebuggerUrl), outside = new Set();
    // The phone first: it saves nothing. Each part also runs when an earlier one stops.
    for (const [part, size, small] of [[phone, {width: 390, height: 844}, true], [desktop, {width: 1400, height: 1000}, false]]) {
        try { await part(await open(cdp, size, small, outside)); } catch (e) { check(part.name + ' stopped: ' + (e.stack || e).split('\n').slice(0, 6).join(' | '), false); }
    }
    console.log('outside hosts asked for (Tailwind was answered here, the rest were blocked): ' + [...outside].sort().join(', '));
    cdp.close();
}

try { await main(); } catch (e) { check('stopped: ' + (e.stack || e), false); }
stop();
for (let i = 0; i < 20 && existsSync(work); i++) { try { rmSync(work, {recursive: true, force: true}); } catch (e) { await sleep(500); } }
console.log(results.filter(Boolean).length + ' passed, ' + results.filter(r => !r).length + ' failed; temporary folder deleted: ' + !existsSync(work));
process.exit(results.includes(false) ? 1 : 0);
