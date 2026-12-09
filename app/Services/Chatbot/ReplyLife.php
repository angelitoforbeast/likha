<?php

namespace App\Services\Chatbot;

/**
 * Spec 366: one outgoing message is one chatbot_replies row that carries its whole life (sender, Meta message ids, echoed,
 * delivered, seen, clicked, error code). Every value from the gateway or from Botcake is untrusted: it is cleaned here and
 * only ever reaches the database as a binding.
 */
class ReplyLife
{
    public const MAX_IDS = 20;
    public const MAX_ID_LENGTH = 191;
    /** The error_code column is INT UNSIGNED; a Meta code is a small positive number. */
    public const MAX_CODE = 2147483647;

    /**
     * The Meta message ids of a send: strings only (a Meta mid is never a number), trimmed, without empty or over-long
     * ones, at most MAX_IDS. null = none.
     * @return list<string>|null
     */
    public static function messageIds(mixed $ids): ?array
    {
        if (!is_array($ids)) return null;
        $out = [];
        foreach ($ids as $id) {
            if (!is_string($id)) continue;
            $id = trim(mb_scrub($id, 'UTF-8'));
            if ($id === '' || mb_strlen($id) > self::MAX_ID_LENGTH) continue;
            $out[] = $id;
            if (count($out) === self::MAX_IDS) break;
        }

        return $out ?: null;
    }

    /** A Meta error code when it is a positive number that fits the column; anything else is null. */
    public static function errorCode(mixed $code): ?int
    {
        if (is_string($code) && ctype_digit($code) && strlen($code) <= 10) $code = (int) $code;
        if (!is_int($code) || $code < 1 || $code > self::MAX_CODE) return null;

        return $code;
    }

    /**
     * The Meta code of a failed Botcake send: the code field of the stored answer (ForbeastWatch::metaCode), else the first
     * "(#N)" of the error text, else null.
     */
    public static function botcakeCode(?string $error, ?string $raw): ?int
    {
        $body = $raw !== null ? json_decode($raw, true) : null;
        if (is_array($body)) {
            $code = self::errorCode(ForbeastWatch::metaCode($body)[0]);
            if ($code !== null) return $code;
        }
        if ($error !== null && preg_match('/\(#(\d{1,10})\)/', $error, $m)) return self::errorCode($m[1]);

        return null;
    }
}
