<?php

namespace App\Support\CompanyMove;

/** Spec 372 (Q3): the reviewed marking of differing app_settings keys (database/company_move/settings.php). */
class Settings
{
    /** @return array<string, string> key or prefix* => company|target */
    public static function classified(): array
    {
        $file = (string) config('company_move.settings_file');
        $list = is_file($file) ? require $file : [];

        return is_array($list) ? $list : [];
    }

    /** company, target or null (not marked). */
    public static function mark(string $key, ?array $list = null): ?string
    {
        $list ??= self::classified();
        if (isset($list[$key])) return $list[$key];
        foreach ($list as $k => $v) {
            if (str_ends_with($k, '*') && str_starts_with($key, substr($k, 0, -1))) return $v;
        }

        return null;
    }
}
