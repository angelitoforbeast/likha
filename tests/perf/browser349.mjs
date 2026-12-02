#!/usr/bin/env node
// Spec 349: a value of several lines on page settings, in the installed Chrome (headless), with real mouse and keyboard input,
// on the made-up pages of Seed348Test.php and serve348.php (?old=1 is the page of 2478e99f, on the same data). Every host
// except 127.0.0.1 is blocked; Tailwind's CDN is answered with the stand-in styles of browser341.mjs.
//   node tests/perf/browser349.mjs --work=new-folder [--shots=folder] [--pages=20]
// It makes its own SQLite file, web server (port 8348), Chrome (port 9349) and profile in that folder, and stops them at the
// end. It deletes nothing: the folder stays.
import {spawn, spawnSync} from 'node:child_process';
import {existsSync, mkdirSync, readFileSync, writeFileSync} from 'node:fs';
import {DatabaseSync} from 'node:sqlite';
import {join, dirname} from 'node:path';
import {fileURLToPath} from 'node:url';
import {Cdp, Page, sleep} from './cdp.mjs';

const here = dirname(fileURLToPath(import.meta.url)), root = join(here, '..', '..');
const arg = (name, other = '') => (process.argv.find(a => a.startsWith('--' + name + '=')) || '').slice(name.length + 3) || other;
const work = arg('work'), shots = arg('shots'), pages = Number(arg('pages', '20'));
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
const breaks = s => (String(s).match(/\n/g) || []).length;

const pk = n => 'made-up page ' + String(n).padStart(3, '0');
const TR = n => `document.querySelector('#grid-table tr[data-pk="${pk(n)}"]')`;
const DETAIL = n => `document.querySelector('#grid-table tr[data-detail="${pk(n)}"]')`;
const CELL = (n, key) => `document.querySelector('.cell[data-pk="${pk(n)}"][data-key="${key}"]')`;
const LOADED = n => `${DETAIL(n)} && ![...${DETAIL(n)}.querySelectorAll('.cell')].some(c => c.textContent.startsWith('loading…'))`;
const saved = (n, key) => { const d = new DatabaseSync(db, {readOnly: true}); try { return d.prepare('SELECT value FROM page_settings WHERE LOWER(page_name) = ? AND provider || \'.\' || "key" = ? AND active = 1').get(pk(n), key)?.value; } finally { d.close(); } };

async function open(cdp, size, outside) {
    const page = await Page.open(cdp, size);
    Object.assign(page, {saves: [], statuses: []});
    await page.send('Fetch.enable', {patterns: [{urlPattern: '*'}]});
    await page.send('Network.enable');
    const js = 'document.head.prepend(Object.assign(document.createElement("style"), {textContent: ' + JSON.stringify(CSS) + '}));';
    cdp.on(m => {
        if (m.sessionId !== page.sid) return;
        if (m.method === 'Network.responseReceived' && m.params.response.status >= 400) page.statuses.push(m.params.response.status + ' ' + m.params.response.url.replace(BASE, '').split('?')[0]);
        if (m.method !== 'Fetch.requestPaused') return;
        const {requestId, request} = m.params;
        if (request.url === URL + '/cell' && request.method === 'POST') page.saves.push(JSON.parse(request.postData));
        if (request.url.startsWith(BASE + '/') || request.url.startsWith('data:')) return void page.send('Fetch.continueRequest', {requestId}).catch(() => {});
        outside.add(new globalThis.URL(request.url).host);
        if (request.url.startsWith('https://cdn.tailwindcss.com')) page.send('Fetch.fulfillRequest', {requestId, responseCode: 200,
            responseHeaders: [{name: 'Content-Type', value: 'application/javascript'}], body: Buffer.from(js).toString('base64')}).catch(() => {});
        else page.send('Fetch.failRequest', {requestId, errorReason: 'BlockedByClient'}).catch(() => {});
    });
    Object.assign(page, {
        async load(url = URL) {
            page.saves = [];
            await page.goto(url);
            await page.waitFor(TR(1));
        },
        async click(expr) {
            const p = await page.ev(`(() => { const e = ${expr}; if (!e) throw new Error('not found'); const r = e.getBoundingClientRect(); return {x: r.left + Math.min(r.width / 2, 20), y: r.top + Math.min(r.height / 2, 8)}; })()`);
            for (const type of ['mousePressed', 'mouseReleased']) await page.send('Input.dispatchMouseEvent', {type, x: p.x, y: p.y, button: 'left', buttons: type === 'mousePressed' ? 1 : 0, clickCount: 1});
            await sleep(60);
        },
        // modifiers: 2 = Ctrl, 8 = Shift. Enter types '\r', as a real key does.
        async key(key, code, vk, modifiers = 0) {
            for (const type of ['keyDown', 'keyUp']) await page.send('Input.dispatchKeyEvent', {type, key, code, modifiers, windowsVirtualKeyCode: vk, ...(key === 'Enter' && type === 'keyDown' ? {text: '\r'} : {})});
            await sleep(60);
        },
        text: value => page.send('Input.insertText', {text: value}),
        show: expr => page.ev(`(() => { const e = ${expr}; e.scrollIntoView({block: 'start'}); document.querySelector('#grid').scrollTop -= 60; })()`),
        toggle: n => page.ev(`${TR(n)}.querySelector('.toggle').click()`),
        async shot(name) {
            if (!shots) return;
            const {data} = await page.send('Page.captureScreenshot', {format: 'png'});
            writeFileSync(join(shots, name), Buffer.from(data, 'base64'));
        },
    });
    return page;
}

/** Clicked and left unchanged with Enter: the old page (2478e99f) and this one. */
async function unchanged(page) {
    for (const [which, url, n] of [['old', OLD, 11], ['new', URL, 12]]) {
        await page.load(url);
        await page.toggle(n);
        await page.waitFor(LOADED(n));
        const was = saved(n, 'chatbot.prompt_1');
        await page.show(CELL(n, 'chatbot.prompt_1'));
        await page.click(CELL(n, 'chatbot.prompt_1'));
        const editor = await page.ev('({tag: document.activeElement.tagName, value: document.activeElement.value})');
        await page.key('Enter', 'Enter', 13);
        await sleep(2500);
        const now = saved(n, 'chatbot.prompt_1');
        note(`${which} page: ${editor.tag}, a value with ${breaks(was)} line breaks, ${breaks(editor.value)} in the editor; left with Enter: ${page.saves.length} save(s); ${breaks(now)} line breaks saved now`);
        if (which === 'old') check('old page: Enter on the unchanged value flattens it (the bug)', page.saves.length === 1 && breaks(now) === 0 && breaks(was) > 0);
        else same('new page: a textarea with every line; Enter sends nothing and the value stays', [editor.tag, editor.value === was.replace(/\r\n?/g, '\n'), page.saves.length, now === was], ['TEXTAREA', true, 0, true]);
    }
    // Every other way to leave, on the new page: click away, Tab, Escape, and the typing pause.
    for (const [how, leave] of [
        ['click away', () => page.click(`document.querySelector('h2')`)],
        ['Tab', () => page.key('Tab', 'Tab', 9)],
        ['Escape', () => page.key('Escape', 'Escape', 27)],
        ['the pause', () => sleep(3000)],
    ]) {
        await page.click(CELL(12, 'chatbot.prompt_2'));
        await leave();
        await sleep(2500);
        if (how === 'the pause') await page.key('Escape', 'Escape', 27);
        same(`new page: left with ${how}: nothing sent`, page.saves.length, 0);
    }
}

/** Shift+Enter adds a line, Enter saves every line; the editor of a one-line value is one line tall. */
async function edit(page) {
    const n = 13, key = 'chatbot.prompt_1';
    await page.load(URL);
    await page.toggle(n);
    await page.waitFor(LOADED(n));
    const was = saved(n, key);
    await page.show(CELL(n, key));
    await page.click(CELL(n, key));
    await page.key('End', 'End', 35, 2); // Ctrl+End: the end of the text
    await page.key('Enter', 'Enter', 13, 8); // Shift+Enter
    const after = await page.ev('({tag: document.activeElement.tagName, value: document.activeElement.value, h: document.activeElement.offsetHeight})');
    await page.text('Added on a new line');
    const fits = await page.ev('(e => [e.scrollHeight, e.clientHeight])(document.activeElement)');
    check(`the grown editor shows every line without its own scroll (${fits[0]} px of text, ${fits[1]} px inside)`, fits[0] <= fits[1], fits);
    await page.shot('349-1-editor-open.png');
    same('Shift+Enter adds a line break and sends nothing', [after.tag, after.value === was.replace(/\r\n?/g, '\n') + '\n', page.saves.length], ['TEXTAREA', true, 0]);
    await page.key('Enter', 'Enter', 13);
    await sleep(2500);
    const now = saved(n, key), want = was.replace(/\r\n?/g, '\n').trim() + '\nAdded on a new line';
    same('Enter saves once, with every line kept', [page.saves.length, page.saves[0]?.value === want, now === want, breaks(now), breaks(was) + 1], [1, true, true, breaks(want), breaks(want)]);
    note(`the editor was ${after.h} px tall for a text of ${breaks(was) + 2} lines, whose long lines wrap`);

    // A one-line value: one line tall, and it grows with Shift+Enter.
    await page.ev(`${CELL(n, 'botcake.test_psid')}.scrollIntoView({block: 'center'})`);
    await page.click(CELL(n, 'botcake.test_psid'));
    const one = await page.ev('({tag: document.activeElement.tagName, h: document.activeElement.offsetHeight, font: parseFloat(getComputedStyle(document.activeElement).fontSize), rows: document.activeElement.rows})');
    await page.shot('349-2-one-line-editor.png');
    await page.key('Enter', 'Enter', 13, 8);
    const two = await page.ev('document.activeElement.offsetHeight');
    await page.key('Escape', 'Escape', 27);
    check(`a one-line value: a textarea one line tall (${one.h} px, font ${one.font} px), taller after Shift+Enter (${two} px)`, one.tag === 'TEXTAREA' && one.rows === 1 && one.h < one.font * 2.2 && two > one.h, {one, two});
    same('Escape after Shift+Enter sends nothing', page.saves.length, 1);
}

async function main() {
    mkdirSync(join(work, 'tmp'), {recursive: true});
    mkdirSync(join(work, 'sessions'));
    if (shots) mkdirSync(shots, {recursive: true});
    writeFileSync(db, '');
    const env = {...process.env, TEMP: join(work, 'tmp'), TMP: join(work, 'tmp'), WORK348: work.replace(/\\/g, '/'), PAGES348: String(pages), SCALE348: '0.2', REUSE348: '0.12'};
    const seed = spawnSync(PHP, ['-d', 'memory_limit=3G', 'vendor/phpunit/phpunit/phpunit', '--colors=never', '--do-not-cache-result', 'tests/perf/Seed348Test.php'],
        {cwd: root, encoding: 'utf8', env: {...env, DB_CONNECTION: 'sqlite', DB_DATABASE: db.replace(/\\/g, '/')}});
    if (seed.status !== 0) throw new Error('seed: ' + String(seed.stdout).slice(-900));
    started.push(spawn(PHP, ['-d', 'memory_limit=1G', '-S', '127.0.0.1:8348', '-t', 'public', 'tests/perf/serve348.php'], {cwd: root, stdio: 'ignore', env}));
    started.push(spawn(CHROME, ['--headless=new', '--remote-debugging-port=9349', '--user-data-dir=' + join(work, 'chrome'), '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1',
        '--disable-background-networking', '--disable-component-update', '--disable-sync', '--disable-extensions', '--no-first-run', '--no-default-browser-check', '--disable-default-apps', 'about:blank'], {stdio: 'ignore', env}));
    await up(URL);
    const cdp = await Cdp.connect((await (await up('http://127.0.0.1:9349/json/version')).json()).webSocketDebuggerUrl), outside = new Set(), opened = [];
    for (const part of [unchanged, edit]) {
        try {
            const page = await open(cdp, {width: 1366, height: 900}, outside);
            opened.push(page);
            await part(page);
        } catch (e) { check(part.name + ' stopped: ' + (e.stack || e).split('\n').slice(0, 5).join(' | '), false); }
    }
    same('no script error of the page', opened.flatMap(p => p.errors).filter(e => !/tailwind|alpine/i.test(e)), []);
    same('no failed answer', [...new Set(opened.flatMap(p => p.statuses))], []);
    note('outside hosts asked for, all blocked or answered here: ' + [...outside].join());
    cdp.close();
}

try { await main(); } catch (e) { check('stopped: ' + (e.stack || e), false); }
stop();
console.log(`${results.filter(Boolean).length} passed, ${results.filter(r => !r).length} failed; the work folder stays: ${work}`);
process.exit(results.includes(false) ? 1 : 0);
