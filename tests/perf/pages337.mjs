#!/usr/bin/env node
// Spec 337: the speed and load runs of the chatbot pages list on the throwaway MySQL of tests/perf/pages336.php (made-up
// data only; see that file for starting, seeding and removing it). The base code runs from its own folder (a worktree of
// 4bb74a00 with its own vendor), and the new code from this project: two sets of PHP processes that share one database and
// one cache, so a difference is only the code.
//   node tests/perf/pages337.mjs speed <cold|expired|repeat> <rounds> [--base=folder]   adds rounds to the results file
//   node tests/perf/pages337.mjs delay <rounds> [--base=folder]                         the first answer with a 5 s step
//   node tests/perf/pages337.mjs people <count> [--base=folder]                         people opening the page at once
//   node tests/perf/pages337.mjs report                                                 averages, maximums and counts
// Run one at a time. It never gives a median: average, maximum, and how many took over 10, 30 and 60 s.
import {spawn} from 'node:child_process';
import {appendFileSync, existsSync, readFileSync} from 'node:fs';
import {createInterface} from 'node:readline';
import {join, dirname} from 'node:path';
import {fileURLToPath} from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const work = join(root, 'storage', 'framework', 'testing', 'perf336');
const results = join(work, 'results337.jsonl');
const peopleResults = join(work, 'people337.jsonl');
const args = process.argv.slice(2).filter(a => !a.startsWith('--'));
const base = (process.argv.find(a => a.startsWith('--base=')) || '').slice(7) || join(root, 'storage', 'framework', 'testing', 'base337');
const PHP = process.env.PHP || 'C:/Users/Forbeast/.config/herd/bin/php84/php.exe';
const started = [];

class Worker {
    constructor(code = '') {
        this.p = spawn(PHP, ['-d', 'memory_limit=1G', join(root, 'tests', 'perf', 'pages337.php'), 'worker'], {env: {...process.env, PAGES337_CODE: code}, stdio: ['pipe', 'pipe', 'inherit']});
        started.push(this.p);
        this.wait = [];
        createInterface({input: this.p.stdout}).on('line', l => {
            let v;
            try { v = JSON.parse(l); } catch (e) { console.error('worker: ' + l.slice(0, 300)); return; }
            this.wait.shift()?.(v);
        });
        this.p.on('exit', () => { for (const w of this.wait) w({error: 'the worker stopped'}); });
        this.ready = new Promise(r => this.wait.push(r));
    }
    async do(cmd) {
        const got = new Promise(r => this.wait.push(r));
        this.p.stdin.write(JSON.stringify(cmd) + '\n');
        const v = await got;
        if (v.error) throw new Error(v.error);
        return v;
    }
    async end() { this.p.stdin.end(); await new Promise(r => this.p.once('exit', r)); }
}
const make = async (n, code) => { const w = Array.from({length: n}, () => new Worker(code)); await Promise.all(w.map(x => x.ready)); return w; };
process.on('exit', () => { for (const p of started) if (p.exitCode === null) p.kill(); });

const batches = pages => Array.from({length: Math.ceil(pages.length / 5)}, (_, i) => pages.slice(i * 5, i * 5 + 5));
const save = row => { appendFileSync(results, JSON.stringify(row) + '\n'); };
const sum = (rows, k) => rows.reduce((a, r) => a + r[k], 0);

/** Every new ads request of one person, one at a time, as the page sends them. */
async function newAds(w, pages, request = (x, o) => x.do({do: 'request', what: 'new_ads', ...o})) {
    const out = [];
    let left = pages.map(p => ({p, asked: 0, at: 0}));
    while (left.length) {
        const now = Date.now(), ready = left.filter(x => x.at <= now).slice(0, 5);
        if (!ready.length) { await new Promise(r => setTimeout(r, Math.max(1, Math.min(...left.map(x => x.at)) - now))); continue; }
        const r = await request(w, {pages: ready.map(x => x.p)});
        out.push(r);
        for (const x of ready) {
            const status = r.answer?.[x.p]?.status;
            if (status === 'pending' && ++x.asked < 6) x.at = Date.now() + 5000; else { x.status = status; left = left.filter(y => y !== x); }
        }
    }
    return out;
}

async function speed(state, rounds) {
    const [[old], [a, b]] = await Promise.all([make(1, base), make(2)]);
    const pages = (await a.do({do: 'ad_pages'})).pages;
    // Not counted: the classes are loaded, and the cache is filled.
    await old.do({do: 'request', what: 'full'});
    for (const what of ['first', 'full', 'stats', 'checks']) for (const w of [a, b]) await w.do({do: 'request', what});
    for (const w of [a, b]) await newAds(w, pages);
    for (const w of [old, a, b]) await w.do({do: 'keys'});
    await a.do({do: 'prepare', state: 'cold'});
    await old.do({do: 'request', what: 'full'});
    await a.do({do: 'keys'});

    const one = (w, what) => async () => [await w.do({do: 'request', what})];
    const kinds = {
        'base full': one(old, 'full'), 'new first': one(a, 'first'), 'new full': one(a, 'full'), 'new stats': one(a, 'stats'), 'new checks': one(a, 'checks'),
        'new ads, all requests': () => newAds(a, pages),
        'new, every value shown': async () => {
            const t = performance.now();
            const first = await a.do({do: 'request', what: 'first'});
            const [stats, checks] = await Promise.all([a.do({do: 'request', what: 'stats'}), b.do({do: 'request', what: 'checks'})]);
            const ads = await newAds(a, pages);
            return Object.assign([first, stats, checks, ...ads], {wall: performance.now() - t});
        },
    };
    const names = Object.keys(kinds);
    // The order changes with every round, and a new run goes on from the rounds already saved.
    const before = existsSync(results) ? readFileSync(results, 'utf8').trim().split('\n').map(l => JSON.parse(l)).filter(r => r.state === state && r.kind === names[0]).length : 0;
    for (let i = before; i < before + rounds; i++) {
        for (let k = 0; k < names.length; k++) {
            const kind = names[(i + k) % names.length];
            await a.do({do: 'prepare', state});
            const rows = await kinds[kind]();
            if (rows.some(r => r.status !== 200)) throw new Error(kind + ': ' + JSON.stringify(rows.find(r => r.status !== 200)));
            const statuses = rows.flatMap(r => Object.values(r.answer || {}).map(x => x.status));
            save({state, kind, ms: rows.wall ?? sum(rows, 'ms'), queries: sum(rows, 'queries'), query_ms: sum(rows, 'query_ms'), rows: sum(rows, 'rows'), cache_calls: sum(rows, 'cache_calls'),
                settings_calls: sum(rows, 'settings_calls'), settings_queries: sum(rows, 'settings_queries'), fill_locks: sum(rows, 'fill_locks'), peak_mb: Math.max(...rows.map(r => r.peak_mb)), kb: sum(rows, 'kb'),
                requests: rows.length, not_ok: statuses.filter(s => s !== 'ok').length});
            if (kind === 'new ads, all requests') for (const r of rows) save({state, kind: 'new ads, one request', ...Object.fromEntries(Object.entries(r).filter(([k2]) => k2 !== 'answer')), requests: 1, not_ok: 0});
        }
        process.stderr.write(`${state} round ${i + 1} (this run: ${i - before + 1} of ${rounds})\n`);
    }
    for (const w of [old, a, b]) await w.end();
}

async function delay(rounds) {
    const [[old], [a]] = await Promise.all([make(1, base), make(1)]);
    await old.do({do: 'request', what: 'full'});
    await a.do({do: 'request', what: 'first'});
    for (let i = 0; i < rounds; i++) {
        for (const [kind, w, what] of i % 2 ? [['new first', a, 'first'], ['base full', old, 'full']] : [['base full', old, 'full'], ['new first', a, 'first']]) {
            for (const d of [0, 5]) {
                await a.do({do: 'prepare', state: 'cold'});
                const r = await w.do({do: 'request', what, delay: d});
                save({state: 'cold, step of ' + d + ' s', kind, ...Object.fromEntries(Object.entries(r).filter(([k]) => k !== 'answer')), requests: 1, not_ok: 0});
            }
        }
        process.stderr.write(`delay round ${i + 1} of ${rounds}\n`);
    }
    for (const w of [old, a]) await w.end();
}

async function people(count) {
    const monitor = (await make(1))[0];
    const run = async (name, workers, person) => {
        await monitor.do({do: 'prepare', state: 'cold'});
        for (const w of workers) { await w.do({do: 'calculated'}).catch(() => {}); await w.do({do: 'disconnect'}); }
        let open = 0, most = 0;
        const request = async (w, o) => {
            most = Math.max(most, ++open);
            try { return await w.do({do: 'request', disconnect: true, ...o}); } finally { open--; }
        };
        await monitor.do({do: 'flush_status'});
        const t = performance.now();
        const times = await Promise.all(Array.from({length: count}, (_, i) => person(i, request, () => performance.now() - t)));
        const total = performance.now() - t;
        const max = (await monitor.do({do: 'connections'})).max;
        const calculated = (await Promise.all(workers.map(w => w.do({do: 'calculated'}).catch(() => ({list: []}))))).flatMap(r => r.list).sort((x, y) => x[1] - y[1]);
        const overlaps = calculated.filter((x, i) => calculated.slice(0, i).some(y => y[0] === x[0] && y[2] > x[1]));
        // At the base there is no such count: every request calculates every page on its own.
        if (name === 'new' && !calculated.length) throw new Error('no new ads calculation was recorded, so the overlaps prove nothing');
        appendFileSync(peopleResults, JSON.stringify({name, first: times.map(x => x.first), all: times.map(x => x.all), most, connections: max - 1, calculated: calculated.length, overlaps: overlaps.length}) + '\n');
        const show = v => v.map(x => Math.round(x));
        console.log(`${name}, ${count} people, cold: first list ${show(times.map(x => x.first)).join(', ')} ms; every value ${show(times.map(x => x.all)).join(', ')} ms; total ${Math.round(total)} ms`);
        console.log(`   most web requests at once: ${most}; most database connections at once: ${max - 1} (without the one that measures); new ads calculations: ${calculated.length} for `
            + `${new Set(calculated.map(x => x[0])).size} pages; the same page at the same time: ${overlaps.length}`);
        const statuses = {};
        for (const x of times) for (const [k, n] of Object.entries(x.statuses || {})) statuses[k] = (statuses[k] || 0) + n;
        if (Object.keys(statuses).length) console.log('   new ads answers: ' + JSON.stringify(statuses));
    };
    const olds = await make(count, base);
    for (const w of olds) await w.do({do: 'request', what: 'full'});
    await run('base full', olds, async (i, request, now) => { await request(olds[i], {what: 'full'}); const t = now(); return {first: t, all: t}; });
    for (const w of olds) await w.end();

    const news = await make(count * 2);
    const pages = (await news[0].do({do: 'ad_pages'})).pages;
    for (const w of news) for (const what of ['first', 'stats', 'checks']) await w.do({do: 'request', what});
    await run('new', news, async (i, request, now) => {
        const a = news[i * 2], b = news[i * 2 + 1], statuses = {};
        await request(a, {what: 'first'});
        const first = now();
        await Promise.all([request(a, {what: 'stats'}), request(b, {what: 'checks'})]);
        const got = await newAds(a, pages, (w, o) => request(w, {what: 'new_ads', ...o}));
        for (const r of got) for (const v of Object.values(r.answer)) statuses[v.status] = (statuses[v.status] || 0) + 1;
        return {first, all: now(), statuses};
    });
    for (const w of [...news, monitor]) await w.end();
}

function report() {
    const rows = existsSync(results) ? readFileSync(results, 'utf8').trim().split('\n').map(l => JSON.parse(l)) : [];
    const groups = new Map();
    for (const r of rows) { const k = r.state + ' | ' + r.kind; if (!groups.has(k)) groups.set(k, []); groups.get(k).push(r); }
    const avg = (g, k) => sum(g, k) / g.length, f = v => Math.round(v).toLocaleString('en-US');
    console.log('| Case | Code and request | Loads | Average ms | Maximum ms | Over 10 / 30 / 60 s | Queries | Query ms | Rows examined | Cache calls | Settings cache calls / queries / fill lock tries | Peak MB |');
    console.log('|---|---|---|---|---|---|---|---|---|---|---|---|');
    for (const [k, g] of groups) {
        const over = s => g.filter(r => r.ms > s * 1000).length;
        console.log(`| ${k} | ${g.length} | ${f(avg(g, 'ms'))} | ${f(Math.max(...g.map(r => r.ms)))} | ${over(10)} / ${over(30)} / ${over(60)} | ${f(avg(g, 'queries'))} | ${f(avg(g, 'query_ms'))} | ${f(avg(g, 'rows'))} | `
            + `${f(avg(g, 'cache_calls'))} | ${f(avg(g, 'settings_calls'))} / ${f(avg(g, 'settings_queries'))} / ${f(avg(g, 'fill_locks'))} | ${f(Math.max(...g.map(r => r.peak_mb)))} |${sum(g, 'not_ok') ? ' not ok: ' + sum(g, 'not_ok') : ''}`);
    }
}

function peopleReport() {
    const runs = readFileSync(peopleResults, 'utf8').trim().split('\n').map(l => JSON.parse(l)), f = v => Math.round(v).toLocaleString('en-US');
    for (const name of new Set(runs.map(r => r.name))) {
        const g = runs.filter(r => r.name === name);
        for (const what of ['first', 'all']) {
            const ms = g.flatMap(r => r[what]), over = s => ms.filter(v => v > s * 1000).length;
            console.log(`${name}, ${what === 'first' ? 'first list' : 'every value'}: ${g.length} runs, ${ms.length} loads, average ${f(ms.reduce((a, b) => a + b, 0) / ms.length)} ms, maximum ${f(Math.max(...ms))} ms, over 10/30/60 s: ${over(10)}/${over(30)}/${over(60)}`);
        }
        console.log(`   most web requests at once ${Math.max(...g.map(r => r.most))}, most database connections at once ${Math.max(...g.map(r => r.connections))}, calculations ${g.map(r => r.calculated).join(', ')}, same page at the same time ${g.map(r => r.overlaps).join(', ')}`);
    }
}

const [cmd, x, y] = args;
const run = {speed: () => speed(x, Number(y)), delay: () => delay(Number(x)), people: () => people(Number(x)), report: async () => report(), 'people-report': async () => peopleReport()}[cmd];
if (!run) { console.log('speed <cold|expired|repeat> <rounds> | delay <rounds> | people <count> | report | people-report'); process.exit(1); }
run().then(() => process.exit(0), e => { console.error(e); process.exit(1); });
