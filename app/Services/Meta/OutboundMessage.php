<?php

namespace App\Services\Meta;

/**
 * Spec 454: one of the site's messages (FlowEngine, Inbox, Bookings: {type: text|image|video|file|audio, text?, url?,
 * buttons?, quick_replies?} with the site's own marks) as the Graph `message` object, ported from the bot's
 * OutboundMessage and External\Outbound::graphMessage: a text, a text with up to 3 buttons (a button template), a
 * picture, video, file or audio by link marked is_reusable (ReusableAttachments sends it by Meta's id once it has one),
 * quick replies (up to 13) on a text, picture or video. The site's marks (ai, ai_text, text_cut, left_out, cut) are
 * never sent. A message out of shape is null: it is never sent.
 */
final class OutboundMessage
{
    public const TIMEOUT_SECONDS = 10;

    /** Meta fetches a video or a file before it answers (the bot's rule). */
    public const VIDEO_TIMEOUT_SECONDS = 80;

    public const MAX_BUTTONS = 3;

    public const MAX_QUICK_REPLIES = 13;

    private const MEDIA_TYPES = ['image', 'video', 'file', 'audio'];

    private const QUICK_REPLY_TYPES = ['text', 'image', 'video'];

    /**
     * @param  mixed  $m  one site message
     * @return array{message: array<string, mixed>, timeout: int}|null
     */
    public static function fromSite(mixed $m): ?array
    {
        if (! is_array($m)) {
            return null;
        }

        $type = $m['type'] ?? 'text';
        $text = is_string($m['text'] ?? null) ? $m['text'] : null;
        $url = is_string($m['url'] ?? null) && preg_match('#\Ahttps?://#i', $m['url']) === 1 ? $m['url'] : null;
        $buttons = is_array($m['buttons'] ?? null) ? array_slice(array_values($m['buttons']), 0, self::MAX_BUTTONS) : [];

        $graph = match (true) {
            in_array($type, ['text', 'buttons'], true) && $text !== null && trim($text) !== '' && $buttons !== [] => ($t = self::buttonTemplate($text, $buttons)) === null ? null : ['attachment' => $t],
            $type === 'text' && $text !== null && trim($text) !== '' => ['text' => $text],
            in_array($type, self::MEDIA_TYPES, true) && $url !== null => ['attachment' => ['type' => $type, 'payload' => ['url' => $url, 'is_reusable' => true]]],
            default => null,
        };

        if ($graph === null) {
            return null;
        }

        $quick = is_array($m['quick_replies'] ?? null) ? array_slice(array_values($m['quick_replies']), 0, self::MAX_QUICK_REPLIES) : [];
        if ($quick !== [] && in_array($type, self::QUICK_REPLY_TYPES, true) && ! isset($graph['attachment']['payload']['template_type'])) {
            $built = self::quickReplies($quick);
            if ($built !== null) {
                $graph['quick_replies'] = $built;
            }
        }

        return ['message' => $graph, 'timeout' => in_array($type, ['video', 'file'], true) ? self::VIDEO_TIMEOUT_SECONDS : self::TIMEOUT_SECONDS];
    }

    /**
     * The Graph attachment of a button template; null when no button is well formed. A malformed button is left out.
     *
     * @return array{type: 'template', payload: array{template_type: 'button', text: string, buttons: list<array<string, string>>}}|null
     */
    public static function buttonTemplate(string $text, array $buttons): ?array
    {
        $built = array_values(array_filter(array_map(self::button(...), $buttons)));

        return $built === [] ? null : ['type' => 'template', 'payload' => ['template_type' => 'button', 'text' => mb_substr($text, 0, 640), 'buttons' => $built]];
    }

    /** @return list<array{content_type: 'text', title: string, payload: string}>|null */
    public static function quickReplies(array $items): ?array
    {
        $built = array_values(array_filter(array_map(function (mixed $r) {
            if (! is_array($r) || ! self::filled($r['title'] ?? null) || ! self::filled($r['payload'] ?? null)) {
                return null;
            }

            return ['content_type' => 'text', 'title' => mb_substr($r['title'], 0, 20), 'payload' => mb_substr($r['payload'], 0, 1000)];
        }, $items)));

        return $built === [] ? null : $built;
    }

    /** @return array<string, string>|null */
    private static function button(mixed $b): ?array
    {
        if (! is_array($b) || ! self::filled($b['title'] ?? null)) {
            return null;
        }
        $title = mb_substr($b['title'], 0, 20);

        return match (true) {
            ($b['type'] ?? 'postback') === 'web_url' && self::filled($b['url'] ?? null) && str_starts_with(strtolower($b['url']), 'https://') => ['type' => 'web_url', 'title' => $title, 'url' => $b['url']],
            ($b['type'] ?? 'postback') === 'postback' && self::filled($b['payload'] ?? null) => ['type' => 'postback', 'title' => $title, 'payload' => mb_substr($b['payload'], 0, 1000)],
            default => null,
        };
    }

    private static function filled(mixed $v): bool
    {
        return is_string($v) && trim($v) !== '';
    }
}
