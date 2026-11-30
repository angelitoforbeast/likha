<?php

namespace Tests\Feature\Item;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/**
 * Spec 334: /item says how new its numbers are and works as /owner/private does, with the same code: "Calculating…",
 * one update, the age of the numbers, and snapshots. /item/photo says when its list may be old, and makes none while
 * days are missing. Their own code runs in node (tests/js/private-load.cjs) on real renders.
 */
class ItemStatusLineTest extends ItemTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('ads_manager_reports', function (Blueprint $t) {
            $t->id();
            $t->string('page_name')->nullable();
        });
        Schema::create('fee_settings', function (Blueprint $t) {
            $t->id();
            $t->string('setting_key');
            $t->decimal('setting_value', 14, 6)->nullable();
            $t->date('effective_date')->nullable();
            $t->string('description')->nullable();
            $t->string('host_scope')->nullable();
            $t->timestamps();
        });
    }

    private function html(string $url): string
    {
        static $n = 0;
        $this->actingAs($this->user('CEO', 'ceo' . ++$n . '@example.test'));

        return $this->get($url)->assertOk()->getContent();
    }

    private function run_(string $html, array $input): array
    {
        $probe = new Process(['node', '--version']);
        $probe->run();
        if (!$probe->isSuccessful()) $this->markTestSkipped('node not found');
        $file = tempnam(sys_get_temp_dir(), 'isl');
        file_put_contents($file, $html);
        try {
            $p = new Process(['node', base_path('tests/js/private-load.cjs'), $file]);
            $p->setInput(json_encode($input + ['only' => 'item-summary'], JSON_THROW_ON_ERROR));
            $p->run();
            $this->assertTrue($p->isSuccessful(), 'node: ' . trim($p->getErrorOutput()));

            return array_values(array_filter(json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR), fn ($s) => !isset($s['ran'])));
        } finally {
            @unlink($file);
        }
    }

    private static function numbers(string $name, string $state, string $time, array $more = []): array
    {
        return array_replace_recursive(['status' => 200, 'body' => [
            'rows' => [['page_name' => $name, 'page_key' => $name, 'item_name' => '1 x Lamp', 'orders' => 1, 'action_comment' => null]], 'is_single_date' => false, 'range_days' => 30, '_cache' => 'hit',
            'update' => ['state' => $state, 'as_of' => $state === 'fresh' ? null : $time, 'updated_at' => $time, 'since' => '7', 'ready' => 1, 'total' => 2],
        ]], $more);
    }

    /** A fresh answer that can be saved until 10:10, and is up to date for $seconds. */
    private static function fresh(string $name = 'A', ?int $seconds = null, string $id = 'id-1', array $more = []): array
    {
        return self::numbers($name, 'fresh', '2026-11-29 10:00', array_replace_recursive(['body' => ['update' => ['fresh_for' => $seconds, 'snapshot' => ['id' => $id, 'until' => '10:10', 'seconds' => 600]]]], $more));
    }

    private static function calculating(int $ready, string $since = '100'): array
    {
        return ['status' => 202, 'body' => ['status' => 'calculating', 'ready' => $ready, 'total' => 10, 'update' => ['state' => 'updating', 'since' => $since]]];
    }

    private const SAVED = ['status' => 200, 'body' => ['ok' => true, 'id' => 1, 'view_url' => '/x']];

    public function test_S_334_5_5_item_says_how_new_its_numbers_are_on_every_load(): void
    {
        $html = $this->html('/item');
        $states = [
            'fresh'    => 'Updated 2026-11-29 10:00',
            'updating' => 'Updating... numbers as of 2026-11-29 10:00',
            'newer'    => 'Numbers as of 2026-11-29 10:00. Newer changes: press Refresh.',
            'failed'   => 'Could not update. Numbers as of 2026-11-29 10:00.',
        ];
        foreach ($states as $state => $text) {
            foreach (['load', 'refresh'] as $step) {
                $out = $this->run_($html, ['answers' => [self::numbers('A', $state, '2026-11-29 10:00')], 'steps' => [$step, 'hide']]);
                foreach ($out as $s) $this->assertSame([$text, ['A'], 1, $state === 'failed'], [$s['text'], $s['names'], $s['fetches'], $s['tryAgain']], "$state, $step");
                $this->assertStringContainsString('saved=1', $out[0]['lastUrl']);
                $this->assertStringContainsString('async=1', $out[0]['lastUrl']);
                if ($state !== 'fresh') $this->assertSame('', $out[0]['saveMsg'], "$state, $step: it doesn't say that they are refreshed");
            }
        }

        // The line changes with every load, and a load that fails never leaves an old "Updated".
        $fresh = self::numbers('A', 'fresh', '2026-11-29 10:00');
        $out = $this->run_($html, ['answers' => [$fresh, self::numbers('B', 'updating', '2026-11-29 09:00'), ['status' => 504, 'raw' => '<html>']], 'steps' => ['load', 'load', 'load']]);
        $this->assertSame($states['updating'], str_replace('09:00', '10:00', $out[1]['text']));
        $this->assertSame('Could not update. Numbers as of 2026-11-29 09:00.', $out[2]['text']);
        $out = $this->run_($html, ['answers' => [$fresh, ['reject' => true]], 'steps' => ['load', 'range:2026-11-01:2026-11-02', 'load']]);
        $this->assertSame(['Could not load the numbers.', [], true], [end($out)['text'], end($out)['names'], end($out)['tryAgain']], 'rows of other dates never stay');
        $out = $this->run_($html, ['answers' => [$fresh, ['status' => 500, 'body' => ['message' => 'Server Error']]], 'steps' => ['load', 'load']]);
        $this->assertSame(['Could not update. Numbers as of 2026-11-29 10:00.', ['A']], [end($out)['text'], end($out)['names']], 'an error is never an empty table');
        $out = $this->run_($html, ['answers' => [$fresh, ['status' => 504, 'raw' => ''], $fresh], 'steps' => ['load', 'load', 'retry']]);
        $this->assertSame('Updated 2026-11-29 10:00', end($out)['text'], 'Try again');
        $out = $this->run_($html, ['answers' => [['reject' => true]], 'steps' => ['load']]);
        $this->assertSame('Could not load the numbers.', $out[0]['text']);

        // The answer of an older load never replaces the newer one's rows or line.
        $out = $this->run_($html, ['answers' => [self::numbers('Old', 'fresh', '2026-11-29 08:00', ['hold' => 'a']), $fresh], 'steps' => ['start', 'range:2026-11-01:2026-11-02', 'load', 'release:a']]);
        $this->assertSame([['A'], 'Updated 2026-11-29 10:00'], [end($out)['names'], end($out)['text']]);

        $this->assertSame(1, preg_match('/<div id="summaryStatus"[^>]*>.*?<\/div>/s', $html, $m));
        foreach (['role="status"', 'aria-live="polite"', 'min-height', 'x-text="updText()"', 'x-text="updNote()"', 'Try again', 'Load again'] as $part) $this->assertStringContainsString($part, $m[0]);
    }

    /** @return array<string, array{string}> */
    public static function pages(): array
    {
        return ['/owner/private' => ['/owner/private'], '/item' => ['/item']];
    }

    #[DataProvider('pages')]
    public function test_S_334_8_6_calculating_asks_again_by_itself_with_the_same_limits_on_both_pages(string $url): void
    {
        $html = $this->html($url);
        $out = $this->run_($html, ['answers' => [self::calculating(4), self::calculating(9), self::fresh()], 'steps' => ['load', 'timers', 'timers', 'timers'], 'vars' => ['itemGroups']]);
        $this->assertSame([true, '(40% ready)', [], '', [3000]], [$out[0]['calculating'], $out[0]['progress'], $out[0]['names'], $out[0]['loadError'], $out[0]['timers']]);
        if ($url === '/item') $this->assertSame('Calculating… (40% ready)', $out[0]['text']);
        $this->assertStringContainsString('asked=100', $out[1]['lastUrl']);
        $this->assertStringContainsString('async=1', $out[1]['lastUrl']);
        $this->assertStringContainsString('saved=1', $out[1]['lastUrl']);
        $this->assertSame([3000], $out[1]['timers'], 'one timer');
        $this->assertSame([false, ['A'], 'Updated 2026-11-29 10:00', 3], [$out[2]['calculating'], $out[2]['names'], $out[2]['text'], $out[2]['fetches']]);
        $this->assertSame(3, $out[3]['fetches'], 'no more asking');

        // Newest load only, stop when leaving, nothing in a hidden tab, and nothing after Refresh while it is calculating.
        $out = $this->run_($html, ['answers' => [self::calculating(4), self::fresh('New')], 'steps' => ['load', 'range:2026-11-01:2026-11-02', 'load', 'timers']]);
        $this->assertSame([2, ['New']], [end($out)['fetches'], end($out)['names']]);
        $out = $this->run_($html, ['answers' => [self::calculating(4)], 'steps' => ['init', 'leave', 'timers', 'return']]);
        $this->assertSame([[], 1, 2], [$out[1]['timers'], $out[2]['fetches'], $out[3]['fetches']]);
        $out = $this->run_($html, ['answers' => [self::calculating(4), self::fresh()], 'steps' => array_merge(['load', 'hide'], array_fill(0, 120, 'timers'), ['show', 'timers'])]);
        $this->assertSame([1, true], [$out[121]['fetches'], $out[121]['calculating']]);
        $this->assertSame([2, ['A']], [end($out)['fetches'], end($out)['names']]);
        $out = $this->run_($html, ['answers' => [self::calculating(4)], 'steps' => ['load', 'refresh']]);
        $this->assertSame(1, end($out)['fetches']);

        // Without progress it stops after 5 minutes and says so; progress starts the time again.
        $answers = array_merge(array_fill(0, 100, self::calculating(4)), array_fill(0, 101, self::calculating(5)));
        $out = $this->run_($html, ['answers' => $answers, 'steps' => array_merge(['load'], array_fill(0, 205, 'timers'))]);
        $this->assertSame([true, ''], [$out[199]['calculating'], $out[199]['loadError']]);
        $last = end($out);
        $this->assertSame([false, 'no progress for 5 minutes', [], [], 201, true], [$last['calculating'], $last['loadError'], $last['timers'], $last['names'], $last['fetches'], $url === '/owner/private' || $last['tryAgain']]);
    }

    public function test_S_334_8_6_item_shows_no_items_with_zeros_while_numbers_are_missing(): void
    {
        $html = $this->html('/item');
        $show = fn (array $answers, array $steps) => $this->run_($html, ['answers' => $answers, 'steps' => $steps, 'vars' => ['itemGroups'], 'set' => ['holdMap' => ['1 x Held Item' => 5]]]);
        $names = fn (array $s) => array_column($s['vars']['itemGroups'], 'item_name');
        $out = $show([self::calculating(4), self::fresh()], ['load', 'timers']);
        $this->assertSame([], $names($out[0]), 'the HOLD items have no numbers yet');
        $this->assertTrue($out[0]['loading'], 'the table says Loading…, not "No data"');
        $this->assertEqualsCanonicalizing(['1 x Held Item', '1 x Lamp'], $names($out[1]));
        $out = $show([['status' => 503, 'raw' => 'The numbers are not ready yet. Reload the page in a minute.']], ['load']);
        $this->assertSame([[], 'Could not load the numbers.', true], [$names($out[0]), $out[0]['text'], $out[0]['tryAgain']]);
        foreach (['old', 'order', 'sales', 'suppliers'] as $table) {
            $this->assertStringContainsString('<template x-if="rows.length === 0 && !loading && !loadError">', file_get_contents(resource_path("views/item/_table_$table.blade.php")), $table);
        }
    }

    public function test_S_334_5_7_item_replaces_its_rows_once_when_the_update_is_complete(): void
    {
        $html = $this->html('/item');
        $waiting = ['status' => 202, 'body' => ['status' => 'updating', 'ready' => 4, 'total' => 10, 'update' => ['state' => 'updating']]];
        foreach (['load', 'refresh'] as $step) {
            $out = $this->run_($html, ['answers' => [self::numbers('Old', 'updating', '2026-11-29 09:00'), $waiting, self::fresh('New')], 'steps' => [$step, 'timers', 'timers', 'timers']]);
            $this->assertSame([['Old'], [], [5000]], [$out[1]['names'], $out[1]['rowSets'], $out[1]['timers']]);
            $this->assertStringContainsString('since=7', $out[2]['lastUrl']);
            $this->assertSame([['New'], [1], 'Updated 2026-11-29 10:00', '10:10'], [$out[2]['names'], $out[2]['rowSets'], $out[2]['text'], $out[2]['snapshotUntil']], 'after Refresh too, the new numbers can be saved');
            $this->assertSame(3, $out[3]['fetches']);
        }
        // Not under its open stock or quote editor.
        foreach (['stockEdit', 'quoteForm'] as $editor) {
            $out = $this->run_($html, ['answers' => [self::numbers('Old', 'updating', '2026-11-29 09:00'), self::fresh('New')], 'steps' => ['load', 'timers'], 'set' => [$editor => ['key' => 'lamp']]]);
            $this->assertSame([['Old'], 1], [$out[1]['names'], $out[1]['fetches']], $editor);
        }
    }

    #[DataProvider('pages')]
    public function test_S_334_5_7_updated_ends_with_the_servers_limit_without_a_request(string $url): void
    {
        $html = $this->html($url);
        $out = $this->run_($html, ['answers' => [self::numbers('A', 'fresh', '2026-11-29 10:00', ['body' => ['update' => ['fresh_for' => 120]]])], 'steps' => ['load', 'wait:60', 'wait:59', 'wait:2', 'wait:600']]);
        foreach ([0, 1, 2] as $i) $this->assertSame(['Updated 2026-11-29 10:00', false, 1, ''], [$out[$i]['text'], $out[$i]['loadAgain'], count($out[$i]['timers']), $out[$i]['note']], "step $i");
        $this->assertLessThanOrEqual(5000, $out[0]['timers'][0], 'a computer that slept is seen soon');
        foreach ([3, 4] as $i) {
            $this->assertSame(['Numbers as of 2026-11-29 10:00. They may have changed since.', true, [], ['A'], [], false], [$out[$i]['text'], $out[$i]['loadAgain'], $out[$i]['timers'], $out[$i]['names'], $out[$i]['rowSets'], $out[$i]['tryAgain']], "step $i");
        }
        $this->assertSame(1, end($out)['fetches'], 'no request');

        // The time counts from when the page asked, so a slow answer is never called new for too long.
        $late = self::numbers('A', 'fresh', '2026-11-29 10:00', ['hold' => 'a', 'body' => ['update' => ['fresh_for' => 120]]]);
        $out = $this->run_($html, ['answers' => [$late], 'steps' => ['start', 'wait:119', 'release:a', 'wait:2']]);
        $this->assertSame('Updated 2026-11-29 10:00', $out[2]['text']);
        $this->assertSame('Numbers as of 2026-11-29 10:00. They may have changed since.', $out[3]['text']);
        $out = $this->run_($html, ['answers' => [self::numbers('A', 'fresh', '2026-11-29 10:00', ['body' => ['update' => ['fresh_for' => 0]]])], 'steps' => ['load']]);
        $this->assertSame('Numbers as of 2026-11-29 10:00. They may have changed since.', $out[0]['text']);

        // Final days have no limit. Leaving stops the timer, a kept page that comes back shows no old "Updated", and a new load starts again.
        $out = $this->run_($html, ['answers' => [self::numbers('A', 'fresh', '2026-11-29 10:00', ['body' => ['update' => ['fresh_for' => null]]])], 'steps' => ['load', 'wait:99999']]);
        $this->assertSame(['Updated 2026-11-29 10:00', []], [$out[1]['text'], $out[1]['timers']]);
        $short = self::numbers('A', 'fresh', '2026-11-29 10:00', ['body' => ['update' => ['fresh_for' => 120]]]);
        $out = $this->run_($html, ['answers' => [$short, $short + ['hold' => 'b']], 'steps' => ['init', 'leave', 'wait:300', 'return', 'release:b']]);
        $this->assertSame([], $out[1]['timers']);
        $this->assertSame('Numbers as of 2026-11-29 10:00. They may have changed since.', $out[3]['text'], 'while the new numbers load');
        $this->assertSame('Updated 2026-11-29 10:00', $out[4]['text']);
    }

    #[DataProvider('pages')]
    public function test_S_334_5_7_until_the_update_is_complete_the_line_says_that_profit_can_be_wrong(string $url): void
    {
        $html = $this->html($url);
        foreach (['updating', 'newer', 'failed'] as $state) {
            $out = $this->run_($html, ['answers' => [self::numbers('A', $state, '2026-11-29 10:00')], 'steps' => ['load']]);
            $this->assertSame('Profit can be too high or too low until the update is complete.', $out[0]['note'], $state);
            $this->assertStringNotContainsString('Updated', $out[0]['text'], $state);
            $this->assertSame(['', false], [$out[0]['snapshotUntil'], $out[0]['snapshotWhy'] === ''], $state);
        }
        $out = $this->run_($html, ['answers' => [self::fresh(), ['status' => 504, 'raw' => '']], 'steps' => ['load', 'load']]);
        $this->assertSame(['', 'Profit can be too high or too low until the update is complete.'], [$out[0]['note'], $out[1]['note']]);
        $this->assertSame(['10:10', '', 'Snapshot: only when the line says "Updated".'], [$out[0]['snapshotUntil'], $out[1]['snapshotUntil'], $out[1]['snapshotWhy']]);
        $out = $this->run_($html, ['answers' => [self::calculating(1), ['status' => 504, 'raw' => '']], 'steps' => ['load', 'range:2026-11-01:2026-11-02', 'load']]);
        $this->assertSame(['', ''], [$out[0]['note'], end($out)['note']], 'there are no numbers');
        $this->assertSame(1, preg_match('/<div id="summaryStatus"[^>]*>.*?<\/div>/s', $html, $m));
        $this->assertStringContainsString('x-text="updNote()"', $m[0]);
    }

    #[DataProvider('pages')]
    public function test_S_334_9_6_the_snapshot_has_the_sent_rows_and_the_button_says_until_when(string $url): void
    {
        $html = $this->html($url);
        $this->assertStringContainsString('snapUntil', substr($html, strpos($html, 'id="saveSnapshotBtn"'), 1200), 'the button shows it');
        $run = fn (array $answers, array $steps) => $this->run_($html, ['only' => '/owner/private/', 'answers' => $answers, 'steps' => $steps]);

        // Its time goes on after "Updated" has ended, and a row that was opened in the table is still the sent row.
        $out = $run([self::fresh('A', 120), self::SAVED], ['load', 'wait:590', 'expand', 'snapshot']);
        $this->assertSame(['10:10', ''], [$out[0]['snapshotUntil'], $out[0]['snapshotWhy']]);
        $this->assertSame(['Numbers as of 2026-11-29 10:00. They may have changed since.', '', '10:10'], [$out[1]['text'], $out[1]['snapshotWhy'], $out[1]['snapshotUntil']]);
        $sent = end($out)['postBodies'][0];
        $this->assertSame('id-1', $sent['snapshot']);
        $this->assertSame(self::fresh()['body']['rows'], $sent['payload']['rows']);
        $this->assertArrayNotHasKey('update', $sent);
        $this->assertArrayNotHasKey('update', $sent['payload'], 'the server knows how new they are');

        // Then it ends, without a request.
        $out = $run([self::fresh()], ['load', 'wait:599', 'wait:2', 'snapshot']);
        $this->assertSame('', $out[1]['snapshotWhy']);
        $this->assertSame(['Snapshot: these numbers can no longer be saved. Press Refresh first.', ''], [$out[2]['snapshotWhy'], $out[2]['snapshotUntil']]);
        $this->assertSame([0, 1, []], [$out[3]['posts'], $out[3]['fetches'], $out[3]['timers']]);
        $out = $run([self::numbers('A', 'fresh', '2026-11-29 10:00')], ['load', 'snapshot']);
        $this->assertSame(['Snapshot: these numbers can no longer be saved. Press Refresh first.', 0], [$out[0]['snapshotWhy'], $out[1]['posts']], 'without an id');
    }

    #[DataProvider('pages')]
    public function test_S_334_9_6_after_a_note_was_saved_on_the_page_its_numbers_load_first(string $url): void
    {
        $html = $this->html($url);
        $run = fn (array $answers, array $steps) => $this->run_($html, ['only' => '/owner/private/', 'answers' => $answers, 'steps' => $steps]);
        $noteSaved = ['status' => 200, 'body' => ['ok' => true, 'comment' => 'my note', 'updated_by' => 'me', 'updated_at' => 'now']];
        $withNote = self::fresh('A', null, 'id-2', ['body' => ['rows' => [['action_comment' => 'my note']]]]);

        $out = $run([self::fresh(), $noteSaved, $withNote, self::SAVED], ['load', 'save-note:my note', 'snapshot']);
        $this->assertSame([1, 2], [$out[1]['fetches'], $out[2]['fetches']], 'one normal load, only when a snapshot is saved');
        $this->assertStringNotContainsString('refresh', $out[2]['lastUrl']);
        $sent = end($out)['postBodies'][1];
        $this->assertSame(['id-2', $withNote['body']['rows']], [$sent['snapshot'], $sent['payload']['rows']], 'the note is in the snapshot, in the rows that the server sent');

        // When some day needs an update first, nothing is saved, and the page says why.
        $out = $run([self::fresh(), $noteSaved, self::numbers('A', 'updating', '2026-11-29 10:00'), $withNote, self::SAVED], ['load', 'save-note:my note', 'snapshot', 'timers', 'snapshot']);
        $this->assertSame([1, 'Your note came after these numbers, so they are loading again. Save when the line says "Updated".'], [$out[2]['posts'], $out[2]['saveMsg']]);
        $this->assertSame('id-2', end($out)['postBodies'][1]['snapshot']);
        // When that load fails, it doesn't say that they are loading.
        $out = $run([self::fresh(), $noteSaved, ['status' => 504, 'raw' => '']], ['load', 'save-note:my note', 'snapshot']);
        $this->assertSame([1, '', 'Could not update. Numbers as of 2026-11-29 10:00.', 'Snapshot: only when the line says "Updated".'], [$out[2]['posts'], $out[2]['saveMsg'], $out[2]['text'], $out[2]['snapshotWhy']]);
    }

    public function test_S_334_5_6_item_saves_a_snapshot_only_from_fresh_rows_of_the_selected_range(): void
    {
        $html = $this->html('/item');
        $fresh = self::fresh();
        $out = $this->run_($html, ['only' => null, 'answers' => [], 'steps' => ['snapshot']]);
        $this->assertSame(['Snapshot: the numbers are still loading.', 0], [$out[0]['snapshotWhy'], $out[0]['posts']]);

        foreach ([
            '' => [[$fresh], ['load']],
            'Snapshot: only when the line says "Updated".' => [[self::numbers('A', 'updating', '2026-11-29 10:00')], ['load']],
            'Snapshot: the rows are not of the selected dates.' => [[$fresh], ['load', 'range:2026-11-01:2026-11-02']],
            'Snapshot: there are no numbers to save.' => [[$fresh, ['reject' => true]], ['load', 'range:2026-11-01:2026-11-02', 'load']],
            'Snapshot: the numbers are still loading.' => [[$fresh, $fresh + ['hold' => 'a']], ['load', 'start']],
        ] as $why => [$answers, $steps]) {
            $out = $this->run_($html, ['answers' => $answers, 'steps' => $steps]);
            $this->assertSame($why, end($out)['snapshotWhy']);
        }
        $out = $this->run_($html, ['only' => '/owner/private/', 'answers' => [$fresh, self::SAVED], 'steps' => ['load', 'snapshot']]);
        $this->assertSame('id-1', $out[1]['postBodies'][0]['snapshot']);
    }

    public function test_S_334_5_5_item_photo_says_when_its_list_may_be_old(): void
    {
        $html = $this->html('/item/photo');
        $this->assertStringContainsString('x-text="listNote"', $html);
        $this->assertSame(1, preg_match('/<div[^>]*role="status"[^>]*aria-live="polite"[^>]*x-text="listNote"/', $html));
        $cases = [
            [self::numbers('A', 'fresh', '2026-11-29 10:00'), ''],
            [self::numbers('A', 'updating', '2026-11-29 10:00'), 'This list may be old (numbers as of 2026-11-29 10:00). Load the page again in a minute.'],
            [self::numbers('A', 'newer', '2026-11-29 10:00'), 'This list may be old (numbers as of 2026-11-29 10:00). Load the page again in a minute.'],
            [self::numbers('A', 'failed', '2026-11-29 10:00'), 'This list may be old (numbers as of 2026-11-29 10:00). Load the page again in a minute.'],
            [['status' => 504, 'raw' => '<html>'], 'Some items could not be loaded, so this list may not be complete. Load the page again.'],
            [['reject' => true], 'Some items could not be loaded, so this list may not be complete. Load the page again.'],
            [['status' => 500, 'body' => ['message' => 'Server Error']], 'Some items could not be loaded, so this list may not be complete. Load the page again.'],
        ];
        foreach ($cases as [$answer, $note]) {
            $out = $this->run_($html, ['component' => 'photoList', 'vars' => ['listNote'], 'answers' => [$answer], 'steps' => ['init']]);
            $this->assertSame($note, $out[0]['vars']['listNote']);
            $this->assertSame(1, $out[0]['fetches']);
            $this->assertStringContainsString('saved=1', $out[0]['lastUrl']);
            $this->assertStringContainsString('async=1', $out[0]['lastUrl']);
        }
    }

    public function test_S_334_8_7_item_photo_makes_no_list_while_days_are_missing(): void
    {
        $html = $this->html('/item/photo');
        $held = ['ok' => true, 'items' => [['item_name' => '1 x Held Item', 'total_hold' => 5]]];
        $run = fn (array $answers, array $steps) => $this->run_($html, ['component' => 'photoList', 'vars' => ['listNote', 'items', 'listMissing'], 'others' => $held, 'answers' => $answers, 'steps' => $steps]);
        $names = fn (array $s) => array_column($s['vars']['items'], 'item_name');

        $out = $run([self::calculating(4), self::calculating(9), self::fresh()], ['init', 'timers', 'timers', 'timers']);
        $this->assertSame([[], 'Calculating... (40% ready). The list shows when it is complete.', true, [3000]], [$names($out[0]), $out[0]['vars']['listNote'], $out[0]['loading'], $out[0]['timers']]);
        $this->assertSame([[], 'Calculating... (90% ready). The list shows when it is complete.'], [$names($out[1]), $out[1]['vars']['listNote']]);
        $this->assertStringContainsString('asked=100', $out[1]['lastUrl']);
        $this->assertEqualsCanonicalizing(['1 x Held Item', '1 x Lamp'], $names($out[2]));
        $this->assertSame(['', false, [], 3], [$out[2]['vars']['listNote'], $out[2]['loading'], $out[2]['timers'], $out[3]['fetches']]);

        // The same limits as /item: leaving, a hidden tab, no progress for 5 minutes. A 503 gives no list either.
        $out = $run([self::calculating(4)], ['init', 'leave', 'timers']);
        $this->assertSame([[], 1], [$out[1]['timers'], $out[2]['fetches']]);
        $out = $run([self::calculating(4)], ['init', 'leave', 'return']);
        $this->assertSame(2, $out[2]['fetches']);
        $out = $run([self::calculating(4), self::fresh()], array_merge(['init', 'hide'], array_fill(0, 120, 'timers'), ['show', 'timers']));
        $this->assertSame(1, $out[121]['fetches']);
        $this->assertContains('1 x Lamp', $names(end($out)));
        $out = $run(array_fill(0, 101, self::calculating(4)), array_merge(['init'], array_fill(0, 105, 'timers')));
        $note = 'The list could not be made, because some numbers are still missing. Load the page again in a minute.';
        $this->assertSame([[], $note, true, false, [], 101], [$names(end($out)), end($out)['vars']['listNote'], end($out)['vars']['listMissing'], end($out)['loading'], end($out)['timers'], end($out)['fetches']]);
        foreach ([
            [[['status' => 503, 'raw' => 'The numbers are not ready yet.']], ['init']],
            [[self::calculating(4), ['status' => 504, 'raw' => '']], ['init', 'timers']],
        ] as [$answers, $steps]) {
            $out = $run($answers, $steps);
            $this->assertSame([[], $note, true, false], [$names(end($out)), end($out)['vars']['listNote'], end($out)['vars']['listMissing'], end($out)['loading']]);
        }
        $this->assertStringContainsString('x-show="!loading && !listMissing && filtered().length===0"', $html, 'it doesn\'t say that there are no items');
    }
}
