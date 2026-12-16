<?php

namespace App\Services\OrderEncode;

use App\Models\AppSetting;

/**
 * Spec 399: the off switch of the order-encode compare jobs (order-encode:compare and order-encode:compare-final), the
 * app_settings row `order_encode.compare_enabled` (one row for the server, not per company). No row, or any value but 0:
 * on, as before 399. Value 0: both commands print a line and stop before any order_encodes query.
 */
final class CompareSwitch
{
    public const KEY = 'order_encode.compare_enabled';

    public const OFF_MESSAGE = 'Order encode compare is switched off.';

    public static function enabled(): bool
    {
        try {
            return trim((string) AppSetting::get(self::KEY, '1')) !== '0';
        } catch (\Throwable) {
            return true; // app_settings unreadable: run as before 399
        }
    }

    public static function set(bool $on): void
    {
        AppSetting::set(self::KEY, $on ? '1' : '0');
    }
}
