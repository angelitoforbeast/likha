#!/usr/bin/env node
// Spec 339: Claude Action per role, in the installed Chrome (headless), with the made-up data of Seed339Test.php.
//   node tests/perf/browser339.mjs --work=<folder named w339> --alpine=<cdn.min.js> --tailwind=<tailwindcss 4 folder>
//   --selftest checks only this script's own click, typing and capture code, on made-up pages (not the app).
// It starts and stops its own web server (port 8339) and Chrome (port 9339). Only 127.0.0.1 can be reached; Alpine and
// Tailwind come from copies already on this computer. Every click and key press is real input to Chrome.
// A tick counts only when the save's own answer, the saved row in the database and the box after a reload all agree.
// Otherwise the run stops (exit code 3), so nothing that needs the tick can be counted. Exit code 2: this script failed.
import {spawn, spawnSync} from 'node:child_process';
import {createServer} from 'node:http';
import {existsSync, mkdirSync, readFileSync, readdirSync, rmSync, writeFileSync} from 'node:fs';
import {basename, dirname, join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {DatabaseSync} from 'node:sqlite';
import {Cdp, Page, sleep} from './cdp.mjs';

const arg = name => (process.argv.find(a => a.startsWith(`--${name}=`)) || '').slice(name.length + 3);
const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..'), work = arg('work'), selftest = process.argv.includes('--selftest');
if (basename(work) !== 'w339' || !existsSync(work)) { console.error('--work must be an existing folder named w339'); process.exit(2); }
const PHP = process.env.PHP || 'C:/Users/Forbeast/.config/herd/bin/php84/php.exe';
const CHROME = process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const BASE = 'http://127.0.0.1:8339', SHOTS = join(work, 'shots'), DB = join(work, 'db.sqlite');
const SIZES = [['desktop', {width: 1600, height: 900}], ['phone', {width: 390, height: 844}]];
const RANGE = 'start_date=2026-11-25&end_date=2026-11-28', PRIVATE = '/owner/private?' + RANGE, SETTINGS = '/owner/column-settings/owner-private';
const ROLE = {marketing: 'Marketing', oic: 'Marketing - OIC'}, TICK = 'claude_action:ticked';
// The made-up accounts' password is the one of the test fixtures.
const PASSWORD = readFileSync(join(root, 'tests/Feature/OwnerPrivate/OwnerPrivateTestCase.php'), 'utf8').match(/'password' => '([^']+)'/)[1];
for (const d of [SHOTS, join(work, 'tmp')]) mkdirSync(d, {recursive: true});
const env = {...process.env, W339_WORK: work.replace(/\\/g, '/'), TMP: join(work, 'tmp'), TEMP: join(work, 'tmp')};

class TickError extends Error {}
const started = [];
const stop = () => { for (const p of started.splice(0)) spawnSync('taskkill', ['/pid', String(p.pid), '/T', '/F'], {stdio: 'ignore'}); };
process.on('exit', stop);
const start = (cmd, args) => started.push(spawn(cmd, args, {stdio: 'ignore', env}));
const up = async url => { for (let i = 0; i < 120; i++) { try { return await fetch(url); } catch (e) { /* not yet */ } await sleep(250); } throw new Error('not up: ' + url); };

const results = [], outside = new Set();
const save = () => writeFileSync(join(work, selftest ? 'selftest.json' : 'results.json'), JSON.stringify({results, outside: [...outside]}, null, 1));
function check(name, ok, info) {
    results.push({name, result: ok ? 'PASS' : 'FAIL', info: ok ? undefined : info});
    save();
    console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' ' + (JSON.stringify(info) || '').slice(0, 700)}`);
}
const note = text => { results.push({name: text, result: 'NOTE'}); save(); console.log('NOTE ' + text); };
/** An extra check: an error in it is NOT RUN, never a pass. A tick that isn't confirmed still ends the run. */
async function part(name, fn) {
    try { await fn(); } catch (e) {
        if (e instanceof TickError) throw e;
        results.push({name, result: 'NOT RUN', info: e.message});
        save();
        console.log(`NOT RUN ${name}: ${e.message.slice(0, 300)}`);
    }
}

let cdp, alpine = '', css = '';
async function tab(context, size, url) {
    const {targetId} = await cdp.send('Target.createTarget', {url: 'about:blank', browserContextId: context});
    const {sessionId} = await cdp.send('Target.attachToTarget', {targetId, flatten: true});
    const p = new Page(cdp, sessionId), seen = new Map();
    Object.assign(p, {targetId, seen, errors: [], dialogs: [], bodies: [], open: new Set(), gone: [], stuck: [], last: Date.now()});
    cdp.on(async ({sessionId: sid, method, params}) => {
        if (sid !== p.sid) return;
        if (method === 'Runtime.exceptionThrown') p.errors.push(params.exceptionDetails.exception?.description || params.exceptionDetails.text);
        if (method === 'Page.javascriptDialogOpening') { p.dialogs.push(params.message); p.send('Page.handleJavaScriptDialog', {accept: true}).catch(() => {}); }
        // A new page: a request of the page before it can end without any event, so nobody waits for it.
        if (method === 'Page.frameNavigated' && !params.frame.parentId) {
            for (const id of [...p.open]) if (seen.get(id).loader !== params.frame.loaderId) { p.open.delete(id); p.gone.push(seen.get(id).url); }
        }
        if (method === 'Fetch.requestPaused') {
            const {requestId, request} = params;
            if (request.url.startsWith(BASE) || request.url.startsWith('data:')) return p.send('Fetch.continueRequest', {requestId}).catch(() => {});
            const js = request.url.includes('alpinejs') ? alpine : request.url.includes('cdn.tailwindcss.com')
                ? `{window.tailwind={};const s=document.createElement('style');s.textContent=${JSON.stringify(css)};document.head.prepend(s)}` : null;
            if (js === null) { outside.add(request.url.split('?')[0]); return p.send('Fetch.failRequest', {requestId, errorReason: 'BlockedByClient'}).catch(() => {}); }
            return p.send('Fetch.fulfillRequest', {requestId, responseCode: 200, responseHeaders: [{name: 'Content-Type', value: 'text/javascript'}], body: Buffer.from(js).toString('base64')}).catch(() => {});
        }
        if (method === 'Network.requestWillBeSent' && params.request.url.startsWith(BASE)) {
            p.open.add(params.requestId);
            seen.set(params.requestId, {url: params.request.url, method: params.request.method, loader: params.loaderId});
            p.last = Date.now();
        }
        if (method === 'Network.responseReceived' && seen.has(params.requestId)) seen.get(params.requestId).status = params.response.status;
        if (method === 'Network.loadingFailed' && p.open.delete(params.requestId)) {
            p.bodies.push({...seen.get(params.requestId), body: null, why: params.errorText});
            p.last = Date.now();
        }
        if (method === 'Network.loadingFinished' && p.open.has(params.requestId)) {
            const r = seen.get(params.requestId);
            try {
                const b = await p.send('Network.getResponseBody', {requestId: params.requestId});
                r.body = b.base64Encoded ? Buffer.from(b.body, 'base64').toString() : b.body;
            } catch (e) { r.body = null; r.why = e.message; }
            p.bodies.push(r);
            p.open.delete(params.requestId);
            p.last = Date.now();
        }
    });
    for (const m of ['Page.enable', 'Runtime.enable', 'Network.enable']) await p.send(m);
    await p.send('Fetch.enable', {patterns: [{urlPattern: '*'}]});
    await p.send('Emulation.setDeviceMetricsOverride', {...size, deviceScaleFactor: 1, mobile: false});
    if (url) await go(p, url);
    return p;
}
/**
 * Waits until every request of the tab has ended and its body was read, with nothing new for 0.8 s. A request that never
 * ends (nothing new for 15 s) is named and kept in p.stuck, which fails captured().
 */
async function settle(p) {
    for (const end = Date.now() + 120000; Date.now() < end;) {
        if (!p.open.size && Date.now() - p.last > 800) return;
        if (p.open.size && Date.now() - p.last > 15000) {
            const urls = [...p.open].map(id => p.seen.get(id).url);
            p.stuck.push(...urls);
            p.open.clear();
            note('a request never ended: ' + urls.map(u => u.replace(BASE, '').split('?')[0]).join(', '));
            return;
        }
        await sleep(50);
    }
    throw new Error('the tab never became quiet');
}
async function go(p, url) { await settle(p); await p.goto(BASE + url); await settle(p); }
const close = p => cdp.send('Target.closeTarget', {targetId: p.targetId}).catch(() => {});
/** Scrolls to the element and gives its middle; it fails when anything else is at that point. */
async function aim(p, js) {
    if (!await p.ev(`(() => { const e = ${js}; if (!e) return false; e.scrollIntoView({block: 'center', inline: 'nearest'}); return true; })()`)) throw new Error('not on the page: ' + js);
    await sleep(350);
    const at = await p.ev(`(() => { const e = ${js}, r = e.getBoundingClientRect(), x = r.x + r.width / 2, y = r.y + r.height / 2, hit = document.elementFromPoint(x, y);
        return {x, y, ok: !!hit && (hit === e || e.contains(hit)), hit: hit ? hit.outerHTML.slice(0, 120) : 'nothing'}; })()`);
    if (!at.ok) throw new Error(`something else is at the point of ${js}: ${at.hit}`);
    return at;
}
async function click(p, js) {
    const {x, y} = await aim(p, js);
    await p.send('Input.dispatchMouseEvent', {type: 'mouseMoved', x, y});
    for (const type of ['mousePressed', 'mouseReleased']) await p.send('Input.dispatchMouseEvent', {type, x, y, button: 'left', clickCount: 1});
    await sleep(150);
}
/** A click that loads a new page: waits for that page. */
async function clickAway(p, js) {
    await p.ev('window.__before = 1');
    await click(p, js);
    await p.waitFor('!window.__before && document.readyState === "complete"', 60000);
    await settle(p);
}
async function type(p, js, text) { await click(p, js); await p.send('Input.insertText', {text}); }
const show = (p, js) => p.ev(`(${js}).scrollIntoView({block: 'center', inline: 'nearest'})`);
async function shot(p, name) {
    await sleep(400);
    const {data} = await p.send('Page.captureScreenshot', {format: 'png'});
    writeFileSync(join(SHOTS, name), Buffer.from(data, 'base64'));
    console.log('SHOT ' + name);
}

// ── The settings page ───────────────────────────────────────────────────────────────────────────────────────────
// The Save button of the column list: the only .save-btn inside its sectionState(...) block ("Save target %" is in another).
const BLOCK = `document.querySelector('[x-data^="sectionState("]')`, SAVE = `${BLOCK}.querySelector('button.save-btn')`;
const row = label => `[...${BLOCK}.querySelectorAll('.col-item')].find(r => r.querySelector('.col-label')?.innerText.trim() === ${JSON.stringify(label)})`;
const box = (label, who) => `${row(label)}.querySelectorAll('.role-cell input')[${who === 'oic' ? 1 : 2}]`; // 0 is the CEO's own box
const boxes = (p, label) => p.ev(`(() => { const r = ${row(label)}; if (!r) return null; const b = r.querySelectorAll('.role-cell input');
    return {oic: {on: b[1].checked, locked: b[1].disabled}, marketing: {on: b[2].checked, locked: b[2].disabled}}; })()`);
const listReady = p => p.waitFor(`${BLOCK}.querySelectorAll('.col-item .col-label').length > 10`, 30000);
function savedRow(key = 'owner_private_cols') {
    const db = new DatabaseSync(DB, {readOnly: true});
    try { return db.prepare('SELECT value FROM app_settings WHERE key = ?').get(key)?.value ?? null; } finally { db.close(); }
}
const ticksIn = json => {
    const lists = JSON.parse(json || '{}').visible_by_role || {};
    return Object.fromEntries(Object.entries(ROLE).map(([w, r]) => [w, (lists[r] || []).includes(TICK)]));
};
const same = (a, b) => a.oic === b.oic && a.marketing === b.marketing;

/** Ends the run unless the saved row, and the boxes after a reload, say exactly this. */
async function confirm(p, want, what) {
    const now = ticksIn(savedRow());
    if (!same(now, want)) throw new TickError(`${what}: the saved row says ${JSON.stringify(now)}, not ${JSON.stringify(want)}`);
    await go(p, SETTINGS);
    await listReady(p);
    const b = await boxes(p, 'Claude Action');
    if (!b || b.oic.on !== want.oic || b.marketing.on !== want.marketing) throw new TickError(`${what}: after a reload the boxes are ${JSON.stringify(b)}, not ${JSON.stringify(want)}`);
}
/** Presses the column list's own Save, and gives the saved settings that the server answers with. */
async function pressSave(p, table, what) {
    const found = await p.ev(`[document.querySelectorAll('[x-data^="sectionState("]').length, ${BLOCK}.querySelectorAll('button.save-btn').length, ${SAVE}.innerText.trim()]`);
    if (found[0] !== 1 || found[1] !== 1 || !/Save$/.test(found[2])) throw new Error('not the one Save button of the column list: ' + JSON.stringify(found));
    p.bodies.length = 0;
    await click(p, SAVE);
    await p.waitFor(`document.getElementById('colsToast').classList.contains('show') && document.getElementById('colsToast').textContent.includes('Saved · ${table}')`, 15000);
    await settle(p);
    const posts = p.bodies.filter(b => b.method === 'POST' && b.url.includes('/owner/column-settings/')), answer = posts[0];
    const json = answer?.body ? JSON.parse(answer.body) : {};
    if (posts.length !== 1 || answer.url !== BASE + '/owner/column-settings/save' || answer.status !== 200 || !json.ok) {
        throw new TickError(`${what}: not the right answer to Save: ${JSON.stringify(posts.map(b => [b.url, b.status, b.body?.slice(0, 200)]))}`);
    }
    return json.config;
}
async function setTicks(p, want, what) {
    await go(p, SETTINGS);
    await listReady(p);
    for (const who of ['oic', 'marketing']) {
        if ((await boxes(p, 'Claude Action'))[who].on === want[who]) continue;
        await click(p, box('Claude Action', who));
        if ((await boxes(p, 'Claude Action'))[who].on !== want[who]) throw new TickError(`${what}: the click didn't change the box of ${who}`);
    }
    const config = await pressSave(p, 'owner_private', what);
    if (!same(ticksIn(JSON.stringify(config)), want)) throw new TickError(`${what}: Save's answer says ${JSON.stringify(config.visible_by_role)}`);
    await confirm(p, want, what);
    check(`${what}: Save's own answer, the saved row and the boxes after a reload agree`, true);
}

// ── What a page shows ───────────────────────────────────────────────────────────────────────────────────────────
const look = p => p.ev(`(() => {
    const table = document.querySelector('[data-ow-fit] table'), heads = [...table.querySelectorAll('thead th')].map(t => t.innerText.trim().replace(/\\s+/g, ' ')), at = heads.findIndex(h => /^claude action/i.test(h));
    const rows = {};
    for (const b of document.querySelectorAll('tbody.page-row-tbody')) {
        const tr = [...b.children].find(t => t.tagName === 'TR' && !/page-col-header|page-expand-row/.test(t.className));
        const cells = [...tr.children].filter(c => c.tagName === 'TD');
        if (cells.length !== heads.length) throw new Error('checker: ' + cells.length + ' cells under ' + heads.length + ' headers');
        const name = (cells[0].innerText.match(/Pahina \\w+/) || ['?'])[0], td = at < 0 ? null : cells[at], span = td && td.querySelector('[x-text="row.claude_action"]');
        rows[name] = td && {text: span ? span.textContent : td.innerText.trim(), buttons: [...td.querySelectorAll('button')].map(b => b.innerText.trim()),
            tags: td.querySelectorAll('b, img, script').length, all: td.innerText, tip: td.getAttribute('data-ow-tip')};
    }
    return {heads, at, rows, text: document.body.innerText, html: document.documentElement.outerHTML, xss: window.__xss || 0, modals: document.querySelectorAll('.ow-modal-backdrop').length,
        pencils: document.querySelectorAll('[title^="Edit Claude"], [title^="Edit CEO"]').length, logs: [...document.querySelectorAll('a, button')].some(e => /Logs/.test(e.innerText)),
        toggle: [...document.querySelectorAll('button')].some(b => (b.getAttribute('@click') || '').includes('toggleViewAs'))};
})()`);
const rowsReady = p => p.waitFor(`document.querySelectorAll('tbody.page-row-tbody').length >= 4`, 60000);
async function openPrivate(who, context, size) {
    const p = await tab(context, size, PRIVATE);
    await rowsReady(p);
    await settle(p);
    const l = await look(p);
    // Who is signed in: only the CEO has the view toggle, and Marketing has no Logs button.
    if (!(who === 'ceo' ? l.toggle : who === 'oic' ? l.logs && !l.toggle : !l.logs && !l.toggle)) throw new Error(`the tab isn't signed in as ${who}`);
    return [p, l];
}
const summary = p => p.bodies.filter(b => b.url.includes('/owner/private/item-summary') && b.status === 200);
const captured = p => !p.stuck.length && !p.gone.length && p.bodies.every(b => typeof b.body === 'string') && summary(p).length > 0 && p.bodies.some(b => b.url.startsWith(BASE + '/owner/private?') && b.body.includes('defaultCols()'));
const all = p => p.bodies.map(b => b.body || '').join('\n');
const CEO_THINGS = /ZX339-(claude|ceo)-|ZX339 excluded|2026-11-28 03:17|Claude Reason|CEO Action|CEO Reason|openClaudeModal|openCeoModal|saveClaudeNote|claudeModal|claude-modal|\/claude-action|\/ceo-action|row\.claude_(reason|source|at)\b/;
const isHead = '/^claude action/i.test(h.innerText.trim())';

async function checkRole(who, on, label, sizeName, size, context, texts) {
    const [p, l] = await openPrivate(who, context, size), n = `${label}, ${who} (${on ? 'ticked' : 'not ticked'}), ${sizeName}: `, answers = all(p);
    check(n + 'every answer was captured, with the page and item-summary', captured(p), [p.stuck, p.gone, p.bodies.map(b => [b.url, b.status, b.why])]);
    check(n + 'no reason, source, time, CEO note, excluded page, edit control or edit window, in any answer or on the page',
        !CEO_THINGS.test(answers) && !CEO_THINGS.test(l.html) && !l.pencils && !l.modals, [answers.match(CEO_THINGS)?.[0], l.html.match(CEO_THINGS)?.[0], l.pencils, l.modals]);
    if (on) {
        const a = l.rows['Pahina Alpha'], b = l.rows['Pahina Beta'], cells = Object.values(l.rows);
        check(n + 'one Claude Action header', l.heads.filter(h => /^claude action/i.test(h)).length === 1, l.heads);
        check(n + 'HTML, emoji and Filipino text are shown exactly as text, and no script ran', a?.text === texts.alpha && a.tags === 0 && !l.xss, [a, l.xss]);
        check(n + 'the long note is whole in the cell', b?.text === texts.beta, b);
        check(n + 'a note with only a reason, and no note, show —', l.rows['Pahina Gamma']?.text === '—' && l.rows['Pahina Delta']?.text === '—', [l.rows['Pahina Gamma'], l.rows['Pahina Delta']]);
        check(n + 'the cells hold only the text and more / less', cells.every(r => r.buttons.every(x => /more|less/.test(x)) && (!r.tip || r.tip === r.text)), l.rows);
        const json = JSON.parse(summary(p).at(-1)?.body || '{}').rows || [];
        check(n + 'JSON: only the action text, and only on the two rows that have one',
            json.length === 4 && json.every(r => ['claude_reason', 'claude_source', 'claude_at', 'ceo_action', 'ceo_reason', 'ceo_source', 'ceo_at'].every(f => r[f] === null))
            && json.filter(r => r.claude_action !== null).map(r => r.page_key).sort().join() === 'pahina alpha,pahina beta', json.map(r => [r.page_key, r.claude_action?.slice(0, 20)]));
    } else {
        check(n + 'no note text, header or column, in any answer or on the page',
            ![answers, l.html].some(s => s.includes('ZX339') || s.includes('Claude Action')) && !/claude action/i.test(l.text) && l.at < 0, [answers.includes('ZX339'), answers.includes('Claude Action'), l.at]);
    }
    check(n + 'no script errors', !p.errors.length, p.errors);
    return p;
}

async function signIn(who) {
    const {browserContextId: context} = await cdp.send('Target.createBrowserContext');
    const p = await tab(context, SIZES[0][1], '/login');
    await type(p, `document.querySelector('input[name="email"]')`, `${who}@example.test`);
    await type(p, `document.querySelector('input[name="password"]')`, PASSWORD);
    await clickAway(p, `document.querySelector('form button[type="submit"]')`);
    if (await p.ev('location.pathname') === '/login') throw new Error('the sign-in of ' + who + ' was refused');
    await close(p);
    return context;
}

// ── Extra checks in a ticked Marketing tab ──────────────────────────────────────────────────────────────────────
async function extras(t, name, size, context, texts) {
    const cell = `[...document.querySelectorAll('td [x-text="row.claude_action"]')].find(e => e.textContent.includes('Mahabang'))`, whole = `${cell}.closest('td')`;
    await part(name + 'hover', async () => {
        const {x, y} = await aim(t, whole);
        for (const at of [{x: 2, y: 2}, {x, y}]) await t.send('Input.dispatchMouseEvent', {type: 'mouseMoved', ...at});
        await sleep(900);
        const tip = await t.ev(`(() => { const e = document.getElementById('owTip'); return e && e.offsetHeight ? e.textContent : null; })()`);
        const title = await t.ev(`${cell}.closest('[title]')?.title || null`);
        check(name + `the hover text is only the note (${tip === null ? 'title' : 'hover box'})`, (tip ?? title) === texts.beta && (title === null || title === texts.beta), [tip, title]);
    });
    await part(name + 'more / less, and no edit window', async () => {
        const btn = `${cell}.closest('td').querySelector('button')`, state = async () => [await t.ev(`${btn}.innerText`), await t.ev(`${cell}.closest('td').offsetHeight`)];
        const before = await state();
        await click(t, btn);
        const opened = await state();
        await click(t, btn);
        const closed = await state();
        await click(t, whole);
        check(name + 'more opens the long note, less closes it, and a click on the text opens nothing', /less/.test(opened[0]) && opened[1] > before[1] && /more/.test(closed[0]) && closed[1] === before[1] && !(await look(t)).modals, [before, opened, closed]);
    });
    await part(name + 'sort', async () => {
        const head = `[...document.querySelectorAll('[data-ow-fit] thead th')].find(h => ${isHead})`, order = [];
        for (let i = 0; i < 2; i++) {
            await click(t, head);
            await sleep(300);
            order.push([await t.ev(`${head}.innerText.replace(/\\s+/g, ' ')`), Object.keys((await look(t)).rows)]);
        }
        check(name + 'sorting by the column works both ways', order.every(o => /[↑↓]/.test(o[0]) && o[1].length === 4) && order[0][1].join() !== order[1][1].join(), order);
    });
    await part(name + 'expanded row', async () => {
        await click(t, `document.querySelector('.expand-chev')`);
        await settle(t);
        const x = await t.ev(`(() => { const b = document.querySelector('tbody.page-section-expanded'); return {head: [...b.querySelectorAll('tr.page-col-header th')].filter(h => ${isHead}).length, panel: b.querySelector('tr.page-expand-row').innerText}; })()`);
        check(name + 'expanded row: one Claude Action in the copied header, and nothing of it in the campaign panel', x.head === 1 && !/ZX339|claude/i.test(x.panel), x);
        check(name + 'expanded row: no page-range-breakdown request, and no reason, source or CEO note', !t.bodies.some(q => q.url.includes('page-range-breakdown')) && !CEO_THINGS.test(all(t)), t.bodies.map(q => [q.url, q.status]));
        note(name + 'the campaign panel\'s own answers had status ' + JSON.stringify(t.bodies.filter(q => /ads_manager|ad-delivery/.test(q.url)).map(q => q.status)));
    });
    await part(name + '/item', async () => {
        const i = await tab(context, size, '/item?' + RANGE), s = summary(i), body = all(i), html = await i.ev('document.documentElement.outerHTML');
        check(name + '/item: every answer was captured, and item-summary was asked for without the flag',
            s.length > 0 && s.every(q => !q.url.includes('for=') && q.body?.includes('pahina alpha')) && !i.stuck.length && !i.gone.length && i.bodies.every(q => typeof q.body === 'string'), i.bodies.map(q => [q.url, q.status, q.why]));
        check(name + '/item: no note, header, reason or CEO note, in any answer or on the page', ![body, html].some(x => x.includes('ZX339') || x.includes('Claude Action')), [body.includes('ZX339'), html.includes('ZX339')]);
        note(name + '/item: answers that weren\'t 200: ' + JSON.stringify(i.bodies.filter(q => q.status !== 200).map(q => [q.url.replace(BASE, '').split('?')[0], q.status])));
        await close(i);
    });
}

async function ceoChecks(label, on, sizeName, size, context, texts) {
    const [c, l] = await openPrivate('ceo', context, size), n = `${label}, CEO's view as Marketing, ${sizeName}: `;
    check(`${label}, CEO, ${sizeName}: the action, reason, source, CEO notes and edit buttons are there, with no script errors`,
        l.pencils > 0 && ['ZX339 Itaas', 'ZX339-claude-reason', 'ZX339-claude-source', 'ZX339-ceo-action'].every(s => l.html.includes(s)) && !c.errors.length, [l.pencils, l.heads, c.errors]);
    if (on) { await show(c, `document.querySelector('[title="Edit Claude Action"]')`); await shot(c, `339-ceo-${sizeName}.png`); }
    await clickAway(c, `[...document.querySelectorAll('button')].find(b => (b.getAttribute('@click') || '').startsWith("viewAs !== 'marketing'"))`);
    await rowsReady(c);
    await settle(c);
    const v = await look(c);
    check(n + 'the toggle opened it', await c.ev(`new URLSearchParams(location.search).get('view_as') === 'marketing'`));
    const clean = !v.pencils && !/ZX339-|03:17/.test(v.text) && !c.errors.length;
    if (on) {
        check(n + 'one text-only column, with no source, time, reason, CEO note or edit button on the screen or in the hover text', clean && v.heads.filter(h => /^claude action/i.test(h)).length === 1
            && v.rows['Pahina Alpha']?.text === texts.alpha && Object.values(v.rows).every(r => !r.tip || r.tip === r.text), [v.heads, v.pencils, v.rows['Pahina Alpha'], c.errors]);
        note(n + "the CEO's own JSON still has the reason: " + summary(c).at(-1).body.includes('ZX339-claude-reason'));
    } else check(n + 'no column and no note on the screen', clean && v.at < 0 && !v.text.includes('ZX339') && !/claude action/i.test(v.text), [v.heads, v.pencils, c.errors]);
    await close(c);
}

async function openTab(p, sizeName, size, context, texts) {
    const n = `open tab, ${sizeName}: `;
    await setTicks(p, {marketing: true, oic: false}, n + 'ticked first');
    const [t, first] = await openPrivate('marketing', context, size);
    check(n + 'the text is there before the untick', first.rows['Pahina Alpha']?.text === texts.alpha, first.rows['Pahina Alpha']);
    await setTicks(p, {marketing: false, oic: false}, n + 'unticked');
    note(n + 'after the untick, before Refresh, the old text is still on the screen: ' + (await look(t)).text.includes('ZX339'));
    t.bodies.length = 0;
    await click(t, `[...document.querySelectorAll('button')].find(b => b.getAttribute('@click') === 'forceRefresh()')`);
    await settle(t);
    await t.waitFor('!Alpine.$data(document.documentElement).loading', 30000);
    await sleep(500);
    const fresh = await look(t);
    check(n + 'after Refresh, no note text in the new answers or on the page', summary(t).length > 0 && t.bodies.every(b => typeof b.body === 'string' && !b.body.includes('ZX339')) && !fresh.html.includes('ZX339'), [t.bodies.map(b => [b.url, b.status]), fresh.html.includes('ZX339')]);
    note(n + `after Refresh, until a full reload: header on the screen: ${fresh.at >= 0}; cells: ${JSON.stringify(Object.fromEntries(Object.entries(fresh.rows).map(([k, r]) => [k, r && r.text])))}`);
    await go(t, PRIVATE);
    await rowsReady(t);
    const again = await look(t);
    check(n + 'after a full reload, no header, column or text', again.at < 0 && !again.html.includes('ZX339') && !again.html.includes('Claude Action'), again.heads);
    await close(t);
}

async function defaults(p, sizeName, size, who, texts) {
    const n = `defaults, ${sizeName}: `, M = {marketing: true, oic: false}, NONE = {marketing: false, oic: false}, BOTH = {marketing: true, oic: true};
    const press = async (name, says) => {
        await go(p, SETTINGS);
        await listReady(p);
        p.dialogs.length = 0;
        await clickAway(p, `document.querySelector('form[action$="/owner_private/${name}"] button[type="submit"]')`);
        if (p.dialogs.length !== 1 || !await p.ev(`document.body.innerText.includes(${JSON.stringify(says)})`)) throw new Error(`${name}: not the expected question or message`);
    };
    const keep = async want => {
        await press('save-as-default', 'Saved current owner_private settings as the new default');
        if (!same(ticksIn(savedRow('owner_private_cols_default')), want)) throw new TickError(n + 'the saved default is not ' + JSON.stringify(want));
    };
    const reset = async want => { await press('reset-to-default', 'Reset owner_private settings to default'); await confirm(p, want, n + 'Reset'); };
    await setTicks(p, M, n + 'Marketing ticked');
    await keep(M);
    await setTicks(p, NONE, n + 'unticked after Save as default');
    await reset(M);
    check(n + 'Reset brings back the tick that the CEO saved in the default (saved row and boxes)', true);
    await close(await checkRole('marketing', true, 'after that Reset', sizeName, size, who.marketing, texts));
    await close(await checkRole('oic', false, 'after that Reset', sizeName, size, who.oic, texts));
    await setTicks(p, NONE, n + 'unticked again');
    await keep(NONE);
    await setTicks(p, BOTH, n + 'both ticked');
    await reset(NONE);
    check(n + 'Reset to a default without a tick unticks both (saved row and boxes)', true);
    for (const w of ['marketing', 'oic']) await close(await checkRole(w, false, 'after the second Reset', sizeName, size, who[w], texts));
}

// ── Amendment 2: the two C1 cases, and Save on the other settings pages ────────────────────────────────────────
const COLUMNS = {Adspent: 'adspent', Orders: 'orders', CPP: 'cpp', Proceed: 'proceed', 'Prof.Profit': 'proj_profit', Action: 'action', 'Claude Action': TICK};
const BASIC = Object.keys(COLUMNS).filter(l => l !== 'Claude Action');
const checked = p => p.ev(`Object.fromEntries(['oic', 'marketing'].map((w, i) => [w, [...${BLOCK}.querySelectorAll('.col-item')].filter(r => r.querySelectorAll('.role-cell input')[i + 1].checked).map(r => r.querySelector('.col-label').innerText.trim())]))`);
const sameSet = (a, b) => [...a].sort().join('|') === [...b].sort().join('|');
/** Ends the run unless Save's answer, the saved row and the boxes after a reload hold exactly these columns. */
async function confirmLists(p, config, want, what) {
    for (const [from, lists] of [["Save's answer", config.visible_by_role], ['the saved row', JSON.parse(savedRow()).visible_by_role]]) {
        for (const [w, r] of Object.entries(ROLE)) if (!sameSet(lists[r] || ['missing'], want[w].map(l => COLUMNS[l]))) throw new TickError(`${what}: ${from} says ${JSON.stringify(lists)}`);
    }
    await go(p, SETTINGS);
    await listReady(p);
    const now = await checked(p);
    for (const w of Object.keys(ROLE)) if (!sameSet(now[w], want[w])) throw new TickError(`${what}: after a reload the boxes of ${w} are ${now[w]}`);
    check(what + ": Save's own answer, the saved row and the boxes after a reload hold exactly these columns", true);
}
/** Clicks every box that must change, one by one, and saves. */
async function setLists(p, want, what) {
    await go(p, SETTINGS);
    await listReady(p);
    const now = await checked(p);
    for (const w of Object.keys(ROLE)) for (const l of new Set([...now[w], ...want[w]])) if (now[w].includes(l) !== want[w].includes(l)) await click(p, box(l, w));
    await confirmLists(p, await pressSave(p, 'owner_private', what), want, what);
}
async function c1(p, sizeName, size, who, texts) {
    const NONE = {marketing: [], oic: []}, resetButton = `${BLOCK}.querySelector('button.reset-btn')`;
    for (const [name, lists, act] of [
        ['C1 case 1 (Marketing has only Claude Action; unticked)', {marketing: ['Claude Action'], oic: []}, 'untick'],
        ['C1 case 1 (OIC has only Claude Action; unticked)', {marketing: [], oic: ['Claude Action']}, 'untick'],
        ['C1 case 2 (Marketing has only Claude Action; Reset to defaults)', {marketing: ['Claude Action'], oic: []}, 'reset'],
        ['C1 case 2 (both have Claude Action and others; Reset to defaults)', {marketing: ['Orders', 'Action', 'Claude Action'], oic: ['Adspent', 'Claude Action']}, 'reset'],
    ]) {
        const n = `${name}, ${sizeName}`, on = Object.keys(ROLE).filter(w => lists[w].includes('Claude Action'));
        await setLists(p, lists, n + ', before');
        for (const w of on) {
            const [t, l] = await openPrivate(w, who[w], size);
            check(n + `: ${w} sees the note before`, l.rows['Pahina Alpha']?.text === texts.alpha, l.rows);
            await close(t);
        }
        if (act === 'untick') for (const w of on) await click(p, box('Claude Action', w));
        else {
            p.dialogs.length = 0;
            await click(p, resetButton);
            if (p.dialogs.length !== 1 || !/Reset to defaults/.test(p.dialogs[0])) throw new Error('not the question of the Reset to defaults button: ' + p.dialogs);
        }
        const left = await checked(p);
        if (left.marketing.length || left.oic.length) throw new Error('boxes are still ticked before Save: ' + JSON.stringify(left));
        await confirmLists(p, await pressSave(p, 'owner_private', n), NONE, n + ', after');
        for (const w of Object.keys(ROLE)) await close(await checkRole(w, false, n, sizeName, size, who[w], texts));
    }
    await setLists(p, {marketing: BASIC, oic: BASIC}, `C1, back to the first columns, ${sizeName}`);
}
async function otherPages(p, sizeName) {
    for (const [section, table, at, col] of [['breakdown', 'breakdown', 2, 'Promo'], ['campaigns', 'campaigns', 2, 'Purchases'], ['daily-summary', 'daily_summary', 0, 'CPP']]) {
        const n = `${table} settings, ${sizeName}: `, url = '/owner/column-settings/' + section;
        await part(n + 'Save', async () => {
            const state = () => p.ev(`${row(col)}.querySelectorAll('.role-cell input')[${at}].checked`);
            const value = () => { const v = JSON.parse(savedRow(table + '_cols')); return JSON.stringify(at ? v.visible_by_role.Marketing : v.hidden); };
            await go(p, url);
            await listReady(p);
            const first = await state(), seen = [];
            for (const want of [!first, first]) {
                await click(p, `${row(col)}.querySelectorAll('.role-cell input')[${at}]`);
                const config = await pressSave(p, table, n);
                seen.push(value());
                const same = JSON.stringify(at ? config.visible_by_role.Marketing : config.hidden) === seen.at(-1);
                await go(p, url);
                await listReady(p);
                check(n + `a box ${want ? 'ticked' : 'unticked'}: Save works, its answer is the saved row, and the box is the same after a reload`, same && await state() === want, [same, want, seen]);
            }
            check(n + 'the saved row changed with the box, has no tick of Claude Action, and there are no script errors', seen[0] !== seen[1] && !JSON.stringify(JSON.parse(savedRow(table + '_cols')).visible_by_role).includes('claude_action') && !p.errors.length, [seen, p.errors]);
        });
    }
}

async function main() {
    for (const f of [arg('alpine'), join(arg('tailwind'), 'dist/lib.mjs')]) if (!existsSync(f)) throw new Error('missing: ' + f);
    alpine = readFileSync(arg('alpine'), 'utf8');
    const tw = arg('tailwind').replace(/\\/g, '/'), {compile} = await import('file:///' + tw + '/dist/lib.mjs');
    const compiler = await compile('@import "tailwindcss";', {base: tw, loadStylesheet: async id => (
        {path: '', base: tw, content: readFileSync(`${tw}/${id === 'tailwindcss' ? 'index.css' : id.replace('tailwindcss/', '')}`, 'utf8')})});
    const words = new Set(), walk = d => {
        for (const e of readdirSync(d, {withFileTypes: true})) {
            const f = join(d, e.name);
            if (e.isDirectory()) walk(f);
            else if (f.endsWith('.blade.php')) for (const m of readFileSync(f, 'utf8').matchAll(/[A-Za-z0-9_\-:./[\]%#]+/g)) if (m[0].length < 60) words.add(m[0]);
        }
    };
    for (const d of ['owner', 'components', 'item', 'auth']) walk(join(root, 'resources/views', d));
    css = compiler.build([...words]);

    const db = new DatabaseSync(DB, {readOnly: true});
    const text = page => db.prepare("SELECT action FROM page_day_claude_actions WHERE page_key = ? AND ts_date LIKE '2026-11-28%'").get(page).action;
    const texts = {alpha: text('pahina alpha'), beta: text('pahina beta')};
    db.close();
    if (!texts.alpha.includes('<script>') || !texts.alpha.includes('🚀') || texts.beta.length < 900) throw new Error('not the expected made-up notes');
    const old = savedRow();
    if (!old.includes('"claude_action"') || old.includes(TICK)) throw new Error('the old lists are not there');

    const who = {};
    for (const w of ['ceo', 'marketing', 'oic']) who[w] = await signIn(w);
    check('the three made-up accounts signed in on the real login page', true);

    for (const [sizeName, size] of SIZES) {
        const p = await tab(who.ceo, size, SETTINGS);
        await listReady(p);
        const b = await boxes(p, 'Claude Action');
        if (sizeName === 'desktop') check('desktop: old lists that hold claude_action start unticked, and the boxes are not locked',
            b && ['oic', 'marketing'].every(w => !b[w].on && !b[w].locked), b);
        for (const [label, want] of [['Marketing only', {marketing: true, oic: false}], ['OIC only', {marketing: false, oic: true}], ['both', {marketing: true, oic: true}], ['neither', {marketing: false, oic: false}]]) {
            await setTicks(p, want, `${label}, settings, ${sizeName}`);
            const locked = [];
            for (const l of ['Claude Reason (CEO)', 'CEO Action', 'CEO Reason']) locked.push([l, await boxes(p, l)]);
            check(`${label}, settings, ${sizeName}: the other three stay locked and unticked, with no script errors`, locked.every(([, x]) => x && ['oic', 'marketing'].every(w => x[w].locked && !x[w].on)) && !p.errors.length, [locked, p.errors]);
            if (label === 'Marketing only') { await show(p, row('Claude Action')); await shot(p, `339-settings-marketing-ticked-${sizeName}.png`); }
            await go(p, '/owner/column-settings/breakdown');
            await listReady(p);
            const bd = await boxes(p, 'Claude Action (CEO)');
            check(`${label}, Breakdown settings, ${sizeName}: "Claude Action (CEO)" stays locked and unticked`, bd && ['oic', 'marketing'].every(w => bd[w].locked && !bd[w].on) && !await boxes(p, 'Claude Action'), bd);

            for (const w of ['marketing', 'oic']) {
                await part(`${label}, ${w}, ${sizeName}`, async () => {
                const t = await checkRole(w, want[w], label, sizeName, size, who[w], texts);
                if (label === (w === 'marketing' ? 'Marketing only' : 'OIC only')) {
                    await show(t, `document.querySelector('td [x-text="row.claude_action"]').closest('td')`);
                    await shot(t, `339-${w}-ticked-${sizeName}.png`);
                }
                if (w === 'marketing' && label === 'both') await extras(t, `both, marketing (ticked), ${sizeName}: `, size, who.marketing, texts);
                await close(t);
                });
            }
            if (label === 'Marketing only' || label === 'neither') await part(`${label}, CEO, ${sizeName}`, () => ceoChecks(label, want.marketing, sizeName, size, who.ceo, texts));
        }
        await part(`open tab, ${sizeName}`, () => openTab(p, sizeName, size, who.marketing, texts));
        await part(`defaults, ${sizeName}`, () => defaults(p, sizeName, size, who, texts));
        await part(`C1, ${sizeName}`, () => c1(p, sizeName, size, who, texts));
        await otherPages(p, sizeName);
        await close(p);
    }
}

/** This script's own parts, on two made-up pages of a small server: no page of the app is opened. */
async function selfTest() {
    const html = `<!doctype html><body style="margin:0"><div x-data="other()"><button class="save-btn" onclick="hit('target')">Save target %</button></div><div style="height:1500px"></div>
        <div x-data="sectionState('a')"><input name="t"><button class="save-btn" onclick="hit('save');fetch('/api',{method:'POST'})">Save</button></div>
        <div style="position:relative;height:60px"><button id="covered" onclick="hit('covered')">x</button><div style="position:absolute;inset:0;background:#eee"></div></div>
        <div data-ow-fit><table><thead><tr><th>Page</th><th>Action</th><th>Claude Action</th></tr></thead><tbody class="page-row-tbody"><tr><td>Pahina Alpha</td>
        <template><td>not a cell</td></template><td>wrong</td><td><span x-text="row.claude_action">right</span></td></tr></tbody></table></div>
        <button id="hang" onclick="fetch('/hang')">hang</button><a id="away" href="/next?away" onclick="fetch('/hang')">away</a>
        <form action="/next" onsubmit="return confirm('sure?')"><button id="ask">ask</button></form><script>window.hits=[];function hit(n){hits.push(n)}</script>`;
    const server = createServer((q, r) => {
        if (q.url === '/hang') return;
        const api = q.url === '/api';
        r.setHeader('Content-Type', api ? 'application/json' : 'text/html; charset=utf-8');
        r.end(api ? '{"ok":true}' : q.url.startsWith('/next') ? '<p>next page' : html);
    });
    await new Promise(ok => server.listen(8339, '127.0.0.1', ok));
    for (const [name, size] of SIZES) {
        const {browserContextId} = await cdp.send('Target.createBrowserContext'), p = await tab(browserContextId, size, '/start');
        p.bodies.length = 0;
        await click(p, SAVE);
        await settle(p);
        check(`selftest ${name}: the click reaches only the list's own Save button`, (await p.ev('hits.join()')) === 'save', await p.ev('hits'));
        check(`selftest ${name}: the answer of the POST is captured`, p.bodies.some(b => b.method === 'POST' && b.status === 200 && b.body === '{"ok":true}'), p.bodies);
        await type(p, `document.querySelector('input[name="t"]')`, 'señorita');
        check(`selftest ${name}: typing`, await p.ev(`document.querySelector('input').value`) === 'señorita');
        let refused = false;
        try { await click(p, `document.querySelector('#covered')`); } catch (e) { refused = /something else/.test(e.message); }
        check(`selftest ${name}: a covered button is refused, not clicked`, refused && !(await p.ev('hits')).includes('covered'), await p.ev('hits'));
        check(`selftest ${name}: the cell under the header is read, not the one beside it`, (await look(p)).rows['Pahina Alpha']?.text === 'right', (await look(p)).rows);
        await click(p, `document.querySelector('#hang')`);
        await settle(p);
        check(`selftest ${name}: a request that never ends is named, and fails captured()`, p.stuck.length === 1 && p.stuck[0].endsWith('/hang') && !captured(p), p.stuck);
        p.stuck.length = 0;
        await clickAway(p, `document.querySelector('#away')`);
        check(`selftest ${name}: after a page change, its unfinished request isn't waited for, but is recorded`, !p.open.size && !p.stuck.length && (p.gone.some(u => u.endsWith('/hang')) || p.bodies.some(b => b.url.endsWith('/hang') && b.body === null)), [p.gone, p.stuck, p.bodies.map(b => [b.url, b.why])]);
        await go(p, '/start');
        await clickAway(p, `document.querySelector('#ask')`);
        check(`selftest ${name}: a form with a question loads the next page, and its body is captured`, p.dialogs.length === 1 && p.bodies.some(b => b.url.includes('/next') && b.body === '<p>next page'), [p.dialogs, p.bodies]);
        await close(p);
    }
    server.closeAllConnections();
    server.close();
}

let code = 0;
try {
    for (const url of [BASE, 'http://127.0.0.1:9339/json/version']) {
        let used = true;
        try { await fetch(url); } catch (e) { used = false; }
        if (used) throw new Error('already in use: ' + url);
    }
    rmSync(join(work, 'chrome'), {recursive: true, force: true});
    if (!selftest) { start(PHP, ['-S', '127.0.0.1:8339', '-t', join(root, 'public'), join(root, 'tests/perf/serve339.php')]); await up(BASE + '/up'); }
    start(CHROME, ['--headless=new', '--remote-debugging-port=9339', '--user-data-dir=' + join(work, 'chrome'), '--no-first-run', '--disable-gpu',
        '--host-resolver-rules=MAP * ~NOTFOUND , EXCLUDE 127.0.0.1', 'about:blank']);
    cdp = await Cdp.connect((await (await up('http://127.0.0.1:9339/json/version')).json()).webSocketDebuggerUrl);
    await (selftest ? selfTest() : main());
    console.log('FINISHED');
} catch (e) {
    code = e instanceof TickError ? 3 : 2;
    results.push({name: e.message, result: code === 3 ? 'STOPPED: TICK NOT CONFIRMED' : 'STOPPED: CHECKER FAILED'});
    save();
    console.log(`${results.at(-1).result}: ${e.stack}`);
}
const count = r => results.filter(x => x.result === r).length;
console.log(`${count('PASS')} passed, ${count('FAIL')} failed, ${count('NOT RUN')} not run. Outside addresses blocked: ${[...outside].join(', ') || 'none'}`);
if (cdp) await Promise.race([cdp.send('Browser.close').catch(() => {}), sleep(2000)]);
stop();
process.exit(code || (count('FAIL') ? 1 : 0));
