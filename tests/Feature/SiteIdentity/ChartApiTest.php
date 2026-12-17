<?php

namespace Tests\Feature\SiteIdentity;

use App\Models\User;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\OrgChartStore;
use Illuminate\Support\Facades\DB;

/**
 * Spec 379 S-379.D through the identity API: the chart stored on the site, per company, under a version.
 */
class ChartApiTest extends SiteIdentityTestCase
{
    private int $keys = 0;

    private function version(User $actor): int
    {
        return (int) $this->api('GET', 'chart', null, $actor)->json('chart.version');
    }

    private function add(User $actor, string $title, ?string $parent = null, ?string $key = null): \Illuminate\Testing\TestResponse
    {
        return $this->api('POST', 'chart/boxes', ['title' => $title, 'parent_id' => $parent, 'add_key' => $key ?? md5('k' . (++$this->keys)),
            'version' => $this->version($actor)], $actor);
    }

    private function boxId(User $actor, string $title): string
    {
        foreach ($this->api('GET', 'chart', null, $actor)->json('chart.boxes') as $b) if ($b['title'] === $title) return $b['id'];
        $this->fail("no box {$title}");
    }

    public function test_D_2_get_chart_gives_the_boxes_with_site_user_ids_and_a_version(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $this->add($ceo, 'CEO')->assertOk();
        $box = $this->boxId($ceo, 'CEO');
        $this->api('PATCH', "chart/boxes/{$box}", ['user_id' => $ceo->id, 'version' => $this->version($ceo)], $ceo)->assertOk();
        $j = $this->api('GET', 'chart', null, $ceo)->assertOk()->json();
        $this->assertSame(['chart' => ['v' => 1, 'version' => 2, 'boxes' => [['id' => $box, 'title' => 'CEO', 'parent_id' => null, 'user_id' => $ceo->id]]]], $j);
        $this->assertSame((string) 2, DB::table('app_settings')->where('key', 'company.likha.org_chart_version')->value('value'));
        $stored = json_decode(DB::table('app_settings')->where('key', 'company.likha.org_chart')->value('value'), true);
        $this->assertSame(['v', 'boxes', 'adds'], array_keys($stored));
    }

    public function test_D_3_each_company_reads_and_writes_only_its_own_chart(): void
    {
        $l = $this->person('likha', 'CEO');
        $i = $this->person('incepxion', 'CEO');
        $this->add($l, 'Likha box')->assertOk();
        $this->assertSame([], $this->api('GET', 'chart', null, $i)->json('chart.boxes'));
        $box = $this->boxId($l, 'Likha box');
        $this->assertError($this->api('PATCH', "chart/boxes/{$box}", ['title' => 'Taken', 'version' => 0], $i), 404, 'box_missing');
        $this->assertError($this->api('DELETE', "chart/boxes/{$box}", ['version' => 0], $i), 404, 'box_missing');
        $this->assertSame('Likha box', $this->api('GET', 'chart', null, $l)->json('chart.boxes.0.title'));
        $this->assertNull(DB::table('app_settings')->where('key', 'company.incepxion.org_chart')->value('value'));
    }

    public function test_D_4_a_rule_break_is_422_with_the_bots_texts_and_nothing_is_stored(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $other = $this->person('incepxion', 'Marketing');
        $gone = $this->person('likha', 'Marketing', status: 'Inactive');
        $this->add($ceo, 'Top')->assertOk();
        $top = $this->boxId($ceo, 'Top');
        $this->add($ceo, 'Under', $top)->assertOk();
        $under = $this->boxId($ceo, 'Under');
        $v = $this->version($ceo);

        $cases = [
            [OrgChart::CYCLE, 'PATCH', "chart/boxes/{$top}", ['parent_id' => $under]],
            [OrgChart::TITLE, 'POST', 'chart/boxes', ['title' => str_repeat('x', 81), 'parent_id' => null, 'add_key' => str_repeat('a', 32)]],
            [OrgChart::TITLE, 'PATCH', "chart/boxes/{$top}", ['title' => "Two\nlines"]],
            [OrgChartStore::CHOOSE_A_PERSON, 'PATCH', "chart/boxes/{$top}", ['user_id' => $other->id]],
            [OrgChartStore::CHOOSE_A_PERSON, 'PATCH', "chart/boxes/{$top}", ['user_id' => $gone->id]],
        ];
        foreach ($cases as [$message, $method, $path, $body]) {
            $j = $this->assertError($this->api($method, $path, $body + ['version' => $v], $ceo), 422, 'chart_refused');
            $this->assertSame($message, $j['message']);
        }
        $this->assertSame($v, $this->version($ceo));

        // The 501st box.
        $boxes = [];
        for ($n = 0; $n < 500; $n++) $boxes[] = ['id' => sprintf('%012x', $n + 1), 'title' => "Box {$n}", 'parent_id' => null, 'user_id' => null];
        DB::table('app_settings')->where('key', 'company.likha.org_chart')->update(['value' => json_encode(['v' => 1, 'boxes' => $boxes, 'adds' => []])]);
        $j = $this->assertError($this->add($ceo, 'One too many'), 422, 'chart_refused');
        $this->assertSame(OrgChart::FULL, $j['message']);
        $this->assertCount(500, $this->api('GET', 'chart', null, $ceo)->json('chart.boxes'));
    }

    public function test_D_5_a_box_whose_person_was_deactivated_reads_and_is_filled_again(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $m = $this->person('likha', 'Marketing');
        $n = $this->person('likha', 'Marketing');
        $this->add($ceo, 'Sales')->assertOk();
        $box = $this->boxId($ceo, 'Sales');
        $this->api('PATCH', "chart/boxes/{$box}", ['user_id' => $m->id, 'version' => $this->version($ceo)], $ceo)->assertOk();
        $this->api('POST', "users/{$m->id}/deactivate", null, $ceo)->assertOk();

        $this->assertSame($m->id, $this->api('GET', 'chart', null, $ceo)->assertOk()->json('chart.boxes.0.user_id'));
        $this->assertFalse(OrgChartStore::seated('likha', $m->id));
        $this->assertSame($n->id, $this->api('PATCH', "chart/boxes/{$box}", ['user_id' => $n->id, 'version' => $this->version($ceo)], $ceo)->assertOk()->json('chart.boxes.0.user_id'));
    }

    public function test_D_6_a_stale_version_is_409_with_the_current_chart_and_no_overwrite(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $admin = $this->person('likha', 'Admin');
        $this->add($ceo, 'One')->assertOk();
        $box = $this->boxId($ceo, 'One');
        $seen = $this->version($admin);
        $this->api('PATCH', "chart/boxes/{$box}", ['title' => 'By the CEO', 'version' => $seen], $ceo)->assertOk();

        $j = $this->assertError($this->api('PATCH', "chart/boxes/{$box}", ['title' => 'By the Admin', 'version' => $seen], $admin), 409, 'stale_chart');
        $this->assertSame('Someone else changed the chart. Reload.', $j['message']);
        $this->assertSame(['v' => 1, 'version' => $seen + 1, 'boxes' => [['id' => $box, 'title' => 'By the CEO', 'parent_id' => null, 'user_id' => null]]], $j['chart']);
        $this->assertSame('By the CEO', $this->api('GET', 'chart', null, $ceo)->json('chart.boxes.0.title'));
    }

    public function test_D_7_the_same_add_twice_makes_one_box(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $key = str_repeat('b', 32);
        $first = $this->add($ceo, 'Once', key: $key)->assertOk()->json('chart');
        $again = $this->api('POST', 'chart/boxes', ['title' => 'Once', 'parent_id' => null, 'add_key' => $key, 'version' => $first['version']], $ceo)->assertOk()->json('chart');
        $this->assertCount(1, $again['boxes']);
        $this->assertSame($first, $again);
        $this->assertError($this->add($ceo, 'Bad key', key: 'not-a-key'), 422, 'chart_refused');
    }

    public function test_D_8_an_unreadable_stored_chart_is_said_on_the_api_with_no_500(): void
    {
        $ceo = $this->person('likha', 'CEO');
        DB::table('app_settings')->insert(['key' => 'company.likha.org_chart', 'value' => '{"v":1,"boxes":[{"id":"zz"}]}', 'created_at' => now(), 'updated_at' => now()]);
        $j = $this->assertError($this->api('GET', 'chart', null, $ceo), 422, 'chart_unreadable');
        $this->assertSame("The chart can't be read.", $j['message']);
        $this->assertError($this->api('POST', 'chart/boxes', ['title' => 'X', 'parent_id' => null, 'add_key' => str_repeat('c', 32), 'version' => 0], $ceo), 422, 'chart_unreadable');
        $this->assertSame('{"v":1,"boxes":[{"id":"zz"}]}', DB::table('app_settings')->where('key', 'company.likha.org_chart')->value('value'));
    }

    public function test_D_9_import_is_for_an_empty_chart_by_a_ceo_only_with_the_same_rules(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $admin = $this->person('likha', 'Admin');
        $m = $this->person('likha', 'Marketing');
        $other = $this->person('incepxion', 'Marketing');
        $chart = fn (array $boxes) => ['mode' => 'import', 'version' => 0, 'chart' => ['v' => 1, 'boxes' => $boxes, 'leavers' => [], 'adds' => [str_repeat('d', 32)]]];
        $good = [['id' => 'aaaaaaaaaaaa', 'title' => 'CEO', 'parent_id' => null, 'user_id' => $ceo->id],
            ['id' => 'bbbbbbbbbbbb', 'title' => 'Sales', 'parent_id' => 'aaaaaaaaaaaa', 'user_id' => $m->id]];

        $this->assertError($this->api('PUT', 'chart', $chart($good), $admin), 403, 'forbidden');
        $cycle = [['id' => 'aaaaaaaaaaaa', 'title' => 'A', 'parent_id' => 'bbbbbbbbbbbb', 'user_id' => null], ['id' => 'bbbbbbbbbbbb', 'title' => 'B', 'parent_id' => 'aaaaaaaaaaaa', 'user_id' => null]];
        $this->assertSame(OrgChart::CYCLE, $this->assertError($this->api('PUT', 'chart', $chart($cycle), $ceo), 422, 'chart_refused')['message']);
        $foreign = [['id' => 'aaaaaaaaaaaa', 'title' => 'A', 'parent_id' => null, 'user_id' => $other->id]];
        $this->assertSame(OrgChartStore::CHOOSE_A_PERSON, $this->assertError($this->api('PUT', 'chart', $chart($foreign), $ceo), 422, 'chart_refused')['message']);
        $long = [['id' => 'aaaaaaaaaaaa', 'title' => str_repeat('t', 81), 'parent_id' => null, 'user_id' => null]];
        $this->assertSame(OrgChart::TITLE, $this->assertError($this->api('PUT', 'chart', $chart($long), $ceo), 422, 'chart_refused')['message']);

        $j = $this->api('PUT', 'chart', $chart($good), $ceo)->assertOk()->json('chart');
        $this->assertSame(['v' => 1, 'version' => 1, 'boxes' => $good], $j);
        $stored = json_decode(DB::table('app_settings')->where('key', 'company.likha.org_chart')->value('value'), true);
        $this->assertSame([], $stored['adds']);
        $this->assertArrayNotHasKey('leavers', $stored);

        $again = $this->assertError($this->api('PUT', 'chart', ['version' => 1] + $chart($good), $ceo), 422, 'chart_refused');
        $this->assertSame(OrgChartStore::IMPORT_EMPTY, $again['message']);
    }

    public function test_writes_are_for_ceo_and_admin_and_reads_for_anyone_of_the_company(): void
    {
        $oic = $this->person('likha', 'Marketing - OIC');
        $m = $this->person('likha', 'Marketing');
        foreach ([$oic, $m] as $actor) {
            $this->api('GET', 'chart', null, $actor)->assertOk();
            $this->assertError($this->add($actor, 'No'), 403, 'forbidden');
        }
        $this->add($this->person('likha', 'Admin'), 'Yes')->assertOk();
    }

    public function test_remove_a_filled_box_or_one_with_boxes_under_it_is_refused(): void
    {
        $ceo = $this->person('likha', 'CEO', name: 'Rosa Cruz');
        $this->add($ceo, 'Top')->assertOk();
        $top = $this->boxId($ceo, 'Top');
        $this->add($ceo, 'Under', $top)->assertOk();
        // Spec 419: a box with boxes under it can go; they move up (here: not connected).
        $under = $this->boxId($ceo, 'Under');
        $this->api('DELETE', "chart/boxes/{$top}", ['version' => $this->version($ceo)], $ceo)->assertOk();
        $this->assertNull(collect($this->api('GET', 'chart', null, $ceo)->json('chart.boxes'))->firstWhere('id', $under)['parent_id']);
        $this->api('PATCH', "chart/boxes/{$under}", ['user_id' => $ceo->id, 'version' => $this->version($ceo)], $ceo)->assertOk();
        $this->assertSame('Take Rosa Cruz out of this box first.', $this->assertError($this->api('DELETE', "chart/boxes/{$under}", ['version' => $this->version($ceo)], $ceo), 422, 'chart_refused')['message']);
        $this->add($ceo, 'Other')->assertOk();
        $j = $this->assertError($this->api('PATCH', 'chart/boxes/' . $this->boxId($ceo, 'Other'), ['user_id' => $ceo->id, 'version' => $this->version($ceo)], $ceo), 422, 'chart_refused');
        $this->assertSame('Rosa Cruz is already in "Under". Use Move instead.', $j['message']);
    }
}
