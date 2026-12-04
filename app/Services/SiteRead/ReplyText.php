<?php

namespace App\Services\SiteRead;

use Throwable;

/**
 * Spec 354 section 4: the one free-text field of a Replies row. Built only from the stored message content (never the
 * summary, the provider's answer or any other key), so markers in buttons, quick replies, ai_text, image links, sheet
 * cells or sender names can't reach it.
 *
 * Known forms of the row's own psid are replaced, then links, then the psid again, all on the joined text so an ID or a
 * link split across items or control characters is still found. This lowers the risk but doesn't prove the text is
 * safe: part of an ID, another customer's ID, or an ID or link written another way can remain, and names, phone numbers
 * and addresses are left as they are. chat_id is an internal row number here, not a customer identifier, so it isn't
 * masked (masking short numbers would damage prices and quantities).
 */
final class ReplyText
{
    public const MAX_ITEMS = 20;
    public const MAX_ITEM_CHARS = 5000;
    public const MAX_CHARS = 1000;
    public const MIN_ID_CHARS = 6;
    public const HIDDEN_ID = '[hidden ID]';
    public const LINK = '[link]';
    public const IMAGE = '[Image]';
    public const NOT_SHOWN = '[Message not shown]';
    public const SHEET = '[Sheet row]';
    private const LABELS = [self::HIDDEN_ID, self::LINK, self::IMAGE, self::NOT_SHOWN, self::SHEET];

    /** @return array{0: string, 1: bool} text, text_cut */
    public static function build(string $kind, ?string $content, ?string $psid): array
    {
        try {
            return self::make($kind, $content, $psid);
        } catch (Throwable) {
            // Bad content must never fail the request.
            return [self::NOT_SHOWN, false];
        }
    }

    /** @return array{0: string, 1: bool} */
    private static function make(string $kind, ?string $content, ?string $psid): array
    {
        if ($kind === 'sheet') return [self::SHEET, false];
        if (!in_array($kind, ['send', 'manual'], true) || $content === null || $content === '') return [self::NOT_SHOWN, false];
        $items = json_decode($content, false, 64);
        if (!is_array($items) || $items === []) return [self::NOT_SHOWN, false];

        $cut = count($items) > self::MAX_ITEMS;
        $parts = [];
        foreach (array_slice($items, 0, self::MAX_ITEMS) as $item) {
            $type = is_object($item) ? ($item->type ?? null) : null;
            if (is_object($item) && ($type === null || $type === 'text') && isset($item->text) && is_string($item->text) && mb_check_encoding($item->text, 'UTF-8')) {
                if (mb_strlen($item->text, 'UTF-8') <= self::MAX_ITEM_CHARS) {
                    $parts[] = $item->text;
                    continue;
                }
                $cut = true;
            } elseif (is_object($item) && $type === 'image') {
                $parts[] = self::IMAGE;
                continue;
            }
            $parts[] = self::NOT_SHOWN;
        }

        $text = preg_replace('/[^\P{Cc}\n\t]/u', '', implode("\n", $parts));
        if ($text === null) return [self::NOT_SHOWN, false];

        $id = $psid !== null ? trim($psid) : '';
        if ($id === '0') $id = '';
        if ($id !== '' && mb_strlen($id, 'UTF-8') < self::MIN_ID_CHARS) return [self::NOT_SHOWN, false];
        $text = self::hideId($text, $id);
        if ($text === null) return [self::NOT_SHOWN, false];
        // A link runs to the next space; a hidden-ID label inside it (the label has a space) goes with it. Items are joined
        // with a line break, so a link split across two items would stop there: a line break is crossed when the next
        // word looks like more of an address (it has . / ? = & % # : or @). This can also take a next word such as
        // "Thanks." with the link; hiding a little too much is the safer side.
        $text = preg_replace('/(?:https?:\/\/|www\.|m\.me\/)(?:\[hidden ID\]|\S|\n(?=[^\s]*[.\/?=&%#:@]))*/iu', self::LINK, $text);
        if ($text === null) return [self::NOT_SHOWN, false];
        $text = self::hideId($text, $id);
        if ($text === null) return [self::NOT_SHOWN, false];

        [$text, $shortened] = self::shorten($text);

        return [$text, $cut || $shortened];
    }

    /**
     * Every match of the ID: each character as itself, %HH or %25HH (either case, so encoded once or twice, also mixed),
     * and for an all-digit ID any run of spaces, hyphens, dots, underscores or line breaks between digits. Spaces and line
     * breaks include their Unicode forms (tab, no-break and narrow spaces, U+2028/U+2029) and the zero-width characters,
     * which survive the control-character step but don't show. No word boundaries. Null when the pattern fails (the caller
     * then shows nothing of the row's text).
     */
    public static function hideId(string $text, string $id): ?string
    {
        if ($id === '') return $text;
        $pieces = [];
        foreach (mb_str_split($id, 1, 'UTF-8') as $ch) {
            $forms = [preg_quote($ch, '/')];
            foreach (str_split($ch) as $byte) {
                $hex = sprintf('%02X', ord($byte));
                $forms[] = '(?:%' . self::anyCase($hex) . '|%25' . self::anyCase($hex) . ')';
            }
            // A multi-byte character encoded: all its bytes in a row.
            $pieces[] = strlen($ch) === 1 ? '(?:' . implode('|', $forms) . ')' : '(?:' . $forms[0] . '|' . implode('', array_slice($forms, 1)) . ')';
        }
        $sep = ctype_digit($id) ? '[ \t\n\x{00A0}\x{2007}\x{202F}\x{2028}\x{2029}\x{200B}-\x{200D}\x{2060}\x{FEFF}\-._]*' : '';
        $pattern = '/' . implode($sep, $pieces) . '/u';

        return preg_replace($pattern, self::HIDDEN_ID, $text);
    }

    private static function anyCase(string $hex): string
    {
        return implode('', array_map(fn ($c) => ctype_alpha($c) ? '[' . strtoupper($c) . strtolower($c) . ']' : $c, str_split($hex)));
    }

    /**
     * At most 1,000 characters, cut only between whole grapheme clusters (so no character, combining sequence or emoji
     * is split) and never inside a label.
     * @return array{0: string, 1: bool}
     */
    public static function shorten(string $text): array
    {
        if (mb_strlen($text, 'UTF-8') <= self::MAX_CHARS) return [$text, false];
        $labels = '(' . implode('|', array_map(fn ($l) => preg_quote($l, '/'), self::LABELS)) . ')';
        $tokens = preg_split('/' . $labels . '/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if ($tokens === false) return [self::NOT_SHOWN, true];
        $out = '';
        $used = 0;
        foreach ($tokens as $token) {
            $units = in_array($token, self::LABELS, true) ? [$token] : (preg_match_all('/\X/u', $token, $m) !== false ? $m[0] : null);
            if ($units === null) return [self::NOT_SHOWN, true];
            foreach ($units as $unit) {
                $len = mb_strlen($unit, 'UTF-8');
                if ($used + $len > self::MAX_CHARS) return [$out, true];
                $out .= $unit;
                $used += $len;
            }
        }

        return [$out, true];
    }
}
