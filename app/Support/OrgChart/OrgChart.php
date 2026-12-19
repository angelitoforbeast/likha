<?php

namespace App\Support\OrgChart;

/**
 * Spec 379: a company's org chart, ported from the bot's App\Chart\OrgChart (Forbeast spec 077) so both apps keep the
 * same rules and the same refusal texts. Stored in app_settings `company.<slug>.org_chart`:
 *
 *     {"v":1,"boxes":[{"id","title","parent_id","user_id"}],"adds":[...]}
 *
 * - A box has a title (1 to 80 characters, no line breaks or control characters) and at most one person; `parent_id`
 *   null is directly under the company. Ids are 12 hex characters, made here.
 * - At most 500 boxes, no cycles, a person in at most one box.
 * - `adds` keeps the last 200 add keys, so the same add twice makes one box.
 * Not ported: the bot's `leavers` (its Pages re-assign list). Pure: no database; whether a person may sit in a box is
 * the store's check. Every change returns a new chart validated whole; a broken rule is a ChartRefused and nothing changes.
 *
 * Spec 389: an optional `org` part beside the boxes (never inside a box: the bot reads a box as exactly four keys):
 *
 *     "org": {"levels":[{"id","name"}], "team_level":"<level id>", "roles":{"<role>":"<level id>"},
 *             "boxes":{"<box id>":{"level":"<level id>"|null, "team":{"name","pages":"all"|[page names]}|null}},
 *             "held":{"<page key>":"<box id>"}, "layout":{"<box id>":{"x":int,"y":int}}}
 *
 * - Spec 419b: `layout` (only when a box has one) is where a box was dragged on the canvas; boxes without an entry are
 *   laid out automatically.
 * - Levels are ordered, highest first. The first level sees every page; a level between it and the team level is a
 *   manager level; the team level's boxes hold teams; the team level and those below see their team.
 * - A team sits only on a box of the team level; teams don't nest; a page (by Company::pageKey) is in one team at most;
 *   at most one team holds "all" (every company page no other team lists).
 * - `held`: the team box that last held a page now in no team (for "Managers above where it was last held").
 * Written only once someone edits levels, roles, a box's level or a team: a chart without it is exactly as in 379.
 *
 * Spec 435: a box's meta may also say what kind of box it is, still with no new table and nothing inside the box:
 * - `"kind": "team"`: a Team box. It holds a team (its `team` as above) and no person of its own; its people sit in
 *   its slots. It stays on the team level.
 * - `"slot": "leader" | "member"`: a slot box, directly under a Team box: one person, no boxes under it. A Team box
 *   has at most 2 leader slots and 6 member slots. Slot boxes are real boxes, so a person is still in one place at
 *   most and every team rule (the team box at or above a box) reads them as it reads the boxes under a Team Leader.
 */
final class OrgChart
{
    public const VERSION = 1;
    public const MAX_BOXES = 500;
    public const MAX_TITLE = 80;
    public const MAX_ADDS = 200;
    /** The stored value's limit in bytes, under the app_settings value column (TEXT, 65,535 bytes). */
    public const MAX_BYTES = 60000;

    public const TITLE = 'Write a title of 1 to 80 characters, with no line breaks or control characters.';
    public const FULL = 'The chart can hold at most 500 boxes.';
    public const NO_PARENT = 'Choose a box that is still in the chart.';
    public const CYCLE = "A box can't go under itself or under a box below it.";
    public const HAS_CHILDREN = 'Remove or move the boxes under it first.';
    public const TAKEN = 'This box already has someone. Take them out first.';
    public const NOT_IN_A_BOX = 'This person is in no box yet. Put them in a box instead.';
    public const UNREADABLE = 'The chart could not be read.';
    public const BAD_KEY = 'Something went wrong. Reload the page and try again.';
    public const TOO_LARGE = 'The chart is too large to save. Shorten some titles or remove boxes.';

    public const ID = '/\A[0-9a-f]{12}\z/';
    public const KEY = '/\A[0-9a-f]{32}\z/';

    /**
     * @param  array<string, array{id: string, title: string, parent_id: ?string, user_id: ?int}>  $boxes  by id, in order
     * @param  list<string>  $adds
     */
    /**
     * Spec 419b-2 B3: `$layout`, the saved places, is kept beside the chart, not in it: it is stored in its own row
     * (OrgChartStore::layoutKey), never counts toward MAX_BYTES and never makes an org part.
     */
    private function __construct(private array $boxes, private array $adds, private ?string $lastAdded = null, private ?array $org = null, private array $layout = []) {}

    public static function empty(): self
    {
        return new self([], []);
    }

    /** The stored JSON: empty when there is none, null when it can't be read (no upward access is implied). */
    public static function fromStored(?string $json): ?self
    {
        if ($json === null || trim($json) === '') return self::empty();
        $raw = json_decode($json, true, 16);
        try {
            return self::parse($raw);
        } catch (ChartRefused) {
            return null;
        }
    }

    /** @return array{v: int, boxes: list<array{id: string, title: string, parent_id: ?string, user_id: ?int}>, adds: list<string>} (+ org, spec 389) */
    public function toArray(): array
    {
        $out = ['v' => self::VERSION, 'boxes' => array_values($this->boxes), 'adds' => $this->adds];
        if ($this->org !== null) $out['org'] = $this->org;

        return $out;
    }

    /** @return list<array{id: string, title: string, parent_id: ?string, user_id: ?int}> */
    public function boxes(): array
    {
        return array_values($this->boxes);
    }

    public function box(string $id): ?array
    {
        return $this->boxes[$id] ?? null;
    }

    public function boxOf(int $userId): ?array
    {
        foreach ($this->boxes as $box) {
            if ($box['user_id'] === $userId) return $box;
        }

        return null;
    }

    /** Every box under this one, at any depth. */
    public function below(string $id): array
    {
        $children = [];
        foreach ($this->boxes as $box) {
            if ($box['parent_id'] !== null) $children[$box['parent_id']][] = $box['id'];
        }
        $found = [];
        $queue = $children[$id] ?? [];
        while ($queue !== []) {
            $next = array_shift($queue);
            $found[] = $this->boxes[$next];
            array_push($queue, ...($children[$next] ?? []));
        }

        return $found;
    }

    /** The id of the box the last addBox made; null when its key was used before (nothing was made). */
    public function lastAdded(): ?string
    {
        return $this->lastAdded;
    }

    public function addBox(mixed $title, ?string $parentId, mixed $key): self
    {
        // Spec 435: people go into a Team box through its slots; a slot holds no boxes.
        if ($parentId !== null && isset($this->boxes[$parentId])) $this->notIntoCard($parentId);

        return $this->newBox($title, $parentId, $key);
    }

    private function newBox(mixed $title, ?string $parentId, mixed $key): self
    {
        if (!is_string($key) || preg_match(self::KEY, $key) !== 1) throw new ChartRefused(self::BAD_KEY);
        $title = self::title($title);
        if (in_array($key, $this->adds, true)) return new self($this->boxes, $this->adds, null, $this->org, $this->layout); // a double submit
        if ($parentId !== null && !isset($this->boxes[$parentId])) throw new ChartRefused(self::NO_PARENT);
        if (count($this->boxes) >= self::MAX_BOXES) throw new ChartRefused(self::FULL);
        do {
            $id = bin2hex(random_bytes(6));
        } while (isset($this->boxes[$id]));
        $boxes = $this->boxes + [$id => ['id' => $id, 'title' => $title, 'parent_id' => $parentId, 'user_id' => null]];

        return (new self($boxes, array_slice([...$this->adds, $key], -self::MAX_ADDS), $id, $this->org, $this->layout))->checked();
    }

    public function rename(string $id, mixed $title): self
    {
        $boxes = $this->boxes;
        $boxes[$this->existing($id)]['title'] = self::title($title);
        // Spec 439: a slot given a title has one of its own again.
        $org = $this->org;
        if ($org !== null) unset($org['boxes'][$id]['no_title']);

        return (new self($boxes, $this->adds, null, $org, $this->layout))->checked();
    }

    /** Moves a box (and everything under it) under another box, or under the company with null. */
    public function reparent(string $id, ?string $parentId): self
    {
        $box = $this->boxes[$this->existing($id)];
        if ($parentId !== null && !isset($this->boxes[$parentId])) throw new ChartRefused(self::NO_PARENT);
        if ($parentId === $id || in_array($parentId, array_column($this->below($id), 'id'), true)) throw new ChartRefused(self::CYCLE);
        if ($box['parent_id'] === $parentId) return $this;
        // Spec 435: a slot stays in its Team box; nothing else goes into a Team box or a slot.
        if ($this->slotOf($id) !== null) throw new ChartRefused(self::SLOT_STAYS);
        if ($parentId !== null) $this->notIntoCard($parentId);
        $boxes = $this->boxes;
        $boxes[$id]['parent_id'] = $parentId;
        // Spec 419b: a box put under another box goes into the automatic layout under its new boss (its saved place goes).
        $layout = $this->layout;
        unset($layout[$id]);

        return (new self($boxes, $this->adds, null, $this->org, $layout))->checked();
    }

    /** Puts a person in a vacant box. The same person in the same box again changes nothing. */
    public function put(string $id, int $userId, string $name): self
    {
        $box = $this->boxes[$this->existing($id)];
        if ($box['user_id'] === $userId) return $this;
        if ($this->isTeamCard($id)) throw new ChartRefused(self::TEAM_BOX_PERSON); // spec 435: its people are in its slots
        $current = $this->boxOf($userId);
        if ($current !== null) throw new ChartRefused($name . ' is already in "' . $current['title'] . '". Use Move instead.');
        if ($box['user_id'] !== null) throw new ChartRefused(self::TAKEN);
        $boxes = $this->boxes;
        $boxes[$id]['user_id'] = $userId;

        return (new self($boxes, $this->adds, null, $this->org, $this->layout))->checked();
    }

    /** Moves a person from their box to a vacant box in one step. */
    public function move(int $userId, string $toId): self
    {
        $to = $this->boxes[$this->existing($toId)];
        $from = $this->boxOf($userId);
        if ($from === null) throw new ChartRefused(self::NOT_IN_A_BOX);
        if ($from['id'] === $toId) return $this;
        if ($this->isTeamCard($toId)) throw new ChartRefused(self::TEAM_BOX_PERSON);
        if ($to['user_id'] !== null) throw new ChartRefused(self::TAKEN);
        $boxes = $this->boxes;
        $boxes[$from['id']]['user_id'] = null;
        $boxes[$toId]['user_id'] = $userId;

        return (new self($boxes, $this->adds, null, $this->org, $this->layout))->checked();
    }

    /** Takes the person out of the box; the box stays, vacant. */
    public function takeOut(string $id): self
    {
        $box = $this->boxes[$this->existing($id)];
        if ($box['user_id'] === null) return $this;
        $boxes = $this->boxes;
        $boxes[$id]['user_id'] = null;

        return (new self($boxes, $this->adds, null, $this->org, $this->layout))->checked();
    }

    /**
     * Removes a box. A box already gone changes nothing. Spec 419b: a box with a person in it can go too; the person is
     * then in no box ("People not on the chart"), their account and role unchanged. Its saved place goes with it.
     *
     * Spec 419: a box with boxes under it can go too: the boxes directly under it move up to its boss (or become not
     * connected when it had none). A team on it goes first (setTeam null: a team shared with a second Team Leader box goes
     * on with that box; else the team is removed and its pages are in no team).
     *
     * @param  array<string, string>  $companyPages  page key => name (for the pages the removed team last held)
     */
    public function remove(string $id, ?string $occupantName = null, array $companyPages = []): self
    {
        if (!isset($this->boxes[$id])) return $this;
        // Spec 435: a Team box goes with its slots (their people are then in no box); the boxes under it move up as below.
        if ($this->isTeamCard($id)) return $this->plainCard($id)->remove($id, $occupantName, $companyPages);
        $chart = $this;
        if (($this->org['boxes'][$id]['team'] ?? null) !== null) $chart = $this->setTeam($id, null, $companyPages);
        $parent = $chart->boxes[$id]['parent_id'];
        $org = $chart->org;
        if ($org !== null) {
            // Spec 389: the box's level goes with it, and the pages it last held are now last held by the box above it
            // (none at the top).
            unset($org['boxes'][$id]);
            foreach ($org['held'] as $key => $box) {
                if ($box !== $id) continue;
                if ($parent === null) unset($org['held'][$key]);
                else $org['held'][$key] = $parent;
            }
        }
        $boxes = $chart->boxes;
        unset($boxes[$id]);
        foreach ($boxes as $bid => $b) {
            if ($b['parent_id'] === $id) $boxes[$bid]['parent_id'] = $parent;
        }

        return (new self($boxes, $chart->adds, null, $org, $chart->layout))->checked();
    }

    /** @return list<string> the ids of the boxes directly under this one, in chart order */
    public function children(string $id): array
    {
        $out = [];
        foreach ($this->boxes as $bid => $b) {
            if ($b['parent_id'] === $id) $out[] = (string) $bid;
        }

        return $out;
    }

    /** The same boxes with no add keys (an import starts its own list). */
    public function withoutAdds(): self
    {
        return (new self($this->boxes, [], null, $this->org, $this->layout))->checked();
    }

    private function existing(string $id): string
    {
        if (!isset($this->boxes[$id])) throw new BoxMissing();

        return $id;
    }

    private static function title(mixed $title): string
    {
        if (!is_string($title) || !mb_check_encoding($title, 'UTF-8')) throw new ChartRefused(self::TITLE);
        $title = \Illuminate\Support\Str::trim($title);
        $length = mb_strlen($title);
        if ($length < 1 || $length > self::MAX_TITLE || preg_match('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', $title) !== 0) {
            throw new ChartRefused(self::TITLE);
        }

        return $title;
    }

    private function checked(): self
    {
        $checked = self::parse($this->toArray());
        $checked->lastAdded = $this->lastAdded;
        $checked->layout = array_intersect_key($this->layout, $checked->boxes); // a removed box's place goes with it
        if (strlen(self::encode($checked->toArray())) > self::MAX_BYTES) throw new ChartTooLarge(self::TOO_LARGE);

        return $checked;
    }

    /** The stored JSON of a chart (the bytes MAX_BYTES counts). */
    public static function encode(array $chart): string
    {
        return json_encode($chart, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** Every rule over a whole chart (stored or imported): the chart, or a ChartRefused. */
    public static function parse(mixed $raw): self
    {
        $broken = new ChartRefused(self::UNREADABLE);
        if (!is_array($raw) || ($raw['v'] ?? null) !== self::VERSION || !is_array($raw['boxes'] ?? null) || !array_is_list($raw['boxes'])) {
            throw $broken;
        }
        if (count($raw['boxes']) > self::MAX_BOXES) throw new ChartRefused(self::FULL);
        $boxes = [];
        $users = [];
        foreach ($raw['boxes'] as $box) {
            if (!is_array($box) || !is_string($box['id'] ?? null) || preg_match(self::ID, $box['id']) !== 1 || isset($boxes[$box['id']])
                || !array_key_exists('parent_id', $box) || !($box['parent_id'] === null || is_string($box['parent_id']))
                || !array_key_exists('user_id', $box) || !($box['user_id'] === null || (is_int($box['user_id']) && $box['user_id'] > 0))) {
                throw $broken;
            }
            if ($box['user_id'] !== null && isset($users[$box['user_id']])) throw $broken;
            $users[$box['user_id'] ?? 0] = true;
            $boxes[$box['id']] = ['id' => $box['id'], 'title' => self::title($box['title'] ?? null), 'parent_id' => $box['parent_id'], 'user_id' => $box['user_id']];
        }
        foreach ($boxes as $box) {
            // Walk up: every parent exists, and no walk is longer than the chart (a cycle).
            $steps = 0;
            for ($at = $box['parent_id']; $at !== null; $at = $boxes[$at]['parent_id']) {
                if (!isset($boxes[$at])) throw $broken;
                if (++$steps > count($boxes)) throw new ChartRefused(self::CYCLE);
            }
        }
        $adds = $raw['adds'] ?? [];
        if (!is_array($adds) || !array_is_list($adds) || count($adds) > self::MAX_ADDS) throw $broken;
        foreach ($adds as $key) {
            if (!is_string($key) || preg_match(self::KEY, $key) !== 1) throw $broken;
        }
        $org = array_key_exists('org', $raw) && $raw['org'] !== null ? self::parseOrg($raw['org'], $boxes) : null;

        return new self($boxes, $adds, null, $org);
    }

    // ---- Spec 389: levels, roles, teams ----

    public const DEFAULT_LEVELS = [
        ['id' => 'ceo', 'name' => 'CEO'],
        ['id' => 'manager', 'name' => 'Manager'],
        ['id' => 'team-leader', 'name' => 'Team Leader'],
        ['id' => 'staff', 'name' => 'Marketing Staff'],
    ];
    public const DEFAULT_TEAM_LEVEL = 'team-leader';
    public const DEFAULT_ROLES = ['CEO' => 'ceo', 'Marketing - OIC' => 'team-leader', 'Marketing Staff 1' => 'staff'];
    public const ALL_PAGES = 'all';

    public const MIN_LEVELS = 2;
    public const MAX_LEVELS = 12;
    public const MAX_LEVEL_NAME = 40;
    public const MAX_TEAM_PAGES = 2000;
    public const LEVEL_ID = '/\A[a-z0-9][a-z0-9-]{0,31}\z/';

    public const LEVELS_COUNT = 'Keep 2 to 12 levels.';
    public const LEVEL_NAME = 'Write a level name of 1 to 40 characters, with no line breaks or control characters.';
    public const LEVEL_TWICE = "Two levels can't have the same name.";
    public const ONE_TEAM_LEVEL = 'Choose one level whose boxes hold the teams.';
    public const TEAM_LEVEL_TOP = "The team level can't be the top level.";
    public const NO_LEVEL = 'Choose a level that is still in the list.';
    public const NO_ROLE = 'Choose roles from the role list. The Owner sits above every level.';
    public const TEAM_NAME = 'Write a team name of 1 to 80 characters, with no line breaks or control characters.';
    public const TEAM_NESTED = "A team can't be inside another team.";
    public const ONE_ALL = 'Only one team can hold all pages.';
    public const PAGE_TWICE = 'A page can be in one team only.';
    public const UNKNOWN_PAGE = 'Choose pages of your company.';
    public const TOO_MANY_PAGES = 'A team can hold at most 2000 pages.';
    public const TEAM_FIRST = 'Remove the team from this box first.';

    /** The roles a level can be given to: every role but the Owner, which sits above all levels. */
    public static function mappableRoles(): array
    {
        return array_values(array_diff(\App\Support\AccountRoles::CONTRACT_ORDER, [\App\Support\AccountRoles::OWNER]));
    }

    public static function defaultOrg(): array
    {
        return ['levels' => self::DEFAULT_LEVELS, 'team_level' => self::DEFAULT_TEAM_LEVEL, 'roles' => self::DEFAULT_ROLES, 'boxes' => [], 'held' => []];
    }

    /** True once levels, roles, a box's level or a team were edited (the stored `org` part exists). */
    public function hasOrg(): bool
    {
        return $this->org !== null;
    }

    /** The org part: the stored one, or the defaults. */
    public function org(): array
    {
        return $this->org ?? self::defaultOrg();
    }

    /**
     * A box's level and team as the answers give it: {name, pages} (spec 417: without the stored commission rule; on a
     * joined Team Leader box the team it joined, with `with` naming the team's first box).
     *
     * Spec 435: a Team box adds `kind: "team"`; a slot box adds `slot` ("leader" | "member") and `team_box` (its Team box).
     *
     * @return array{level: ?string, team: ?array{name: string, pages: string|list<string>, with?: string}, kind?: string, slot?: string, team_box?: string}
     */
    public function meta(string $box): array
    {
        $m = $this->org['boxes'][$box] ?? null;
        $team = $m['team'] ?? null;
        if ($team !== null && isset($team['with'])) {
            $lead = $this->org['boxes'][$team['with']]['team'];
            $team = ['name' => $lead['name'], 'pages' => $lead['pages'], 'with' => $team['with']];
        } elseif ($team !== null) {
            $team = ['name' => $team['name'], 'pages' => $team['pages']];
        }
        $out = ['level' => $m['level'] ?? null, 'team' => $team];
        // Spec 435: only a Team box and its slots carry these keys, so every other box reads exactly as before.
        if (($m['kind'] ?? null) === self::KIND_TEAM) $out['kind'] = self::KIND_TEAM;
        if (isset($m['slot'])) $out += ['slot' => $m['slot'], 'team_box' => (string) $this->boxes[$box]['parent_id']];

        return $out;
    }

    // ---- Spec 417: Make team on a Team Leader box; a second Team Leader box joins the team ----

    public const NO_TEAM_TO_JOIN = 'Choose a team that is still in the chart.';
    public const MAX_LEADERS = 2;
    /** Spec 419b amendment 1: the refusal of a third Team Leader box, by drop or by Join: "<Team name> already has 2 leaders." */
    public static function leadersFull(string $team): string
    {
        return $team . ' already has ' . self::MAX_LEADERS . ' leaders.';
    }

    public const OWN_TEAM_FIRST = 'This box has a team of its own. Remove it first.';
    public const BAD_COMMISSION = 'The commission rule could not be read.';
    public const COMMISSION_BASE = 'prof_profit';
    public const MAX_RULES = 100;

    /**
     * The team rule made with a team (it is off: stored, shown, never computed or paid): the team 5% of Prof.Profit over
     * its pages, the Team Leaders 2.5% split equally between the Team Leader boxes, each member 2.5% over a fixed 6.
     * `from`: the date it takes effect (null when shown for a team saved before 417).
     */
    public static function defaultCommission(?string $from): array
    {
        return ['from' => $from, 'base' => self::COMMISSION_BASE, 'team' => 5, 'leaders' => 2.5, 'members' => 2.5, 'member_divisor' => 6];
    }

    /** The first box of the team a box holds or joined; null for a box with no team. */
    public function leadOf(string $box): ?string
    {
        $team = $this->org['boxes'][$box]['team'] ?? null;
        if ($team === null) return null;

        return $team['with'] ?? $box;
    }

    /** @return list<string> a team's Team Leader boxes: its first box, then the boxes that joined it, in chart order */
    public function leadersOf(string $lead): array
    {
        $out = [$lead];
        foreach ($this->boxes as $id => $box) {
            if (($this->org['boxes'][(string) $id]['team']['with'] ?? null) === $lead) $out[] = (string) $id;
        }

        return $out;
    }

    /** @return list<array<string, mixed>> a team's commission rules by effective date (none: a team saved before 417) */
    public function commission(string $lead): array
    {
        return $this->org['boxes'][$lead]['team']['commission'] ?? [];
    }

    /** The rule in effect on a date (Y-m-d), or null before the first one. */
    public function commissionOn(string $lead, string $date): ?array
    {
        $found = null;
        foreach ($this->commission($lead) as $rule) {
            if ($rule['from'] <= $date) $found = $rule;
        }

        return $found;
    }

    /**
     * A new rule for a team from its effective date: earlier rules are kept (the history), a rule of the same date is
     * replaced. No screen uses it yet (the rule is off); it keeps the history the owner asked for.
     */
    public function setCommission(string $box, mixed $rule): self
    {
        $this->existing($box);
        $lead = $this->leadOf($box) ?? throw new ChartRefused(self::NO_TEAM_TO_JOIN);
        $rule = self::rule($rule, false);
        $org = $this->org();
        $rules = array_values(array_filter($this->commission($lead), fn ($r) => $r['from'] !== $rule['from']));
        $rules[] = $rule;
        usort($rules, fn ($a, $b) => strcmp($a['from'], $b['from']));
        $org['boxes'][$lead]['team']['commission'] = $rules;

        return $this->withOrgPart($org);
    }

    /** One commission rule, checked: a date, the Prof.Profit base, shares of 0 to 100, a divisor of 1 to 100. */
    private static function rule(mixed $rule, bool $stored): array
    {
        $bad = new ChartRefused($stored ? self::UNREADABLE : self::BAD_COMMISSION);
        if (!is_array($rule) || array_keys($rule) !== ['from', 'base', 'team', 'leaders', 'members', 'member_divisor']) throw $bad;
        $from = $rule['from'];
        if (!is_string($from) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $from) !== 1 || !checkdate((int) substr($from, 5, 2), (int) substr($from, 8, 2), (int) substr($from, 0, 4))) throw $bad;
        if ($rule['base'] !== self::COMMISSION_BASE) throw $bad;
        foreach (['team', 'leaders', 'members'] as $share) {
            if (!(is_int($rule[$share]) || is_float($rule[$share])) || $rule[$share] < 0 || $rule[$share] > 100) throw $bad;
        }
        if (!is_int($rule['member_divisor']) || $rule['member_divisor'] < 1 || $rule['member_divisor'] > 100) throw $bad;

        return $rule;
    }

    /** The position of a level (0 = top), null for none or an unknown id. */
    public function levelIndex(?string $level): ?int
    {
        if ($level === null) return null;
        foreach ($this->org()['levels'] as $i => $l) {
            if ($l['id'] === $level) return $i;
        }

        return null;
    }

    public function teamLevelIndex(): int
    {
        return (int) $this->levelIndex($this->org()['team_level']);
    }

    /** The level id a role maps to (any spelling of the role), or null. */
    public function roleLevel(?string $role): ?string
    {
        $canonical = \App\Support\AccountRoles::canonical($role);

        return $canonical === null ? null : ($this->org()['roles'][$canonical] ?? null);
    }

    /** A level strictly between the top and the team level. */
    public function isManagerLevel(?string $level): bool
    {
        $i = $this->levelIndex($level);

        return $i !== null && $i > 0 && $i < $this->teamLevelIndex();
    }

    /** @return list<string> the ids of the boxes above this one, nearest first */
    public function above(string $id): array
    {
        $out = [];
        for ($at = $this->boxes[$id]['parent_id'] ?? null; $at !== null && isset($this->boxes[$at]) && count($out) <= count($this->boxes); $at = $this->boxes[$at]['parent_id']) {
            $out[] = (string) $at;
        }

        return $out;
    }

    /**
     * @return list<string> ids of the boxes that hold a team, in chart order: each team once, by its first box (spec 417: a
     *                      Team Leader box that joined a team is not listed; leadersOf() gives them)
     */
    public function teamBoxes(): array
    {
        $out = [];
        foreach ($this->boxes as $id => $box) {
            $team = $this->org['boxes'][(string) $id]['team'] ?? null;
            if ($team !== null && !isset($team['with'])) $out[] = (string) $id;
        }

        return $out;
    }

    /** The team box at or above this box, or null (spec 417: a joined Team Leader box gives its team's first box). */
    public function teamBoxOf(string $id): ?string
    {
        foreach ([$id, ...$this->above($id)] as $at) {
            $lead = $this->leadOf($at);
            if ($lead !== null) return $lead;
        }

        return null;
    }

    /**
     * The pages each team holds, by page key: an explicit list as listed (when the page is a company page), an "all"
     * team every company page no other team lists.
     *
     * @param  array<string, string>  $companyPages  page key => name
     * @return array<string, array<string, string>> team box id => (page key => name)
     */
    public function teamPages(array $companyPages): array
    {
        $out = [];
        $listed = [];
        $all = null;
        foreach ($this->teamBoxes() as $box) {
            $pages = $this->org['boxes'][$box]['team']['pages'];
            if ($pages === self::ALL_PAGES) {
                $all = $box;
                $out[$box] = [];
                continue;
            }
            $out[$box] = [];
            foreach ($pages as $name) {
                $key = \App\Support\Company::pageKey($name);
                if (!isset($companyPages[$key])) continue;
                $out[$box][$key] = $companyPages[$key];
                $listed[$key] = true;
            }
        }
        if ($all !== null) {
            foreach ($companyPages as $key => $name) {
                if (!isset($listed[(string) $key])) $out[$all][(string) $key] = $name;
            }
        }

        return $out;
    }

    /**
     * Who holds each page now: page key => team box id (a listed page, or a page of the "all" team).
     *
     * @param  array<string, string>  $companyPages  page key => name
     * @return array<string, string>
     */
    public function holders(array $companyPages): array
    {
        $out = [];
        foreach ($this->teamPages($companyPages) as $box => $pages) {
            foreach (array_keys($pages) as $key) $out[(string) $key] = $box;
        }

        return $out;
    }

    /** @return array<string, string> page key => the box that last held it (pages in no team) */
    public function held(): array
    {
        $out = [];
        foreach ($this->org['held'] ?? [] as $key => $box) $out[(string) $key] = $box;

        return $out;
    }

    // ---- Spec 419b: free placement. A box's saved place on the canvas (its top-left, canvas units) ----

    /** A saved place is within this many canvas units of 0 (clamped when saved). */
    public const MAX_POSITION = 100000;
    public const LAYOUT_BOX = 'This box is no longer in the chart. Reload.';

    /** Spec 419b-2 B4: the most saved places: one per box a chart can hold. */
    public const MAX_LAYOUT = self::MAX_BOXES;

    /** @return array<string, array{x: int, y: int}> box id => its saved place (boxes with none are laid out automatically) */
    public function layout(): array
    {
        $out = [];
        foreach ($this->layout as $id => $p) $out[(string) $id] = $p;

        return $out;
    }

    /**
     * The saved places replaced by $layout (box id => {x, y}, integers within MAX_POSITION). Every box must be in the
     * chart. Spec 419b-2: the chart itself (and its org part) is unchanged.
     *
     * @param  array<string, array{x: int, y: int}>  $layout
     */
    public function setLayout(array $layout): self
    {
        $out = [];
        foreach ($layout as $id => $p) {
            if (!isset($this->boxes[(string) $id])) throw new ChartRefused(self::LAYOUT_BOX);
            $out[(string) $id] = ['x' => (int) $p['x'], 'y' => (int) $p['y']];
        }
        $next = new self($this->boxes, $this->adds, null, $this->org, $out);

        return $next;
    }

    /**
     * Spec 419b-2 B3/B5: the stored places row read entry by entry: an entry that is not {x, y} integers within
     * MAX_POSITION, or of a box no longer in the chart, is left out; at most MAX_LAYOUT.
     */
    public function withStoredLayout(?string $json): self
    {
        $raw = $json === null ? null : json_decode($json, true, 4);
        $out = [];
        if (is_array($raw) && !array_is_list($raw)) {
            foreach ($raw as $id => $p) {
                if (count($out) >= self::MAX_LAYOUT) break;
                if (!isset($this->boxes[(string) $id]) || !is_array($p) || !is_int($p['x'] ?? null) || !is_int($p['y'] ?? null)
                    || abs($p['x']) > self::MAX_POSITION || abs($p['y']) > self::MAX_POSITION) continue;
                $out[(string) $id] = ['x' => $p['x'], 'y' => $p['y']];
            }
        }

        return new self($this->boxes, $this->adds, $this->lastAdded, $this->org, $out);
    }

    /** The stored places row: a JSON object, or null for none. */
    public function layoutJson(): ?string
    {
        return $this->layout === [] ? null : self::encode($this->layout);
    }

    // ---- Spec 435: the Team box, one box with slots for 2 Team Leaders and 6 members ----

    public const KIND_PERSON = 'person';
    public const KIND_TEAM = 'team';
    public const SLOT_LEADER = 'leader';
    public const SLOT_MEMBER = 'member';
    public const MAX_MEMBERS = 6;

    public const TEAM_BOX_PERSON = 'A Team box holds its people in its slots.';
    public const IN_SLOTS = 'Add people to a Team box in its slots.';
    public const SLOT_HOLDS_NO_BOX = 'A slot holds one person, not boxes or a team.';
    public const SLOT_STAYS = 'A slot stays in its Team box. Use Remove from team.';
    public const SLOT_LEVEL = "A slot's level follows its Team box.";
    public const NO_SLOT = 'This slot is no longer in the team. Reload.';
    public const NOT_A_CARD = 'This box is not a Team box.';
    public const CARD_KEEPS_TEAM = 'A Team box keeps its team. Remove the Team box instead.';

    /** The refusal of a 7th member: "<Team name> already has 6 members." (the leaders' one is leadersFull()). */
    public static function membersFull(string $team): string
    {
        return $team . ' already has ' . self::MAX_MEMBERS . ' members.';
    }

    /** A new Team box's name: "Team <n>", n one more than the teams there are (or the next name no team has). */
    public function defaultTeamName(): string
    {
        $names = [];
        foreach ($this->teamBoxes() as $box) $names[mb_strtolower((string) $this->org['boxes'][$box]['team']['name'])] = true;
        $n = count($names) + 1;
        while (isset($names['team ' . $n])) $n++;

        return 'Team ' . $n;
    }

    /** A Team box (kind team). */
    public function isTeamCard(string $id): bool
    {
        return ($this->org['boxes'][$id]['kind'] ?? null) === self::KIND_TEAM;
    }

    /** @return array{team: string, role: string}|null a slot box's Team box and role; null for any other box */
    public function slotOf(string $id): ?array
    {
        $role = $this->org['boxes'][$id]['slot'] ?? null;

        return $role === null || !isset($this->boxes[$id]) ? null : ['team' => (string) $this->boxes[$id]['parent_id'], 'role' => $role];
    }

    /** @return array{leaders: list<string>, members: list<string>} a Team box's slot boxes by role, in chart order */
    public function slots(string $card): array
    {
        $out = ['leaders' => [], 'members' => []];
        foreach ($this->boxes as $id => $box) {
            $role = $this->org['boxes'][(string) $id]['slot'] ?? null;
            if ($role === null || $box['parent_id'] !== $card) continue;
            $out[$role === self::SLOT_LEADER ? 'leaders' : 'members'][] = (string) $id;
        }

        return $out;
    }

    /**
     * Where a box stands for the team rules: a Team Leader's slot stands at its Team box, as a Team Leader box stands at
     * itself (its line up, its place for the "last held" pages); any other box at itself.
     */
    public function placeOf(string $id): string
    {
        $slot = $this->slotOf($id);

        return $slot !== null && $slot['role'] === self::SLOT_LEADER ? $slot['team'] : $id;
    }

    /** Boxes and people go into a Team box only through its slots, and a slot holds no boxes. */
    private function notIntoCard(string $parent): void
    {
        if ($this->isTeamCard($parent)) throw new ChartRefused(self::IN_SLOTS);
        if ($this->slotOf($parent) !== null) throw new ChartRefused(self::SLOT_HOLDS_NO_BOX);
    }

    /** The Team box without its slots (their people in no box) and as a plain box holding its team, ready to go. */
    private function plainCard(string $card): self
    {
        $chart = $this;
        foreach ([...$this->slots($card)['leaders'], ...$this->slots($card)['members']] as $slot) $chart = $chart->remove($slot);
        $org = $chart->org();
        unset($org['boxes'][$card]['kind']);

        return $chart->withOrgPart($org);
    }

    /**
     * A new Team box under $parentId: a box on the team level holding $team (from team(): its name and pages, the pages
     * of another team moving here as setTeam moves them) with the default commission rule, and no person. lastAdded()
     * gives its id; the same add key again makes nothing.
     *
     * @param  array{name: string, pages: string|list<string>}  $team
     * @param  array<string, string>  $companyPages  page key => name
     */
    public function addTeamCard(mixed $title, ?string $parentId, mixed $key, array $team, array $companyPages, ?string $today = null): self
    {
        $next = $this->addBox($title, $parentId, $key);
        $id = $next->lastAdded();
        if ($id === null) return $next;
        $next = $next->setTeam($id, $team, $companyPages, $today);
        $org = $next->org();
        $org['boxes'][$id]['level'] = $org['team_level'];
        $org['boxes'][$id]['kind'] = self::KIND_TEAM;
        $out = $next->withOrgPart($org);
        $out->lastAdded = $id;

        return $out;
    }

    /**
     * One slot of a Team box. $slot null: a new $role slot with $userId in it (refused when the team has its 2 leaders or
     * 6 members; the boxes under the Team box count as members, as the boxes under a Team Leader box do); else the slot
     * box $slot: its person changed to $userId, or with null the slot goes ("Remove from team": its person is in no
     * box). Whether the person may sit there (in no other box) is the store's check.
     */
    public function setSlot(string $card, string $role, ?string $slot, ?int $userId, string $name = '', ?string $title = null): self
    {
        $this->existing($card);
        if (!$this->isTeamCard($card)) throw new ChartRefused(self::NOT_A_CARD);
        if ($role !== self::SLOT_LEADER && $role !== self::SLOT_MEMBER) throw new ChartRefused(self::BAD_KEY);
        if ($slot !== null) {
            $at = $this->slotOf($slot);
            if ($at === null || $at['team'] !== $card || $at['role'] !== $role) throw new ChartRefused(self::NO_SLOT);
            if ($userId === null) return $this->remove($slot);
            $now = $this->boxes[$slot]['user_id'];
            if ($now === $userId) return $this;

            return ($now === null ? $this : $this->takeOut($slot))->put($slot, $userId, $name);
        }
        if ($userId === null) return $this;
        $teamName = (string) ($this->org['boxes'][$card]['team']['name'] ?? '');
        $slots = $this->slots($card);
        if ($role === self::SLOT_LEADER && count($slots['leaders']) >= self::MAX_LEADERS) throw new ChartRefused(self::leadersFull($teamName));
        if ($role === self::SLOT_MEMBER && count($this->below($card)) - count($slots['leaders']) >= self::MAX_MEMBERS) throw new ChartRefused(self::membersFull($teamName));
        $org = $this->org();
        $teamIndex = $this->teamLevelIndex();
        $level = $role === self::SLOT_LEADER ? $org['team_level'] : ($org['levels'][$teamIndex + 1]['id'] ?? null);
        $levelName = $role === self::SLOT_LEADER ? $org['levels'][$teamIndex]['name'] : ($org['levels'][$teamIndex + 1]['name'] ?? 'Member');
        $next = $this->newBox($title ?? $levelName, $card, bin2hex(random_bytes(16)));
        $id = (string) $next->lastAdded();
        $org = $next->org();
        $org['boxes'][$id] = ['level' => $level, 'team' => null, 'slot' => $role];

        return $next->withOrgPart($org)->put($id, $userId, $name);
    }

    /**
     * Spec 439: a slot box with no title of its own (its card line shows the person's role). Kept as `no_title: true` in
     * the slot's meta while the box keeps a stored title (its level's name), so a chart saved here still reads in a
     * version before 439, which shows that stored title.
     */
    public function untitled(string $id): bool
    {
        return ($this->org['boxes'][$id]['no_title'] ?? false) === true && $this->slotOf($id) !== null;
    }

    /** Spec 439: the title a box shows (the page's and the API's chart): '' for a slot with none, else its title. */
    public function shownTitle(string $id): ?string
    {
        $box = $this->boxes[$id] ?? null;

        return $box === null ? null : ($this->untitled($id) ? '' : $box['title']);
    }

    /**
     * Spec 439: the title of the slot box $slot of the Team box $card, of role $role (else NO_SLOT). A title is as any box
     * title (1 to 80 characters, trimmed); empty after trimming means none.
     */
    public function setSlotTitle(string $card, string $role, string $slot, mixed $title): self
    {
        $this->existing($card);
        if (!$this->isTeamCard($card)) throw new ChartRefused(self::NOT_A_CARD);
        $at = $this->slotOf($slot);
        if ($at === null || $at['team'] !== $card || $at['role'] !== $role) throw new ChartRefused(self::NO_SLOT);
        if (!is_string($title) || \Illuminate\Support\Str::trim($title) !== '') return $this->rename($slot, $title);
        if ($this->untitled($slot)) return $this;
        $org = $this->org();
        $org['boxes'][$slot]['no_title'] = true;
        $boxes = $this->boxes;
        $level = $org['boxes'][$slot]['level'];
        $name = null;
        foreach ($org['levels'] as $l) if ($l['id'] === $level) $name = $l['name'];
        $boxes[$slot]['title'] = $name ?? 'Member';

        return (new self($boxes, $this->adds, null, $org, $this->layout))->checked();
    }

    /**
     * The one-time conversion of an old-style team (a Team Leader box with a team, a second Team Leader box that joined
     * it, the boxes under them) into a Team box with the same team rules: the team's first box becomes the Team box (same
     * id, so the same team id, pages, commission, saved place and "last held" pages), its person moves into a new leader
     * slot with the box's old title, a joined Team Leader box becomes the second leader slot, the boxes directly under the
     * leaders become member slots (the first 6, in chart order). What cannot fit stays a box under the Team box: a third
     * leader, a 7th member and the boxes that were under a member box. Every box stays under the Team box, so everyone is
     * in the same team as before.
     *
     * @return array{0: self, 1: array{lead: string, name: string, leaders: list<string>, members: list<string>, stays: list<array{box: string, why: string, from?: string}>}}
     *                                                                 leaders/members: the boxes the people come from (the first box itself for the first leader)
     */
    public function toTeamCard(string $lead): array
    {
        $this->existing($lead);
        if ($this->leadOf($lead) !== $lead || $this->isTeamCard($lead)) throw new ChartRefused(self::NOT_A_CARD);
        $org = $this->org();
        $boxes = $this->boxes;
        $layout = $this->layout;
        $leaders = $this->leadersOf($lead);
        $name = (string) $org['boxes'][$lead]['team']['name'];
        $report = ['lead' => $lead, 'name' => $name, 'leaders' => [], 'members' => [], 'stays' => []];

        $direct = [];
        foreach ($boxes as $id => $b) {
            if (in_array($b['parent_id'], $leaders, true) && !in_array((string) $id, $leaders, true)) $direct[] = (string) $id;
        }

        // The first box: the Team box, with the team's name as its title; its person goes into the first leader slot.
        $first = $boxes[$lead];
        $slotId = null;
        do {
            $slotId = bin2hex(random_bytes(6));
        } while (isset($boxes[$slotId]));
        $rebuilt = [];
        foreach ($boxes as $id => $b) {
            $rebuilt[$id] = $b;
            if ((string) $id === $lead) $rebuilt[$slotId] = ['id' => $slotId, 'title' => $first['title'], 'parent_id' => $lead, 'user_id' => $first['user_id']];
        }
        $boxes = $rebuilt;
        $boxes[$lead]['user_id'] = null;
        $boxes[$lead]['title'] = $name;
        $org['boxes'][$lead]['kind'] = self::KIND_TEAM;
        $org['boxes'][$lead]['level'] = $org['team_level'];
        $org['boxes'][$slotId] = ['level' => $org['team_level'], 'team' => null, 'slot' => self::SLOT_LEADER];
        $report['leaders'][] = $lead;

        foreach (array_slice($leaders, 1) as $i => $other) {
            $boxes[$other]['parent_id'] = $lead;
            unset($layout[$other]);
            if ($i === 0) {
                $org['boxes'][$other] = ['level' => $org['boxes'][$other]['level'] ?? $org['team_level'], 'team' => null, 'slot' => self::SLOT_LEADER];
                $report['leaders'][] = $other;
            } else {
                $org['boxes'][$other]['team'] = null;
                $report['stays'][] = ['box' => $other, 'why' => 'leader'];
            }
        }
        foreach ($direct as $i => $member) {
            $boxes[$member]['parent_id'] = $lead;
            if ($i >= self::MAX_MEMBERS) {
                $report['stays'][] = ['box' => $member, 'why' => 'member'];
                continue;
            }
            unset($layout[$member]);
            $org['boxes'][$member] = ['level' => $org['boxes'][$member]['level'] ?? null, 'team' => null, 'slot' => self::SLOT_MEMBER];
            $report['members'][] = $member;
            // A slot holds no boxes: the boxes under a member box hang under the Team box (still in the team).
            foreach ($boxes as $id => $b) {
                if ($b['parent_id'] !== $member) continue;
                $boxes[$id]['parent_id'] = $lead;
                $report['stays'][] = ['box' => (string) $id, 'why' => 'under_member', 'from' => $member];
            }
        }
        $out = (new self($boxes, $this->adds, null, $org, $layout))->checked();

        return [$out, $report];
    }

    /** The whole org part replaced: the stored org, validated with the boxes. */
    private function withOrgPart(array $org): self
    {
        return (new self($this->boxes, $this->adds, null, $org, $this->layout))->checked();
    }

    /**
     * Levels as given, highest first: [{id?, name, team?}]. A known id keeps its level (rename, reorder); no id adds a
     * level; a missing id removes it, which is refused while a box or a role uses it. `team: true` on one entry moves the
     * team level there; none keeps the current one.
     */
    public function setLevels(mixed $levels): self
    {
        if (!is_array($levels) || !array_is_list($levels) || count($levels) < self::MIN_LEVELS || count($levels) > self::MAX_LEVELS) {
            throw new ChartRefused(self::LEVELS_COUNT);
        }
        $org = $this->org();
        $known = array_column($org['levels'], 'name', 'id');
        $new = [];
        $team = null;
        foreach ($levels as $l) {
            if (!is_array($l)) throw new ChartRefused(self::LEVEL_NAME);
            $id = $l['id'] ?? null;
            if ($id !== null && (!is_string($id) || !array_key_exists($id, $known))) throw new ChartRefused(self::NO_LEVEL);
            if ($id === null) {
                do {
                    $id = bin2hex(random_bytes(6));
                } while (array_key_exists($id, $known));
            }
            if (isset($new[$id])) throw new ChartRefused(self::LEVEL_TWICE);
            $new[$id] = ['id' => $id, 'name' => self::levelName($l['name'] ?? null)];
            if (($l['team'] ?? false) === true) {
                if ($team !== null) throw new ChartRefused(self::ONE_TEAM_LEVEL);
                $team = $id;
            }
        }
        foreach (array_diff(array_keys($known), array_keys($new)) as $gone) {
            $gone = (string) $gone;
            $boxes = count(array_filter($org['boxes'], fn ($m) => ($m['level'] ?? null) === $gone));
            if ($boxes > 0) {
                throw new ChartRefused('"' . $known[$gone] . '" is the level of ' . $boxes . ($boxes === 1 ? ' box' : ' boxes') . '. Give ' . ($boxes === 1 ? 'it' : 'them') . ' another level first.');
            }
            $role = array_search($gone, $org['roles'], true);
            if ($role !== false) throw new ChartRefused('"' . $known[$gone] . '" is the level of the role "' . $role . '". Change the role\'s level first.');
        }
        $org['levels'] = array_values($new);
        $org['team_level'] = $team ?? $org['team_level'];
        if (!isset($new[$org['team_level']])) throw new ChartRefused(self::ONE_TEAM_LEVEL);

        return $this->withOrgPart($org);
    }

    /** The whole role map: {role: level id | null}. Roles left out have no level (no team rule). */
    public function setRoles(mixed $roles): self
    {
        if (!is_array($roles) || ($roles !== [] && array_is_list($roles))) throw new ChartRefused(self::NO_ROLE);
        $org = $this->org();
        $ids = array_column($org['levels'], 'id');
        $map = [];
        foreach ($roles as $role => $level) {
            $canonical = \App\Support\AccountRoles::canonical((string) $role);
            if ($canonical === null || !in_array($canonical, self::mappableRoles(), true) || array_key_exists($canonical, $map)) throw new ChartRefused(self::NO_ROLE);
            if ($level === null) continue;
            if (!is_string($level) || !in_array($level, $ids, true)) throw new ChartRefused(self::NO_LEVEL);
            $map[$canonical] = $level;
        }
        $org['roles'] = $map;

        return $this->withOrgPart($org);
    }

    /** A box's level (null: none). A box with a team keeps the team level until the team is removed. */
    public function setBoxLevel(string $id, mixed $level): self
    {
        $this->existing($id);
        $org = $this->org();
        if ($level !== null && (!is_string($level) || !in_array($level, array_column($org['levels'], 'id'), true))) throw new ChartRefused(self::NO_LEVEL);
        $meta = $org['boxes'][$id] ?? ['level' => null, 'team' => null];
        if ($meta['team'] !== null && $level !== $org['team_level']) throw new ChartRefused(self::TEAM_FIRST);
        if ($meta['level'] === $level) return $this;
        if (isset($meta['slot'])) throw new ChartRefused(self::SLOT_LEVEL); // spec 435
        $meta['level'] = $level;
        if ($meta['level'] === null && $meta['team'] === null) unset($org['boxes'][$id]);
        else $org['boxes'][$id] = $meta;

        return $this->withOrgPart($org);
    }

    /**
     * A team checked against the company's pages: {name, pages: "all" | [page names]} with the company's spelling,
     * sorted, each page once; null for null (no team).
     *
     * @param  array<string, string>  $companyPages  page key => name
     */
    public static function team(mixed $team, array $companyPages): ?array
    {
        if ($team === null) return null;
        if (!is_array($team) || array_is_list($team)) throw new ChartRefused(self::TEAM_NAME);
        // Spec 417: {join: box id}, "Join an existing team": the team that box holds or joined.
        if (array_key_exists('join', $team)) {
            if (array_keys($team) !== ['join'] || !is_string($team['join']) || preg_match(self::ID, $team['join']) !== 1) throw new ChartRefused(self::NO_TEAM_TO_JOIN);

            return ['join' => $team['join']];
        }
        $name = $team['name'] ?? null;
        try {
            $name = self::title($name);
        } catch (ChartRefused) {
            throw new ChartRefused(self::TEAM_NAME);
        }
        $pages = $team['pages'] ?? [];
        if ($pages === self::ALL_PAGES) return ['name' => $name, 'pages' => self::ALL_PAGES];
        if (!is_array($pages) || !array_is_list($pages)) throw new ChartRefused(self::UNKNOWN_PAGE);
        if (count($pages) > self::MAX_TEAM_PAGES) throw new ChartRefused(self::TOO_MANY_PAGES);
        $out = [];
        foreach ($pages as $page) {
            if (!is_string($page) || mb_strlen($page) > 255 || !mb_check_encoding($page, 'UTF-8')) throw new ChartRefused(self::UNKNOWN_PAGE);
            $key = \App\Support\Company::pageKey($page);
            if (!isset($companyPages[$key])) throw new ChartRefused(self::UNKNOWN_PAGE);
            $out[$key] = $companyPages[$key];
        }
        $out = array_values($out);
        sort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return ['name' => $name, 'pages' => $out];
    }

    /**
     * Puts a team (from team()) on a box, or takes it off with null. Pages another team lists move here (the caller has
     * asked for the confirmation); a page that leaves this team without joining another is "last held" by this box. A box
     * with no level takes the team level.
     *
     * @param  array<string, string>  $companyPages  page key => name
     */
    public function setTeam(string $id, ?array $team, array $companyPages, ?string $today = null): self
    {
        $this->existing($id);
        // Spec 435: a slot holds one person, never a team; a Team box keeps its team until the Team box goes (remove()).
        if ($team !== null && $this->slotOf($id) !== null) throw new ChartRefused(self::SLOT_HOLDS_NO_BOX);
        if ($team === null && $this->isTeamCard($id)) throw new ChartRefused(self::CARD_KEEPS_TEAM);
        if ($team !== null && isset($team['join'])) return $this->joinTeam($id, $team['join']);
        $org = $this->org();
        $own = $org['boxes'][$id]['team'] ?? null;
        // Spec 417: a joined Team Leader box changes the team it joined; "Remove team" takes only this box out of it.
        if ($own !== null && isset($own['with'])) {
            if ($team !== null) return $this->setTeam($own['with'], $team, $companyPages, $today);
            $org['boxes'][$id]['team'] = null;

            return $this->withOrgPart($org);
        }
        // Spec 417: the first box of a shared team leaves it: the team (name, pages, rule) goes on with the next Team
        // Leader box, and the others now point at that box.
        if ($team === null && $own !== null && count($leaders = $this->leadersOf($id)) > 1) {
            $org['boxes'][$leaders[1]]['team'] = $own;
            foreach (array_slice($leaders, 2) as $other) $org['boxes'][$other]['team'] = ['with' => $leaders[1]];
            $org['boxes'][$id]['team'] = null;

            return $this->withOrgPart($org);
        }
        // Spec 417: the team keeps its dated commission rule; a new team (or one saved before 417) gets the default rule
        // from today. It is off: stored and shown only.
        if ($team !== null) $team['commission'] = ($own['commission'] ?? []) ?: [self::defaultCommission($today ?? now()->toDateString())];
        $meta = $org['boxes'][$id] ?? ['level' => null, 'team' => null];
        if ($team === null && $meta['team'] === null) return $this;
        $before = $this->teamPages($companyPages)[$id] ?? [];
        $newKeys = [];
        if ($team !== null && $team['pages'] !== self::ALL_PAGES) {
            foreach ($team['pages'] as $name) $newKeys[\App\Support\Company::pageKey($name)] = true;
            // The moves: other teams no longer list these pages.
            foreach ($org['boxes'] as $box => $m) {
                $box = (string) $box;
                if ($box === $id || ($m['team'] ?? null) === null || isset($m['team']['with']) || $m['team']['pages'] === self::ALL_PAGES) continue;
                $org['boxes'][$box]['team']['pages'] = array_values(array_filter($m['team']['pages'], fn ($n) => !isset($newKeys[\App\Support\Company::pageKey($n)])));
            }
        }
        if ($team !== null && $team['pages'] === self::ALL_PAGES) {
            $org['held'] = []; // every page is in a team now
        } else {
            foreach (array_keys($before) as $key) {
                if (!isset($newKeys[(string) $key])) $org['held'][(string) $key] = $id;
            }
            foreach (array_keys($newKeys) as $key) unset($org['held'][(string) $key]);
        }
        $meta['team'] = $team;
        if ($team !== null && $meta['level'] === null) $meta['level'] = $org['team_level'];
        if ($meta['level'] === null && $meta['team'] === null) unset($org['boxes'][$id]);
        else $org['boxes'][$id] = $meta;

        return $this->withOrgPart($org);
    }

    /**
     * Spec 417: "Join an existing team": box $id becomes one more Team Leader box of the team box $target holds or joined.
     * A box with no level takes the team level; a box with its own team removes it first; joining again changes nothing.
     */
    private function joinTeam(string $id, string $target): self
    {
        $lead = isset($this->boxes[$target]) ? $this->leadOf($target) : null;
        if ($lead === null) throw new ChartRefused(self::NO_TEAM_TO_JOIN);
        if ($lead === $id) return $this;
        // Spec 435: a Team box takes its leaders in its leader slots, never a joined box.
        if ($this->isTeamCard($lead)) throw new ChartRefused(self::IN_SLOTS);
        $org = $this->org();
        $meta = $org['boxes'][$id] ?? ['level' => null, 'team' => null];
        if ($meta['team'] !== null && !isset($meta['team']['with'])) throw new ChartRefused(self::OWN_TEAM_FIRST);
        if (($meta['team']['with'] ?? null) === $lead) return $this;
        // Spec 419: a team has 1 or 2 Team Leader boxes (a box inside a team is refused as nested first).
        foreach ($this->above($id) as $up) {
            if ($this->leadOf($up) !== null) throw new ChartRefused(self::TEAM_NESTED);
        }
        if (count($this->leadersOf($lead)) >= self::MAX_LEADERS) throw new ChartRefused(self::leadersFull((string) ($org['boxes'][$lead]['team']['name'] ?? '')));
        $meta['team'] = ['with' => $lead];
        if ($meta['level'] === null) $meta['level'] = $org['team_level'];
        $org['boxes'][$id] = $meta;

        return $this->withOrgPart($org);
    }

    /**
     * Spec 411 amendment 2: one page added to the list of the team on box $id (a team with a list, not "all pages"),
     * kept sorted; no change when the list has it. The page leaves the "last held" pages.
     */
    public function addTeamPage(string $id, string $name): self
    {
        $this->existing($id);
        $org = $this->org();
        $team = $org['boxes'][$id]['team'] ?? null;
        if ($team === null || $team['pages'] === self::ALL_PAGES) throw new ChartRefused(self::UNKNOWN_PAGE);
        $key = \App\Support\Company::pageKey($name);
        foreach ($team['pages'] as $n) {
            if (\App\Support\Company::pageKey($n) === $key) return $this;
        }
        if (count($team['pages']) >= self::MAX_TEAM_PAGES) throw new ChartRefused(self::TOO_MANY_PAGES);
        $pages = [...$team['pages'], $name];
        sort($pages, SORT_NATURAL | SORT_FLAG_CASE);
        $org['boxes'][$id]['team']['pages'] = $pages;
        unset($org['held'][$key]);

        return $this->withOrgPart($org);
    }

    /** Spec 411 amendment 2: the team box whose own list names this page key (not an "all pages" team), or null. */
    public function listedBy(string $key): ?string
    {
        foreach ($this->teamBoxes() as $box) {
            $pages = $this->org['boxes'][$box]['team']['pages'];
            if ($pages === self::ALL_PAGES) continue;
            foreach ($pages as $n) {
                if (\App\Support\Company::pageKey($n) === $key) return $box;
            }
        }

        return null;
    }

    private static function levelName(mixed $name): string
    {
        if (!is_string($name) || !mb_check_encoding($name, 'UTF-8')) throw new ChartRefused(self::LEVEL_NAME);
        $name = \Illuminate\Support\Str::trim($name);
        $length = mb_strlen($name);
        if ($length < 1 || $length > self::MAX_LEVEL_NAME || preg_match('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', $name) !== 0) {
            throw new ChartRefused(self::LEVEL_NAME);
        }

        return $name;
    }

    /**
     * Every rule of the org part over the given boxes. Shape problems make the chart unreadable; broken rules give their
     * sentence (they come from a change, since a stored chart was checked when it was saved).
     *
     * @param  array<string, array>  $boxes
     */
    private static function parseOrg(mixed $raw, array $boxes): array
    {
        $broken = new ChartRefused(self::UNREADABLE);
        if (!is_array($raw) || array_is_list($raw) && $raw !== []) throw $broken;
        $levels = $raw['levels'] ?? null;
        if (!is_array($levels) || !array_is_list($levels)) throw $broken;
        if (count($levels) < self::MIN_LEVELS || count($levels) > self::MAX_LEVELS) throw new ChartRefused(self::LEVELS_COUNT);
        $ids = [];
        $names = [];
        $outLevels = [];
        foreach ($levels as $l) {
            if (!is_array($l) || !is_string($l['id'] ?? null) || preg_match(self::LEVEL_ID, $l['id']) !== 1 || isset($ids[$l['id']])) throw $broken;
            $name = self::levelName($l['name'] ?? null);
            $key = mb_strtolower($name);
            if (isset($names[$key])) throw new ChartRefused(self::LEVEL_TWICE);
            $ids[$l['id']] = true;
            $names[$key] = true;
            $outLevels[] = ['id' => $l['id'], 'name' => $name];
        }
        $teamLevel = $raw['team_level'] ?? null;
        if (!is_string($teamLevel) || !isset($ids[$teamLevel])) throw new ChartRefused(self::ONE_TEAM_LEVEL);
        if ($outLevels[0]['id'] === $teamLevel) throw new ChartRefused(self::TEAM_LEVEL_TOP);

        $roles = $raw['roles'] ?? [];
        if (!is_array($roles) || ($roles !== [] && array_is_list($roles))) throw $broken;
        $outRoles = [];
        foreach ($roles as $role => $level) {
            // Spec 419 amendment 2: an old spelling of a role (e.g. "Marketing", now "Marketing Staff 1") still reads.
            $role = \App\Support\AccountRoles::canonical((string) $role) ?? (string) $role;
            if (!in_array($role, self::mappableRoles(), true) || !is_string($level) || !isset($ids[$level])) throw $broken;
            $outRoles[$role] ??= $level;
        }

        $metas = $raw['boxes'] ?? [];
        if (!is_array($metas) || ($metas !== [] && array_is_list($metas))) throw $broken;
        $outBoxes = [];
        $pageTeam = [];
        $all = 0;
        foreach ($metas as $id => $m) {
            $id = (string) $id;
            if (!isset($boxes[$id]) || !is_array($m) || !array_key_exists('level', $m) || !array_key_exists('team', $m)) throw $broken;
            // Spec 435: a Team box (kind team, holding a team of its own) or a slot box (no team); never both.
            $kind = $m['kind'] ?? null;
            $slot = $m['slot'] ?? null;
            if ((array_key_exists('kind', $m) && $kind !== self::KIND_TEAM) || (array_key_exists('slot', $m) && $slot !== self::SLOT_LEADER && $slot !== self::SLOT_MEMBER)
                || ($kind !== null && $slot !== null) || ($kind !== null && (!is_array($m['team']) || array_key_exists('with', $m['team'])))) throw $broken;
            if ($slot !== null && $m['team'] !== null) throw new ChartRefused(self::SLOT_HOLDS_NO_BOX);
            // Spec 439: only a slot may say it has no title of its own.
            if (array_key_exists('no_title', $m) && ($m['no_title'] !== true || $slot === null)) throw $broken;
            $level = $m['level'];
            if ($level !== null && (!is_string($level) || !isset($ids[$level]))) throw $broken;
            $team = $m['team'];
            if (is_array($team) && array_key_exists('with', $team)) {
                // Spec 417: a joined Team Leader box: {with: the team's first box}, on the team level; checked below.
                if (array_keys($team) !== ['with'] || !is_string($team['with']) || !isset($boxes[$team['with']]) || $team['with'] === $id) throw $broken;
                if ($level !== $teamLevel) {
                    $label = $outLevels[array_search($teamLevel, array_column($outLevels, 'id'), true)]['name'];
                    throw new ChartRefused('A team can only be on a box of the level "' . $label . '".');
                }
                $outBoxes[$id] = ['level' => $level, 'team' => ['with' => $team['with']]];
                continue;
            }
            if ($team !== null) {
                if (!is_array($team) || !array_key_exists('name', $team) || !array_key_exists('pages', $team)) throw $broken;
                // Spec 417: the dated commission rules (none on a team saved before 417).
                $rules = null;
                if (array_key_exists('commission', $team)) {
                    if (array_diff(array_keys($team), ['name', 'pages', 'commission']) !== [] || !is_array($team['commission']) || !array_is_list($team['commission'])
                        || count($team['commission']) > self::MAX_RULES) throw $broken;
                    $rules = array_map(fn ($r) => self::rule($r, true), $team['commission']);
                    $dates = array_column($rules, 'from');
                    $sorted = $dates;
                    sort($sorted);
                    if ($dates !== $sorted || count(array_unique($dates)) !== count($dates)) throw $broken;
                }
                try {
                    $teamName = self::title($team['name']);
                } catch (ChartRefused) {
                    throw new ChartRefused(self::TEAM_NAME);
                }
                if ($level !== $teamLevel) {
                    $label = $outLevels[array_search($teamLevel, array_column($outLevels, 'id'), true)]['name'];
                    throw new ChartRefused('A team can only be on a box of the level "' . $label . '".');
                }
                $pages = $team['pages'];
                if ($pages === self::ALL_PAGES) {
                    if (++$all > 1) throw new ChartRefused(self::ONE_ALL);
                } else {
                    if (!is_array($pages) || !array_is_list($pages) || count($pages) > self::MAX_TEAM_PAGES) throw $broken;
                    foreach ($pages as $page) {
                        if (!is_string($page) || $page === '' || mb_strlen($page) > 255) throw $broken;
                        $key = \App\Support\Company::pageKey($page);
                        if (isset($pageTeam[$key])) throw new ChartRefused(self::PAGE_TWICE);
                        $pageTeam[$key] = $id;
                    }
                }
                $team = ['name' => $teamName, 'pages' => $pages] + ($rules === null ? [] : ['commission' => $rules]);
            }
            if ($level === null && $team === null && $slot === null) continue;
            $outBoxes[$id] = ['level' => $level, 'team' => $team] + ($kind === null ? [] : ['kind' => $kind]) + ($slot === null ? [] : ['slot' => $slot])
                + (($m['no_title'] ?? null) === true ? ['no_title' => true] : []);
        }
        // Spec 417: a joined box names a box that holds a team itself (not one that joined another).
        foreach ($outBoxes as $m) {
            if (isset($m['team']['with']) && (($outBoxes[$m['team']['with']]['team'] ?? null) === null || isset($outBoxes[$m['team']['with']]['team']['with']))) throw $broken;
        }
        // Spec 435: a Team box holds no person and no joined box; a slot sits directly under a Team box and holds no box;
        // a Team box has at most 2 leader slots and 6 member slots.
        $slotCount = [];
        foreach ($outBoxes as $id => $m) {
            if (isset($m['kind']) && $boxes[$id]['user_id'] !== null) throw new ChartRefused(self::TEAM_BOX_PERSON);
            if (isset($m['team']['with']) && isset($outBoxes[$m['team']['with']]['kind'])) throw new ChartRefused(self::IN_SLOTS);
            if (!isset($m['slot'])) continue;
            $parent = $boxes[$id]['parent_id'];
            if ($parent === null || !isset($outBoxes[$parent]['kind'])) throw new ChartRefused(self::SLOT_STAYS);
            $slotCount[$parent][$m['slot']] = ($slotCount[$parent][$m['slot']] ?? 0) + 1;
        }
        foreach ($boxes as $box) {
            if ($box['parent_id'] !== null && isset($outBoxes[$box['parent_id']]['slot'])) throw new ChartRefused(self::SLOT_HOLDS_NO_BOX);
        }
        foreach ($slotCount as $card => $n) {
            $teamName = (string) $outBoxes[$card]['team']['name'];
            if (($n[self::SLOT_LEADER] ?? 0) > self::MAX_LEADERS) throw new ChartRefused(self::leadersFull($teamName));
            if (($n[self::SLOT_MEMBER] ?? 0) > self::MAX_MEMBERS) throw new ChartRefused(self::membersFull($teamName));
        }
        // Teams don't nest: no team box (a team's first box or a joined one) has a team box above it.
        foreach ($outBoxes as $id => $m) {
            if ($m['team'] === null) continue;
            $steps = 0;
            for ($at = $boxes[$id]['parent_id']; $at !== null && ++$steps <= count($boxes); $at = $boxes[$at]['parent_id']) {
                if (($outBoxes[$at]['team'] ?? null) !== null) throw new ChartRefused(self::TEAM_NESTED);
            }
        }

        // Any array: a page key like "0" decodes as a list index.
        $held = $raw['held'] ?? [];
        if (!is_array($held)) throw $broken;
        $outHeld = [];
        foreach ($held as $key => $box) {
            if (!is_string($box) || !isset($boxes[$box])) throw $broken;
            if (isset($pageTeam[(string) $key])) continue; // in a team again
            $outHeld[(string) $key] = $box;
        }

        // Spec 419b-2 B3: the saved places are not in the org part (a `layout` key here, never live, is left out).
        return ['levels' => $outLevels, 'team_level' => $teamLevel, 'roles' => $outRoles, 'boxes' => $outBoxes, 'held' => $outHeld];
    }
}
