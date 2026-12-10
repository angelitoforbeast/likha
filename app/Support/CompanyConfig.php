<?php

namespace App\Support;

/**
 * Spec 368 (S-368.F): the credentials and settings that differ per company, from env lines with the company in the name
 * (config company.credentials.<co>, e.g. FORBEAST_SITE_KEY_LIKHA). The server's default company falls back to today's
 * config key (today's env names), so a server with one company and no new env lines reads exactly what it read before.
 * Another company never borrows the default company's credentials: without its own env line the value is empty.
 * The queue settings (INFRA) are not secrets and fall back for every company.
 */
final class CompanyConfig
{
    /** Not credentials: every company falls back to today's value. */
    public const INFRA = ['jnt.queues.print', 'jnt.labels.after_booking'];

    /**
     * A config value for $co (default: the current company). A key with sub-keys in the map (e.g. `jnt.credentials`)
     * returns today's array with each mapped sub-key replaced.
     */
    public static function get(string $key, mixed $default = null, ?string $co = null): mixed
    {
        $co ??= Company::current();
        $map = (array) (((array) config('company.credentials', []))[$co] ?? []);

        if (array_key_exists($key, $map)) return self::value($key, $map[$key], $co, $default);

        $prefix = $key . '.';
        $subs = array_filter(array_keys($map), fn ($k) => str_starts_with($k, $prefix));
        if ($subs === []) return config($key, $default);

        $out = (array) config($key, []);
        foreach ($subs as $k) $out[substr($k, strlen($prefix))] = self::value($k, $map[$k], $co, null);

        return $out;
    }

    private static function value(string $key, mixed $own, string $co, mixed $default): mixed
    {
        if ($own !== null && $own !== '') {
            $today = config($key);
            if (is_bool($today)) return filter_var($own, FILTER_VALIDATE_BOOLEAN);
            if (is_int($today)) return (int) $own;

            return $own;
        }
        if ($co === Company::default() || in_array($key, self::INFRA, true)) return config($key, $default);

        return $default;
    }
}
