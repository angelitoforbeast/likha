<?php

namespace Tests\Feature\Company\S381;

use App\Services\ChecklistBadge;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/SweepPeopleTestCase.php';

/**
 * Spec 381 L23: the staff and user lists of the CEO screens show only the viewer's company's people. The default
 * company's CEO (CompanyNoOwner::isOwner) is no exception on these screens: only the owner screens (/owner/…) list every
 * company's people.
 */
class L23StaffListsTest extends SweepPeopleTestCase
{
    private const SCREENS = [
        '/assign-roles',
        '/checklist/manage',
        '/encoder/checker_1/ai-checker/access',
        '/finance/supply/settings',
        '/task/create',
        '/task/create-everyday-task',
    ];

    public function test_S_381_1_L23_staff_lists_show_only_the_viewers_company(): void
    {
        $this->twoCompaniesWithStaff();
        $bad = [];
        foreach (['likha', 'incepxion'] as $co) {
            [$own, $other] = $this->names($co);
            $viewer = $this->signIn($co);
            foreach (self::SCREENS as $url) {
                $html = $this->get($url)->assertOk()->getContent();
                if (!str_contains($html, $own)) $bad[] = "{$co} {$url}: own staff missing";
                if (str_contains($html, $other)) $bad[] = "{$co} {$url}: shows {$other}";
            }
            // Roles held only by the other company's people are not listed either.
            foreach (['/task/create', '/task/create-everyday-task', '/chatbot/inbox'] as $url) {
                $html = $this->get($url)->assertOk()->getContent();
                if (str_contains($html, $co === 'likha' ? 'Role Ivo' : 'Role Lina')) $bad[] = "{$co} {$url}: shows the other company's role";
            }
            $people = array_column($this->getJson('/chat/people?q=Staff')->assertOk()->json('people'), 'name');
            if (!in_array($own, $people, true) || in_array($other, $people, true)) $bad[] = "{$co} /chat/people: " . implode(', ', $people);

            $team = (new \ReflectionMethod(ChecklistBadge::class, 'teamIds'))->invoke(null, $viewer);
            $otherId = $co === 'likha' ? $this->ivo->id : $this->lina->id;
            if (in_array($otherId, $team, true)) $bad[] = "{$co} / (checklist badge team): other company's staff counted";
        }
        $this->assertSame([], $bad);
    }

    public function test_S_381_1_L23_timetable_oldest_day_is_the_viewers_company(): void
    {
        $this->twoCompaniesWithStaff();
        DB::table('staff_events')->insert([
            ['user_id' => $this->ivo->id, 'kind' => 'x', 'created_at' => '2026-01-05 10:00:00'],
            ['user_id' => $this->lina->id, 'kind' => 'x', 'created_at' => '2026-06-07 10:00:00'],
        ]);

        $this->signIn('likha');
        $this->assertSame('2026-06-07', $this->get('/encoder/timetable')->assertOk()->viewData('oldestDay'));
        $this->signIn('incepxion');
        $this->assertSame('2026-01-05', $this->get('/encoder/timetable')->assertOk()->viewData('oldestDay'));
    }

    public function test_S_381_3_L23_one_company_lists_every_user(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->staff('Staff Lina', 'likha', 'Role Lina');
        $this->staff('Staff Uno', 'likha', 'Role Uno');
        $this->signIn('likha');
        foreach (self::SCREENS as $url) {
            $this->get($url)->assertOk()->assertSee('Staff Lina')->assertSee('Staff Uno');
        }
    }
}
