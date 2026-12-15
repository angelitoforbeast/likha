<?php

namespace App\Support\OrgChart;

use App\Services\SiteIdentity\IdentitySwitch;

/**
 * Spec 391: where each person sits in their company's org chart (spec 379/389), for the accounts screen: their box, the
 * box's level and the team the box is in (the team holding the box or the nearest one above it). Read-only, one read of
 * the company's chart rows. While the identity switch is off the chart page is 404, so nothing is shown.
 */
final class OrgPlaces
{
    /**
     * @param  list<int>  $ids
     * @return array{on: bool, places: array<int, array{box: string, title: string, level: ?string, team: ?string}>}
     */
    public static function of(string $co, array $ids): array
    {
        if (!IdentitySwitch::enabled()) return ['on' => false, 'places' => []];
        [$chart] = OrgChartStore::read($co);
        if ($chart === null) return ['on' => true, 'places' => []];
        $levels = [];
        foreach ($chart->org()['levels'] as $l) $levels[(string) $l['id']] = (string) $l['name'];
        $out = [];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $box = $chart->boxOf($id);
            if ($box === null) continue;
            $boxId = (string) $box['id'];
            $level = $chart->meta($boxId)['level'];
            $teamBox = $chart->teamBoxOf($boxId);
            $out[$id] = ['box' => $boxId, 'title' => (string) $box['title'], 'level' => $level === null ? null : ($levels[$level] ?? null),
                'team' => $teamBox === null ? null : ($chart->meta($teamBox)['team']['name'] ?? null)];
        }

        return ['on' => true, 'places' => $out];
    }
}
