<?php

namespace App\Support\CompanyMove;

/** Spec 372: row comparison for the freeze pass and --verify (encrypted values by their plain text, numbers by value). */
class Compare
{
    /** @return array<int, string> the columns that differ */
    public static function rows(Context $ctx, string $table, array $want, array $have): array
    {
        $enc = Catalog::get($table)[3]['enc'] ?? [];
        $out = [];
        foreach ($ctx->writable($table) as $c) {
            if (!array_key_exists($c, $want)) continue;
            $a = $want[$c];
            $b = $have[$c] ?? null;
            if (in_array($c, $enc, true)) {
                $a = $ctx->plain($a, false);
                $b = $ctx->plain($b, false);
            }
            if (!self::same($a, $b)) $out[] = $c;
        }

        return $out;
    }

    public static function same(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) return $a === $b || ($a === null && $b === '') || ($a === '' && $b === null);
        if (is_bool($a)) $a = (int) $a;
        if (is_bool($b)) $b = (int) $b;
        if (is_numeric($a) && is_numeric($b)) return (float) $a === (float) $b;

        return (string) $a === (string) $b;
    }
}
