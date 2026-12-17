<?php

namespace Tests\Feature\Org389;

/**
 * Spec 389 S-389.A: the levels and the role map, edited by the CEO (and the Owner) only.
 */
class LevelsTest extends Org389TestCase
{
    private function levels(\App\Models\User $actor, array $levels): \Illuminate\Testing\TestResponse
    {
        return $this->w($actor, 'PUT', 'chart', ['mode' => 'levels', 'levels' => $levels]);
    }

    private function roles(\App\Models\User $actor, array $roles): \Illuminate\Testing\TestResponse
    {
        return $this->w($actor, 'PUT', 'chart', ['mode' => 'roles', 'roles' => $roles]);
    }

    public function test_S_389_A_1_the_ceo_adds_renames_and_reorders_a_level_and_a_level_in_use_cant_be_removed(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $default = ['CEO', 'Manager', 'Team Leader', 'Marketing Staff'];
        $this->assertSame($default, array_column($this->api('GET', 'chart?org=1', null, $ceo)->assertOk()->json('org.levels'), 'name'));

        // Add "Supervisor" between Manager and Team Leader.
        $r = $this->levels($ceo, [['id' => 'ceo', 'name' => 'CEO'], ['id' => 'manager', 'name' => 'Manager'], ['name' => 'Supervisor'],
            ['id' => 'team-leader', 'name' => 'Team Leader'], ['id' => 'staff', 'name' => 'Marketing Staff']])->assertOk();
        $this->assertSame(['chart', 'org'], array_keys($r->json()));
        $levels = $r->json('org.levels');
        $this->assertSame(['CEO', 'Manager', 'Supervisor', 'Team Leader', 'Marketing Staff'], array_column($levels, 'name'));
        $sup = $levels[2]['id'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $sup);
        $this->assertSame('team-leader', $r->json('org.team_level'));

        // Rename it, then move it above Manager.
        $this->levels($ceo, [['id' => 'ceo', 'name' => 'CEO'], ['id' => 'manager', 'name' => 'Manager'], ['id' => $sup, 'name' => 'Senior Supervisor'],
            ['id' => 'team-leader', 'name' => 'Team Leader'], ['id' => 'staff', 'name' => 'Marketing Staff']])->assertOk();
        $r = $this->levels($ceo, [['id' => 'ceo', 'name' => 'CEO'], ['id' => $sup, 'name' => 'Senior Supervisor'], ['id' => 'manager', 'name' => 'Manager'],
            ['id' => 'team-leader', 'name' => 'Team Leader'], ['id' => 'staff', 'name' => 'Marketing Staff']])->assertOk();
        $this->assertSame(['CEO', 'Senior Supervisor', 'Manager', 'Team Leader', 'Marketing Staff'], array_column($r->json('org.levels'), 'name'));
        $this->assertSame([$sup, 'manager'], [$this->stored()['org']['levels'][1]['id'], $this->stored()['org']['levels'][2]['id']]);

        // A box on that level: removing the level is refused with a clear sentence, nothing saved.
        $box = $this->box($ceo, 'North');
        $this->level($ceo, $box, $sup)->assertOk();
        $v = $this->ver();
        $j = $this->refusal($this->levels($ceo, [['id' => 'ceo', 'name' => 'CEO'], ['id' => 'manager', 'name' => 'Manager'],
            ['id' => 'team-leader', 'name' => 'Team Leader'], ['id' => 'staff', 'name' => 'Marketing Staff']]), 422, 'chart_refused');
        $this->assertSame('"Senior Supervisor" is the level of 1 box. Give it another level first.', $j['message']);
        $this->assertSame($v, $this->ver());
        $this->assertCount(5, $this->stored()['org']['levels']);

        // A level a role maps to can't be removed either; an unused one can.
        $j = $this->refusal($this->levels($ceo, [['id' => 'ceo', 'name' => 'CEO'], ['id' => $sup, 'name' => 'Senior Supervisor'], ['id' => 'manager', 'name' => 'Manager'],
            ['id' => 'team-leader', 'name' => 'Team Leader']]), 422, 'chart_refused');
        $this->assertSame('"Marketing Staff" is the level of the role "Marketing Staff 1". Change the role\'s level first.', $j['message']);
        $this->levels($ceo, [['id' => 'ceo', 'name' => 'CEO'], ['id' => $sup, 'name' => 'Senior Supervisor'],
            ['id' => 'team-leader', 'name' => 'Team Leader'], ['id' => 'staff', 'name' => 'Marketing Staff']])->assertOk();

        // Bad lists.
        $four = [['id' => 'ceo', 'name' => 'CEO'], ['id' => $sup, 'name' => 'Senior Supervisor'], ['id' => 'team-leader', 'name' => 'Team Leader'], ['id' => 'staff', 'name' => 'Marketing Staff']];
        $bad = [
            [[['id' => 'ceo', 'name' => 'CEO']], \App\Support\OrgChart\OrgChart::LEVELS_COUNT],
            [[...$four, ['name' => 'ceo']], \App\Support\OrgChart\OrgChart::LEVEL_TWICE],
            [[...$four, ['name' => str_repeat('x', 41)]], \App\Support\OrgChart\OrgChart::LEVEL_NAME],
            [[...$four, ['id' => 'nope', 'name' => 'X']], \App\Support\OrgChart\OrgChart::NO_LEVEL],
            [[['id' => 'team-leader', 'name' => 'Team Leader'], ['id' => 'ceo', 'name' => 'CEO'], ['id' => $sup, 'name' => 'S'], ['id' => 'staff', 'name' => 'Marketing Staff']], \App\Support\OrgChart\OrgChart::TEAM_LEVEL_TOP],
        ];
        foreach ($bad as [$list, $message]) {
            $this->assertSame($message, $this->refusal($this->levels($ceo, $list), 422, 'chart_refused')['message']);
        }

        // Only the CEO and the Owner edit levels.
        $owner = $this->person('likha', 'Owner');
        $this->levels($owner, $four)->assertOk();
        foreach (['Admin', 'Marketing - OIC', 'Marketing Staff 1'] as $role) {
            $this->refusal($this->levels($this->person('likha', $role), $four), 403, 'forbidden');
        }
    }

    public function test_S_389_A_2_mapping_marketing_oic_to_manager_changes_what_the_helper_answers(): void
    {
        foreach (['P1' => '1001', 'P2' => '1002', 'P3' => '1003', 'P4' => '1004'] as $name => $id) $this->fbPage($name, $id);
        $ceo = $this->person('likha', 'CEO');
        $oic = $this->person('likha', 'Marketing - OIC');
        $top = $this->box($ceo, 'CEO');
        $this->fill($ceo, $top, $ceo);
        $a = $this->box($ceo, 'Team A', $top);
        $b = $this->box($ceo, 'Team B', $top);
        $this->fill($ceo, $a, $oic);
        $this->team($ceo, $a, ['name' => 'A', 'pages' => ['P1', 'P2', 'P4']])->assertOk();
        $this->team($ceo, $b, ['name' => 'B', 'pages' => ['P3']])->assertOk();
        // P4 leaves team A and joins no team: last held by A.
        $this->team($ceo, $a, ['name' => 'A', 'pages' => ['P1', 'P2']])->assertOk();

        $this->assertSame(['P1', 'P2'], $this->sees($oic), 'Team Leader: their team only');

        $roles = fn (?string $oicLevel) => $this->w($ceo, 'PUT', 'chart', ['mode' => 'roles',
            'roles' => ['CEO' => 'ceo', 'Marketing - OIC' => $oicLevel, 'Marketing Staff 1' => 'staff']]);
        $roles('manager')->assertOk();
        $this->assertSame('manager', $this->api('GET', 'chart?org=1', null, $ceo)->json('org.roles.Marketing - OIC'));
        $this->assertSame(['P1', 'P2', 'P4'], $this->sees($oic), 'Manager: also the pages last held under them');

        $roles(null)->assertOk();
        $this->assertNull($this->sees($oic), 'no level: every page, as before');
        $roles('ceo')->assertOk();
        $this->assertNull($this->sees($oic), 'the top level: every page');

        // The Owner is never mapped; unknown roles and levels are refused.
        $this->assertSame(\App\Support\OrgChart\OrgChart::NO_ROLE, $this->refusal($this->w($ceo, 'PUT', 'chart', ['mode' => 'roles', 'roles' => ['Owner' => 'ceo']]), 422, 'chart_refused')['message']);
        $this->assertSame(\App\Support\OrgChart\OrgChart::NO_ROLE, $this->refusal($this->w($ceo, 'PUT', 'chart', ['mode' => 'roles', 'roles' => ['Janitor' => 'staff']]), 422, 'chart_refused')['message']);
        $this->assertSame(\App\Support\OrgChart\OrgChart::NO_LEVEL, $this->refusal($this->w($ceo, 'PUT', 'chart', ['mode' => 'roles', 'roles' => ['Marketing Staff 1' => 'nope']]), 422, 'chart_refused')['message']);
        $this->refusal($this->w($this->person('likha', 'Admin'), 'PUT', 'chart', ['mode' => 'roles', 'roles' => []]), 403, 'forbidden');
    }
}
