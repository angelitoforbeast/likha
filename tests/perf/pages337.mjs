#!/usr/bin/env node
// Spec 337 (amendment 1): the speed and load runs of the chatbot pages list on the throwaway MySQL of
// tests/perf/pages336.php (made-up data only; see that file for starting, seeding and removing it). The base code runs from
// its own folder (a worktree of 4bb74a00 with its own vendor), and the new code from this project: two sets of PHP
// processes that share one database and one cache, so a difference is only the code.
//
// Each person runs the page's REAL ListParts, read from resources/views/chatbot/index.blade.php: its order, shuffle, waits,
// tries, limits and aborts. Only the things around it are made here: the request goes to a PHP process, which goes on
// working after the browser stops waiting (as PHP does), and the first 6 pages of the list count as "on the screen".
//   node tests/perf/pages337.mjs one <cold|expired|repeat> <loads>
//   node tests/perf/pages337.mjs five <cold|expired> <runs of five people> [--hold=stats|checks]   (--hold: that part takes 20 s more)
//   node tests/perf/pages337.mjs slow <seconds per uncached page> <people> <runs>
//   node tests/perf/pages337.mjs preload <seconds> <people> <runs>    each preload() of a new ads request that isn't cached takes that much longer
//   node tests/perf/pages337.mjs lock <runs>            two pages have a 25 s lock that nobody releases
//   node tests/perf/pages337.mjs delay <rounds>         the first answer with a 5 s step
//   node tests/perf/pages337.mjs report
// Options: --base=folder. Run one at a time. It never gives a median: average, maximum, and how many took over 10, 30 and 60 s.
import {spawn} from 'node:child_process';
import {appendFileSync, existsSync, readFileSync} from 'node:fs';
import {createInterface} from 'node:readline';
import {join, dirname} from 'node:path';
import {fileURLToPath} from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const work = join(root, 'storage', 'framework', 'testing', 'perf336');
const results = join(work, 'runs337.jsonl');
const args = process.argv.slice(2).filter(a => !a.startsWith('--'));
const option = name => (process.argv.find(a => a.startsWith('--' + name + '=')) || '').slice(name.length + 3);
const base = option('base') || join(root, 'storage', 'framework', 'testing', 'base337');
const PHP = process.env.PHP || 'C:/Users/Forbeast/.config/herd/bin/php84/php.exe';
const ON_SCREEN = 6, HOLD = 20, LIMIT_60 = 240;
const started = [];

// The page's own code, not a copy of it.
const view = readFileSync(join(root, 'resources', 'views', 'chatbot', 'index.blade.php'), 'utf8');
const block = name => {
    const m = view.match(new RegExp('// ' + name + ':start([\\s\\S]*?)// ' + name + ':end'));
    if (!m || m[1].includes('{{') || m[1].includes('@json')) throw new Error(name + ' cannot be read from the page');
    return m[1];
};
const ListParts = new Function(block('late-cells') + block('list-parts') + '\nreturn ListParts;')();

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
process.on('exit', () => { for (const p of started) if (p.exitCode === null) p.kill(); });

/** PHP processes that take one request each, like PHP-FPM. A request waits for a free one (that wait counts as time). */
class Pool {
    static async make(n, code) {
        const pool = new Pool();
        pool.all = Array.from({length: n}, () => new Worker(code));
        await Promise.all(pool.all.map(w => w.ready));
        pool.free = [...pool.all];
        pool.queue = [];
        pool.reset();
        return pool;
    }
    reset() { this.open = 0; this.most = 0; this.waited = 0; }
    async request(cmd) {
        if (!this.free.length) { this.waited++; await new Promise(r => this.queue.push(r)); }
        const w = this.free.pop();
        this.most = Math.max(this.most, ++this.open);
        try {
            return await w.do({do: 'request', disconnect: true, ...cmd});
        } finally {
            this.open--;
            this.free.push(w);
            this.queue.shift()?.();
        }
    }
    /** Nothing is running any more, also not a request that its browser gave up on. */
    async idle() { while (this.open || this.queue.length) await new Promise(r => setTimeout(r, 20)); }
    async every(cmd) { return Promise.all(this.all.map(w => w.do(cmd))); }
    async end() { await Promise.all(this.all.map(w => w.end())); }
}

/** One person opens the page: the first list, then ListParts until no value says Calculating... (the missing Checks are not run). */
async function person(pool, t0, opts) {
    const now = () => performance.now() - t0, sent = [], answers = {};
    let queueAt = null, slept = 0, done;
    const first = await pool.request({what: 'first'});
    const firstAt = now(), pages = first.list.map(([p]) => p), ad = first.list.filter(([, reply]) => reply === 'ad').map(([p]) => p);
    const screen = new Set(pages.slice(0, ON_SCREEN)), shown = new Map();
    const finished = new Promise(r => { done = r; });
    const parts = ListParts.create({
        ask: (part, names, signal) => {
            sent.push([now(), part]);
            return Promise.race([
                pool.request({what: part, pages: names, ...(opts.hold === part ? {hold: HOLD} : {}), ...(opts.slow ? {slow: opts.slow} : {}), ...(opts.preload ? {preload: opts.preload} : {})}).then(r => {
                    slept += r.slept || 0;
                    if (part === 'new_ads') for (const a of Object.values(r.answer || {})) answers[a.status] = (answers[a.status] || 0) + 1;
                    return {ok: r.status === 200, status: r.status, data: r.answer};
                }),
                new Promise((_, no) => signal.addEventListener('abort', () => no(new Error('aborted')))),
            ]);
        },
        sleep: ms => new Promise(r => setTimeout(r, ms)),
        now, random: Math.random,
        groups: () => p => screen.has(p) ? 0 : 1,
        pages: () => pages,
        queue: () => { queueAt ??= now(); },
        got: (part, data) => { if (part === 'stats') return pages.some(p => !ListParts.of(data, p)); },
        gotAds: p => shown.set(p, now()),
        changed: () => {
            const s = parts.state;
            if (s.stats !== 'wait' && s.checks !== 'wait' && ![...s.ads.values()].includes('wait')) done();
        },
    });
    parts.begin(ad)();
    await finished;
    const all = now(), s = parts.state;

    return {first: firstAt, all, sent, answers, slept, finished: shown.size, shown: Object.fromEntries(shown), queueAt, adPages: ad.length,
        unavailable: [...s.ads.values()].filter(v => v === 'failed').length, failedParts: ['stats', 'checks'].filter(p => s[p] === 'failed'), gap: s.gap};
}

/** The most entries in any 60 s. */
const in60 = times => { const t = [...times].sort((a, b) => a - b); let most = 0, from = 0; for (let i = 0; i < t.length; i++) { while (t[i] - t[from] >= 60000) from++; most = Math.max(most, i - from + 1); } return most; };

async function setup(count) {
    const old = await Pool.make(Math.max(1, count), base), pool = await Pool.make(count * 4), monitor = new Worker();
    await monitor.ready;
    // Not counted: the classes of every process are loaded, the caches are filled, and the keys of the new ads caches are kept.
    await old.every({do: 'request', what: 'full'});
    const ads = (await pool.all[0].do({do: 'ad_pages'})).pages;
    for (const what of ['first', 'stats', 'checks']) await pool.every({do: 'request', what});
    await pool.every({do: 'request', what: 'new_ads', pages: ads.slice(0, 5)});
    await monitor.do({do: 'prepare', state: 'cold'});
    await old.all[0].do({do: 'request', what: 'full'});
    for (const w of [...old.all, ...pool.all]) await w.do({do: 'keys'});

    return {old, pool, monitor};
}

/** One run: people open the page at the same moment. code: base (one full answer each) or new. */
async function run({old, pool, monitor}, code, count, state, opts = {}) {
    const use = code === 'base' ? old : pool;
    await use.idle();
    await monitor.do({do: 'prepare', state});
    if (opts.lock) await monitor.do({do: 'lock', pages: opts.lock});
    if (code === 'new') await pool.every({do: 'calculated'});
    for (const w of [...old.all, ...pool.all]) await w.do({do: 'disconnect'});
    use.reset();
    await monitor.do({do: 'flush_status'});
    const t0 = performance.now();
    const people = await Promise.all(Array.from({length: count}, async () => {
        if (code === 'new') return person(pool, t0, opts);
        await old.request({what: 'full'});
        const t = performance.now() - t0;
        return {first: t, all: t};
    }));
    await use.idle();
    const connections = (await monitor.do({do: 'connections'})).max - 1; // without the monitor's own
    const row = {code, count, state, hold: opts.hold || '', slow: opts.slow || 0, preload: opts.preload || 0, lock: opts.lock ? opts.lock.length : 0, first: people.map(p => p.first), all: people.map(p => p.all),
        most: use.most, connections, waitedForWorker: use.waited};
    if (code === 'new') {
        const calculated = (await pool.every({do: 'calculated'})).flatMap(r => r.list).sort((x, y) => x[1] - y[1]);
        if (!calculated.length) throw new Error('no new ads calculation was recorded, so the overlaps prove nothing');
        const overlaps = calculated.filter((x, i) => calculated.slice(0, i).some(y => y[0] === x[0] && y[2] > x[1])).length;
        const answers = {};
        for (const p of people) for (const [k, n] of Object.entries(p.answers)) answers[k] = (answers[k] || 0) + n;
        const times = p => p.sent.map(([t]) => t);
        Object.assign(row, {calculated: calculated.length, overlaps, answers, finished: people.map(p => p.finished), adPages: people.map(p => p.adPages), slept: people.map(p => p.slept), unavailable: people.map(p => p.unavailable), failedParts: people.flatMap(p => p.failedParts), gaps: people.filter(p => p.gap).length,
            requests: people.map(p => p.sent.length), in60: Math.max(...people.map(p => in60(times(p)))), in60OneLogin: in60(people.flatMap(times)), queueStarted: people.filter(p => p.queueAt !== null).length,
            ...(opts.lock ? {locked: people.map(p => opts.lock.map(x => p.shown[x] ?? null))} : {})});
    }
    appendFileSync(results, JSON.stringify(row) + '\n');
    console.error(`${code} x${count} ${state}${row.hold ? ' hold ' + row.hold : ''}${row.slow ? ' slow ' + row.slow : ''}${row.preload ? ' preload ' + row.preload : ''}${row.lock ? ' lock' : ''}: first ${row.first.map(Math.round)}; all ${row.all.map(Math.round)}`
        + (code === 'new' ? `; finished ${row.finished} of ${row.adPages}; unavailable ${row.unavailable}; slow preloads ${row.slept}; requests ${row.requests}; answers ${JSON.stringify(row.answers)}` : ''));
}

const compare = async (count, state, runs, opts = {}) => {
    const all = await setup(count);
    for (let i = 0; i < runs; i++) for (const code of i % 2 ? ['new', 'base'] : ['base', 'new']) await run(all, code, count, state, opts);
    for (const p of [all.old, all.pool, all.monitor]) await p.end();
};
const only = async (count, state, runs, opts) => {
    const all = await setup(count);
    const ads = (await all.pool.all[0].do({do: 'ad_pages'})).pages;
    for (let i = 0; i < runs; i++) await run(all, 'new', count, state, typeof opts === 'function' ? opts(ads) : opts);
    for (const p of [all.old, all.pool, all.monitor]) await p.end();
};

async function delay(rounds) {
    const all = await setup(1);
    for (let i = 0; i < rounds; i++) {
        for (const [code, pool, what] of i % 2 ? [['new', all.pool, 'first'], ['base', all.old, 'full']] : [['base', all.old, 'full'], ['new', all.pool, 'first']]) {
            for (const d of [0, 5]) {
                await all.monitor.do({do: 'prepare', state: 'cold'});
                const t = performance.now();
                await pool.request({what, delay: d});
                const ms = performance.now() - t;
                appendFileSync(results, JSON.stringify({code, count: 1, state: 'cold, a step of ' + d + ' s', hold: '', slow: 0, lock: 0, first: [ms], all: []}) + '\n');
            }
        }
    }
    for (const p of [all.old, all.pool, all.monitor]) await p.end();
}

function report() {
    const rows = existsSync(results) ? readFileSync(results, 'utf8').trim().split('\n').map(l => JSON.parse(l)) : [];
    const groups = new Map();
    for (const r of rows) {
        const k = JSON.stringify([r.count + (r.count === 1 ? ' person' : ' people') + ', ' + r.state + (r.hold ? ', ' + r.hold + ' held for ' + HOLD + ' s' : '') + (r.slow ? ', ' + r.slow + ' s per uncached page' : '') + (r.preload ? ', ' + r.preload + ' s more per uncached preload()' : '') + (r.lock ? ', two leftover locks' : ''), r.code]);
        if (!groups.has(k)) groups.set(k, []);
        groups.get(k).push(r);
    }
    const f = v => Math.round(v).toLocaleString('en-US'), over = (ms, s) => ms.filter(v => v > s * 1000).length;
    const line = ms => ms.length ? `${ms.length} | ${f(ms.reduce((a, b) => a + b, 0) / ms.length)} | ${f(Math.max(...ms))} | ${over(ms, 10)} / ${over(ms, 30)} / ${over(ms, 60)}` : null;
    console.log('| Case | Code | What | Loads | Average ms | Maximum ms | Over 10 / 30 / 60 s |\n|---|---|---|---|---|---|---|');
    for (const [k, g] of groups) {
        const [name, code] = JSON.parse(k);
        for (const what of code === 'base' ? ['first'] : ['first', 'all']) {
            const l = line(g.flatMap(r => r[what]));
            if (l) console.log(`| ${name} | ${code} | ${code === 'base' ? 'full answer (the list and every value)' : what === 'first' ? 'first list' : 'every value'} | ${l} |`);
        }
    }
    console.log('\n| Case | Code | Runs | Most web requests at once | Most database connections at once | `pending` answers (all answers) | Pages `Unavailable` | Failed parts / gaps | Calculations, same page at the same time | Requests per person | Most extra requests in 60 s: one person / all on one login (limit ' + LIMIT_60 + ') |\n|---|---|---|---|---|---|---|---|---|---|---|');
    for (const [k, g] of groups) {
        const [name, code] = JSON.parse(k), most = key => Math.max(...g.map(r => r[key] ?? 0)), total = key => g.reduce((a, r) => a + (r[key] ?? 0), 0);
        if (g[0].most === undefined) continue;
        const answers = {};
        for (const r of g) for (const [s, n] of Object.entries(r.answers || {})) answers[s] = (answers[s] || 0) + n;
        console.log(`| ${name} | ${code} | ${g.length} | ${most('most')} | ${most('connections')} | ` + (code === 'base' ? '- | - | - | - | - | - |'
            : `${answers.pending || 0} (${JSON.stringify(answers)}) | ${g.flatMap(r => r.unavailable).reduce((a, b) => a + b, 0)} | ${g.flatMap(r => r.failedParts).length} / ${total('gaps')} | ${total('calculated')}, ${total('overlaps')} | `
                + `${Math.min(...g.flatMap(r => r.requests))} to ${Math.max(...g.flatMap(r => r.requests))} | ${most('in60')} / ${most('in60OneLogin')} |`)
            + (total('waitedForWorker') ? ' waited for a free process: ' + total('waitedForWorker') : ''));
    }
    for (const r of rows.filter(r => r.preload)) console.log(`\nSlow preload(), ${r.count} at once: new ads finished ${r.finished.join(', ')} (of ${r.adPages.join(', ')}); Unavailable ${r.unavailable.join(', ')}; requests ${r.requests.join(', ')}; slow preloads ${r.slept.join(', ')}; every value after ${r.all.map(f).join(', ')} ms`);
    const locked = rows.filter(r => r.locked);
    if (locked.length) console.log('\nThe two pages with a leftover 25 s lock were shown after (ms): ' + locked.map(r => r.locked.map(p => p.map(v => v === null ? 'never' : f(v)).join(' and ')).join('; ')).join(' | '));
}

const [cmd, x, y, z] = args;
const run1 = {
    one: () => compare(1, x, Number(y)), five: () => compare(5, x, Number(y), {hold: option('hold')}),
    slow: () => only(Number(y), 'cold', Number(z), {slow: Number(x)}), preload: () => only(Number(y), 'cold', Number(z), {preload: Number(x)}), lock: () => only(1, 'cold', Number(x), ads => ({lock: [ads[10], ads[40]]})),
    delay: () => delay(Number(x)), report: async () => report(),
}[cmd];
if (!run1) { console.log('one <cold|expired|repeat> <loads> | five <cold|expired> <runs> [--hold=part] | slow <seconds> <people> <runs> | preload <seconds> <people> <runs> | lock <runs> | delay <rounds> | report'); process.exit(1); }
run1().then(() => process.exit(0), e => { console.error(e); process.exit(1); });
