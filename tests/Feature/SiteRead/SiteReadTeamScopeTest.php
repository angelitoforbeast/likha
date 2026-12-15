<?php

namespace Tests\Feature\SiteRead;

use App\Services\Chatbot\ChatbotResults;
use App\Support\Company;
use App\Support\OrgChart\OrgChartStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 389 S-389.D.2: the read page scope follows the person's team. The bot signs with its own user id, so the person
 * is the signed `site_user` (a site user id). In a team: only the team's Pages; not placed, CEO, no level, switch off,
 * or no `site_user`: as before.
 */
class SiteReadTeamScopeTest extends SiteReadTestCase
{
    private const CEO = 501;
    private const LEAD = 502;
    private const STAFF = 503;
    private const UNPLACED = 504;
    private const GONE = 505;

    protected function setUp(): void
    {
        parent::setUp();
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
        $this->page('Page A', '1001');
        $this->page('Page B', '1002');
        $this->page('Page C', '1003');
    }

    /** CEO > team A (Team Leader, Page A) > staff; team B (Page B). Page C is in no team. */
    private function chart(): void
    {
        $chart = ['v' => 1, 'boxes' => [
            ['id' => 'aaaaaaaaaaa0', 'title' => 'CEO', 'parent_id' => null, 'user_id' => self::CEO],
            ['id' => 'aaaaaaaaaaa1', 'title' => 'Team A', 'parent_id' => 'aaaaaaaaaaa0', 'user_id' => self::LEAD],
            ['id' => 'aaaaaaaaaaa2', 'title' => 'Staff', 'parent_id' => 'aaaaaaaaaaa1', 'user_id' => self::STAFF],
            ['id' => 'aaaaaaaaaaa3', 'title' => 'Team B', 'parent_id' => 'aaaaaaaaaaa0', 'user_id' => self::GONE],
        ], 'adds' => [], 'org' => \App\Support\OrgChart\OrgChart::defaultOrg()];
        $chart['org']['boxes'] = [
            'aaaaaaaaaaa1' => ['level' => 'team-leader', 'team' => ['name' => 'A', 'pages' => ['Page A']]],
            'aaaaaaaaaaa3' => ['level' => 'team-leader', 'team' => ['name' => 'B', 'pages' => ['Page B']]],
        ];
        $co = Company::current();
        DB::table('app_settings')->insert(['key' => OrgChartStore::chartKey($co), 'value' => json_encode($chart), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('app_settings')->insert(['key' => OrgChartStore::versionKey($co), 'value' => '7', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function replies(): void
    {
        foreach (['1001', '1002', '1003'] as $i => $page) {
            for ($n = 0; $n < 3; $n++) {
                $this->reply(['page_id' => (int) $page, 'sent_at' => '2026-12-05 0' . ($i + 1) . ':0' . $n . ':00', 'content' => json_encode([['type' => 'text', 'text' => "page {$page} row {$n}"]])]);
            }
        }
    }

    private function pagesOf(string $query, array $o = []): array
    {
        $rows = $this->okData($this->read('replies', $query, $o))['rows'];
        $pages = array_values(array_unique(array_column($rows, 'page')));
        sort($pages);

        return $pages;
    }

    #[DataProvider('sites')]
    public function test_S_389_D_2_replies_of_a_person_in_a_team_are_only_their_teams_pages(string $site): void
    {
        $this->onSite($site);
        $this->actors('forbeast:*,forbeast:42');
        $this->chart();
        $this->replies();

        // Exact pair, no list: the person's team.
        $this->assertSame(['Page A'], $this->pagesOf('date=2026-12-05&site_user=' . self::STAFF));
        $this->assertSame(['Page A'], $this->pagesOf('date=2026-12-05&site_user=' . self::LEAD));
        // A "*" actor with a list: the listed Pages that are theirs.
        $this->assertSame(['Page A'], $this->pagesOf('date=2026-12-05&pages=1001%2C1002%2C1003&site_user=' . self::STAFF, ['actor' => '77']));
        // None of the listed Pages are theirs: 403.
        $this->assertError($this->read('replies', 'date=2026-12-05&pages=1002&site_user=' . self::STAFF, ['actor' => '77']), 403, 'actor');

        // As before: no site_user, the CEO, someone not placed.
        $all = ['Page A', 'Page B', 'Page C'];
        $this->assertSame($all, $this->pagesOf('date=2026-12-05'));
        $this->assertSame($all, $this->pagesOf('date=2026-12-05&site_user=' . self::CEO));
        $this->assertSame($all, $this->pagesOf('date=2026-12-05&site_user=' . self::UNPLACED));
        $this->assertSame(['Page B'], $this->pagesOf('date=2026-12-05&pages=1002&site_user=' . self::UNPLACED, ['actor' => '77']));

        // Refused: not a person of this company or deactivated (403), a malformed id (422).
        $this->assertError($this->read('replies', 'date=2026-12-05&site_user=99999'), 403, 'actor');
        $this->assertError($this->read('replies', 'date=2026-12-05&site_user=' . self::GONE), 403, 'actor');
        foreach (['0', '01', 'abc', ''] as $bad) {
            $this->assertError($this->read('replies', 'date=2026-12-05&site_user=' . $bad), 422, 'filters');
        }
        // Nav takes no parameter, site_user included.
        $this->assertError($this->read('nav', 'site_user=' . self::STAFF), 422, 'filters');

        // The identity switch off: the teams are off too.
        DB::table('app_settings')->where('key', 'site_identity.enabled')->delete();
        $this->assertSame($all, $this->pagesOf('date=2026-12-05&site_user=' . self::STAFF));
    }

    #[DataProvider('sites')]
    public function test_S_389_D_2_results_of_a_person_in_a_team_read_their_teams_copy_only(string $site): void
    {
        $this->onSite($site);
        $this->actors('forbeast:*,forbeast:42');
        $this->chart();
        $key = fn (array $in) => 'chatbot-results:copy:v3:' . ChatbotResults::requestId($in);
        Cache::put($key([]), SiteReadFieldsTest::markedCopy('2026-12-05T09:01:00+08:00'), 3600);
        Cache::put($key(['page_ids' => '1001']), SiteReadFieldsTest::markedCopy('2026-12-05T09:58:00+08:00'), 3600);

        // The staff member gets team A's copy, with or without a list; never the whole-site copy.
        $this->assertSame('2026-12-05T09:58:00+08:00', $this->okData($this->read('results', 'site_user=' . self::STAFF))['built_at']);
        $this->assertSame('2026-12-05T09:58:00+08:00', $this->okData($this->read('results', 'pages=1001%2C1003&site_user=' . self::STAFF, ['actor' => '77']))['built_at']);
        $this->assertError($this->read('results', 'pages=1003&site_user=' . self::STAFF, ['actor' => '77']), 403, 'actor');
        // As before for the CEO and without site_user.
        $this->assertSame('2026-12-05T09:01:00+08:00', $this->okData($this->read('results', 'site_user=' . self::CEO))['built_at']);
        $this->assertSame('2026-12-05T09:01:00+08:00', $this->okData($this->read('results'))['built_at']);
    }
}
