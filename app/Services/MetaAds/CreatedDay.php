<?php

namespace App\Services\MetaAds;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Spec 352: the day an ad was created in Ads Manager, kept on its ad_catalog row (ad_created_day, a Manila date).
 * /ads_manager/daily-output lists an ad under "New" on that day. Meta's created_time carries its own offset
 * ("2026-11-09T09:30:00-0800"); it is converted to Manila, never read as the ad account's day.
 *
 * A "created-only" row is one the created-ads list inserted for an ad that has no report row yet: first_started null and
 * an account_id (only that list writes account_id on a row without first_started; AdGroups' ids-only rows have none, and
 * filling their creation day doesn't make them created-only). The other readers of ad_catalog (the catalog viewer,
 * AdGroups' ad set and campaign lists) leave those rows out, so their numbers stay as they were until the ad's first
 * report row.
 */
class CreatedDay
{
    public const COLUMN = 'ad_created_day';

    public const TZ = 'Asia/Manila';

    /** Meta's ISO 8601 time with an offset (or Z), seconds optional. */
    private const ISO = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/D';

    /** Whether ad_catalog has the column (before the migration it has not: nothing is read or written). */
    public static function enabled(): bool
    {
        try {
            return Schema::hasTable('ad_catalog') && Schema::hasColumn('ad_catalog', self::COLUMN);
        } catch (Throwable) {
            return false;
        }
    }

    /** The Unix time of a Meta created_time, or null when it is not a time with an offset (untrusted answer). */
    public static function timestamp(mixed $createdTime): ?int
    {
        if (! is_string($createdTime) || preg_match(self::ISO, trim($createdTime)) !== 1) {
            return null;
        }
        try {
            return Carbon::parse(trim($createdTime))->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    /** The Manila day (Y-m-d) of a Meta created_time, or null. */
    public static function day(mixed $createdTime): ?string
    {
        $t = self::timestamp($createdTime);

        return $t === null ? null : Carbon::createFromTimestamp($t, self::TZ)->format('Y-m-d');
    }

    /** Leaves out the created-only rows (first_started null, inserted with an account by the created-ads list). */
    public static function withoutCreatedOnly($query, ?bool $enabled = null, string $table = '')
    {
        if (! ($enabled ?? self::enabled())) {
            return $query;
        }
        $p = $table === '' ? '' : $table.'.';

        return $query->where(fn ($w) => $w->whereNotNull($p.'first_started')->orWhereNull($p.'account_id'));
    }

    /**
     * Writes the ads of the created-ads list: a new ad_catalog row for an ad it doesn't know (first_started stays null
     * until its first report row), and only the creation day, when missing, for a row that exists.
     *
     * @param  list<array{ad_id: string, ad_set_id: ?string, ad_set_name: ?string, campaign_id: ?string, campaign_name: ?string, page_name: ?string, page_id?: ?string, ad_name: ?string, account_id: string, ad_created_day: string}>  $rows
     * @return array{inserted: int, dated: int}
     */
    public static function store(array $rows): array
    {
        $out = ['inserted' => 0, 'dated' => 0];
        if (! $rows || ! self::enabled()) {
            return $out;
        }
        $now = now()->toDateTimeString();
        // Spec 368c amendment 2: a new row carries the ad's page id and the sync's company (only once the columns are there).
        $pageCol = AdPages::has('ad_catalog', 'page_id');
        $host = AdPages::host('ad_catalog');
        $rows = array_map(function ($r) use ($pageCol, $host) {
            if (!$pageCol) unset($r['page_id']);

            return $r + $host;
        }, $rows);
        foreach (array_chunk($rows, 200) as $chunk) {
            $out['inserted'] += DB::table('ad_catalog')->insertOrIgnore(array_map(fn ($r) => $r + [
                'first_started' => null, 'first_spend_day' => null, 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
            $byDay = [];
            foreach ($chunk as $r) {
                $byDay[$r[self::COLUMN]][] = $r['ad_id'];
            }
            foreach ($byDay as $day => $ids) {
                $out['dated'] += DB::table('ad_catalog')->whereIn('ad_id', $ids)->whereNull(self::COLUMN)
                    ->update([self::COLUMN => $day, 'updated_at' => $now]);
            }
        }

        return $out;
    }
}
