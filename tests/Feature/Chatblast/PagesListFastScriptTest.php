<?php

namespace Tests\Feature\Chatblast;

use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Spec 337 S-337.1 at S-337.3 (browser): ang totoong code ng page (sa pagitan ng mga marker) sa Node, may pekeng orasan, at
 * ang test ang sumasagot sa bawat request, sa anumang ayos. Ang totoong browser ay nasa tests/perf/pages337.mjs.
 */
class PagesListFastScriptTest extends ChatblastTestCase
{
    /** Ang mga bahagi ng page, at ang lahat ng kailangan nila: pekeng orasan, pekeng fetch at mga row. */
    private const HARNESS = <<<'JS'
        const clock = {t: 0, q: []};
        const settle = async () => { for (let i = 0; i < 5; i++) await new Promise(r => setImmediate(r)); };
        async function advance(ms) {
            const end = clock.t + ms;
            for (;;) {
                await settle();
                const next = clock.q.filter(x => x.at <= end).sort((a, b) => a.at - b.at)[0];
                if (!next) break;
                clock.q.splice(clock.q.indexOf(next), 1);
                clock.t = Math.max(clock.t, next.at);
                next.go();
            }
            clock.t = end;
            await settle();
        }
        const pause = ms => new Promise(go => clock.q.push({at: clock.t + ms, go}));
        const tick = () => clock.t;

        // Every request waits in "sent" until the test answers it.
        const sent = [];
        const url = {dataUrl: '/data', extraUrl: '/extra', checkUrl: '/check'};
        globalThis.fetch = (u, o = {}) => new Promise((ok, fail) => {
            const q = new URL('http://x' + u), s = {u: q.pathname, part: q.searchParams.get('part'), pages: q.searchParams.getAll('pages[]'),
                page: q.searchParams.get('page_name'), first: q.searchParams.get('first'), raw: u, aborted: false, at: clock.t, open: true};
            s.answer = (data, status = 200) => { s.open = false; ok({ok: status < 300, status, json: async () => structuredClone(data)}); return settle(); };
            s.fail = () => { s.open = false; fail(new TypeError('no connection')); return settle(); };
            o.signal?.addEventListener('abort', () => { s.aborted = true; if (!globalThis.ignoreAbort) { s.open = false; fail(new Error('aborted')); } });
            sent.push(s);
        });
        const post = (u, body) => { const p = fetch(u + '?page_name=' + encodeURIComponent(body.page_name) + '&post=1'); return p.then(async r => ({ok: r.ok, status: r.status, data: await r.json()})); };
        const open = (u, part) => sent.filter(s => s.open && s.u === u && (part === undefined || s.part === part));
        const one = (u, part) => { const l = open(u, part); if (l.length !== 1) throw new Error(u + ' ' + part + ': ' + l.length + ' open'); return l[0]; };

        // The rest of the page, as little as the code needs.
        let columns = [], rows = [], flows = [], gatewayReady = false, gatewayApps = {}, bots = [], aiSite = null;
        const checks = new Map(), checking = new Map(), firstPages = new Set(), log = [];
        const hfOn = {};
        let editing = null, pe = null, agStale = false, renders = 0, notices = [];
        const notice = t => notices.push(t), fillBulkVia = () => {};
        const requestAnimationFrame = f => setImmediate(f);
        globalThis.setTimeout = f => setImmediate(f); // only the wait after the first render: the retries use pause()
        const render = () => { renders++; log.push('render'); };
        const paintCheck = page => log.push('check ' + page), paintChecks = () => log.push('checks'), busy = () => !!(editing || pe);
        const paintStats = () => log.push('stats');
        const resortFor = () => {}; // spec 377: the sort of the list (pages-sort), off here
        const paintAds = pages => log.push('ads ' + pages.join());
        const paintParts = () => {};
        const onScreen = new Set();
        const groups = () => p => onScreen.has(p) ? 0 : 1, lostTexts = [], paintLost = t => lostTexts.push(t);
        let lateChange = false;
        Math.random = () => 0; // the shuffle keeps the order of the list here (PagesScreenPartsTest tests the shuffle)
        const nextCheck = todo => todo[0];
        const page = (name, reply = 'ad', extra = {}) => ({page: name, reply, active: true, cells: {}, ...extra});
        const list = (...names) => ({columns: [], rows: names.map(n => typeof n === 'string' ? page(n) : n), later: true});
        const ok = n => ({status: 'ok', ad_new: n});
        const shown = p => { const r = rows.find(x => x.page === p); return {today: lateText('today' in r, String(r.today), parts.state.stats), check: checks.get(p)?.status ?? (checking.has(p) ? 'Checking…' : parts.state.checks),
            ad: lateText('ad_new' in r, String(r.ad_new), parts.state.ads.get(p) ?? 'wait')}; };
        const out = v => console.log(JSON.stringify(v));
        const stats = (n, ...names) => Object.fromEntries(names.map(p => [p, {today: n, last_chat: 'at ' + n}]));
        const saved = (s, ...names) => Object.fromEntries(names.map(p => [p, s ? {status: s} : null]));
        /** The list, and good answers to stats and checks. */
        async function upToAds(names, check = 'ok') {
            load(); await settle();
            await one('/data').answer(list(...names));
            await one('/extra', 'stats').answer(stats(3, ...names));
            await one('/extra', 'checks').answer(saved(check, ...names));
        }
        JS;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php', 'database/migrations/2026_10_23_100000_create_chatbot_tables.php']]);
        $this->actingAs($this->user());
    }

    private function block(string $html, string $marker): string
    {
        $this->assertSame(1, preg_match('~// ' . $marker . ':start(.*?)// ' . $marker . ':end~s', $html, $m), $marker . ' is in the page');

        return html_entity_decode($m[1], ENT_QUOTES);
    }

    /** @param array<int, string> $markers */
    private function node(string $script, array $markers = ['row-cache', 'late-cells', 'list-parts', 'check-queue', 'list-load']): mixed
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $html = $this->get('/chatbot/pages/table')->assertOk()->getContent();
        $code = implode("\n", array_map(fn ($m) => $this->block($html, $m), $markers));
        $file = tempnam(sys_get_temp_dir(), 'fast') . '.mjs';
        file_put_contents($file, self::HARNESS . "\n" . $code . "\n" . $script);
        $p = new Process([$node, $file]);
        $p->setTimeout(60);
        $p->run();
        @unlink($file);
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput() . $p->getOutput());

        return json_decode($p->getOutput(), true);
    }

    // S-337.1

    public function test_S_337_1_3_the_table_is_usable_while_the_parts_are_held_back_and_nothing_looks_like_a_number(): void
    {
        $got = $this->node(<<<'JS'
            load(); await settle();
            const first = one('/data').first;
            await one('/data').answer(list('A', page('P', 'page')));
            const before = {renders, A: shown('A'), open: open('/extra').map(s => s.part)};
            rows[0].cells.price = '5';
            render();
            out({first, before, A: shown('A'), price: rows[0].cells.price, sent: sent.length,
                texts: [lateText(false, 'undefined', 'wait'), lateText(false, 'null', 'failed'), lateText(true, '0', 'wait'), lateText(true, '—', 'failed')]});
            JS);
        $this->assertSame('1', $got['first']);
        $this->assertSame(['renders' => 1, 'A' => ['today' => 'Calculating...', 'check' => 'wait', 'ad' => 'Calculating...'], 'open' => ['stats', 'checks']], $got['before']);
        $this->assertSame([$got['before']['A'], '5', 3], [$got['A'], $got['price'], $got['sent']]);
        $this->assertSame(['Calculating...', 'Unavailable', '0', '—'], $got['texts']);
    }

    public function test_S_337_1_4_when_every_part_fails_the_list_stays_and_the_values_are_unavailable(): void
    {
        $got = $this->node(<<<'JS'
            load(); await settle();
            await one('/data').answer(list('A', page('P', 'page')));
            await one('/extra', 'stats').answer({message: 'SECRET'}, 500);
            await one('/extra', 'checks').fail();
            await one('/extra', 'new_ads').answer({}, 500);
            const during = shown('A');
            await advance(5000);
            for (const s of open('/extra')) await s.answer({message: 'SECRET'}, 500);
            for (let i = 0; i < 4; i++) { await advance(5000); for (const s of open('/extra')) await s.answer({}, 500); }
            rows[0].cells.price = '7';
            render();
            await advance(100000);
            out({during, A: shown('A'), P: shown('P'), rows: rows.map(r => [r.page, r.cells.price ?? null]), open: open('/extra').length, checks: sent.filter(s => s.u === '/check').length,
                tries: ['stats', 'checks', 'new_ads'].map(p => sent.filter(s => s.part === p).length), lines: partLines(parts.state).map(l => [l.part, l.text])});
            JS);
        $this->assertSame(['today' => 'Calculating...', 'check' => 'wait', 'ad' => 'Calculating...'], $got['during']);
        $this->assertSame(['today' => 'Unavailable', 'check' => 'failed', 'ad' => 'Unavailable'], $got['A']);
        $this->assertSame([['A', '7'], ['P', null]], $got['rows']);
        $this->assertSame([0, 0, [2, 2, 2]], [$got['open'], $got['checks'], $got['tries']]);
        $this->assertSame(['stats', 'checks', 'new_ads'], array_column($got['lines'], 0));
        $this->assertStringNotContainsString('SECRET', json_encode($got['lines']));
    }

    // S-337.3

    public function test_S_337_3_1_the_order_is_table_stats_and_checks_new_ads_by_five_visible_first_then_the_missing_checks(): void
    {
        $got = $this->node(<<<'JS'
            const names = Array.from({length: 12}, (_, i) => 'P' + (i + 1));
            for (const p of ['P11', 'P12']) onScreen.add(p);
            load(); await settle();
            const none = open('/extra').length;
            await one('/data').answer(list(...names, page('B', 'page')));
            const together = open('/extra').map(s => s.part);
            await one('/extra', 'stats').answer(stats(1, ...names, 'B'));
            const waits = open('/extra').map(s => s.part);
            await one('/extra', 'checks').answer({...saved('ok', ...names.slice(2), 'B'), ...saved(null, 'P1', 'P2')});
            const batches = [], most = [];
            for (let i = 0; i < 4 && open('/extra', 'new_ads').length; i++) {
                most.push(open('/extra').length);
                const s = one('/extra', 'new_ads');
                batches.push(s.pages);
                if (open('/check').length) batches.push('a Check before the new ads ended');
                await s.answer(Object.fromEntries(s.pages.map((p, n) => [p, ok(n)])));
            }
            const checksOpen = open('/check').map(s => s.page);
            for (const s of open('/check')) await s.answer({page: s.page, status: 'x', reasons: []});
            await settle();
            out({none, together, waits, batches, most, checksOpen, checks: sent.filter(s => s.u === '/check').map(s => s.page), P11: shown('P11'), P1: shown('P1'), B: shown('B').ad});
            JS);
        $this->assertSame([0, ['stats', 'checks'], ['checks']], [$got['none'], $got['together'], $got['waits']]);
        $this->assertSame([['P11', 'P12', 'P1', 'P2', 'P3'], ['P4', 'P5', 'P6', 'P7', 'P8'], ['P9', 'P10']], $got['batches']);
        $this->assertSame([1, 1, 1], $got['most'], 'one new ads request at a time, and nothing beside it');
        $this->assertSame([['P1', 'P2'], ['P1', 'P2']], [$got['checksOpen'], $got['checks']], 'only the pages without a saved Check');
        $this->assertSame(['today' => '1', 'check' => 'ok', 'ad' => '0'], $got['P11']);
        $this->assertSame('x', $got['P1']['check']);
    }

    public function test_S_337_3_1_long_names_make_smaller_requests(): void
    {
        $got = $this->node(<<<'JS'
            const names = ['a', 'b', 'c', 'd', 'e'].map(c => c + '😀'.repeat(250));
            await upToAds(names);
            const size = [];
            while (open('/extra', 'new_ads').length) { const s = one('/extra', 'new_ads'); size.push([s.pages.length, s.raw.length]); await s.answer(Object.fromEntries(s.pages.map(p => [p, ok(1)]))); }
            out(size);
            JS);
        $this->assertSame(5, array_sum(array_column($got, 0)));
        foreach ($got as [, $length]) $this->assertLessThan(8000, $length);
    }

    public function test_S_337_3_2_no_check_runs_by_itself_when_checks_fail_and_retry_starts_them_after_a_good_answer(): void
    {
        $got = $this->node(<<<'JS'
            load(); await settle();
            await one('/data').answer(list('A', 'B'));
            await one('/extra', 'stats').answer(stats(1, 'A', 'B'));
            await one('/extra', 'checks').answer({}, 500);
            const ads = one('/extra', 'new_ads').pages; // a failed part does not hold back the new ads
            await one('/extra', 'new_ads').answer({A: ok(0), B: ok(2)});
            await advance(4999);
            const early = open('/extra', 'checks').length;
            await advance(1);
            await one('/extra', 'checks').answer({}, 500);
            await advance(60000);
            const failed = {A: shown('A'), checks: sent.filter(s => s.u === '/check').length, tries: sent.filter(s => s.part === 'checks').length};
            parts.retry('checks'); await settle();
            const again = shown('A').check;
            await one('/extra', 'checks').answer({A: {status: 'ok'}, B: null});
            const queued = open('/check').map(s => s.page);
            // A person's own Check works while checks has failed.
            out({ads, early, failed, again, queued, A: shown('A')});
            JS);
        $this->assertSame([['A', 'B'], 0], [$got['ads'], $got['early']]);
        $this->assertSame(['A' => ['today' => '1', 'check' => 'failed', 'ad' => '0'], 'checks' => 0, 'tries' => 2], $got['failed']);
        $this->assertSame(['wait', ['B'], 'ok'], [$got['again'], $got['queued'], $got['A']['check']]);
    }

    public function test_S_337_3_3_a_pending_page_is_tried_six_times_with_longer_and_longer_waits_and_retry_starts_that_page_again(): void
    {
        $got = $this->node(<<<'JS'
            await upToAds(['A', 'B', 'C']);
            const asked = [];
            for (let i = 0; i < 70; i++) {
                while (open('/extra', 'new_ads').length) { const s = one('/extra', 'new_ads'); asked.push([s.at, s.pages]); await s.answer({A: {status: 'pending'}, B: ok(1), C: {status: i === 0 ? 'failed' : 'ok', ad_new: 4}}); }
                await advance(500);
            }
            const gone = shown('A').ad;
            parts.retry('new_ads', 'A'); await settle();
            const again = [shown('A').ad, one('/extra', 'new_ads').pages];
            await one('/extra', 'new_ads').answer({A: ok(9)});
            out({asked, gone, again, A: shown('A').ad, C: shown('C').ad, lines: partLines(parts.state).length});
            JS);
        $this->assertSame([0, ['A', 'B', 'C']], $got['asked'][0]);
        $ofA = array_values(array_filter($got['asked'], fn ($a) => in_array('A', $a[1], true)));
        $this->assertSame([0, 1000, 2000, 4000, 8000, 16000, 28000], array_column($ofA, 0), 'the first answer finished B, so it used no try; then six tries, with waits of 1, 2, 4, 8 and 12 s');
        $this->assertSame([['C']], array_values(array_map(fn ($a) => $a[1], array_filter($got['asked'], fn ($a) => in_array('C', $a[1], true) && $a[0] > 0))), 'a failed page is tried once more, alone');
        $this->assertNotContains('B', array_merge(...array_map(fn ($a) => $a[1], array_slice($got['asked'], 1))), 'an answered page is not asked again');
        $this->assertSame(['Unavailable', ['Calculating...', ['A']], '9', '4', 0], [$got['gone'], $got['again'], $got['A'], $got['C'], $got['lines']]);
    }

    /** @return array<string, array{0: int}> */
    public static function stops(): array
    {
        return ['401' => [401], '403' => [403], '419' => [419], '429' => [429]];
    }

    #[DataProvider('stops')]
    public function test_S_337_3_3_a_401_403_419_or_429_is_never_tried_again_by_itself_and_shows_a_message(int $status): void
    {
        $got = $this->node(str_replace('STATUS', (string) $status, <<<'JS'
            load(); await settle();
            const names = Array.from({length: 7}, (_, i) => 'P' + i);
            await one('/data').answer(list(...names));
            await one('/extra', 'stats').answer({}, STATUS);
            await one('/extra', 'checks').answer({}, STATUS);
            const first = one('/extra', 'new_ads').pages.length;
            await one('/extra', 'new_ads').answer({}, STATUS);
            await advance(120000);
            out({first, sent: sent.filter(s => s.u === '/extra').length, open: open('/extra').length, shown: names.map(p => shown(p).ad), lines: partLines(parts.state)});
            JS));
        $this->assertSame([5, 3, 0, array_fill(0, 7, 'Unavailable')], [$got['first'], $got['sent'], $got['open'], $got['shown']]);
        $this->assertCount(3, $got['lines']);
        foreach ($got['lines'] as $l) $this->assertMatchesRegularExpression('/Unavailable\. .{15,}/', $l['text'], $l['part'] . ': says what to do');
    }

    public function test_S_337_3_4_two_loads_whose_answers_arrive_in_any_order_show_only_the_newer_one(): void
    {
        $got = $this->node(<<<'JS'
            // Every order of the six answers (the two lists, and each load's stats and checks). An answer that has no request yet
            // (its list has not arrived, or the load is old) comes as soon as it can, or never.
            const orders = [];
            const permute = (done, left) => { if (!left.length) orders.push(done); for (const x of left) permute([...done, x], left.filter(y => y !== x)); };
            permute([], ['L1', 'S1', 'C1', 'L2', 'S2', 'C2']);
            const bad = [];
            let used = 0;
            for (const ignore of [false, true]) {
                globalThis.ignoreAbort = ignore; // an old answer that arrives although its request was aborted
                for (const order of orders.filter(o => o.indexOf('L1') < o.indexOf('S1') && o.indexOf('L1') < o.indexOf('C1') && o.indexOf('L2') < o.indexOf('S2') && o.indexOf('L2') < o.indexOf('C2'))) {
                    sent.length = 0; rows = []; checks.clear(); checking.clear(); notices = [];
                    const took = {};
                    const request = (n, what) => sent.filter(s => s.load === n && (what === 'L' ? s.u === '/data' : s.part === (what === 'S' ? 'stats' : 'checks')))[0];
                    const mark = n => { for (const s of sent) s.load ??= n; };
                    let now = 1;
                    load(); await settle(); mark(1);
                    let second = null;
                    for (const step of order) {
                        const n = Number(step[1]);
                        if (n === 2 && !second) { second = load(); await settle(); mark(2); now = 2; }
                        const s = request(n, step[0]);
                        if (!s || !s.open) continue;
                        used++;
                        if (step[0] === 'L') await s.answer(list(page('A', 'page', {v: n})));
                        else if (step[0] === 'S') await s.answer(stats(n, 'A'));
                        else await s.answer(saved('c' + n, 'A'));
                        mark(n);
                    }
                    if (now === 1) { second = load(); await settle(); mark(2); }
                    for (const what of ['L', 'S', 'C']) { const s = request(2, what); if (s?.open) { await s.answer(what === 'L' ? list(page('A', 'page', {v: 2})) : what === 'S' ? stats(2, 'A') : saved('c2', 'A')); mark(2); } }
                    await settle();
                    const end = [rows[0].v, rows[0].today, checks.get('A')?.status];
                    if (JSON.stringify(end) !== '[2,2,"c2"]') bad.push({order, ignore, end});
                }
            }
            out({orders: orders.length, used, bad: bad.slice(0, 5), count: bad.length});
            JS);
        $this->assertSame(720, $got['orders']);
        $this->assertGreaterThan(300, $got['used']);
        $this->assertSame([], $got['bad'], $got['count'] . ' orders show an older value');
    }

    public function test_S_337_3_4_a_newer_load_aborts_the_older_parts_and_drops_its_errors_retries_new_ads_and_checks(): void
    {
        $got = $this->node(<<<'JS'
            // The older load: stats has failed and waits for its retry, the new ads request is open.
            load(); await settle();
            await one('/data').answer(list('A'));
            await one('/extra', 'stats').answer({}, 500);
            await one('/extra', 'checks').answer(saved(null, 'A'));
            const oldAds = one('/extra', 'new_ads');
            load(); await settle();
            const aborted = oldAds.aborted;
            await advance(60000);
            const quiet = open('/extra').length; // no retry and no new part of the older load while the list is loading
            await one('/data').answer(list('A'));
            const back = shown('A');
            await one('/extra', 'stats').answer(stats(2, 'A'));
            await one('/extra', 'checks').answer(saved(null, 'A'));
            await one('/extra', 'new_ads').answer({A: ok(2)});
            const auto = one('/check');

            // An automatic Check of the older load answers after the newer list.
            load(); await settle();
            await one('/data').answer(list('A'));
            const during = shown('A');
            await auto.answer({page: 'A', status: 'old'});
            const dropped = shown('A').check;
            await one('/extra', 'stats').answer({}, 500);
            const keeps = shown('A').today;
            await one('/extra', 'checks').answer(saved('new', 'A'));
            await one('/extra', 'new_ads').answer({A: ok(3)});
            await advance(5000);
            await one('/extra', 'stats').answer({}, 500);
            out({aborted, quiet, back, during, dropped, keeps, end: shown('A')});
            JS);
        $this->assertSame([true, 0, ['today' => 'Calculating...', 'check' => 'wait', 'ad' => 'Calculating...']], [$got['aborted'], $got['quiet'], $got['back']]);
        $this->assertSame(['today' => '2', 'check' => 'wait', 'ad' => 'Calculating...'], $got['during'], 'Check and New ads start again, Chats today stays');
        $this->assertSame(['wait', '2'], [$got['dropped'], $got['keeps']]);
        $this->assertSame(['today' => 'Unavailable', 'check' => 'new', 'ad' => '3'], $got['end'], 'the new stats failed: no old number');
    }

    public function test_S_337_3_4_a_persons_check_is_never_replaced_by_an_older_saved_one_even_over_a_reload(): void
    {
        $got = $this->node(<<<'JS'
            const person = () => sent.filter(s => s.u === '/check');
            load(); await settle();
            await one('/data').answer(list('A'));
            runCheck('A', true); await settle();
            // a. The saved result arrives first, then the person's.
            await one('/extra', 'checks').answer(saved('saved', 'A'));
            const a1 = shown('A').check;
            await person()[0].answer({page: 'A', status: 'mine'});
            const a2 = shown('A').check;
            // b. The person's result arrives first.
            load(); await settle();
            await one('/data').answer(list('A'));
            runCheck('A', true); await settle();
            await person()[1].answer({page: 'A', status: 'mine2'});
            await one('/extra', 'checks').answer(saved('saved', 'A'));
            const b = shown('A').check;
            // c. Started in one load, answered in the next: its result is dropped and the page is checked again, never shown as saved.
            runCheck('A', true); await settle();
            load(); await settle();
            await one('/data').answer(list('A'));
            await one('/extra', 'checks').answer(saved('saved', 'A'));
            const c1 = shown('A').check;
            await person()[2].answer({page: 'A', status: 'before the save'});
            const c2 = [shown('A').check, person().length, person()[3].raw.includes('post=1')];
            await person()[3].answer({page: 'A', status: 'current'});
            out({a1, a2, b, c1, c2, c3: shown('A').check});
            JS);
        $this->assertSame(['Checking…', 'mine', 'mine2'], [$got['a1'], $got['a2'], $got['b']]);
        $this->assertSame(['Checking…', ['Checking…', 4, false], 'current'], [$got['c1'], $got['c2'], $got['c3']]);
    }

    public function test_S_337_3_4_a_failed_reload_turns_the_waiting_values_into_unavailable_and_whoever_waits_gets_the_newest_list(): void
    {
        $got = $this->node(<<<'JS'
            load(); await settle();
            await one('/data').answer(list('A'));
            load(); await settle();
            await one('/data').answer({}, 500);
            const failed = {A: shown('A'), notices: notices.length};
            parts.retry('stats'); await settle();
            await one('/extra', 'stats').answer(stats(5, 'A'));
            const retried = shown('A').today;
            // load() that a newer one replaced ends only when the newest list is in (its caller reads the columns next).
            const order = [];
            const a = load().then(() => order.push('a ' + rows[0].v)); await settle();
            const first = one('/data');
            const b = load().then(() => order.push('b ' + rows[0].v)); await settle();
            await first.answer(list(page('A', 'ad', {v: 'old'})));
            const early = [...order];
            await open('/data')[0].answer(list(page('A', 'ad', {v: 'new'})));
            await Promise.all([a, b]);
            out({failed, retried, early, order});
            JS);
        $this->assertSame(['A' => ['today' => 'Unavailable', 'check' => 'failed', 'ad' => 'Unavailable'], 'notices' => 1], $got['failed']);
        $this->assertSame(['5', [], ['b new', 'a new']], [$got['retried'], $got['early'], collect($got['order'])->sortDesc()->values()->all()]);
    }

    public function test_S_337_3_5_a_late_part_paints_only_its_own_cells_and_a_reload_keeps_the_row_objects(): void
    {
        $got = $this->node(<<<'JS'
            await upToAds(['A', 'B']);
            await one('/extra', 'new_ads').answer({A: ok(1), B: ok(0)});
            const before = rows[0], first = {renders, log: log.filter(l => l !== 'render')};
            // A reload with the same data: the same row objects, whose buttons and typed text stay.
            log.length = 0;
            editing = {r: rows[0]};
            load(); await settle();
            await one('/data').answer(list('A', 'B'));
            const same = rows[0] === before, sig = RowCache.signature(rows[0], {}), n = renders;
            log.length = 0;
            await one('/extra', 'stats').answer(stats(8, 'A', 'B'));
            await one('/extra', 'checks').answer(saved('x', 'A', 'B'));
            await one('/extra', 'new_ads').answer({A: ok(5), B: ok(6)});
            out({first, same, sigSame: RowCache.signature(rows[0], {}) === sig, newRenders: renders - n, log: [...new Set(log)], values: [rows[0].today, rows[0].ad_new], stale: agStale});
            JS);
        $this->assertSame(1, $got['first']['renders'], 'only the first answer renders');
        $this->assertTrue($got['same']);
        $this->assertTrue($got['sigSame'], 'the four values are not part of the row signature');
        $this->assertSame([0, [8, 5], false], [$got['newRenders'], $got['values'], $got['stale']]);
        $this->assertNotContains('render', $got['log']);
    }

    public function test_S_337_3_5_the_new_ads_mark_is_painted_in_place_and_keeps_focus_and_the_open_panel(): void
    {
        $got = $this->node(<<<'JS'
            // A very small page: only what paintNewAds uses.
            class El {
                constructor(tag, attrs = {}, kids = []) { this.tag = tag; this.attrs = {}; this.kids = []; this.text = ''; this.className = ''; this.on = {};
                    for (const [k, v] of Object.entries(attrs)) { if (v == null) continue; if (k === 'class') this.className = v; else if (k === 'text') this.text = v; else this.attrs[k] = String(v); }
                    for (const c of [].concat(kids)) if (c != null) this.append(c); }
                append(...k) { for (const x of k) { if (x instanceof El) { x.remove(); x.parent = this; } this.kids.push(x); } }
                remove() { if (this.parent) { this.parent.kids = this.parent.kids.filter(k => k !== this); this.parent = null; if (document.activeElement === this) document.activeElement = null; } }
                replaceChildren(...k) { for (const x of [...this.kids]) if (x instanceof El) x.remove(); this.kids = []; this.append(...k); }
                setAttribute(k, v) { this.attrs[k] = String(v); }
                getAttribute(k) { return this.attrs[k] ?? null; }
                get textContent() { return this.text + this.kids.map(k => k instanceof El ? k.textContent : k).join(''); }
                querySelector(s) { const a = s.slice(1, -1); for (const k of this.kids) if (k instanceof El) { if (a in k.attrs) return k; const f = k.querySelector(s); if (f) return f; } return null; }
                contains(x) { return x === this || this.kids.some(k => k instanceof El && k.contains(x)); }
                addEventListener(n, f) { this.on[n] = f; }
                focus() { document.activeElement = this; }
            }
            globalThis.document = {activeElement: null};
            globalThis.el = (tag, attrs, kids) => new El(tag, attrs, kids);
            const toggle = el('button', {'data-ag-toggle': '', 'aria-expanded': 'true', 'aria-label': ''}, ['▾', 'Ad groups']);
            const box = el('div', {}, [toggle, el('span', {'data-new-ads': ''})]);
            const r = page('A');
            const look = () => [box.textContent, toggle.attrs['aria-label'], document.activeElement === toggle, toggle.attrs['aria-expanded'], box.kids[0] === toggle];
            toggle.focus();
            parts.state.ads.set('A', 'wait');
            const steps = {};
            paintNewAds(box, r); steps.wait = look();
            r.ad_new = 2; paintNewAds(box, r); steps.two = look();
            paintNewAds(box, r); steps.same = look();
            r.ad_new = 0; paintNewAds(box, r); steps.zero = look();
            delete r.ad_new; parts.state.ads.set('A', 'failed'); paintNewAds(box, r); steps.failed = look();
            const retry = box.querySelector('[data-retry]');
            steps.label = retry.attrs['aria-label'];
            retry.focus();
            let asked = null;
            parts.retry = (...a) => { asked = a; parts.state.ads.set('A', 'wait'); paintNewAds(box, r); };
            retry.on.click({stopPropagation() {}});
            steps.after = [box.textContent, asked, document.activeElement === toggle];
            r.ad_new = null; paintNewAds(box, r); steps.notAd = look()[0];
            out(steps);
            JS);
        $this->assertSame(['▾Ad groupsNew ads: Calculating...', 'Hide the ad groups of A (new ads: Calculating...)', true, 'true', true], $got['wait']);
        $this->assertSame(['▾Ad groups2 new', 'Hide the ad groups of A (2 new ads not in a group)', true, 'true', true], $got['two']);
        $this->assertSame($got['two'], $got['same']);
        $this->assertSame(['▾Ad groups', 'Hide the ad groups of A', true, 'true', true], $got['zero'], 'an answered 0 looks as it does today');
        $this->assertSame('▾Ad groupsNew ads: UnavailableRetry', $got['failed'][0]);
        $this->assertStringContainsString('A', $got['label']);
        $this->assertSame(['▾Ad groupsNew ads: Calculating...', ['new_ads', 'A'], true], $got['after'], 'the focus goes to the button beside it, not to the top of the page');
        $this->assertSame('▾Ad groups', $got['notAd']);
    }

    public function test_S_337_3_6_the_check_filter_never_hides_a_page_whose_check_is_missing_and_filters_again_when_it_arrives(): void
    {
        $got = $this->node(<<<'JS'
            load(); await settle();
            await one('/data').answer(list('A', 'B', 'C'));
            const FILTERS = {check: {values: r => checkValues(r)}};
            // What someone picks in the filter while the values are missing: "x" only.
            const offered = checkKinds(['No flow']);
            hfOn.check = new Set(['x']);
            const see = () => rows.filter(r => passes('check', r, v => hfOn.check.has(v), FILTERS)).map(r => r.page);
            const waiting = see(), kept = keptForCheck(rows).length;
            await one('/extra', 'stats').answer(stats(1, 'A', 'B', 'C'));
            const n = renders;
            editing = null;
            await one('/extra', 'checks').answer({A: {status: 'x'}, B: {status: 'ok'}, C: null});
            const after = see(), rendered = renders - n, keptAfter = keptForCheck(rows).length;
            // Someone is typing: the list is filtered again when the Edit closes, not now.
            load(); await settle();
            await one('/data').answer(list('A', 'B', 'C'));
            await one('/extra', 'stats').answer(stats(1, 'A', 'B', 'C'));
            const m = renders;
            pe = {};
            await one('/extra', 'checks').answer({A: {status: 'x'}, B: {status: 'ok'}, C: null});
            out({offered, waiting, kept, after, rendered, keptAfter, typing: [renders - m, agStale]});
            JS);
        $this->assertSame(['No flow', 'Not checked', 'ok', 'warn', 'x'], collect($got['offered'])->sort()->values()->all(), 'every kind can be picked before the values are there');
        $this->assertSame([['A', 'B', 'C'], 3], [$got['waiting'], $got['kept']]);
        $this->assertSame([['A'], 1, 0], [$got['after'], $got['rendered'], $got['keptAfter']]);
        $this->assertSame([0, true], $got['typing']);
    }

    public function test_S_337_3_7_a_new_tab_uses_the_full_answer_of_an_old_server_and_never_calls_the_new_route(): void
    {
        $got = $this->node(<<<'JS'
            const full = (v, check) => ({columns: [], rows: [page('A', 'ad', {today: v, last_chat: null, check, ad_new: v}), page('B', 'page', {today: 0, last_chat: null, check: null, ad_new: null})]});
            load(); await settle();
            await one('/data').answer(full(4, {status: 'ok'}));
            const old = {A: shown('A'), B: shown('B').today, checks: open('/check').map(s => s.page), extra: sent.filter(s => s.u === '/extra').length};
            // A release in between (the next answer has "later"), then a revert.
            load(); await settle();
            await one('/data').answer(list('A', page('B', 'page')));
            const released = shown('A');
            const waiting = open('/extra');
            load(); await settle();
            await one('/data').answer(full(6, {status: 'x'}));
            await advance(60000);
            // A reload that fails on the old server does not call the new route either.
            const before = sent.filter(s => s.u === '/extra').length;
            load(); await settle();
            await one('/data').answer({}, 500);
            parts.retry('checks'); parts.retry('stats'); parts.retry('new_ads'); await advance(60000);
            out({old, released, aborted: waiting.every(s => s.aborted), reverted: shown('A'), lines: partLines(parts.state).length, calls: sent.filter(s => s.u === '/extra').length - before});
            JS);
        $this->assertSame(['A' => ['today' => '4', 'check' => 'ok', 'ad' => '4'], 'B' => '0', 'checks' => ['B'], 'extra' => 0], $got['old']);
        $this->assertSame(['today' => '4', 'check' => 'wait', 'ad' => 'Calculating...'], $got['released']);
        $this->assertTrue($got['aborted']);
        $this->assertSame([['today' => '6', 'check' => 'x', 'ad' => '6'], 0, 0], [$got['reverted'], $got['lines'], $got['calls']]);
    }

    public function test_S_337_3_7_an_old_tab_works_with_the_new_server(): void
    {
        $this->page('Page Uno', '1001');
        $answer = $this->getJson('/chatbot/data')->assertOk()->getContent();
        // load() ng base commit (4bb74a00), walang binago, sa sagot ng bagong server.
        $got = $this->node(str_replace('ANSWER', $answer, <<<'JS'
            const queued = [];
            async function oldLoad() {
                const res = await fetch(url.dataUrl, {headers: {'Accept': 'application/json'}});
                if (!res.ok) { notice('Could not load the pages (' + res.status + ').', 'text-red-600'); return; }
                const data = await res.json();
                columns = data.columns; rows = RowCache.merge(rows, data.rows); flows = data.flows || []; gatewayReady = !!data.gateway_ready; gatewayApps = data.gateway_apps || {}; bots = data.bots || []; aiSite = data.ai_site || null;
                fillBulkVia();
                checks.clear();
                for (const r of rows) if (r.check) checks.set(r.page, r.check);
                render();
                firstPages.clear();
                queued.push(...staleChecks(rows));
            }
            oldLoad(); await settle();
            const first = one('/data').first;
            await one('/data').answer(ANSWER);
            out({first, row: ['today', 'last_chat', 'check', 'ad_new'].map(k => [k, rows[0][k] ?? null]), queued, later: 'later' in ANSWER});
            JS));
        $this->assertSame([null, [['today', 0], ['last_chat', null], ['check', null], ['ad_new', null]], ['Page Uno'], false], [$got['first'], $got['row'], $got['queued'], $got['later']]);
    }
}
