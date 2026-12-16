<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Spec 412, amendment 412-1: the company's business type, one company setting (app_settings through CompanySetting,
 * `company.<co>.business_type`; the server's own company keeps the plain key while it is the only company). Orders is the
 * default for every company without the row and for any value not in TYPES. Only an Appointments company has the
 * booking screens, the booking APIs and the booking flow offer; every page of it is bookable. The list stays open: a new
 * type is a new entry here.
 */
final class BusinessType
{
    public const KEY = 'business_type';
    public const ORDERS = 'orders';
    public const APPOINTMENTS = 'appointments';
    /** value => the label on screen */
    public const TYPES = [self::ORDERS => 'Orders', self::APPOINTMENTS => 'Appointments'];

    public static function of(?string $co = null): string
    {
        $co ??= Company::current();
        try {
            $v = DB::table('app_settings')->where('key', CompanySetting::readKey(self::KEY, $co))->value('value');
        } catch (Throwable) {
            $v = null; // no settings table (a bare test database): the default
        }
        $v = mb_strtolower(trim((string) $v));

        return isset(self::TYPES[$v]) ? $v : self::ORDERS;
    }

    public static function appointments(?string $co = null): bool
    {
        return self::of($co) === self::APPOINTMENTS;
    }

    /** @return ?string the problem, or null when saved */
    public static function set(string $co, mixed $type): ?string
    {
        $type = is_string($type) ? mb_strtolower(trim($type)) : '';
        if (!isset(self::TYPES[$type])) return 'Business type: ' . implode(' or ', self::TYPES) . '.';
        $key = CompanySetting::writeKey(self::KEY, $co);
        DB::table('app_settings')->updateOrInsert(['key' => $key], ['value' => $type, 'updated_at' => now()]
            + (DB::table('app_settings')->where('key', $key)->exists() ? [] : ['created_at' => now()]));

        return null;
    }

    public static function label(?string $co = null): string
    {
        return self::TYPES[self::of($co)];
    }
}
