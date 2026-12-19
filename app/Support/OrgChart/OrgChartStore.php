<?php

namespace App\Support\OrgChart;

use App\Services\SiteIdentity\IdentityError;
use App\Services\SiteIdentity\People;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Spec 379 S-379.D: one org chart per company, in two app_settings rows (no new table):
 * - `company.<slug>.org_chart`: the JSON {v:1, boxes, adds};
 * - `company.<slug>.org_chart_version`: an integer, +1 on every change;
 * - `company.<slug>.org_chart.layout` (spec 419b-2): the saved places of dragged boxes, beside the chart.
 * Every change runs in one transaction that locks the version row (SELECT … FOR UPDATE), reads the chart again inside
 * the lock, refuses a stale `version` (409 `stale_chart` with the current chart), applies one change and saves. The
 * site page and the bot's API both write through here, so neither overwrites the other silently.
 *
 * A person may sit in a box only while they are an active person of the company (People::find, so never another
 * company's). A box whose person was deactivated shows "vacant (left)" and takes a new person.
 *
 * Spec 389: the levels, the role map, box levels and teams live in the same row (the chart's `org` part), so the same
 * lock and the same 409 cover them. Every change takes a ChartEditor whose checks run inside the lock.
 */
final class OrgChartStore
{
    public const CHOOSE_A_PERSON = 'Choose an active person of your company.';
    public const IMPORT_EMPTY = 'A chart can be imported only into an empty chart.';
    public const LEFT = 'vacant (left)';

    public static function chartKey(string $co): string
    {
        return 'company.' . $co . '.org_chart';
    }

    public static function versionKey(string $co): string
    {
        return 'company.' . $co . '.org_chart_version';
    }

    /**
     * Spec 419b-2 B3: the saved places (a JSON object {box id: {x, y}}), in their own row beside the chart: never in the
     * org part, never counted in MAX_BYTES. Written under the chart's lock with the chart's version.
     */
    public static function layoutKey(string $co): string
    {
        return 'company.' . $co . '.org_chart.layout';
    }

    /** @return array{0: ?OrgChart, 1: int} the chart (null: can't be read) and its version */
    public static function read(string $co): array
    {
        $rows = DB::table('app_settings')->whereIn('key', [self::chartKey($co), self::versionKey($co), self::layoutKey($co)])->pluck('value', 'key');

        return [OrgChart::fromStored($rows[self::chartKey($co)] ?? null)?->withStoredLayout($rows[self::layoutKey($co)] ?? null), (int) ($rows[self::versionKey($co)] ?? 0)];
    }

    /** The chart as the API gives it: {v, version, boxes}. */
    public static function view(OrgChart $chart, int $version): array
    {
        // Spec 439: a slot with no title of its own shows '' (the card's line is then the person's role).
        $boxes = array_map(fn (array $b) => $chart->untitled($b['id']) ? array_replace($b, ['title' => '']) : $b, $chart->boxes());

        return ['v' => OrgChart::VERSION, 'version' => $version, 'boxes' => $boxes];
    }

    /** The current chart for an answer; chart_unreadable when it can't be read. */
    public static function current(string $co): array
    {
        [$chart, $version] = self::read($co);
        if ($chart === null) throw new IdentityError('chart_unreadable');

        return self::view($chart, $version);
    }

    /**
     * Spec 389: the org part as the answers give it: the levels, the role map (every role but the Owner, null = no
     * level), each box's level and team by box id, and the company's pages with their Facebook page ids and the team box
     * that holds each. `actor_pages` (only when asked): the page names the actor sees, null for every page.
     */
    public static function orgView(OrgChart $chart, string $co, bool $withActor = false, ?array $actorPages = null): array
    {
        $org = $chart->org();
        $roles = [];
        foreach (OrgChart::mappableRoles() as $role) $roles[$role] = $org['roles'][$role] ?? null;
        $boxes = [];
        foreach ($chart->boxes() as $b) {
            $m = $chart->meta($b['id']);
            if ($m['level'] !== null || $m['team'] !== null || isset($m['slot'])) $boxes[$b['id']] = $m;
        }
        $pages = TeamPages::companyPages($co);
        $ids = TeamPages::companyPageIds($co);
        $holders = $chart->holders($pages);
        $list = [];
        foreach ($pages as $key => $name) {
            $list[] = ['name' => $name, 'page_ids' => $ids[(string) $key] ?? [], 'team_box_id' => $holders[(string) $key] ?? null];
        }
        $out = ['edited' => $chart->hasOrg(), 'levels' => $org['levels'], 'team_level' => $org['team_level'], 'roles' => $roles,
            'boxes' => (object) $boxes, 'pages' => $list];
        if ($withActor) $out['actor_pages'] = $actorPages;
        // Spec 411 amendment 3: the company's "Page access follows the org chart" switch, so the bot follows it too.
        $out['page_access_by_chart'] = TeamPages::byChart($co);
        // Spec 417: each team once (its Team Leader boxes, its commission rule, off) and the Team Leader boxes.
        $out['teams'] = self::teams($chart);
        $out['leader_boxes'] = self::leaderBoxes($chart);
        // Spec 419: each role's "Sees all pages", and the boxes connected to no box above them that are not on the top
        // level (drawn "Not connected"; with the switch on they see no pages).
        $out['roles_see_all'] = RolePageAccess::view($co);
        $out['unconnected'] = self::unconnected($chart);
        // Spec 419b: where boxes were dragged on the canvas ({} : every box laid out automatically).
        $out['layout'] = (object) $chart->layout();

        return $out;
    }

    /**
     * Spec 419: the boxes with no box above them whose level (their own, else their person's role's) is not the top
     * level and whose person is not the Owner or the CEO. In chart order.
     *
     * @return list<string>
     */
    public static function unconnected(OrgChart $chart): array
    {
        $top = $chart->org()['levels'][0]['id'] ?? null;
        $roots = array_values(array_filter($chart->boxes(), fn ($b) => $b['parent_id'] === null));
        $ids = array_values(array_filter(array_column($roots, 'user_id')));
        $roles = [];
        foreach ($ids === [] ? [] : People::rowsOf($ids) as $id => $row) {
            if (!People::inactive($row['profile']?->status)) $roles[(int) $id] = People::shape($row)['role'];
        }
        $out = [];
        foreach ($roots as $box) {
            $role = $box['user_id'] === null ? null : ($roles[$box['user_id']] ?? null);
            if (\App\Support\AccountRoles::isCeoOrOwner($role)) continue;
            $level = $chart->meta($box['id'])['level'] ?? $chart->roleLevel($role);
            if ($top !== null && $level === $top) continue;
            $out[] = $box['id'];
        }

        return $out;
    }

    /**
     * Spec 417: every team once, in chart order: {box_id (its first box, which holds the pages), name, leaders (its Team
     * Leader boxes), commission: {active: false, rules}}. A team saved before 417 shows the default rule, undated.
     *
     * @return list<array{box_id: string, name: string, leaders: list<string>, commission: array{active: bool, rules: list<array<string, mixed>>}}>
     */
    public static function teams(OrgChart $chart): array
    {
        $out = [];
        foreach ($chart->teamBoxes() as $lead) {
            $card = $chart->isTeamCard($lead);
            $slots = $card ? $chart->slots($lead) : null;
            $entry = ['box_id' => $lead, 'name' => $chart->meta($lead)['team']['name'], 'leaders' => $card ? $slots['leaders'] : $chart->leadersOf($lead),
                'commission' => ['active' => false, 'rules' => $chart->commission($lead) ?: [OrgChart::defaultCommission(null)]]];
            // Spec 435: a Team box also says so and gives its slots, so the bot draws the same card; its leaders are the
            // boxes of its leader slots (where its Team Leaders sit, as a team's Team Leader boxes are). An old-style team
            // is listed exactly as before.
            if ($card) {
                $seat = fn (string $id) => ['box_id' => $id, 'user_id' => $chart->box($id)['user_id']];
                $entry += ['kind' => OrgChart::KIND_TEAM, 'slots' => ['leaders' => array_map($seat, $slots['leaders']), 'members' => array_map($seat, $slots['members'])],
                    'max_leaders' => OrgChart::MAX_LEADERS, 'max_members' => OrgChart::MAX_MEMBERS];
            }
            $out[] = $entry;
        }

        return $out;
    }

    /**
     * Spec 417: the Team Leader boxes, where "Make team" shows: a box on the team level, or a box with no level whose
     * person's role is on the team level. In chart order.
     *
     * @return list<string>
     */
    public static function leaderBoxes(OrgChart $chart): array
    {
        $teamLevel = $chart->org()['team_level'];
        $ids = array_values(array_filter(array_column($chart->boxes(), 'user_id')));
        $roles = [];
        // One read for every box's person; someone who left counts as no one.
        foreach (People::rowsOf($ids) as $id => $row) {
            if (!People::inactive($row['profile']?->status)) $roles[(int) $id] = People::shape($row)['role'];
        }
        $out = [];
        foreach ($chart->boxes() as $box) {
            // Spec 435: a Team box and its slots never make or join a team.
            if ($chart->isTeamCard($box['id']) || $chart->slotOf($box['id']) !== null) continue;
            $level = $chart->meta($box['id'])['level'];
            $byRole = $level === null && $box['user_id'] !== null && $chart->roleLevel($roles[$box['user_id']] ?? null) === $teamLevel;
            if ($level === $teamLevel || $byRole) $out[] = $box['id'];
        }

        return $out;
    }

    // ---- the changes (each one write). Each returns [the chart, its version]; the editor's checks run in the lock ----

    /**
     * POST boxes. Spec 419b: the new box gets the level right below its parent's level (none at the top, under a box
     * with no level, or under the last level), and an optional `user_id` puts a person in it in the same write (as Fill:
     * an active person of the company; someone in another box moves here, their box stays, vacant).
     *
     * @return array{0: OrgChart, 1: int}
     */
    public static function add(string $co, array $body, ChartEditor $editor): array
    {
        // Spec 435: "Add a box" asks for the kind first: a Person box (as before; no kind, or "person") or a Team box.
        $kind = $body['kind'] ?? OrgChart::KIND_PERSON;
        if ($kind !== OrgChart::KIND_PERSON && $kind !== OrgChart::KIND_TEAM) throw IdentityError::invalid(self::KIND_SHAPE);
        if ($kind === OrgChart::KIND_TEAM) return self::addTeamCard($co, $body, $editor);
        $parent = self::parentId($body['parent_id'] ?? null);
        $withPerson = ($body['user_id'] ?? null) !== null;

        return self::change($co, $body, function (OrgChart $c) use ($co, $body, $parent, $editor, $withPerson) {
            $editor->parent($c, $parent);
            $person = $withPerson ? self::eligible($co, $body['user_id']) : null;
            $next = $c->addBox($body['title'] ?? null, $parent, $body['add_key'] ?? null);
            $id = $next->lastAdded();
            if ($id === null) return $next; // the same add again
            $level = self::levelBelow($c, $parent);
            if ($level !== null) $next = $next->setBoxLevel($id, $level);
            if ($person !== null) {
                [$pid, $name] = $person;
                $from = $next->boxOf($pid);
                if ($from !== null) {
                    $editor->box($c, (string) $from['id']);
                    $next = $next->move($pid, $id);
                } else {
                    $next = $next->put($id, $pid, $name);
                }
            }

            // Spec 419: a 7th box under a team is refused.
            return TeamRoster::capped($c, $next, $id);
        });
    }

    public const KIND_SHAPE = 'Send kind "person" or "team".';
    public const CARD_SHAPE = 'Send a Team box as kind "team", title, parent_id, add_key and team {name, pages}; it has no person.';
    /** Spec 435, the owner's rule: what a Team Leader may not do in their own Team box's slots. */
    public const LEADER_MEMBERS_ONLY = 'A Team Leader can only add or remove members.';
    public const LEADER_AVAILABLE_ONLY = 'A Team Leader can only add people who are not on the chart yet.';
    public const SLOT_SHAPE = 'Send slot as {"role": "leader" or "member", "box_id": the slot\'s box or null, and "user_id": a person or null, or "title": the slot\'s title ("" for none)}.';
    /** Spec 439: what a Team Leader may not do with the titles of their own Team box's slots. */
    public const LEADER_TITLES_MEMBERS = 'A Team Leader can only change the titles of members.';

    /**
     * Spec 435 POST boxes with `kind: "team"`: a Team box under `parent_id`, with `title` (default: the team's name) and
     * `team` {name, pages} (pages as Make team takes them; default none). Rights of a team made there (the CEO and the
     * Owner, or the branch's editor under their box): others get the team-rights refusal. A page of another team asks
     * first (422 `pages_held`) unless `confirm_move: true`. Teams don't nest, as every team.
     *
     * @return array{0: OrgChart, 1: int}
     */
    private static function addTeamCard(string $co, array $body, ChartEditor $editor): array
    {
        $parent = self::parentId($body['parent_id'] ?? null);
        $raw = $body['team'] ?? [];
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw)) || array_diff(array_keys($raw), ['name', 'pages']) !== [] || ($body['user_id'] ?? null) !== null) {
            throw IdentityError::invalid(self::CARD_SHAPE);
        }
        $pages = TeamPages::companyPages($co);
        $confirm = ($body['confirm_move'] ?? false) === true;

        return self::change($co, $body, function (OrgChart $c) use ($body, $raw, $parent, $editor, $pages, $confirm) {
            $editor->parent($c, $parent);
            $team = OrgChart::team(['name' => $raw['name'] ?? $body['title'] ?? $c->defaultTeamName(), 'pages' => $raw['pages'] ?? []], $pages);
            $next = $c->addTeamCard($body['title'] ?? $team['name'], $parent, $body['add_key'] ?? null, $team, $pages);
            $id = $next->lastAdded();
            if ($id === null) return $next; // the same add again
            try {
                $editor->organize($next, $id);
            } catch (IdentityError $e) {
                throw $e->errorCode === 'forbidden' ? new IdentityError('forbidden', self::TEAM_RIGHTS) : $e;
            }
            $holders = $c->holders($pages);
            $editor->pages($next, $team, $holders, $id);
            if ($team['pages'] !== OrgChart::ALL_PAGES) {
                $moves = [];
                foreach ($team['pages'] as $name) {
                    $holder = $holders[\App\Support\Company::pageKey($name)] ?? null;
                    if ($holder !== null) $moves[] = ['page' => $name, 'box_id' => $holder, 'team' => $c->meta($holder)['team']['name'] ?? ''];
                }
                if ($moves !== [] && !$confirm) throw self::pagesHeld($moves);
            }

            return $next;
        });
    }

    /**
     * Spec 435 PATCH a Team box with `slot` {role, box_id, user_id}: box_id null with a person fills a new slot of that
     * role; a slot's box_id with a person changes who sits there; with user_id null the slot goes ("Remove from team",
     * the person back in People not on the chart). Rights of a team change on the Team box. A person already in a box
     * (a slot of any team, or any other box) is refused as the team form refuses them: take them out of it first.
     *
     * The owner's rule: a Team Leader of this Team box (in one of its leader slots), without those rights, may do two
     * things only, both on member slots: fill an empty member slot with someone not on the chart at all, and empty a
     * member slot. Never a leader slot, someone from another box or team, or a direct swap (remove, then add).
     *
     * @return array{0: OrgChart, 1: int}
     */
    private static function slot(string $co, string $box, array $body, ChartEditor $editor): array
    {
        $s = $body['slot'];
        if (!is_array($s) || array_is_list($s) || array_diff(array_keys($s), ['role', 'box_id', 'user_id', 'title']) !== []
            || array_key_exists('user_id', $s) === array_key_exists('title', $s)
            || !in_array($s['role'] ?? null, [OrgChart::SLOT_LEADER, OrgChart::SLOT_MEMBER], true)) {
            throw IdentityError::invalid(self::SLOT_SHAPE);
        }
        $slotBox = $s['box_id'] ?? null;
        if ($slotBox !== null && (!is_string($slotBox) || preg_match(OrgChart::ID, $slotBox) !== 1)) throw IdentityError::invalid(self::SLOT_SHAPE);
        if (array_key_exists('title', $s)) return self::slotTitle($co, $box, $body, $s, $editor);
        if ($slotBox === null && $s['user_id'] === null) throw IdentityError::invalid(self::SLOT_SHAPE);

        return self::change($co, $body, function (OrgChart $c) use ($co, $box, $s, $slotBox, $editor) {
            if ($c->box($box) === null) throw new BoxMissing();
            if (!$c->isTeamCard($box)) throw new ChartRefused(OrgChart::NOT_A_CARD);
            $leaderOnly = false;
            try {
                $editor->organize($c, $box);
            } catch (IdentityError $e) {
                if ($e->errorCode !== 'forbidden') throw $e;
                if ($editor->ledCard($c) !== $box) throw new IdentityError('forbidden', self::TEAM_RIGHTS);
                $leaderOnly = true;
            }
            if ($slotBox !== null && $c->box($slotBox) === null) throw new ChartRefused(OrgChart::NO_SLOT);
            if ($leaderOnly) {
                if ($s['role'] !== OrgChart::SLOT_MEMBER) throw new IdentityError('forbidden', self::LEADER_MEMBERS_ONLY);
                if ($s['user_id'] !== null && $slotBox !== null && $c->box($slotBox)['user_id'] !== null) throw new IdentityError('forbidden', self::LEADER_MEMBERS_ONLY);
            }
            if ($s['user_id'] === null) return $c->setSlot($box, $s['role'], $slotBox, null);
            [$id, $name] = self::eligible($co, $s['user_id']);
            $at = $c->boxOf($id);
            if ($leaderOnly && $at !== null) throw new IdentityError('forbidden', self::LEADER_AVAILABLE_ONLY);
            if ($at !== null && (string) $at['id'] !== $slotBox) throw new ChartRefused(self::placed($c, $at, $name));

            return $c->setSlot($box, $s['role'], $slotBox, $id, $name);
        });
    }

    /**
     * Spec 439 PATCH a Team box with `slot` {role, box_id, title}: the title of that slot box (the line under its
     * person's name on the card); "" (or only spaces) for none, the card then showing the person's role. Rights: those
     * of a change of the slot box today (a team change on the Team box); the team's own Team Leader without them, the
     * titles of its member slots only.
     *
     * @param  array{role: string, box_id: ?string, title: mixed}  $s
     * @return array{0: OrgChart, 1: int}
     */
    private static function slotTitle(string $co, string $box, array $body, array $s, ChartEditor $editor): array
    {
        if ($s['box_id'] === null || !is_string($s['title'])) throw IdentityError::invalid(self::SLOT_SHAPE);

        return self::change($co, $body, function (OrgChart $c) use ($box, $s, $editor) {
            if ($c->box($box) === null) throw new BoxMissing();
            if (!$c->isTeamCard($box)) throw new ChartRefused(OrgChart::NOT_A_CARD);
            try {
                $editor->organize($c, $box);
            } catch (IdentityError $e) {
                if ($e->errorCode !== 'forbidden') throw $e;
                if ($editor->ledCard($c) !== $box) throw new IdentityError('forbidden', self::TEAM_RIGHTS);
                if ($s['role'] !== OrgChart::SLOT_MEMBER) throw new IdentityError('forbidden', self::LEADER_TITLES_MEMBERS);
            }

            return $c->setSlotTitle($box, $s['role'], $s['box_id'], $s['title']);
        });
    }

    /**
     * Spec 435: why someone already in a box can't go into a slot (the team form's refusals): a slot of a team names the
     * team; any other box its title.
     */
    private static function placed(OrgChart $c, array $at, string $name): string
    {
        $slot = $c->slotOf((string) $at['id']);
        if ($slot === null) return $name . ' is in the box "' . $at['title'] . '". Take them out of it first.';
        $team = $c->meta($slot['team'])['team']['name'] ?? '';

        return $name . ' is ' . ($slot['role'] === OrgChart::SLOT_LEADER ? 'a Team Leader' : 'a member') . ' of the team "' . $team . '". Change that team first.';
    }

    /** Spec 419b: the level right below $parent's level in the company's list; null when there is none. */
    private static function levelBelow(OrgChart $c, ?string $parent): ?string
    {
        if ($parent === null || !$c->hasOrg()) return null;
        $i = $c->levelIndex($c->meta($parent)['level']);

        return $i === null ? null : ($c->org()['levels'][$i + 1]['id'] ?? null);
    }

    public const LAYOUT_FULL = 'Send at most 500 places at a time: a chart has at most 500 boxes.';
    public const LAYOUT_SHAPE = 'Send positions as {"<box id>": {"x": number, "y": number} or null}, or reset: true.';

    /**
     * Spec 419b PUT layout: {positions: {box id: {x, y} | null}} saves where boxes were dragged (null: back to the
     * automatic layout), or {reset: true} ("Tidy up") clears every saved place the actor may change. Owner, CEO, Admin:
     * any box; a branch editor: only boxes strictly below their own box (any other: 403, nothing saved). Not logged;
     * a Tidy up that clears something writes one history row (`layout_reset`).
     *
     * @return array{0: OrgChart, 1: int}
     */
    public static function layout(string $co, array $body, ChartEditor $editor): array
    {
        $reset = ($body['reset'] ?? false) === true;
        $clean = [];
        if (!$reset) {
            $positions = $body['positions'] ?? null;
            if (!is_array($positions) || $positions === [] || array_is_list($positions)) throw IdentityError::invalid(self::LAYOUT_SHAPE);
            // Spec 419b-2 B4: at most one place per box a chart can hold.
            if (count($positions) > OrgChart::MAX_LAYOUT) throw IdentityError::invalid(self::LAYOUT_FULL);
            foreach ($positions as $id => $p) $clean[(string) $id] = $p === null ? null : self::position($p, self::LAYOUT_SHAPE);
        }

        return self::change($co, $body, function (OrgChart $c) use ($co, $reset, $clean, $editor) {
            $mine = $editor->managesBoxes() ? null : $editor->branchBox($c);
            if (!$editor->managesBoxes() && $mine === null) throw new IdentityError('forbidden');
            $layout = $c->layout();
            if ($reset) {
                $keep = $mine === null ? [] : array_filter($layout, fn ($p, $id) => !in_array($mine, $c->above((string) $id), true), ARRAY_FILTER_USE_BOTH);
                if ($keep === $layout) return $c;
                ChartLog::write($co, ChartLog::KIND_CHART, 'layout_reset', null, null, null, null, null, $mine === null ? [] : [$mine]);

                return $c->setLayout($keep);
            }
            foreach ($clean as $id => $p) {
                if ($c->box($id) === null) throw new ChartRefused(OrgChart::LAYOUT_BOX);
                $editor->box($c, $id);
                if ($p === null) unset($layout[$id]);
                else $layout[$id] = $p;
            }

            return $c->setLayout($layout);
        });
    }

    /** Spec 419b: one saved place {x, y} (numbers), as whole canvas units within MAX_POSITION; else 422 `invalid`. */
    private static function position(mixed $p, string $message): array
    {
        $coord = fn (mixed $n) => is_int($n) || (is_float($n) && is_finite($n));
        $clamp = fn (int|float $n) => (int) max(-OrgChart::MAX_POSITION, min(OrgChart::MAX_POSITION, round($n)));
        if (!is_array($p) || array_keys($p) !== ['x', 'y'] && array_keys($p) !== ['y', 'x'] || !$coord($p['x']) || !$coord($p['y'])) {
            throw IdentityError::invalid($message);
        }

        return ['x' => $clamp($p['x']), 'y' => $clamp($p['y'])];
    }

    public const POSITION_SHAPE = 'Send position as {"x": number, "y": number}, only with parent_id: null.';

    /**
     * Spec 419b amendment 1: the `position` of "Delete line" (parent_id null): where the box is drawn, kept in the same
     * write; null when the call has none. With any other parent_id: 422 `invalid`.
     */
    private static function unlinkPosition(array $body): ?array
    {
        if (!array_key_exists('position', $body)) return null;
        if (!array_key_exists('parent_id', $body) || $body['parent_id'] !== null) throw IdentityError::invalid(self::POSITION_SHAPE);

        return self::position($body['position'], self::POSITION_SHAPE);
    }

    /** The box's saved place set to $at (after its line was deleted). */
    private static function keepAt(OrgChart $c, string $box, ?array $at, ChartEditor $editor, OrgChart $start): OrgChart
    {
        if ($at === null) return $c;
        $editor->box($start, $box);
        $layout = $c->layout();
        $layout[$box] = $at;

        return $c->setLayout($layout);
    }

    /** The keys of a PATCH of a box; exactly one per call. */
    public const PATCH_KEYS = ['title', 'parent_id', 'user_id', 'level', 'team', 'slot'];

    /**
     * PATCH a box: exactly one of title (rename), parent_id (move under), user_id (fill; null empties it), and since
     * spec 389 level (the box's level; null: none) or team ({name, pages: "all" | [page names]}; null removes it, with
     * `confirm_move: true` to take pages from another team).
     *
     * @return array{0: OrgChart, 1: int}
     */
    public static function patch(string $co, string $box, array $body, ChartEditor $editor): array
    {
        $box = self::boxId($box);
        if (($body['save'] ?? false) === true) return self::save($co, $box, $body, $editor);
        $given = array_values(array_filter(self::PATCH_KEYS, fn ($k) => array_key_exists($k, $body)));
        if (count($given) !== 1) throw IdentityError::invalid('Send exactly one of title, parent_id, user_id, level or team.');

        return match ($given[0]) {
            'title' => self::change($co, $body, function (OrgChart $c) use ($box, $body, $editor) {
                $editor->box($c, $box);

                return $c->rename($box, $body['title']);
            }),
            'parent_id' => self::reparent($co, $box, $body, $editor),
            'user_id' => $body['user_id'] === null
                ? self::change($co, $body, function (OrgChart $c) use ($box, $editor) {
                    $editor->box($c, $box);

                    return $c->takeOut($box);
                })
                : self::change($co, $body, function (OrgChart $c) use ($co, $box, $body, $editor) {
                    $editor->box($c, $box);
                    [$id, $name] = self::eligible($co, $body['user_id']);

                    return TeamRoster::capped($c, self::clearLeft($c, $co, $box)->put($box, $id, $name), $box);
                }),
            'level' => self::change($co, $body, function (OrgChart $c) use ($box, $body, $editor) {
                $editor->organize($c, $box);
                $editor->level($c, $body['level']);

                return $c->setBoxLevel($box, $body['level']);
            }),
            'team' => self::team($co, $box, $body, $editor),
            'slot' => self::slot($co, $box, $body, $editor),
        };
    }

    /** @return array{0: OrgChart, 1: int} */
    private static function reparent(string $co, string $box, array $body, ChartEditor $editor): array
    {
        $parent = self::parentId($body['parent_id']);
        $at = self::unlinkPosition($body);

        return self::change($co, $body, fn (OrgChart $c) => self::keepAt(self::moveBox($c, $box, $parent, $editor), $box, $at, $editor, $c));
    }

    /**
     * A box (and everything under it) under $parent; null deletes its line up (spec 419: it becomes not connected).
     * A team's first box moves with its second Team Leader box; a box moved into a team never makes it more than 6 staff.
     * Spec 419b amendment 1: a box on the team level dropped on a Team Leader box of a team joins that team as co-leader.
     */
    private static function moveBox(OrgChart $c, string $box, ?string $parent, ChartEditor $editor): OrgChart
    {
        $editor->box($c, $box);
        if ($parent === null) $editor->unlink($c, $box);
        else $editor->parent($c, $parent);
        // Spec 435: nothing is dropped into a Team box or a slot (its people go in through the slots), and a slot stays.
        if ($c->box($box) !== null && ($c->slotOf($box) !== null || ($parent !== null && $c->box($parent) !== null && ($c->isTeamCard($parent) || $c->slotOf($parent) !== null)))) {
            $c->reparent($box, $parent);
        }
        if ($parent !== null && $c->box($box) !== null && $c->box($parent) !== null && $c->leadOf($parent) !== null && self::onTeamLevel($c, $box)) {
            return self::coLeader($c, $box, $c->leadOf($parent), $editor);
        }
        $next = $c->reparent($box, $parent);
        if ($c->leadOf($box) === $box) {
            foreach (array_slice($c->leadersOf($box), 1) as $joiner) {
                $editor->box($c, $joiner);
                $next = $next->reparent($joiner, $parent);
            }
        }

        return TeamRoster::capped($c, $next, $box);
    }

    /**
     * Spec 419b amendment 1: box $box becomes one more Team Leader box of the team of $lead (as "Join an existing team"):
     * beside its first box (under the same boss), its saved place dropped. Refused with "<Team> already has 2 leaders.",
     * or when it holds a team itself or a team is below it. The rights of a team change: the box and the team's first box
     * in the actor's branch.
     */
    private static function coLeader(OrgChart $c, string $box, string $lead, ChartEditor $editor): OrgChart
    {
        if (in_array($box, $c->leadersOf($lead), true)) return $c;
        // Spec 419b-2 B2: someone without team rights (an Admin, or outside the branch) hears why, not a bare 403.
        try {
            $editor->organize($c, $box);
            $editor->organize($c, $lead);
        } catch (IdentityError $e) {
            throw $e->errorCode === 'forbidden' ? new IdentityError('forbidden', self::TEAM_RIGHTS) : $e;
        }
        $up = $c->box($lead)['parent_id'];
        $editor->parent($c, $up);
        $next = $c->reparent($box, $up)->setTeam($box, ['join' => $lead], []);
        $layout = $next->layout();
        if (isset($layout[$box])) {
            unset($layout[$box]);
            $next = $next->setLayout($layout);
        }

        return TeamRoster::capped($c, $next, $box);
    }

    /** Spec 419b-2 B2: the refusal of a team change (a co-leader drop) by someone without team rights. */
    public const TEAM_RIGHTS = "Only the CEO, Owner or the branch's editor can change teams.";

    /** Spec 419b amendment 1: the box's own level, else its (active) person's role's, is the team level. */
    private static function onTeamLevel(OrgChart $c, string $box): bool
    {
        if (!$c->hasOrg()) return false;
        $level = $c->meta($box)['level'];
        $user = $c->box($box)['user_id'];
        if ($level === null && $user !== null) {
            $row = People::rowsOf([$user])[$user] ?? null;
            if ($row !== null && !People::inactive($row['profile']?->status)) $level = $c->roleLevel(People::shape($row)['role']);
        }

        return $level !== null && $level === $c->org()['team_level'];
    }

    /** Spec 419: the keys of the box panel's one Save. */
    public const SAVE_KEYS = ['title', 'parent_id', 'level', 'user_id'];

    /**
     * Spec 419: the box panel's one Save: any of title, parent_id (null: not connected), level and user_id (null: empty
     * the box; a person in another box moves here and their box stays, vacant; someone else in this box is taken out
     * first), with `save: true`, in one write: all or nothing. A field equal to the box's current value is no change.
     *
     * @return array{0: OrgChart, 1: int}
     */
    private static function save(string $co, string $box, array $body, ChartEditor $editor): array
    {
        $given = array_values(array_filter(self::SAVE_KEYS, fn ($k) => array_key_exists($k, $body)));
        if ($given === [] || array_key_exists('team', $body)) throw IdentityError::invalid('Send one or more of title, parent_id, level and user_id.');
        $parent = in_array('parent_id', $given, true) ? self::parentId($body['parent_id']) : null;
        $person = in_array('user_id', $given, true) && $body['user_id'] !== null ? $body['user_id'] : null;
        $at = self::unlinkPosition($body);

        return self::change($co, $body, function (OrgChart $c) use ($co, $box, $body, $given, $parent, $person, $editor, $at) {
            if ($c->box($box) === null) throw new BoxMissing();
            $start = $c;
            if (in_array('title', $given, true) && $body['title'] !== $c->box($box)['title']) {
                $editor->box($start, $box);
                $c = $c->rename($box, $body['title']);
            }
            if (in_array('parent_id', $given, true) && $parent !== $c->box($box)['parent_id']) {
                $c = self::moveBox($c, $box, $parent, $editor);
            }
            $c = self::keepAt($c, $box, $at, $editor, $start);
            if (in_array('level', $given, true) && $body['level'] !== $c->meta($box)['level']) {
                $editor->organize($start, $box);
                $editor->level($start, $body['level']);
                $c = $c->setBoxLevel($box, $body['level']);
            }
            if (in_array('user_id', $given, true)) {
                $now = $c->box($box)['user_id'];
                if ($person === null) {
                    if ($now !== null) {
                        $editor->box($start, $box);
                        $c = $c->takeOut($box);
                    }
                } else {
                    [$id, $name] = self::eligible($co, $person);
                    if ($id !== $now) {
                        $editor->box($start, $box);
                        if ($now !== null) $c = $c->takeOut($box);
                        $from = $c->boxOf($id);
                        if ($from !== null) {
                            $editor->box($start, (string) $from['id']);
                            $c = $c->move($id, $box);
                        } else {
                            $c = $c->put($box, $id, $name);
                        }
                    }
                }
            }

            return TeamRoster::capped($start, $c, $box);
        });
    }

    /**
     * Spec 389: a box's team. Pages another team holds are refused with 422 `pages_held` (which page, which team) unless
     * the call says `confirm_move: true`; then they move.
     *
     * @return array{0: OrgChart, 1: int}
     */
    private static function team(string $co, string $box, array $body, ChartEditor $editor): array
    {
        $pages = TeamPages::companyPages($co);
        $confirm = ($body['confirm_move'] ?? false) === true;
        // Spec 417 amendment 1: the team card's form ({name, pages, oics, staff, under?}) and "Remove team" (null with
        // `release: true`: the team's boxes go, its people are back in "Not in a box").
        if (is_array($body['team']) && array_key_exists('oics', $body['team'])) return self::roster($co, $box, $body, $editor, $pages, $confirm);
        if ($body['team'] === null && ($body['release'] ?? false) === true) {
            return self::change($co, $body, function (OrgChart $c) use ($box, $editor, $pages) {
                if ($c->box($box) === null) throw new BoxMissing();

                return TeamRoster::release($c, $editor, $box, $pages);
            });
        }

        return self::change($co, $body, function (OrgChart $c) use ($box, $body, $editor, $pages, $confirm) {
            $editor->organize($c, $box);
            if ($c->box($box) === null) throw new BoxMissing();
            // Spec 435: "Remove team" on a Team box: the Team box goes with its slots (as "Remove the box").
            if ($body['team'] === null && $c->isTeamCard($box)) return $c->remove($box, null, $pages);
            $team = OrgChart::team($body['team'], $pages);
            // Spec 417: a joined Team Leader box changes the team it joined (its first box holds the pages); joining a team
            // is the Manager's only when that team's first box is in their part of the chart too.
            $target = $c->leadOf($box) ?? $box;
            if ($target !== $box && $team !== null) $editor->organize($c, $target);
            if (isset($team['join'])) {
                $lead = $c->box($team['join']) === null ? null : $c->leadOf($team['join']);
                if ($lead !== null) $editor->organize($c, $lead);

                return $c->setTeam($box, $team, $pages);
            }
            // Spec 419: a new team only on a box with at most 6 boxes under it (its staff).
            if ($team !== null && $c->leadOf($box) === null) TeamRoster::fits($c, $box);
            $holders = $c->holders($pages);
            $editor->pages($c, $team, $holders, $target);
            if ($team !== null && $team['pages'] !== OrgChart::ALL_PAGES) {
                $moves = [];
                foreach ($team['pages'] as $name) {
                    $holder = $holders[\App\Support\Company::pageKey($name)] ?? null;
                    if ($holder !== null && $holder !== $target) $moves[] = ['page' => $name, 'box_id' => $holder, 'team' => $c->meta($holder)['team']['name'] ?? ''];
                }
                if ($moves !== [] && !$confirm) throw self::pagesHeld($moves);
            }

            return $c->setTeam($box, $team, $pages);
        });
    }

    /**
     * Spec 417 amendment 1: the team card's one save (TeamRoster::save): name, pages, 1 or 2 Marketing OICs and up to 6
     * marketing staff, from the company's active people.
     *
     * @param  array<string, string>  $pages
     * @return array{0: OrgChart, 1: int}
     */
    private static function roster(string $co, string $box, array $body, ChartEditor $editor, array $pages, bool $confirm): array
    {
        $raw = $body['team'];

        return self::change($co, $body, function (OrgChart $c) use ($co, $box, $raw, $editor, $pages, $confirm) {
            if ($c->box($box) === null) throw new BoxMissing();
            $team = OrgChart::team(['name' => $raw['name'] ?? null, 'pages' => $raw['pages'] ?? []], $pages);
            [$oics, $staff] = TeamRoster::people($raw);
            $names = [];
            foreach ([...$oics, ...$staff] as $id) $names[$id] = self::eligible($co, $id)[1];
            $held = function (OrgChart $c, string $lead, array $team) use ($pages, $confirm) {
                if ($team['pages'] === OrgChart::ALL_PAGES) return;
                $holders = $c->holders($pages);
                $moves = [];
                foreach ($team['pages'] as $name) {
                    $holder = $holders[\App\Support\Company::pageKey($name)] ?? null;
                    if ($holder !== null && $holder !== $lead) $moves[] = ['page' => $name, 'box_id' => $holder, 'team' => $c->meta($holder)['team']['name'] ?? ''];
                }
                if ($moves !== [] && !$confirm) throw self::pagesHeld($moves);
            };

            return TeamRoster::save($c, $editor, $box, ($raw['under'] ?? false) === true, $team, $oics, $staff, $names, $pages, $held);
        });
    }

    /** @param list<array{page: string, box_id: string, team: string}> $moves */
    private static function pagesHeld(array $moves): IdentityError
    {
        $teams = array_values(array_unique(array_column($moves, 'team')));
        $message = count($moves) === 1
            ? '"' . $moves[0]['page'] . '" is in the team "' . $moves[0]['team'] . '". Move it to this team?'
            : count($moves) . ' pages are in other teams (' . implode(', ', array_map(fn ($t) => '"' . $t . '"', $teams)) . '). Move them to this team?';

        return new IdentityError('pages_held', $message, ['held' => $moves]);
    }

    /** Spec 411 amendment 2: the claim's refusal of a page that is another company's. */
    public const CLAIM_OTHER_COMPANY = 'This page belongs to another company.';

    /**
     * Spec 411 amendment 2: a Page the actor connected on the bot joins the actor's team. Body {facebook_page_id, name}
     * (+ `version`, checked when sent). The page is named by the company's page list when its id is there (the list's
     * name); else by the given name, unless a page with that id or name is another company's (422 chart_refused). In the
     * lock: the actor's team is the nearest team box at or above their box. Added only when the actor has a team, the
     * team lists its pages (not "all pages") and no team holds the page (listed, or a company page of an "all pages"
     * team); otherwise nothing changes. Idempotent.
     *
     * @return array{0: OrgChart, 1: int, 2: array{added: bool, reason?: string, team_box_id: ?string}}
     */
    public static function claim(string $co, int $actorId, array $body): array
    {
        $id = \App\Services\MetaAds\AdPages::clean(is_string($body['facebook_page_id'] ?? null) || is_int($body['facebook_page_id'] ?? null) ? $body['facebook_page_id'] : null);
        if ($id === null || preg_match('/^\d{1,32}$/D', $id) !== 1) throw IdentityError::invalid('Send the Facebook page id (digits).');
        $given = $body['name'] ?? null;
        if (!is_string($given) || !mb_check_encoding($given, 'UTF-8')) throw IdentityError::invalid('Send the page name (1 to 255 characters).');
        $given = preg_replace('/\s+/u', ' ', trim($given));
        if ($given === '' || mb_strlen($given) > TeamPages::MAX_NAME || preg_match('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', $given) === 1) {
            throw IdentityError::invalid('Send the page name (1 to 255 characters).');
        }

        $pages = TeamPages::companyPages($co);
        $name = null;
        foreach (TeamPages::companyPageIds($co) as $key => $ids) {
            if (in_array($id, $ids, true)) $name = $pages[(string) $key] ?? null;
        }
        if ($name === null) {
            // Not (yet) in the company's page list: never another company's page, by its id or its name.
            $known = \App\Models\BotcakeChat::pageMap()[$id] ?? null;
            if ($known !== null && \App\Support\Company::ofPage((string) $known) !== $co) throw new IdentityError('chart_refused', self::CLAIM_OTHER_COMPANY);
            $tag = \App\Support\Company::tagOf($given);
            if ($tag !== null && $tag !== $co) throw new IdentityError('chart_refused', self::CLAIM_OTHER_COMPANY);
            $name = $pages[\App\Support\Company::pageKey($given)] ?? $given;
        }
        $key = \App\Support\Company::pageKey($name);
        ChartLog::actAs($actorId);

        $result = null;
        [$chart, $version] = self::change($co, $body, function (OrgChart $c) use ($actorId, $name, $key, $pages, &$result) {
            $box = $c->boxOf($actorId);
            $team = $box === null ? null : $c->teamBoxOf((string) $box['id']);
            if ($team === null) {
                $result = ['added' => false, 'reason' => 'no_team', 'team_box_id' => null];

                return $c;
            }
            if ($c->meta($team)['team']['pages'] === OrgChart::ALL_PAGES) {
                $result = ['added' => false, 'reason' => 'all_pages', 'team_box_id' => $team];

                return $c;
            }
            $holder = $c->listedBy($key) ?? $c->holders($pages)[$key] ?? null;
            if ($holder !== null) {
                $result = ['added' => false, 'reason' => 'held', 'team_box_id' => $holder];

                return $c;
            }
            $result = ['added' => true, 'team_box_id' => $team];

            return $c->addTeamPage($team, $name);
        }, true);

        return [$chart, $version, $result];
    }

    /** @return array{0: OrgChart, 1: int} */
    public static function remove(string $co, string $box, array $body, ChartEditor $editor): array
    {
        $box = self::boxId($box);

        return self::change($co, $body, function (OrgChart $c) use ($co, $box, $editor) {
            // Unlike the bot's chart (a box already gone is no change), a box not in this company's chart is 404: the
            // version check has already refused a stale double submit.
            if ($c->box($box) === null) throw new BoxMissing();
            $editor->box($c, $box);
            // Spec 419: the boxes under it move up to its boss; a team on it is removed (pages in no team) unless a
            // second Team Leader box carries it on. That is a team change: the same check as "Remove team".
            if ($c->meta($box)['team'] !== null) $editor->organize($c, $box);
            $occupant = $c->box($box)['user_id'];

            return $c->remove($box, $occupant === null ? null : self::nameOf($occupant), TeamPages::companyPages($co));
        });
    }

    /**
     * POST moves: a person from their box to another vacant box.
     *
     * @return array{0: OrgChart, 1: int}
     */
    public static function move(string $co, array $body, ChartEditor $editor): array
    {
        $to = self::boxId($body['box_id'] ?? null);

        return self::change($co, $body, function (OrgChart $c) use ($co, $to, $body, $editor) {
            [$id] = self::eligible($co, $body['user_id'] ?? null);
            $from = $c->boxOf($id);
            if ($from !== null) $editor->box($c, (string) $from['id']);
            $editor->box($c, $to);

            return TeamRoster::capped($c, self::clearLeft($c, $co, $to)->move($id, $to), $to);
        });
    }

    /**
     * Spec 389: the levels ({levels: [{id?, name, team?}]}) or the role map ({roles: {role: level id | null}}), Owner
     * and CEO only.
     *
     * @return array{0: OrgChart, 1: int}
     */
    public static function levels(string $co, array $body, ChartEditor $editor): array
    {
        return self::change($co, $body, function (OrgChart $c) use ($body, $editor) {
            $editor->levels();

            return $c->setLevels($body['levels'] ?? null);
        });
    }

    /** @return array{0: OrgChart, 1: int} */
    public static function roles(string $co, array $body, ChartEditor $editor): array
    {
        // Spec 419: {roles?, see_all?}: the role map and/or each role's "Sees all pages" ({role: bool}), in one write.
        if (!array_key_exists('roles', $body) && !array_key_exists('see_all', $body)) throw IdentityError::invalid('Send roles or see_all.');

        return self::change($co, $body, function (OrgChart $c) use ($co, $body, $editor) {
            $editor->levels();
            if (array_key_exists('see_all', $body)) RolePageAccess::set($co, $body['see_all']);

            return array_key_exists('roles', $body) ? $c->setRoles($body['roles']) : $c;
        });
    }

    /**
     * PUT chart, mode import: a whole chart into an empty one (the bot's one-time migration).
     *
     * @return array{0: OrgChart, 1: int}
     */
    public static function import(string $co, array $body): array
    {
        if (($body['mode'] ?? null) !== 'import') throw IdentityError::invalid('Send mode "import".');

        return self::change($co, $body, function (OrgChart $c) use ($co, $body) {
            if ($c->boxes() !== []) throw new ChartRefused(self::IMPORT_EMPTY);
            $given = is_array($body['chart'] ?? null) ? $body['chart'] : [];
            $raw = ['v' => $given['v'] ?? null, 'boxes' => $given['boxes'] ?? null];
            // Spec 389: levels and the role map edited while the chart was empty are kept (no box has meta yet).
            if ($c->hasOrg()) $raw['org'] = ['boxes' => [], 'held' => []] + $c->org();
            $new = OrgChart::parse($raw)->withoutAdds();
            foreach ($new->boxes() as $box) {
                if ($box['user_id'] !== null) self::eligible($co, $box['user_id']);
            }

            return $new;
        });
    }

    /**
     * One change under the lock. $change gets the current chart and returns the next one. Public for the spec 389 seed
     * command, which makes its whole change in one call.
     *
     * @param  Closure(OrgChart): OrgChart  $change
     * @return array{0: OrgChart, 1: int} the chart after the change and its version
     */
    public static function change(string $co, array $body, Closure $change, bool $versionOptional = false): array
    {
        $expected = $body['version'] ?? null;
        if (is_string($expected) && ctype_digit($expected)) $expected = (int) $expected;
        // Spec 411 amendment 2: a write that may come without a version (the claim) is checked only when it has one.
        $anyVersion = $versionOptional && !array_key_exists('version', $body);
        if (!$anyVersion && (!is_int($expected) || $expected < 0)) throw IdentityError::invalid('Send the chart version you edited.');

        try {
            return DB::transaction(function () use ($co, $expected, $change, $anyVersion) {
                DB::table('app_settings')->insertOrIgnore(['key' => self::versionKey($co), 'value' => '0', 'created_at' => now(), 'updated_at' => now()]);
                $version = (int) DB::table('app_settings')->where('key', self::versionKey($co))->lockForUpdate()->value('value');
                $stored = DB::table('app_settings')->where('key', self::chartKey($co))->value('value');
                $chart = OrgChart::fromStored($stored)?->withStoredLayout(DB::table('app_settings')->where('key', self::layoutKey($co))->value('value'));
                if ($chart === null) throw new IdentityError('chart_unreadable');
                if (!$anyVersion && $version !== $expected) throw new IdentityError('stale_chart', null, ['chart' => self::view($chart, $version)]);

                $next = $change($chart);
                $sameChart = $next->toArray() === $chart->toArray();
                $samePlaces = $next->layout() === $chart->layout();
                if ($sameChart && $samePlaces) return [$chart, $version];

                $version++;
                if (!$sameChart) {
                    DB::table('app_settings')->updateOrInsert(['key' => self::chartKey($co)],
                        ['value' => OrgChart::encode($next->toArray()), 'updated_at' => now()]);
                }
                if (!$samePlaces) {
                    $places = $next->layoutJson();
                    if ($places === null) DB::table('app_settings')->where('key', self::layoutKey($co))->delete();
                    else DB::table('app_settings')->updateOrInsert(['key' => self::layoutKey($co)], ['value' => $places, 'updated_at' => now()]);
                }
                DB::table('app_settings')->where('key', self::versionKey($co))->update(['value' => (string) $version, 'updated_at' => now()]);
                // Spec 419 amendment 3: one history row per thing that changed, in the same transaction.
                ChartLog::diff($co, $chart, $next);

                return [$next, $version];
            });
        } catch (ChartTooLarge $e) {
            throw new IdentityError('chart_too_large', $e->getMessage());
        } catch (ChartRefused $e) {
            throw new IdentityError('chart_refused', $e->getMessage());
        } catch (BoxMissing) {
            throw new IdentityError('box_missing');
        }
    }

    /** An active person of $co for a box: [id, name], or a ChartRefused. */
    private static function eligible(string $co, mixed $id): array
    {
        if (!is_int($id) && !(is_string($id) && ctype_digit($id))) throw new ChartRefused(self::CHOOSE_A_PERSON);
        $row = People::find($co, $id);
        if ($row === null || People::inactive($row['profile']?->status)) throw new ChartRefused(self::CHOOSE_A_PERSON);

        return [(int) $row['user']->id, People::shape($row)['name']];
    }

    /** True when the box's person is still an active person of $co (false: "vacant (left)"). */
    public static function seated(string $co, ?int $userId): bool
    {
        if ($userId === null) return false;
        $row = People::find($co, $userId);

        return $row !== null && !People::inactive($row['profile']?->status);
    }

    /** A box whose person left is emptied before it is filled again (D.5). */
    private static function clearLeft(OrgChart $chart, string $co, string $box): OrgChart
    {
        $occupant = $chart->box($box)['user_id'] ?? null;

        return $occupant !== null && !self::seated($co, $occupant) ? $chart->takeOut($box) : $chart;
    }

    private static function nameOf(int $userId): ?string
    {
        $row = People::rowsOf([$userId])[$userId] ?? null;

        return $row === null ? null : People::shape($row)['name'];
    }

    private static function boxId(mixed $id): string
    {
        if (!is_string($id) || preg_match(OrgChart::ID, $id) !== 1) throw new IdentityError('box_missing');

        return $id;
    }

    private static function parentId(mixed $id): ?string
    {
        if ($id === null || $id === '') return null;
        if (!is_string($id) || preg_match(OrgChart::ID, $id) !== 1) throw new IdentityError('chart_refused', OrgChart::NO_PARENT);

        return $id;
    }
}
