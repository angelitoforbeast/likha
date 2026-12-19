<?php

namespace App\Support\OrgChart;

use App\Services\SiteIdentity\IdentityError;
use App\Support\AccountRoles;

/**
 * Spec 389: who may change what in a company's org chart. Every check is made inside the store's lock against the chart
 * about to change, so a chart changed in between can't widen anyone's reach. A refusal is 403 `forbidden`.
 *
 * - Owner, CEO: everything in their company (boxes, people, box levels, teams and their pages, levels, the role map).
 * - Admin (spec 379, while the identity switch is on): the boxes and the people in them, as in 379; not levels, roles,
 *   box levels or teams.
 * - Manager: a person whose role maps to a manager level (between the top level and the team level) and who sits in a
 *   box. Only boxes strictly below their own box: add under their box or below it, rename, move within it, fill,
 *   empty, remove, move people within it; the level of those boxes (only levels below their own), their teams and team
 *   pages (never "all pages", never a page held by a team outside their part of the chart).
 * - Anyone else: nothing.
 * Which company's chart is changed is decided by the caller (the actor's own company), never here.
 */
final class ChartEditor
{
    private function __construct(
        public readonly int $userId,
        public readonly ?string $role,
        private readonly bool $top,
        private readonly bool $admin,
    ) {}

    public static function of(int $userId, ?string $role): self
    {
        $canonical = AccountRoles::canonical($role);
        ChartLog::actAs($userId); // spec 419 amendment 3: the history's "who"

        return new self($userId, $canonical ?? $role, AccountRoles::isCeoOrOwner($role), $canonical === AccountRoles::ADMIN && AccountRoles::adminLive());
    }

    /** Owner or CEO. */
    public function isTop(): bool
    {
        return $this->top;
    }

    /** The 379 chart managers (Owner, CEO, Admin): every box and person. */
    public function managesBoxes(): bool
    {
        return $this->top || $this->admin;
    }

    /**
     * The box a branch editor edits under, or null (not one in this chart). Spec 389: a Manager (a role on a manager
     * level, sitting in a box). Spec 419 amendment 3: also anyone whose box has boxes under it (an OIC / Team Leader):
     * they edit only their own branch, strictly below their box.
     */
    public function managerBox(OrgChart $chart): ?string
    {
        if ($this->managesBoxes()) return null;
        $box = $chart->boxOf($this->userId);
        if ($box === null) return null;
        $id = (string) $box['id'];
        // Spec 435: a Team Leader in a Team box's slot edits under the Team box, as a Team Leader box with boxes under it
        // edits under itself (members there). Never the slots: those are team changes (box()).
        $slot = $chart->slotOf($id);
        if ($slot !== null && $slot['role'] === OrgChart::SLOT_LEADER) {
            return $chart->isManagerLevel($chart->roleLevel($this->role)) || TeamRoster::staffCount($chart, $slot['team']) > 0 ? $slot['team'] : null;
        }
        if ($chart->isManagerLevel($chart->roleLevel($this->role)) || $chart->children($id) !== []) return $id;

        return null;
    }

    /** Spec 419 amendment 3: the branch box (managerBox) by its newer name. */
    public function branchBox(OrgChart $chart): ?string
    {
        return $this->managerBox($chart);
    }

    /** May change anything at all in this chart (the page's and the API's first check). */
    public function mayEdit(OrgChart $chart): bool
    {
        // Spec 435: a Team Leader of a Team box may add and remove its members (OrgChartStore checks what exactly).
        return $this->managesBoxes() || $this->managerBox($chart) !== null || $this->ledCard($chart) !== null;
    }

    /** Spec 435: the Team box this person is a Team Leader of (they sit in one of its leader slots), or null. */
    public function ledCard(OrgChart $chart): ?string
    {
        $box = $chart->boxOf($this->userId);
        $slot = $box === null ? null : $chart->slotOf((string) $box['id']);

        return $slot !== null && $slot['role'] === OrgChart::SLOT_LEADER ? $slot['team'] : null;
    }

    /** A 379 change of this box (rename, move, fill, empty, remove, a person moved out of or into it). */
    public function box(OrgChart $chart, string $box): void
    {
        // Spec 435: who sits in a Team box's slot is a team change: the rights of a team change on the Team box (so an
        // Admin, or the team's own Team Leader, sees the slots read-only).
        $slot = $chart->box($box) === null ? null : $chart->slotOf($box);
        if ($slot !== null) {
            $this->organize($chart, $slot['team']);

            return;
        }
        if ($this->managesBoxes() || $chart->box($box) === null) return; // a missing box: the store's 404
        if (!$this->below($chart, $box)) throw new IdentityError('forbidden');
    }

    /** A box added or moved under $parent (null: the top of the chart). */
    public function parent(OrgChart $chart, ?string $parent): void
    {
        if ($this->managesBoxes()) return;
        $mine = $this->managerBox($chart);
        if ($mine === null || $parent === null) throw new IdentityError('forbidden');
        if ($chart->box($parent) === null) return; // the chart's own refusal
        if ($parent !== $mine && !$this->below($chart, $parent)) throw new IdentityError('forbidden');
    }

    /**
     * Spec 419: "Delete line" on this box (it becomes not connected). A branch editor may do it on a box strictly below
     * their own; the box then leaves their branch.
     */
    public function unlink(OrgChart $chart, string $box): void
    {
        if ($this->managesBoxes()) return;
        if ($this->managerBox($chart) === null) throw new IdentityError('forbidden');
        $this->box($chart, $box);
    }

    /** The level or the team of this box. */
    public function organize(OrgChart $chart, string $box): void
    {
        if ($this->top) return;
        if ($this->managerBox($chart) === null) throw new IdentityError('forbidden');
        if ($chart->box($box) === null) return;
        if (!$this->below($chart, $box)) throw new IdentityError('forbidden');
    }

    /** A Manager gives only levels below their own. */
    public function level(OrgChart $chart, mixed $level): void
    {
        if ($this->top || $level === null || !is_string($level)) return;
        $given = $chart->levelIndex($level);
        if ($given === null) return; // an unknown level: the chart's own refusal
        $own = $chart->levelIndex($chart->roleLevel($this->role));
        if ($own === null || $given <= $own) throw new IdentityError('forbidden');
    }

    /**
     * A team's pages: never "all pages", and never a page held by a team outside the Manager's part of the chart.
     *
     * @param  array<string, string>  $holders  page key => team box id
     */
    public function pages(OrgChart $chart, ?array $team, array $holders, string $box): void
    {
        if ($this->top || $team === null) return;
        if ($team['pages'] === OrgChart::ALL_PAGES) throw new IdentityError('forbidden');
        $mine = $this->managerBox($chart);
        foreach ($team['pages'] as $name) {
            $holder = $holders[\App\Support\Company::pageKey($name)] ?? null;
            if ($holder === null || $holder === $box || $holder === $mine) continue;
            if (!$this->below($chart, $holder)) throw new IdentityError('forbidden');
        }
    }

    /** Levels and the role map. */
    public function levels(): void
    {
        if (!$this->top) throw new IdentityError('forbidden');
    }

    /** True when $box is strictly below the Manager's own box. */
    private function below(OrgChart $chart, string $box): bool
    {
        $mine = $this->managerBox($chart);

        return $mine !== null && in_array($mine, $chart->above($box), true);
    }
}
