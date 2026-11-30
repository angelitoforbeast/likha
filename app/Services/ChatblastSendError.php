<?php

namespace App\Services;

/**
 * Ang error ng isang bumagsak na chatblast (failed o field_mismatch) bilang isang nakapirming label at gagawin (spec 330),
 * mula sa naka-save na sagot ng mga hakbang at sa reason. Ang sagot ay hindi pinagkakatiwalaan: hinahanapan lang ng
 * nakapirming pattern, at ang numero lang ng Meta (hanggang 6 na digit) ang nakokopya sa label.
 */
class ChatblastSendError
{
    /** Ang reason ng invalid na token: laging aayusin ang page. */
    public const TOKEN_INVALID = '/^(Token invalid|Stopped: token invalid)/';

    private const TOKEN = 'Token is invalid';
    private const BLOCKED = 'Meta blocked the page from sending (#2022)';
    private const PERMISSION = "The page's Facebook permission is missing (pages_utility_messaging)";
    private const LIMIT = "Botcake's free message limit was reached";
    private const MISMATCH = 'The message field did not save the right text';
    private const OTHER = 'Other send error';

    private const ACTIONS = [
        self::TOKEN      => "Fix the token in the page's settings, then test it.",
        self::BLOCKED    => 'Check the page in Meta Business Support. Sending again does not fix it.',
        self::PERMISSION => "Check the page's Facebook permissions in Botcake. It may need to be reconnected.",
        self::LIMIT      => "Check the page's Botcake plan and the messages left. Ask before paying or upgrading.",
        self::MISMATCH   => "Check the message field in the page's settings, then test it.",
    ];

    /** Ang label ng error: ang unang tugma, sa ganitong ayos. */
    public static function label(string $status, string $reason, ?array $steps): string
    {
        if (preg_match(self::TOKEN_INVALID, $reason)) return self::TOKEN;
        $text = self::answers($steps) . "\n" . $reason;

        return match (true) {
            preg_match('/\(#2022(?!\d)/', $text) === 1          => self::BLOCKED,
            str_contains($text, 'pages_utility_messaging')      => self::PERMISSION,
            stripos($text, 'limit of free messages') !== false  => self::LIMIT,
            preg_match('/\(#(\d{1,6})(?!\d)/', $text, $m) === 1 => 'Meta error (#' . $m[1] . ')',
            $status === 'field_mismatch'                        => self::MISMATCH,
            default                                             => self::OTHER,
        };
    }

    /** Ang gagawin sa label. */
    public static function action(string $label): string
    {
        return self::ACTIONS[$label] ?? 'Open History for this page to see the error.';
    }

    /**
     * Ang mga sagot na maaaring error, anumang hakbang, string man o array. Hindi kasama ang matagumpay na sagot: ang sa
     * read-back ay ang mga field ng customer, at ang "(#123)" sa text niya ay hindi error ng Meta. Ang mahabang read-back ay
     * naputol bago ang "success" nito, kaya ang naputol na 2xx ay matagumpay din.
     */
    private static function answers(?array $steps): string
    {
        $out = [];
        foreach ((array) $steps as $s) {
            if (!is_array($s)) continue;
            $answer = $s['response'] ?? '';
            if (!is_string($answer)) $answer = (string) json_encode($answer, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $refused = preg_match('/"success"\s*:\s*false/', $answer) === 1;
            $cutRead = ($s['step'] ?? '') === 'read' && intdiv((int) ($s['http'] ?? 0), 100) === 2 && str_ends_with($answer, '…');
            if (!$refused && ($cutRead || preg_match('/"success"\s*:\s*true/', $answer))) continue;
            $out[] = $answer;
        }

        return implode("\n", $out);
    }
}
