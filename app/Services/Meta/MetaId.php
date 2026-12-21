<?php

namespace App\Services\Meta;

/**
 * The one rule for a Meta id (Page id, PSID): a string of 1 to 32 digits. Anything else is never
 * put into a Graph path or stored. And the one rule for a Meta message id (mid), from a webhook or
 * the Send API: 1 to 255 characters (the column), no control characters.
 */
final class MetaId
{
    private const MID = '/\A[^\x00-\x1F\x7F]{1,255}\z/u';

    public static function isValid(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A\d{1,32}\z/', $id) === 1;
    }

    /**
     * A Graph object id made of two Meta ids, as a post (`<page>_<post>`) or a comment
     * (`<post>_<comment>`) has.
     */
    public static function isObjectId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A\d{1,32}_\d{1,32}\z/', $id) === 1;
    }

    public static function isMid(mixed $mid): bool
    {
        return is_string($mid) && preg_match(self::MID, $mid) === 1;
    }

    /**
     * The id as a string, or null. Meta sends ids as strings, but a few fields (app_id in echoes)
     * can arrive as numbers.
     */
    public static function normalize(mixed $id): ?string
    {
        if (is_int($id) && $id >= 0) {
            $id = (string) $id;
        }

        return self::isValid($id) ? $id : null;
    }
}
