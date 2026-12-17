<?php

namespace Tests\Feature\TeamFilter419;

use App\Models\User;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\TeamFilter;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Scope419\Scope419TestCase;

require_once __DIR__ . '/../Scope419/Scope419TestCase.php';

/**
 * Spec 419 amendment 2: the Team filter on the screens scoped by team.
 *
 * The Scope419 world (Shop L is Likha's; Shop I, page 2001, and Shop I2, page 2002, are Incepxion's) with Incepxion's chart
 * holding two teams: team "Alpha" (Shop I, its Marketing staff) and team "Beta" (Shop I2, a second Marketing staff), both
 * under a Manager box (a "Marketing - OIC" person). The CEO on top; another "Marketing - OIC" person is in no box (oic).
 */
abstract class TeamFilter419TestCase extends Scope419TestCase
{
    protected const A = 'b00000000003';
    protected const B = 'b00000000005';

    protected User $staffB;
    protected User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staffB = $this->userOf('incepxion', 'Marketing');
        $this->manager = $this->userOf('incepxion', 'Marketing - OIC');
        $box = fn (int $n) => sprintf('b%011d', $n);
        $chart = ['v' => OrgChart::VERSION, 'adds' => [], 'boxes' => [
            ['id' => $box(1), 'title' => 'CEO', 'parent_id' => null, 'user_id' => (int) $this->ceo->id],
            ['id' => $box(2), 'title' => 'Manager', 'parent_id' => $box(1), 'user_id' => (int) $this->manager->id],
            ['id' => $box(3), 'title' => 'Team Alpha', 'parent_id' => $box(2), 'user_id' => null],
            ['id' => $box(4), 'title' => 'Staff A', 'parent_id' => $box(3), 'user_id' => (int) $this->staff->id],
            ['id' => $box(5), 'title' => 'Team Beta', 'parent_id' => $box(2), 'user_id' => null],
            ['id' => $box(6), 'title' => 'Staff B', 'parent_id' => $box(5), 'user_id' => (int) $this->staffB->id],
        ], 'org' => ['levels' => OrgChart::DEFAULT_LEVELS, 'team_level' => OrgChart::DEFAULT_TEAM_LEVEL,
            'roles' => ['CEO' => 'ceo', 'Marketing' => 'staff', 'Marketing - OIC' => 'team-leader'],
            'boxes' => [
                $box(2) => ['level' => 'manager', 'team' => null],
                $box(3) => ['level' => 'team-leader', 'team' => ['name' => 'Alpha', 'pages' => [self::I]]],
                $box(5) => ['level' => 'team-leader', 'team' => ['name' => 'Beta', 'pages' => [self::I2]]],
            ], 'held' => []]];
        DB::table('app_settings')->updateOrInsert(['key' => 'company.incepxion.org_chart'], ['value' => json_encode($chart)]);
        TeamFilter::flush();
    }

    /** "?teams[]=…" for the ids given. */
    protected static function teams(string ...$ids): string
    {
        return '?' . implode('&', array_map(fn ($id) => 'teams[]=' . urlencode($id), $ids));
    }

    /** The X-Team-Filter header for the ids given. */
    protected static function header(string ...$ids): array
    {
        return [TeamFilter::HEADER => implode(',', $ids)];
    }
}
