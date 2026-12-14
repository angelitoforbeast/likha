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
    private function __construct(private array $boxes, private array $adds, private ?string $lastAdded = null) {}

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

    /** @return array{v: int, boxes: list<array{id: string, title: string, parent_id: ?string, user_id: ?int}>, adds: list<string>} */
    public function toArray(): array
    {
        return ['v' => self::VERSION, 'boxes' => array_values($this->boxes), 'adds' => $this->adds];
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
        if (!is_string($key) || preg_match(self::KEY, $key) !== 1) throw new ChartRefused(self::BAD_KEY);
        $title = self::title($title);
        if (in_array($key, $this->adds, true)) return new self($this->boxes, $this->adds); // a double submit
        if ($parentId !== null && !isset($this->boxes[$parentId])) throw new ChartRefused(self::NO_PARENT);
        if (count($this->boxes) >= self::MAX_BOXES) throw new ChartRefused(self::FULL);
        do {
            $id = bin2hex(random_bytes(6));
        } while (isset($this->boxes[$id]));
        $boxes = $this->boxes + [$id => ['id' => $id, 'title' => $title, 'parent_id' => $parentId, 'user_id' => null]];

        return (new self($boxes, array_slice([...$this->adds, $key], -self::MAX_ADDS), $id))->checked();
    }

    public function rename(string $id, mixed $title): self
    {
        $boxes = $this->boxes;
        $boxes[$this->existing($id)]['title'] = self::title($title);

        return (new self($boxes, $this->adds))->checked();
    }

    /** Moves a box (and everything under it) under another box, or under the company with null. */
    public function reparent(string $id, ?string $parentId): self
    {
        $box = $this->boxes[$this->existing($id)];
        if ($parentId !== null && !isset($this->boxes[$parentId])) throw new ChartRefused(self::NO_PARENT);
        if ($parentId === $id || in_array($parentId, array_column($this->below($id), 'id'), true)) throw new ChartRefused(self::CYCLE);
        if ($box['parent_id'] === $parentId) return $this;
        $boxes = $this->boxes;
        $boxes[$id]['parent_id'] = $parentId;

        return (new self($boxes, $this->adds))->checked();
    }

    /** Puts a person in a vacant box. The same person in the same box again changes nothing. */
    public function put(string $id, int $userId, string $name): self
    {
        $box = $this->boxes[$this->existing($id)];
        if ($box['user_id'] === $userId) return $this;
        $current = $this->boxOf($userId);
        if ($current !== null) throw new ChartRefused($name . ' is already in "' . $current['title'] . '". Use Move instead.');
        if ($box['user_id'] !== null) throw new ChartRefused(self::TAKEN);
        $boxes = $this->boxes;
        $boxes[$id]['user_id'] = $userId;

        return (new self($boxes, $this->adds))->checked();
    }

    /** Moves a person from their box to a vacant box in one step. */
    public function move(int $userId, string $toId): self
    {
        $to = $this->boxes[$this->existing($toId)];
        $from = $this->boxOf($userId);
        if ($from === null) throw new ChartRefused(self::NOT_IN_A_BOX);
        if ($from['id'] === $toId) return $this;
        if ($to['user_id'] !== null) throw new ChartRefused(self::TAKEN);
        $boxes = $this->boxes;
        $boxes[$from['id']]['user_id'] = null;
        $boxes[$toId]['user_id'] = $userId;

        return (new self($boxes, $this->adds))->checked();
    }

    /** Takes the person out of the box; the box stays, vacant. */
    public function takeOut(string $id): self
    {
        $box = $this->boxes[$this->existing($id)];
        if ($box['user_id'] === null) return $this;
        $boxes = $this->boxes;
        $boxes[$id]['user_id'] = null;

        return (new self($boxes, $this->adds))->checked();
    }

    /** Removes a box with no boxes under it and no one in it. A box already gone changes nothing. */
    public function remove(string $id, ?string $occupantName = null): self
    {
        if (!isset($this->boxes[$id])) return $this;
        if ($this->below($id) !== []) throw new ChartRefused(self::HAS_CHILDREN);
        if ($this->boxes[$id]['user_id'] !== null) throw new ChartRefused('Take ' . ($occupantName ?? 'the person') . ' out of this box first.');
        $boxes = $this->boxes;
        unset($boxes[$id]);

        return (new self($boxes, $this->adds))->checked();
    }

    /** The same boxes with no add keys (an import starts its own list). */
    public function withoutAdds(): self
    {
        return (new self($this->boxes, []))->checked();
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

        return new self($boxes, $adds);
    }
}
