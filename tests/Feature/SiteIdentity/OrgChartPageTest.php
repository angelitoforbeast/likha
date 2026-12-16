<?php

namespace Tests\Feature\SiteIdentity;

use Illuminate\Support\Facades\DB;

/**
 * Spec 379 S-379.D on the site page /org-chart (D.1, D.3, D.5, D.6, D.8).
 */
class OrgChartPageTest extends SiteIdentityTestCase
{
    /** The page's script on a 409: the conflict note, the sentence, and a return before `chart = j.chart`. */
    public const STALE_RETURNS = '/if \(r\.status === 409\) \{\s*\/\/[^\n]*\n\s*\$\(\'oc-conflict\'\)\.hidden = false;\s*showError\(j\.message \|\| STALE\);\s*return;\s*\}(?:(?!chart = j\.chart).)*chart = j\.chart;/s';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
    }

    private function chart(): array
    {
        return json_decode((string) DB::table('app_settings')->where('key', 'company.likha.org_chart')->value('value'), true) ?? ['boxes' => []];
    }

    private function version(): int
    {
        return (int) DB::table('app_settings')->where('key', 'company.likha.org_chart_version')->value('value');
    }

    public function test_D_1_add_rename_move_fill_empty_and_remove_on_the_page(): void
    {
        $ceo = $this->person('likha', 'CEO', name: 'Rosa Cruz');
        $m = $this->person('likha', 'Marketing', name: 'Mara Lim');
        $this->actingAs($ceo);
        $this->get('/org-chart')->assertOk()->assertSee('Org Chart')->assertSee('Add box');

        $this->postJson('/org-chart/boxes', ['title' => 'CEO', 'parent_id' => null, 'add_key' => str_repeat('1', 32), 'version' => 0])->assertOk();
        $this->postJson('/org-chart/boxes', ['title' => 'Sales', 'parent_id' => null, 'add_key' => str_repeat('2', 32), 'version' => 1])->assertOk();
        [$top, $sales] = array_column($this->chart()['boxes'], 'id');
        $this->patchJson("/org-chart/boxes/{$sales}", ['title' => 'Sales Team', 'version' => 2])->assertOk();
        $this->patchJson("/org-chart/boxes/{$sales}", ['parent_id' => $top, 'version' => 3])->assertOk();
        $this->patchJson("/org-chart/boxes/{$sales}", ['user_id' => $m->id, 'version' => 4])->assertOk();
        $this->postJson('/org-chart/boxes', ['title' => 'Ads', 'parent_id' => $top, 'add_key' => str_repeat('3', 32), 'version' => 5])->assertOk();
        $ads = $this->chart()['boxes'][2]['id'];
        $this->postJson('/org-chart/moves', ['user_id' => $m->id, 'box_id' => $ads, 'version' => 6])->assertOk();
        $this->patchJson("/org-chart/boxes/{$ads}", ['user_id' => null, 'version' => 7])->assertOk();
        $this->deleteJson("/org-chart/boxes/{$ads}", ['version' => 8])->assertOk();

        $this->assertSame([
            ['id' => $top, 'title' => 'CEO', 'parent_id' => null, 'user_id' => null],
            ['id' => $sales, 'title' => 'Sales Team', 'parent_id' => $top, 'user_id' => null],
        ], $this->chart()['boxes']);
        $this->assertSame(9, $this->version());
        $html = $this->get('/org-chart')->assertOk()->getContent();
        $this->assertStringContainsString('Sales Team', $html);
        $this->assertStringContainsString('Mara Lim', $html, 'the picker lists the company\'s people');

        // The same rules as the API: a cycle is refused with the bot's text.
        $r = $this->patchJson("/org-chart/boxes/{$top}", ['parent_id' => $sales, 'version' => 9])->assertStatus(422);
        $this->assertSame("A box can't go under itself or under a box below it.", $r->json('message'));
    }

    public function test_D_3_the_page_never_shows_or_changes_the_other_companys_chart(): void
    {
        $l = $this->person('likha', 'CEO');
        $i = $this->person('incepxion', 'CEO', name: 'Ivan');
        $this->person('incepxion', 'Marketing', name: 'Theirs Person');
        $this->actingAs($l)->postJson('/org-chart/boxes', ['title' => 'Likha only', 'parent_id' => null, 'add_key' => str_repeat('4', 32), 'version' => 0])->assertOk();
        $box = $this->chart()['boxes'][0]['id'];

        $this->actingAs($l)->get('/org-chart')->assertOk()->assertDontSee('Theirs Person');
        $this->actingAs($i)->get('/org-chart')->assertOk()->assertDontSee('Likha only');
        $this->actingAs($i)->patchJson("/org-chart/boxes/{$box}", ['title' => 'Taken', 'version' => 0])->assertNotFound(); // its own version: past the stale check
        $this->actingAs($i)->deleteJson("/org-chart/boxes/{$box}", ['version' => 0])->assertNotFound();
        $this->assertSame('Likha only', $this->chart()['boxes'][0]['title']);
    }

    public function test_D_5_a_deactivated_person_shows_vacant_left_and_the_box_takes_someone_new(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $gone = $this->person('likha', 'Marketing', name: 'Gone Person', status: 'Inactive');
        $new = $this->person('likha', 'Marketing', name: 'New Person');
        DB::table('app_settings')->insert(['key' => 'company.likha.org_chart', 'value' => json_encode(['v' => 1, 'boxes' => [
            ['id' => 'aaaaaaaaaaaa', 'title' => 'Sales', 'parent_id' => null, 'user_id' => $gone->id]], 'adds' => []]), 'created_at' => now(), 'updated_at' => now()]);

        $html = $this->actingAs($ceo)->get('/org-chart')->assertOk()->getContent();
        $this->assertStringContainsString('Vacant (left)', $html); // spec 413: the canvas box's words
        $this->assertStringNotContainsString('Gone Person', $html);
        $this->patchJson('/org-chart/boxes/aaaaaaaaaaaa', ['user_id' => $new->id, 'version' => 0])->assertOk();
        $this->assertSame($new->id, $this->chart()['boxes'][0]['user_id']);
    }

    public function test_D_6_a_stale_save_answers_409_and_the_page_says_reload_and_keeps_the_edit(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $this->actingAs($ceo)->postJson('/org-chart/boxes', ['title' => 'One', 'parent_id' => null, 'add_key' => str_repeat('5', 32), 'version' => 0])->assertOk();
        $box = $this->chart()['boxes'][0]['id'];
        $this->patchJson("/org-chart/boxes/{$box}", ['title' => 'Newer', 'version' => 1])->assertOk();

        $r = $this->patchJson("/org-chart/boxes/{$box}", ['title' => 'Older edit', 'version' => 1])->assertStatus(409);
        $this->assertSame('stale_chart', $r->json('error'));
        $this->assertSame('Newer', $this->chart()['boxes'][0]['title']);
        $html = $this->get('/org-chart')->getContent();
        $this->assertStringContainsString('Someone else changed the chart. Reload.', $html);
        // On a 409 the page shows the conflict note and returns before it replaces the chart or clears a form (spec 413 canvas).
        $this->assertMatchesRegularExpression(self::STALE_RETURNS, $html);
    }

    public function test_D_8_an_unreadable_chart_is_said_on_the_page_with_no_500(): void
    {
        $ceo = $this->person('likha', 'CEO');
        DB::table('app_settings')->insert(['key' => 'company.likha.org_chart', 'value' => 'not json', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($ceo)->get('/org-chart')->assertOk()->assertSee("The chart can't be read.", false)->assertDontSee('Add box');
        $this->postJson('/org-chart/boxes', ['title' => 'X', 'parent_id' => null, 'add_key' => str_repeat('6', 32), 'version' => 0])
            ->assertStatus(422)->assertJson(['error' => 'chart_unreadable']);
    }

    public function test_the_page_is_for_ceo_and_admin_and_refuses_marketing(): void
    {
        $this->actingAs($this->person('likha', 'Admin'))->get('/org-chart')->assertOk();
        $m = $this->person('likha', 'Marketing');
        $this->actingAs($m)->get('/org-chart')->assertNotFound();
        $this->actingAs($m)->postJson('/org-chart/boxes', ['title' => 'X', 'parent_id' => null, 'add_key' => str_repeat('7', 32), 'version' => 0])->assertNotFound();
        $this->assertSame([], $this->chart()['boxes']);
    }
}
