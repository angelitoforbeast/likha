<?php

namespace Tests\Feature\TeamFilter419;

use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\TeamFilter;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Bookings412\BookingTestCase;

require_once __DIR__ . '/../Bookings412/BookingTestCase.php';

/**
 * Spec 419 amendment 2: the Team filter on the Booking calendar (/bookings): its page picker keeps to the picked teams'
 * pages; never wider; no pick is today's list. Two Likha pages, Luna Dental (team Alpha) and Sol Dental (team Beta).
 */
class BookingsTeamFilterTest extends BookingTestCase
{
    private const A = 'c00000000002';
    private const B = 'c00000000003';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPage();
        $this->seedPage('Sol Dental', '5002');
        $this->allowIp('likha', '203.0.113.9');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    }

    /** Likha's chart: the CEO on top, team Alpha (Luna Dental, $staff in it) and team Beta (Sol Dental) under it. */
    private function chart(int $ceo, int $staff): void
    {
        $box = fn (int $n) => sprintf('c%011d', $n);
        $chart = ['v' => OrgChart::VERSION, 'adds' => [], 'boxes' => [
            ['id' => $box(1), 'title' => 'CEO', 'parent_id' => null, 'user_id' => $ceo],
            ['id' => $box(2), 'title' => 'Team Alpha', 'parent_id' => $box(1), 'user_id' => null],
            ['id' => $box(3), 'title' => 'Team Beta', 'parent_id' => $box(1), 'user_id' => null],
            ['id' => $box(4), 'title' => 'Staff A', 'parent_id' => $box(2), 'user_id' => $staff],
        ], 'org' => ['levels' => OrgChart::DEFAULT_LEVELS, 'team_level' => OrgChart::DEFAULT_TEAM_LEVEL,
            'roles' => ['CEO' => 'ceo', 'Marketing' => 'staff', 'Marketing - OIC' => 'team-leader'],
            'boxes' => [
                $box(2) => ['level' => 'team-leader', 'team' => ['name' => 'Alpha', 'pages' => ['Luna Dental']]],
                $box(3) => ['level' => 'team-leader', 'team' => ['name' => 'Beta', 'pages' => ['Sol Dental']]],
            ], 'held' => []]];
        foreach (['company.likha.org_chart' => json_encode($chart), 'company.likha.org_chart_version' => '1'] as $k => $v) {
            DB::table('app_settings')->updateOrInsert(['key' => $k], ['value' => $v]);
        }
        TeamFilter::flush();
    }

    public function test_the_page_picker_keeps_to_the_picked_teams(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $staff = $this->person('likha', 'Marketing');
        $this->chart((int) $ceo->id, (int) $staff->id);
        $pages = fn ($u, string $q = '') => array_column($this->actingAs($u)->get('/bookings' . $q)->assertOk()->viewData('pages'), 'name');

        $this->assertSame(['Luna Dental', 'Sol Dental'], $pages($ceo));
        $this->assertStringContainsString('data-team-filter', (string) $this->actingAs($ceo)->get('/bookings')->getContent());
        $this->assertSame(['Sol Dental'], $pages($ceo, '?teams[]=' . self::B));
        $this->assertSame('Sol Dental', $this->actingAs($ceo)->get('/bookings?teams[]=' . self::B)->viewData('page'));
        $this->assertSame(['Luna Dental', 'Sol Dental'], $pages($ceo, '?teams[]=forged'));
        // Team Alpha's staff: one team, no filter; asking for Beta never shows Sol Dental.
        $this->assertSame(['Luna Dental'], $pages($staff));
        $this->assertStringNotContainsString('data-team-filter', (string) $this->actingAs($staff)->get('/bookings')->getContent());
        $this->assertSame(['Luna Dental'], $pages($staff, '?teams[]=' . self::B));
        // The page calls still take any of the person's pages (the pick narrows the list only).
        $this->actingAs($ceo)->getJson('/bookings/data/calendar?page=Luna%20Dental&month=2026-12', [TeamFilter::HEADER => self::B])->assertOk();
        $this->actingAs($staff)->getJson('/bookings/data/calendar?page=Sol%20Dental&month=2026-12', [TeamFilter::HEADER => self::B])->assertNotFound();
    }
}
