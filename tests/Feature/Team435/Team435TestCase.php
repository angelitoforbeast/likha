<?php

namespace Tests\Feature\Team435;

use App\Models\User;
use App\Support\OrgChart\OrgChart;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Chart419b\Chart419bTestCase;

require_once __DIR__ . '/../Chart419b/Chart419bTestCase.php';

/**
 * Spec 435 tests: the spec 419b mockup chart (CEO > Manager 1 > old-style "Team 1", Manager 2) plus a second page and
 * the people for a Team box: two Marketing OICs and seven marketing staff. Every name is made up.
 */
abstract class Team435TestCase extends Chart419bTestCase
{
    /** @return array{ceo: User, top: string, m1: string, m2: string, lead: string, s1: string, s2: string, ana: User, bea: User, cy: User, staff: list<User>} */
    protected function world(): array
    {
        [$ceo, $top, $m1, $m2, $lead, $s1, $s2] = $this->mockChart();
        $this->fbPage('Beta FB', '1002');
        $this->fbPage('Gamma FB', '1003');
        $staff = [];
        foreach (['Mia', 'Ben', 'Kai', 'Ria', 'Luis', 'Joy', 'Enzo'] as $n) $staff[] = $this->person('likha', 'Marketing', name: $n . ' Staff');

        return ['ceo' => $ceo, 'top' => $top, 'm1' => $m1, 'm2' => $m2, 'lead' => $lead, 's1' => $s1, 's2' => $s2,
            'ana' => $this->person('likha', 'Marketing - OIC', name: 'Ana Oic'), 'bea' => $this->person('likha', 'Marketing - OIC', name: 'Bea Oic'),
            'cy' => $this->person('likha', 'Marketing - OIC', name: 'Cy Oic'), 'staff' => $staff];
    }

    /** "Add a box" as a Team box. */
    protected function addCard(User $actor, ?string $parent, array $extra = []): TestResponse
    {
        return $this->w($actor, 'POST', 'chart/boxes', $extra + ['kind' => 'team', 'parent_id' => $parent, 'add_key' => bin2hex(random_bytes(16))]);
    }

    /** A Team box under $parent; its id. */
    protected function card(User $actor, ?string $parent, array $extra = []): string
    {
        $this->addCard($actor, $parent, $extra)->assertOk();
        $boxes = $this->stored()['boxes'];

        return end($boxes)['id'];
    }

    protected function slot(User $actor, string $card, string $role, ?string $slotBox, ?int $userId): TestResponse
    {
        return $this->w($actor, 'PATCH', "chart/boxes/{$card}", ['slot' => ['role' => $role, 'box_id' => $slotBox, 'user_id' => $userId]]);
    }

    /** Fills a new slot; the slot's box id. */
    protected function seat(User $actor, string $card, string $role, User $person): string
    {
        $this->slot($actor, $card, $role, null, $person->id)->assertOk();

        return (string) $this->chart()->boxOf((int) $person->id)['id'];
    }

    protected function chart(string $co = 'likha'): OrgChart
    {
        return OrgChart::fromStored(json_encode($this->stored($co)));
    }

    /** The slots of a Team box as people: [leaders, members] by site id, chart order (null: a vacant slot). */
    protected function people(string $card): array
    {
        $c = $this->chart();
        $s = $c->slots($card);

        return [array_map(fn ($id) => $c->box($id)['user_id'], $s['leaders']), array_map(fn ($id) => $c->box($id)['user_id'], $s['members'])];
    }
}
