<?php

namespace Tests\Feature\Item;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

/**
 * Spec 334, S-334.5.5: /item always says how new its numbers are, and /item/photo says when its list may be old. Their
 * own code runs in node (tests/js/private-load.cjs) on real renders. Neither asks for an update by itself.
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
        return ['status' => 200, 'body' => [
            'rows' => [['page_name' => $name, 'page_key' => $name, 'item_name' => '1 x Lamp', 'orders' => 1]], 'is_single_date' => false, 'range_days' => 30, '_cache' => 'hit',
            'update' => ['state' => $state, 'as_of' => $state === 'fresh' ? null : $time, 'updated_at' => $time, 'since' => '7', 'ready' => 1, 'total' => 2],
        ]] + $more;
    }

    public function test_S_334_5_5_item_says_how_new_its_numbers_are_on_every_load(): void
    {
        $html = $this->html('/item');
        $states = [
            'fresh'    => 'Updated 2026-11-29 10:00',
            'updating' => 'Updating... numbers as of 2026-11-29 10:00. Load again in a minute for the new ones.',
            'newer'    => 'Numbers as of 2026-11-29 10:00. Newer changes: press Refresh.',
            'failed'   => 'Could not update. Numbers as of 2026-11-29 10:00.',
        ];
        foreach ($states as $state => $text) {
            foreach (['load', 'refresh'] as $step) {
                $out = $this->run_($html, ['answers' => [self::numbers('A', $state, '2026-11-29 10:00')], 'steps' => [$step, 'hide']]);
                foreach ($out as $s) $this->assertSame([$text, ['A'], 1, $state === 'failed'], [$s['text'], $s['names'], $s['fetches'], $s['tryAgain']], "$state, $step");
                $this->assertStringContainsString('saved=1', $out[0]['lastUrl']);
                $this->assertStringNotContainsString('async', $out[0]['lastUrl']);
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
        foreach (['role="status"', 'aria-live="polite"', 'min-height', 'x-text="updText()"', 'Try again'] as $part) $this->assertStringContainsString($part, $m[0]);
    }

    public function test_S_334_5_6_item_saves_a_snapshot_only_from_fresh_rows_of_the_selected_range(): void
    {
        $html = $this->html('/item');
        $fresh = self::numbers('A', 'fresh', '2026-11-29 10:00');
        $ok = ['status' => 200, 'body' => ['ok' => true, 'id' => 1, 'view_url' => '/x']];
        $out = $this->run_($html, ['only' => null, 'answers' => [], 'steps' => ['snapshot']]);
        $this->assertSame(['Save Snapshot: the numbers are still loading.', 0], [$out[0]['snapshotWhy'], $out[0]['posts']]);

        foreach ([
            '' => [[$fresh], ['load']],
            'Save Snapshot works only when the line says "Updated".' => [[self::numbers('A', 'updating', '2026-11-29 10:00')], ['load']],
            'Save Snapshot: the rows are not of the selected dates.' => [[$fresh], ['load', 'range:2026-11-01:2026-11-02']],
            'Save Snapshot: there are no numbers to save.' => [[$fresh, ['reject' => true]], ['load', 'range:2026-11-01:2026-11-02', 'load']],
            'Save Snapshot: the numbers are still loading.' => [[$fresh, $fresh + ['hold' => 'a']], ['load', 'start']],
        ] as $why => [$answers, $steps]) {
            $out = $this->run_($html, ['answers' => $answers, 'steps' => $steps]);
            $this->assertSame($why, end($out)['snapshotWhy']);
        }
        $out = $this->run_($html, ['only' => '/owner/private/', 'answers' => [$fresh, $ok], 'steps' => ['load', 'snapshot']]);
        $this->assertSame(['state' => 'fresh', 'since' => '7'], $out[1]['postBodies'][0]['update']);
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
        }
    }
}
