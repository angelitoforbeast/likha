<?php

namespace App\Support\CompanyMove;

use App\Support\Company;
use Illuminate\Support\Facades\DB;

/**
 * Spec 372 (Q2): the ids a moved company's orders got on this server. The move records them per company as app_settings
 * `company.<slug>.moved.macro_output` = {"offset": O, "top": T}: macro_output ids O+1..T are that company's orders, old
 * id = id - O. Read once and kept for 30 s (a worker); no read at all on a one-company server.
 */
class MovedOrders
{
    private const MEMO_SECONDS = 30;

    /** @var array<string, array{offset: int, top: int}>|null */
    private static ?array $ranges = null;

    private static float $at = 0.0;

    /** [company, old id] of a moved order's id here, or null. */
    public static function of(int $id): ?array
    {
        foreach (self::ranges() as $co => $r) {
            if ($id > $r['offset'] && $id <= $r['top']) return [(string) $co, $id - $r['offset']];
        }

        return null;
    }

    /** @return array{offset: int, top: int}|null */
    public static function range(string $co): ?array
    {
        return self::ranges()[$co] ?? null;
    }

    /** @return array<string, array{offset: int, top: int}> */
    public static function ranges(): array
    {
        if (Company::single()) return [];
        if (self::$ranges !== null && microtime(true) - self::$at < self::MEMO_SECONDS) return self::$ranges;
        $out = [];
        try {
            foreach (DB::table('app_settings')->where('key', 'like', 'company.%.moved.macro_output')->get(['key', 'value']) as $r) {
                if (!preg_match('/^company\.([a-z0-9_-]+)\.moved\.macro_output$/', (string) $r->key, $m)) continue;
                $v = json_decode((string) $r->value, true);
                if (isset($v['offset'], $v['top'])) $out[$m[1]] = ['offset' => (int) $v['offset'], 'top' => (int) $v['top']];
            }
        } catch (\Throwable) {
            $out = [];
        }
        self::$at = microtime(true);

        return self::$ranges = $out;
    }

    public static function flush(): void
    {
        self::$ranges = null;
    }
}
