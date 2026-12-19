<?php

namespace App\Console\Commands;

use App\Services\SiteIdentity\IdentityError;
use App\Services\SiteIdentity\People;
use App\Support\Company;
use App\Support\OrgChart\ChartLog;
use App\Support\OrgChart\ChartRefused;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\OrgChartStore;
use Illuminate\Console\Command;

/**
 * Spec 435, a one-time data step run by hand (never on deploy): every old-style team of a company (a Team Leader box
 * holding a team, a second Team Leader box that joined it, the boxes under them) becomes a Team box with the same people
 * in its slots, by OrgChart::toTeamCard. The team keeps its box id (so its team id, pages, commission rule, saved place
 * and "last held" pages), so every rule answers as before: page access, team lists, the Team filter, the API's teams.
 *
 * What cannot sit in a slot stays a box under the Team box (still in the team) and is listed: a 7th member or more, and
 * the boxes that were under a member box (a slot holds no boxes). `--dry-run` prints the plan and writes nothing; a
 * second run says "Nothing to do." The whole change is one write of the company's chart (lock, version), and each team
 * converted adds a History row besides the rows of the change itself.
 */
class OrgTeamBoxes extends Command
{
    protected $signature = 'org:team-boxes
        {--company= : the company (its slug)}
        {--dry-run : print the plan and write nothing}';

    protected $description = 'Spec 435: turn the old-style teams of a company into Team boxes (slots for 2 Team Leaders and 6 members)';

    public function handle(): int
    {
        $co = mb_strtolower(trim((string) $this->option('company')));
        if (!Company::valid($co)) return $this->refuse('Give --company=<slug> of a company of this server.');
        if (!Company::isActive($co)) return $this->refuse("Company {$co} is not active on this server.");
        $dry = (bool) $this->option('dry-run');

        [$chart, $version] = OrgChartStore::read($co);
        if ($chart === null) return $this->refuse("The chart of {$co} can't be read. Nothing was written.");
        $names = $this->names($chart);
        try {
            [$next, $reports] = self::plan($chart);
        } catch (ChartRefused $e) {
            return $this->refuse($e->getMessage() . ' Nothing was written.');
        }
        $this->line("Company {$co}: " . count($reports) . ' old-style ' . (count($reports) === 1 ? 'team' : 'teams') . '.');
        foreach (self::lines($chart, $reports, $names) as $line) $this->line($line);
        if ($reports === []) {
            $this->info('Nothing to do.');

            return self::SUCCESS;
        }
        if ($dry) {
            $this->info('Dry run: nothing was written.');

            return self::SUCCESS;
        }

        try {
            [$saved, $savedVersion, $done] = self::write($co, $version);
        } catch (IdentityError $e) {
            return $this->refuse($e->getMessage() . ' Nothing was written.');
        }
        $this->info("Done. {$done} " . ($done === 1 ? 'team is' : 'teams are') . " now Team boxes. The chart of {$co} is now version {$savedVersion}.");

        return self::SUCCESS;
    }

    /**
     * Every old-style team turned into a Team box, on a chart already read (no database), in chart order.
     *
     * @return array{0: OrgChart, 1: list<array{lead: string, name: string, leaders: list<string>, members: list<string>, stays: list<array{box: string, why: string, from?: string}>}>}
     */
    public static function plan(OrgChart $chart): array
    {
        $c = $chart;
        $reports = [];
        foreach ($chart->teamBoxes() as $lead) {
            if ($c->isTeamCard($lead)) continue;
            [$c, $report] = $c->toTeamCard($lead);
            $reports[] = $report;
        }

        return [$c, $reports];
    }

    /**
     * The change written in the chart's lock (planned again on the chart as it is then), with one History row per team.
     *
     * @return array{0: OrgChart, 1: int, 2: int}
     */
    public static function write(string $co, ?int $version): array
    {
        $reports = [];
        [$saved, $savedVersion] = OrgChartStore::change($co, $version === null ? [] : ['version' => $version], function (OrgChart $current) use (&$reports) {
            [$next, $reports] = self::plan($current);

            return $next;
        }, $version === null);
        foreach ($reports as $r) {
            $slots = $saved->box($r['lead']) === null ? ['leaders' => [], 'members' => []] : $saved->slots($r['lead']);
            ChartLog::write($co, ChartLog::KIND_CHART, 'team_box_made', $r['name'], 'Old-style team',
                'Team box: ' . count($slots['leaders']) . ' of ' . OrgChart::MAX_LEADERS . ' Team Leaders, ' . count($slots['members']) . ' of ' . OrgChart::MAX_MEMBERS . ' members'
                . ($r['stays'] === [] ? '' : ', ' . count($r['stays']) . ' ' . (count($r['stays']) === 1 ? 'box' : 'boxes') . ' under it'),
                $r['lead'], null, $saved->box($r['lead']) === null ? [] : $saved->above($r['lead']));
        }

        return [$saved, $savedVersion, count($reports)];
    }

    /**
     * The dry run's lines, read from the chart before the change.
     *
     * @param  list<array>  $reports  from plan()
     * @param  array<int, string>  $names  user id => name
     * @return list<string>
     */
    public static function lines(OrgChart $before, array $reports, array $names): array
    {
        $who = function (string $box) use ($before, $names): string {
            $b = $before->box($box);
            $user = $b['user_id'] ?? null;

            return '"' . ($b['title'] ?? $box) . '" (' . ($user === null ? 'vacant' : ($names[$user] ?? 'Person #' . $user)) . ')';
        };
        $out = [];
        foreach ($reports as $r) {
            $parent = $before->box($r['lead'])['parent_id'] ?? null;
            $team = $before->meta($r['lead'])['team'];
            $out[] = 'Team "' . $r['name'] . '" (box ' . $r['lead'] . ', ' . ($parent === null ? 'not connected' : 'under "' . ($before->box($parent)['title'] ?? $parent) . '"') . '):';
            $out[] = '  - Becomes a Team box (same box id), pages: ' . ($team['pages'] === OrgChart::ALL_PAGES ? 'All pages' : (implode(', ', $team['pages']) ?: 'No pages')) . '.';
            $out[] = '  - Team Leaders (' . count($r['leaders']) . ' of ' . OrgChart::MAX_LEADERS . '): ' . (implode(', ', array_map($who, $r['leaders'])) ?: 'none') . '.';
            $out[] = '  - Members (' . count($r['members']) . ' of ' . OrgChart::MAX_MEMBERS . '): ' . (implode(', ', array_map($who, $r['members'])) ?: 'none') . '.';
            foreach ($r['stays'] as $s) {
                $why = match ($s['why']) {
                    'member' => 'more than ' . OrgChart::MAX_MEMBERS . ' members',
                    'leader' => 'more than ' . OrgChart::MAX_LEADERS . ' Team Leaders',
                    default => 'was under ' . $who($s['from']) . '; a slot holds no boxes',
                };
                $out[] = '  - Stays a box under the Team box: ' . $who($s['box']) . ' (' . $why . ').';
            }
        }

        return $out;
    }

    /** @return array<int, string> the names of the people in the chart's boxes */
    private function names(OrgChart $chart): array
    {
        $ids = [];
        foreach ($chart->boxes() as $b) {
            if ($b['user_id'] !== null) $ids[] = (int) $b['user_id'];
        }
        $out = [];
        foreach (People::rowsOf(array_values(array_unique($ids))) as $id => $row) $out[(int) $id] = People::shape($row)['name'];

        return $out;
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
