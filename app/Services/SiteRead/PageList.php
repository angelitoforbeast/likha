<?php

namespace App\Services\SiteRead;

/**
 * Spec 360: the signed `pages` filter of the read API, a list of Facebook Page ids (the same ids chatbot_replies.page_id
 * and BotcakeChat::pageMap() hold). One parser for the API and for ChatbotResults::filters(), so the two can never
 * read a list differently.
 *
 * The form is strict, so a list has exactly one spelling and one hash: 1 to MAX ids joined by commas, each 1 to 20
 * digits without a leading zero, strictly ascending by numeric value (no duplicates). Anything else is refused.
 */
final class PageList
{
    /**
     * Amendment 360-1: nginx on both sites keeps its default 8 KB request line, and a proxy of unknown limits sits in
     * front. 200 ids of 20 digits joined by %2C take 4,597 bytes, and the longest Replies request about 5.2 KB.
     */
    public const MAX = 200;

    /** The ids, or null when the value isn't a well-formed list. @return array<int, string>|null */
    public static function parse(mixed $value): ?array
    {
        if (!is_string($value) || $value === '' || strlen($value) > self::MAX * 21) return null;
        $ids = explode(',', $value);
        if (count($ids) > self::MAX) return null;
        $prev = null;
        foreach ($ids as $id) {
            if (!preg_match('/^[1-9][0-9]{0,19}$/D', $id)) return null;
            // No leading zeros, so numeric order is length first, then the bytes; exact even past PHP_INT_MAX.
            if ($prev !== null && [strlen($prev), $prev] >= [strlen($id), $id]) return null;
            $prev = $id;
        }

        return $ids;
    }

    /**
     * The ids that fit a PHP int, as ints, for the integer page_id columns. Every writer of those columns passes the id
     * through a PHP int, so a larger id can't match a stored row. Ints, never strings: MySQL compares a BIGINT column
     * with a string through DOUBLE, which can't tell apart ids above 2^53.
     * @param array<int, string> $ids
     * @return array<int, int>
     */
    public static function ints(array $ids): array
    {
        $max = (string) PHP_INT_MAX;
        $out = [];
        foreach ($ids as $id) {
            if (strlen($id) < strlen($max) || (strlen($id) === strlen($max) && strcmp($id, $max) <= 0)) $out[] = (int) $id;
        }

        return $out;
    }

    /** Binds a cursor to the list (lowercase hex SHA-256 of the canonical list). @param array<int, string> $ids */
    public static function hash(array $ids): string
    {
        return hash('sha256', implode(',', $ids));
    }

    /** For the logs: how many ids the value holds (capped at MAX + 1), never which. Null without the parameter. */
    public static function count(mixed $value): ?int
    {
        if (!is_string($value)) return null;

        return min(self::MAX + 1, substr_count($value, ',') + 1);
    }
}
