#!/usr/bin/env node
// Spec 341: page settings with its customer counts held back, failed and answered, in the installed Chrome (headless), with
// real mouse and keyboard input, on the made-up pages of Seed341Test.php and serve341.php. Every host except 127.0.0.1 is
// blocked. As in browser340.mjs, a small stand-in style is used for Tailwind: colors, spacing and fonts are only close.
//   node tests/perf/browser341.mjs [--shots=folder]
// It makes its own SQLite file, web server (port 8341), Chrome (port 9341) and profile, then stops and deletes them.
import {spawn, spawnSync} from 'node:child_process';
import {existsSync, mkdirSync, rmSync, writeFileSync} from 'node:fs';
import {DatabaseSync} from 'node:sqlite';
import {join, dirname} from 'node:path';
import {fileURLToPath} from 'node:url';
import {Cdp, Page, sleep} from './cdp.mjs';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const work = join(root, 'storage', 'framework', 'testing', '341'), db = join(work, 'db.sqlite');
const shots = (process.argv.find(a => a.startsWith('--shots=')) || '').slice(8);
const PHP = process.env.PHP || 'C:/Users/Forbeast/.config/herd/bin/php84/php.exe';
const CHROME = process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const BASE = 'http://127.0.0.1:8341', URL = BASE + '/chatblast/page-settings';
const started = [];
const stop = () => { for (const p of started.splice(0)) spawnSync('taskkill', ['/pid', String(p.pid), '/T', '/F'], {stdio: 'ignore'}); };
process.on('exit', stop);
const up = async url => { for (let i = 0; i < 80; i++) { try { const r = await fetch(url); if (r.ok) return r; } catch (e) { /* not yet */ } await sleep(250); } throw new Error('not up: ' + url); };

const CSS = `*,*::before,*::after{box-sizing:border-box;border:0 solid #e5e7eb}body{margin:0;font:14px/1.5 system-ui,sans-serif;color:#111827}
button,input{font:inherit;color:inherit;margin:0}h1,h2,p,ol,ul{margin:0;padding:0;font-size:inherit}button{background:none;padding:0;cursor:pointer}table{border-collapse:collapse;text-indent:0}th{text-align:left}a{color:inherit;text-decoration:none}
input{padding:4px 8px;border:1px solid #cbd5e1}svg{display:block}.truncate{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.break-all{word-break:break-all}.break-words{overflow-wrap:break-word}
.flex{display:flex}.inline-flex{display:inline-flex}.grid{display:grid}.block{display:block}.inline-block{display:inline-block}.flex-col{flex-direction:column}.flex-wrap{flex-wrap:wrap}.flex-1{flex:1 1 0%}.basis-0{flex-basis:0}
.shrink-0{flex-shrink:0}.min-h-0{min-height:0}.min-w-0{min-width:0}.h-screen{height:100vh}.h-full{height:100%}.h-14{height:56px}.w-full{width:100%}.w-20{width:80px}.h-4{height:16px}.w-4{width:16px}.w-1{width:4px}.h-3{height:12px}.table-fixed{table-layout:fixed}
.items-center{align-items:center}.items-start{align-items:flex-start}.items-end{align-items:flex-end}.items-baseline{align-items:baseline}.justify-between{justify-content:space-between}.gap-1{gap:4px}.gap-2{gap:8px}.gap-3{gap:12px}.gap-4{gap:16px}
.grid-cols-3{grid-template-columns:repeat(3,minmax(0,1fr))}.grid-cols-2{grid-template-columns:repeat(2,minmax(0,1fr))}.ml-1{margin-left:4px}.ml-2{margin-left:8px}.mb-1\\.5{margin-bottom:6px}.mb-2{margin-bottom:8px}.mb-3{margin-bottom:12px}.mt-2{margin-top:8px}
.p-3{padding:12px}.px-1{padding-inline:4px}.px-2{padding-inline:8px}.px-3{padding-inline:12px}.px-4{padding-inline:16px}.py-0\\.5{padding-block:2px}.py-1{padding-block:4px}.py-2{padding-block:8px}
.text-right{text-align:right}.align-top{vertical-align:top}.border,.cb-card{border-width:1px}.border-b{border-bottom-width:1px}.border-r{border-right-width:1px}.border-l-4{border-left-width:4px}.border-l-green-500{border-left-color:#22c55e}
.border-l-amber-400{border-left-color:#fbbf24}.border-l-red-500{border-left-color:#ef4444}.border-l-transparent{border-left-color:transparent}.rounded{border-radius:4px}.rounded-full{border-radius:999px}
.bg-white,.cb-card{background:#fff}.bg-blue-600{background:#2563eb}.bg-gray-50{background:#f9fafb}.bg-green-500{background:#22c55e}.bg-amber-400{background:#fbbf24}.bg-red-500{background:#ef4444}.bg-amber-100{background:#fef3c7}.text-white{color:#fff}
.text-xs{font-size:12px;line-height:16px}.text-sm{font-size:14px;line-height:20px}.font-semibold{font-weight:600}.font-mono{font-family:monospace}.text-gray-400{color:#9ca3af}.text-gray-500{color:#6b7280}.text-gray-600{color:#4b5563}.text-gray-700{color:#374151}
.text-red-600{color:#dc2626}.text-green-600{color:#16a34a}.text-blue-700{color:#1d4ed8}.text-amber-700{color:#b45309}.sticky{position:sticky}.fixed{position:fixed}.inset-0{inset:0}
main{display:flex;flex:1;min-height:0;flex-direction:column;overflow:auto;padding:16px}.cb-page{display:flex;min-height:0;flex:1 1 0%;flex-direction:column}.cb-page>*{flex-shrink:0}
.cb-page>.cb-scroll{min-height:16rem;flex:1 1 0%;overflow:auto}.cb-scroll thead th{position:sticky;top:0;z-index:10;background:#fff}
.cb-btn{display:inline-flex;align-items:center;border:1px solid #cbd5e1;border-radius:6px;background:#fff;padding:6px 12px}.cb-btn-sm{padding:2px 8px;font-size:12px}.cb-btn-primary{background:#2563eb;color:#fff}.hidden{display:none!important}`;

const results = [];
const check = (name, ok, detail = '') => { results.push(!!ok); console.log((ok ? 'ok   ' : 'FAIL ') + name + (ok || detail === '' ? '' : ': ' + JSON.stringify(detail).slice(0, 700))); };
const same = (name, got, want) => check(name, JSON.stringify(got) === JSON.stringify(want), {got, want});

/** The numbers that the page should show: page key => customers. */
const numbers = () => { const d = new DatabaseSync(db, {readOnly: true}); try { return Object.fromEntries(d.prepare("SELECT LOWER(page) AS pk, COUNT(*) AS n FROM botcake_psids GROUP BY 1").all().map(r => [r.pk, Number(r.n)])); } finally { d.close(); } };
const write = (sql, ...v) => { const d = new DatabaseSync(db); try { d.exec('PRAGMA busy_timeout = 5000'); return d.prepare(sql).run(...v); } finally { d.close(); } };
/** The saved value of a setting, or undefined. */
const setting = (pk, key) => { const d = new DatabaseSync(db, {readOnly: true}); try { return d.prepare('SELECT value FROM page_settings WHERE LOWER(page_name) = ? AND provider = ? AND "key" = ? AND active = 1').get(pk, 'botcake', key)?.value; } finally { d.close(); } };

const TR = n => `document.querySelector('#grid-table tr[data-pk="made-up page ${String(n).padStart(2, '0')}"]')`;
const OC = n => TR(n) + `.querySelector('[data-info="oc"]')`;
const CELL = (n, key) => TR(n) + `.querySelector('.cell[data-key="${key}"]')`;
const ALL_OC = `Object.fromEntries([...document.querySelectorAll('#grid-table tr[data-pk]')].map(tr => [tr.dataset.pk, tr.querySelector('[data-info="oc"]').textContent.split(' / ')[1]]))`;
const NOTE = `[document.querySelector('#counts-text').textContent, document.querySelector('#counts-retry').offsetParent !== null]`;
const DETAIL = n => `document.querySelector('tr[data-detail="made-up page ${String(n).padStart(2, '0')}"] [data-counts]')?.textContent`;

/** A page whose counts requests wait in page.held until release() (the real server), fail() or the test ends them. */
async function open(cdp, size, outside, phone = false) {
    const page = await Page.open(cdp, size);
    if (phone) await page.send('Emulation.setDeviceMetricsOverride', {...size, deviceScaleFactor: 1, mobile: true});
    page.held = [];
    page.counts = 0;
    page.statuses = [];
    await page.send('Fetch.enable', {patterns: [{urlPattern: '*'}]});
    await page.send('Network.enable');
    const js = 'document.head.prepend(Object.assign(document.createElement("style"), {textContent: ' + JSON.stringify(CSS) + '}));';
    cdp.on(m => {
        if (m.sessionId !== page.sid) return;
        if (m.method === 'Network.responseReceived' && m.params.response.status >= 400) page.statuses.push(m.params.response.status + ' ' + m.params.response.url.replace(BASE, ''));
        if (m.method !== 'Fetch.requestPaused') return;
        const {requestId, request} = m.params;
        if (request.url === URL + '/customer-counts') { page.counts++; page.held.push(requestId); return; }
        if (request.url.startsWith(BASE + '/') || request.url.startsWith('data:')) return void page.send('Fetch.continueRequest', {requestId}).catch(() => {});
        outside.add(new globalThis.URL(request.url).host);
        if (request.url.startsWith('https://cdn.tailwindcss.com')) page.send('Fetch.fulfillRequest', {requestId, responseCode: 200,
            responseHeaders: [{name: 'Content-Type', value: 'application/javascript'}], body: Buffer.from(js).toString('base64')}).catch(() => {});
        else page.send('Fetch.failRequest', {requestId, errorReason: 'BlockedByClient'}).catch(() => {});
    });
    Object.assign(page, {
        async load() {
            page.held = [];
            page.counts = 0;
            await page.goto(URL);
            await page.waitFor(OC(1));
            await page.waitFor('true');
            for (let i = 0; i < 100 && !page.held.length; i++) await sleep(50);
        },
        release: () => page.send('Fetch.continueRequest', {requestId: page.held.shift()}),
        fail: (code = 503) => page.send('Fetch.fulfillRequest', {requestId: page.held.shift(), responseCode: code, responseHeaders: [{name: 'Content-Type', value: 'application/json'}], body: Buffer.from('{"error":"x"}').toString('base64')}),
        answer: body => page.send('Fetch.fulfillRequest', {requestId: page.held.shift(), responseCode: 200, responseHeaders: [{name: 'Content-Type', value: 'application/json'}], body: Buffer.from(body).toString('base64')}),
        async click(expr) {
            const p = await page.ev(`(() => { const e = ${expr}; if (!e) throw new Error('not found'); const r = e.getBoundingClientRect(); return {x: r.left + Math.min(r.width / 2, 20), y: r.top + r.height / 2}; })()`);
            for (const type of ['mousePressed', 'mouseReleased']) await page.send('Input.dispatchMouseEvent', {type, x: p.x, y: p.y, button: 'left', buttons: type === 'mousePressed' ? 1 : 0, clickCount: 1});
            await sleep(60);
        },
        async key(key, code, vk, modifiers = 0) {
            for (const type of ['keyDown', 'keyUp']) await page.send('Input.dispatchKeyEvent', {type, key, code, modifiers, windowsVirtualKeyCode: vk, ...(key === 'Enter' && type === 'keyDown' ? {text: '\r'} : {})});
            await sleep(60);
        },
        async tabTo(expr, back = false) {
            for (let i = 0; i < 200; i++) { if (await page.ev(`document.activeElement === (${expr})`)) return i; await page.key('Tab', 'Tab', 9, back ? 8 : 0); }
            throw new Error('Tab never reached ' + expr);
        },
        text: value => page.send('Input.insertText', {text: value}),
        async shot(name) {
            if (!shots) return;
            const {data} = await page.send('Page.captureScreenshot', {format: 'png'});
            writeFileSync(join(shots, name), Buffer.from(data, 'base64'));
        },
    });
    return page;
}

async function held(page) {
    await page.load();
    const all = Object.values(await page.ev(ALL_OC));
    same('held back: the table is drawn, every count says loading, none says 0', [all.length, [...new Set(all)]], [40, ['loading…']]);
    same('held back: one request, and no note', [page.counts, await page.ev(NOTE)], [1, ['', false]]);
    const over = await page.ev(`[...document.querySelectorAll('[data-info="oc"]')].filter(td => td.scrollWidth > td.clientWidth).length`);
    same('held back: loading fits in its cell', over, 0);
    await page.shot('341-1-loading.png');

    // Someone filters, opens a row, scrolls, and types in a cell. Then the real server's answer comes: it's asked for first and
    // given to the held request at once, because the page saves the cell 1.5 s after the last key, which adds "Saving…" to its row.
    const answer = await (await fetch(URL + '/customer-counts')).text();
    await page.ev(`document.querySelector('[data-chip="orders"]').click(); document.querySelector('.toggle[data-pk="made-up page 05"]').click(); ${CELL(7, 'botcake.test_psid')}.scrollIntoView({block: 'center'})`);
    await sleep(150);
    await page.click(CELL(7, 'botcake.test_psid'));
    await page.text('12345');
    await page.key('ArrowLeft', 'ArrowLeft', 37);
    await page.key('ArrowLeft', 'ArrowLeft', 37);
    const STATE = `(() => { const a = document.activeElement; return {tag: a.tagName, value: a.value, caret: a.selectionStart, top: document.querySelector('#grid').scrollTop,
        rows: [...document.querySelectorAll('#grid-table tr')].map(tr => [tr.dataset.pk || tr.dataset.detail || '', Math.round(tr.getBoundingClientRect().top), Math.round(tr.getBoundingClientRect().height)]),
        chip: document.querySelector('[data-chip="orders"]').getAttribute('aria-pressed'), n: document.querySelectorAll('#grid-table tr[data-pk]').length}; })()`;
    await page.ev(`window.__input = document.activeElement`);
    const before = await page.ev(STATE);
    const t = await page.now();
    await page.answer(answer);
    await page.waitFor(`${OC(1)}.textContent !== '40 / loading…'`, 15000);
    const after = await page.ev(STATE);
    check('typing: the cell was open with its text and cursor, in a scrolled table', ['INPUT', 'TEXTAREA'].includes(before.tag) && /* spec 349: a textarea */ before.value === '12345' && before.caret === 3 && before.top > 0 && before.chip === 'true' && before.n === 35, before);
    same('the answer changes no element in use, cursor, scroll, filter, row position or row height', after, before);
    check('the same input still has the focus', ['INPUT', 'TEXTAREA'].includes(before.tag) && /* spec 349: a textarea */ await page.ev('document.activeElement === window.__input'));
    const want = numbers(), shown = await page.ev(ALL_OC);
    check('the numbers are the ones in the database', Object.keys(shown).length === 35 && Object.entries(shown).every(([pk, n]) => n === String(want[pk])), shown);
    const days = (await page.ev(DETAIL(5))).split(' · ');
    same('the open row shows its number too', days, ['Orders (30 days): 36', 'Customers: 5']);
    check('the long frames after the answer stay under 200 ms', (await page.tasks(t)).loaf.every(([, ms]) => ms < 200), await page.tasks(t));
    await page.shot('341-2-loaded-while-typing.png');
    await page.key('Enter', 'Enter', 13);
    for (let i = 0; i < 40 && setting('made-up page 07', 'test_psid') !== '12345'; i++) await sleep(250);
    same('the edit is saved', setting('made-up page 07', 'test_psid'), '12345');
}

async function failed(page) {
    await page.load();
    await page.fail();
    await page.waitFor(`document.querySelector('#counts-text').textContent !== ''`, 5000);
    const all = Object.values(await page.ev(ALL_OC));
    same('failed: every count says unavailable, with one Retry', [[...new Set(all)], await page.ev(NOTE)], [['unavailable'], ['Customers: unavailable', true]]);
    same('failed: unavailable fits in its cell', await page.ev(`[...document.querySelectorAll('[data-info="oc"]')].filter(td => td.scrollWidth > td.clientWidth).length`), 0);
    await page.shot('341-3-unavailable.png');

    // A real sync result arrives with a poll while the counts are unavailable. The web server's clock is used for updated_at.
    await page.ev(`document.querySelector('#grid').scrollTop = 0`);
    const serverNow = await page.ev(`fetch('/chatblast/page-settings/grid?since=2999-01-01%2000:00:00').then(r => r.json()).then(d => d.now)`);
    const later = new Date(new Date(serverNow.replace(' ', 'T') + 'Z').getTime() + 60000).toISOString().slice(0, 19).replace('T', ' ');
    write("UPDATE botcake_psid_import_runs SET status = 'failed', last_error = 'Made-up error', updated_at = ? WHERE page_name = 'Made-up Page 02'", later);
    await page.waitFor(`document.querySelector('[data-chip="failed"]').textContent === 'Last sync failed 1'`, 20000);
    same('a poll updates the sync details, and the count stays unavailable', [await page.ev(OC(2) + '.textContent'), page.counts], ['39 / unavailable', 1]);
    write("UPDATE botcake_psid_import_runs SET updated_at = '2020-01-01 00:00:00' WHERE page_name = 'Made-up Page 02'");

    // Retry with the keyboard: the focus stays on it until the person leaves it.
    await page.ev(`document.querySelector('#sync-all').focus()`);
    await page.tabTo(`document.querySelector('#counts-retry')`);
    await page.key('Enter', 'Enter', 13);
    for (let i = 0; i < 40 && !page.held.length; i++) await sleep(50);
    same('Retry asks once, and says loading', [page.counts, await page.ev(OC(2) + '.textContent'), await page.ev(NOTE)], [2, '39 / loading…', ['Customers: loading…', true]]);
    await page.release();
    await page.waitFor(`${OC(2)}.textContent === '39 / 2'`, 15000);
    same('Retry: the numbers are shown, and the focus is still on Retry', [await page.ev(NOTE), await page.ev(`document.activeElement.id`)], [['Customers: loaded', true], 'counts-retry']);
    await page.key('Tab', 'Tab', 9);
    await page.waitFor(`document.querySelector('#counts-text').textContent === ''`, 3000);
    same('after Tab: the note is gone, and a poll doesn\'t change the number', await page.ev(NOTE), ['', false]);
    await sleep(6000);
    same('a later poll keeps the number', await page.ev(OC(2) + '.textContent'), '39 / 2');
}

async function phone(page) {
    await page.load();
    await page.fail();
    await page.waitFor(`document.querySelector('#counts-text').textContent !== ''`, 5000);
    same('phone, failed: the note and Retry are shown', await page.ev(NOTE), ['Customers: unavailable', true]);
    const box = await page.ev(`(() => { const r = document.querySelector('#counts-retry').getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth && r.width > 0; })()`);
    check('phone, failed: Retry is inside the screen', box);
    await page.ev(`document.querySelector('#counts-retry').scrollIntoView({block: 'center'})`);
    await page.shot('341-4-phone-unavailable.png');
}

async function main() {
    if (existsSync(work)) throw new Error('the work folder is already there: ' + work);
    mkdirSync(join(work, 'tmp'), {recursive: true});
    mkdirSync(join(work, 'sessions'));
    writeFileSync(db, '');
    const env = {...process.env, TEMP: join(work, 'tmp'), TMP: join(work, 'tmp')};
    const seed = spawnSync(PHP, ['-d', 'memory_limit=2G', 'vendor/phpunit/phpunit/phpunit', '--colors=never', '--do-not-cache-result', 'tests/perf/Seed341Test.php'],
        {cwd: root, encoding: 'utf8', env: {...env, DB_CONNECTION: 'sqlite', DB_DATABASE: db.replace(/\\/g, '/')}});
    if (seed.status !== 0) throw new Error('seed: ' + String(seed.stdout).slice(-900));
    started.push(spawn(PHP, ['-S', '127.0.0.1:8341', '-t', 'public', 'tests/perf/serve341.php'], {cwd: root, stdio: 'ignore', env}));
    started.push(spawn(CHROME, ['--headless=new', '--remote-debugging-port=9341', '--user-data-dir=' + join(work, 'chrome'), '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1',
        '--disable-background-networking', '--disable-component-update', '--disable-sync', '--disable-extensions', '--no-first-run', '--no-default-browser-check', '--disable-default-apps', 'about:blank'], {stdio: 'ignore', env}));
    await up(URL);
    const cdp = await Cdp.connect((await (await up('http://127.0.0.1:9341/json/version')).json()).webSocketDebuggerUrl), outside = new Set(), pages = [];
    for (const [part, size, small] of [[held, {width: 1366, height: 900}, false], [failed, {width: 1366, height: 900}, false], [phone, {width: 390, height: 844}, true]]) {
        try {
            const page = await open(cdp, size, outside, small);
            pages.push(page);
            await part(page);
        } catch (e) { check(part.name + ' stopped: ' + (e.stack || e).split('\n').slice(0, 6).join(' | '), false); }
    }
    same('no script error of the page', pages.flatMap(p => p.errors).filter(e => !/tailwind|alpine/i.test(e)), []);
    same('the only failed answers were the made-up 503s', [...new Set(pages.flatMap(p => p.statuses))], ['503 /chatblast/page-settings/customer-counts']);
    check('outside hosts asked for were blocked or answered here: ' + [...outside].join(), true);
    cdp.close();
}

let mine = !existsSync(work);
try { await main(); } catch (e) { check('stopped: ' + (e.stack || e), false); }
stop();
for (let i = 0; mine && i < 20 && existsSync(work); i++) { try { rmSync(work, {recursive: true, force: true}); } catch (e) { await sleep(500); } }
console.log(`${results.filter(Boolean).length} passed, ${results.filter(r => !r).length} failed; temporary folder deleted: ${!existsSync(work)}`);
process.exit(results.includes(false) ? 1 : 0);
