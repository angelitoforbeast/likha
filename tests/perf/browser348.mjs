#!/usr/bin/env node
// Spec 348: page settings with and without the chatbot values in its first HTML, in the installed Chrome (headless), with real
// mouse and keyboard input, on the made-up pages of Seed348Test.php and serve348.php (?old=1 is the old page, on the same
// data). Every host except 127.0.0.1 is blocked. The stand-in for Tailwind is the one of browser341.mjs: colors, spacing and
// fonts are only close.
//   node tests/perf/browser348.mjs --work=new-folder [--shots=folder] [--pages=106] [--scale=1.34] [--reuse=0.12] [--only=times,look]
// It makes its own SQLite file, web server (port 8348), Chrome (port 9348) and profile in that folder, and stops them at the
// end. It deletes nothing: the folder stays.
import {spawn, spawnSync} from 'node:child_process';
import {existsSync, mkdirSync, readFileSync, writeFileSync} from 'node:fs';
import {DatabaseSync} from 'node:sqlite';
import {join, dirname} from 'node:path';
import {fileURLToPath} from 'node:url';
import {Cdp, Page, sleep} from './cdp.mjs';

const here = dirname(fileURLToPath(import.meta.url)), root = join(here, '..', '..');
const arg = (name, other = '') => (process.argv.find(a => a.startsWith('--' + name + '=')) || '').slice(name.length + 3) || other;
const work = arg('work'), shots = arg('shots'), pages = Number(arg('pages', '106')), only = arg('only');
if (!work || existsSync(work)) throw new Error('--work must be a new folder');
const db = join(work, 'db.sqlite');
const PHP = process.env.PHP || 'C:/Users/Forbeast/.config/herd/bin/php84/php.exe';
const CHROME = process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const BASE = 'http://127.0.0.1:8348', URL = BASE + '/chatblast/page-settings', OLD = URL + '?old=1';
const CSS = readFileSync(join(here, 'browser341.mjs'), 'utf8').match(/const CSS = `([\s\S]*?)`;/)[1].replaceAll('\\\\', '\\');
const started = [];
const stop = () => { for (const p of started.splice(0)) spawnSync('taskkill', ['/pid', String(p.pid), '/T', '/F'], {stdio: 'ignore'}); };
process.on('exit', stop);
const up = async url => { for (let i = 0; i < 120; i++) { try { const r = await fetch(url); if (r.ok) return r; } catch (e) { /* not yet */ } await sleep(250); } throw new Error('not up: ' + url); };

const results = [];
const check = (name, ok, detail = '') => { results.push(!!ok); console.log((ok ? 'ok   ' : 'FAIL ') + name + (ok || detail === '' ? '' : ': ' + JSON.stringify(detail).slice(0, 700))); };
const same = (name, got, want) => check(name, JSON.stringify(got) === JSON.stringify(want), {got, want});
const note = text => console.log('     ' + text);
/** The average first, then the max. */
const ms = list => `average ${(list.reduce((a, b) => a + b, 0) / list.length).toFixed(0)} ms, max ${Math.max(...list).toFixed(0)} ms (n=${list.length})`;

const pk = n => 'made-up page ' + String(n).padStart(3, '0');
const TR = n => `document.querySelector('#grid-table tr[data-pk="${pk(n)}"]')`;
const DETAIL = n => `document.querySelector('#grid-table tr[data-detail="${pk(n)}"]')`;
const CELL = (n, key) => `document.querySelector('.cell[data-pk="${pk(n)}"][data-key="${key}"]')`;
const TEXT = (n, key) => CELL(n, key) + `.querySelector('span').textContent`;
const LOADED = n => `${DETAIL(n)} && ![...${DETAIL(n)}.querySelectorAll('.cell')].some(c => c.textContent.startsWith('loading…'))`;
/** Every text and box of the table. */
const LOOK = `[...document.querySelectorAll('#grid-table tr, #grid-table td, #grid-table .cell')].map(e => { const r = e.getBoundingClientRect(); return [e.tagName, e.dataset.key || '', Math.round(r.x), Math.round(r.y), Math.round(r.width), Math.round(r.height), e.tagName === 'TR' ? '' : e.innerText, e.title].join('|'); })`;
const saved = (n, key) => { const d = new DatabaseSync(db, {readOnly: true}); try { return d.prepare('SELECT value FROM page_settings WHERE LOWER(page_name) = ? AND provider || \'.\' || "key" = ? AND active = 1').get(pk(n), key)?.value; } finally { d.close(); } };

/** A page whose values requests wait in page.held while page.hold is true. */
async function open(cdp, size, outside, phone = false) {
    const page = await Page.open(cdp, size);
    if (phone) await page.send('Emulation.setDeviceMetricsOverride', {...size, deviceScaleFactor: 1, mobile: true});
    Object.assign(page, {held: [], hold: false, asked: 0, saves: [], statuses: []});
    await page.send('Fetch.enable', {patterns: [{urlPattern: '*'}]});
    await page.send('Network.enable');
    const js = 'document.head.prepend(Object.assign(document.createElement("style"), {textContent: ' + JSON.stringify(CSS) + '}));';
    cdp.on(m => {
        if (m.sessionId !== page.sid) return;
        if (m.method === 'Network.responseReceived' && m.params.response.status >= 400) page.statuses.push(m.params.response.status + ' ' + m.params.response.url.replace(BASE, '').split('?')[0]);
        if (m.method !== 'Fetch.requestPaused') return;
        const {requestId, request} = m.params;
        if (request.url.startsWith(URL + '/values?')) { page.asked++; if (page.hold) { page.held.push(requestId); return; } }
        if (request.url === URL + '/cell' && request.method === 'POST') page.saves.push(JSON.parse(request.postData));
        if (request.url.startsWith(BASE + '/') || request.url.startsWith('data:')) return void page.send('Fetch.continueRequest', {requestId}).catch(() => {});
        outside.add(new globalThis.URL(request.url).host);
        if (request.url.startsWith('https://cdn.tailwindcss.com')) page.send('Fetch.fulfillRequest', {requestId, responseCode: 200,
            responseHeaders: [{name: 'Content-Type', value: 'application/javascript'}], body: Buffer.from(js).toString('base64')}).catch(() => {});
        else page.send('Fetch.failRequest', {requestId, errorReason: 'BlockedByClient'}).catch(() => {});
    });
    Object.assign(page, {
        async load(url = URL) {
            Object.assign(page, {held: [], asked: 0, saves: []});
            await page.goto(url);
            await page.waitFor(TR(1));
            await page.waitFor(`!/loading/.test(${TR(1)}.querySelector('[data-info="oc"]').textContent)`); // the customer counts
        },
        async waitHeld(n = 1) { for (let i = 0; i < 100 && page.held.length < n; i++) await sleep(50); return page.held.length; },
        release: () => page.send('Fetch.continueRequest', {requestId: page.held.shift()}),
        fail: code => page.send('Fetch.fulfillRequest', {requestId: page.held.shift(), responseCode: code, responseHeaders: [{name: 'Content-Type', value: 'application/json'}], body: Buffer.from('{"message":"Server Error"}').toString('base64')}),
        async click(expr) {
            const p = await page.ev(`(() => { const e = ${expr}; if (!e) throw new Error('not found'); const r = e.getBoundingClientRect(); return {x: r.left + Math.min(r.width / 2, 20), y: r.top + Math.min(r.height / 2, 8)}; })()`);
            for (const type of ['mousePressed', 'mouseReleased']) await page.send('Input.dispatchMouseEvent', {type, x: p.x, y: p.y, button: 'left', buttons: type === 'mousePressed' ? 1 : 0, clickCount: 1});
            await sleep(60);
        },
        async key(key, code, vk, modifiers = 0) {
            for (const type of ['keyDown', 'keyUp']) await page.send('Input.dispatchKeyEvent', {type, key, code, modifiers, windowsVirtualKeyCode: vk, ...(key === 'Enter' && type === 'keyDown' ? {text: '\r'} : {})});
            await sleep(60);
        },
        text: value => page.send('Input.insertText', {text: value}),
        /** In the middle, or with its top near the top of the table when it's tall. */
        show: expr => page.ev(`(() => { const e = ${expr}, tall = e.offsetHeight > 150; e.scrollIntoView({block: tall ? 'start' : 'center'}); if (tall) document.querySelector('#grid').scrollTop -= 60; })()`),
        toggle: n => page.ev(`${TR(n)}.querySelector('.toggle').click()`),
        async shot(name) {
            if (!shots) return;
            const {data} = await page.send('Page.captureScreenshot', {format: 'png'});
            writeFileSync(join(shots, name), Buffer.from(data, 'base64'));
        },
    });
    return page;
}

/** How long the page and a row take to open: the old and the new page take turns. */
async function times(page) {
    const t = {old: [], new: []}, row = {old: [], new: []}, req = [], bytes = {}, answers = [];
    for (let i = 0; i <= 5; i++) for (const which of i % 2 ? ['new', 'old'] : ['old', 'new']) {
        await page.load(which === 'old' ? OLD : URL);
        const nav = await page.ev(`(() => { const n = performance.getEntriesByType('navigation')[0]; return {first: n.responseStart, html: n.responseEnd, ready: n.domContentLoadedEventEnd, size: n.decodedBodySize, long: Math.max(0, ...__perf.lt.map(x => x[1]))}; })()`);
        bytes[which] = nav.size;
        if (i) t[which].push(nav); // the first round isn't counted
        for (let n = 1 + i * 3; n < 4 + i * 3; n++) {
            const r = await page.ev(`new Promise((ok, fail) => {
                const done = () => { const c = ${CELL(n, 'chatbot.prompt_1')}; return c && !c.textContent.startsWith('loading…') && c.textContent.length > 100; };
                const from = performance.now(), b = ${TR(n)}.querySelector('.toggle');
                const end = () => requestAnimationFrame(() => setTimeout(() => ok({ms: performance.now() - from, r: performance.getEntriesByType('resource').filter(e => e.name.includes('/values?')).slice(-1).map(e => [e.duration, e.decodedBodySize])[0]}), 0));
                new MutationObserver((l, o) => { if (done()) { o.disconnect(); end(); } }).observe(document.querySelector('#grid-table'), {childList: true, subtree: true, characterData: true});
                b.click();
                setTimeout(() => fail(new Error('the text never came')), 30000);
            })`);
            if (!i) continue;
            row[which].push(r.ms);
            if (which === 'new') { req.push(r.r[0]); answers.push(r.r[1]); }
        }
    }
    for (const which of ['old', 'new']) {
        note(`${which} page, HTML ${(bytes[which] / 1e6).toFixed(3)} MB (not compressed): first byte ${ms(t[which].map(x => x.first))}; HTML complete ${ms(t[which].map(x => x.html))}; ready ${ms(t[which].map(x => x.ready))}; longest task ${ms(t[which].map(x => x.long))}`);
        note(`${which} page, from opening a row until its text is drawn: ${ms(row[which])}`);
    }
    note(`its request alone: ${ms(req)}; answer average ${Math.round(answers.reduce((a, b) => a + b, 0) / answers.length)} bytes, max ${Math.max(...answers)}`);
    check('times: the new HTML is under a fifth of the old one, and every row got its text', bytes.new < bytes.old / 5 && row.new.length === 15 && row.old.length === 15, bytes);
}

/** The same texts and boxes on both pages: closed, and with open rows. */
async function look(page) {
    const seen = {};
    for (const [which, url] of [['old', OLD], ['new', URL]]) {
        await page.load(url);
        const closed = await page.ev(LOOK);
        for (const n of [2, 5]) await page.toggle(n);
        await page.waitFor(`${LOADED(2)} && ${LOADED(5)}`);
        await page.ev(`document.querySelector('#grid').scrollTop = 0`);
        seen[which] = {closed, open: await page.ev(LOOK), top: await page.ev(`document.querySelector('#grid').scrollHeight`), over: await page.ev(`document.documentElement.scrollWidth > innerWidth || document.querySelector('#grid').scrollWidth > document.querySelector('#grid').clientWidth`)};
    }
    for (const what of ['closed', 'open']) {
        const a = seen.old[what], b = seen.new[what], at = a.findIndex((x, i) => x !== b[i]);
        check(`the same ${a.length} texts, hover texts, positions and sizes: ${what}`, a.length === b.length && at < 0 && a.length > 300, at < 0 ? [a.length, b.length] : [a[at].slice(0, 200), (b[at] || '').slice(0, 200)]);
    }
    same('the same height, and no new sideways scrolling', [seen.new.top, seen.new.over], [seen.old.top, seen.old.over]);
}

/** Loading: what it looks like, what can't be done, and what an answer leaves alone. */
async function loading(page) {
    page.hold = true;
    await page.load();
    same('nothing is asked for before a row is open', page.asked, 0);
    await page.show(TR(3));
    await page.click(TR(3) + `.querySelector('.toggle')`);
    same('opening a row asks once', [await page.waitHeld(), page.asked], [1, 1]);
    const texts = await page.ev(`[...new Set([...${DETAIL(3)}.querySelectorAll('.cell[data-key^="chatbot."]')].map(c => c.querySelector('span').textContent))]`);
    same('every chatbot value says loading, none is blank or "+ set"', texts, ['loading…']);
    await page.show(CELL(3, 'chatbot.prompt_1'));
    await page.shot('348-1-loading.png');
    await page.click(CELL(3, 'chatbot.prompt_1'));
    await page.text('typed into a value that is not loaded');
    await page.key('Enter', 'Enter', 13);
    await page.ev(`${CELL(3, 'chatbot.prompt_1')}.focus()`);
    for (const [k, c, vk] of [['Enter', 'Enter', 13], ['F2', 'F2', 113]]) await page.key(k, c, vk);
    await page.text('typed again');
    await sleep(2500);
    same('a click, Enter, F2 and typing open nothing and save nothing', [await page.ev(`document.querySelectorAll('#grid-table .cell input').length`), await page.ev(TEXT(3, 'chatbot.prompt_1')), page.saves], [0, 'loading…', []]);

    // Someone types in a cell far below, in a filtered table. The answer makes the open row above it much taller.
    await page.ev(`document.querySelector('[data-chip="orders"]').click()`);
    const cell = CELL(8, 'botcake.test_psid');
    await page.show(cell);
    await sleep(300);
    await page.click(cell);
    await page.text('98765');
    await page.key('ArrowLeft', 'ArrowLeft', 37);
    await page.key('ArrowLeft', 'ArrowLeft', 37);
    await page.ev('window.__input = document.activeElement');
    const STATE = `(() => { const a = document.activeElement; return {same: a === window.__input, tag: a.tagName, value: a.value, caret: a.selectionStart, y: Math.round(a.getBoundingClientRect().top), chip: document.querySelector('[data-chip="orders"]').getAttribute('aria-pressed')}; })()`;
    const before = await page.ev(STATE), height = await page.ev(`${DETAIL(3)}.offsetHeight`);
    const wide = await page.ev(`document.querySelector('#grid').scrollTop`);
    const text = await (await fetch(URL + '/values?page_name=' + encodeURIComponent(pk(3)))).text(); // asked for first: the edit saves by itself after 1.5 s
    await page.send('Fetch.fulfillRequest', {requestId: page.held.shift(), responseCode: 200, responseHeaders: [{name: 'Content-Type', value: 'application/json'}], body: Buffer.from(text).toString('base64')});
    await page.waitFor(LOADED(3), 10000);
    await page.ev('new Promise(ok => requestAnimationFrame(() => setTimeout(ok, 50)))');
    const after = await page.ev(STATE);
    check('typing: the row above was loading and grew, in a scrolled and filtered table', ['INPUT', 'TEXTAREA'].includes(before.tag) && /* spec 349: a textarea */ before.value.endsWith('98765') && before.caret === before.value.length - 2 && before.chip === 'true' && wide > 0 && await page.ev(`${DETAIL(3)}.offsetHeight`) > height + 300, [before, wide, height]);
    same('the answer keeps the same input, its text, cursor, place on the screen and the filter', after, before);
    await page.shot('348-2-loaded-while-typing.png');
    await page.key('Escape', 'Escape', 27);

    // The value is whole, and an edit saves the whole text.
    const full = saved(3, 'chatbot.seq_img_1');
    await page.show(CELL(3, 'chatbot.seq_img_1'));
    await page.click(CELL(3, 'chatbot.seq_img_1'));
    const starts = await page.ev('document.activeElement.value');
    await page.key('End', 'End', 35);
    await page.text('?more=1');
    await page.key('Enter', 'Enter', 13);
    for (let i = 0; i < 40 && saved(3, 'chatbot.seq_img_1') === full; i++) await sleep(250);
    same('the editor has the whole value, and the edit saves the whole text', [starts, saved(3, 'chatbot.seq_img_1')], [full, full + '?more=1']);
    page.hold = false;
}

/** A row that's on the screen, or above it, gets its values while someone types below it: the input must not move. */
async function still(page) {
    for (const where of ['on the screen, above the input', 'above the screen']) {
        page.hold = true;
        await page.load();
        await page.toggle(3);
        await page.waitHeld();
        const cell = CELL(where.startsWith('on') ? 4 : 9, 'botcake.test_psid');
        if (where.startsWith('on')) await page.ev(`document.querySelector('#grid').scrollTop += ${DETAIL(3)}.getBoundingClientRect().bottom - document.querySelector('#grid').getBoundingClientRect().top - 120`);
        else await page.show(cell);
        await sleep(300);
        await page.click(cell);
        const AT = `(() => { const a = document.activeElement, g = document.querySelector('#grid').getBoundingClientRect(), d = ${DETAIL(3)}.getBoundingClientRect(); return {tag: a.tagName, y: Math.round(a.getBoundingClientRect().top), inside: a.getBoundingClientRect().top >= g.top && a.getBoundingClientRect().bottom <= g.bottom, rowOnScreen: d.bottom > g.top, height: Math.round(d.height)}; })()`;
        const before = await page.ev(AT);
        await page.release();
        await page.waitFor(LOADED(3), 10000);
        for (let i = 0; i < 3; i++) await page.ev('new Promise(ok => requestAnimationFrame(() => setTimeout(ok, 100)))'); // Chrome may also adjust the scroll by itself, later
        const after = await page.ev(AT);
        check(`the input stays in the same place (${where}); the row grew by ${after.height - before.height} px`, ['INPUT', 'TEXTAREA'].includes(before.tag) && /* spec 349: a textarea */ before.inside && before.rowOnScreen === where.startsWith('on')
            && after.height > before.height + 300 && Math.abs(after.y - before.y) <= 1 && after.inside, {before, after});
        await page.key('Escape', 'Escape', 27);
        page.hold = false;
    }
}

async function failed(page) {
    page.hold = true;
    await page.load();
    await page.toggle(4);
    await page.waitHeld();
    await page.fail(500);
    await page.waitFor(`${DETAIL(4)}.querySelector('[data-values] button').offsetParent !== null`, 5000);
    await page.show(`${DETAIL(4)}.querySelector('[data-values]')`);
    same('failed: every chatbot value says couldn\'t load, with one Retry', [await page.ev(`[...new Set([...${DETAIL(4)}.querySelectorAll('.cell[data-key^="chatbot."]')].map(c => c.querySelector('span').textContent))]`),
        await page.ev(`${DETAIL(4)}.querySelector('[data-values] span').textContent`), await page.ev(`document.querySelectorAll('[data-values] button').length`)], [['couldn\'t load'], 'Chatbot values: couldn\'t load (HTTP 500)', 1]);
    check('failed: Retry is inside the screen', await page.ev(`(() => { const r = ${DETAIL(4)}.querySelector('[data-values] button').getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth && r.width > 0; })()`));
    await page.click(CELL(4, 'chatbot.prompt_1'));
    same('failed: a click opens nothing', await page.ev(`document.querySelectorAll('#grid-table .cell input').length`), 0);
    await page.shot(page.phone ? '348-4-phone-failed.png' : '348-3-failed.png');
    if (page.phone) return;
    await page.ev(`${CELL(4, 'botcake.template.shipping')}.focus()`);
    let tabs = 0;
    while (tabs < 60 && !await page.ev(`document.activeElement === ${DETAIL(4)}.querySelector('[data-values] button')`)) { await page.key('Tab', 'Tab', 9); tabs++; }
    await page.key('Enter', 'Enter', 13);
    same('Retry with the keyboard asks again', [await page.waitHeld(), await page.ev(TEXT(4, 'chatbot.prompt_1'))], [1, 'loading…']);
    await page.release();
    await page.waitFor(LOADED(4), 10000);
    same('the text is the saved one, and Retry keeps the focus until it\'s left', [await page.ev(TEXT(4, 'chatbot.prompt_1')), await page.ev('document.activeElement.textContent')], [saved(4, 'chatbot.prompt_1'), 'Retry']);
    await page.key('Tab', 'Tab', 9);
    await page.waitFor(`!${DETAIL(4)}.querySelector('[data-values]')`, 3000);
    check('then the note is gone', true);
    page.hold = false;
}

/** A question about the old page, not a check of this change: what does clicking a value of several lines, then leaving, do? */
async function lines(page) {
    for (const [which, url, n] of [['old', OLD, 11], ['new', URL, 12]]) {
        await page.load(url);
        await page.toggle(n);
        await page.waitFor(LOADED(n));
        const was = saved(n, 'chatbot.prompt_1');
        await page.show(CELL(n, 'chatbot.prompt_1'));
        await page.click(CELL(n, 'chatbot.prompt_1'));
        const inEditor = await page.ev('document.activeElement.value');
        await page.key('Enter', 'Enter', 13);
        await sleep(2500);
        const now = saved(n, 'chatbot.prompt_1');
        note(`${which} page: a value with ${(was.match(/\n/g) || []).length} line breaks, clicked and left unchanged with Enter: ${page.saves.length} save(s) sent; line breaks in the editor ${(inEditor.match(/\n/g) || []).length}, saved now ${(now.match(/\n/g) || []).length}; the rest of the text is ${now.replaceAll('\n', '') === was.replaceAll('\n', '') ? 'the same' : 'different'}`);
    }
}

async function main() {
    mkdirSync(join(work, 'tmp'), {recursive: true});
    mkdirSync(join(work, 'sessions'));
    writeFileSync(db, '');
    const env = {...process.env, TEMP: join(work, 'tmp'), TMP: join(work, 'tmp'), WORK348: work.replace(/\\/g, '/'), PAGES348: String(pages), SCALE348: arg('scale', '1.34'), REUSE348: arg('reuse', '0.12')};
    const seed = spawnSync(PHP, ['-d', 'memory_limit=3G', 'vendor/phpunit/phpunit/phpunit', '--colors=never', '--do-not-cache-result', 'tests/perf/Seed348Test.php'],
        {cwd: root, encoding: 'utf8', env: {...env, DB_CONNECTION: 'sqlite', DB_DATABASE: db.replace(/\\/g, '/')}});
    if (seed.status !== 0) throw new Error('seed: ' + String(seed.stdout).slice(-900));
    started.push(spawn(PHP, ['-d', 'memory_limit=1G', '-S', '127.0.0.1:8348', '-t', 'public', 'tests/perf/serve348.php'], {cwd: root, stdio: 'ignore', env}));
    started.push(spawn(CHROME, ['--headless=new', '--remote-debugging-port=9348', '--user-data-dir=' + join(work, 'chrome'), '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1',
        '--disable-background-networking', '--disable-component-update', '--disable-sync', '--disable-extensions', '--no-first-run', '--no-default-browser-check', '--disable-default-apps', 'about:blank'], {stdio: 'ignore', env}));
    await up(URL);
    const cdp = await Cdp.connect((await (await up('http://127.0.0.1:9348/json/version')).json()).webSocketDebuggerUrl), outside = new Set(), opened = [];
    const desk = {width: 1366, height: 900}, tall = {width: 1366, height: 900};
    for (const [part, size, small] of [[times, desk, false], [look, tall, false], [loading, desk, false], [still, desk, false], [failed, desk, false], [failed, {width: 390, height: 844}, true], [lines, desk, false]]) {
        if (only && !only.split(',').includes(part.name)) continue;
        try {
            const page = await open(cdp, size, outside, small);
            page.phone = small;
            opened.push(page);
            await part(page);
        } catch (e) { check(part.name + ' stopped: ' + (e.stack || e).split('\n').slice(0, 5).join(' | '), false); }
    }
    same('no script error of the page', opened.flatMap(p => p.errors).filter(e => !/tailwind|alpine/i.test(e)), []);
    if (!only) same('the only failed answers were the made-up 500s', [...new Set(opened.flatMap(p => p.statuses))], ['500 /chatblast/page-settings/values']);
    note('outside hosts asked for, all blocked or answered here: ' + [...outside].join());
    cdp.close();
}

try { await main(); } catch (e) { check('stopped: ' + (e.stack || e), false); }
stop();
console.log(`${results.filter(Boolean).length} passed, ${results.filter(r => !r).length} failed; the work folder stays: ${work}`);
process.exit(results.includes(false) ? 1 : 0);
