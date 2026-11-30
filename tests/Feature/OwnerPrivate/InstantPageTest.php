<?php

namespace Tests\Feature\OwnerPrivate;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

/**
 * Spec 334, S-334.5: the page shows the saved numbers first, says that they are updating and since when, and replaces
 * them once, when the complete new ones are there. The page's own code runs in node (tests/js/private-load.cjs) on a
 * real render of /owner/private.
 */
class InstantPageTest extends SummaryDaysTestCase
{
    private const POLL = 5000;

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
    }

    private function html(string $url = '/owner/private'): string
    {
        $this->actingAs(\App\Models\User::where('email', 'ceo-view@example.test')->first() ?? $this->user('CEO', 'ceo-view@example.test'));

        return $this->get($url)->assertOk()->getContent();
    }

    /** Runs the page's code in node; returns the state after each step, without the records of the timers that ran. */
    private function page(array $answers, array $steps): array
    {
        $probe = new Process(['node', '--version']);
        $probe->run();
        if (!$probe->isSuccessful()) $this->markTestSkipped('node not found');

        $file = tempnam(sys_get_temp_dir(), 'opi');
        file_put_contents($file, $this->html());
        try {
            $p = new Process(['node', base_path('tests/js/private-load.cjs'), $file]);
            $p->setInput(json_encode(['answers' => $answers, 'steps' => $steps], JSON_THROW_ON_ERROR));
            $p->run();
            $this->assertTrue($p->isSuccessful(), 'node: ' . trim($p->getErrorOutput()));

            return array_values(array_filter(json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR), fn ($s) => !isset($s['ran'])));
        } finally {
            @unlink($file);
        }
    }

    /** A full answer with one row per name. */
    private static function numbers(array $names, string $state, string $time, string $since = '100', array $more = []): array
    {
        return ['status' => 200, 'body' => $more + [
            'rows' => array_map(fn ($n) => ['page_name' => $n, 'page_key' => strtolower($n), 'item_name' => '1 x Zorblat Lamp', 'orders' => 3], $names),
            'is_single_date' => false, 'range_days' => 30, '_cache' => 'hit',
            'update' => ['state' => $state, 'as_of' => $state === 'fresh' ? null : $time, 'updated_at' => $time, 'since' => $since, 'ready' => 1, 'total' => 10],
        ]];
    }

    /** The small answer to the page's asking. */
    private static function waiting(int $ready, string $status = 'updating', string $asOf = '2026-11-29 10:00'): array
    {
        return ['status' => 202, 'body' => [
            'status' => $status, 'ready' => $ready, 'total' => 10, 'start_date' => 'x', 'end_date' => 'x',
            'update' => ['state' => $status, 'as_of' => $asOf, 'updated_at' => $asOf, 'since' => '100', 'ready' => $ready, 'total' => 10],
        ]];
    }

    public function test_S_334_5_1_the_saved_numbers_show_first_and_are_replaced_once_when_the_new_ones_are_complete(): void
    {
        [$first, $asked, $again, $done] = $this->page([
            self::numbers(['Old'], 'updating', '2026-11-29 10:00', '123456789012345678'),
            self::waiting(4),
            self::waiting(9),
            self::numbers(['New', 'Newer'], 'fresh', '2026-11-29 10:07'),
        ], ['load', 'timers', 'timers', 'timers']);

        $this->assertSame(['Old'], $first['names']);
        $this->assertSame('Updating... numbers as of 2026-11-29 10:00', $first['text']);
        $this->assertFalse($first['calculating']);
        $this->assertSame([self::POLL], $first['timers'], 'one timer');
        foreach ([$asked, $again] as $s) {
            $this->assertSame(['Old'], $s['names']);
            $this->assertSame('Updating... numbers as of 2026-11-29 10:00', $s['text']);
            $this->assertSame([self::POLL], $s['timers'], 'still one timer');
            $this->assertSame([], $s['rowSets'], 'no flicker: the rows are not touched while waiting');
            $this->assertSame([], $s['loadingSets'], 'and no spinner');
            $this->assertStringContainsString('since=123456789012345678', $s['lastUrl'], 'the number is kept as it is');
            $this->assertStringContainsString('async=1', $s['lastUrl']);
            $this->assertStringNotContainsString('refresh', $s['lastUrl']);
        }
        foreach ($done['urls'] as $url) $this->assertStringContainsString('saved=1', $url, 'the server gives saved numbers only to a page that can say how old they are');
        $this->assertSame(['New', 'Newer'], $done['names']);
        $this->assertSame([2], $done['rowSets'], 'replaced once, never emptied');
        $this->assertSame([], $done['loadingSets']);
        $this->assertSame('Updated 2026-11-29 10:07', $done['text']);
        $this->assertSame([], $done['timers']);
        $this->assertSame([4, 0, false], [$done['fetches'], $done['scrolls'], $done['reloaded']]);
    }

    public function test_S_334_5_1_after_one_complete_new_answer_the_page_stops_asking_also_when_a_day_changed_again(): void
    {
        [, $second, $third, $hour, $again, $done] = $this->page([
            self::numbers(['Old'], 'updating', '2026-11-29 10:00', '100'),
            self::numbers(['Newer'], 'newer', '2026-11-29 10:05', '100'),
            self::numbers(['Newer'], 'updating', '2026-11-29 10:05', '300'),
            self::numbers(['Newest'], 'fresh', '2026-11-29 10:06'),
        ], ['load', 'timers', 'timers', 'timers', 'refresh', 'timers']);

        foreach ([$second, $third, $hour] as $s) {
            $this->assertSame([['Newer'], 'Numbers as of 2026-11-29 10:05. Newer changes came afterwards.'], [$s['names'], $s['text']]);
            $this->assertSame([2, []], [$s['fetches'], $s['timers']], 'nothing more is asked');
            $this->assertFalse($s['tryAgain']);
        }
        $this->assertStringContainsString('refresh=1', $again['urls'][2]);
        $this->assertSame('Updating... numbers as of 2026-11-29 10:05', $again['text'], 'Refresh starts one new update');
        $this->assertSame(['Updated 2026-11-29 10:06', []], [$done['text'], $done['timers']]);
    }

    public function test_S_334_5_1_calculating_and_the_update_after_it_ask_with_one_number(): void
    {
        $calculating = fn (string $since) => ['status' => 202, 'body' => ['status' => 'calculating', 'ready' => 4, 'total' => 10, 'update' => ['since' => $since]]];
        [$first, , , $updating, $done] = $this->page([
            $calculating('100'), $calculating('100'), $calculating('777'),
            self::numbers(['Old'], 'updating', '2026-11-29 10:00', '100'),
            self::numbers(['New'], 'newer', '2026-11-29 10:03', '100'),
        ], ['load', 'timers', 'timers', 'timers', 'timers']);
        $this->assertStringNotContainsString('asked', $first['lastUrl']);
        foreach (array_slice($done['urls'], 1, 3) as $url) $this->assertStringContainsString('asked=100', $url);
        $this->assertSame('Updating... numbers as of 2026-11-29 10:00', $updating['text']);
        $this->assertStringContainsString('since=100', $done['lastUrl']);
        $this->assertStringNotContainsString('asked', $done['lastUrl']);
        $this->assertSame([], $done['timers']);
        // A new load starts a new one.
        $out = $this->page([$calculating('100'), $calculating('200')], ['load', 'load']);
        $this->assertStringNotContainsString('asked', end($out)['lastUrl']);
    }

    public function test_S_334_5_1_fresh_numbers_are_one_request(): void
    {
        [$s] = $this->page([self::numbers(['Now'], 'fresh', '2026-11-29 10:07')], ['load']);
        $this->assertSame(['Updated 2026-11-29 10:07', 1, []], [$s['text'], $s['fetches'], $s['timers']]);
    }

    public function test_S_334_5_1_a_failed_update_keeps_the_numbers_and_offers_try_again(): void
    {
        $answers = [
            'the server says so'  => self::waiting(4, 'failed'),
            'a 504'               => ['status' => 504, 'raw' => '<html>'],
            'no network'          => ['reject' => true],
            'an unreadable 200'   => ['status' => 200, 'raw' => '<html>'],
            'an unreadable 202'   => ['status' => 202, 'raw' => '<html>'],
        ];
        foreach ($answers as $what => $answer) {
            [, $failed, $again, $done] = $this->page([
                self::numbers(['Old'], 'updating', '2026-11-29 10:00'), $answer,
                self::numbers(['Old'], 'updating', '2026-11-29 10:00', '300'), self::numbers(['New'], 'fresh', '2026-11-29 10:09'),
            ], ['load', 'timers', 'retry', 'timers']);
            $this->assertSame(['Old'], $failed['names'], $what);
            $this->assertSame('Could not update. Numbers as of 2026-11-29 10:00.', $failed['text'], $what);
            $this->assertTrue($failed['tryAgain'], $what);
            $this->assertSame(['', [], []], [$failed['loadError'], $failed['timers'], $failed['rowSets']], $what);
            $this->assertSame('Updating... numbers as of 2026-11-29 10:00', $again['text'], $what);
            $this->assertStringNotContainsString('refresh', $again['lastUrl'], $what);
            $this->assertStringNotContainsString('since', $again['lastUrl'], $what);
            $this->assertNotContains(0, $again['rowSets'], $what);
            $this->assertStringContainsString('since=300', $done['lastUrl'], $what);
            $this->assertSame('Updated 2026-11-29 10:09', $done['text'], $what);
        }
    }

    public function test_S_334_5_1_an_update_without_progress_fails_after_five_minutes_and_progress_starts_the_time_again(): void
    {
        $polls = 5 * 60 * 1000 / self::POLL;
        $answers = [self::numbers(['Old'], 'updating', '2026-11-29 10:00')];
        for ($i = 0; $i < $polls - 2; $i++) $answers[] = self::waiting(4);
        $answers[] = self::waiting(5);   // progress just in time, at 295 s
        for ($i = 0; $i < $polls - 1; $i++) $answers[] = self::waiting(5);
        $answers[] = self::numbers(['Too late'], 'fresh', '2026-11-29 10:20');   // at 595 s nothing new starts
        $out = $this->page($answers, array_merge(['load'], array_fill(0, count($answers), 'timers')));

        $before = $out[2 * $polls - 2];
        $this->assertSame(['Updating... numbers as of 2026-11-29 10:00', 2 * $polls - 1], [$before['text'], $before['fetches']]);
        $last = end($out);
        $this->assertSame('Could not update. Numbers as of 2026-11-29 10:00.', $last['text']);
        $this->assertSame([['Old'], [], count($answers) - 1], [$last['names'], $last['timers'], $last['fetches']]);
    }

    public function test_S_334_5_1_a_reload_or_refresh_of_the_same_range_that_fails_keeps_its_numbers(): void
    {
        foreach (['load', 'refresh'] as $step) {
            [, $s] = $this->page([self::numbers(['Now'], 'fresh', '2026-11-29 10:07'), ['status' => 500, 'body' => []]], ['load', $step]);
            $this->assertSame(['Now'], $s['names'], $step);
            $this->assertSame('Could not update. Numbers as of 2026-11-29 10:07.', $s['text'], $step);
            $this->assertSame(['', false, true], [$s['loadError'], $s['loading'], $s['tryAgain']], $step);
        }
        // Another range's numbers never stay.
        [, , $s] = $this->page([self::numbers(['Now'], 'fresh', '2026-11-29 10:07'), ['status' => 500, 'body' => []]], ['load', 'range:2026-10-01:2026-10-02', 'load']);
        $this->assertSame([[], 'HTTP 500', ''], [$s['names'], $s['loadError'], $s['text']]);
    }

    public function test_S_334_5_1_a_day_without_numbers_shows_calculating_and_no_status_line(): void
    {
        $calculating = ['status' => 202, 'body' => ['status' => 'calculating', 'ready' => 4, 'total' => 10]];
        [$first, $updating, $done] = $this->page([
            $calculating,
            self::numbers(['Old'], 'updating', '2026-11-29 10:00'),
            self::numbers(['New'], 'fresh', '2026-11-29 10:03'),
        ], ['load', 'timers', 'timers']);
        $this->assertSame([true, [], '', [3000]], [$first['calculating'], $first['names'], $first['text'], $first['timers']]);
        $this->assertSame([false, ['Old'], 'Updating... numbers as of 2026-11-29 10:00'], [$updating['calculating'], $updating['names'], $updating['text']]);
        $this->assertSame('Updated 2026-11-29 10:03', $done['text']);

        // While complete numbers are on the screen, a lost day doesn't empty the table: they stay until the new ones.
        [, $lost, $done] = $this->page([
            self::numbers(['Old'], 'updating', '2026-11-29 10:00'), $calculating, self::numbers(['New'], 'fresh', '2026-11-29 10:03'),
        ], ['load', 'timers', 'timers']);
        $this->assertSame([false, ['Old'], 'Updating... numbers as of 2026-11-29 10:00'], [$lost['calculating'], $lost['names'], $lost['text']]);
        $this->assertSame(['New'], $done['names']);
    }

    public function test_S_334_5_1_the_answer_of_an_old_range_never_replaces_the_newest_range(): void
    {
        $old = self::numbers(['Old range'], 'fresh', '2026-11-29 10:01');
        $new = self::numbers(['New range'], 'fresh', '2026-11-29 10:02');

        // Two loads: the first one's answer comes last.
        $out = $this->page([$old + ['hold' => 'a'], $new], ['start', 'range:2026-11-01:2026-11-02', 'load', 'release:a']);
        $last = end($out);
        $this->assertSame([['New range'], 'Updated 2026-11-29 10:02'], [$last['names'], $last['text']]);
        $this->assertFalse($last['loading']);

        // The range changes while the page waits for the old range's update: its answer comes last, or fails.
        foreach (['numbers' => $old, 'an error' => ['status' => 500, 'body' => []], 'still updating' => self::waiting(4)] as $what => $late) {
            $out = $this->page([
                self::numbers(['Old range'], 'updating', '2026-11-29 10:00'), $late + ['hold' => 'a'], $new,
            ], ['load', 'timers', 'range:2026-11-01:2026-11-02', 'load', 'release:a', 'timers']);
            $last = end($out);
            $this->assertSame([['New range'], 'Updated 2026-11-29 10:02', [], 3], [$last['names'], $last['text'], $last['timers'], $last['fetches']], $what);
        }

        // While the new range loads, the old range's status isn't shown with its dates.
        $out = $this->page([$old, $new + ['hold' => 'a']], ['load', 'range:2026-11-01:2026-11-02', 'start']);
        $this->assertSame('', end($out)['text']);
    }

    public function test_S_334_5_1_the_page_stops_when_left_and_goes_on_when_it_comes_back(): void
    {
        $updating = self::numbers(['Old'], 'updating', '2026-11-29 10:00');
        [, $left, $idle, $back] = $this->page([$updating, self::numbers(['New'], 'fresh', '2026-11-29 10:05')], ['init', 'leave', 'timers', 'return']);
        $this->assertSame([[], 1], [$left['timers'], $left['fetches']]);
        $this->assertSame(1, $idle['fetches']);
        $this->assertSame([['New'], 2], [$back['names'], $back['fetches']]);

        // An answer that arrives after leaving changes nothing.
        $out = $this->page([$updating, self::numbers(['New'], 'fresh', '2026-11-29 10:05') + ['hold' => 'a']], ['init', 'timers', 'leave', 'release:a']);
        $this->assertSame([['Old'], []], [end($out)['names'], end($out)['timers']]);
    }

    public function test_S_334_5_1_a_hidden_tab_asks_for_nothing(): void
    {
        $answers = [self::numbers(['Old'], 'updating', '2026-11-29 10:00'), self::numbers(['New'], 'fresh', '2026-11-29 10:05')];
        $steps = array_merge(['load', 'hide'], array_fill(0, 70, 'timers'), ['show', 'timers']);
        $out = $this->page($answers, $steps);
        $hidden = $out[count($out) - 3];
        $this->assertSame([1, [self::POLL], 'Updating... numbers as of 2026-11-29 10:00'], [$hidden['fetches'], $hidden['timers'], $hidden['text']]);
        $this->assertSame([['New'], 2], [end($out)['names'], end($out)['fetches']]);
    }

    public function test_S_334_5_1_the_rows_are_not_replaced_under_an_open_edit_window(): void
    {
        $answers = [self::numbers(['Old'], 'updating', '2026-11-29 10:00'), self::numbers(['New'], 'fresh', '2026-11-29 10:05')];
        $out = $this->page($answers, ['load', 'note', 'timers', 'note-close', 'timers']);
        $this->assertSame([['Old'], 1, [self::POLL]], [$out[2]['names'], $out[2]['fetches'], $out[2]['timers']]);
        $this->assertSame([['New'], 2], [$out[4]['names'], $out[4]['fetches']]);

        // Opened while the answer was on its way: the page asks again after it is closed.
        $answers = [$answers[0], $answers[1] + ['hold' => 'a'], self::numbers(['Newest'], 'fresh', '2026-11-29 10:06')];
        $out = $this->page($answers, ['load', 'timers', 'edit', 'release:a', 'close', 'timers']);
        $this->assertSame([['Old'], [self::POLL]], [$out[3]['names'], $out[3]['timers']]);
        $this->assertSame([['Newest'], 3], [end($out)['names'], end($out)['fetches']]);
    }

    public function test_S_334_5_2_closing_the_edit_window_asks_for_something_only_after_a_save(): void
    {
        $now = self::numbers(['Now'], 'fresh', '2026-11-29 10:07');
        $ok = ['status' => 200, 'body' => ['ok' => true]];

        $out = $this->page([$now], ['load', 'edit', 'close']);
        $this->assertSame([1, 0, false, []], [end($out)['fetches'], end($out)['posts'], end($out)['editOpen'], end($out)['rowSets']]);

        // A refused save (422) is not a save.
        $out = $this->page([$now, ['status' => 422, 'body' => ['message' => 'no']]], ['load', 'edit', 'save', 'close']);
        $this->assertSame([1, 1], [end($out)['fetches'], end($out)['posts']]);

        // After one or more saves: one normal request.
        $out = $this->page([$now, $ok, $ok, self::numbers(['Saved'], 'fresh', '2026-11-29 10:07')], ['load', 'edit', 'save', 'save', 'close']);
        $this->assertSame([2, 2, ['Saved']], [end($out)['fetches'], end($out)['posts'], end($out)['names']]);
        $this->assertStringNotContainsString('refresh', end($out)['lastUrl']);
        // The next window starts without a save.
        $out = $this->page([$now, $ok, $now], ['load', 'edit', 'save', 'close', 'edit', 'close']);
        $this->assertSame(2, end($out)['fetches']);

        // An answer that doesn't say whether it was saved counts as a save.
        foreach ([['status' => 500, 'raw' => '<html>'], ['reject' => true], ['status' => 200, 'raw' => '<html>']] as $unclear) {
            $out = $this->page([$now, $unclear, $now], ['load', 'edit', 'save', 'close']);
            $this->assertSame(2, end($out)['fetches']);
        }
        // Closed while the save was on its way: the numbers load soon after it is done (S-334.5.8).
        $out = $this->page([$now, $ok + ['hold' => 'a'], self::numbers(['Saved'], 'fresh', '2026-11-29 10:07')], ['load', 'edit', 'start-save', 'close', 'release:a', 'pass:1']);
        $this->assertSame([1, 1], [$out[3]['fetches'], $out[4]['fetches']]);
        $this->assertSame([2, ['Saved']], [end($out)['fetches'], end($out)['names']]);
    }

    public function test_S_334_5_2_both_ways_of_closing_the_window_are_the_same_on_both_pages(): void
    {
        foreach (['owner/private', 'item/index'] as $view) {
            $source = file_get_contents(resource_path("views/$view.blade.php"));
            $this->assertStringContainsString('<div class="ow-modal-backdrop" @click.self="closeEditModal()">', $source, $view);
            $this->assertStringNotContainsString('edit.open = false">', $source, $view);
            $close = substr($source, strpos($source, 'async closeEditModal(){'), 400);
            $close = substr($close, 0, strpos($close, "\n      },"));
            $this->assertStringNotContainsString('load(true)', $close, $view);
            $this->assertStringContainsString('e.saved = e.open;', $source, $view);
            $this->assertStringContainsString('await this.load(true);', $source, "$view: the Refresh button still forces");
        }
    }

    public function test_S_334_5_2_refresh_sends_refresh_once_and_shows_the_old_numbers_until_the_new_ones_are_ready(): void
    {
        $now = self::numbers(['Now'], 'fresh', '2026-11-29 10:07');
        [, $s, $done] = $this->page([
            $now,
            self::numbers(['Now'], 'updating', '2026-11-29 10:07', '100', ['_cache' => 'refresh']),
            self::numbers(['New'], 'fresh', '2026-11-29 10:09'),
        ], ['load', 'refresh', 'timers']);
        $this->assertStringContainsString('refresh=1', $s['urls'][1]);
        $this->assertSame([['Now'], 'Updating... numbers as of 2026-11-29 10:07', ''], [$s['names'], $s['text'], $s['saveMsg']], 'it doesn\'t say that they are refreshed');
        $this->assertNotContains(0, $s['rowSets']);
        $this->assertStringNotContainsString('refresh', $done['lastUrl']);
        $this->assertSame([['New'], 'Updated 2026-11-29 10:09'], [$done['names'], $done['text']]);
    }

    public function test_S_334_5_6_a_snapshot_is_saved_only_from_fresh_rows_of_the_selected_range(): void
    {
        $fresh = self::numbers(['Now'], 'fresh', '2026-11-29 10:07', '500');
        $fresh['body']['update']['snapshot'] = ['id' => 'id-1', 'until' => '10:17', 'seconds' => 600];
        $ok = ['status' => 200, 'body' => ['ok' => true, 'id' => 1, 'view_url' => '/x']];

        $out = $this->page([$fresh, $ok], ['load', 'snapshot']);
        $this->assertSame(['', 1], [$out[0]['snapshotWhy'], $out[1]['posts']]);
        $sent = $out[1]['postBodies'][0];
        $this->assertSame('id-1', $sent['snapshot'], 'the server\'s record says how new its numbers are');
        $this->assertSame($fresh['body']['rows'], $sent['payload']['rows']);

        $notFresh = 'Snapshot: only when the update is complete.';
        $newer = 'Snapshot: some of these numbers changed outside their update. Press Load again first.';
        $cases = [
            'before the first load' => [[], [], 'Snapshot: the numbers are still loading.'],
            'updating'   => [[self::numbers(['Old'], 'updating', '2026-11-29 10:00')], ['load'], $notFresh],
            'newer'      => [[self::numbers(['Old'], 'updating', '2026-11-29 10:00'), self::numbers(['N'], 'newer', '2026-11-29 10:00')], ['load', 'timers'], $newer],
            'failed'     => [[self::numbers(['Old'], 'failed', '2026-11-29 10:00')], ['load'], $notFresh],
            'a failed reload' => [[$fresh, ['status' => 500, 'body' => []]], ['load', 'load'], $notFresh],
            'an old server'   => [[['status' => 200, 'body' => ['rows' => []]]], ['load'], $notFresh],
            'calculating'     => [[['status' => 202, 'body' => ['status' => 'calculating', 'ready' => 1, 'total' => 2]]], ['load'], 'Snapshot: the numbers are still loading.'],
            'loading'         => [[$fresh, $fresh + ['hold' => 'a']], ['load', 'start'], 'Snapshot: the numbers are still loading.'],
            'another range chosen' => [[$fresh], ['load', 'range:2026-11-01:2026-11-02'], 'Snapshot: the rows are not of the selected dates.'],
            'a load error'    => [[['status' => 500, 'body' => []]], ['load'], 'Snapshot: there are no numbers to save.'],
        ];
        foreach ($cases as $what => [$answers, $steps, $why]) {
            $out = $this->page($answers, array_merge($steps ?: ['hide'], ['snapshot']));
            $this->assertSame([$why, 0], [end($out)['snapshotWhy'], end($out)['posts']], $what);
        }
    }

    public function test_S_334_5_6_the_button_is_disabled_and_says_why_on_both_pages(): void
    {
        foreach (['owner/private', 'item/index'] as $view) {
            $source = file_get_contents(resource_path("views/$view.blade.php"));
            $this->assertStringContainsString(':disabled="savingSnapshot || snapshotWhy() !== \'\'"', $source, $view);
            $this->assertStringContainsString('aria-describedby="snapshotWhy"', $source, $view);
            $this->assertSame(1, preg_match('/<span id="snapshotWhy"[^>]*x-text="snapshotWhy\(\)"/', $source), "$view: the reason is on the screen, not only in a tooltip");
        }
    }

    public function test_S_334_5_3_the_status_line_is_english_and_announced_politely(): void
    {
        $html = $this->html();
        $this->assertSame(1, preg_match('/<div id="summaryStatus"[^>]*>.*?<\/div>/s', $html, $m));
        $line = $m[0];
        $this->assertStringContainsString('role="status"', $line);
        $this->assertStringContainsString('aria-live="polite"', $line);
        $this->assertStringContainsString('min-height', $line, 'it keeps its height, so the table never moves');
        $this->assertStringNotContainsString('x-if', $line, 'it is always in the page, so a change of its text is announced');
        $this->assertStringContainsString('x-text="updText()"', $line);
        $this->assertStringContainsString('Try again', $line);
        $this->assertStringContainsString('@click="retryLoad()"', $line);
        $script = substr($html, strpos($html, 'updText(){'), 1700);
        foreach (['Updating... numbers as of ', 'Could not update.', 'Updated ', '. Newer changes came afterwards.', '. They may have changed since.'] as $text) {
            $this->assertStringContainsString($text, $script);
        }
    }

    public function test_S_334_5_4_every_page_that_asks_for_the_numbers_handles_a_202(): void
    {
        // /owner/private and /item have one shared script for it, so they can't differ. /item/photo has its own.
        $asks = [];
        foreach (\Illuminate\Support\Facades\File::allFiles(resource_path('views')) as $file) {
            $n = substr_count($file->getContents(), "route('owner.private.item-summary')");
            if ($n > 0) $asks[str_replace('\\', '/', $file->getRelativePathname())] = $n;
        }
        ksort($asks);
        $this->assertSame(['item/photo.blade.php' => 1, 'owner/_summary_load_js.blade.php' => 2], $asks);
        foreach (['owner/private', 'item/index'] as $view) {
            $source = file_get_contents(resource_path("views/$view.blade.php"));
            $this->assertSame(1, substr_count($source, "@include('owner._summary_load_js', ["), $view);
            $this->assertSame(1, substr_count($source, 'this.loadNumbers('), $view);
        }
        $this->assertStringContainsString("?async=1&saved=1&start_date='", file_get_contents(resource_path('views/item/photo.blade.php')));
    }
}
