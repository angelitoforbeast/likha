<?php

namespace Tests\Feature\Org389;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Spec 389 S-389.E.1: `org:seed-one-team --company=likha [--dry-run]`.
 */
class SeedOneTeamTest extends Org389TestCase
{
    private function seedOne(array $options): array
    {
        $code = Artisan::call('org:seed-one-team', $options);

        return [$code, Artisan::output()];
    }

    public function test_S_389_E_1_dry_run_then_the_real_run_then_nothing_to_do_and_the_other_company_untouched(): void
    {
        $this->fbPage('Likha One', '1001');
        $this->fbPage('Likha Two', '1002');
        $this->fbPage('Theirs', '2001', 'incepxion');
        $ceo = $this->person('likha', 'CEO', name: 'Rosa Cruz');
        $oic1 = $this->person('likha', 'Marketing - OIC', name: 'First Oic');
        $oic2 = $this->person('likha', 'Marketing - OIC', name: 'Second Oic');
        $m1 = $this->person('likha', 'Marketing Staff 1', name: 'Mara One');
        $m2 = $this->person('likha', 'Marketing Staff 1', name: 'Mara Two');
        $elsewhere = $this->person('likha', 'Marketing Staff 1', name: 'Placed Elsewhere');
        $gone = $this->person('likha', 'Marketing Staff 1', name: 'Gone Person', status: 'Inactive');
        $encoder = $this->person('likha', 'Data Encoder');
        $theirOic = $this->person('incepxion', 'Marketing - OIC');
        $theirCeo = $this->person('incepxion', 'CEO');
        $top = $this->box($ceo, 'Chief');
        $this->fill($ceo, $top, $ceo);
        $other = $this->box($ceo, 'Elsewhere');
        $this->fill($ceo, $other, $elsewhere);
        $this->box($theirCeo, 'Their CEO');
        $theirChart = DB::table('app_settings')->where('key', 'company.incepxion.org_chart')->value('value');
        $theirVersion = $this->ver('incepxion');
        $before = $this->stored();
        $v = $this->ver();

        // Dry run: the plan, nothing written.
        [$code, $out] = $this->seedOne(['--company' => 'likha', '--dry-run' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Company likha: 2 pages, 2 Marketing - OIC, 3 Marketing Staff 1.', $out);
        $this->assertStringContainsString('Writes the default levels (CEO, Manager, Team Leader, Marketing Staff) and role map.', $out);
        $this->assertStringContainsString('Adds the box "Likha" (Team Leader) under "Chief", team "Likha" with all pages (2 now, and any added later).', $out);
        $this->assertStringContainsString("User {$oic1->id} (Marketing - OIC) is the Team Leader of \"Likha\".", $out);
        $this->assertStringContainsString("User {$oic2->id} (Marketing - OIC) gets a box \"Marketing Staff\" in the team.", $out);
        $this->assertStringContainsString("User {$m1->id} (Marketing Staff 1) gets a box", $out);
        $this->assertStringContainsString("User {$elsewhere->id} (Marketing Staff 1) is in \"Elsewhere\", outside the team: not moved. Place them by hand.", $out);
        $this->assertStringNotContainsString("User {$gone->id}", $out);
        $this->assertStringNotContainsString("User {$encoder->id}", $out);
        $this->assertStringNotContainsString('Rosa', $out, 'ids only, no names');
        $this->assertStringContainsString('Dry run: nothing was written.', $out);
        $this->assertSame($before, $this->stored());
        $this->assertSame($v, $this->ver());

        // The real run.
        [$code, $out] = $this->seedOne(['--company' => 'likha']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Done. The chart of likha is now version ' . ($v + 1) . '.', $out);
        $chart = $this->stored();
        $team = collect($chart['boxes'])->firstWhere('title', 'Likha');
        $this->assertSame($top, $team['parent_id']);
        $this->assertSame($oic1->id, $team['user_id']);
        // Spec 417: a team saved now keeps its commission rule (off) from the day it was saved.
        $this->assertSame(['level' => 'team-leader', 'team' => ['name' => 'Likha', 'pages' => 'all', 'commission' => [\App\Support\OrgChart\OrgChart::defaultCommission(now()->toDateString())]]], $chart['org']['boxes'][$team['id']]);
        $staff = collect($chart['boxes'])->where('parent_id', $team['id'])->values();
        $this->assertSame([$oic2->id, $m1->id, $m2->id], $staff->pluck('user_id')->all());
        $this->assertSame(['Marketing Staff'], $staff->pluck('title')->unique()->values()->all());
        foreach ($staff as $s) $this->assertSame('staff', $chart['org']['boxes'][$s['id']]['level']);
        $this->assertSame($other, collect($chart['boxes'])->firstWhere('user_id', $elsewhere->id)['id'], 'not moved');
        $this->assertSame(['Likha One', 'Likha Two'], $this->sees($m1));
        $this->assertSame(['Likha One', 'Likha Two'], $this->sees($oic1));
        $this->assertNull($this->sees($elsewhere), 'outside the team: as before');
        $this->assertNull($this->sees($ceo));
        $this->fbPage('Likha Three', '1003');
        $this->assertSame(['Likha One', 'Likha Three', 'Likha Two'], $this->sees($m2), 'all pages: a page added later too');

        // A second run: nothing to do.
        $v2 = $this->ver();
        [$code, $out] = $this->seedOne(['--company' => 'likha']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('The team "Likha" is already in the chart (box "Likha"); its pages are kept.', $out);
        $this->assertStringContainsString('Nothing to do.', $out);
        $this->assertSame($v2, $this->ver());

        // The other company: never touched.
        $this->assertSame($theirChart, DB::table('app_settings')->where('key', 'company.incepxion.org_chart')->value('value'));
        $this->assertSame($theirVersion, $this->ver('incepxion'));
        $this->assertNull($this->sees($theirOic));

        // Refusals.
        [$code, $out] = $this->seedOne(['--company' => 'nope']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Give --company=<slug> of a company of this server.', $out);
        [$code] = $this->seedOne([]);
        $this->assertSame(1, $code);
    }

    public function test_S_389_E_1_refused_when_another_team_already_holds_all_pages(): void
    {
        $this->fbPage('Likha One', '1001');
        $ceo = $this->person('likha', 'CEO');
        $b = $this->box($ceo, 'Other team');
        $this->team($ceo, $b, ['name' => 'Everyone', 'pages' => 'all'])->assertOk();
        $v = $this->ver();
        [$code, $out] = $this->seedOne(['--company' => 'likha', '--dry-run' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('The team "Everyone" already holds all pages. Nothing was written.', $out);
        [$code] = $this->seedOne(['--company' => 'likha']);
        $this->assertSame(1, $code);
        $this->assertSame($v, $this->ver());
    }
}
