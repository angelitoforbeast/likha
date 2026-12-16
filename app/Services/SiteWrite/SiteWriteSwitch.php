<?php

namespace App\Services\SiteWrite;

use Illuminate\Support\Facades\DB;

/** Spec 394: the write gateway's switch, app_settings `site_writes.enabled` = 1. Anything else (or no row) is off. */
final class SiteWriteSwitch
{
    public const KEY = 'site_writes.enabled';

    public static function enabled(): bool
    {
        try {
            return trim((string) DB::table('app_settings')->where('key', self::KEY)->value('value')) === '1';
        } catch (\Throwable) {
            return false;
        }
    }
}
