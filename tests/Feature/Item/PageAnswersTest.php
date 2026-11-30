<?php

namespace Tests\Feature\Item;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 334: what /owner/private, /item (its layouts) and /item/photo show while they wait, after errors and after a note
 * was saved. Nothing is shown before the complete answer of the selected range, the time without progress is the real
 * one, and an answer from before a save never counts.
 */
class PageAnswersTest extends ItemPagesTestCase
{
    private const HOLD = ['body' => ['ok' => true, 'items' => [['item_name' => '1 x Held Item', 'total_hold' => 5], ['item_name' => '1 x Lamp', 'total_hold' => 2]]]];
    private const LATER = 'Numbers as of 2026-11-29 10:00. They may have changed since.';
    private const PROFIT = 'Profit can be too high or too low until the update is complete.';
    private const MAPPINGS = 'J&T numbers may mix old and new page mappings until the update is complete.';

    /** @return array<string, array{string}> */
    public static function layouts(): array
    {
        return ['the new layout' => ['/item'], 'the Sales & Profit tab' => ['/item?tab=sales'], 'the old layout with suppliers' => ['/item?layout=old'], 'the old layout' => ['/item?layout=original']];
    }

    private static function items(array $state, string $var = 'itemGroups'): array
    {
        return array_column($state['vars'][$var], 'item_name');
    }

    #[DataProvider('layouts')]
    public function test_S_334_8_8_item_shows_nothing_before_the_complete_answer_of_the_selected_range(string $url): void
    {
        $html = $this->html($url);
        $vars = ['itemGroups', 'displayRows', 'ilOrderTotal', 'ilTotVisible', 'skippedCount', 'holdMap', 'uniqueItems'];
        $run = fn (array $answers, array $hold, array $steps) => $this->run_($html, ['answers' => $answers, 'named' => ['/item/data' => $hold], 'steps' => $steps, 'vars' => $vars]);
        $none = function (array $s, string $what) {
            $this->assertSame([[], [], 0, 0, false], [$s['vars']['itemGroups'], $s['vars']['displayRows'], $s['vars']['ilOrderTotal']['items'], $s['vars']['skippedCount'], $s['hasNumbers']], $what);
            $this->assertSame([], $s['names'], "$what: no rows, so no TOTAL either");
        };
        $skipped = ['body' => ['skipped_count' => 3, 'skipped_pages' => ['X']]];
        $both = ['1 x Held Item', '1 x Lamp'];

        // The first request waits, and HOLD comes first. Then HOLD comes last.
        $out = $run([self::fresh('A', null, 'id-1', ['hold' => 'a'])], [self::HOLD], ['start', 'pass:60', 'release:a']);
        $this->assertNotEmpty($out[0]['vars']['holdMap'], 'HOLD is there');
        $none($out[0], 'the first request');
        $none($out[1], 'the first request, a minute later');
        $this->assertTrue($out[1]['loading'], 'the table says Loading…');
        $this->assertEqualsCanonicalizing($both, self::items($out[2]));
        $out = $run([self::fresh()], [self::HOLD + ['hold' => 'h']], ['load', 'release:h']);
        $this->assertSame(['1 x Lamp'], self::items($out[0]));
        $this->assertEqualsCanonicalizing($both, self::items($out[1]));

        // A retry waits after an error, with HOLD there since the first load.
        $out = $run([['status' => 504, 'raw' => ''], self::fresh('A', null, 'id-1', ['hold' => 'a'])], [self::HOLD, self::HOLD + ['hold' => 'h']], ['load', 'start', 'release:a', 'release:h']);
        $none($out[0], 'the error');
        $this->assertSame('', $out[1]['loadError']);
        $none($out[1], 'the retry');
        $this->assertContains('1 x Lamp', self::items($out[2]));

        // A date change waits: nothing of the old range stays, also not its HOLD, skipped pages or rows.
        foreach (['first' => [self::HOLD, ['release:h', 'release:a']], 'last' => [self::HOLD, ['release:a', 'release:h']]] as $when => [$hold, $order]) {
            $new = ['body' => ['ok' => true, 'items' => [['item_name' => '1 x New Held', 'total_hold' => 9]]], 'hold' => 'h'];
            $out = $run([self::fresh('A', null, 'id-1', $skipped), self::fresh('B', null, 'id-2', ['hold' => 'a', 'body' => ['rows' => [['item_name' => '1 x Fan']]]])], [$hold, $new], array_merge(['load', 'range:2026-11-01:2026-11-02', 'start'], $order));
            $this->assertSame([3, true], [$out[0]['vars']['skippedCount'], $out[0]['hasNumbers']]);
            $this->assertFalse($out[1]['hasNumbers'], 'as soon as the dates are others');
            $this->assertSame([], self::items($out[1]));
            $none($out[2], "a date change, HOLD $when");
            $this->assertSame([], (array) $out[2]['vars']['holdMap'], 'HOLD of the old dates');
            if ($when === 'first') $none($out[3], 'the new HOLD alone');
            else $this->assertSame(['1 x Fan'], self::items($out[3]), 'the new rows without the old HOLD');
            $this->assertEqualsCanonicalizing(['1 x Fan', '1 x New Held'], self::items($out[4]), "HOLD $when");
        }
        // Dates that fail: nothing either.
        $out = $run([self::fresh(), ['reject' => true]], [self::HOLD, self::HOLD], ['load', 'range:2026-11-01:2026-11-02', 'load']);
        $none($out[2], 'after the error');
        $this->assertSame('Could not load the numbers.', $out[2]['text']);

        // A load of the same range keeps the complete rows. A complete answer without rows shows the HOLD items.
        $out = $run([self::fresh(), self::fresh('A', null, 'id-2', ['hold' => 'a'])], [self::HOLD, self::HOLD + ['hold' => 'h']], ['load', 'start']);
        $this->assertEqualsCanonicalizing($both, self::items($out[1]));
        $this->assertSame([], $out[1]['rowSets']);
        $empty = self::fresh();
        $empty['body']['rows'] = [];
        $out = $run([$empty, $empty + ['hold' => 'a']], [self::HOLD, self::HOLD], ['load', 'start']);
        foreach ($out as $s) $this->assertEqualsCanonicalizing([$both, true], [self::items($s), $s['hasNumbers']]);
    }

    public function test_S_334_8_8_the_copy_buttons_never_copy_an_empty_list_or_a_hold_that_has_not_come(): void
    {
        $html = $this->html('/item');
        $run = fn (array $answers, array $hold, array $steps) => $this->run_($html, ['answers' => $answers, 'named' => ['/item/data' => $hold], 'steps' => $steps]);
        $late = self::HOLD + ['hold' => 'h'];
        foreach ([
            'the first request waits' => [[self::fresh('A', null, 'id-1', ['hold' => 'a'])], [self::HOLD], ['start', 'copy']],
            'HOLD has not come' => [[self::fresh()], [$late], ['load', 'copy', 'copy-item:1 x Lamp']],
            'after an error' => [[['reject' => true]], [self::HOLD], ['load', 'copy']],
        ] as $what => [$answers, $hold, $steps]) {
            $out = $run($answers, $hold, $steps);
            $this->assertSame([[], 'The list is still loading.'], [end($out)['copied'], end($out)['alerts'][0] ?? null], $what);
        }
        $out = $run([self::fresh()], [self::HOLD], ['load', 'copy', 'copy-item:1 x Lamp']);
        $this->assertStringContainsString("1 x Lamp\t2\t", end($out)['copied'][0]);
        $this->assertSame([], end($out)['alerts']);
    }

    #[DataProvider('layouts')]
    public function test_S_334_8_8_no_table_says_no_data_or_no_items_or_hold_zero_before_the_answers(string $url): void
    {
        $html = $this->html($url);
        $this->assertStringNotContainsString('x-if="rows.length === 0 && !loading"', $html, '"No data" needs a load without an error');
        $this->assertGreaterThan(0, substr_count($html, 'x-if="rows.length === 0 && !loading && !loadError"'));
        preg_match_all('/x-if="([^"]*!itemGroups\(\)\.length[^"]*)"/', $html, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $if) $this->assertStringContainsString('hasNumbers()', $if, '"No items in this list / category"');
        $this->assertStringNotContainsString('Number(row.hold||0)', $html);
        $this->assertStringContainsString('hasNumbers() ? uniqueItems().length + uniqueAliases().length', $html, 'the count of the filter');
    }

    public function test_S_334_8_8_hold_shows_dots_until_it_comes_and_never_a_zero_of_other_dates(): void
    {
        $html = $this->html('/item?layout=old');
        $run = fn (array $hold, array $steps, array $answers) => $this->run_($html, ['answers' => $answers, 'named' => ['/item/data' => $hold], 'steps' => $steps, 'vars' => ['holdState']]);
        $out = $run([self::HOLD + ['hold' => 'h']], ['load', 'release:h'], [self::fresh()]);
        $this->assertSame(['loading', 'loaded'], [$out[0]['vars']['holdState'], $out[1]['vars']['holdState']]);
        $out = $run([self::HOLD, self::HOLD + ['hold' => 'h']], ['load', 'range:2026-11-01:2026-11-02', 'load'], [self::fresh(), self::fresh()]);
        $this->assertSame(['loaded', 'loading'], [$out[0]['vars']['holdState'], $out[2]['vars']['holdState']]);
        $out = $run([self::HOLD, self::HOLD + ['hold' => 'h']], ['load', 'load'], [self::fresh(), self::fresh()]);
        $this->assertSame('loaded', $out[1]['vars']['holdState'], 'the same dates keep it');
    }

    // ── A 202 on a load of the same dates ────────────────────────────────

    /** @return array<string, array{string}> */
    public static function tables(): array
    {
        return ['/owner/private' => ['/owner/private']] + self::layouts();
    }

    #[DataProvider('tables')]
    public function test_S_334_8_12_a_202_on_a_load_clears_the_numbers_of_the_same_dates(string $url): void
    {
        $html = $this->html($url);
        $item = $url !== '/owner/private';
        $vars = array_merge(['skippedCount', 'skippedPages', 'uniqueItems', 'sortedRows'], $item ? ['itemGroups', 'displayRows', 'ilOrderTotal'] : []);
        $run = fn (array $answers, array $steps, array $hold = [self::HOLD, self::HOLD, self::HOLD]) => $this->run_($html, ['answers' => $answers, 'named' => ['/item/data' => $hold], 'steps' => $steps, 'vars' => $vars]);
        $first = self::fresh('A', null, 'id-1', ['body' => ['skipped_count' => 3, 'skipped_pages' => ['X']]]);
        $none = function (array $s, string $what) use ($item) {
            $this->assertSame([[], 0, [], [], [], false, ''], [$s['names'], $s['vars']['skippedCount'], $s['vars']['skippedPages'], $s['vars']['uniqueItems'], $s['vars']['sortedRows'], $s['hasNumbers'], $s['snapshotUntil']], "$what: no rows, so no TOTAL either");
            if ($item) $this->assertSame([[], [], 0], [$s['vars']['itemGroups'], $s['vars']['displayRows'], $s['vars']['ilOrderTotal']['items']], $what);
        };
        $copy = $item ? ['copy'] : [];

        // While the load waits for any answer, the complete rows stay. After its 202 there are none, until the complete answer.
        $out = $run([$first, self::calculating(3) + ['hold' => 'a'], self::calculating(4), self::fresh('B', null, 'id-2')], array_merge(['load', 'start', 'release:a', 'timers', 'timers']));
        $this->assertSame([['A'], [], 3, '10:10'], [$out[1]['names'], $out[1]['rowSets'], $out[1]['vars']['skippedCount'], $out[1]['snapshotUntil']], 'it waits');
        $none($out[2], 'the 202');
        $this->assertSame([true, '(30% ready)', true, 'Snapshot: the numbers are still loading.'], [$out[2]['calculating'], $out[2]['progress'], $out[2]['loading'], $out[2]['snapshotWhy']]);
        $this->assertSame($item ? 'Calculating… (30% ready)' : '', $out[2]['text']);
        $none($out[3], 'the second 202');
        $this->assertSame([['B'], true, '10:10', 0], [$out[4]['names'], $out[4]['hasNumbers'], $out[4]['snapshotUntil'], $out[4]['vars']['skippedCount']]);
        if ($item) $this->assertEqualsCanonicalizing(['1 x Held Item', '1 x Lamp'], self::items($out[4]));

        // After its 202, an error: nothing of the old rows comes back, and Try again works.
        foreach ([['status' => 504, 'raw' => ''], ['reject' => true], ['status' => 503, 'raw' => 'The numbers are not ready yet.'], ['status' => 200, 'raw' => '<html>']] as $error) {
            $out = $run([$first, self::calculating(3), $error, self::fresh('B', null, 'id-2')], array_merge(['load', 'load', 'timers'], $copy, ['retry']));
            foreach (array_slice($out, 1, -1) as $i => $s) $none($s, "step $i");
            $failed = $out[2];
            $this->assertNotSame('', $failed['loadError']);
            $this->assertSame([false, false, []], [$failed['calculating'], $failed['loading'], $failed['timers']]);
            if ($item) {
                $this->assertSame(['Could not load the numbers.', true], [$failed['text'], $failed['tryAgain']]);
                $this->assertSame([[], ['The list is still loading.']], [$out[3]['copied'], $out[3]['alerts']]);
            }
            $this->assertSame([['B'], ''], [end($out)['names'], end($out)['loadError']]);
        }
        // Five minutes without progress after it: the same.
        $out = $run(array_merge([$first], array_fill(0, 120, self::calculating(3))), ['load', 'load', 'pass:400']);
        $none($out[2], 'five minutes');
        $this->assertStringContainsString('no progress for 5 minutes', $out[2]['loadError']);

        // A first 202 that comes after the limit ends the load: its rows stay, as after any failed load of the same dates.
        $out = $run([$first, self::calculating(3) + ['hold' => 'a']], ['load', 'start', 'pass:301', 'release:a']);
        $this->assertSame([['A'], 'Could not update. Numbers as of 2026-11-29 10:00.', true, ''], [$out[3]['names'], $out[3]['text'], $out[3]['tryAgain'], $out[3]['snapshotUntil']]);

        // The 202 of an update check keeps the rows and says how old they are.
        $out = $run([self::numbers('A', 'updating', '2026-11-29 09:00'), self::calculating(3), self::fresh('B', null, 'id-2')], ['load', 'timers', 'timers']);
        $this->assertSame([['A'], [], 'Updating... numbers as of 2026-11-29 09:00', true], [$out[1]['names'], $out[1]['rowSets'], $out[1]['text'], $out[1]['hasNumbers']]);
        $this->assertSame(['B'], $out[2]['names']);
    }

    #[DataProvider('layouts')]
    public function test_S_334_8_14_an_editor_in_a_row_that_is_gone_never_stops_the_waiting(string $url): void
    {
        $html = $this->html($url);
        foreach (['another range' => ['range:2026-11-01:2026-11-02'], 'the same dates' => []] as $what => $range) {
            $out = $this->run_($html, ['answers' => [self::fresh(), self::calculating(3), self::calculating(4), self::fresh('B', null, 'id-2')], 'steps' => array_merge(['load', 'stock-edit:1 x Lamp'], $range, ['start', 'pass:3', 'pass:3']), 'vars' => ['stockEdit', 'editing']]);
            $this->assertTrue($out[1]['vars']['editing'], 'the editor is on the screen');
            $n = 2 + count($range);
            $this->assertFalse($out[$n]['vars']['editing'], "$what: its row is gone");
            $this->assertSame([3, 4], [$out[$n + 1]['fetches'], $out[$n + 2]['fetches']], $what);
            $this->assertSame([['B'], true, 'lamp'], [$out[$n + 2]['names'], $out[$n + 2]['vars']['editing'], $out[$n + 2]['vars']['stockEdit']['key']], "$what: the editor is back with its row");
        }
        // As long as its row is there, nothing is replaced under it.
        $out = $this->run_($html, ['answers' => [self::numbers('A', 'updating', '2026-11-29 09:00'), self::fresh('B')], 'steps' => ['load', 'stock-edit:1 x Lamp', 'pass:60']]);
        $this->assertSame([['A'], 1], [$out[2]['names'], $out[2]['fetches']]);
    }

    // ── Stock ────────────────────────────────────────────────────────────

    #[DataProvider('layouts')]
    public function test_S_334_8_14_stock_that_could_not_be_loaded_is_named_and_is_never_nothing_urgent_or_an_endless_loading(string $url): void
    {
        $html = $this->html($url);
        $ok = ['body' => ['ok' => true, 'items' => [], 'values' => [], 'stock_ready' => true]];
        $evals = ['error' => 'stock.error', 'pending' => 'stockPending()'];
        if (preg_match('/x-text="([^"]*To order now:[^"]*)"/', $html, $m)) $evals['total'] = str_replace('T.', 'ilOrderTotal().', html_entity_decode($m[1]));
        $this->assertGreaterThan(0, preg_match_all('/x-text="([^"]*in this category\.[^"]*|[^"]*category na ito\.[^"]*)"/', $html, $m));
        foreach ($m[1] as $i => $text) $evals["category $i"] = html_entity_decode($text);
        $run = fn (array $stock, array $steps) => $this->run_($html, ['answers' => [self::fresh(), self::fresh(), self::fresh()], 'named' => ['/item/stock' => $stock, '/item/data' => [self::HOLD, self::HOLD, self::HOLD]], 'steps' => $steps, 'evals' => $evals]);

        foreach ([['status' => 500, 'body' => ['message' => 'x']], ['reject' => true], ['status' => 200, 'raw' => '<html>']] as $bad) {
            $out = $run([$ok, $bad, $ok + ['hold' => 's']], ['load', 'range:2026-11-01:2026-11-02', 'load', 'range:2026-11-03:2026-11-04', 'load', 'release:s']);
            $failed = $out[2]['evals'];
            $this->assertStringStartsWith('Could not load the stock', $failed['error']);
            foreach ($failed as $k => $v) if (str_starts_with($k, 'category')) $this->assertSame($failed['error'], $v, 'not Loading… for ever');
            if (isset($failed['total'])) {
                $this->assertSame(['To order now: nothing urgent', 'To order now: stock unavailable', 'To order now: …', 'To order now: nothing urgent'],
                    [$out[0]['evals']['total'], $failed['total'], $out[4]['evals']['total'], $out[5]['evals']['total']]);
            }
            // Other dates: the old error is gone while the stock loads.
            $this->assertSame(['', true], [$out[4]['evals']['error'], $out[4]['evals']['pending']]);
        }
        $this->assertMatchesRegularExpression('/id="summaryStatus".*?x-text="stock\.error"/s', $html, 'it is on the screen, not only in a tooltip');
    }

    public function test_S_334_8_8_owner_private_clears_the_old_range_when_the_dates_change(): void
    {
        $html = $this->html('/owner/private');
        $out = $this->run_($html, ['answers' => [self::fresh('A', null, 'id-1', ['body' => ['skipped_count' => 3]]), self::fresh('B', null, 'id-2', ['hold' => 'a'])], 'steps' => ['load', 'range:2026-11-01:2026-11-02', 'start', 'release:a'], 'vars' => ['skippedCount', 'uniqueItems', 'sortedRows']]);
        $this->assertSame([['A'], 3, true], [$out[0]['names'], $out[0]['vars']['skippedCount'], $out[0]['hasNumbers']]);
        $this->assertFalse($out[1]['hasNumbers']);
        $this->assertSame([[], 0, [], [], true, ''], [$out[2]['names'], $out[2]['vars']['skippedCount'], $out[2]['vars']['uniqueItems'], $out[2]['vars']['sortedRows'], $out[2]['loading'], $out[2]['text']]);
        $this->assertSame([['B'], true], [$out[3]['names'], $out[3]['hasNumbers']]);
        $this->assertStringContainsString('hasNumbers() ? uniqueItems().length + uniqueAliases().length', $html);
        // A load of the same range keeps its rows.
        $out = $this->run_($html, ['answers' => [self::fresh(), self::fresh('A', null, 'id-2', ['hold' => 'a'])], 'steps' => ['load', 'start']]);
        $this->assertSame([['A'], []], [$out[1]['names'], $out[1]['rowSets']]);
    }

    // ── The time without progress ────────────────────────────────────────

    /** $n answers that are held: the test lets time pass before each one comes. */
    private static function slow(array $answer, int $n): array
    {
        return array_map(fn ($i) => $answer + ['hold' => "s$i"], range(0, $n - 1));
    }

    #[DataProvider('pages')]
    public function test_S_334_8_9_slow_requests_count_in_the_five_minutes_of_calculating(string $url): void
    {
        $html = $this->html($url);
        $run = fn (array $answers, array $steps) => $this->run_($html, ['answers' => $answers, 'steps' => $steps]);

        // Each request takes 90 s: after the fourth one (369 s) it stops, not after a hundred.
        $steps = ['start'];
        for ($i = 0; $i < 4; $i++) array_push($steps, 'pass:90', "release:s$i", 'pass:3');
        $out = $run(self::slow(self::calculating(4), 10), array_merge($steps, ['pass:600']));
        $last = end($out);
        $this->assertSame([4, false, 'no progress for 5 minutes', [], 0, false], [$last['fetches'], $last['calculating'], $last['loadError'], $last['timers'], $last['counting'], $last['loading']]);

        // A request that is on its way may end, and its numbers show. A 202 ends it, also with progress: nothing new starts.
        $out = $run([self::calculating(4), self::fresh() + ['hold' => 'a']], ['load', 'pass:4', 'pass:900', 'release:a', 'pass:60']);
        $this->assertSame([2, ['A'], ''], [end($out)['fetches'], end($out)['names'], end($out)['loadError']]);
        $out = $run([self::calculating(4), self::calculating(8) + ['hold' => 'a']], ['load', 'pass:4', 'pass:900', 'release:a', 'pass:60']);
        $this->assertSame([2, 'no progress for 5 minutes'], [end($out)['fetches'], end($out)['loadError']]);

        // Progress starts the time again: 4 × 90 s with progress each time go on.
        $answers = [];
        for ($i = 0; $i < 5; $i++) $answers[] = self::calculating($i) + ['hold' => "s$i"];
        $out = $run($answers, array_merge($steps, ['pass:1']));
        $this->assertSame([5, true, ''], [end($out)['fetches'], end($out)['calculating'], end($out)['loadError']]);

        // Time in a hidden tab doesn't count, also during a request, and neither does time that the computer slept.
        $out = $run([self::calculating(4), self::calculating(4) + ['hold' => 'a'], self::fresh()], ['load', 'pass:4', 'pass:100', 'hide', 'pass:3600', 'show', 'pass:100', 'release:a', 'pass:4']);
        $this->assertSame([3, ['A']], [end($out)['fetches'], end($out)['names']]);
        $out = $run([self::calculating(4), self::fresh()], ['load', 'hide', 'pass:3600', 'show', 'pass:4']);
        $this->assertSame([2, ['A']], [end($out)['fetches'], end($out)['names']]);
        $out = $run([self::calculating(4), self::calculating(4), self::fresh()], ['load', 'wait:3600', 'pass:4']);
        $this->assertSame([3, ['A']], [end($out)['fetches'], end($out)['names']], 'the computer slept for an hour');
        $out = $run([self::calculating(4), self::fresh()], ['load', 'timers', 'timers']);
        $this->assertSame([['A'], 0], [end($out)['names'], end($out)['counting']], 'nothing counts when the numbers are there');
    }

    #[DataProvider('pages')]
    public function test_S_334_8_9_slow_requests_count_in_the_five_minutes_of_an_update(string $url): void
    {
        $html = $this->html($url);
        $run = fn (array $answers, array $steps) => $this->run_($html, ['answers' => $answers, 'steps' => $steps]);
        $old = self::numbers('Old', 'updating', '2026-11-29 10:00');
        $wait = fn (int $ready) => ['status' => 202, 'body' => ['status' => 'updating', 'ready' => $ready, 'total' => 10, 'update' => ['state' => 'updating']]];

        $steps = ['load', 'pass:5'];
        for ($i = 0; $i < 4; $i++) array_push($steps, 'pass:90', "release:s$i", 'pass:5');
        $out = $run(array_merge([$old], self::slow($wait(4), 10)), array_merge($steps, ['pass:600']));
        $last = end($out);
        $this->assertSame([5, ['Old'], 'Could not update. Numbers as of 2026-11-29 10:00.', [], 0], [$last['fetches'], $last['names'], $last['text'], $last['timers'], $last['counting']]);

        $out = $run([$old, self::fresh('New') + ['hold' => 'a']], ['load', 'pass:5', 'pass:900', 'release:a', 'pass:60']);
        $this->assertSame([2, ['New']], [end($out)['fetches'], end($out)['names']], 'a request on its way may end');
        $out = $run([$old, $wait(4), $wait(9) + ['hold' => 'a']], ['load', 'pass:5', 'pass:5', 'pass:900', 'release:a', 'pass:60']);
        $this->assertSame([3, 'Could not update. Numbers as of 2026-11-29 10:00.'], [end($out)['fetches'], end($out)['text']], 'a late 202 ends it, also with progress');

        // An open window pauses the time and the asking, also when it opens during a request.
        $out = $run([$old, $wait(4) + ['hold' => 'a'], self::fresh('New')], ['load', 'pass:5', 'pass:100', 'note', 'pass:3600', 'release:a', 'pass:3600', 'note-close', 'pass:6']);
        $this->assertSame([2, ['Old']], [$out[6]['fetches'], $out[6]['names']]);
        $this->assertSame([3, ['New']], [end($out)['fetches'], end($out)['names']]);
        $out = $run([$old, $wait(4) + ['hold' => 'a'], self::fresh('New')], ['load', 'pass:5', 'hide', 'pass:3600', 'show', 'release:a', 'pass:6']);
        $this->assertSame([3, ['New']], [end($out)['fetches'], end($out)['names']]);
        $out = $run([$old], ['init', 'leave', 'pass:3600']);
        $this->assertSame([1, [], 0], [end($out)['fetches'], end($out)['timers'], end($out)['counting']], 'leaving ends the counting');
    }

    public function test_S_334_8_9_slow_requests_count_in_the_five_minutes_of_item_photo(): void
    {
        $html = $this->html('/item/photo');
        $run = fn (array $answers, array $steps) => $this->run_($html, ['component' => 'photoList', 'vars' => ['listNote', 'items'], 'others' => ['ok' => true, 'items' => []], 'answers' => $answers, 'steps' => $steps]);
        $steps = ['start-init'];
        for ($i = 0; $i < 4; $i++) array_push($steps, 'pass:90', "release:s$i", 'pass:3');
        $out = $run(self::slow(self::calculating(4), 10), array_merge($steps, ['pass:600']));
        $last = end($out);
        $this->assertSame([4, [], 0, false], [$last['fetches'], $last['timers'], $last['counting'], $last['loading']]);
        $this->assertStringContainsString('Load the page again', $last['vars']['listNote']);
        $out = $run([self::calculating(4), self::fresh() + ['hold' => 'a']], ['init', 'pass:4', 'pass:900', 'release:a', 'pass:60']);
        $this->assertSame([2, 1], [end($out)['fetches'], count(end($out)['vars']['items'])]);
        $out = $run([self::calculating(4), self::calculating(8) + ['hold' => 'a']], ['init', 'pass:4', 'pass:900', 'release:a', 'pass:60']);
        $this->assertSame([2, []], [end($out)['fetches'], end($out)['vars']['items']]);
        $out = $run([self::calculating(4), self::calculating(4) + ['hold' => 'a'], self::fresh()], ['init', 'pass:4', 'hide', 'pass:3600', 'show', 'pass:100', 'release:a', 'pass:4']);
        $this->assertSame([3, 1], [end($out)['fetches'], count(end($out)['vars']['items'])]);
    }

    // ── What the line says ───────────────────────────────────────────────

    #[DataProvider('pages')]
    public function test_S_334_9_8_newer_numbers_of_one_update_can_be_saved_and_all_newer_ones_offer_load_again(string $url): void
    {
        $html = $this->html($url);
        $run = fn (array $answers, array $steps) => $this->run_($html, ['only' => '/owner/private/', 'answers' => $answers, 'steps' => $steps]);
        $text = 'Numbers as of 2026-11-29 10:00. Newer changes came afterwards.';
        $snap = ['body' => ['update' => ['snapshot' => ['id' => 'id-9', 'until' => '10:10', 'seconds' => 600]]]];

        $out = $run([self::numbers('A', 'updating', '2026-11-29 09:00'), self::numbers('B', 'newer', '2026-11-29 10:00', $snap), self::SAVED], ['load', 'timers', 'snapshot', 'wait:599', 'wait:2']);
        $this->assertSame([$text, self::PROFIT, true, '', '10:10', false], [$out[1]['text'], $out[1]['note'], $out[1]['loadAgain'], $out[1]['snapshotWhy'], $out[1]['snapshotUntil'], $out[1]['tryAgain']]);
        $this->assertSame(['id-9', ['B']], [$out[2]['postBodies'][0]['snapshot'], array_column($out[2]['postBodies'][0]['payload']['rows'], 'page_name')]);
        $this->assertSame($text, $out[2]['text'], 'never "Updated"');
        $this->assertSame(['', 'Snapshot: these numbers can no longer be saved. Press Load again first.'], [$out[3]['snapshotWhy'], $out[4]['snapshotWhy']]);

        // Without an id it can't be saved. Load again is a normal load, never a Refresh.
        $out = $run([self::numbers('A', 'newer', '2026-11-29 10:00'), self::numbers('A', 'updating', '2026-11-29 10:00'), self::numbers('B', 'newer', '2026-11-29 10:01', $snap)], ['load', 'snapshot', 'click-again', 'timers']);
        $this->assertSame(['Snapshot: some of these numbers changed outside their update. Press Load again first.', 0, true], [$out[0]['snapshotWhy'], $out[1]['posts'], $out[0]['loadAgain']]);
        $this->assertStringNotContainsString('refresh', $out[2]['lastUrl']);
        $this->assertSame('Snapshot: only when the update is complete.', $out[2]['snapshotWhy']);
        $this->assertSame(['', '10:10'], [$out[3]['snapshotWhy'], $out[3]['snapshotUntil']]);
        // Up-to-date numbers whose 10 minutes are over offer it too, and no page sends anyone to Refresh first.
        $out = $run([self::fresh()], ['load', 'wait:601']);
        $this->assertSame([false, true, 'Snapshot: these numbers can no longer be saved. Press Load again first.'], [$out[0]['loadAgain'], $out[1]['loadAgain'], $out[1]['snapshotWhy']]);
        $this->assertStringNotContainsString('Press Refresh', $html);
        $this->assertStringNotContainsString('press Refresh', $html);
    }

    #[DataProvider('pages')]
    public function test_S_334_5_9_empty_parts_and_mixed_mappings_are_named(string $url): void
    {
        $html = $this->html($url);
        $show = function (string $state, array $update, array $row = []) use ($html): array {
            return $this->run_($html, ['answers' => [self::numbers('A', $state, '2026-11-29 10:00', ['body' => ['update' => $update, 'rows' => [$row]]])], 'steps' => ['load'], 'vars' => ['tot']])[0];
        };
        $jnt = 'J&T numbers are unavailable.';
        $projection = 'Projected RTS and Mira profit are unavailable.';
        foreach ([
            "Could not update. $jnt Other numbers as of 2026-11-29 10:00." => ['jnt'],
            "Could not update. $projection Other numbers as of 2026-11-29 10:00." => ['projection'],
            "Could not update. $jnt $projection Other numbers as of 2026-11-29 10:00." => ['jnt', 'projection'],
            'Could not update. Numbers as of 2026-11-29 10:00.' => [],
        ] as $text => $empty) {
            $s = $show('failed', ['empty' => $empty], ['jnt_total' => null, 'jnt_rts_cnt' => null, 'projected_profit_mira' => null, 'projected_profit_last_day_mira' => null]);
            $this->assertSame([$text, self::PROFIT, true], [$s['text'], $s['note'], $s['tryAgain']]);
            if ($url === '/item') foreach (['jnt_total', 'jnt_rts_cnt', 'jnt_del_cnt', 'jnt_rts_pct'] as $k) $this->assertNull($s['vars']['tot'][$k], "$k is never 0");
            else foreach (['projected_profit_mira', 'projected_profit_last_day_mira'] as $k) $this->assertNull($s['vars']['tot'][$k], "$k is never 0");
        }
        // A value that isn't on the list is never shown.
        $this->assertSame('Could not update. Numbers as of 2026-11-29 10:00.', $show('failed', ['empty' => ['<b>x</b>', 'constructor']])['text']);

        foreach (['updating', 'newer', 'failed'] as $state) {
            $this->assertSame(self::PROFIT . ' ' . self::MAPPINGS, $show($state, ['mixed_mappings' => true])['note'], $state);
            $this->assertSame(self::PROFIT, $show($state, ['mixed_mappings' => false])['note'], $state);
        }
        // After a failed update the rows stay, and so does what they are.
        $out = $this->run_($html, ['answers' => [self::numbers('A', 'updating', '2026-11-29 10:00', ['body' => ['update' => ['mixed_mappings' => true]]]), ['status' => 504, 'raw' => '']], 'steps' => ['load', 'timers']]);
        $this->assertSame(['Could not update. Numbers as of 2026-11-29 10:00.', self::PROFIT . ' ' . self::MAPPINGS], [$out[1]['text'], $out[1]['note']]);
        foreach (["x-text=\"md(row.projected_profit_mira)\"", "row.jnt_rts_pct!==null ? row.jnt_rts_pct.toFixed(1)+'%' : '—'"] as $cell) {
            if ($url === '/owner/private') $this->assertStringContainsString($cell, $html);
        }
    }

    // ── Notes ────────────────────────────────────────────────────────────

    private const NOTE = ['status' => 200, 'body' => ['ok' => true, 'comment' => 'my note', 'updated_by' => 'me', 'updated_at' => 'now']];

    private static function withNote(string $name = 'A', string $id = 'id-2'): array
    {
        return self::fresh($name, null, $id, ['body' => ['rows' => [['action_comment' => 'my note']]]]);
    }

    private function notes(string $html, array $answers, array $posts, array $steps, array $vars = []): array
    {
        return $this->run_($html, ['answers' => $answers, 'named' => ['/owner/private/action' => $posts, '/owner/private/ceo-action' => $posts, '/owner/private/claude-action' => $posts, '/owner/private/snapshots' => [['body' => self::SAVED['body']]]], 'steps' => $steps, 'vars' => array_merge(['rows'], $vars)]);
    }

    private static function comment(array $state): ?string
    {
        return $state['vars']['rows'][0]['action_comment'] ?? null;
    }

    #[DataProvider('pages')]
    public function test_S_334_5_8_an_answer_from_before_a_note_was_saved_never_counts(string $url): void
    {
        $html = $this->html($url);
        $old = self::fresh('A', null, 'id-old');

        // A normal load starts before the save and answers after it (or while it is being saved), in both orders.
        $out = $this->notes($html, [self::fresh(), $old + ['hold' => 'a'], self::withNote()], [self::NOTE], ['load', 'start', 'save-note:my note', 'release:a', 'pass:1']);
        $this->assertSame(['my note', ''], [self::comment($out[2]), $out[2]['snapshotUntil']], 'the note is on the screen at once, and nothing can be saved');
        $this->assertSame('my note', self::comment($out[3]), 'the old answer is ignored');
        $this->assertSame('', $out[3]['snapshotUntil']);
        $this->assertSame([3, 'my note', '10:10', ''], [$out[4]['fetches'], self::comment($out[4]), $out[4]['snapshotUntil'], $out[4]['snapshotWhy']], 'it loads again');
        $this->assertStringNotContainsString('refresh', $out[4]['lastUrl']);

        $out = $this->notes($html, [self::fresh(), $old + ['hold' => 'a'], self::withNote()], [self::NOTE + ['hold' => 'n']], ['load', 'start', 'start-note:my note', 'release:a', 'release:n', 'note-close', 'pass:1']);
        $this->assertSame('Snapshot: a note is being saved.', $out[3]['snapshotWhy'], 'the answer came while the note was being saved');
        $this->assertSame(['', 2], [$out[4]['snapshotUntil'], $out[4]['fetches']]);
        $this->assertSame([3, 'my note', '10:10'], [end($out)['fetches'], self::comment(end($out)), end($out)['snapshotUntil']]);

        // It starts while the note is being saved, and answers after that.
        $out = $this->notes($html, [self::fresh(), $old + ['hold' => 'a'], self::withNote()], [self::NOTE + ['hold' => 'n']], ['load', 'start-note:my note', 'start', 'release:n', 'release:a', 'note-close', 'pass:1']);
        $this->assertSame(['my note', '', 2], [self::comment($out[4]), $out[4]['snapshotUntil'], $out[4]['fetches']]);
        $this->assertSame([3, 'my note', '10:10'], [end($out)['fetches'], self::comment(end($out)), end($out)['snapshotUntil']]);

        // The final answer of an update, in all orders.
        $updating = self::numbers('A', 'updating', '2026-11-29 09:00');
        foreach ([['save-note:my note', 'release:a', 'pass:1'], ['start-note:my note', 'release:a', 'release:n', 'note-close', 'pass:1'], ['start-note:my note', 'release:n', 'release:a', 'note-close', 'pass:1']] as $i => $order) {
            $out = $this->notes($html, [$updating, $old + ['hold' => 'a'], self::withNote()], [$i === 0 ? self::NOTE : self::NOTE + ['hold' => 'n']], array_merge(['load', 'timers'], $order));
            $this->assertStringContainsString('since=7', $out[1]['lastUrl']);
            foreach (array_slice($out, 2, -1) as $s) $this->assertSame('', $s['snapshotUntil'], "order $i");
            $last = end($out);
            $this->assertSame([3, 'my note', '10:10'], [$last['fetches'], self::comment($last), $last['snapshotUntil']], "order $i");
            $this->assertStringNotContainsString('since', $last['lastUrl'], 'a new load');
        }
    }

    #[DataProvider('pages')]
    public function test_S_334_5_8_every_note_save_or_delete_and_every_unclear_one_loads_again(string $url): void
    {
        $html = $this->html($url);
        $unclear = [['status' => 500, 'body' => ['message' => 'x']], ['reject' => true]];
        foreach (array_merge([self::NOTE, ['status' => 200, 'body' => ['ok' => true, 'comment' => null]]], $unclear) as $i => $answer) {
            $out = $this->notes($html, [self::fresh(), self::withNote()], [$answer], ['load', 'save-note:' . ($i === 1 ? '' : 'my note'), 'pass:1']);
            $this->assertSame(['', 'Snapshot: the numbers are still loading.', 1], [$out[1]['snapshotUntil'], $out[1]['snapshotWhy'], $out[1]['fetches']], "answer $i");
            $this->assertSame([2, '10:10', ''], [$out[2]['fetches'], $out[2]['snapshotUntil'], $out[2]['snapshotWhy']], "answer $i");
        }
        // A refused one changes nothing.
        foreach ([['status' => 422, 'body' => ['message' => 'no']], ['status' => 200, 'body' => ['ok' => false]]] as $answer) {
            $out = $this->notes($html, [self::fresh()], [$answer], ['load', 'save-note:my note', 'pass:60']);
            $this->assertSame([1, '10:10'], [end($out)['fetches'], end($out)['snapshotUntil']]);
        }
        foreach (['ceo', 'claude'] as $note) {
            $out = $this->notes($html, [self::fresh(), self::fresh('A', null, 'id-2')], [['body' => ['ok' => true, "{$note}_action" => 'x']]], ['load', "save-$note:x", 'pass:1']);
            $this->assertSame(['', 2, '10:10'], [$out[1]['snapshotUntil'], $out[2]['fetches'], $out[2]['snapshotUntil']], $note);
        }

        // It waits for an open window, a hidden tab and another note that is still being saved.
        // (The saved note's window closes by itself after 0.5 s; the next one opens before the numbers load again.)
        $out = $this->notes($html, [self::fresh(), self::withNote()], [self::NOTE], ['load', 'save-note:my note', 'pass:0.55', 'note', 'pass:60', 'note-close', 'pass:1']);
        $this->assertSame([1, 2], [$out[4]['fetches'], $out[6]['fetches']]);
        $out = $this->notes($html, [self::fresh(), self::withNote()], [self::NOTE, self::NOTE + ['hold' => 'n']], ['load', 'save-note:my note', 'start-note:my note', 'note-close', 'pass:60', 'release:n', 'pass:1']);
        $this->assertSame([1, 2, '10:10'], [$out[4]['fetches'], $out[6]['fetches'], $out[6]['snapshotUntil']]);
        $out = $this->notes($html, [self::fresh(), self::withNote()], [self::NOTE], ['load', 'save-note:my note', 'hide', 'pass:60', 'show', 'pass:1']);
        $this->assertSame([1, 2], [$out[3]['fetches'], $out[5]['fetches']]);
        // Leaving the page ends it, and a load by hand takes its place.
        $out = $this->notes($html, [self::fresh(), self::withNote()], [self::NOTE], ['init', 'save-note:my note', 'leave', 'pass:60']);
        $this->assertSame([1, []], [$out[3]['fetches'], $out[3]['timers']]);
        $out = $this->notes($html, [self::fresh(), self::withNote()], [self::NOTE], ['load', 'save-note:my note', 'load', 'pass:60']);
        $this->assertSame([2, '10:10'], [end($out)['fetches'], end($out)['snapshotUntil']]);

        // While the numbers load again, a snapshot isn't saved; afterwards it has the note.
        $out = $this->run_($html, ['only' => '/owner/private/', 'answers' => [self::fresh(), self::NOTE, self::withNote(), self::SAVED], 'steps' => ['load', 'save-note:my note', 'snapshot', 'pass:1', 'snapshot']]);
        $this->assertSame([1, 2], [$out[2]['posts'], end($out)['posts']]);
        $sent = end($out)['postBodies'][1];
        $this->assertSame(['id-2', 'my note'], [$sent['snapshot'], $sent['payload']['rows'][0]['action_comment']]);
        // Anything else that changes the rows on the page is never left out of one, or put into one.
        $out = $this->run_($html, ['only' => '/owner/private/', 'answers' => [self::fresh(), self::fresh('A', null, 'id-3')], 'steps' => ['load', 'change-row', 'snapshot']]);
        $this->assertSame([0, 2], [end($out)['posts'], end($out)['fetches']]);
    }

    #[DataProvider('pages')]
    public function test_S_334_5_8_the_edit_window_follows_the_same_rule(string $url): void
    {
        $html = $this->html($url);
        $ok = ['status' => 200, 'body' => ['ok' => true]];
        // The answer of a load that began before the save comes after it, with the window still open.
        $out = $this->run_($html, ['only' => '/owner/private/', 'answers' => [self::fresh(), self::fresh('Old') + ['hold' => 'a'], $ok, self::fresh('New', null, 'id-2')], 'steps' => ['load', 'start', 'edit', 'save', 'release:a', 'close']]);
        $this->assertSame([['A'], ''], [$out[4]['names'], $out[4]['snapshotUntil']]);
        $this->assertSame([['New'], 3, '10:10'], [end($out)['names'], end($out)['fetches'], end($out)['snapshotUntil']]);
    }

    #[DataProvider('pages')]
    public function test_S_334_9_11_no_snapshot_is_saved_while_a_change_of_the_edit_window_is_being_saved(string $url): void
    {
        $html = $this->html($url);
        $why = 'A change is being saved.';
        $ok = ['status' => 200, 'body' => ['ok' => true]];
        $run = fn (array $saves, array $steps, array $answers = []) => $this->run_($html, ['only' => '/owner/private/item-summary', 'answers' => array_merge([self::fresh()], $answers ?: [self::fresh('New', null, 'id-2'), self::fresh('New', null, 'id-3')]),
            'named' => ['item-setting' => $saves, '/owner/private/snapshots' => [self::SAVED, self::SAVED]], 'steps' => $steps, 'vars' => ['changesSaving', 'reloadDue']]);

        // Each of the three saves, from its start, also after the window is closed. A slow save has no time limit.
        foreach (['rts', 'promo', 'cogs'] as $scope) {
            $out = $run([$ok + ['hold' => 'a']], ['load', 'edit', "start-save:$scope", 'close', 'snapshot', 'pass:400', 'release:a', 'pass:1']);
            $this->assertSame(['', ''], [$out[0]['snapshotWhy'], $out[1]['snapshotWhy']], 'an open window alone changes nothing');
            foreach ([2, 3, 4, 5] as $i) $this->assertSame([$why, 1, 1], [$out[$i]['snapshotWhy'], ($out[$i]['vars']['changesSaving'] ?? null), $out[$i]['fetches']], "$scope, step $i");
            $this->assertSame(['10:10', 0], [$out[2]['snapshotUntil'], $out[4]['posts']], 'the record is still there, but nothing is sent');
            $this->assertSame(['', 'Snapshot: the numbers are still loading.', 0], [$out[6]['snapshotUntil'], $out[6]['snapshotWhy'], ($out[6]['vars']['changesSaving'] ?? null)], 'it may have been saved');
            $this->assertSame([2, ['New'], '', '10:10'], [$out[7]['fetches'], $out[7]['names'], $out[7]['snapshotWhy'], $out[7]['snapshotUntil']], 'loaded again');
            $this->assertStringNotContainsString('refresh', $out[7]['lastUrl']);
        }

        // Refused: nothing has changed, so the same numbers can be saved again, and nothing loads.
        foreach ([['status' => 422, 'body' => ['message' => 'no']], ['status' => 419, 'body' => ['message' => 'CSRF token mismatch.']], ['status' => 403, 'raw' => '<html>'], ['status' => 200, 'body' => ['ok' => false]]] as $refused) {
            $out = $run([$refused + ['hold' => 'a']], ['load', 'edit', 'start-save:rts', 'close', 'release:a', 'pass:60']);
            $this->assertSame($why, $out[3]['snapshotWhy']);
            $this->assertSame(['', '10:10', 0, 1], [$out[4]['snapshotWhy'], $out[4]['snapshotUntil'], ($out[4]['vars']['changesSaving'] ?? null), end($out)['fetches']]);
        }
        // Unknown: it may have been saved.
        foreach ([['status' => 500, 'body' => ['message' => 'x']], ['status' => 502, 'raw' => '<html>'], ['status' => 200, 'raw' => '<html>'], ['reject' => true]] as $unknown) {
            $out = $run([$unknown + ['hold' => 'a']], ['load', 'edit', 'start-save:cogs', 'close', 'release:a', 'pass:1']);
            $this->assertSame([$why, '', 'Snapshot: the numbers are still loading.', 0], [$out[3]['snapshotWhy'], $out[4]['snapshotUntil'], $out[4]['snapshotWhy'], ($out[4]['vars']['changesSaving'] ?? null)]);
            $this->assertSame([2, '10:10', ''], [$out[5]['fetches'], $out[5]['snapshotUntil'], $out[5]['snapshotWhy']]);
        }

        // Several at once, also for two rows: Save stays off until the last result, and the numbers load again only then.
        $three = fn (array $a, array $b, array $c) => [$a + ['hold' => 'a'], $b + ['hold' => 'b'], $c + ['hold' => 'c']];
        $steps = ['load', 'edit', 'start-save:rts', 'start-save:promo', 'close', 'edit-other', 'start-save:cogs', 'close'];
        foreach ([['a', 'b', 'c'], ['c', 'b', 'a'], ['b', 'c', 'a']] as $order) {
            $out = $run($three($ok, ['status' => 422, 'body' => ['message' => 'no']], ['reject' => true]), array_merge($steps, ["release:$order[0]", 'pass:60', "release:$order[1]", 'pass:60', "release:$order[2]", 'pass:1']));
            $left = 3;
            foreach ([8, 9, 10, 11] as $i) {
                if (in_array($i, [8, 10], true)) $left--;
                $this->assertSame([$why, $left, 1], [$out[$i]['snapshotWhy'], ($out[$i]['vars']['changesSaving'] ?? null), $out[$i]['fetches']], implode($order) . ", step $i");
            }
            $this->assertSame([0, 2, '10:10', ''], [($out[13]['vars']['changesSaving'] ?? null), $out[13]['fetches'], $out[13]['snapshotUntil'], $out[13]['snapshotWhy']], implode($order));
        }
        // All refused: the same numbers stay savable.
        $no = ['status' => 422, 'body' => ['message' => 'no']];
        $out = $run($three($no, $no, $no), array_merge($steps, ['release:a', 'release:b', 'release:c', 'pass:60']));
        $this->assertSame([1, '10:10', ''], [end($out)['fetches'], end($out)['snapshotUntil'], end($out)['snapshotWhy']]);

        // A window that is closed while another save goes on doesn't load in between. A window that is open again isn't
        // reloaded under, and the numbers load when it closes.
        $out = $run([$ok, $ok + ['hold' => 'b']], ['load', 'edit', 'start-save:rts', 'start-save:promo', 'close', 'pass:60', 'release:b', 'pass:1']);
        $this->assertSame([1, 1, 2, ''], [$out[4]['fetches'], $out[5]['fetches'], $out[7]['fetches'], $out[7]['snapshotWhy']]);
        $out = $run([$ok + ['hold' => 'a']], ['load', 'edit', 'start-save:rts', 'close', 'edit-other', 'release:a', 'pass:60', 'close', 'pass:1']);
        $this->assertSame([1, 2, ''], [$out[6]['fetches'], $out[8]['fetches'], $out[8]['snapshotWhy']]);

        // An answer to a load that began before the result never counts, whatever comes first. With a note at the same
        // time, both have to end.
        $out = $run([$ok + ['hold' => 's']], ['load', 'edit', 'start-save:rts', 'close', 'start', 'release:l', 'release:s', 'pass:1'], [self::fresh('During', null, 'id-x') + ['hold' => 'l'], self::fresh('New', null, 'id-2')]);
        $this->assertSame([['During'], $why], [$out[5]['names'], $out[5]['snapshotWhy']]);
        $this->assertSame([['New'], 3, '10:10', ''], [$out[7]['names'], $out[7]['fetches'], $out[7]['snapshotUntil'], $out[7]['snapshotWhy']]);
        $out = $run([$ok + ['hold' => 's']], ['load', 'edit', 'start-save:rts', 'close', 'start', 'release:s', 'release:l', 'pass:1'], [self::fresh('During', null, 'id-x') + ['hold' => 'l'], self::fresh('New', null, 'id-2')]);
        $this->assertSame([['New'], 3, ''], [$out[7]['names'], $out[7]['fetches'], $out[7]['snapshotWhy']]);
        $out = $this->run_($html, ['only' => '/owner/private/item-summary', 'answers' => [self::fresh(), self::fresh('New', null, 'id-2')], 'named' => ['item-setting' => [$ok + ['hold' => 's']], '/owner/private/action' => [self::NOTE + ['hold' => 'n']]],
            'steps' => ['load', 'edit', 'start-save:rts', 'close', 'start-note:my note', 'note-close', 'release:s', 'pass:60', 'release:n', 'pass:1']]);
        $this->assertSame(['Snapshot: a note is being saved.', 1], [$out[7]['snapshotWhy'], $out[7]['fetches']]);
        $this->assertSame([2, ''], [$out[9]['fetches'], $out[9]['snapshotWhy']]);
    }

    // ── /item/photo and the old layout after an error ────────────────────

    public function test_S_334_8_7_item_photo_makes_no_list_after_any_answer_without_complete_rows(): void
    {
        $html = $this->html('/item/photo');
        foreach ([
            'HTTP 504' => ['status' => 504, 'raw' => '<html>'],
            'HTTP 500' => ['status' => 500, 'body' => ['message' => 'Server Error']],
            'HTTP 422' => ['status' => 422, 'body' => ['message' => 'no fees']],
            'no answer from the server' => ['reject' => true],
            'the answer could not be read' => ['status' => 200, 'raw' => '<html>'],
            'it has no rows' => ['status' => 200, 'body' => ['message' => 'x']],
        ] as $why => $answer) {
            $out = $this->run_($html, ['component' => 'photoList', 'vars' => ['listNote', 'items', 'listMissing'], 'others' => self::HOLD['body'], 'answers' => [$answer], 'steps' => ['init', 'pass:60']]);
            foreach ($out as $s) {
                $this->assertSame([[], "The list could not be loaded ($why). Load the page again.", true, false, [], 1], [$s['vars']['items'], $s['vars']['listNote'], $s['vars']['listMissing'], $s['loading'], $s['timers'], $s['fetches']], $why);
            }
        }
        // A complete answer without rows has the HOLD items.
        $out = $this->run_($html, ['component' => 'photoList', 'vars' => ['items', 'listNote'], 'others' => self::HOLD['body'], 'answers' => [['status' => 200, 'body' => ['rows' => [], 'update' => ['state' => 'fresh']]]], 'steps' => ['init']]);
        $this->assertSame([2, ''], [count($out[0]['vars']['items']), $out[0]['vars']['listNote']]);
    }

    public function test_S_334_8_6_the_old_layout_says_that_the_load_failed_and_never_no_data(): void
    {
        $html = $this->html('/item?layout=original');
        $table = file_get_contents(resource_path('views/item/_table_old.blade.php'));
        $this->assertStringContainsString("<template x-if=\"rows.length === 0 && !loading && !loadError\">", $table);
        $this->assertStringContainsString('No data for selected date.', $table);
        foreach ([['status' => 504, 'raw' => ''], ['reject' => true], ['status' => 503, 'raw' => 'The numbers are not ready yet.']] as $answer) {
            $out = $this->run_($html, ['answers' => [$answer], 'named' => ['/item/data' => [self::HOLD]], 'steps' => ['load'], 'vars' => ['displayRows']]);
            $this->assertSame(['Could not load the numbers.', true, [], false], [$out[0]['text'], $out[0]['tryAgain'], $out[0]['vars']['displayRows'], $out[0]['loading']]);
            $this->assertNotSame('', $out[0]['loadError']);
        }
    }
}
