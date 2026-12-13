<?php

namespace App\Support\CompanyMove;

/**
 * Spec 372: row comparison for catchup and --verify (encrypted values by their plain text, numbers by value, JSON by
 * content: 372l, MySQL hands a JSON column back as `[8, 49]` / `{"a": 1}` with its own key order, a remap writes `[8,49]`).
 */
class Compare
{
    /** @return array<int, string> the columns that differ */
    public static function rows(Context $ctx, string $table, array $want, array $have): array
    {
        $enc = Catalog::get($table)[3]['enc'] ?? [];
        $json = $ctx->jsonColumns($table);
        $out = [];
        foreach ($ctx->writable($table) as $c) {
            if (!array_key_exists($c, $want)) continue;
            $a = $want[$c];
            $b = $have[$c] ?? null;
            if (in_array($c, $enc, true)) {
                $a = $ctx->plain($a, false);
                $b = $ctx->plain($b, false);
            }
            if (in_array($c, $json, true) ? !self::sameJson($a, $b) : !self::same($a, $b)) $out[] = $c;
        }

        return $out;
    }

    /** Two JSON values by content: an object's key order and the spaces do not count, a list's order does. */
    public static function sameJson(mixed $a, mixed $b): bool
    {
        if (self::same($a, $b)) return true;
        if (!is_string($a) || !is_string($b)) return false;
        $x = json_decode($a, true);
        if (json_last_error() !== JSON_ERROR_NONE) return false;
        $y = json_decode($b, true);
        if (json_last_error() !== JSON_ERROR_NONE) return false;

        return self::canonical($x) === self::canonical($y);
    }

    private static function canonical(mixed $v): mixed
    {
        if (!is_array($v)) return $v;
        $v = array_map(fn ($x) => self::canonical($x), $v);
        if (!array_is_list($v)) ksort($v, SORT_STRING);

        return $v;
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
