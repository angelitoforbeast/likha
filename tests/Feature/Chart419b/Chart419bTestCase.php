<?php

namespace Tests\Feature\Chart419b;

use Tests\Feature\Org389\Org389TestCase;

require_once __DIR__ . '/../Org389/Org389TestCase.php';

/**
 * Spec 419b tests: the spec 389 base (two companies, identity switch on, page settings) with a chart like the mockup's:
 * CEO > (Manager 1 > Team Leader (a team) > 2 staff boxes, Manager 2). Every name is made up.
 */
abstract class Chart419bTestCase extends Org389TestCase
{
    /** @return array{0: \App\Models\User, 1: string, 2: string, 3: string, 4: string, 5: string, 6: string} [ceo, top, m1, m2, lead, s1, s2] */
    protected function mockChart(): array
    {
        $this->fbPage('Alpha FB', '1001');
        $ceo = $this->person('likha', 'CEO', name: 'Cora CEO');
        $top = $this->box($ceo, 'Chief Executive Officer');
        $this->fill($ceo, $top, $ceo);
        $this->level($ceo, $top, 'ceo')->assertOk();
        $m1 = $this->box($ceo, 'Manager 1', $top);
        $m2 = $this->box($ceo, 'Manager 2', $top);
        $lead = $this->box($ceo, 'Team Leader', $m1);
        $this->team($ceo, $lead, ['name' => 'Team 1', 'pages' => ['alpha fb']])->assertOk();
        $s1 = $this->box($ceo, 'Marketing Staff 1', $lead);
        $s2 = $this->box($ceo, 'Marketing Staff 2', $lead);

        return [$ceo, $top, $m1, $m2, $lead, $s1, $s2];
    }

    protected function boxRow(string $id): ?array
    {
        return collect($this->stored()['boxes'])->firstWhere('id', $id);
    }

    protected function levelOf(string $id): ?string
    {
        return $this->stored()['org']['boxes'][$id]['level'] ?? null;
    }

    /** Spec 419b-2 B3: the saved places, in their own row (null: none saved). */
    protected function storedLayout(string $co = 'likha'): ?array
    {
        $v = \Illuminate\Support\Facades\DB::table('app_settings')->where('key', "company.{$co}.org_chart.layout")->value('value');

        return $v === null ? null : json_decode((string) $v, true);
    }

    protected function layout(\App\Models\User $actor, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->w($actor, 'PUT', 'chart/layout', $body);
    }
}
