<?php

namespace Tests\Feature\Chatblast;

use PHPUnit\Framework\Attributes\DataProvider;

/** Spec 337, amendment 2, mga item 3 hanggang 9: ang buong page (tests/js/pages-screen.cjs), may pekeng orasan. */
class PagesScreenFixesTest extends PagesScreenTestCase
{
    /** Ang mga dagdag na tulong ng bawat script dito. */
    private const HELP = <<<'JS'
        /** A pasted price on a page is saved, which asks for the list again. The test answers that list. */
        async function saveOn(S, page, value = String(S.sent.length)) {
            S.cell(page, 'price').click();
            S.paste(S.cell(page, 'price'), value);
            await S.advance(50);
            S.$('bar-save').click();
            await S.settle();
            await S.one('/chatbot/cells').answer({saved: 1, unchanged: 0, skipped: 0, pages: 1, undo: [{page_name: page, key: 'price', value: '100'}]});
        }
        const retryOf = (S, name) => S.qa('#list-parts button').find(b => b.getAttribute('data-part') === name) ?? null;
        /** Reply values of a page, changed by a person. */
        async function reply(S, page, to) {
            const sel = S.row(page).querySelector('[data-reply-control] select');
            sel.value = to;
            S.fire(sel, 'change');
            await S.settle();
            await S.sent.filter(s => s.method === 'POST' && s.open).at(-1).answer({mode: to});
            await S.advance(50);
        }
        /** checks fails twice, so every page has its own Check again. */
        async function checksFail(S) {
            await part(S, 'checks').answer({}, 500);
            await S.advance(5000);
            await part(S, 'checks').answer({}, 500);
            await S.advance(50);
        }
        const autoChecks = S => S.sent.filter(s => s.path === '/chatbot/check' && s.method === 'GET').map(s => s.page);
        JS;

    private function run2(string $script): mixed
    {
        return $this->screen(self::HELP . "\n" . $script);
    }

    // Item 3 (N1)

    /** @return array<string, array{0: bool}> */
    public static function servers(): array
    {
        return ['the new server' => [true], 'the full answer of an old server' => [false]];
    }

    #[DataProvider('servers')]
    public function test_S_337_N1_the_parts_start_when_the_list_arrives_while_a_link_is_being_typed(bool $later): void
    {
        $got = $this->run2(str_replace('LATER', $later ? 'true' : 'false', <<<'JS'
            const S = start();
            await shown(S, 'A', row('B', 'ad'), 'C');
            await ready(S, all(good, 'A', 'B', 'C'), 'A', 'B', 'C');
            // Paste, Save; then the pencil and a typed link, before its autosave (0.8 s); then the list arrives.
            await saveOn(S, 'A');
            S.cell('C', 'picture').querySelector('.cb-edit').click();
            const box = S.cell('C', 'picture').querySelector('input');
            S.type(box, 'https://example.test/typed.jpg');
            const typing = S.document.activeElement === box, before = saves(S).length;
            const rows = [row('A'), row('B', 'ad'), row('C')];
            await S.one('/chatbot/data').answer(LATER ? list(...rows)
                : {...list(...rows.map(r => ({...r, today: 8, last_chat: null, check: r.page === 'C' ? null : good, ad_new: r.reply === 'ad' ? 6 : null}))), later: undefined});
            await S.advance(50);
            const post = saves(S).slice(before).map(s => [s.body.page_name, s.body.key, s.body.value]);
            const asked = S.open('/chatbot/data/extra').map(s => s.part), error = S.rejections.filter(e => e.includes('no longer a child')).length;
            if (LATER) {
                await part(S, 'stats').answer(stats(8, 'A', 'B', 'C'));
                await part(S, 'checks').answer({A: good, B: good, C: null});
                await S.advance(50);
                await part(S, 'new_ads').answer({B: ok(6)});
            }
            for (const s of saves(S)) if (s.open) await s.answer({status: 'created', value: s.body.value});
            await S.advance(3000);
            const queue = S.open('/chatbot/check').map(s => s.page);
            for (const s of S.open('/chatbot/check')) await s.answer({page: s.page, ...good});
            await S.advance(50);
            out({typing, post, asked, error, queue, today: S.today('A'), checks: ['A', 'B', 'C'].map(p => S.check(p).slice(0, 15)), ads: S.row('B').querySelector('[data-new-count]')?.textContent ?? S.ads('B')});
            JS));
        $this->assertTrue($got['typing']);
        $this->assertSame([['C', 'picture', 'https://example.test/typed.jpg']], $got['post'], 'the edit is sent');
        $this->assertSame($later ? ['stats', 'checks'] : [], $got['asked'], 'the parts are asked for');
        $this->assertSame(1, $got['error'], 'the nested render still throws, as at base');
        $this->assertSame([['C'], '8', array_fill(0, 3, 'All values pass'), '6 new'], [$got['queue'], $got['today'], $got['checks'], $got['ads']]);
    }

    public function test_S_337_N1_the_lines_of_the_parts_are_still_painted_when_the_render_throws(): void
    {
        $got = $this->run2(<<<'JS'
            const S = start();
            await shown(S, 'A', 'C');
            await part(S, 'stats').answer(stats(1, 'A', 'C'));
            await checksFail(S);
            const before = S.$('list-parts').textContent;
            await saveOn(S, 'A');
            const loading = retryOf(S, 'checks').disabled;
            S.cell('C', 'picture').querySelector('.cb-edit').click();
            S.type(S.cell('C', 'picture').querySelector('input'), 'https://example.test/typed.jpg');
            // The full answer of an old server: no part is asked for, so nothing else paints the lines.
            await S.one('/chatbot/data').answer({...list(...['A', 'C'].map(p => row(p, 'page', {today: 1, last_chat: null, check: good, ad_new: null}))), later: undefined});
            await S.advance(50);
            out({before: before.startsWith('Check: Unavailable'), loading, error: S.rejections.some(e => e.includes('no longer a child')), after: [S.$('list-parts').textContent, S.$('list-parts').classList.contains('hidden')]});
            JS);
        $this->assertSame([true, true, true, ['', true]], array_values($got));
    }

    // Item 4 (N2 at N3)

    /** @return array<string, array{0: string}> */
    public static function personsCheck(): array
    {
        return ['it has finished' => ['done'], 'it is still running' => ['running']];
    }

    #[DataProvider('personsCheck')]
    public function test_S_337_N2_an_automatic_check_never_replaces_a_persons_check(string $state): void
    {
        $got = $this->run2(str_replace('STATE', $state, <<<'JS'
            const S = start(), pages = ['A', 'B', 'C', 'D'];
            await shown(S, ...pages);
            await part(S, 'stats').answer(stats(1, ...pages));
            await checksFail(S);
            // The person's Check of C fails, so C is in the queue that starts after a good checks answer.
            const again = p => S.button('Check again', S.row(p));
            again('C').click();
            await S.settle();
            await S.one('/chatbot/check').answer({}, 500);
            await S.advance(50);
            retryOf(S, 'checks').click();
            await S.settle();
            await part(S, 'checks').answer({A: null, B: null, C: null, D: good});
            await S.advance(50);
            const running = autoChecks(S);
            // While A and B run, the person checks C again.
            again('C').click();
            await S.settle();
            const mine = S.sent.filter(s => s.path === '/chatbot/check' && s.method === 'POST').at(-1);
            if ('STATE' === 'done') await mine.answer({page: 'C', ...bad, reasons: ['Mine']});
            for (const p of ['A', 'B']) await S.sent.find(s => s.path === '/chatbot/check' && s.page === p && s.method === 'GET').answer({page: p, ...good});
            await S.advance(50);
            const auto = autoChecks(S);
            for (const s of S.open('/chatbot/check')) if (s !== mine) await s.answer({page: s.page, ...good});
            if ('STATE' === 'running') await mine.answer({page: 'C', ...bad, reasons: ['Mine']});
            await S.advance(50);
            out({running, auto, C: S.check('C')});
            JS));
        $this->assertSame([['A', 'B'], ['A', 'B']], [$got['running'], $got['auto']], 'no automatic Check of C');
        $this->assertStringContainsString('Mine', $got['C']);
    }

    /** @return array<string, array{0: int}> */
    public static function refusals(): array
    {
        return ['401' => [401], '403' => [403], '419' => [419], '429' => [429]];
    }

    #[DataProvider('refusals')]
    public function test_S_337_N3_a_hold_stops_a_running_queue_and_only_a_good_retry_after_a_429_starts_it_again(int $status): void
    {
        $got = $this->run2(str_replace('STATUS', (string) $status, <<<'JS'
            const S = start(), pages = ['A', 'B', 'C', 'D', 'E'];
            await shown(S, row('X', 'ad'), row('Y', 'ad'), ...pages);
            await part(S, 'stats').answer(stats(1, 'X', 'Y', ...pages));
            await part(S, 'checks').answer({X: good, Y: good, ...all(null, ...pages)});
            await S.advance(50);
            // Both new ads pages fail twice, so the queue starts: A and B run.
            await part(S, 'new_ads').answer({X: {status: 'failed'}, Y: {status: 'failed'}});
            await S.advance(5000);
            for (let i = 0; i < 2; i++) { const s = part(S, 'new_ads'); await s.answer({[s.pages[0]]: {status: 'failed'}}); await S.advance(50); }
            const started = autoChecks(S);
            const check = p => S.sent.find(s => s.path === '/chatbot/check' && s.page === p);
            // A person's Retry of the new ads is refused while the queue runs.
            S.row('X').querySelector('[data-retry]').click();
            await S.settle();
            await part(S, 'new_ads').answer({}, STATUS);
            await S.advance(50);
            await check('A').answer({}, 500); // it fails, and it isn't checked again by itself
            await S.advance(50);
            const held = {auto: autoChecks(S), C: S.check('C')};
            // The next Retry is on its way when the other running Check ends: nothing may start yet.
            S.row('X').querySelector('[data-retry]').click();
            await S.settle();
            await check('B').answer({page: 'B', ...good});
            await S.advance(50);
            const during = autoChecks(S);
            await part(S, 'new_ads').answer({X: ok(1)});
            await S.advance(50);
            const after = autoChecks(S);
            for (let i = 0; i < 6; i++) { for (const s of S.open('/chatbot/check')) await s.answer({page: s.page, ...good}); await S.advance(50); }
            // Another good Retry starts nothing more.
            S.row('Y').querySelector('[data-retry]').click();
            await S.settle();
            await part(S, 'new_ads').answer({Y: ok(2)});
            await S.advance(60000);
            out({started, held, during, after, end: autoChecks(S), shown: pages.map(p => S.check(p).slice(0, 15))});
            JS));
        $this->assertSame([['A', 'B'], ['A', 'B'], ['A', 'B']], [$got['started'], $got['held']['auto'], $got['during']], 'no new automatic Check while it is held, or before the Retry has finished');
        $this->assertStringStartsWith('Unavailable', $got['held']['C']);
        if ($status === 429) {
            $this->assertSame(['A', 'B', 'C', 'D'], $got['after'], 'the good Retry starts them again, two at a time');
            $this->assertSame(['A', 'B', 'C', 'D', 'E'], $got['end'], 'each page at most once, also the one that failed');
            $this->assertSame(['Could not check', ...array_fill(0, 4, 'All values pass')], $got['shown']);
        } else {
            $this->assertSame([['A', 'B'], ['A', 'B']], [$got['after'], $got['end']], 'still held');
            $this->assertStringStartsWith('Unavailable', $got['shown'][2]);
        }
    }

    public function test_S_337_N3_a_check_that_ends_during_the_retry_after_a_429_starts_no_other(): void
    {
        $got = $this->run2(<<<'JS'
            const S = start(), pages = ['A', 'B', 'C', 'D', 'E'];
            await shown(S, row('X', 'ad'), ...pages);
            await part(S, 'stats').answer(stats(1, 'X', ...pages));
            await part(S, 'checks').answer({X: good, ...all(null, ...pages)});
            await S.advance(50);
            for (let i = 0; i < 2; i++) { await part(S, 'new_ads').answer({X: {status: 'failed'}}); await S.advance(5000); }
            const check = p => S.sent.find(s => s.path === '/chatbot/check' && s.page === p), started = autoChecks(S);
            // A and B run during the whole hold: the old queue still has its pages when the Retry clears the hold.
            S.row('X').querySelector('[data-retry]').click();
            await S.settle();
            await part(S, 'new_ads').answer({}, 429);
            await S.advance(50);
            S.row('X').querySelector('[data-retry]').click();
            await S.settle();
            await check('A').answer({page: 'A', ...good});
            await check('B').answer({page: 'B', ...good});
            await S.advance(50);
            const during = autoChecks(S);
            await part(S, 'new_ads').answer({X: ok(1)});
            await S.advance(50);
            out({started, during, after: autoChecks(S)});
            JS);
        $this->assertSame([['A', 'B'], ['A', 'B'], ['A', 'B', 'C', 'D']], [$got['started'], $got['during'], $got['after']]);
    }

    // Item 5 (N4)

    public function test_S_337_N4_a_failed_page_made_page_based_takes_its_retry_line_with_it(): void
    {
        $got = $this->run2(<<<'JS'
            const S = start();
            await shown(S, row('X', 'ad'), 'B', 'Y');
            await part(S, 'stats').answer(stats(1, 'X', 'B', 'Y'));
            await part(S, 'checks').answer(all(good, 'X', 'B', 'Y'));
            await S.advance(50);
            await part(S, 'new_ads').answer({X: {status: 'failed'}});
            await S.advance(5000);
            await part(S, 'new_ads').answer({X: {status: 'failed'}});
            await S.advance(50);
            const before = !!retryOf(S, 'new_ads');
            await reply(S, 'X', 'page');
            const after = [S.$('list-parts').textContent, S.$('list-parts').classList.contains('hidden')];

            // A person's Retry is waiting (its line says Calculating...) when its page is made Page-based.
            const T = start();
            await shown(T, row('X', 'ad'), 'B', 'Y');
            await part(T, 'stats').answer(stats(1, 'X', 'B', 'Y'));
            await part(T, 'checks').answer(all(good, 'X', 'B', 'Y'));
            await T.advance(50);
            await part(T, 'new_ads').answer({X: {status: 'failed'}});
            await T.advance(5000);
            await part(T, 'new_ads').answer({X: {status: 'failed'}});
            await T.advance(50);
            retryOf(T, 'new_ads').click();
            await T.settle();
            const waiting = T.$('list-parts').textContent;
            await reply(T, 'X', 'page');
            const dropped = T.$('list-parts').textContent;
            // Another page that becomes Ad-based later wasn't retried by anyone: no line.
            await reply(T, 'Y', 'ad');
            const other = [T.ads('Y'), T.$('list-parts').textContent];
            // The old answer repaints the lines while that page still waits.
            await part(T, 'new_ads').answer({X: {status: 'failed'}});
            await T.advance(50);
            out({before, after, waiting, dropped, other, later: [T.ads('Y'), T.$('list-parts').textContent]});
            JS);
        $this->assertSame([true, ['', true]], [$got['before'], $got['after']]);
        $this->assertSame(['New ads of some pages: Calculating...', '', ['New ads: Calculating...', '']], [$got['waiting'], $got['dropped'], $got['other']]);
        $this->assertSame(['New ads: Calculating...', ''], $got['later']);
    }

    /** @return array<string, array{0: int, 1: array<int, string>}> */
    public static function lastPage(): array
    {
        return ['after a 429, the missing Checks start' => [429, ['B']], 'after a 403, they stay held' => [403, []]];
    }

    #[DataProvider('lastPage')]
    public function test_S_337_N4_the_last_page_made_page_based_releases_only_a_429_hold(int $status, array $queue): void
    {
        $got = $this->run2(str_replace('STATUS', (string) $status, <<<'JS'
            const S = start();
            await shown(S, row('X', 'ad'), row('Y', 'ad'), 'B');
            await part(S, 'stats').answer(stats(1, 'X', 'Y', 'B'));
            await part(S, 'checks').answer({X: good, Y: good, B: null});
            await S.advance(50);
            await part(S, 'new_ads').answer({}, STATUS);
            await S.advance(50);
            await reply(S, 'X', 'page');
            const one = [autoChecks(S), S.check('B').slice(0, 11)];
            await reply(S, 'Y', 'page');
            out({one, both: autoChecks(S)});
            JS));
        $this->assertSame([[], 'Unavailable'], $got['one'], 'one page is left: still held');
        $this->assertSame($queue, $got['both']);
    }

    public function test_S_337_N4_a_page_made_ad_based_during_a_reload_that_fails_is_unavailable_with_a_working_retry(): void
    {
        $got = $this->run2(<<<'JS'
            const run = async fail => {
                const S = start();
                await shown(S, 'A', row('B', 'ad'));
                await ready(S, all(good, 'A', 'B'), 'A', 'B');
                await saveOn(S, 'B');
                await reply(S, 'A', 'ad');
                const during = S.ads('A');
                await fail(S.one('/chatbot/data'));
                await S.advance(50);
                const after = S.ads('A'), line = !!retryOf(S, 'new_ads'), other = S.ads('B');
                S.row('A').querySelector('[data-retry]')?.click();
                await S.settle();
                const asked = S.open('/chatbot/data/extra', 'new_ads').map(s => s.pages);
                if (asked.length) await part(S, 'new_ads').answer({A: ok(4)});
                await S.advance(50);
                return {during, after, line, other, asked, end: S.row('A').querySelector('[data-new-count]')?.textContent ?? null};
            };
            out({error: await run(s => s.answer({}, 500)), lost: await run(s => s.fail())});
            JS);
        foreach ($got as $case => $g) {
            $this->assertSame(['during' => 'New ads: Calculating...', 'after' => 'New ads: UnavailableRetry', 'line' => true, 'other' => '', 'asked' => [['A']], 'end' => '4 new'], $g, $case);
        }
    }

    // Item 6 (N5)

    public function test_S_337_N5_check_again_keeps_the_focus_in_a_popup_that_is_open_only_because_of_it(): void
    {
        $got = $this->run2(<<<'JS'
            const warned = {...good, warnings: ['Look here']};
            const S = start();
            await shown(S, row('X', 'ad'), 'A');
            await part(S, 'stats').answer(stats(1, 'X', 'A'));
            await part(S, 'checks').answer({X: good, A: warned});
            await S.advance(50);
            await part(S, 'new_ads').answer({X: {status: 'failed'}});
            await S.advance(5000);
            await part(S, 'new_ads').answer({X: {status: 'failed'}});
            await S.advance(50);
            const box = () => S.row('A').querySelector('.cb-chk'), again = () => S.button('Check again', S.row('A')), at = () => S.document.activeElement;
            const look = () => ({focus: at() === again(), visible: S.canShow(again()), open: box().classList.contains('cb-chk-open'), expanded: box().querySelector('button').getAttribute('aria-expanded')});
            again().focus();
            const closed = at() === again();
            box().querySelector('button').focus();
            again().focus();
            const before = look(), old = again();
            // A 429 on New ads repaints every Check cell.
            S.row('X').querySelector('[data-retry]').click();
            await S.settle();
            await part(S, 'new_ads').answer({}, 429);
            await S.advance(50);
            const repainted = again() !== old, after = look();
            // Back when the result is there again, after a list without it.
            await saveOn(S, 'X');
            box().querySelector('button').focus();
            again().focus();
            await S.one('/chatbot/data').answer(list(row('X', 'ad'), 'A'));
            await S.advance(50);
            const gone = at() === S.row('A').querySelector('td[data-check]');
            await part(S, 'stats').answer(stats(1, 'X', 'A'));
            await part(S, 'checks').answer({X: good, A: warned});
            await S.advance(50);
            out({closed, before, repainted, after, gone, back: look()});
            JS);
        $focused = ['focus' => true, 'visible' => true, 'open' => false, 'expanded' => 'false'];
        $this->assertFalse($got['closed'], 'the setup: nothing in the closed popup can take the focus');
        $this->assertSame([$focused, true, $focused], [$got['before'], $got['repainted'], $got['after']]);
        $this->assertSame([true, $focused], [$got['gone'], $got['back']]);
    }

    public function test_S_337_N5_when_the_control_cannot_take_the_focus_the_toggle_does_then_the_cell(): void
    {
        $got = $this->run2(<<<'JS'
            const warned = {...good, warnings: ['Look here']};
            const S = start();
            await shown(S, 'A', 'Z');
            await ready(S, all(good, 'A', 'Z'), 'A', 'Z');
            const td = () => S.row('A').querySelector('td[data-check]'), at = () => S.document.activeElement;
            // Check again in a plain cell (no popup); the new result has a closed popup.
            S.button('Check again', S.row('A')).focus();
            const before = at().textContent;
            at().click();
            await S.settle();
            const running = [td().textContent, at() === td()];
            await S.one('/chatbot/check').answer({page: 'A', ...warned});
            await S.advance(50);
            const toggle = td().querySelector('.cb-chk > button');
            out({before, running, toggle: at() === toggle, open: td().querySelector('.cb-chk').classList.contains('cb-chk-open'),
                popup: S.canShow(S.button('Check again', S.row('A')))});
            JS);
        $this->assertSame(['Check again', ['Checking…', true], true, false], [$got['before'], $got['running'], $got['toggle'], $got['open']]);
        $this->assertTrue($got['popup'], 'the focus on the toggle shows the popup (focus-within), as it does for anyone who tabs there');
    }

    // Item 7 (N6)

    public function test_S_337_N6_after_a_touch_the_list_is_filtered_after_the_click_or_after_350_ms(): void
    {
        $got = $this->run2(<<<'JS'
            const scene = async () => {
                const S = start(), pages = ['A', 'B', 'C'];
                await shown(S, ...pages);
                S.filterCheck(['x']);
                await S.advance(50);
                await part(S, 'stats').answer(stats(1, ...pages));
                return S;
            };
            const arrive = S => part(S, 'checks').answer({A: good, B: bad, C: good});

            // The finger goes down, the Checks arrive, the finger goes up, and the click comes 300 ms later.
            const S = await scene();
            const target = S.row('A').querySelector('.cb-pick'), top = S.shown()[0];
            // The browser clicks what is under the finger then: the first row of the list that is shown at that moment.
            const tap = S.tap(target, () => S.row(S.shown()[0]).querySelector('.cb-pick'));
            await arrive(S);
            tap.up();
            await S.advance(100);
            S.fire(S.row('C'), 'pointermove', {pointerType: 'mouse', buttons: 0}); // a mouse that moves doesn't end the wait for the click
            await S.advance(200);
            const waiting = S.shown();
            tap.click();
            const ticked = S.picked();
            S.document.activeElement.blur?.();
            await S.advance(1);
            const afterClick = S.shown();

            // No click (a long press or a scroll): after 350 ms.
            const T = await scene();
            const press = T.tap(T.$('changes-open'));
            await arrive(T);
            press.up();
            await T.advance(340);
            const at340 = T.shown();
            await T.advance(15);
            const at355 = T.shown();

            // A second finger press during the wait starts the wait again.
            const U = await scene();
            const one = U.tap(U.$('changes-open'));
            await arrive(U);
            one.up();
            await U.advance(200);
            U.tap(U.$('changes-open'));
            await U.advance(1000);
            out({top, waiting, ticked, afterClick, at340, at355, second: U.shown()});
            JS);
        $this->assertSame(['A', ['A', 'B', 'C'], ['A'], ['B']], [$got['top'], $got['waiting'], $got['ticked'], $got['afterClick']], 'the click lands on the row that was touched');
        $this->assertSame([['A', 'B', 'C'], ['B']], [$got['at340'], $got['at355']]);
        $this->assertSame(['A', 'B', 'C'], $got['second'], 'the second press holds it');
    }

    /** @return array<string, array{0: string, 1: string, 2: array<int, string>}> */
    public static function endsOfAPress(): array
    {
        return ['dragend' => ['dragend', '{}', ['B']], 'a move with no button pressed' => ['pointermove', '{buttons: 0}', ['B']], 'a move with the button pressed' => ['pointermove', '{buttons: 1}', ['A', 'B', 'C']]];
    }

    #[DataProvider('endsOfAPress')]
    public function test_S_337_N6_a_press_without_a_pointerup_ends_with_dragend_or_a_move_without_a_button(string $event, string $extra, array $shown): void
    {
        $got = $this->run2(strtr(<<<'JS'
            const S = start(), pages = ['A', 'B', 'C'];
            await shown(S, ...pages);
            S.filterCheck(['x']);
            await S.advance(50);
            await part(S, 'stats').answer(stats(1, ...pages));
            S.fire(S.$('changes-open'), 'pointerdown', {pointerType: 'mouse', buttons: 1});
            await part(S, 'checks').answer({A: good, B: bad, C: good});
            await S.advance(500);
            const held = S.shown();
            S.fire(S.$('changes-open'), 'EVENT', EXTRA);
            await S.advance(50);
            out({held, after: S.shown()});
            JS, ['EVENT' => $event, 'EXTRA' => $extra]));
        $this->assertSame([['A', 'B', 'C'], $shown], [$got['held'], $got['after']]);
    }

    // Item 8 (N7 at N8)

    /** @return array<string, array{0: string}> */
    public static function wrongAnswers(): array
    {
        return ['a message' => ['{message: "maintenance"}'], 'no columns' => ['{rows: first.rows}'], 'rows is an object' => ['{rows: {}, columns: first.columns}'],
            'null' => ['null'], 'a list' => ['[]'], 'not JSON' => ['undefined']];
    }

    #[DataProvider('wrongAnswers')]
    public function test_S_337_N7_a_list_answer_that_cannot_be_used_changes_nothing_and_a_save_still_works(string $answer): void
    {
        $got = $this->run2(str_replace('ANSWER', $answer, <<<'JS'
            const S = start();
            await shown(S, 'A', 'B');
            await part(S, 'stats').answer(stats(1, 'A', 'B'));
            await checksFail(S);
            await saveOn(S, 'A');
            const loading = retryOf(S, 'checks').disabled;
            await S.one('/chatbot/data').answer(ANSWER);
            await S.advance(50);
            const after = {text: S.$('list-lost').textContent, rows: S.shown(), retry: retryOf(S, 'checks')?.disabled ?? null, price: S.cell('B', 'price').textContent.slice(0, 3)};
            const before = saves(S).length;
            S.cell('B', 'price').querySelector('.cb-edit').click();
            S.type(S.$('long-text'), '321');
            await S.advance(1000);
            out({loading, after, sent: saves(S).slice(before).map(s => [s.body.page_name, s.body.value]), errors: S.clock.errors.map(e => e.message)});
            JS));
        $this->assertTrue($got['loading']);
        $this->assertSame('The list could not be loaded. The values on screen may be old.', $got['after']['text']);
        $this->assertSame([['A', 'B'], false, '100'], [$got['after']['rows'], $got['after']['retry'], $got['after']['price']]);
        $this->assertSame([[['B', '321']], []], [$got['sent'], $got['errors']], 'the save is sent');
    }

    public function test_S_337_N8_only_a_network_error_says_no_connection_and_an_older_wrong_answer_shows_nothing(): void
    {
        $got = $this->run2(<<<'JS'
            const S = start();
            await shown(S, 'A');
            await ready(S, all(good, 'A'), 'A');
            await saveOn(S, 'A');
            await S.one('/chatbot/data').fail();
            await S.advance(50);
            const network = S.$('list-lost').textContent;
            await saveOn(S, 'A');
            const older = S.one('/chatbot/data');
            await saveOn(S, 'A');
            await older.answer({message: 'maintenance'});
            await S.advance(50);
            const waiting = S.$('list-lost').textContent;
            await S.one('/chatbot/data').answer(list('A'));
            await S.advance(50);
            const good1 = S.$('list-lost').textContent;

            // The first list of the page.
            const T = start();
            await T.settle();
            await T.one('/chatbot/data').answer({message: 'maintenance'});
            await T.advance(50);
            out({network, waiting, good1, first: T.$('list-lost').textContent});
            JS);
        $this->assertSame('The list could not be loaded: no connection. The values on screen may be old.', $got['network']);
        $this->assertSame([$got['network'], ''], [$got['waiting'], $got['good1']], 'the older answer changes nothing');
        $this->assertSame('The list could not be loaded. Reload the page.', $got['first']);
    }

    // Item 9 (N9)

    public function test_S_337_N9_a_cleared_range_says_so_beside_a_more_useful_notice(): void
    {
        $got = $this->run2(<<<'JS'
            // A late part, with no other notice.
            const run = async checks => {
                const S = start(), pages = ['A', 'B', 'C'];
                await shown(S, ...pages);
                S.filterCheck(['x']);
                await S.advance(50);
                S.cell('A', 'price').click();
                S.fire(S.cell('C', 'price'), 'click', {shiftKey: true});
                S.document.activeElement.blur?.();
                await part(S, 'stats').answer(stats(1, ...pages));
                await part(S, 'checks').answer(checks);
                await S.advance(50);
                return [S.selected(), S.$('notice').textContent];
            };
            // A reload after a save, whose message is more useful.
            const reload = async names => {
                const S = start();
                await shown(S, 'A', 'B', 'C');
                await ready(S, all(good, 'A', 'B', 'C'), 'A', 'B', 'C');
                await saveOn(S, 'A');
                S.cell('A', 'price').click();
                S.fire(S.cell('C', 'price'), 'click', {shiftKey: true});
                const cls = S.$('notice').className;
                await S.one('/chatbot/data').answer(list(...names));
                await S.advance(50);
                return [S.selected(), S.$('notice').textContent, S.$('notice').className === cls];
            };
            // Cleared twice with no other notice in between: said once.
            const twice = async () => {
                const S = start(), pages = ['A', 'B', 'C'];
                await shown(S, ...pages);
                S.filterCheck(['x']);
                await S.advance(50);
                const select = () => { S.cell('A', 'price').click(); S.fire(S.cell('C', 'price'), 'click', {shiftKey: true}); S.document.activeElement.blur?.(); };
                select();
                await part(S, 'stats').answer(stats(1, ...pages));
                await part(S, 'checks').answer({A: bad, B: good, C: bad});
                await S.advance(50);
                select();
                const again1 = S.selected();
                S.button('Check again', S.row('C')).click();
                await S.settle();
                await S.one('/chatbot/check').answer({page: 'C', ...good});
                S.search('');
                await S.advance(50);
                return [again1, S.shown(), S.selected(), S.$('notice').textContent];
            };
            out({twice: await twice(), late: await run({A: bad, B: good, C: bad}), same: await run({A: bad, B: bad, C: bad}), added: await reload(['A', 'A2', 'B', 'C']), kept: await reload(['A', 'B', 'C'])});
            JS);
        $this->assertSame([[], 'Selection cleared because the list changed.'], $got['late']);
        $this->assertSame([['A', 'C'], ['A'], [], 'Selection cleared because the list changed.'], $got['twice']);
        $this->assertSame([['A', 'B', 'C'], ''], $got['same'], 'nothing was cleared');
        $this->assertSame([[], 'Saved 1 field on 1 page. Selection cleared because the list changed.', true], $got['added']);
        $this->assertSame([['A', 'B', 'C'], 'Saved 1 field on 1 page.', true], $got['kept']);
    }
}
