<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\PagesNewAds;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 337, amendment 1, A5 hanggang B14: ang mga bahagi ng listahan sa buong page (tests/js/pages-screen.cjs), may pekeng
 * orasan. Kasama ang mga isang-linyang pagbabago na hindi nahuli ng mga unang test (M1 hanggang M10).
 */
class PagesScreenPartsTest extends PagesScreenTestCase
{
    // A5: ang bahaging nakabitin o mabagal

    /** @return array<string, array{0: string, 1: string}> */
    public static function slowPart(): array
    {
        return ['stats is slow' => ['stats', 'checks'], 'checks is slow' => ['checks', 'stats']];
    }

    #[DataProvider('slowPart')]
    public function test_S_337_A5_new_ads_start_after_both_first_answers_or_after_15_seconds_and_once(string $slow, string $fast): void
    {
        $got = $this->screen(strtr(<<<'JS'
            const give = async (S, name, pages) => part(S, name).answer(name === 'stats' ? stats(4, ...pages) : all(good, ...pages));
            const S = start();
            await shown(S, row('A', 'ad'), row('B', 'ad'));
            await give(S, 'FAST', ['A', 'B']);
            const t0 = S.clock.t;
            await S.advance(14900 - t0);
            const early = S.open('/chatbot/data/extra', 'new_ads').length;
            await S.advance(200);
            const at15 = S.open('/chatbot/data/extra', 'new_ads').length, slowOpen = S.open('/chatbot/data/extra', 'SLOW').length;
            // The slow part still arrives, and nothing starts a second time.
            await give(S, 'SLOW', ['A', 'B']);
            await S.advance(1000);
            const ads = S.sent.filter(s => s.part === 'new_ads').length, value = [S.today('A'), S.check('A')];
            await part(S, 'new_ads').answer({A: ok(1), B: ok(2)});
            await S.advance(30000);

            // Both first answers, one of them failed: New ads start at once.
            const T = start();
            await shown(T, row('A', 'ad'));
            await give(T, 'FAST', ['A']);
            await part(T, 'SLOW').answer({}, 500);
            await T.advance(50);
            out({early, at15, slowOpen, ads, value, total: S.sent.filter(s => s.part === 'new_ads').length, now: T.open('/chatbot/data/extra', 'new_ads').length});
            JS, ['SLOW' => $slow, 'FAST' => $fast]));
        $this->assertSame([0, 1, 1], [$got['early'], $got['at15'], $got['slowOpen']]);
        $this->assertSame([1, 1, 1], [$got['ads'], $got['total'], $got['now']]);
        $this->assertSame('4', $got['value'][0]);
        $this->assertStringStartsWith('All values pass', $got['value'][1]);
    }

    public function test_S_337_A5_stats_and_checks_stop_after_120_seconds_and_a_timeout_is_never_retried_by_itself(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, 'A');
            await S.advance(119900 - S.clock.t);
            const before = [S.today('A'), S.check('A')], open1 = S.open('/chatbot/data/extra').length;
            await S.advance(300);
            const after = [S.today('A'), S.check('A')], aborted = S.sent.filter(s => s.part).map(s => [s.part, s.aborted]);
            await S.advance(300000);
            const sent = S.sent.filter(s => s.part).length, checks = S.open('/chatbot/check').length;
            S.qa('#list-parts button').find(b => b.getAttribute('data-part') === 'stats').click();
            await S.settle();
            await part(S, 'stats').answer(stats(9, 'A'));
            out({before, open1, after, aborted, sent, checks, lines: S.qa('#list-parts button').length, retried: S.today('A')});
            JS);
        $this->assertSame([['Calculating...', 'Calculating...'], 2], [$got['before'], $got['open1']]);
        $this->assertSame('Unavailable', $got['after'][0]);
        $this->assertStringStartsWith('Unavailable', $got['after'][1]);
        $this->assertSame([['stats', true], ['checks', true]], $got['aborted'], 'the browser stops waiting');
        $this->assertSame([2, 0], [$got['sent'], $got['checks']], 'no retry by itself and no Check');
        $this->assertSame('9', $got['retried']);
    }

    /** @return array<string, array{0: int, 1: int, 2: int}> */
    public static function slowFailures(): array
    {
        return ['500 after 10 s' => [500, 10000, 2], '500 after 10.1 s' => [500, 10100, 1], '502 after 30 s' => [502, 30000, 1], '504 after 60 s' => [504, 60000, 1], 'no connection after 2 s' => [0, 2000, 2], 'no connection after 11 s' => [0, 11000, 1]];
    }

    #[DataProvider('slowFailures')]
    public function test_S_337_A5_only_a_failure_within_10_seconds_is_retried_by_itself(int $status, int $after, int $requests): void
    {
        $got = $this->screen(strtr(<<<'JS'
            const S = start();
            await shown(S, 'A');
            const req = part(S, 'stats');
            await S.advance(AFTER - (S.clock.t - req.at));
            if (STATUS) await req.answer({}, STATUS); else await req.fail();
            await S.advance(60000);
            out({requests: S.sent.filter(s => s.part === 'stats').length, shown: S.today('A'), gap: S.sent.filter(s => s.part === 'stats').map(s => s.at - req.at)});
            JS, ['STATUS' => $status, 'AFTER' => $after]));
        $this->assertSame($requests, $got['requests']);
        if ($requests === 2) $this->assertSame([0, $after + 5000], $got['gap']);
        else $this->assertSame('Unavailable', $got['shown']);
    }

    public function test_S_337_A5_a_new_ads_request_stops_after_60_seconds_and_each_page_is_retried_alone(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, row('A', 'ad'), row('B', 'ad'), 'C');
            await part(S, 'stats').answer(stats(1, 'A', 'B', 'C'));
            await part(S, 'checks').answer({A: good, B: good, C: null});
            await S.advance(50);
            const req = part(S, 'new_ads'), from = req.at;
            await S.advance(59900 - (S.clock.t - from));
            const at59 = [req.aborted, S.sent.filter(s => s.part === 'new_ads').length];
            await S.advance(200);
            const aborted = req.aborted;
            await S.advance(5000);
            const seen = [];
            while (S.open('/chatbot/data/extra', 'new_ads').length) { const s = part(S, 'new_ads'); seen.push([s.pages.slice().sort(), s.at - from]); await s.answer({[s.pages[0]]: ok(1)}); await S.advance(50); }
            out({pages: req.pages.slice().sort(), at59, aborted, seen: seen.map(x => x[0]).sort(), when: seen[0][1], ads: [S.ads('A'), S.ads('B')], queue: S.open('/chatbot/check').map(s => s.page)});
            JS);
        $this->assertSame([['A', 'B'], [false, 1], true], [$got['pages'], $got['at59'], $got['aborted']]);
        $this->assertSame([['A'], ['B']], $got['seen'], 'each page once, alone');
        $this->assertEqualsWithDelta(65000, $got['when'], 300, '5 s after the limit');
        $this->assertSame([['', ''], ['C']], [$got['ads'], $got['queue']], 'then the missing Check starts');
    }

    public function test_S_337_A5_a_new_load_ends_the_old_limits(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start({ignoreAbort: true});
            await shown(S, row('A', 'ad'));
            await S.advance(100000 - S.clock.t);
            // A reload 100 s in (a paste that is saved).
            S.cell('A', 'price').click();
            S.paste(S.cell('A', 'price'), '1');
            await S.advance(50);
            S.$('bar-save').click();
            await S.settle();
            await S.one('/chatbot/cells').answer({saved: 1, unchanged: 0, skipped: 0, pages: 1, undo: [{page_name: 'A', key: 'price', value: '100'}]});
            await S.one('/chatbot/data').answer(list(row('A', 'ad')));
            await S.advance(50);
            const fresh = S.sent.filter(s => s.part === 'stats').at(-1);
            await S.advance(25000); // the first load's 120 s are over, the second load's are not
            const during = [S.today('A'), fresh.aborted, S.open('/chatbot/data/extra', 'stats').includes(fresh)];
            await fresh.answer(stats(6, 'A'));
            await S.sent.filter(s => s.part === 'checks').at(-1).answer(all(good, 'A'));
            await S.advance(50);
            out({during, after: S.today('A'), check: S.check('A').startsWith('All values pass'), lines: S.qa('#list-parts button').length});
            JS);
        $this->assertSame(['Calculating...', false, true], $got['during']);
        $this->assertSame(['6', true, 0], [$got['after'], $got['check'], $got['lines']]);
    }

    // A6: ang mga hintay ng pending

    public function test_S_337_A6_a_pending_page_waits_1_2_4_8_and_12_seconds_and_the_sum_is_longer_than_the_lock(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, row('A', 'ad'));
            await part(S, 'stats').answer(stats(1, 'A'));
            await part(S, 'checks').answer(all(good, 'A'));
            await S.advance(50);
            const asked = [];
            for (let i = 0; i < 40; i++) {
                for (const s of S.open('/chatbot/data/extra', 'new_ads')) { asked.push(s.at); await s.answer({A: {status: 'pending'}}); }
                await S.advance(1000);
            }
            out({waits: asked.slice(1).map((t, i) => Math.round((t - asked[i]) / 1000)), ads: S.ads('A')});
            JS);
        $this->assertSame([1, 2, 4, 8, 12], $got['waits']);
        $this->assertStringStartsWith('New ads: Unavailable', $got['ads']);

        // Ang mga hintay ng totoong page laban sa lock ng server: kapag 25 s o mas maikli ang kabuuan, ang page na naiwan ang
        // lock ay magiging Unavailable.
        $this->assertSame(1, preg_match('/\bWAITS: \[([\d, ]+)\]/', $this->get('/chatbot/pages/table')->getContent(), $m), 'WAITS is in the page');
        $waits = array_map('intval', explode(',', $m[1]));
        $this->assertCount(5, $waits, '6 tries');
        $this->assertGreaterThan(PagesNewAds::LOCK_SECONDS * 1000, array_sum($waits));
    }

    public function test_S_337_A6_pages_are_shuffled_in_each_group_once_per_load_and_visible_pages_stay_first(): void
    {
        $got = $this->screen(<<<'JS'
            const run = async seed => {
                let x = seed;
                const random = () => { x = (x * 16807) % 2147483647; return x / 2147483647; };
                const pages = Array.from({length: 12}, (_, i) => 'P' + String(i + 1).padStart(2, '0'));
                // P01 to P04 are on the screen, P05 to P08 below it; P09 to P12 are hidden by the search.
                const rectOf = el => { const p = el.attrs['data-page']; return p && p >= 'P05' ? {top: 2000, bottom: 2020, height: 20, left: 0, right: 100, width: 100} : undefined; };
                const S = start({random, rectOf});
                await S.settle();
                await S.one('/chatbot/data').answer(list(...pages.map((p, i) => row(p, 'ad', {active: i < 8}))));
                S.$('f-state').value = 'on';
                S.fire(S.$('f-state'), 'change');
                await S.advance(50);
                await part(S, 'stats').answer(stats(1, ...pages));
                await part(S, 'checks').answer(all(good, ...pages));
                await S.advance(50);
                const order = [];
                let again = null;
                while (S.open('/chatbot/data/extra', 'new_ads').length) {
                    const s = part(S, 'new_ads');
                    order.push(...s.pages);
                    await s.answer(Object.fromEntries(s.pages.map(p => [p, ok(0)])));
                    await S.advance(50);
                }
                return order;
            };
            out({a: await run(11), b: await run(987654), a2: await run(11)});
            JS);
        foreach (['a', 'b'] as $k) {
            foreach ([[0, 1], [4, 5], [8, 9]] as $i => [$from, $first]) {
                $group = array_slice($got[$k], $from, 4);
                sort($group);
                $this->assertSame(array_map(fn ($n) => sprintf('P%02d', $n), range($first, $first + 3)), $group, $k . ': group ' . $i . ' stays together, the visible pages first');
            }
        }
        $this->assertNotSame($got['a'], $got['b'], 'two people do not ask in the same order');
        $this->assertSame($got['a'], $got['a2']);
    }

    public function test_S_337_A6_the_order_is_fixed_for_the_load_and_the_most_asked_page_is_first_inside_a_batch(): void
    {
        $got = $this->screen(<<<'JS'
            const pages = Array.from({length: 9}, (_, i) => 'P' + (i + 1));
            const S = start();
            await shown(S, ...pages.map(p => row(p, 'ad')));
            await part(S, 'stats').answer(stats(1, ...pages));
            await part(S, 'checks').answer(all(good, ...pages));
            await S.advance(50);
            const one = part(S, 'new_ads'), firstBatch = [...one.pages];
            // Nothing is finished: all five are locked, so each has used one try.
            await one.answer(Object.fromEntries(one.pages.map(p => [p, {status: 'pending'}])));
            await S.settle();
            const two = part(S, 'new_ads'), secondBatch = [...two.pages];
            await S.advance(1500); // the first five are due again
            await two.answer({[two.pages[0]]: ok(1), ...Object.fromEntries(two.pages.slice(1).map(p => [p, {status: 'pending'}]))});
            await S.advance(0);
            const three = part(S, 'new_ads');
            out({firstBatch, secondBatch, third: [...three.pages]});
            JS);
        $this->assertCount(5, $got['firstBatch']);
        $this->assertCount(4, $got['secondBatch']);
        $this->assertSame($got['firstBatch'], $got['third'], 'the same order as the first time: it is fixed for the load');
    }

    public function test_S_337_A6_a_pending_answer_uses_no_try_when_it_finished_another_page_and_it_always_ends(): void
    {
        $got = $this->screen(<<<'JS'
            // A slow server: the last page is finished in each answer, the others ran out of its 3 s.
            const pages = Array.from({length: 40}, (_, i) => 'P' + (i + 1));
            const S = start();
            await shown(S, ...pages.map(p => row(p, 'ad')));
            await part(S, 'stats').answer(stats(1, ...pages));
            await part(S, 'checks').answer(all(good, ...pages));
            let requests = 0;
            for (let i = 0; i < 400; i++) {
                await S.advance(500);
                for (const s of S.open('/chatbot/data/extra', 'new_ads')) {
                    requests++;
                    await s.answer(Object.fromEntries(s.pages.map((p, n) => [p, n === s.pages.length - 1 ? (requests % 7 ? ok(requests) : {status: 'not_ad'}) : {status: 'pending'}])));
                }
            }
            // P1 stays pending in every answer while the others in the same answers finish: those answers use none of its tries.
            const U = start({random: () => 0.5}), many = Array.from({length: 120}, (_, i) => 'P' + (i + 1));
            await shown(U, ...many.map(p => row(p, 'ad')));
            await part(U, 'stats').answer(stats(1, ...many));
            await part(U, 'checks').answer(all(good, ...many));
            await U.advance(50);
            let withP1 = 0;
            for (let i = 0; i < 60; i++) {
                await U.advance(13000); // longer than any wait, so P1 is in every second request (the one between is sent before it is due)
                for (const s of U.open('/chatbot/data/extra', 'new_ads')) {
                    if (s.pages.includes('P1')) withP1++;
                    await s.answer(Object.fromEntries(s.pages.map(p => [p, p === 'P1' && s.pages.length > 1 ? {status: 'pending'} : ok(8)])));
                }
            }
            const kept = {withP1, P1: U.row('P1').querySelector('[data-new-count]')?.textContent ?? U.ads('P1')};
            const slow = {requests, unavailable: pages.filter(p => S.ads(p).includes('Unavailable')).length, waiting: pages.filter(p => S.ads(p).includes('Calculating')).length};

            // Any mix of answers ends: each request finishes a page, or uses a try or the one retry of every page it asked for.
            const ends = [];
            for (let seed = 1; seed <= 25; seed++) {
                let x = seed * 7919;
                const random = () => { x = (x * 16807) % 2147483647; return x / 2147483647; };
                const T = start({random}), names = Array.from({length: 12}, (_, i) => 'Q' + i);
                await shown(T, ...names.map(p => row(p, 'ad')));
                await part(T, 'stats').answer(stats(1, ...names));
                await part(T, 'checks').answer(all(good, ...names));
                let n = 0;
                for (let i = 0; i < 2000 && names.some(p => T.ads(p).includes('Calculating')); i++) {
                    await T.advance(1000);
                    for (const s of T.open('/chatbot/data/extra', 'new_ads')) {
                        n++;
                        const roll = random();
                        if (roll < 0.1) await s.answer({}, 500);
                        else await s.answer(Object.fromEntries(s.pages.map(p => [p, random() < 0.75 ? {status: 'pending'} : random() < 0.5 ? ok(1) : {status: 'failed'}])));
                    }
                }
                ends.push([names.every(p => !T.ads(p).includes('Calculating')), n]);
            }
            out({slow, kept, ended: ends.every(e => e[0]), most: Math.max(...ends.map(e => e[1]))});
            JS);
        $this->assertSame(['requests' => 40, 'unavailable' => 0, 'waiting' => 0], $got['slow']);
        $this->assertGreaterThan(6, $got['kept']['withP1'], 'P1 was asked more than six times');
        $this->assertSame('8 new', $got['kept']['P1'], 'answers that finished another page used none of its tries');
        $this->assertTrue($got['ended']);
        $this->assertLessThanOrEqual(12 * 8, $got['most'], '12 pages: at most 6 tries, 1 retry and 1 finishing answer each');
    }

    // B7 hanggang B14

    public function test_S_337_B7_an_answer_without_a_listed_page_is_a_failed_part(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, 'A', 'B');
            for (const name of ['stats', 'checks']) await part(S, name).answer({message: 'maintenance'});
            await S.advance(5000);
            for (const name of ['stats', 'checks']) await part(S, name).answer([]);
            await S.advance(50);
            const bad1 = [S.today('A'), S.check('A').startsWith('Unavailable'), S.qa('#list-parts button').length, S.open('/chatbot/check').length];

            // A null Check is a good answer. A page missing from stats shows Unavailable, with Retry for stats.
            const T = start();
            await shown(T, 'A', 'B', 'constructor', 'message');
            await part(T, 'stats').answer(stats(5, 'A', 'message'));
            await part(T, 'checks').answer({A: null});
            await T.advance(50);
            const missing = {A: T.today('A'), B: T.today('B'), constructor: T.today('constructor'), message: T.today('message'), buttons: T.qa('#list-parts button').map(b => b.getAttribute('data-part')),
                queue: T.open('/chatbot/check').length};
            T.qa('#list-parts button')[0].click();
            await T.settle();
            const during = [T.today('A'), T.today('B')];
            await part(T, 'stats').answer(stats(6, 'A', 'B', 'constructor', 'message'));
            await T.advance(50);
            out({bad1, missing, during, fixed: [T.today('B'), T.today('constructor')], left: T.qa('#list-parts button').length});
            JS);
        $this->assertSame(['Unavailable', true, 2, 0], $got['bad1']);
        $this->assertSame(['A' => '5', 'B' => 'Unavailable', 'constructor' => 'Unavailable', 'message' => '5', 'buttons' => ['stats'], 'queue' => 2], $got['missing']);
        $this->assertSame([['5', 'Calculating...'], ['6', '6'], 0], [$got['during'], $got['fixed'], $got['left']]);
    }

    /** @return array<string, array{0: int, 1: bool}> */
    public static function holds(): array
    {
        return ['401' => [401, false], '403' => [403, false], '419' => [419, false], '429' => [429, true]];
    }

    #[DataProvider('holds')]
    public function test_S_337_B8_no_automatic_check_starts_after_new_ads_was_refused(int $status, bool $retryReleases): void
    {
        $got = $this->screen(str_replace('STATUS', (string) $status, <<<'JS'
            const S = start();
            await shown(S, row('A', 'ad'), 'B');
            await part(S, 'stats').answer(stats(1, 'A', 'B'));
            await part(S, 'checks').answer({A: good, B: null});
            await S.advance(50);
            await part(S, 'new_ads').answer({}, STATUS);
            await S.advance(60000);
            const held = {queue: S.open('/chatbot/check').length, B: S.check('B'), again: !!S.button('Check again', S.row('B'))};
            S.row('A').querySelector('[data-retry]').click();
            await S.settle();
            const during = S.open('/chatbot/check').length;
            await part(S, 'new_ads').answer({A: ok(1)});
            await S.advance(50);
            out({held, during, after: S.open('/chatbot/check').map(s => s.page)});
            JS));
        $this->assertSame(0, $got['held']['queue']);
        $this->assertStringStartsWith('Unavailable', $got['held']['B'], 'never Calculating... for ever');
        $this->assertTrue($got['held']['again']);
        $this->assertSame([0, $retryReleases ? ['B'] : []], [$got['during'], $got['after']]);
    }

    public function test_S_337_B9_a_new_ads_answer_is_used_only_for_the_job_it_was_sent_for(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, row('A', 'ad'), row('B', 'ad'));
            await part(S, 'stats').answer(stats(1, 'A', 'B'));
            await part(S, 'checks').answer(all(good, 'A', 'B'));
            await S.advance(50);
            const old = part(S, 'new_ads');
            const mode = async to => {
                const sel = S.row('A').querySelector('[data-reply-control] select');
                sel.value = to;
                S.fire(sel, 'change');
                await S.settle();
                await S.sent.filter(s => s.method === 'POST' && s.open).at(-1).answer({mode: to});
                await S.advance(50);
            };
            await mode('page');
            const asPage = S.row('A').querySelector('[data-ag-toggle]') === null;
            await mode('ad');
            const again = S.ads('A');
            await old.answer({A: ok(77), B: ok(2)});
            await S.advance(50);
            const ignored = [S.ads('A'), S.row('A').querySelector('[data-new-count]')?.textContent ?? null, S.row('B').querySelector('[data-new-count]').textContent];
            const next = part(S, 'new_ads').pages;
            await part(S, 'new_ads').answer({A: ok(5)});
            await S.advance(50);

            // M9: an answer for a page that is Page-based by then changes nothing, also after it is Ad-based in the next list.
            const T = start();
            await shown(T, row('A', 'ad'), row('B', 'ad'));
            await part(T, 'stats').answer(stats(1, 'A', 'B'));
            await part(T, 'checks').answer(all(good, 'A', 'B'));
            await T.advance(50);
            const late = part(T, 'new_ads'), sel = T.row('A').querySelector('[data-reply-control] select');
            sel.value = 'page';
            T.fire(sel, 'change');
            await T.settle();
            await T.sent.filter(s => s.method === 'POST' && s.open).at(-1).answer({mode: 'page'});
            await T.advance(50);
            await late.answer({A: {status: 'failed'}, B: ok(1)});
            await T.advance(20000);
            out({asPage, again, ignored, next, A: S.row('A').querySelector('[data-new-count]').textContent, page: {asked: T.sent.filter(s => s.part === 'new_ads').length, lines: T.qa('#list-parts button').length}});
            JS);
        $this->assertSame([true, 'New ads: Calculating...'], [$got['asPage'], $got['again']]);
        $this->assertSame(['New ads: Calculating...', null, '2 new'], $got['ignored'], 'the answer of the old job is not used');
        $this->assertSame([['A'], '5 new'], [$got['next'], $got['A']]);
        $this->assertSame(['asked' => 1, 'lines' => 0], $got['page'], 'a page that is Page-based now is not asked again or shown as failed');
    }

    public function test_S_337_B10_a_lost_connection_shows_a_notice_that_keeps_the_callers_message_and_an_older_load_shows_nothing(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, 'A');
            await ready(S, all(good, 'A'), 'A');
            const save = async () => {
                S.cell('A', 'price').click();
                S.paste(S.cell('A', 'price'), String(Math.random()));
                await S.advance(50);
                S.$('bar-save').click();
                await S.settle();
                await S.one('/chatbot/cells').answer({saved: 1, unchanged: 0, skipped: 0, pages: 1, undo: [{page_name: 'A', key: 'price', value: '100'}]});
            };
            await save();
            const first1 = S.one('/chatbot/data');
            await save(); // a newer load
            const second = S.open('/chatbot/data').find(s => s !== first1);
            await first1.fail();
            await S.advance(50);
            const older = S.$('list-lost').textContent;
            await second.fail();
            await S.advance(50);
            const lost = {text: S.$('list-lost').textContent, shown: !S.$('list-lost').classList.contains('hidden'), notice: S.$('notice').textContent, role: S.$('list-lost').getAttribute('role'), rows: S.shown()};
            await save();
            await S.one('/chatbot/data').answer(list('A'));
            await S.advance(50);
            out({older, lost, after: [S.$('list-lost').textContent, S.$('list-lost').classList.contains('hidden')]});
            JS);
        $this->assertSame('', $got['older'], 'M1: a late error of an older load shows nothing');
        $this->assertStringContainsString('could not be loaded', $got['lost']['text']);
        $this->assertStringContainsString('may be old', $got['lost']['text']);
        $this->assertStringStartsWith('Saved 1 field', $got['lost']['notice'], 'the message of the save stays');
        $this->assertSame([true, 'status', ['A']], [$got['lost']['shown'], $got['lost']['role'], $got['lost']['rows']]);
        $this->assertSame(['', true], $got['after'], 'gone after a good list');
    }

    public function test_S_337_B11_retry_keeps_the_focus_in_the_box_and_cannot_be_used_while_a_list_loads(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start(), box = () => S.$('list-parts'), active = () => S.document.activeElement;
            await shown(S, 'A', row('B', 'ad'));
            await part(S, 'stats').answer(stats(1, 'A', 'B'));
            await part(S, 'checks').answer({}, 500);
            await part(S, 'new_ads').answer({}, 429);
            await S.advance(5000);
            await part(S, 'checks').answer({}, 500);
            await S.advance(50);
            const b = S.qa('button', box()).find(x => x.getAttribute('data-part') === 'checks');
            S.press(b).release();
            await S.settle();
            const during = {inBox: box().contains(active()), text: active().textContent, search: active() === S.$('f-q')};
            await part(S, 'checks').answer(all(good, 'A', 'B'));
            await S.advance(50);
            const done = {inBox: box().contains(active()), visible: !box().classList.contains('hidden'), text: active().textContent, search: active() === S.$('f-q')};
            S.$('f-q').focus();
            await S.advance(50);
            const left = box().textContent;

            // While a new list loads: the Retry of the box and of the row are disabled, and say why.
            S.cell('A', 'price').click();
            S.paste(S.cell('A', 'price'), '1');
            await S.advance(50);
            S.$('bar-save').click();
            await S.settle();
            await S.one('/chatbot/cells').answer({saved: 1, unchanged: 0, skipped: 0, pages: 1, undo: [{page_name: 'A', key: 'price', value: '100'}]});
            await S.advance(50);
            const inBox = S.qa('button', box())[0], inRow = S.row('B').querySelector('[data-retry]');
            const loading = {box: inBox?.disabled, row: inRow?.disabled, why: [box().textContent, S.ads('B')]};
            const sent = S.sent.length;
            inBox?.click(); inRow?.click();
            await S.settle();
            const none = S.sent.length - sent;
            await S.one('/chatbot/data').answer({}, 500);
            await S.advance(50);
            out({during, done, left, loading, none, again: S.qa('button', box()).map(x => x.disabled)});
            JS);
        $this->assertSame(['inBox' => true, 'text' => 'Check: Calculating...', 'search' => false], $got['during']);
        $this->assertTrue($got['done']['inBox'] && $got['done']['visible'] && !$got['done']['search'], json_encode($got['done']));
        $this->assertStringNotContainsString('Check', $got['left'], 'the line goes once the focus has left');
        $this->assertSame([true, true], [$got['loading']['box'], $got['loading']['row']]);
        foreach ($got['loading']['why'] as $text) $this->assertStringContainsString('list is loading', $text);
        $this->assertSame(0, $got['none']);
        $this->assertNotContains(true, $got['again'], 'usable again once the list has failed');
        $this->assertNotEmpty($got['again']);
    }

    public function test_S_337_B12_the_check_cell_says_calculating_until_it_starts_and_a_repaint_keeps_escape_and_focus(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start(), pages = ['A', 'B', 'C'];
            await shown(S, ...pages, row('D', 'ad'));
            await part(S, 'stats').answer(stats(1, ...pages, 'D'));
            await part(S, 'checks').answer({A: null, B: null, C: null, D: good});
            await S.advance(50);
            const waiting = S.check('C');
            await part(S, 'new_ads').answer({D: ok(0)});
            await S.advance(50);
            const running = S.open('/chatbot/check').map(s => s.page), states = pages.map(p => S.check(p));

            // A short cell (a problem on a wide screen): closed by Escape, then painted again by a late part.
            const T = start();
            const warned = {...good, warnings: ['Look here']};
            await shown(T, 'A', 'Z');
            await ready(T, all(warned, 'A', 'Z'), 'A', 'Z');
            const toggle = () => T.row('A').querySelector('.cb-chk > button'), box = () => T.row('A').querySelector('.cb-chk');
            toggle().click();
            T.button('Check again', T.row('A')).focus();
            T.key(T.document.activeElement, 'Escape');
            const closed = [box().classList.contains('cb-chk-shut'), T.document.activeElement === toggle()];
            T.$('f-q').focus();
            toggle().click(); // open
            T.key(toggle(), 'Escape');
            T.button('Check again', T.row('A')).focus();
            const shutBefore = box().classList.contains('cb-chk-shut');
            // A reload brings the part back; the same control keeps the focus.
            T.cell('Z', 'price').click();
            T.paste(T.cell('Z', 'price'), '8');
            await T.advance(50);
            T.$('bar-save').click();
            await T.settle();
            await T.one('/chatbot/cells').answer({saved: 1, unchanged: 0, skipped: 0, pages: 1, undo: []});
            toggle().click(); // opens the list that Escape closed: nothing in a closed list can take the focus
            T.button('Check again', T.row('A')).focus();
            await T.one('/chatbot/data').answer(list('A', 'Z'));
            await T.advance(50);
            const gone = T.row('A').querySelector('td[data-check]').contains(T.document.activeElement);
            await part(T, 'stats').answer(stats(1, 'A', 'Z'));
            await part(T, 'checks').answer(all(warned, 'A', 'Z'));
            await T.advance(50);
            out({waiting, running, states, closed, shutBefore, gone, back: T.document.activeElement.textContent, errors: [...S.clock.errors, ...T.clock.errors].map(e => e.message)});
            JS);
        $this->assertSame('Calculating...', $got['waiting']);
        $this->assertSame([['A', 'B'], ['Checking…', 'Checking…', 'Calculating...']], [$got['running'], $got['states']], 'the two that run, and the one that has not started');
        $this->assertSame([[true, true], true], [$got['closed'], $got['shutBefore']]);
        $this->assertSame([true, 'Check again'], [$got['gone'], $got['back']], 'the focus stays in the cell, then goes back to the same control');
        $this->assertSame([], $got['errors']);
    }

    public function test_S_337_B12_a_repaint_keeps_the_list_closed_by_escape(): void
    {
        $got = $this->screen(<<<'JS'
            const warned = {...good, warnings: ['Look here']}, S = start();
            // The warning of the Facebook name is there before the Check, so the short cell exists already.
            await shown(S, row('A', 'page', {facebook: {name: 'Other', differs: true, same_id: [], match: null, source: 'live', checked_at: null}}));
            const toggle = () => S.row('A').querySelector('.cb-chk > button'), box = () => S.row('A').querySelector('.cb-chk');
            toggle().click();
            toggle().focus();
            S.key(toggle(), 'Escape');
            const before = [box().classList.contains('cb-chk-shut'), box().classList.contains('cb-chk-open'), S.document.activeElement === toggle()];
            await part(S, 'stats').answer(stats(1, 'A'));
            await part(S, 'checks').answer(all(warned, 'A'));
            await S.advance(50);
            out({before, after: [box().classList.contains('cb-chk-shut'), box().classList.contains('cb-chk-open'), S.document.activeElement === toggle()], text: toggle().textContent});
            JS);
        $this->assertSame([[true, false, true], [true, false, true]], [$got['before'], $got['after']]);
        $this->assertStringContainsString('2', $got['text'], 'it was painted again');
    }

    public function test_S_337_B13_the_list_is_filtered_again_only_after_the_pointer_is_released(): void
    {
        $got = $this->screen(<<<'JS'
            const run = async focusFirst => {
                const S = start(), pages = ['A', 'B', 'C'];
                await shown(S, ...pages);
                S.filterCheck(['x']);
                await S.advance(50);
                if (focusFirst) S.cell('A', 'price').focus();
                await part(S, 'stats').answer(stats(1, ...pages));
                const down = () => S.press(S.$('changes-open'));
                let press;
                if (focusFirst) {
                    await part(S, 'checks').answer({A: good, B: bad, C: good});
                    await S.advance(50);
                    press = down(); // the focus leaves the table while the button is held
                } else {
                    press = down();
                    await part(S, 'checks').answer({A: good, B: bad, C: good});
                }
                await S.advance(500);
                const whileDown = S.shown(), clicked = press.release();
                const atClick = S.shown();
                await S.advance(50);
                return {whileDown, clicked, atClick, after: S.shown()};
            };
            out({leaving: await run(true), arriving: await run(false)});
            JS);
        foreach ($got as $case => $g) {
            $this->assertSame([['A', 'B', 'C'], true, ['A', 'B', 'C'], ['B']], [$g['whileDown'], $g['clicked'], $g['atClick'], $g['after']], $case);
        }
    }

    public function test_S_337_B14_the_extra_url_is_built_from_the_data_url_and_is_the_route(): void
    {
        $view = (string) file_get_contents(resource_path('views/chatbot/index.blade.php'));
        $this->assertStringNotContainsString("route('chatbot.data.extra')", $view, 'an old route cache has no such name, and the whole screen would fail');
        $html = $this->get('/chatbot/pages/table')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/data-extra-url="([^"]+)"/', $html, $m));
        $this->assertSame(route('chatbot.data.extra'), $m[1]);

        // Ang totoong gamit ng page: ang request ay sa parehong route.
        $got = $this->screen('const S = start(); await shown(S, "A"); out(S.open("/chatbot/data/extra").map(s => s.url.split("?")[0]));');
        $this->assertSame([route('chatbot.data.extra'), route('chatbot.data.extra')], $got);
    }

    // Ang mga isang-linyang pagbabago na walang nakahuling test (M1: B10; M8: B7; M9: B9)

    public function test_S_337_M_an_older_lists_lost_connection_does_not_fail_the_newer_load(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, 'A');
            const save = async () => {
                S.cell('A', 'price').click();
                S.paste(S.cell('A', 'price'), String(S.sent.length));
                await S.advance(50);
                S.$('bar-save').click();
                await S.settle();
                await S.one('/chatbot/cells').answer({saved: 1, unchanged: 0, skipped: 0, pages: 1, undo: [{page_name: 'A', key: 'price', value: '100'}]});
            };
            await save();
            const older = S.one('/chatbot/data');
            await save();
            await S.open('/chatbot/data').find(s => s !== older).answer(list('A'));
            await S.advance(50);
            await older.fail();
            await S.advance(50);
            out({values: [S.today('A'), S.check('A')], open: S.open('/chatbot/data/extra').map(s => s.part), lines: S.qa('#list-parts button').length});
            JS);
        $this->assertSame([['Calculating...', 'Calculating...'], ['stats', 'checks'], 0], [$got['values'], $got['open'], $got['lines']]);
    }

    public function test_S_337_M_a_replaced_check_run_is_not_used_and_the_queue_of_an_old_load_stops_and_runs_once(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start(), pages = ['A', 'B', 'C', 'D'];
            await shown(S, ...pages);
            const none = all(null, ...pages);
            await part(S, 'stats').answer(stats(1, ...pages));
            await part(S, 'checks').answer(none);
            await S.advance(50);
            const first1 = S.open('/chatbot/check');
            const firstPages = first1.map(s => s.page);
            // A reload: the two running Checks and the two that have not started belong to the old load.
            S.cell('A', 'price').click();
            S.paste(S.cell('A', 'price'), '1');
            await S.advance(50);
            S.$('bar-save').click();
            await S.settle();
            await S.one('/chatbot/cells').answer({saved: 1, unchanged: 0, skipped: 0, pages: 1, undo: [{page_name: 'A', key: 'price', value: '100'}]});
            const before = S.sent.length;
            for (const s of first1) await s.answer({page: s.page, ...bad, reasons: ['Old ' + s.page]});
            await S.advance(50);
            const oldQueue = S.sent.slice(before).filter(s => s.path === '/chatbot/check').map(s => s.page);
            await S.one('/chatbot/data').answer(list(...pages));
            await S.advance(50);
            const dropped = S.check('A');
            await part(S, 'stats').answer(stats(1, ...pages));
            await part(S, 'checks').answer(none);
            await S.advance(50);
            const second = S.open('/chatbot/check').map(s => s.page);
            // The queue runs once for a load, also after a Retry of stats.
            for (let i = 0; i < 8; i++) { for (const s of S.open('/chatbot/check')) await s.answer({page: s.page, ...good}); await S.advance(50); }
            const asked = S.sent.filter(s => s.path === '/chatbot/check').length;
            await S.advance(60000);
            out({firstPages, oldQueue, dropped, second, asked, later: S.sent.filter(s => s.path === '/chatbot/check').length, all: pages.map(p => S.check(p).slice(0, 15))});
            JS);
        $this->assertSame([['A', 'B'], [], 'Calculating...'], [$got['firstPages'], $got['oldQueue'], $got['dropped']], 'the old load starts no more Checks, and its results are dropped');
        $this->assertSame([['A', 'B'], 6, 6], [$got['second'], $got['asked'], $got['later']], '2 of the old load and 4 of the new one');
        $this->assertSame(array_fill(0, 4, 'All values pass'), $got['all']);
    }

    public function test_S_337_M_names_that_every_object_has_are_not_taken_from_it(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, 'A', '__proto__', 'constructor');
            await part(S, 'stats').answer(stats(5, 'A'));
            await part(S, 'checks').answer({A: good});
            await S.advance(50);
            const missing = ['__proto__', 'constructor'].map(p => [S.today(p), S.check(p).slice(0, 8)]);

            // The only listed page has such a name: any other answer is a failed part.
            const T = start();
            await shown(T, 'constructor');
            await part(T, 'stats').answer({message: 'maintenance'});
            await T.advance(5000);
            await part(T, 'stats').answer({message: 'maintenance'});
            await T.advance(50);
            out({missing, only: T.today('constructor'), line: T.q('#list-parts').textContent.startsWith('Chats today and Last chat: Unavailable')});
            JS);
        $this->assertSame([['Unavailable', 'Checking'], ['Unavailable', 'Checking']], $got['missing']);
        $this->assertSame(['Unavailable', true], [$got['only'], $got['line']]);
    }

    public function test_S_337_M_a_page_missing_from_a_newer_stats_answer_never_keeps_its_old_number(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, 'A', 'Z');
            await ready(S, all(good, 'A', 'Z'), 'A', 'Z');
            const before = S.today('A');
            S.cell('Z', 'price').click();
            S.paste(S.cell('Z', 'price'), '1');
            await S.advance(50);
            S.$('bar-save').click();
            await S.settle();
            await S.one('/chatbot/cells').answer({saved: 1, unchanged: 0, skipped: 0, pages: 1, undo: [{page_name: 'Z', key: 'price', value: '100'}]});
            await S.one('/chatbot/data').answer(list('A', 'Z'));
            await S.advance(50);
            const kept = S.today('A');
            await part(S, 'stats').answer(stats(9, 'Z'));
            await S.advance(50);
            out({before, kept, A: S.today('A'), Z: S.today('Z'), retry: S.qa('#list-parts button').map(b => b.getAttribute('data-part'))});
            JS);
        $this->assertSame(['1', '1', 'Unavailable', '9', ['stats']], array_values($got));
    }

    public function test_S_337_M_the_queue_waits_for_a_persons_new_ads_retry_when_checks_arrives_during_it(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, row('A', 'ad'), 'B');
            await part(S, 'stats').answer(stats(1, 'A', 'B'));
            await part(S, 'checks').answer({}, 500);
            await S.advance(50);
            await part(S, 'new_ads').answer({}, 429);
            await S.advance(5000);
            await part(S, 'checks').answer({}, 500);
            await S.advance(50);
            S.row('A').querySelector('[data-retry]').click();
            await S.settle();
            S.qa('#list-parts button').find(b => b.getAttribute('data-part') === 'checks').click();
            await S.settle();
            await part(S, 'checks').answer({A: good, B: null});
            await S.advance(50);
            const during = S.open('/chatbot/check').length;
            await part(S, 'new_ads').answer({A: ok(1)});
            await S.advance(50);
            out({during, after: S.open('/chatbot/check').map(s => s.page)});
            JS);
        $this->assertSame([0, ['B']], array_values($got));
    }

    public function test_S_337_B11_the_line_of_a_retry_is_there_also_without_the_focus(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, 'A');
            await part(S, 'stats').answer(stats(1, 'A'));
            await part(S, 'checks').answer({}, 500);
            await S.advance(5000);
            await part(S, 'checks').answer({}, 500);
            await S.advance(50);
            S.qa('#list-parts button')[0].click(); // without moving the focus
            await S.settle();
            const line = S.q('#list-parts [data-line="checks"]');
            const during = [line?.textContent ?? null, line?.getAttribute('tabindex') ?? null, S.$('list-parts').classList.contains('hidden')];
            await part(S, 'checks').answer(all(good, 'A'));
            await S.advance(50);
            out({during, after: [S.$('list-parts').textContent, S.$('list-parts').classList.contains('hidden')]});
            JS);
        $this->assertSame([['Check: Calculating...', '-1', false], ['', true]], array_values($got));
    }

    public function test_S_337_M_the_late_answer_of_a_replaced_check_run_does_not_touch_the_run_that_replaced_it(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, 'A', 'Z');
            await part(S, 'stats').answer(stats(1, 'A', 'Z'));
            await part(S, 'checks').answer({A: null, Z: good});
            await S.advance(50);
            const old = S.one('/chatbot/check');
            S.cell('Z', 'price').click();
            S.paste(S.cell('Z', 'price'), '1');
            await S.advance(50);
            S.$('bar-save').click();
            await S.settle();
            await S.one('/chatbot/cells').answer({saved: 1, unchanged: 0, skipped: 0, pages: 1, undo: [{page_name: 'Z', key: 'price', value: '100'}]});
            await S.one('/chatbot/data').answer(list('A', 'Z'));
            await S.advance(50);
            await part(S, 'stats').answer(stats(1, 'A', 'Z'));
            await part(S, 'checks').answer({A: null, Z: good});
            await S.advance(50);
            const now = S.open('/chatbot/check').find(s => s !== old), running = S.check('A');
            await old.answer({page: 'A', ...bad, reasons: ['Old']});
            await S.advance(50);
            const still = S.check('A');
            await now.answer({page: 'A', ...good});
            await S.advance(50);
            out({running, still, end: S.check('A').slice(0, 15), asked: S.sent.filter(s => s.path === '/chatbot/check').length});
            JS);
        $this->assertSame(['Checking…', 'Checking…', 'All values pass', 2], array_values($got));
    }

    public function test_S_337_M_the_queue_runs_once_for_a_load_also_after_a_retry_of_new_ads(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, row('A', 'ad'), 'B');
            await part(S, 'stats').answer(stats(1, 'A', 'B'));
            await part(S, 'checks').answer({A: good, B: null});
            await S.advance(50);
            await part(S, 'new_ads').answer({A: {status: 'failed'}});
            await S.advance(5000);
            await part(S, 'new_ads').answer({A: {status: 'failed'}});
            await S.advance(50);
            // The queue runs once, and its Check fails. A person's Retry of the new ads doesn't start it again.
            await S.one('/chatbot/check').answer({}, 500);
            await S.advance(50);
            S.row('A').querySelector('[data-retry]').click();
            await S.settle();
            await part(S, 'new_ads').answer({A: ok(2)});
            await S.advance(60000);
            out({asked: S.sent.filter(s => s.path === '/chatbot/check').map(s => s.page), B: S.check('B').slice(0, 21), A: S.row('A').querySelector('[data-new-count]').textContent});
            JS);
        $this->assertSame([['B'], 'Could not check (500)', '2 new'], array_values($got));
    }

    public function test_S_337_M_a_persons_check_of_the_same_page_wins_over_the_queues_and_the_queue_skips_it(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, 'A', 'B', 'C', row('D', 'ad'));
            await part(S, 'stats').answer(stats(1, 'A', 'B', 'C', 'D'));
            await part(S, 'checks').answer({}, 500);
            await S.advance(5000);
            await part(S, 'checks').answer({}, 500);
            await S.advance(50);
            S.button('Check again', S.row('B')).click(); // running when the queue is made
            await S.settle();
            const person = S.one('/chatbot/check');
            S.qa('#list-parts button').find(b => b.getAttribute('data-part') === 'checks').click();
            await S.settle();
            await part(S, 'checks').answer({A: null, B: null, C: null, D: good});
            await S.advance(50);
            await part(S, 'new_ads').answer({D: ok(0)});
            await S.advance(50);
            const queue = S.open('/chatbot/check').filter(s => s !== person).map(s => s.page);
            await person.answer({page: 'B', ...bad, reasons: ['Mine']});
            for (let i = 0; i < 5; i++) { for (const s of S.open('/chatbot/check')) await s.answer({page: s.page, ...good}); await S.advance(50); }
            out({queue, B: S.check('B'), asked: S.sent.filter(s => s.path === '/chatbot/check').map(s => s.page ?? s.body.page_name).sort()});
            JS);
        $this->assertSame(['A', 'C'], $got['queue']);
        $this->assertStringContainsString('Mine', $got['B']);
        $this->assertSame(['A', 'B', 'C'], $got['asked'], 'B is checked once, by the person');
    }

    public function test_S_337_M_only_one_new_ads_request_runs_at_a_time_with_retry_and_a_page_made_ad_based_and_an_old_load_starts_nothing(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start(), pages = ['A', 'B', 'C', 'D', 'E', 'F', 'G'];
            await shown(S, ...pages.map(p => row(p, 'ad')), 'X');
            await part(S, 'stats').answer(stats(1, ...pages, 'X'));
            await part(S, 'checks').answer(all(good, ...pages, 'X'));
            await S.advance(50);
            let most = 0;
            const count = () => { most = Math.max(most, S.open('/chatbot/data/extra', 'new_ads').length); };
            count();
            const one = part(S, 'new_ads');
            await one.answer(Object.fromEntries(one.pages.map((p, i) => [p, i === 0 ? ok(1) : {status: 'failed'}])));
            await S.settle(); count();
            const second = part(S, 'new_ads');
            await second.answer(Object.fromEntries(second.pages.map(p => [p, ok(1)])));
            await S.advance(5000); count();
            // Each failed page fails once more; then the person presses Retry on two of them while another page becomes Ad-based.
            for (let i = 0; i < 6 && S.open('/chatbot/data/extra', 'new_ads').length; i++) { const s = S.open('/chatbot/data/extra', 'new_ads')[0]; await s.answer({[s.pages[0]]: {status: 'failed'}}); await S.advance(50); count(); }
            for (const b of S.qa('[data-retry]').slice(0, 2)) { b.click(); await S.settle(); count(); }
            const sel = S.row('X').querySelector('[data-reply-control] select');
            sel.value = 'ad';
            S.fire(sel, 'change');
            await S.settle();
            await S.sent.filter(s => s.method === 'POST' && s.open).at(-1).answer({mode: 'ad'});
            await S.advance(50); count();

            // The delayed start of a load that a newer one replaced at once.
            const T = start();
            await T.settle();
            await T.one('/chatbot/data').answer(list(row('A', 'ad')));
            const before = T.sent.filter(s => s.part).length;
            const save = T.cell('A', 'price');
            save.click();
            T.paste(save, '1');
            T.$('bar-save').click();
            await T.settle();
            await T.one('/chatbot/cells').answer({saved: 1, unchanged: 0, skipped: 0, pages: 1, undo: []});
            await T.advance(500);
            out({most, before, old: T.sent.filter(s => s.part).length, list: T.open('/chatbot/data').length});
            JS);
        $this->assertSame(1, $got['most']);
        $this->assertSame([0, 0, 1], [$got['before'], $got['old'], $got['list']], 'the parts of the replaced load never start');
    }
}
