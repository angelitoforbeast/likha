<?php

namespace App\Support\CompanyMove;

/**
 * Spec 372 (plan 1.2, 4.8, 4.9): the map of a shared table, [source id => target id].
 * A source row whose natural key exists among the target's own rows (and, where the catalog says `same`, with the same
 * content) uses that row; every other source row is copied, so its id is source id + offset.
 */
class Maps
{
    /** @return array<int, int> */
    public static function build(string $table, Context $ctx): array
    {
        [, , , $o] = Catalog::get($table);
        $key = $o['key'] ?? null;
        if ($key === null) return [];
        $same = $o['same'] ?? [];
        $differ = $o['differ'] ?? null;
        $classified = $differ === 'classify' ? Settings::classified() : [];

        $own = [];
        foreach ($ctx->own($table)->get() as $r) {
            $own[self::key($r, $key)] = $r;
        }
        $map = [];
        foreach ($ctx->source()->table($table)->orderBy('id')->get() as $r) {
            $t = $own[self::key($r, $key)] ?? null;
            if ($t !== null && (self::same($r, $t, $same, $ctx) || ($differ === 'classify' && Settings::mark(self::key($r, $key), $classified) === 'target'))) {
                $map[(int) $r->id] = (int) $t->id;
            } else {
                $map[(int) $r->id] = (int) $r->id + $ctx->offset;
            }
        }

        return $map;
    }

    public static function key(object $r, array $cols): string
    {
        return implode("\x1f", array_map(fn ($c) => mb_strtolower(trim((string) ($r->{$c} ?? ''))), $cols));
    }

    /** The compared columns hold the same value (JSON compared decoded; encrypted values compared as plain text). */
    public static function same(object $a, object $b, array $cols, Context $ctx): bool
    {
        foreach ($cols as $c) {
            $x = $ctx->plain($a->{$c} ?? null, true);
            $y = $ctx->plain($b->{$c} ?? null, false);
            if (is_string($x) && is_string($y) && ($jx = json_decode($x, true)) !== null && ($jy = json_decode($y, true)) !== null) {
                if ($jx !== $jy) return false;
                continue;
            }
            if ((string) $x !== (string) $y) return false;
        }

        return true;
    }

    /** Source rows of a shared table that are copied (their map entry is id + offset). */
    public static function copied(string $table, Context $ctx, int $sourceId): bool
    {
        return ($ctx->map($table)[$sourceId] ?? null) === $sourceId + $ctx->offset;
    }
}
