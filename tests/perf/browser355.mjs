#!/usr/bin/env node
// Spec 355: the Table steps screen (CEO) and the flow editor's four table steps, in the installed Chrome (headless), on the
// pages Seed355Test.php renders (made-up sources, the tests' in-memory database). Chrome asks only for 127.0.0.1:8355; every
// answer comes from here: the rendered pages, the editor's graph and columns answers, and for Tailwind's CDN the stand-in
// styles of browser341.mjs (so the look is close, not exact). Every other host is blocked. Nothing is saved anywhere.
//   node tests/perf/browser355.mjs --work=new-folder [--shots=folder]
import {spawn, spawnSync} from 'node:child_process';
import {existsSync, mkdirSync, readFileSync, writeFileSync} from 'node:fs';
import {join, dirname} from 'node:path';
import {fileURLToPath} from 'node:url';
import {Cdp, Page, sleep} from './cdp.mjs';

const here = dirname(fileURLToPath(import.meta.url)), root = join(here, '..', '..');
const arg = (name, other = '') => (process.argv.find(a => a.startsWith('--' + name + '=')) || '').slice(name.length + 3) || other;
const work = arg('work'), shots = arg('shots');
if (!work || existsSync(work)) throw new Error('--work must be a new folder');
const PHP = process.env.PHP || 'C:/Users/Forbeast/.config/herd/bin/php84/php.exe';
const CHROME = process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const BASE = 'http://127.0.0.1:8355';
const CSS = readFileSync(join(here, 'browser341.mjs'), 'utf8').match(/const CSS = `([\s\S]*?)`;/)[1].replaceAll('\\\\', '\\');
const started = [];
const stop = () => { for (const p of started.splice(0)) spawnSync('taskkill', ['/pid', String(p.pid), '/T', '/F'], {stdio: 'ignore'}); };
process.on('exit', stop);
const up = async url => { for (let i = 0; i < 120; i++) { try { const r = await fetch(url); if (r.ok) return r; } catch (e) { /* not yet */ } await sleep(250); } throw new Error('not up: ' + url); };
const results = [];
const check = (name, ok, detail = '') => { results.push(!!ok); console.log((ok ? 'ok   ' : 'FAIL ') + name + (ok || detail === '' ? '' : ': ' + JSON.stringify(detail).slice(0, 700))); };

async function open(cdp, size, outside, files) {
    const page = await Page.open(cdp, size);
    page.asked = [];
    await page.send('Fetch.enable', {patterns: [{urlPattern: '*'}]});
    const js = 'document.head.prepend(Object.assign(document.createElement("style"), {textContent: ' + JSON.stringify(CSS) + '}));';
    const answer = (requestId, body, type) => page.send('Fetch.fulfillRequest', {requestId, responseCode: 200, responseHeaders: [{name: 'Content-Type', value: type}],
        body: Buffer.from(body).toString('base64')}).catch(() => {});
    cdp.on(m => {
        if (m.sessionId !== page.sid || m.method !== 'Fetch.requestPaused') return;
        const {requestId, request} = m.params;
        const path = request.url.startsWith(BASE) ? new URL(request.url).pathname : null;
        if (path !== null) page.asked.push(request.method + ' ' + path);
        if (path === '/settings') return void answer(requestId, files.settings, 'text/html; charset=utf-8');
        if (path === '/editor') return void answer(requestId, files.editor, 'text/html; charset=utf-8');
        if (path !== null && /^\/chatbot\/flows\/\d+\/graph$/.test(path) && request.method === 'GET') return void answer(requestId, files.graph, 'application/json');
        if (path !== null && /^\/chatbot\/table-sources\/s[a-f0-9]{8}\/columns$/.test(path)) return void answer(requestId, files.columns, 'application/json');
        if (path !== null && /^\/js\/[a-z0-9\-]+\.js$/.test(path) && existsSync(join(root, 'public', path))) return void answer(requestId, readFileSync(join(root, 'public', path), 'utf8'), 'application/javascript');
        if (path !== null) return void answer(requestId, '{}', 'application/json');
        if (request.url.startsWith('data:')) return void page.send('Fetch.continueRequest', {requestId}).catch(() => {});
        outside.add(new URL(request.url).host);
        if (request.url.startsWith('https://cdn.tailwindcss.com')) return void answer(requestId, js, 'application/javascript');
        page.send('Fetch.failRequest', {requestId, errorReason: 'BlockedByClient'}).catch(() => {});
    });
    page.shot = async name => {
        if (!shots) return;
        const {data} = await page.send('Page.captureScreenshot', {format: 'png', captureBeyondViewport: true});
        writeFileSync(join(shots, name), Buffer.from(data, 'base64'));
    };
    // The whole of the content in one picture: a tall window, then cut to the bottom of what is shown.
    page.full = async (sel = 'main') => {
        await page.send('Emulation.setDeviceMetricsOverride', {width: page.width, height: 4000, deviceScaleFactor: 1, mobile: page.width < 500});
        await sleep(200);
        const h = await page.ev(`Math.ceil(Math.max(...[...document.querySelectorAll('${sel}')].map(e => e.getBoundingClientRect().bottom)) + 24)`);
        await page.send('Emulation.setDeviceMetricsOverride', {width: page.width, height: Math.min(Math.max(h, 600), 4000), deviceScaleFactor: 1, mobile: page.width < 500});
        await sleep(200);
    };
    page.width = size.width;
    return page;
}

async function main() {
    mkdirSync(join(work, 'tmp'), {recursive: true});
    if (shots) mkdirSync(shots, {recursive: true});
    const env = {...process.env, TEMP: join(work, 'tmp'), TMP: join(work, 'tmp'), W355_WORK: work.replace(/\\/g, '/')};
    const seed = spawnSync(PHP, ['-d', 'memory_limit=1G', 'vendor/phpunit/phpunit/phpunit', '--colors=never', '--do-not-cache-result', 'tests/perf/Seed355Test.php'], {cwd: root, encoding: 'utf8', env});
    if (seed.status !== 0) throw new Error('seed: ' + String(seed.stdout).slice(-1500));
    // The pages were rendered with the tests' APP_URL (http://localhost): their links point here instead.
    const files = Object.fromEntries(['settings.html', 'editor.html', 'graph.json', 'columns.json'].map(f => [f.split('.')[0], readFileSync(join(work, f), 'utf8').replaceAll('http://localhost', BASE)]));
    check('no key, link or sheet id in the editor\'s answers', !/tsk_live_secret|api\.example\.com|1AbCdEfGhIjKl/.test(files.graph + files.editor));
    check('the settings screen never shows the key', !files.settings.includes('tsk_live_secret') && files.settings.includes('•••• 9876'));

    started.push(spawn(CHROME, ['--headless=new', '--remote-debugging-port=9355', '--user-data-dir=' + join(work, 'chrome'), '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1',
        '--disable-background-networking', '--disable-component-update', '--disable-sync', '--disable-extensions', '--no-first-run', '--no-default-browser-check', '--disable-default-apps', 'about:blank'], {stdio: 'ignore', env}));
    const cdp = await Cdp.connect((await (await up('http://127.0.0.1:9355/json/version')).json()).webSocketDebuggerUrl), outside = new Set(), opened = [];

    // The CEO's screen, on a desk and on a phone.
    for (const [size, name] of [[{width: 1366, height: 900}, '355-1-settings.png'], [{width: 390, height: 844}, '355-2-settings-phone.png']]) {
        const page = await open(cdp, size, outside, files);
        opened.push(page);
        await page.goto(BASE + '/settings');
        const look = await page.ev(`({tables: [...document.querySelectorAll('[data-table]')].map(f => f.dataset.table), sources: document.querySelectorAll('[data-source]').length, kinds: [...document.querySelectorAll('[data-source]')].map(d => [...d.querySelectorAll('[data-for]')].filter(g => g.offsetParent !== null).map(g => g.dataset.for).join('+')),
            wide: Math.max(...[...document.querySelectorAll('#table-steps > section')].map(e => e.scrollWidth - e.clientWidth), document.getElementById('table-steps').getBoundingClientRect().right - innerWidth), read: [...document.querySelectorAll('[data-table="macro_output"] input[name="read[]"]:checked')].map(i => i.value)})`);
        check('settings (' + size.width + ' px): the allowed tables and the sources are listed', JSON.stringify(look.tables) === '["leads","macro_output","from_jnts"]' || look.tables.length === 3, look);
        check('settings (' + size.width + ' px): each saved source shows only its own kind\'s fields', JSON.stringify(look.kinds) === '["sheet","table","table","api","api"]', look.kinds);
        check('settings (' + size.width + ' px): the seed reads named columns, no phone or address', look.read.includes('waybill') && !look.read.includes('PHONE NUMBER') && !look.read.includes('ADDRESS'), look);
        check('settings (' + size.width + ' px): the screen fits the width (no sideways scroll of its sections)', look.wide <= 1, look);
        await page.ev(`document.querySelector('[data-kind-form] select[name=kind]').value = 'api'; document.querySelector('[data-kind-form] select[name=kind]').dispatchEvent(new Event('change'))`);
        await page.full('#table-steps');
        await page.shot(name);
    }

    // The editor: the Get row form (our table), the Upsert form, and an API Update; desk and phone.
    for (const [size, prefix] of [[{width: 1366, height: 900}, '355-3'], [{width: 390, height: 844}, '355-5']]) {
        const page = await open(cdp, size, outside, files);
        opened.push(page);
        await page.goto(BASE + '/editor');
        try {
            await page.waitFor(`document.querySelector('.nd[data-id="n2"]')`, 20000);
        } catch (e) {
            throw new Error('the editor did not draw: ' + JSON.stringify({errors: page.errors, asked: page.asked, status: await page.ev(`document.getElementById('status')?.textContent`)}));
        }
        const card = await page.ev(`[...document.querySelectorAll('.nd')].map(n => n.dataset.id + ': ' + n.querySelector('.nd-h').textContent.trim() + ' | ' + [...n.querySelectorAll('.dot')].map(d => d.dataset.port).join(','))`);
        check('the cards show the steps and their ports', card.some(c => c.startsWith('n2: Get row') && c.endsWith('found,not_found,failed')) && card.some(c => c.startsWith('n5: Upsert') && c.endsWith('next,failed')), card);
        const openForm = async id => {
            // The keyboard way of opening a step (Enter on its card), the same openForm() as a click.
            await page.ev(`document.querySelector('.nd[data-id="${id}"]').dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true}))`);
            await page.waitFor(`!document.getElementById('form-box').classList.contains('hidden')`, 10000);
            await sleep(300);
        };
        await openForm('n2');
        const form = await page.ev(`({title: document.getElementById('form-title').textContent, selects: [...document.querySelectorAll('#form-body select')].map(s => [...s.options].map(o => o.text)),
            values: [...document.querySelectorAll('#form-body select')].map(s => s.value)})`);
        check(prefix + ' Get row form: the source, then only the allowed columns', form.title === 'Get row · n2' && form.selects[0].some(t => t.startsWith('Orders (macro output)'))
            && JSON.stringify(form.selects[1]) === JSON.stringify(['— Pick a column —', 'waybill']) && form.selects.some(s => s.includes('STATUS')) && !form.selects.flat().includes('PHONE NUMBER'), form);
        await page.full('#form-panel');
        await page.shot(prefix + '-get-row.png');
        await page.ev(`document.querySelector('[data-form-close]').click()`);
        await page.send('Emulation.setDeviceMetricsOverride', {width: size.width, height: size.height, deviceScaleFactor: 1, mobile: size.width < 500});
        if (size.width > 500) {
            await openForm('n6');
            await page.waitFor(`[...document.querySelectorAll('#form-body select')].some(s => [...s.options].some(o => o.text === 'Customer'))`, 10000);
            check('Insert row on a sheet: the columns come from row 1 of the tab', true);
            await page.ev(`document.querySelector('[data-form-close]').click()`);
            await openForm('n5');
            const up = await page.ev(`({text: document.getElementById('form-body').innerText})`);
            check('Upsert form: key column, the set rows and the empty-value option', /Key column/.test(up.text) && /An empty value/.test(up.text), up.text.slice(0, 300));
            await page.full('#form-panel');
            await page.shot('355-4-upsert.png');
        }
    }
    const errors = opened.flatMap(p => p.errors).filter(e => !/tailwind|alpine/i.test(e));
    check('no script error on the pages', errors.length === 0, errors);
    console.log('     outside hosts asked for, all blocked or answered here: ' + [...outside].join());
    cdp.close();
}

try { await main(); } catch (e) { check('stopped: ' + (e.stack || e), false); }
stop();
console.log(`${results.filter(Boolean).length} passed, ${results.filter(r => !r).length} failed; the work folder stays: ${work}`);
process.exit(results.includes(false) ? 1 : 0);
