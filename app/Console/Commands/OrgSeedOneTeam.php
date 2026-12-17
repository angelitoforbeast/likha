<?php

namespace App\Console\Commands;

use App\Services\SiteIdentity\IdentityError;
use App\Services\SiteIdentity\People;
use App\Support\AccountRoles;
use App\Support\Company;
use App\Support\OrgChart\ChartRefused;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\OrgChartStore;
use App\Support\OrgChart\TeamPages;
use App\Support\UserCompanies;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Spec 389, a one-time data step run by hand (never on deploy): one team that holds every page of a company.
 *
 * - The org part with the default levels and role map, if the chart has none.
 * - The team box: the box whose team has the company's name, else a new box with that name on the team level, team
 *   "all pages", under the first box of an active CEO or Owner of the company (else the first box on the top level,
 *   else the top of the chart). Refused when another team already holds all pages.
 * - People: every active Marketing - OIC and Marketing Staff 1 person of the company, lowest user id first. The first OIC in no
 *   box sits in the team box when it is vacant; everyone else gets a box on the level below the team level under it.
 *   Anyone already in the team is left there; anyone in a box elsewhere is not moved (printed, to place by hand).
 * `--dry-run` prints the plan and writes nothing; a second run says "Nothing to do." The whole change is one write of
 * the company's chart (OrgChartStore: lock, version), so the other company is never touched.
 */
class OrgSeedOneTeam extends Command
{
    protected $signature = 'org:seed-one-team
        {--company= : the company (its slug)}
        {--dry-run : print the plan and write nothing}';

    protected $description = 'Spec 389: one team holding all pages of a company, with its Marketing - OIC and Marketing Staff 1 people';

    /** At most this many people read (bounded). */
    private const PEOPLE = 2000;

    public function handle(): int
    {
        $co = mb_strtolower(trim((string) $this->option('company')));
        if (!Company::valid($co)) return $this->refuse('Give --company=<slug> of a company of this server.');
        if (!Company::isActive($co)) return $this->refuse("Company {$co} is not active on this server.");
        $dry = (bool) $this->option('dry-run');

        [$chart, $version] = OrgChartStore::read($co);
        if ($chart === null) return $this->refuse("The chart of {$co} can't be read. Nothing was written.");
        $people = $this->people($co);
        $pages = TeamPages::companyPages($co);
        try {
            [$next, $lines] = self::plan($chart, $co, $people, $pages);
        } catch (ChartRefused $e) {
            return $this->refuse($e->getMessage() . ' Nothing was written.');
        }
        $this->line("Company {$co}: " . count($pages) . ' pages, ' . count($people['oic']) . ' Marketing - OIC, ' . count($people['marketing']) . ' Marketing Staff 1.');
        foreach ($lines as $line) $this->line('- ' . $line);
        if ($next->toArray() === $chart->toArray()) {
            $this->info('Nothing to do.');

            return self::SUCCESS;
        }
        if ($dry) {
            $this->info('Dry run: nothing was written.');

            return self::SUCCESS;
        }

        try {
            [, $saved] = OrgChartStore::change($co, ['version' => $version], fn (OrgChart $current) => self::plan($current, $co, $people, $pages)[0]);
        } catch (IdentityError $e) {
            return $this->refuse($e->getMessage() . ' Nothing was written.');
        }
        $this->info("Done. The chart of {$co} is now version {$saved}.");

        return self::SUCCESS;
    }

    /**
     * The change, on a chart already read (no database).
     *
     * @param  array{oic: array<int, string>, marketing: array<int, string>, top: list<int>}  $people  id => name, lowest id first
     * @param  array<string, string>  $pages  page key => name
     * @return array{0: OrgChart, 1: list<string>}
     */
    public static function plan(OrgChart $chart, string $co, array $people, array $pages): array
    {
        $lines = [];
        $c = $chart;
        if (!$c->hasOrg()) {
            $c = $c->setRoles($c->org()['roles']);
            $lines[] = 'Writes the default levels (' . implode(', ', array_column($c->org()['levels'], 'name')) . ') and role map.';
        }
        $org = $c->org();
        $levelName = array_column($org['levels'], 'name', 'id');
        $name = Company::name($co);

        $team = null;
        foreach ($c->teamBoxes() as $box) {
            if (mb_strtolower($c->meta($box)['team']['name']) === mb_strtolower($name)) $team = $box;
        }
        if ($team === null) {
            foreach ($c->teamBoxes() as $box) {
                if ($c->meta($box)['team']['pages'] === OrgChart::ALL_PAGES) {
                    throw new ChartRefused('The team "' . $c->meta($box)['team']['name'] . '" already holds all pages.');
                }
            }
            $parent = null;
            foreach ($c->boxes() as $b) {
                if ($b['user_id'] !== null && in_array($b['user_id'], $people['top'], true)) {
                    $parent = $b['id'];
                    break;
                }
            }
            if ($parent === null) {
                foreach ($c->boxes() as $b) {
                    if ($c->meta($b['id'])['level'] === $org['levels'][0]['id']) {
                        $parent = $b['id'];
                        break;
                    }
                }
            }
            $c = $c->addBox($name, $parent, bin2hex(random_bytes(16)));
            $team = (string) $c->lastAdded();
            $c = $c->setTeam($team, ['name' => $name, 'pages' => OrgChart::ALL_PAGES], $pages);
            $lines[] = 'Adds the box "' . $name . '" (' . $levelName[$org['team_level']] . ') ' . ($parent === null ? 'at the top of the chart' : 'under "' . $c->box($parent)['title'] . '"')
                . ', team "' . $name . '" with all pages (' . count($pages) . ' now, and any added later).';
        } else {
            $lines[] = 'The team "' . $name . '" is already in the chart (box "' . $c->box($team)['title'] . '"); its pages are kept.';
        }

        $inTeam = fn (OrgChart $c, string $box) => $box === $team || in_array($team, $c->above($box), true);
        $taken = [];
        if ($c->box($team)['user_id'] === null) {
            foreach ($people['oic'] as $id => $who) {
                if ($c->boxOf($id) !== null) continue;
                $c = $c->put($team, $id, $who);
                $taken[$id] = true;
                $lines[] = "User {$id} (Marketing - OIC) is the Team Leader of \"{$name}\".";
                break;
            }
        }
        $teamIndex = $c->teamLevelIndex();
        $staffLevel = $org['levels'][$teamIndex + 1] ?? null;
        $placed = 0;
        foreach ([AccountRoles::MARKETING_OIC => $people['oic'], AccountRoles::MARKETING => $people['marketing']] as $role => $list) {
            foreach ($list as $id => $who) {
                if (isset($taken[$id])) continue;
                $box = $c->boxOf($id);
                if ($box !== null) {
                    if (!$inTeam($c, (string) $box['id'])) $lines[] = "User {$id} ({$role}) is in \"{$box['title']}\", outside the team: not moved. Place them by hand.";
                    continue;
                }
                $c = $c->addBox($staffLevel['name'] ?? 'Staff', $team, bin2hex(random_bytes(16)));
                $new = (string) $c->lastAdded();
                if ($staffLevel !== null) $c = $c->setBoxLevel($new, $staffLevel['id']);
                $c = $c->put($new, $id, $who);
                $lines[] = "User {$id} ({$role}) gets a box \"" . ($staffLevel['name'] ?? 'Staff') . "\" in the team.";
                $placed++;
            }
        }
        if ($placed === 0 && $taken === []) $lines[] = 'Every Marketing - OIC and Marketing Staff 1 person is already placed.';

        return [$c, $lines];
    }

    /** @return array{oic: array<int, string>, marketing: array<int, string>, top: list<int>} the active people of $co, lowest id first */
    private function people(string $co): array
    {
        $ids = UserCompanies::scope(DB::table('users'), 'users.id', $co)->orderBy('users.id')->limit(self::PEOPLE)->pluck('users.id')->all();
        $out = ['oic' => [], 'marketing' => [], 'top' => []];
        $rows = People::rowsOf($ids);
        ksort($rows);
        foreach ($rows as $id => $row) {
            if (People::inactive($row['profile']?->status)) continue;
            $role = AccountRoles::canonical($row['profile']?->role);
            if ($role === AccountRoles::MARKETING_OIC) $out['oic'][(int) $id] = People::shape($row)['name'];
            elseif ($role === AccountRoles::MARKETING) $out['marketing'][(int) $id] = People::shape($row)['name'];
            elseif (AccountRoles::isCeoOrOwner($role)) $out['top'][] = (int) $id;
        }

        return $out;
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
