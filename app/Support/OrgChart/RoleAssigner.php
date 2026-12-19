<?php

namespace App\Support\OrgChart;

use App\Services\SiteIdentity\People;
use App\Support\AccountRoles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 419 amendment 3: who may change whose role (Assign roles on the site, the identity API for the bot).
 *
 * - Owner, CEO: everyone of their company, as before (the callers keep their own rules for them: the Owner role, one
 *   Owner per company, the last CEO).
 * - A branch editor (ChartEditor::branchBox: a Manager in a box, or anyone whose box has boxes under it): only people
 *   whose boxes are strictly below their own box; only roles of their own department ranked below their own role; only
 *   people whose current role is empty or such a role. Never Owner, CEO or Admin. Nobody raises someone to their own
 *   rank or above.
 * - Anyone else: no one.
 *
 * Department and rank are rows, not code: the roles table's `department` and `rank` columns (migration 419400 fills them
 * from RoleList::LADDER; the CEO edits them on /roles/index). A role is matched trimmed, inner spaces collapsed, any case,
 * and the old spelling "Marketing" reads as "Marketing Staff 1".
 */
final class RoleAssigner
{
    public const NOT_IN_BRANCH = 'This person is not under your box in the org chart.';
    public const NO_RANK = 'Your role has no department and rank, so you cannot give roles.';
    public const TARGET_ABOVE = 'You can change only people with no role or a %s role ranked below yours.';
    public const ROLE_ABOVE = 'You can give only %s roles ranked below yours.';

    /** @var array<string, array{role: string, department: ?string, rank: ?int}>|null */
    private ?array $ladder = null;

    private bool $chartRead;

    private function __construct(
        public readonly int $userId,
        public readonly ?string $role,
        public readonly string $co,
        private ?OrgChart $chart,
        private readonly bool $top,
        private readonly ?string $branchBox,
    ) {
        $this->chartRead = $chart !== null || !$top;
    }

    /** The Owner's and the CEO's chart is read only when needed (a history row's box), not to open the page. */
    public static function of(int $userId, ?string $role, string $co, ?OrgChart $chart = null): self
    {
        $top = AccountRoles::isCeoOrOwner($role);
        if (!$top) $chart ??= self::chartOf($co);
        $branch = null;
        if (!$top && $chart !== null) $branch = ChartEditor::of($userId, $role)->branchBox($chart);
        ChartLog::actAs($userId);

        return new self($userId, $role, $co, $chart, $top, $branch);
    }

    /** The company's org chart (null: none or unreadable). */
    public function chart(): ?OrgChart
    {
        if (!$this->chartRead) {
            $this->chart = self::chartOf($this->co);
            $this->chartRead = true;
        }

        return $this->chart;
    }

    /** The company's chart, or null (none, unreadable, or no settings table). */
    private static function chartOf(string $co): ?OrgChart
    {
        try {
            return OrgChartStore::read($co)[0];
        } catch (\Throwable) {
            return null;
        }
    }

    /** Owner or CEO: every person of the company (the caller's own rules apply). */
    public function isTop(): bool
    {
        return $this->top;
    }

    /** The box this person edits under (null: not a branch editor). */
    public function branchBox(): ?string
    {
        return $this->branchBox;
    }

    public function isBranchEditor(): bool
    {
        return $this->branchBox !== null;
    }

    /** May open Assign roles at all. */
    public function mayOpen(): bool
    {
        return $this->top || $this->branchBox !== null;
    }

    /**
     * Every role of the roles table (guard web) with its department and rank, keyed by the role's compare key.
     *
     * @return array<string, array{role: string, department: ?string, rank: ?int}>
     */
    public static function ladder(): array
    {
        try {
            $columns = Schema::getColumnListing('roles');
            $cols = in_array('department', $columns, true) && in_array('rank', $columns, true);
            $rows = DB::table('roles')->where('guard_name', 'web')->orderBy('id')->limit(1000)->get($cols ? ['name', 'department', 'rank'] : ['name']);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $name = trim((string) $r->name);
            if ($name === '') continue;
            $department = $cols && $r->department !== null && trim((string) $r->department) !== '' ? trim((string) $r->department) : null;
            $rank = $cols && $r->rank !== null ? (int) $r->rank : null;
            $out[self::key($name)] ??= ['role' => $name, 'department' => $department, 'rank' => $rank];
        }

        return $out;
    }

    /** The compare key of a role: canonical spelling when it is in the code's list, trimmed, spaces collapsed, any case. */
    public static function key(?string $role): string
    {
        $role = AccountRoles::canonical($role) ?? $role;

        return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $role)) ?? '');
    }

    /** @return array{role: string, department: ?string, rank: ?int}|null */
    private function entry(?string $role): ?array
    {
        $this->ladder ??= self::ladder();

        return $this->ladder[self::key($role)] ?? null;
    }

    /** The actor's own department, or null. */
    public function department(): ?string
    {
        return $this->entry($this->role)['department'] ?? null;
    }

    /**
     * The roles a branch editor may give, in the roles table's order ([] for anyone else; the Owner and the CEO are not
     * limited here: their callers list roles as before).
     *
     * @return list<string>
     */
    public function giveable(): array
    {
        if ($this->branchBox === null) return [];
        $own = $this->entry($this->role);
        if ($own === null || $own['department'] === null || $own['rank'] === null) return [];
        $this->ladder ??= self::ladder();
        $out = [];
        foreach ($this->ladder as $e) {
            if (AccountRoles::isCeoOrOwner($e['role']) || AccountRoles::canonical($e['role']) === AccountRoles::ADMIN) continue;
            if ($e['department'] === null || $e['rank'] === null) continue;
            if (mb_strtolower($e['department']) !== mb_strtolower($own['department'])) continue;
            if ($e['rank'] >= $own['rank']) continue;
            $out[] = $e['role'];
        }

        return $out;
    }

    public function mayGive(?string $role): bool
    {
        $key = self::key($role);
        foreach ($this->giveable() as $r) {
            if (self::key($r) === $key) return true;
        }

        return false;
    }

    /** A branch editor changes a person whose role is empty or one they may give. */
    public function mayChangeFrom(?string $current): bool
    {
        return trim((string) $current) === '' || $this->mayGive($current);
    }

    /** The person's box is strictly below the branch editor's own box. */
    public function inBranch(int $userId): bool
    {
        if ($this->branchBox === null || $this->chart === null) return false;
        $box = $this->chart->boxOf($userId);

        // Spec 435: the Team Leaders in a Team box's slots stand at the Team box itself, so not in its branch.
        return $box !== null && $this->chart->placeOf((string) $box['id']) !== $this->branchBox && in_array($this->branchBox, $this->chart->above((string) $box['id']), true);
    }

    /**
     * The people in boxes strictly below the branch editor's box (site user ids, chart order).
     *
     * @return list<int>
     */
    public function branchPeople(): array
    {
        if ($this->branchBox === null || $this->chart === null) return [];
        $out = [];
        foreach ($this->chart->below($this->branchBox) as $box) {
            if ($box['user_id'] !== null && $this->chart->placeOf((string) $box['id']) !== $this->branchBox) $out[] = (int) $box['user_id'];
        }

        return array_values(array_unique($out));
    }

    /**
     * Why this person may not get this role from the actor (a sentence), or null when they may. For the Owner and the CEO
     * always null: their callers' own checks decide.
     */
    public function refusal(int $userId, ?string $current, ?string $role): ?string
    {
        if ($this->top) return null;
        if ($this->branchBox === null) return AccountRoles::MESSAGES[AccountRoles::FORBIDDEN];
        if (!$this->inBranch($userId)) return self::NOT_IN_BRANCH;
        $department = $this->department();
        if ($department === null || $this->entry($this->role)['rank'] === null) return self::NO_RANK;
        if (!$this->mayChangeFrom($current)) return sprintf(self::TARGET_ABOVE, $department);
        if (!$this->mayGive($role)) return sprintf(self::ROLE_ABOVE, $department);

        return null;
    }

    /**
     * Every role with its department and rank, for the screens and the bot: [{role, department, rank}].
     *
     * @return list<array{role: string, department: ?string, rank: ?int}>
     */
    public static function departments(): array
    {
        return array_values(self::ladder());
    }

    /**
     * One history row for a person's role change (nothing when the role did not change): kind role, action role_changed,
     * subject the person's name, before -> after, their box and the boxes above it (so a branch editor sees the rows of
     * people below them).
     */
    public static function log(string $co, int $userId, ?string $before, ?string $after, ?OrgChart $chart = null, ?string $name = null): void
    {
        $before = trim((string) $before) === '' ? null : trim((string) $before);
        $after = trim((string) $after) === '' ? null : trim((string) $after);
        if (self::key($before) === self::key($after)) return;
        $chart ??= self::chartOf($co);
        $box = $chart?->boxOf($userId);
        if (trim((string) $name) === '') {
            $row = People::rowsOf([$userId])[$userId] ?? null;
            $name = $row === null ? 'Person #' . $userId : People::shape($row)['name'];
        }
        ChartLog::write($co, ChartLog::KIND_ROLE, 'role_changed', $name, $before, $after,
            $box === null ? null : (string) $box['id'], $userId, $box === null ? [] : $chart->above((string) $box['id']));
    }
}
