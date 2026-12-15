<?php

namespace Tests\Feature\SiteRead;

use App\Support\Company;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\OrgChartStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 389 S-389.D.2 for the CPP read (spec 388), as SiteReadTeamScopeTest for Replies and Results: the signed
 * `site_user` of a person in team A reads only team A's Pages; no `site_user`, the CEO or someone not placed read as
 * today; `site_user` only ever narrows.
 *
 * Made-up rows (the clock is 2026-12-05 10:00 Manila): Shop A (1001, team A) Dec 1 spend 100, 2 orders; Shop B (1002,
 * team B) Dec 2 spend 200, 4 orders; Shop C (1003, no team) Dec 3 spend 40, 1 order.
 */
class SiteReadCppTeamScopeTest extends SiteReadTestCase
{
    use CppRows;

    private const RANGE = 'from=2026-12-01&to=2026-12-05';
    private const CEO = 501;
    private const LEAD = 502;
    private const STAFF = 503;
    private const UNPLACED = 504;
    private const GONE = 505;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cppTables();
        Artisan::call('migrate', ['--path' => ['database/migrations/0001_01_01_000000_create_users_table.php']]);
        Schema::create('employee_profiles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('name')->nullable();
            $t->string('role')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        foreach ([self::CEO => 'CEO', self::LEAD => 'Marketing - OIC', self::STAFF => 'Marketing', self::UNPLACED => 'Marketing', self::GONE => 'Marketing'] as $id => $role) {
            DB::table('users')->insert(['id' => $id, 'name' => "Person {$id}", 'email' => "p{$id}@example.test", 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('employee_profiles')->insert(['user_id' => $id, 'name' => "Person {$id}", 'role' => $role, 'status' => $id === self::GONE ? 'Inactive' : 'Active']);
        }
        DB::table('app_settings')->insert(['key' => 'site_identity.enabled', 'value' => '1', 'created_at' => now(), 'updated_at' => now()]);
        $this->page('Shop A', '1001');
        $this->page('Shop B', '1002');
        $this->page('Shop C', '1003');
        $this->spend('Shop A', '2026-12-01', 100, 10, 2000);
        foreach ([1, 2] as $i) $this->sale('Shop A', '2026-12-01');
        $this->spend('Shop B', '2026-12-02', 200, 20, 4000);
        for ($i = 0; $i < 4; $i++) $this->sale('Shop B', '2026-12-02', 'PROCEED', 'Fan', '899');
        $this->spend('Shop C', '2026-12-03', 40, 4, 800);
        $this->sale('Shop C', '2026-12-03', 'PROCEED', 'Mug', '199');
    }

    /** CEO > team A (Team Leader, Shop A) > staff; team B (Shop B). Shop C is in no team. */
    private function chart(): void
    {
        $chart = ['v' => 1, 'boxes' => [
            ['id' => 'aaaaaaaaaaa0', 'title' => 'CEO', 'parent_id' => null, 'user_id' => self::CEO],
            ['id' => 'aaaaaaaaaaa1', 'title' => 'Team A', 'parent_id' => 'aaaaaaaaaaa0', 'user_id' => self::LEAD],
            ['id' => 'aaaaaaaaaaa2', 'title' => 'Staff', 'parent_id' => 'aaaaaaaaaaa1', 'user_id' => self::STAFF],
            ['id' => 'aaaaaaaaaaa3', 'title' => 'Team B', 'parent_id' => 'aaaaaaaaaaa0', 'user_id' => self::GONE],
        ], 'adds' => [], 'org' => OrgChart::defaultOrg()];
        $chart['org']['boxes'] = [
            'aaaaaaaaaaa1' => ['level' => 'team-leader', 'team' => ['name' => 'A', 'pages' => ['Shop A']]],
            'aaaaaaaaaaa3' => ['level' => 'team-leader', 'team' => ['name' => 'B', 'pages' => ['Shop B']]],
        ];
        $co = Company::current();
        DB::table('app_settings')->insert(['key' => OrgChartStore::chartKey($co), 'value' => json_encode($chart), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('app_settings')->insert(['key' => OrgChartStore::versionKey($co), 'value' => '7', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array{0: list<string>, 1: float, 2: int} the pages of the rows, the total spend and orders */
    private function cpp(string $query, array $o = []): array
    {
        $data = $this->okData($this->read('cpp', $query, $o));

        return [array_column($data['rows'], 'page'), (float) $data['total']['spent'], (int) $data['total']['orders']];
    }

    #[DataProvider('sites')]
    public function test_S_389_D_2_cpp_of_a_person_in_a_team_is_only_their_teams_pages(string $site): void
    {
        $this->onSite($site);
        $this->actors('forbeast:*,forbeast:42');
        $this->chart();

        // The person's team, with no list (exact pair) and with a list (a "*" actor): only Shop A's rows and totals.
        $this->assertSame([['Shop A'], 100.0, 2], $this->cpp(self::RANGE . '&site_user=' . self::STAFF));
        $this->assertSame([['Shop A'], 100.0, 2], $this->cpp(self::RANGE . '&site_user=' . self::LEAD));
        $this->assertSame([['Shop A'], 100.0, 2], $this->cpp(self::RANGE . '&pages=1001%2C1002%2C1003&site_user=' . self::STAFF, ['actor' => '77']));
        // Only narrows: none of the listed Pages are theirs, 403; the default range (no dates) narrows too.
        $this->assertError($this->read('cpp', self::RANGE . '&pages=1002%2C1003&site_user=' . self::STAFF, ['actor' => '77']), 403, 'actor');
        $this->assertSame(['Shop A'], $this->cpp('site_user=' . self::STAFF)[0]);

        // As today: no site_user, the CEO, someone not placed.
        $all = [['Shop A', 'Shop B', 'Shop C'], 340.0, 7];
        $this->assertSame($all, $this->cpp(self::RANGE));
        $this->assertSame($all, $this->cpp(self::RANGE . '&site_user=' . self::CEO));
        $this->assertSame($all, $this->cpp(self::RANGE . '&site_user=' . self::UNPLACED));
        $this->assertSame([['Shop B'], 200.0, 4], $this->cpp(self::RANGE . '&pages=1002&site_user=' . self::UNPLACED, ['actor' => '77']));

        // Refused: not a person of this company or deactivated (403), a malformed id (422).
        $this->assertError($this->read('cpp', self::RANGE . '&site_user=99999'), 403, 'actor');
        $this->assertError($this->read('cpp', self::RANGE . '&site_user=' . self::GONE), 403, 'actor');
        foreach (['0', '01', 'abc', ''] as $bad) {
            $this->assertError($this->read('cpp', self::RANGE . '&site_user=' . $bad), 422, 'filters');
        }

        // The identity switch off: the teams are off too.
        DB::table('app_settings')->where('key', 'site_identity.enabled')->delete();
        $this->assertSame($all, $this->cpp(self::RANGE . '&site_user=' . self::STAFF));
    }

    #[DataProvider('sites')]
    public function test_S_389_D_2_cpp_before_any_team_exists_reads_as_today_for_everyone(string $site): void
    {
        $this->onSite($site);
        $this->actors('forbeast:*,forbeast:42');
        $all = [['Shop A', 'Shop B', 'Shop C'], 340.0, 7];
        foreach ([self::CEO, self::LEAD, self::STAFF, self::UNPLACED] as $who) {
            $this->assertSame($all, $this->cpp(self::RANGE . '&site_user=' . $who), "user {$who}");
        }
    }
}
