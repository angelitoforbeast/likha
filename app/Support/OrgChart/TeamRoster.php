<?php

namespace App\Support\OrgChart;

use App\Services\SiteIdentity\IdentityError;

/**
 * Spec 417 amendment 1: a team is one card. The owner sets it up in one form: its name, its Marketing OICs (1 or 2
 * people), its marketing staff (up to 6 people) and its pages. It is kept in the chart as before, so page access works
 * exactly as now: the first OIC's box holds the team (name, pages, commission rule), a second OIC's box joined it
 * (`with`), and each staff member has a box under the first OIC's box. The pages belong to the team (its box), never to a
 * person: replacing an OIC or a staff member keeps them.
 */
final class TeamRoster
{
    public const MAX_OICS = 2;
    public const MAX_STAFF = 6;
    public const OIC_TITLE = 'Marketing OIC';
    public const STAFF_TITLE = 'Marketing Staff';

    public const OICS = 'Choose 1 or 2 Marketing OICs.';
    public const STAFF_FULL = 'A team has up to 6 marketing staff. Take one out first.';
    public const TWICE = 'A person can be in the team only once.';
    public const NO_TEAM = 'This box has no team.';
    public const KEYS = 'Send the team as name, pages, oics, staff and under.';

    /**
     * Checks the form's people: [oics, staff], lists of site ids. Shape errors are 400; the limits are the chart's own
     * refusals (422) with the sentence the form shows.
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    public static function people(array $team): array
    {
        if (array_diff(array_keys($team), ['name', 'pages', 'oics', 'staff', 'under']) !== []) throw IdentityError::invalid(self::KEYS);
        if (array_key_exists('under', $team) && !is_bool($team['under'])) throw IdentityError::invalid(self::KEYS);
        $ids = function (mixed $list): array {
            if (!is_array($list) || !array_is_list($list) || count($list) > 50) throw IdentityError::invalid(self::KEYS);
            foreach ($list as $id) {
                if (!is_int($id) || $id < 1) throw IdentityError::invalid(self::KEYS);
            }

            return $list;
        };
        $oics = $ids($team['oics'] ?? null);
        $staff = $ids($team['staff'] ?? []);
        if ($oics === [] || count($oics) > self::MAX_OICS) throw new ChartRefused(self::OICS);
        if (count($staff) > self::MAX_STAFF) throw new ChartRefused(self::STAFF_FULL);
        if (count(array_unique([...$oics, ...$staff])) !== count($oics) + count($staff)) throw new ChartRefused(self::TWICE);

        return [$oics, $staff];
    }

    /** @return list<string> the team's boxes: its OIC boxes and every box under them, in chart order */
    public static function boxesOf(OrgChart $c, string $lead): array
    {
        $in = [];
        foreach ($c->leadersOf($lead) as $leader) {
            $in[$leader] = true;
            foreach ($c->below($leader) as $b) $in[(string) $b['id']] = true;
        }

        return array_values(array_filter(array_map(fn ($b) => (string) $b['id'], $c->boxes()), fn ($id) => isset($in[$id])));
    }

    /**
     * A team's staff boxes: every box of the team but its OIC boxes. Spec 419: members are the boxes under the Team Leader,
     * so a box counts whether someone sits in it or not (spec 417 amendment 1 counted the people).
     */
    public static function staffCount(OrgChart $c, string $lead): int
    {
        // Spec 435: a Team box's leader slots are its leaders; its member slots and any box under it its staff.
        $leaders = array_flip([...$c->leadersOf($lead), ...($c->isTeamCard($lead) ? $c->slots($lead)['leaders'] : [])]);
        $n = 0;
        foreach (self::boxesOf($c, $lead) as $id) {
            if (!isset($leaders[$id])) $n++;
        }

        return $n;
    }

    /** Spec 419: making a team on a box with more than 6 boxes under it is refused. */
    public static function fits(OrgChart $c, string $box): void
    {
        if (count($c->below($box)) > self::MAX_STAFF) throw new ChartRefused(self::STAFF_FULL);
    }

    /** A change that would put a 7th box in a team's staff is refused (spec 417 amendment 1; spec 419: boxes). */
    public static function capped(OrgChart $before, OrgChart $after, string $box): OrgChart
    {
        $lead = $after->box($box) === null ? null : $after->teamBoxOf($box);
        if ($lead === null) return $after;
        $was = $before->box($lead) !== null && $before->leadOf($lead) === $lead ? self::staffCount($before, $lead) : 0;
        $now = self::staffCount($after, $lead);

        return $now > self::MAX_STAFF && $now > $was ? throw new ChartRefused(self::STAFF_FULL) : $after;
    }

    /**
     * The form's save. $box: a box with a team (or a joined OIC box) changes that team; else, with `under`, a new team
     * under $box; else $box itself becomes the team's first OIC box (an old Team Leader box), its boxes the team's.
     *
     * @param  array{name: string, pages: string|list<string>}  $team  from OrgChart::team()
     * @param  list<int>  $oics
     * @param  list<int>  $staff
     * @param  array<int, string>  $names  site id => name, for the refusals
     * @param  array<string, string>  $pages  the company's pages
     */
    public static function save(OrgChart $c, ChartEditor $editor, string $box, bool $under, array $team, array $oics, array $staff, array $names, array $pages, \Closure $pagesHeld): OrgChart
    {
        $lead = $c->leadOf($box);
        // Spec 435: a Team box's people are picked in its slots, not in this form.
        if (($lead !== null && $c->isTeamCard($lead)) || $c->slotOf($box) !== null) throw new ChartRefused(OrgChart::IN_SLOTS);
        if ($lead !== null) {
            $editor->organize($c, $lead);
        } elseif ($under) {
            $editor->parent($c, $box);
            $c = $c->addBox(self::OIC_TITLE, $box, bin2hex(random_bytes(16)));
            $lead = (string) $c->lastAdded();
            $editor->organize($c, $lead);
        } else {
            $editor->organize($c, $box);
            if ($c->teamBoxOf($box) !== null) throw new ChartRefused(OrgChart::TEAM_NESTED);
            $lead = $box;
        }

        // The pages first (a page in another team asks to move it), then the team on its first box.
        $editor->pages($c, $team, $c->holders($pages), $lead);
        $pagesHeld($c, $lead, $team);
        $c = $c->setTeam($lead, $team, $pages);

        $teamBoxes = self::boxesOf($c, $lead);
        $inTeam = array_flip($teamBoxes);
        $was = [];
        foreach ($teamBoxes as $id) {
            $u = $c->box($id)['user_id'];
            if ($u !== null) $was[$u] = $id;
        }

        // People from outside the team: a staff member of another team moves teams (their place there goes); anyone else
        // in a box is refused, so no box elsewhere is emptied by surprise.
        foreach ([...$oics, ...$staff] as $pid) {
            if (isset($was[$pid])) continue;
            $at = $c->boxOf($pid);
            if ($at === null) continue;
            $atId = (string) $at['id'];
            $other = $c->teamBoxOf($atId);
            if ($other !== null && $c->leadOf($atId) === null && $c->below($atId) === []) {
                $editor->box($c, $atId);
                $c = $c->takeOut($atId)->remove($atId);
                continue;
            }
            $name = $names[$pid] ?? 'This person';
            throw new ChartRefused($other !== null && $c->leadOf($atId) !== null
                ? $name . ' is a Marketing OIC of the team "' . $c->meta($other)['team']['name'] . '". Change that team first.'
                : $name . ' is in the box "' . $at['title'] . '". Take them out of it first.');
        }

        foreach ($teamBoxes as $id) {
            if ($c->box($id)['user_id'] !== null) $c = $c->takeOut($id);
        }

        // The Marketing OICs: the first in the team's box, a second in a joined box beside it (made when missing); a
        // joined box no longer needed goes, the boxes under it move under the first.
        $c = $c->put($lead, $oics[0], $names[$oics[0]] ?? '');
        $joiners = array_values(array_diff($c->leadersOf($lead), [$lead]));
        $second = isset($oics[1]) ? ($joiners[0] ?? null) : null;
        foreach ($joiners as $gone) {
            if ($gone === $second) continue;
            foreach ($c->boxes() as $b) {
                if ($b['parent_id'] === $gone) $c = $c->reparent((string) $b['id'], $lead);
            }
            $c = $c->setTeam($gone, null, $pages)->remove($gone);
            unset($inTeam[$gone]);
        }
        if (isset($oics[1])) {
            if ($second === null) {
                $c = $c->addBox($c->box($lead)['title'], $c->box($lead)['parent_id'], bin2hex(random_bytes(16)));
                $second = (string) $c->lastAdded();
                $c = $c->setTeam($second, ['join' => $lead], $pages);
            }
            $c = $c->put($second, $oics[1], $names[$oics[1]] ?? '');
        }

        // The staff: each back in their own box when they stay, the new ones in free boxes of the team, else in a new box
        // under the first OIC. A box whose person left the team goes (they are back in "Not in a box").
        $leaders = array_flip($c->leadersOf($lead));
        $places = array_values(array_filter(array_keys($inTeam), fn ($id) => !isset($leaders[$id]) && $c->box($id) !== null));
        $used = [];
        $new = [];
        foreach ($staff as $pid) {
            $at = $was[$pid] ?? null;
            if ($at !== null && in_array($at, $places, true) && !isset($used[$at])) {
                $c = $c->put($at, $pid, $names[$pid] ?? '');
                $used[$at] = true;
            } else {
                $new[] = $pid;
            }
        }
        foreach ($new as $pid) {
            $free = null;
            foreach ($places as $id) {
                if (!isset($used[$id]) && $c->box($id)['user_id'] === null && $c->below($id) === []) { $free = $id; break; }
            }
            if ($free === null) {
                $c = $c->addBox(self::STAFF_TITLE, $lead, bin2hex(random_bytes(16)));
                $free = (string) $c->lastAdded();
            }
            $c = $c->put($free, $pid, $names[$pid] ?? '');
            $used[$free] = true;
        }
        $hadSomeone = array_flip(array_values($was));
        foreach (array_reverse($places) as $id) {
            if (!isset($used[$id]) && isset($hadSomeone[$id]) && $c->box($id) !== null && $c->box($id)['user_id'] === null && $c->below($id) === []) {
                $c = $c->remove($id);
            }
        }

        return $c;
    }

    /**
     * "Remove team": the team and its boxes go; its people are back in "Not in a box". Its pages are in no team until
     * another team takes them (last held by the box above it, as when a box with a team goes).
     */
    public static function release(OrgChart $c, ChartEditor $editor, string $box, array $pages): OrgChart
    {
        $lead = $c->leadOf($box) ?? throw new ChartRefused(self::NO_TEAM);
        $editor->organize($c, $lead);
        // Spec 435: "Remove team" on a Team box: the Team box goes with its slots (their people back in no box); a box
        // under it moves up to its boss, as "Remove the box" moves it.
        if ($c->isTeamCard($lead)) return $c->remove($lead, null, $pages);
        $boxes = self::boxesOf($c, $lead);
        foreach ($c->leadersOf($lead) as $leader) $editor->organize($c, $leader);
        foreach ($boxes as $id) {
            if ($c->box($id)['user_id'] !== null) $c = $c->takeOut($id);
        }
        foreach (array_reverse($c->leadersOf($lead)) as $leader) $c = $c->setTeam($leader, null, $pages);
        // Deepest first, so each box has none under it when it goes.
        usort($boxes, fn ($a, $b) => count($c->above($b)) <=> count($c->above($a)));
        foreach ($boxes as $id) $c = $c->remove($id);

        return $c;
    }
}
