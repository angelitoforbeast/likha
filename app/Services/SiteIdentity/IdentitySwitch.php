<?php

namespace App\Services\SiteIdentity;

use Illuminate\Support\Facades\DB;

/**
 * Spec 379: the identity API's off switch, the app_settings row `site_identity.enabled` = 1 (one row for the server,
 * not per company). Unset, every identity route answers 404 and /login is exactly as before 379.
 */
final class IdentitySwitch
{
    public const KEY = 'site_identity.enabled';

    /** The Org Chart nav link, active only while the switch is on (site-identity:switch). */
    public const CHART_LINK = 'org_chart';

    public static function enabled(): bool
    {
        try {
            return trim((string) DB::table('app_settings')->where('key', self::KEY)->value('value')) === '1';
        } catch (\Throwable) {
            return false;
        }
    }
}
