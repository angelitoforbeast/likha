<?php

namespace App\Support;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * One supply_finance_logs row per changed field (old → new) of a /finance/supply write. No row when a value did not
 * change. Called inside the write's own transaction: if the log row cannot be written, the change is rolled back, so
 * a change is never kept without its log. Append-only: nothing in the app updates or deletes these rows.
 */
class SupplyFinanceLog
{
    /** Text kept per value (short; no file data, only file names). */
    private const MAX = 500;

    /**
     * @param array<string, array{0:mixed, 1:mixed}> $changes field => [old, new], already in display form
     */
    public static function write(string $action, string $entity, ?int $entityId, ?int $supplierId, array $changes): int
    {
        $rows = [];
        $role = self::role();
        $now = now();
        foreach ($changes as $field => [$old, $new]) {
            $old = self::text($old);
            $new = self::text($new);
            if ($old === $new) continue;
            $rows[] = [
                'user_id'     => Auth::id(),
                'role'        => $role,
                'action'      => $action,
                'entity'      => $entity,
                'entity_id'   => $entityId,
                'supplier_id' => $supplierId,
                'field'       => mb_substr((string) $field, 0, 190),
                'old_value'   => $old,
                'new_value'   => $new,
                'created_at'  => $now,
            ];
        }
        if ($rows) \App\Support\Company::table('supply_finance_logs')->insert(array_map(fn ($r) => $r + \App\Support\Company::hostColumns(), $rows));

        return count($rows);
    }

    /** Money as it is stored: two decimals, no thousands separator. */
    public static function money(mixed $v): ?string
    {
        return $v === null || $v === '' ? null : number_format((float) $v, 2, '.', '');
    }

    /** A date (Carbon, string or null) as Y-m-d. */
    public static function date(mixed $v): ?string
    {
        if ($v === null || $v === '') return null;

        return $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : substr((string) $v, 0, 10);
    }

    private static function text(mixed $v): ?string
    {
        if ($v === null) return null;
        $s = trim((string) $v);

        return $s === '' ? null : mb_substr($s, 0, self::MAX);
    }

    private static function role(): ?string
    {
        $role = SupplyAccess::role(Auth::user());

        return $role === null ? null : mb_substr($role, 0, 60);
    }
}
