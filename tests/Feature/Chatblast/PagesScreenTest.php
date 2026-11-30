<?php

namespace Tests\Feature\Chatblast;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 337, amendment 1, A1 hanggang A4: ang buong page (tests/js/pages-screen.cjs), hindi mga bahagi nito na may pamalit.
 */
class PagesScreenTest extends PagesScreenTestCase
{
    public function test_S_337_A_the_whole_page_runs_shows_the_list_and_saves_an_edit(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, 'A', row('B', 'ad'));
            const waiting = [S.today('A'), S.check('A'), S.ads('B')];
            await part(S, 'stats').answer(stats(7, 'A', 'B'));
            await part(S, 'checks').answer(all(good, 'A', 'B'));
            await part(S, 'new_ads').answer({B: ok(3)});
            await S.advance(50);
            const arrived = [S.today('A'), S.check('A').startsWith('All values pass'), S.row('B').querySelector('[data-new-count]').textContent];
            S.cell('A', 'price').querySelector('.cb-edit').click();
            S.type(S.$('long-text'), '555');
            await S.advance(1000);
            const sent = saves(S).map(s => s.body);
            await saves(S)[0].answer({status: 'replaced', value: '555'});
            await S.advance(3000);
            out({shown: S.shown(), waiting, arrived, sent, price: S.cell('A', 'price').textContent.slice(0, 3), errors: S.clock.errors.map(String), rejections: S.rejections});
            JS);
        $this->assertSame(['A', 'B'], $got['shown']);
        $this->assertSame(['Calculating...', 'Calculating...', 'New ads: Calculating...'], $got['waiting']);
        $this->assertSame(['7', true, '3 new'], $got['arrived']);
        $this->assertSame([['page_name' => 'A', 'key' => 'price', 'value' => '555']], $got['sent']);
        $this->assertSame(['555', [], []], [$got['price'], $got['errors'], $got['rejections']]);
    }

    // A1 at A2: ang Check na pumalya

    public function test_S_337_A1_a_failed_check_shows_its_error_and_a_save_search_and_retry_still_work(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, 'A', 'B', row('C', 'ad'));
            await part(S, 'stats').answer(stats(1, 'A', 'B', 'C'));
            // Every Check fails: the part itself (so each page has its own Check again), then the person's Check of A.
            await part(S, 'checks').answer({}, 500);
            for (const s of S.open('/chatbot/data/extra', 'new_ads')) await s.answer({C: ok(0)});
            await S.advance(5000);
            await part(S, 'checks').answer({}, 500);
            await S.advance(50);
            S.button('Check again', S.row('A')).click();
            await S.settle();
            await S.one('/chatbot/check').answer({error: 'SECRET'}, 500);
            await S.advance(50);
            const error = S.check('A'), again = !!S.button('Check again', S.row('A'));

            // A save on another row sends its POST.
            let saveError = null;
            S.cell('B', 'price').querySelector('.cb-edit').click();
            S.type(S.$('long-text'), '777');
            await S.advance(1000);
            const posts = saves(S).map(s => s.body.page_name + '=' + s.body.value);
            for (const s of saves(S)) if (s.open) await s.answer({status: 'replaced', value: s.body.value});
            await S.advance(3000);

            // Search hides the other rows.
            let searchError = null;
            try { S.search('B'); } catch (e) { searchError = String(e.message); }
            await S.advance(50);
            const found = S.shown();
            try { S.search(''); } catch (e) { searchError = String(e.message); }
            await S.advance(50);

            // Retry for Check asks the server, and after a good answer the missing Checks start.
            const before = S.sent.filter(s => s.part === 'checks').length;
            let retryError = null;
            try { S.qa('#list-parts button').find(b => b.getAttribute('data-part') === 'checks').click(); } catch (e) { retryError = String(e.message); }
            await S.settle();
            const retried = S.sent.filter(s => s.part === 'checks').length - before;
            if (S.open('/chatbot/data/extra', 'checks').length) await part(S, 'checks').answer({A: good, B: null, C: good});
            await S.advance(50);
            out({error, again, posts, saveError, found, searchError, retried, retryError, A: S.check('A'), queue: S.open('/chatbot/check').map(s => s.page), errors: S.clock.errors.map(e => e.message), rejections: S.rejections});
            JS);
        $this->assertStringStartsWith('Could not check (500)', $got['error']);
        $this->assertStringNotContainsString('SECRET', $got['error']);
        $this->assertTrue($got['again'], 'Check again is offered for the error');
        $this->assertSame(['B=777'], $got['posts'], 'the save of another row is sent');
        $this->assertSame([['B'], null], [$got['found'], $got['searchError']], 'search hides the other rows');
        $this->assertSame([1, null], [$got['retried'], $got['retryError']], 'Retry asks the server');
        $this->assertStringStartsWith('All values pass', $got['A']);
        $this->assertSame(['B'], $got['queue'], 'the missing Check starts');
        $this->assertSame([[], []], [$got['errors'], $got['rejections']]);
    }

    public function test_S_337_A1_new_ads_and_the_missing_checks_start_after_a_persons_check_fails_first(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            // The last good list was shown; the person presses Check again on A, and it fails while the parts are still loading.
            await shown(S, 'A', 'B', row('C', 'ad'));
            await ready(S, {A: good, B: good, C: good}, 'A', 'B', 'C');
            S.button('Check again', S.row('A')).click();
            await S.settle();
            await S.one('/chatbot/check').answer({}, 500);
            await S.advance(50);
            // A reload (after a save elsewhere): the failed Check must not stop the new list or its parts.
            S.cell('B', 'price').querySelector('.cb-edit').click();
            S.type(S.$('long-text'), '9');
            await S.advance(1000);
            const sent = saves(S).length;
            S.$('long-close')?.click();
            for (const s of saves(S)) if (s.open) await s.answer({status: 'replaced', value: '9'});
            await S.advance(3000);
            S.$('ai-site-open'); // the page is still alive
            const alive = S.shown();
            out({sent, alive, A: S.check('A'), errors: S.clock.errors.map(e => e.message), rejections: S.rejections});
            JS);
        $this->assertSame([1, ['A', 'B', 'C']], [$got['sent'], $got['alive']]);
        $this->assertStringStartsWith('Could not check (500)', $got['A']);
        $this->assertSame([[], []], [$got['errors'], $got['rejections']]);

        // Sa parehong load: pumalya ang Check ng tao habang naghihintay pa ang mga bahagi.
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, 'A', 'B', row('C', 'ad'));
            await part(S, 'checks').answer({}, 500);
            await S.advance(4000);
            await S.advance(1000);
            await part(S, 'checks').answer({}, 500);
            await S.advance(50);
            S.button('Check again', S.row('A')).click();
            await S.settle();
            await S.one('/chatbot/check').fail();
            await S.advance(50);
            S.qa('#list-parts button').find(b => b.getAttribute('data-part') === 'checks').click();
            await S.settle();
            const asked = S.open('/chatbot/data/extra', 'checks').length;
            if (asked) await part(S, 'checks').answer({A: null, B: null, C: good});
            await part(S, 'stats').answer(stats(1, 'A', 'B', 'C'));
            await S.advance(50);
            const ads = S.open('/chatbot/data/extra', 'new_ads').length;
            for (const s of S.open('/chatbot/data/extra', 'new_ads')) await s.answer({C: ok(2)});
            await S.advance(50);
            out({asked, ads, queue: S.open('/chatbot/check').map(s => s.page), errors: S.clock.errors.map(e => e.message)});
            JS);
        $this->assertSame([1, 1], [$got['asked'], $got['ads']]);
        $this->assertSame(['A', 'B'], $got['queue'], 'A2: the queue checks the page whose Check failed');
        $this->assertSame([], $got['errors']);
    }

    public function test_S_337_A2_a_failed_check_gives_way_to_a_good_saved_one_and_a_running_or_good_one_does_not(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start();
            await shown(S, 'F', 'R', 'G');
            // The parts are held back; three Checks of a person: F fails, R is still running, G is good.
            // (Check again is offered only once checks has failed or a Check is known, so it fails once first.)
            await part(S, 'stats').answer(stats(1, 'F', 'R', 'G'));
            await part(S, 'checks').answer({}, 500);
            await S.advance(5000);
            await part(S, 'checks').answer({}, 500);
            await S.advance(50);
            for (const p of ['F', 'R', 'G']) { S.button('Check again', S.row(p)).click(); await S.settle(); }
            const of = p => S.open('/chatbot/check').find(s => s.body?.page_name === p);
            await of('F').answer({}, 503);
            await of('G').answer({page: 'G', ...bad, reasons: ['Mine']});
            await S.advance(50);
            S.qa('#list-parts button').find(b => b.getAttribute('data-part') === 'checks').click();
            await S.settle();
            if (S.open('/chatbot/data/extra', 'checks').length) await part(S, 'checks').answer({F: good, R: good, G: good});
            await S.advance(50);
            const now = {F: S.check('F'), R: S.check('R'), G: S.check('G')};
            await of('R').answer({page: 'R', ...bad, reasons: ['Newer']});
            await S.advance(50);
            out({now, R: S.check('R'), errors: S.clock.errors.map(e => e.message)});
            JS);
        $this->assertStringStartsWith('All values pass', $got['now']['F'], 'the failed one gives way to the saved result');
        $this->assertStringStartsWith('Checking', $got['now']['R'], 'the running one keeps its place');
        $this->assertStringContainsString('Mine', $got['now']['G'], 'the good one is not replaced');
        $this->assertStringContainsString('Newer', $got['R']);
        $this->assertSame([], $got['errors']);
    }

    // A3: ang box ng link ng larawan kapag dumating ang Check

    /** @return array<string, array{0: string}> */
    public static function leaving(): array
    {
        return ['Escape' => ['Escape'], 'Enter without a change' => ['Enter'], 'leaving the box without a change' => ['blur']];
    }

    #[DataProvider('leaving')]
    public function test_S_337_A3_a_late_check_leaves_no_dead_text_box(string $how): void
    {
        $got = $this->screen(str_replace('HOW', $how, <<<'JS'
            const S = start();
            await shown(S, 'A', 'B');
            S.cell('A', 'picture').querySelector('.cb-edit').click();
            const box = S.cell('A', 'picture').querySelector('input'), focused = S.document.activeElement === box, calculating = S.check('A').startsWith('Calculating');
            await part(S, 'checks').answer(all(good, 'A', 'B'));
            await S.advance(50);
            const still = [S.cell('A', 'picture').querySelector('input') === box, S.document.activeElement === box, S.check('A').startsWith('All values pass')];
            if ('HOW' === 'blur') box.blur(); else S.key(box, 'HOW');
            await S.advance(1500);
            const normal = !S.cell('A', 'picture').querySelector('input') && !!S.cell('A', 'picture').querySelector('.cb-edit');
            const quiet = saves(S).length;
            // A new edit of the same cell sends its save.
            S.cell('A', 'picture').querySelector('.cb-edit')?.click();
            const next = S.cell('A', 'picture').querySelector('input');
            if (next) { S.type(next, 'https://example.test/new.jpg'); S.key(next, 'Enter'); }
            await S.advance(1500);
            out({focused, calculating, still, normal, quiet, newBox: next !== null && next !== box, posts: saves(S).map(s => s.body), errors: S.clock.errors.map(e => e.message)});
            JS));
        $this->assertSame([true, true, [true, true, true]], [$got['focused'], $got['calculating'], $got['still']], 'the box stays while the Check arrives');
        $this->assertSame([true, 0], [$got['normal'], $got['quiet']], 'the cell is back to normal and nothing is sent');
        $this->assertTrue($got['newBox'], 'a new edit opens');
        $this->assertSame([['page_name' => 'A', 'key' => 'picture', 'value' => 'https://example.test/new.jpg']], $got['posts']);
        $this->assertSame([], $got['errors']);
    }

    // A4: ang Check filter, ang Select all at ang paste

    /** @return array<string, array{0: string}> */
    public static function held(): array
    {
        return ['checks is held back' => ['hold'], 'checks fails' => ['fail']];
    }

    #[DataProvider('held')]
    public function test_S_337_A4_a_reload_with_a_check_filter_never_widens_select_all_or_paste(string $checks): void
    {
        $got = $this->screen(str_replace('CHECKS', $checks, <<<'JS'
            const S = start(), pages = ['A', 'B', 'C', 'D', 'E', 'F'];
            await shown(S, ...pages);
            await ready(S, {A: bad, B: good, C: good, D: good, E: good, F: bad}, ...pages);
            S.filterCheck(['x']);
            await S.advance(50);
            const before = S.shown();
            // A save elsewhere reloads the list (the AI default, as the page does): the same list, with checks not there yet.
            async function reload() {
                const save = S.cell('A', 'price');
                save.click(); // opens the row and selects the cell
                S.paste(save, '1');
                await S.advance(50);
                S.$('bar-save').click();
                await S.settle();
                await S.one('/chatbot/cells').answer({saved: 1, unchanged: 0, skipped: 0, pages: 1, undo: [{page_name: 'A', key: 'price', value: '100'}]});
                await S.one('/chatbot/data').answer(list(row('A', 'page', {cells: {...row('A').cells, price: '1'}}), ...pages.slice(1)));
                await S.advance(50);
            }
            await reload();
            if ('CHECKS' === 'fail') {
                await part(S, 'checks').answer({}, 500);
                await S.advance(5000);
                await part(S, 'checks').answer({}, 500);
                await S.advance(50);
            }
            const held = S.shown(), shownAs = S.check('A');
            S.$('sel-all').click();
            await S.advance(50);
            const ticked = S.picked().sort();
            // Cells: from A to F, then one pasted value.
            S.cell('A', 'price').click();
            S.fire(S.cell('F', 'price'), 'click', {shiftKey: true});
            await S.advance(50);
            S.paste(S.cell('A', 'price'), '42');
            await S.advance(50);
            const pasted = S.pending().sort();
            // The same with Ctrl+A.
            S.$('bar-cancel').click();
            await S.advance(50);
            S.key(S.cell('A', 'price'), 'a', {ctrlKey: true});
            const range = S.selected().sort();
            out({before, held, shownAs, ticked, pasted, range, errors: S.clock.errors.map(e => e.message)});
            JS));
        $this->assertSame(['A', 'F'], $got['before']);
        $this->assertSame(['A', 'F'], $got['held'], 'the known kind still filters');
        $this->assertStringNotContainsString('Missing: Price', $got['shownAs'], 'the old kind is never shown as a value');
        $this->assertSame(['A', 'F'], $got['ticked']);
        $this->assertSame(['A.price', 'F.price'], $got['pasted']);
        $this->assertSame(['A', 'F'], $got['range']);
        $this->assertSame([], $got['errors']);
    }

    public function test_S_337_A4_with_no_known_kind_every_page_is_shown_and_counted_but_select_all_skips_it(): void
    {
        $got = $this->screen(<<<'JS'
            const S = start(), pages = ['A', 'B', 'C'];
            await shown(S, ...pages);
            S.filterCheck(['x']);
            await S.advance(50);
            const shown1 = S.shown(), count = S.$('count').textContent;
            S.$('sel-all').click();
            await S.advance(50);
            const ticked = S.picked();
            S.key(S.cell('A', 'price'), 'a', {ctrlKey: true});
            const range = S.selected();
            // A page that the person ticks stays ticked.
            S.row('B').querySelector('.cb-pick').click();
            await part(S, 'stats').answer(stats(1, ...pages));
            await part(S, 'checks').answer({A: bad, B: good, C: good});
            S.document.activeElement.blur?.();
            await S.advance(50);
            const after = S.shown();
            S.$('sel-all').click();
            await S.advance(50);
            out({shown1, count, ticked, range, after, all: S.picked().sort(), apply: S.$('bulk-apply').textContent});
            JS);
        $this->assertSame(['A', 'B', 'C'], $got['shown1']);
        $this->assertStringContainsString('3 shown because their Check is not known yet', $got['count']);
        $this->assertSame([[], []], [$got['ticked'], $got['range']], 'Select all and Ctrl+A skip pages with no known kind');
        $this->assertSame(['A'], $got['after']);
        $this->assertSame(['A', 'B'], $got['all'], 'B, ticked by hand, stays ticked');
        $this->assertSame('Apply to 2 selected', $got['apply']);
    }

    public function test_S_337_A4_a_cell_range_is_cleared_when_a_late_part_would_make_it_cover_other_pages(): void
    {
        $got = $this->screen(<<<'JS'
            const run = async (late, filter) => {
                const S = start(), pages = ['A', 'B', 'C', 'D'];
                await shown(S, ...pages);
                if (filter) S.filterCheck(['x']);
                await S.advance(50);
                S.cell('A', 'price').click();
                S.fire(S.cell('C', 'price'), 'click', {shiftKey: true});
                S.row('C').querySelector('.cb-pick').click();
                await S.advance(50);
                const before = S.selected();
                S.document.activeElement.blur?.();
                await part(S, 'stats').answer(stats(1, ...pages));
                await part(S, 'checks').answer(late);
                await S.advance(50);
                // The paste that a person would do next.
                S.paste(S.cell('A', 'price') || S.q('#cb-table'), '5');
                await S.advance(50);
                return {before, shown: S.shown(), selected: S.selected(), pending: S.pending(), ticked: S.picked(), tickedBar: S.$('bulk-apply').textContent, errors: S.clock.errors.map(e => e.message)};
            };
            out({moved: await run({A: bad, B: good, C: bad, D: bad}, true), same: await run({A: bad, B: bad, C: bad, D: good}, true), none: await run({A: bad, B: good, C: bad, D: bad}, false)});
            JS);
        $this->assertSame([['A', 'B', 'C'], ['A', 'C', 'D'], [], []], [$got['moved']['before'], $got['moved']['shown'], $got['moved']['selected'], $got['moved']['pending']], 'B left the range');
        $this->assertSame('Apply to 1 selected', $got['moved']['tickedBar'], 'the ticked page stays');
        $this->assertSame(['A', 'B', 'C'], $got['same']['selected'], 'the same pages: the range stays');
        $this->assertSame(['A.price', 'B.price', 'C.price'], $got['same']['pending']);
        $this->assertSame(['A', 'B', 'C'], $got['none']['selected'], 'no Check filter: nothing moves');
        foreach ($got as $g) $this->assertSame([], $g['errors']);
    }

    public function test_S_337_A4_a_cell_range_is_cleared_when_a_reload_would_make_it_cover_other_pages(): void
    {
        $got = $this->screen(<<<'JS'
            const run = async names => {
                const S = start(), pages = ['A', 'B', 'C'];
                await shown(S, ...pages);
                await ready(S, all(good, ...pages), ...pages);
                S.cell('A', 'price').click();
                S.paste(S.cell('A', 'price'), '1');
                await S.advance(50);
                S.$('bar-save').click();
                await S.settle();
                await S.one('/chatbot/cells').answer({saved: 1, unchanged: 0, skipped: 0, pages: 1, undo: [{page_name: 'A', key: 'price', value: '100'}]});
                S.cell('A', 'price').click();
                S.fire(S.cell('C', 'price'), 'click', {shiftKey: true});
                const before = S.selected();
                await S.one('/chatbot/data').answer(list(...names));
                await S.advance(50);
                return [before, S.selected(), S.shown()];
            };
            out({added: await run(['A', 'A2', 'B', 'C']), same: await run(['A', 'B', 'C'])});
            JS);
        $this->assertSame([['A', 'B', 'C'], [], ['A', 'A2', 'B', 'C']], $got['added']);
        $this->assertSame([['A', 'B', 'C'], ['A', 'B', 'C'], ['A', 'B', 'C']], $got['same']);
    }
}
