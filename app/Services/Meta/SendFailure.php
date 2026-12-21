<?php

namespace App\Services\Meta;

/**
 * Why a reply was not delivered (spec 002 §5.4): Meta's error code and subcode mapped to a reason
 * key, and the one place that turns a key into the words the thread shows. The front end never
 * sees codes.
 */
class SendFailure
{
    public const UNAVAILABLE = 'unavailable';

    public const WINDOW_CLOSED = 'window_closed';

    public const PAGE_RESTRICTED = 'page_restricted';

    public const RECONNECT_PAGE = 'reconnect_page';

    public const RATE_LIMITED = 'rate_limited';

    public const NO_RESPONSE = 'no_response';

    public const UNSURE = 'unsure';

    public const UNKNOWN = 'unknown';

    private const RATE_LIMIT_CODES = [4, 9, 17, 32, 613, 80006];

    private const TEXTS = [
        self::UNAVAILABLE => 'This person isn\'t available right now.',
        self::WINDOW_CLOSED => 'This person last messaged over 24 hours ago.',
        self::PAGE_RESTRICTED => 'Facebook has stopped this Page from sending messages for now. Check the Page on Facebook.',
        self::RECONNECT_PAGE => 'The page needs reconnecting. The Owner or CEO can do this on Meta pages (Reconnect page).',
        self::RATE_LIMITED => 'Facebook is busy. Wait a few minutes, then send again.',
        self::NO_RESPONSE => 'We could not reach Facebook. Send again in a moment.',
        self::UNSURE => 'We aren\'t sure this was delivered. Check Messenger before sending again.',
        self::UNKNOWN => 'Facebook did not accept this message. Send again, or check the Page on Facebook.',
    ];

    /**
     * Rows are matched top to bottom; the first match wins. No code at all (a transport error,
     * timeout, unreadable response, or a success without a usable message id) does not prove Meta
     * didn't deliver, so it is unsure, never offered for sending again. Codes 1 and 2 are Meta
     * answering with an error: not delivered.
     */
    public static function reason(?int $code, ?int $subcode): string
    {
        return match (true) {
            $code === 551,
            $code === 200 && $subcode === 1545041,
            $code === 10 && $subcode === 2018108,
            $code === 100 && $subcode === 2018001 => self::UNAVAILABLE,
            $code === 10 && in_array($subcode, [2018278, 2018065], true) => self::WINDOW_CLOSED,
            $code === 10 && $subcode === 1893063,
            $code === 368 => self::PAGE_RESTRICTED,
            $code === 190,
            $code === 10 && $subcode === 1404170,
            $code >= 200 && $code <= 299 => self::RECONNECT_PAGE,
            in_array($code, self::RATE_LIMIT_CODES, true) => self::RATE_LIMITED,
            $code === null => self::UNSURE,
            $code === 1, $code === 2 => self::NO_RESPONSE,
            default => self::UNKNOWN,
        };
    }

    /**
     * Spec 066: a comment call (a public or private reply) refused for permission: code 10 or
     * 200-299, except the subcodes that name the person, the window or a restricted Page. The app
     * may not comment on the Page; its token is fine. Code 100 is an invalid parameter (a deleted
     * comment, a missing object), not a permission.
     */
    public static function commentsRefused(?int $code, ?int $subcode): bool
    {
        return ($code === 10 || ($code !== null && $code >= 200 && $code <= 299))
            && ! in_array(self::reason($code, $subcode), [self::UNAVAILABLE, self::WINDOW_CLOSED, self::PAGE_RESTRICTED], true);
    }

    /**
     * The bubble text after "Not delivered · " (unsure stands alone, see OutboundStatus). An
     * unlisted key reads as unknown.
     */
    public static function text(?string $reason): string
    {
        return self::TEXTS[$reason ?? self::UNKNOWN] ?? self::TEXTS[self::UNKNOWN];
    }
}
