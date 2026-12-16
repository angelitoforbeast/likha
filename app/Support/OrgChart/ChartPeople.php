<?php

namespace App\Support\OrgChart;

use App\Services\SiteIdentity\People;
use App\Support\UserCompanies;
use Illuminate\Support\Facades\DB;

/**
 * The people of a company for its org chart: the active ones (the /org-chart page's picker) and, spec 413b, those of
 * them in no box ("Not in a box", on the page and in the identity API's GET chart?org=1 for the bot). Bounded reads.
 */
final class ChartPeople
{
    /** At most this many people (bounded read). */
    public const LIMIT = 2000;

    /** @return array<int, string> id => name, the active people of $co, by name */
    public static function active(string $co): array
    {
        return array_map(fn (array $person) => $person['name'], self::rows($co));
    }

    /**
     * Spec 413b: the bot's person picker, the page's people with only what it shows: site id, name and role (no email,
     * no phone), by name.
     *
     * @return list<array{id: int, name: string, role: ?string}>
     */
    public static function picker(string $co): array
    {
        return array_values(self::rows($co));
    }

    /** @return array<int, array{id: int, name: string, role: ?string}> the active people of $co by id, in name order */
    private static function rows(string $co): array
    {
        $ids = UserCompanies::scope(DB::table('users'), 'users.id', $co)->orderBy('users.id')->limit(self::LIMIT)->pluck('users.id')->all();
        $out = [];
        foreach (People::rowsOf($ids) as $id => $row) {
            if (People::inactive($row['profile']?->status)) continue;
            $shape = People::shape($row);
            $out[(int) $id] = ['id' => (int) $id, 'name' => (string) $shape['name'], 'role' => $shape['role']];
        }
        uasort($out, fn (array $a, array $b) => strnatcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id']);

        return $out;
    }

    /** @return list<array{id: int, name: string}> the active people of $co in no box of $chart, by name */
    public static function unplaced(OrgChart $chart, string $co): array
    {
        $placed = [];
        foreach ($chart->boxes() as $box) {
            if ($box['user_id'] !== null) $placed[(int) $box['user_id']] = true;
        }
        $out = [];
        foreach (self::active($co) as $id => $name) {
            if (!isset($placed[(int) $id])) $out[] = ['id' => (int) $id, 'name' => $name];
        }

        return $out;
    }
}
