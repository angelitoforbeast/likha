<?php

namespace App\Services\Jnt;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Spec 405: the Botcake PSID column of the J&T status page, its copy and its sheet export. Each J&T row shows
 * MAX(macro_output.botcake_psid) of the orders with its waybill (NULL when there is none), as the old left join to
 * `(SELECT waybill, MAX(botcake_psid) FROM macro_output GROUP BY waybill)` gave. That derived table grouped every order
 * (~2.87M) on every request; here only the waybills of the rows shown or exported are looked up, a chunk at a time,
 * through the macro_output waybill index.
 *
 * A by-row read: the waybills come from the caller's company-scoped from_jnts rows (a waybill is one parcel).
 */
final class JntPsids
{
    /** Waybills per IN (...) lookup. */
    public const CHUNK = 1000;

    /**
     * Sets botcake_psid on each row (objects with waybill_number). A row without a waybill gets NULL, as the join gave.
     *
     * @param iterable<object> $rows
     */
    public static function attach(iterable $rows): void
    {
        $rows = $rows instanceof Collection ? $rows->all() : (is_array($rows) ? $rows : iterator_to_array($rows, false));

        $wanted = []; // match key => one of its waybills
        foreach ($rows as $r) {
            $wb = $r->waybill_number ?? null;
            if ($wb !== null) $wanted[self::key((string) $wb)] ??= (string) $wb;
        }
        $found = self::lookup(array_values($wanted));

        foreach ($rows as $r) {
            $wb = $r->waybill_number ?? null;
            $r->botcake_psid = $wb === null ? null : ($found[self::key((string) $wb)] ?? null);
        }
    }

    /**
     * @param array<int, string> $waybills
     * @return array<string, mixed> match key => MAX(botcake_psid) of the orders with that waybill
     */
    public static function lookup(array $waybills): array
    {
        $out = [];
        foreach (array_chunk($waybills, self::CHUNK) as $chunk) {
            $groups = DB::table('macro_output')->whereIn('waybill', $chunk)->groupBy('waybill')
                ->get(['waybill', DB::raw('MAX(botcake_psid) AS botcake_psid')]);
            foreach ($groups as $g) $out[self::key((string) $g->waybill)] ??= $g->botcake_psid;
        }

        return $out;
    }

    /**
     * The key two waybills match on, as the join compared them: on MySQL the columns' utf8mb4_unicode_ci collation
     * (case-insensitive, trailing spaces ignored); elsewhere (sqlite, pgsql) the exact value.
     */
    public static function key(string $waybill): string
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) ? mb_strtolower(rtrim($waybill, ' '), 'UTF-8') : $waybill;
    }
}
