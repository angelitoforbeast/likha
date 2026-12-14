<?php

namespace Tests\Feature\SiteIdentity;

use App\Support\OrgChart\BoxMissing;
use App\Support\OrgChart\ChartRefused;
use App\Support\OrgChart\OrgChart;
use Tests\TestCase;

/**
 * Spec 379 D.1: the rules ported from the bot's OrgChart (max 500 boxes, title 1-80 with no line breaks, one person per
 * box, no cycles, a person in at most one box) and its refusal texts, on the pure chart.
 */
class ChartRulesTest extends TestCase
{
    private function refused(callable $f): string
    {
        try {
            $f();
        } catch (ChartRefused $e) {
            return $e->getMessage();
        }
        $this->fail('not refused');
    }

    public function test_D_1_the_refusal_texts_are_the_bots(): void
    {
        $this->assertSame('Write a title of 1 to 80 characters, with no line breaks or control characters.', OrgChart::TITLE);
        $this->assertSame('The chart can hold at most 500 boxes.', OrgChart::FULL);
        $this->assertSame('Choose a box that is still in the chart.', OrgChart::NO_PARENT);
        $this->assertSame("A box can't go under itself or under a box below it.", OrgChart::CYCLE);
        $this->assertSame('Remove or move the boxes under it first.', OrgChart::HAS_CHILDREN);
        $this->assertSame('This box already has someone. Take them out first.', OrgChart::TAKEN);
        $this->assertSame('This person is in no box yet. Put them in a box instead.', OrgChart::NOT_IN_A_BOX);
    }

    public function test_D_1_titles(): void
    {
        $c = OrgChart::empty();
        $this->assertSame('Ñiño Head', $c->addBox("  Ñiño Head  ", null, str_repeat('a', 32))->boxes()[0]['title']);
        $this->assertSame(80, mb_strlen($c->addBox(str_repeat('ñ', 80), null, str_repeat('a', 32))->boxes()[0]['title']));
        foreach (['', '   ', str_repeat('x', 81), "a\nb", "a\tb", 12] as $bad) {
            $this->assertSame(OrgChart::TITLE, $this->refused(fn () => $c->addBox($bad, null, str_repeat('a', 32))));
        }
    }

    public function test_D_1_one_person_per_box_and_a_person_in_one_box(): void
    {
        $c = OrgChart::empty()->addBox('A', null, str_repeat('1', 32));
        $a = $c->lastAdded();
        $c = $c->addBox('B', null, str_repeat('2', 32));
        $b = $c->lastAdded();
        $c = $c->put($a, 7, 'Mara');
        $this->assertSame(OrgChart::TAKEN, $this->refused(fn () => $c->put($a, 8, 'Nina')));
        $this->assertSame('Mara is already in "A". Use Move instead.', $this->refused(fn () => $c->put($b, 7, 'Mara')));
        $moved = $c->move(7, $b);
        $this->assertSame([null, 7], array_column($moved->boxes(), 'user_id'));
        $this->assertSame(OrgChart::NOT_IN_A_BOX, $this->refused(fn () => $c->move(9, $b)));
        $this->expectException(BoxMissing::class);
        $c->put('ffffffffffff', 9, 'X');
    }

    public function test_D_1_no_cycles_and_at_most_500_boxes(): void
    {
        $c = OrgChart::empty()->addBox('A', null, str_repeat('1', 32));
        $a = $c->lastAdded();
        $c = $c->addBox('B', $a, str_repeat('2', 32));
        $b = $c->lastAdded();
        $this->assertSame(OrgChart::CYCLE, $this->refused(fn () => $c->reparent($a, $b)));
        $this->assertSame(OrgChart::CYCLE, $this->refused(fn () => $c->reparent($a, $a)));
        $this->assertSame(OrgChart::NO_PARENT, $this->refused(fn () => $c->addBox('C', 'eeeeeeeeeeee', str_repeat('3', 32))));

        $boxes = [];
        for ($n = 1; $n <= 500; $n++) $boxes[] = ['id' => sprintf('%012x', $n), 'title' => "B{$n}", 'parent_id' => null, 'user_id' => null];
        $full = OrgChart::parse(['v' => 1, 'boxes' => $boxes]);
        $this->assertSame(OrgChart::FULL, $this->refused(fn () => $full->addBox('501', null, str_repeat('4', 32))));
        $boxes[] = ['id' => sprintf('%012x', 501), 'title' => 'B501', 'parent_id' => null, 'user_id' => null];
        $this->assertSame(OrgChart::FULL, $this->refused(fn () => OrgChart::parse(['v' => 1, 'boxes' => $boxes])));
    }

    public function test_D_7_adds_keep_the_last_200_keys(): void
    {
        $c = OrgChart::empty();
        for ($n = 0; $n < 201; $n++) {
            $c = $c->addBox("B{$n}", null, sprintf('%032x', $n));
            if ($n % 2 === 0) $c = $c->remove($c->lastAdded());
        }
        $adds = $c->toArray()['adds'];
        $this->assertCount(200, $adds);
        $this->assertSame(sprintf('%032x', 1), $adds[0]);
        $this->assertCount(100, $c->boxes());
    }

    public function test_D_8_a_stored_chart_that_cant_be_parsed_is_null(): void
    {
        foreach (['not json', '{"v":2,"boxes":[]}', '{"v":1,"boxes":[{"id":"zz"}]}', '{"v":1,"boxes":{"a":1}}',
            '{"v":1,"boxes":[{"id":"aaaaaaaaaaaa","title":"A","parent_id":"bbbbbbbbbbbb","user_id":null}]}'] as $raw) {
            $this->assertNull(OrgChart::fromStored($raw), $raw);
        }
        $this->assertSame([], OrgChart::fromStored(null)->boxes());
    }
}
