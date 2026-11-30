<?php

namespace Tests\Feature\Item;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 334: HOLD on /item and /item/photo counts only when its answer is a valid one. After anything else it is unknown,
 * which is never shown, sorted or copied as 0, and never says "Loading" for ever.
 */
class HoldAnswerTest extends ItemPagesTestCase
{
    private const ITEMS = [['item_name' => '1 x Held Item', 'total_hold' => 5], ['item_name' => '1 x Lamp', 'total_hold' => 2]];
    private const HOLD = ['body' => ['ok' => true, 'items' => self::ITEMS]];
    private const LOADING = 'The list is still loading.';
    private const COPY_FAILED = 'HOLD unavailable. Press "Load HOLD again" first.';

    /** @return array<string, array{string}> */
    public static function layouts(): array
    {
        return ['the new layout' => ['/item'], 'the Sales & Profit tab' => ['/item?tab=sales'], 'the old layout with suppliers' => ['/item?layout=old'], 'the old layout' => ['/item?layout=original']];
    }

    /** @return array<string, array{array, string}> what is wrong => [the answer, the reason on the page] */
    private static function bad(): array
    {
        $items = fn ($items) => ['body' => ['ok' => true, 'items' => $items]];
        $item = fn (array $item) => $items([self::ITEMS[0], $item]);
        $invalid = 'the answer is not valid';

        return [
            'HTTP 500 with JSON'        => [['status' => 500, 'body' => ['message' => 'Server Error']], 'HTTP 500'],
            'HTTP 500 with items'       => [['status' => 500, 'body' => ['ok' => true, 'items' => self::ITEMS]], 'HTTP 500'],
            'HTTP 419 with JSON'        => [['status' => 419, 'body' => ['message' => 'CSRF token mismatch.']], 'HTTP 419'],
            'HTTP 419 with no items'    => [['status' => 419, 'body' => ['ok' => true, 'items' => []]], 'HTTP 419'],
            'HTTP 500 with HTML'        => [['status' => 500, 'raw' => '<html>'], 'HTTP 500'],
            'HTML (a login page)'       => [['status' => 200, 'raw' => '<html>'], 'the answer could not be read'],
            'a network error'           => [['reject' => true], 'no answer from the server'],
            'null'                      => [['body' => null], $invalid],
            'a list'                    => [['body' => self::ITEMS], $invalid],
            'no items'                  => [['body' => ['ok' => true]], $invalid],
            'items is null'             => [$items(null), $invalid],
            'items is a text'           => [$items('none'), $invalid],
            'items is a number'         => [$items(0), $invalid],
            'items is an object'        => [$items(['a' => self::ITEMS[0]]), $invalid],
            'not ok'                    => [['body' => ['ok' => false, 'items' => self::ITEMS]], $invalid],
            'without ok'                => [['body' => ['items' => self::ITEMS]], $invalid],
            'an item is null'           => [$items([self::ITEMS[0], null]), $invalid],
            'an item is a text'         => [$items([self::ITEMS[0], '1 x Lamp']), $invalid],
            'an item without a name'    => [$item(['total_hold' => 2]), $invalid],
            'a name that is a number'   => [$item(['item_name' => 7, 'total_hold' => 2]), $invalid],
            'an empty name'             => [$item(['item_name' => ' ', 'total_hold' => 2]), $invalid],
            'an item without a number'  => [$item(['item_name' => '1 x Lamp']), $invalid],
            'a number that is null'     => [$item(['item_name' => '1 x Lamp', 'total_hold' => null]), $invalid],
            'a number that is a text'   => [$item(['item_name' => '1 x Lamp', 'total_hold' => '2']), $invalid],
            'a number below 0'          => [$item(['item_name' => '1 x Lamp', 'total_hold' => -2]), $invalid],
            'half a piece'              => [$item(['item_name' => '1 x Lamp', 'total_hold' => 2.5]), $invalid],
        ];
    }

    /** The page's own texts that have HOLD: its cells, and what an empty list says. */
    private static function texts(string $html): array
    {
        $out = [];
        preg_match_all('/x-text="([^"]*holdText\([^"]*)"/', $html, $m);
        foreach (array_unique($m[1]) as $i => $text) $out["hold $i"] = html_entity_decode($text);
        // The new layouts show it in its own line: the condition of that line.
        preg_match_all('/x-if="([^"]*)"[^>]*>\s*<div class="il-sub"[^>]*x-text="[^"]*holdText\(/', $html, $m);
        foreach (array_unique($m[1]) as $i => $if) $out["line $i"] = html_entity_decode($if);
        preg_match_all('/x-text="([^"]*holdEmptyText\([^"]*)"/', $html, $m);
        foreach (array_unique($m[1]) as $i => $text) $out["empty $i"] = html_entity_decode($text);

        return $out;
    }

    private function item(string $html, array $hold, array $steps, array $more = []): array
    {
        return $this->run_($html, $more + [
            'answers' => array_fill(0, 6, self::fresh()), 'steps' => $steps, 'evals' => self::texts($html),
            'named' => ['/item/data' => $hold, '/item/stock' => array_fill(0, 6, ['body' => ['ok' => true, 'stock_ready' => true]]), '/item/worklist' => array_fill(0, 6, ['body' => ['ok' => true, 'items' => [['key' => 'lamp', 'list' => 'hanapan', 'variants' => []]]]])],
            'vars' => ['holdState', 'holdMap', 'holdNote', 'itemGroups', 'displayRows'],
        ]);
    }

    private static function holds(array $state): array
    {
        return array_column($state['vars']['itemGroups'], 'hold', 'item_name');
    }

    private function assertTexts(array $state, string $hold, ?string $empty, string $what): void
    {
        $n = 0;
        foreach ($state['evals'] as $k => $text) {
            if (str_starts_with($k, 'hold')) {
                $n++;
                if (($state['vars']['itemGroups'] ?? null) === []) continue;   // no item, so no cell
                $this->assertStringContainsString($hold, (string) $text, "$what: $k");
                if ($hold !== '2') $this->assertDoesNotMatchRegularExpression('/\d/', (string) $text, "$what: $k is never a number");
            } elseif (str_starts_with($k, 'line')) {
                if (($state['vars']['itemGroups'] ?? null) !== []) $this->assertTrue($text, "$what: the line with an unknown HOLD shows");
            } elseif ($empty !== null) {
                $this->assertSame($empty, $text, "$what: $k");
            }
        }
        $this->assertGreaterThan(0, $n, 'the layout shows HOLD');
    }

    private function assertFailed(array $s, string $why, string $what): void
    {
        $this->assertSame(['failed', []], [($s['vars']['holdState'] ?? null), (array) $s['vars']['holdMap']], $what);
        $this->assertSame("HOLD unavailable ($why). Items that only have HOLD are not shown.", ($s['vars']['holdNote'] ?? null), $what);
        $this->assertTexts($s, 'unavailable', 'HOLD unavailable', $what);
    }

    #[DataProvider('layouts')]
    public function test_S_334_8_13_only_a_valid_hold_answer_counts(string $url): void
    {
        $html = $this->html($url);
        foreach (self::bad() as $what => [$answer, $why]) {
            // The complete summary stays usable, with its own items and an unknown HOLD.
            $out = $this->item($html, [$answer, self::HOLD], ['load', 'pass:60', 'copy', 'copy-item:1 x Lamp', 'load-hold', 'copy', 'copy-item:1 x Lamp']);
            foreach ([0, 1] as $i) {
                $this->assertFailed($out[$i], $why, $what);
                $this->assertSame([['1 x Lamp' => null], 'Updated 2026-11-29 10:00', '10:10', false], [self::holds($out[$i]), $out[$i]['text'], $out[$i]['snapshotUntil'], $out[$i]['loading']], $what);
            }
            $this->assertSame([[], [self::COPY_FAILED, self::COPY_FAILED]], [$out[3]['copied'], $out[3]['alerts']], "$what: neither button copies");

            // Load HOLD again reads only HOLD.
            $this->assertSame(['loaded', '', 1], [($out[4]['vars']['holdState'] ?? null), ($out[4]['vars']['holdNote'] ?? null), $out[4]['fetches']], $what);
            $this->assertEquals(['1 x Held Item' => 5, '1 x Lamp' => 2], self::holds($out[4]), $what);
            $this->assertStringContainsString("1 x Lamp\t2\t", $out[6]['copied'][0]);
            $this->assertStringContainsString("1 x Lamp\tHOLD 2", $out[6]['copied'][1]);
            $this->assertCount(2, $out[6]['alerts']);
        }
        $this->assertMatchesRegularExpression('/id="summaryStatus".*?x-text="holdNote\(\)".*?@click="loadHold\(\)"[^>]*>Load HOLD again</s', $html);
    }

    #[DataProvider('layouts')]
    public function test_S_334_8_13_hold_while_it_loads_fails_and_loads_again(string $url): void
    {
        $html = $this->html($url);
        $bad = ['status' => 500, 'body' => ['message' => 'x']];
        $other = ['range:2026-11-01:2026-11-02'];
        $fan = ['body' => ['ok' => true, 'items' => [['item_name' => '1 x Lamp', 'total_hold' => 9]]]];

        // While it loads: "…" and "Loading…", nothing to copy.
        $out = $this->item($html, [self::HOLD + ['hold' => 'h']], ['load', 'copy', 'copy-item:1 x Lamp', 'release:h']);
        $this->assertTexts($out[0], '…', 'Loading…', 'loading');
        $this->assertSame([['1 x Lamp' => null], ''], [self::holds($out[0]), ($out[0]['vars']['holdNote'] ?? null)]);
        $this->assertSame([[], [self::LOADING, self::LOADING]], [$out[2]['copied'], $out[2]['alerts']]);
        $this->assertTexts(['evals' => array_filter($out[3]['evals'], fn ($k) => str_starts_with($k, 'empty'), ARRAY_FILTER_USE_KEY) + ['hold x' => '2']], '2', null, 'loaded');
        foreach ($out[3]['evals'] as $k => $text) if (str_starts_with($k, 'empty')) $this->assertNotContains($text, ['Loading…', 'HOLD unavailable'], $k);

        // The same dates again: the known HOLD stays until the answer. After a failure it isn't known any more.
        $out = $this->item($html, [self::HOLD, $bad + ['hold' => 'h'], self::HOLD + ['hold' => 'r']], ['load', 'load', 'release:h', 'load-hold', 'release:r']);
        $this->assertEquals(['1 x Held Item' => 5, '1 x Lamp' => 2], self::holds($out[1]), 'it waits');
        $this->assertFailed($out[2], 'HTTP 500', 'the same dates');
        $this->assertSame(['1 x Lamp' => null], self::holds($out[2]));
        $this->assertSame(['loading', '', ['1 x Lamp' => null]], [($out[3]['vars']['holdState'] ?? null), ($out[3]['vars']['holdNote'] ?? null), self::holds($out[3])], 'the retry waits');
        $this->assertTexts($out[3], '…', 'Loading…', 'the retry waits');
        $this->assertEquals(['1 x Held Item' => 5, '1 x Lamp' => 2], self::holds($out[4]));

        // Other dates: cleared at once, also the failure.
        $out = $this->item($html, [self::HOLD, $bad + ['hold' => 'h']], array_merge(['load'], $other, ['load', 'release:h']));
        $this->assertSame(['loading', []], [($out[2]['vars']['holdState'] ?? null), (array) $out[2]['vars']['holdMap']]);
        $this->assertTexts($out[2], '…', 'Loading…', 'other dates');
        $this->assertFailed($out[3], 'HTTP 500', 'other dates');
        $out = $this->item($html, [$bad, $fan + ['hold' => 'h']], array_merge(['load'], $other, ['load', 'release:h']));
        $this->assertSame(['loading', ''], [($out[2]['vars']['holdState'] ?? null), ($out[2]['vars']['holdNote'] ?? null)]);
        $this->assertSame(['1 x Lamp' => 9], self::holds($out[3]));

        // A late answer never counts, good or bad, for the same dates and for others.
        foreach (['the same dates' => [], 'other dates' => $other] as $what => $range) {
            foreach ([[self::HOLD, $fan], [$bad, $fan], [['reject' => true], $fan], [['status' => 200, 'raw' => '<html>'], $fan]] as [$late, $new]) {
                $out = $this->item($html, [$late + ['hold' => 'old'], $new], array_merge(['load'], $range, ['load', 'release:old']));
                foreach (array_slice($out, -2) as $s) $this->assertSame(['loaded', ['1 x Lamp' => 9], ''], [($s['vars']['holdState'] ?? null), (array) $s['vars']['holdMap'], ($s['vars']['holdNote'] ?? null)], $what);
            }
            $out = $this->item($html, [self::HOLD + ['hold' => 'old'], $bad], array_merge(['load'], $range, ['load', 'release:old']));
            foreach (array_slice($out, -2) as $s) $this->assertFailed($s, 'HTTP 500', $what);
        }
    }

    #[DataProvider('layouts')]
    public function test_S_334_8_13_an_unknown_hold_is_never_sorted_filtered_or_left_out_as_zero(string $url): void
    {
        $html = $this->html($url);
        $bad = ['status' => 500, 'body' => ['message' => 'x']];
        $rows = self::fresh('A', null, 'id-1', ['body' => ['rows' => [['item_name' => '1 x Lamp', 'hold_units' => 1], ['page_name' => 'B', 'page_key' => 'B', 'item_name' => '1 x Fan', 'orders' => 9, 'hold_units' => 8]]]]);
        foreach ([null, 'hold_units', 'page_name'] as $col) {
            foreach (['asc', 'desc'] as $dir) {
                $out = $this->item($html, [$bad], ['load'], ['answers' => [$rows], 'set' => $col === null ? [] : ['sortCol' => $col, 'sortDir' => $dir]]);
                $holds = self::holds($out[0]);
                ksort($holds);
                $this->assertSame(['1 x Fan' => null, '1 x Lamp' => null], $holds, "$col $dir: null, not 0");
            }
        }
        // A sourcing list keeps its items: it isn't known that they have no HOLD. With a known 0 they are left out, as before.
        foreach ([[[$bad], ['1 x Lamp']], [[['body' => ['ok' => true, 'items' => []]]], []], [[self::HOLD + ['hold' => 'h']], []]] as [$hold, $names]) {
            $out = $this->item($html, $hold, ['load', 'pick-list:hanapan'], ['answers' => [$rows]]);
            $this->assertSame($names, array_keys(self::holds($out[1])));
        }
        // Both fail, with the same dates and with others: no item, and both are named. HOLD alone makes no list.
        foreach ([[], ['range:2026-11-01:2026-11-02']] as $range) {
            $out = $this->item($html, [$bad, $bad], array_merge(['load'], $range, ['load', 'pass:1']), ['answers' => [$rows, ['status' => 504, 'raw' => '']]]);
            $same = !$range;
            $this->assertSame($same ? 'Could not update. Numbers as of 2026-11-29 10:00.' : 'Could not load the numbers.', end($out)['text']);
            $this->assertCount($same ? 2 : 0, self::holds(end($out)));
            $this->assertFailed(end($out), 'HTTP 500', 'both');
            $out = $this->item($html, [self::HOLD, self::HOLD], array_merge(['load'], $range, ['load', 'pass:1']), ['answers' => [$rows, ['status' => 504, 'raw' => '']]]);
            $this->assertSame([$same ? 3 : 0, 'loaded', ''], [count(self::holds(end($out))), end($out)['vars']['holdState'], end($out)['vars']['holdNote']], 'only the summary fails');
        }
    }

    #[DataProvider('layouts')]
    public function test_S_334_8_13_a_valid_empty_list_and_the_real_answer_work_as_before(string $url): void
    {
        $html = $this->html($url);
        $out = $this->item($html, [['body' => ['ok' => true, 'items' => []]]], ['load', 'copy', 'copy-item:1 x Lamp']);
        if (str_contains($html, 'class="il-sub" title="Pieces ordered')) $this->assertSame(false, $out[0]['evals']['line 0'], 'no line with a known 0');
        $this->assertSame(['loaded', ['1 x Lamp' => 0], '', []], [($out[0]['vars']['holdState'] ?? null), self::holds($out[0]), ($out[0]['vars']['holdNote'] ?? null), $out[2]['alerts']]);
        $this->assertStringContainsString("1 x Lamp\t0\t", $out[2]['copied'][0], 'a known 0');
        $this->assertStringContainsString("1 x Lamp\tHOLD 0", $out[2]['copied'][1]);

        // What /item/data really sends, also names that look like numbers, odd characters and no name at all.
        foreach (['1 x Lamp', '123', '0', "Ñandú \"x\" 'y' 🪭", ' 1 x  Two  Spaces ', ''] as $i => $name) $this->order($name, 'Page A', "W$i");
        $this->order('1 x Lamp', 'Page B', 'W99');
        $real = $this->getJson('/item/data')->assertOk()->json();
        $out = $this->item($html, [['body' => $real]], ['load']);
        $this->assertSame(['loaded', ''], [($out[0]['vars']['holdState'] ?? null), ($out[0]['vars']['holdNote'] ?? null)]);
        $this->assertEquals(array_column($real['items'], 'total_hold', 'item_name'), self::holds($out[0]));
        $this->assertSame(5, count($real['items']), 'no name and 0 are both —');
        $this->assertSame(2, self::holds($out[0])['1 x Lamp']);
    }

    public function test_S_334_8_13_item_photo_makes_no_list_without_a_valid_hold_answer(): void
    {
        $html = $this->html('/item/photo');
        $run = fn (array $answers, array $hold, array $steps) => $this->run_($html, ['component' => 'photoList', 'answers' => $answers, 'named' => ['/item/data' => $hold], 'steps' => $steps, 'vars' => ['listNote', 'listMissing', 'items']]);
        $summary = ['status' => 200, 'body' => ['rows' => [['item_name' => '1 x Fan']], 'update' => ['state' => 'fresh']]];
        $note = fn (string $why) => "The list could not be loaded (HOLD unavailable: $why). Load the page again.";
        $failed = function (array $s, string $text, string $what) {
            $this->assertSame([[], $text, true, false, []], [$s['vars']['items'], $s['vars']['listNote'], $s['vars']['listMissing'], $s['loading'], $s['timers']], $what);
        };
        foreach (self::bad() as $what => [$answer, $why]) {
            foreach ($run([$summary], [$answer], ['init', 'pass:60']) as $s) $failed($s, $note($why), $what);
        }
        // HOLD fails before the summary, after it, and while it says "Calculating…", which then stops.
        $bad = ['status' => 500, 'body' => ['message' => 'x']];
        $out = $run([$summary + ['hold' => 'a']], [$bad], ['start-init', 'release:a']);
        $failed($out[1], $note('HTTP 500'), 'before');
        $out = $run([$summary], [$bad + ['hold' => 'h']], ['start-init', 'release:h']);
        $this->assertSame([[], true], [$out[0]['vars']['items'], $out[0]['loading']]);
        $failed($out[1], $note('HTTP 500'), 'after');
        $out = $run([self::calculating(3), $summary], [$bad], ['start-init', 'pass:60']);
        $failed(end($out), $note('HTTP 500'), 'calculating');
        $this->assertSame(1, end($out)['fetches'], 'nothing more is asked for');
        // It fails between two questions, and while the next one is on its way, whose answer then doesn't count.
        $out = $run([self::calculating(3), $summary], [$bad + ['hold' => 'h']], ['start-init', 'release:h', 'pass:60']);
        foreach ([1, 2] as $i) $failed($out[$i], $note('HTTP 500'), 'between two questions');
        $this->assertSame(1, end($out)['fetches']);
        $out = $run([self::calculating(3), $summary + ['hold' => 'a']], [$bad + ['hold' => 'h']], ['start-init', 'pass:3', 'release:h', 'release:a', 'pass:60']);
        foreach ([2, 3, 4] as $i) $failed($out[$i], $note('HTTP 500'), 'during the next question');
        // Both fail: the first error stays, and there is no list.
        $error = ['status' => 504, 'raw' => ''];
        $text = 'The list could not be loaded (HTTP 504). Load the page again.';
        $out = $run([$error], [$bad + ['hold' => 'h']], ['start-init', 'release:h']);
        foreach ($out as $s) $failed($s, $text, 'both, the summary first');
        $out = $run([$error + ['hold' => 'a']], [$bad], ['start-init', 'release:a']);
        foreach ($out as $s) $failed($s, $note('HTTP 500'), 'both, HOLD first');
        // Only the summary fails.
        foreach ($run([['reject' => true]], [self::HOLD], ['init', 'pass:60']) as $s) $failed($s, 'The list could not be loaded (no answer from the server). Load the page again.', 'the summary');

        // Valid answers, also an empty one and after "Calculating…".
        $out = $run([self::calculating(3), $summary], [self::HOLD], ['start-init', 'pass:3']);
        $this->assertEqualsCanonicalizing([['1 x Fan', 0], ['1 x Held Item', 5], ['1 x Lamp', 2]], array_map(fn ($i) => [$i['item_name'], $i['hold']], $out[1]['vars']['items']));
        $out = $run([$summary], [['body' => ['ok' => true, 'items' => []]]], ['init']);
        $this->assertSame([[['1 x Fan', 0]], '', false], [array_map(fn ($i) => [$i['item_name'], $i['hold']], $out[0]['vars']['items']), $out[0]['vars']['listNote'], $out[0]['vars']['listMissing']]);
        // Loading the list again after a failure, and a late answer of the older load.
        $out = $run([$summary, $summary], [$bad, self::HOLD], ['init', 'load-list']);
        $this->assertSame([[], 3, ''], [$out[0]['vars']['items'], count($out[1]['vars']['items']), $out[1]['vars']['listNote']]);
        $out = $run([$summary, $summary], [$bad + ['hold' => 'old'], self::HOLD], ['start-init', 'load-list', 'release:old']);
        $this->assertSame([3, '', false], [count($out[2]['vars']['items']), $out[2]['vars']['listNote'], $out[2]['vars']['listMissing']]);
        // The same while the newer load still waits: it goes on.
        $out = $run([$summary, $summary + ['hold' => 'a']], [$bad + ['hold' => 'old'], self::HOLD], ['start-init', 'load-list', 'release:old', 'release:a']);
        $this->assertSame([true, '', false], [$out[2]['loading'], $out[2]['vars']['listNote'], $out[2]['vars']['listMissing']]);
        $this->assertSame([3, '', false], [count($out[3]['vars']['items']), $out[3]['vars']['listNote'], $out[3]['loading']]);
    }
}
