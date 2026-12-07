<?php

namespace App\Services\SiteRead;

use App\Services\Chatbot\Gateways;
use Illuminate\Support\Facades\DB;

/**
 * Spec 357 section 3: the app_settings row site_read.actors, "gateway:user_id" pairs separated by commas. It is the
 * API's only on switch: no row or a blank row means off, and any malformed part refuses every read, so a typo can't
 * open the API to an account nobody meant. Read on every request (no cache), so nothing is written before the signature.
 *
 * Spec 360: a part may also be "<gateway>:*", which lets any actor of that gateway read, but only with a Page list
 * (the guard marks such a read scope "pages"). A row of exact pairs only behaves exactly as before.
 */
final class SiteReadActors
{
    public const KEY = 'site_read.actors';
    public const OFF = 'off';
    public const MALFORMED = 'malformed';
    public const ON = 'on';

    /** @return array{0: string, 1: array<string, true>} the state and the allowed "gateway:actor" pairs */
    public static function read(): array
    {
        return self::parse(DB::table('app_settings')->where('key', self::KEY)->value('value'));
    }

    /** @return array{0: string, 1: array<string, true>} */
    public static function parse(mixed $value): array
    {
        if ($value === null || !is_string($value) || trim($value) === '') return [self::OFF, []];
        $gateways = implode('|', array_map(fn ($g) => preg_quote($g, '/'), Gateways::ALL));
        $pairs = [];
        foreach (explode(',', $value) as $part) {
            $part = trim($part, " \t");
            // Spec 360: "<gateway>:*" = any actor of that gateway, page-scoped (kept as the pair "<gateway>:*").
            if (!preg_match('/^(' . $gateways . '):([1-9][0-9]{0,18}|\*)$/D', $part)) return [self::MALFORMED, []];
            $pairs[$part] = true;
        }

        return [self::ON, $pairs];
    }

    /** A signed actor header: positive, no leading zero, at most 19 digits. */
    public static function validActor(string $actor): bool
    {
        return (bool) preg_match('/^[1-9][0-9]{0,18}$/D', $actor);
    }
}
