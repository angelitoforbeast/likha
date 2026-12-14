<?php

namespace App\Support\OrgChart;

use App\Services\SiteIdentity\IdentityError;
use App\Services\SiteIdentity\People;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Spec 379 S-379.D: one org chart per company, in two app_settings rows (no new table):
 * - `company.<slug>.org_chart`: the JSON {v:1, boxes, adds};
 * - `company.<slug>.org_chart_version`: an integer, +1 on every change.
 * Every change runs in one transaction that locks the version row (SELECT … FOR UPDATE), reads the chart again inside
 * the lock, refuses a stale `version` (409 `stale_chart` with the current chart), applies one change and saves. The
 * site page and the bot's API both write through here, so neither overwrites the other silently.
 *
 * A person may sit in a box only while they are an active person of the company (People::find, so never another
 * company's). A box whose person was deactivated shows "vacant (left)" and takes a new person.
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

    /** @return array{0: ?OrgChart, 1: int} the chart (null: can't be read) and its version */
    public static function read(string $co): array
    {
        $rows = DB::table('app_settings')->whereIn('key', [self::chartKey($co), self::versionKey($co)])->pluck('value', 'key');

        return [OrgChart::fromStored($rows[self::chartKey($co)] ?? null), (int) ($rows[self::versionKey($co)] ?? 0)];
    }

    /** The chart as the API gives it: {v, version, boxes}. */
    public static function view(OrgChart $chart, int $version): array
    {
        return ['v' => OrgChart::VERSION, 'version' => $version, 'boxes' => $chart->boxes()];
    }

    /** The current chart for an answer; chart_unreadable when it can't be read. */
    public static function current(string $co): array
    {
        [$chart, $version] = self::read($co);
        if ($chart === null) throw new IdentityError('chart_unreadable');

        return self::view($chart, $version);
    }

    // ---- the changes (each one write) ----

    public static function add(string $co, array $body): array
    {
        $parent = self::parentId($body['parent_id'] ?? null);

        return self::write($co, $body, fn (OrgChart $c) => $c->addBox($body['title'] ?? null, $parent, $body['add_key'] ?? null));
    }

    /** PATCH a box: exactly one of title (rename), parent_id (move under), user_id (fill; null empties it). */
    public static function patch(string $co, string $box, array $body): array
    {
        $box = self::boxId($box);
        $given = array_values(array_filter(['title', 'parent_id', 'user_id'], fn ($k) => array_key_exists($k, $body)));
        if (count($given) !== 1) throw IdentityError::invalid('Send exactly one of title, parent_id or user_id.');

        return match ($given[0]) {
            'title' => self::write($co, $body, fn (OrgChart $c) => $c->rename($box, $body['title'])),
            'parent_id' => self::write($co, $body, fn (OrgChart $c) => $c->reparent($box, self::parentId($body['parent_id']))),
            'user_id' => $body['user_id'] === null
                ? self::write($co, $body, fn (OrgChart $c) => $c->takeOut($box))
                : self::write($co, $body, function (OrgChart $c) use ($co, $box, $body) {
                    [$id, $name] = self::eligible($co, $body['user_id']);

                    return self::clearLeft($c, $co, $box)->put($box, $id, $name);
                }),
        };
    }

    public static function remove(string $co, string $box, array $body): array
    {
        $box = self::boxId($box);

        return self::write($co, $body, function (OrgChart $c) use ($co, $box) {
            // Unlike the bot's chart (a box already gone is no change), a box not in this company's chart is 404: the
            // version check has already refused a stale double submit.
            if ($c->box($box) === null) throw new BoxMissing();
            $occupant = $c->box($box)['user_id'];

            return $c->remove($box, $occupant === null ? null : self::nameOf($occupant));
        });
    }

    /** POST moves: a person from their box to another vacant box. */
    public static function move(string $co, array $body): array
    {
        $to = self::boxId($body['box_id'] ?? null);

        return self::write($co, $body, function (OrgChart $c) use ($co, $to, $body) {
            [$id] = self::eligible($co, $body['user_id'] ?? null);

            return self::clearLeft($c, $co, $to)->move($id, $to);
        });
    }

    /** PUT chart, mode import: a whole chart into an empty one (the bot's one-time migration). */
    public static function import(string $co, array $body): array
    {
        if (($body['mode'] ?? null) !== 'import') throw IdentityError::invalid('Send mode "import".');

        return self::write($co, $body, function (OrgChart $c) use ($co, $body) {
            if ($c->boxes() !== []) throw new ChartRefused(self::IMPORT_EMPTY);
            $given = is_array($body['chart'] ?? null) ? $body['chart'] : [];
            $new = OrgChart::parse(['v' => $given['v'] ?? null, 'boxes' => $given['boxes'] ?? null])->withoutAdds();
            foreach ($new->boxes() as $box) {
                if ($box['user_id'] !== null) self::eligible($co, $box['user_id']);
            }

            return $new;
        });
    }

    /**
     * One change under the lock. $change gets the current chart and returns the next one.
     *
     * @param  Closure(OrgChart): OrgChart  $change
     */
    private static function write(string $co, array $body, Closure $change): array
    {
        $expected = $body['version'] ?? null;
        if (is_string($expected) && ctype_digit($expected)) $expected = (int) $expected;
        if (!is_int($expected) || $expected < 0) throw IdentityError::invalid('Send the chart version you edited.');

        try {
            return DB::transaction(function () use ($co, $expected, $change) {
                DB::table('app_settings')->insertOrIgnore(['key' => self::versionKey($co), 'value' => '0', 'created_at' => now(), 'updated_at' => now()]);
                $version = (int) DB::table('app_settings')->where('key', self::versionKey($co))->lockForUpdate()->value('value');
                $stored = DB::table('app_settings')->where('key', self::chartKey($co))->value('value');
                $chart = OrgChart::fromStored($stored);
                if ($chart === null) throw new IdentityError('chart_unreadable');
                if ($version !== $expected) throw new IdentityError('stale_chart', null, ['chart' => self::view($chart, $version)]);

                $next = $change($chart);
                if ($next->toArray() === $chart->toArray()) return self::view($chart, $version);

                $version++;
                DB::table('app_settings')->updateOrInsert(['key' => self::chartKey($co)],
                    ['value' => OrgChart::encode($next->toArray()), 'updated_at' => now()]);
                DB::table('app_settings')->where('key', self::versionKey($co))->update(['value' => (string) $version, 'updated_at' => now()]);

                return self::view($next, $version);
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
