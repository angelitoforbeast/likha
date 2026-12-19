<?php

namespace App\Support\OrgChart;

use App\Services\SiteIdentity\People;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 419 amendment 3: the org chart and role history (table `org_change_logs`, append-only). Every chart change is
 * written by OrgChartStore::change as the difference between the chart before and after (one row per thing that
 * changed: a box added, removed or moved, a line drawn or deleted, a person placed or removed, a level, a team made,
 * changed or removed, its pages); the page access switch, a role's "Sees all pages" and a person's role write their own
 * rows. Each row: who, when, the company, what, before -> after, and the boxes above the changed box (`path`), so a
 * branch editor sees only the history of their branch.
 */
final class ChartLog
{
    public const KIND_CHART = 'chart';
    public const KIND_ROLE = 'role';
    public const KIND_SWITCH = 'switch';
    public const KIND_ACCESS = 'role_access';

    public const MAX_TEXT = 4000;
    public const LIMIT = 200;

    /** Who is changing things in this request (set by ChartEditor::of; else the signed-in user). */
    private static ?int $actor = null;

    /** @var \WeakMap<object, bool>|null per connection: the table exists */
    private static ?\WeakMap $table = null;

    public static function actAs(?int $userId): void
    {
        self::$actor = $userId;
    }

    public static function actor(): ?int
    {
        return self::$actor ?? (Auth::id() === null ? null : (int) Auth::id());
    }

    private static function ready(): bool
    {
        $pdo = DB::connection()->getPdo();
        self::$table ??= new \WeakMap();
        // Only a table found is kept (a test database may make it later on the same connection).
        if (isset(self::$table[$pdo])) return true;
        if (!Schema::hasTable('org_change_logs')) return false;
        self::$table[$pdo] = true;

        return true;
    }

    /**
     * One row. $path: the ids of the boxes above the changed box.
     *
     * @param  list<string>  $path
     */
    public static function write(string $co, string $kind, string $action, ?string $subject, ?string $before, ?string $after, ?string $boxId = null, ?int $userId = null, array $path = []): void
    {
        if (!self::ready()) return;
        $actor = self::actor();
        DB::table('org_change_logs')->insert([
            'company' => $co,
            'actor_id' => $actor,
            'actor_name' => $actor === null ? null : self::cut(self::names([$actor])[$actor] ?? null, 255),
            'kind' => $kind,
            'action' => $action,
            'box_id' => $boxId,
            'user_id' => $userId,
            'subject' => self::cut($subject, 255),
            'before' => self::cut($before, self::MAX_TEXT),
            'after' => self::cut($after, self::MAX_TEXT),
            'path' => $path === [] ? null : ',' . implode(',', array_values(array_unique($path))) . ',',
            'created_at' => now(),
        ]);
    }

    /** Spec 439: a History side for a slot with no title of its own. */
    public const NO_TITLE = 'No title';

    /** Every difference between two charts, one row each. */
    public static function diff(string $co, OrgChart $a, OrgChart $b): void
    {
        if (!self::ready()) return;
        $ids = [];
        foreach ([...$a->boxes(), ...$b->boxes()] as $box) {
            if ($box['user_id'] !== null) $ids[] = $box['user_id'];
        }
        $names = self::names(array_values(array_unique($ids)));
        $person = fn (?int $id) => $id === null ? null : ($names[$id] ?? ('Person #' . $id));
        $title = fn (?string $id) => $id === null ? null : ($b->box($id)['title'] ?? $a->box($id)['title'] ?? $id);
        $under = fn (?string $parent) => $parent === null ? 'not connected' : 'under "' . $title($parent) . '"';
        $path = function (string $id) use ($a, $b): array {
            $out = [];
            if ($a->box($id) !== null) array_push($out, ...$a->above($id));
            if ($b->box($id) !== null) array_push($out, ...$b->above($id));

            return array_values(array_unique([$id, ...$out]));
        };
        // The changed box itself is in the path only for what happens to its own content (a branch editor's own box is
        // never "below" them); the above() part decides who sees it.
        $row = fn (string $action, string $id, ?string $before, ?string $after, ?int $user = null) => self::write(
            $co, self::KIND_CHART, $action, $title($id), $before, $after, $id, $user, array_slice($path($id), 1));
        // Spec 435: a Team box's slot, one row per person in or out, named by the team: "Ana Cruz (Team Leader)".
        $seat = function (OrgChart $c, string $id, ?int $user) use ($person): string {
            $role = $c->slotOf($id)['role'] ?? null;

            return ($user === null ? 'Vacant' : $person($user)) . ' (' . ($role === OrgChart::SLOT_LEADER ? 'Team Leader' : 'member') . ')';
        };
        $slotRow = function (string $action, OrgChart $c, string $id, ?string $before, ?string $after, ?int $user) use ($co, $path): void {
            $team = $c->slotOf($id)['team'] ?? null;
            self::write($co, self::KIND_CHART, $action, $team === null ? null : ($c->meta($team)['team']['name'] ?? null), $before, $after, $id, $user, array_slice($path($id), 1));
        };

        foreach ($b->boxes() as $box) {
            $id = $box['id'];
            $old = $a->box($id);
            if ($old === null) {
                if ($b->slotOf($id) !== null) {
                    $slotRow('slot_filled', $b, $id, null, $seat($b, $id, $box['user_id']), $box['user_id']);
                    continue;
                }
                $row('box_added', $id, null, $under($box['parent_id']));
                if ($box['user_id'] !== null) $row('person_placed', $id, null, $person($box['user_id']), $box['user_id']);
                continue;
            }
            // Spec 439: the title as shown, "No title" for a slot with none (its card shows the person's role).
            $was = $a->shownTitle($id);
            $now = $b->shownTitle($id);
            if ($was !== $now) $row('box_renamed', $id, $was === '' ? self::NO_TITLE : $was, $now === '' ? self::NO_TITLE : $now);
            if ($old['parent_id'] !== $box['parent_id']) {
                $action = $old['parent_id'] === null ? 'line_drawn' : ($box['parent_id'] === null ? 'line_deleted' : 'box_moved');
                $row($action, $id, $under($old['parent_id']), $under($box['parent_id']));
            }
            if ($old['user_id'] !== $box['user_id'] && $b->slotOf($id) !== null) {
                $action = $old['user_id'] === null ? 'slot_filled' : ($box['user_id'] === null ? 'slot_emptied' : 'slot_changed');
                $slotRow($action, $b, $id, $old['user_id'] === null ? null : $seat($b, $id, $old['user_id']), $box['user_id'] === null ? null : $seat($b, $id, $box['user_id']), $box['user_id'] ?? $old['user_id']);
            } elseif ($old['user_id'] !== $box['user_id']) {
                $action = $old['user_id'] === null ? 'person_placed' : ($box['user_id'] === null ? 'person_removed' : 'person_changed');
                $row($action, $id, $person($old['user_id']), $person($box['user_id']), $box['user_id'] ?? $old['user_id']);
            }
        }
        foreach ($a->boxes() as $box) {
            if ($b->box($box['id']) !== null) continue;
            if ($a->slotOf($box['id']) !== null) {
                $slotRow('slot_emptied', $a, $box['id'], $seat($a, $box['id'], $box['user_id']), null, $box['user_id']);
                continue;
            }
            // Spec 419b: a box removed with a person in it: the person is out (back in "People not on the chart"), then the box.
            if ($box['user_id'] !== null) $row('person_removed', $box['id'], $person($box['user_id']), null, $box['user_id']);
            $row('box_removed', $box['id'], $under($box['parent_id']) . ($box['user_id'] === null ? '' : ', ' . $person($box['user_id'])), null);
        }

        $level = function (OrgChart $c, ?string $id): ?string {
            if ($id === null) return null;
            foreach ($c->org()['levels'] as $l) {
                if ($l['id'] === $id) return $l['name'];
            }

            return $id;
        };
        $team = function (OrgChart $c, string $id): ?array {
            if ($c->box($id) === null) return null;

            return $c->toArray()['org']['boxes'][$id]['team'] ?? null;
        };
        $pages = fn (array $t) => $t['pages'] === OrgChart::ALL_PAGES ? 'All pages' : (implode(', ', $t['pages']) ?: 'No pages');
        foreach (array_unique([...array_column($a->boxes(), 'id'), ...array_column($b->boxes(), 'id')]) as $id) {
            $id = (string) $id;
            $ma = $a->box($id) === null ? null : $a->meta($id);
            $mb = $b->box($id) === null ? null : $b->meta($id);
            if ($ma !== null && $mb !== null && $ma['level'] !== $mb['level']) $row('level_changed', $id, $level($a, $ma['level']), $level($b, $mb['level']));
            $ta = $team($a, $id);
            $tb = $team($b, $id);
            if ($ta === $tb) continue;
            $joinA = $ta['with'] ?? null;
            $joinB = $tb['with'] ?? null;
            if ($joinA !== null || $joinB !== null) {
                if ($joinB !== null) $row('team_joined', $id, $joinA === null ? null : ($a->meta($joinA)['team']['name'] ?? null), $b->meta($joinB)['team']['name'] ?? null);
                else $row('team_left', $id, $a->meta($joinA)['team']['name'] ?? null, $tb === null ? null : $tb['name']);
                continue;
            }
            if ($ta === null) {
                $row('team_made', $id, null, $tb['name'] . ': ' . $pages($tb));
            } elseif ($tb === null) {
                $row('team_removed', $id, $ta['name'] . ': ' . $pages($ta), null);
            } else {
                if ($ta['name'] !== $tb['name']) $row('team_renamed', $id, $ta['name'], $tb['name']);
                if ($ta['pages'] !== $tb['pages']) $row('team_pages_changed', $id, $pages($ta), $pages($tb));
            }
        }

        $oa = $a->org();
        $ob = $b->org();
        if ($oa['levels'] !== $ob['levels'] || $oa['team_level'] !== $ob['team_level']) {
            $list = fn (array $o) => implode(' > ', array_map(fn ($l) => $l['name'] . ($l['id'] === $o['team_level'] ? ' (teams)' : ''), $o['levels']));
            self::write($co, self::KIND_CHART, 'levels_changed', 'Levels', $list($oa), $list($ob));
        }
        if ($oa['roles'] != $ob['roles']) {
            $list = function (array $o) use ($level, $a, $b): string {
                $out = [];
                foreach ($o['roles'] as $role => $l) $out[] = $role . ': ' . ($level($b, $l) ?? $level($a, $l));
                sort($out);

                return implode(', ', $out) ?: 'None';
            };
            self::write($co, self::KIND_CHART, 'role_levels_changed', 'Roles and levels', $list($oa), $list($ob));
        }
    }

    /**
     * The rows a person may see, newest first: the Owner, the CEO and an Admin (who manages every box) see all; a branch
     * editor the rows of boxes below their own box (and role changes of people there); anyone else none.
     *
     * @return list<array<string, mixed>>
     */
    public static function visible(string $co, ChartEditor $editor, ?OrgChart $chart, ?string $kind = null, int $limit = self::LIMIT): array
    {
        if (!self::ready()) return [];
        $q = DB::table('org_change_logs')->where('company', $co)->orderByDesc('id')->limit(max(1, min($limit, self::LIMIT)));
        if ($kind !== null) $q->where('kind', $kind);
        if (!$editor->managesBoxes()) {
            $mine = $chart === null ? null : $editor->branchBox($chart);
            if ($mine === null) return [];
            $q->where('path', 'like', '%,' . $mine . ',%');
        }

        return $q->get(['id', 'actor_id', 'actor_name', 'kind', 'action', 'box_id', 'user_id', 'subject', 'before', 'after', 'created_at'])
            ->map(fn ($r) => [
                'id' => (int) $r->id, 'at' => $r->created_at === null ? null : \Illuminate\Support\Carbon::parse($r->created_at)->toIso8601String(),
                'actor' => $r->actor_name, 'actor_id' => $r->actor_id === null ? null : (int) $r->actor_id, 'kind' => $r->kind,
                'action' => $r->action, 'label' => self::label($r->action, $r->after), 'box_id' => $r->box_id,
                'user_id' => $r->user_id === null ? null : (int) $r->user_id, 'subject' => $r->subject, 'before' => $r->before, 'after' => $r->after,
            ])->all();
    }

    /** The words the History shows for each action. */
    public const LABELS = [
        'box_added' => 'Box added', 'box_removed' => 'Box removed', 'box_renamed' => 'Box renamed', 'box_moved' => 'Box moved',
        'line_drawn' => 'Line drawn', 'line_deleted' => 'Line deleted', 'person_placed' => 'Person placed',
        'person_removed' => 'Person removed', 'person_changed' => 'Person changed', 'level_changed' => 'Level changed',
        'team_made' => 'Team made', 'team_removed' => 'Team removed', 'team_renamed' => 'Team renamed',
        'team_pages_changed' => 'Team pages changed', 'team_joined' => 'Joined a team', 'team_left' => 'Left a team',
        'levels_changed' => 'Levels changed', 'role_levels_changed' => 'Roles and levels changed',
        'page_access_on' => 'Page access follows the org chart: on', 'page_access_off' => 'Page access follows the org chart: off',
        'sees_all_changed' => 'Sees all pages changed', 'role_changed' => 'Role changed',
        // Spec 419b: "Tidy up" (a box dragged to a place of its own is never logged).
        'layout_reset' => 'Tidied up the layout',
        // Spec 435: a Team box's slots, and the one-time conversion of an old-style team.
        'slot_filled' => 'Added to a team', 'slot_changed' => 'Changed in a team', 'slot_emptied' => 'Removed from a team',
        'team_box_made' => 'Turned into a Team box',
    ];

    /** A row's words: LABELS; spec 419b amendment 1: a box that joined a team, "Joined <Team> as co-leader". */
    public static function label(string $action, ?string $after): string
    {
        if ($action === 'team_joined' && $after !== null && $after !== '') return 'Joined ' . $after . ' as co-leader';

        return self::LABELS[$action] ?? $action;
    }

    /** @return array<int, string> id => name */
    private static function names(array $ids): array
    {
        if ($ids === []) return [];
        $out = [];
        try {
            foreach (People::rowsOf($ids) as $id => $row) $out[(int) $id] = People::shape($row)['name'];
        } catch (\Throwable) {
        }

        return $out;
    }

    private static function cut(?string $text, int $max): ?string
    {
        if ($text === null) return null;

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
    }
}
