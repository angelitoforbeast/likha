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

    /**
     * Two JSON values by content (372m F6): an object's key order and the spaces do not count; a list's order, `{}`
     * against `[]`, and a value's type (1 against "1", 1 against 1.0) do. A value that is not JSON: byte for byte.
     */
    public static function sameJson(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) return $a === $b;
        $a = (string) $a;
        $b = (string) $b;
        if ($a === $b) return true;
        $x = json_decode($a, false, 512, JSON_BIGINT_AS_STRING);
        if (json_last_error() !== JSON_ERROR_NONE) return false;
        $y = json_decode($b, false, 512, JSON_BIGINT_AS_STRING);
        if (json_last_error() !== JSON_ERROR_NONE) return false;

        return self::canonical($x) === self::canonical($y);
    }

    /** Objects as ['{', sorted members], lists as ['[', items]: never equal to each other. */
    private static function canonical(mixed $v): mixed
    {
        if ($v instanceof \stdClass) {
            $m = [];
            foreach (get_object_vars($v) as $k => $x) $m[(string) $k] = self::canonical($x);
            ksort($m, SORT_STRING);

            return ['{', $m];
        }
        if (is_array($v)) return ['[', array_map(fn ($x) => self::canonical($x), $v)];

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
