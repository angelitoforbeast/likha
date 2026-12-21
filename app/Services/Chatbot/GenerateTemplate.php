<?php

namespace App\Services\Chatbot;

/**
 * Spec 456: the small template language of Generate's fixed texts (GenerateTemplates holds the texts).
 *
 * Two modes:
 * - plain (the Loop 1/2/3 prompts and the AI questions): every {{NAME}} whose name is in the variables is replaced by its
 *   value, nothing else changes (the staff tool's own fill: an unknown {{x}} stays as it is).
 * - lines (Main Flow, Main Flow 2, the forms, the follow-ups): the staff tool's message builders written as text:
 *     {{name|filter|filter:arg}}   a variable or an AI slot (slot.hook); a list is one line per item
 *     {{#if a}} … {{#else}} … {{/if}}   a, !a, a&&b (non-empty is true); blocks nest and may sit inside a line
 *     {{#f filter|filter}} … {{/f}}     the filters applied to what is inside (e.g. Unicode bold of a sentence)
 *     {{>name}}                         the partial part.<name>
 *   A line made only of tags that comes out empty is left out (the tool's "push only when set"); a blank line written in
 *   the template stays. Three or more line breaks become two, and the text is trimmed.
 *
 * Filters: upper, bold_sans, bold_serif, strike, punch:N (the tool's short punchy line of at most N words),
 * emoji_prefix:X (X and a space unless the text has an emoji), bang (a "!" unless it ends with ! or ?); for lists:
 * take:N, emoji (the tool's emoji bullet), strip:CHARS (leading emoji of that set), dot ("• "), pad:a;b;c (fills up to as
 * many items from the given ones).
 */
final class GenerateTemplate
{
    /** The tool's emoji bullet check (ensureEmojiBullet). */
    private const BULLET_START = '/^[\p{Extended_Pictographic}✅✔️⚡🔥✨💥🧽🥣👌💯🌿🪩🚗🏠🦶🧦🎤🎉🌈💡🛋️👜🪑✂️♨️]/u';
    private const BULLET_ICONS = ['✨', '🔥', '👌', '💯', '✅'];

    /** Replaces the {{NAME}} of every variable given, exactly; nothing else. @param array<string, scalar> $vars */
    public static function plain(string $template, array $vars): string
    {
        $map = [];
        foreach ($vars as $k => $v) if (is_scalar($v) || $v === null) $map['{{' . $k . '}}'] = (string) $v;

        return strtr($template, $map);
    }

    /**
     * Renders a lines-mode template. @param array<string, mixed> $vars name => string, list of strings or bool
     * @param array<string, string> $partials name => template (without the part. prefix)
     */
    public static function render(string $template, array $vars, array $partials = []): string
    {
        $template = str_replace(["\r\n", "\r"], "\n", $template);
        $tree = self::parse(self::tokens($template));
        $lines = [];
        $cur = ['text' => '', 'tag' => false, 'lit' => false];
        self::emit($tree, $vars, $partials, $lines, $cur, 0);
        $lines[] = $cur;
        $out = [];
        foreach ($lines as $l) {
            if ($l['text'] === '' && $l['tag'] && !$l['lit']) continue;
            $out[] = $l['text'];
        }

        return self::jsTrim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $out)));
    }

    /** The names of the AI slots a template uses (slot.<name>). @return array<int, string> */
    public static function slots(string $template, array $partials = []): array
    {
        $all = $template;
        // The partials the template names, and theirs.
        for ($n = 0; $n < 8 && preg_match_all('/\{\{\s*>\s*([a-z0-9_]+)\s*\}\}/u', $all, $p); $n++) {
            $next = $template;
            foreach (array_unique($p[1]) as $name) $next .= "\n" . ($partials[$name] ?? '');
            if ($next === $all) break;
            $all = $next;
        }
        preg_match_all('/\{\{[^}]*?slot\.([a-z_]+)/u', $all, $m);

        return array_values(array_unique($m[1]));
    }

    // ---- Parsing ----

    /** @return array<int, array{0: string, 1: string}> [kind, body]: text, var, if, else, endif, f, endf, partial */
    private static function tokens(string $t): array
    {
        $out = [];
        $pos = 0;
        while (preg_match('/\{\{(.*?)\}\}/su', $t, $m, PREG_OFFSET_CAPTURE, $pos)) {
            if ($m[0][1] > $pos) $out[] = ['text', substr($t, $pos, $m[0][1] - $pos)];
            $body = trim($m[1][0]);
            $out[] = match (true) {
                str_starts_with($body, '#if ') => ['if', trim(substr($body, 4))],
                $body === '#else' => ['else', ''],
                $body === '/if' => ['endif', ''],
                str_starts_with($body, '#f ') => ['f', trim(substr($body, 3))],
                $body === '/f' => ['endf', ''],
                str_starts_with($body, '>') => ['partial', trim(substr($body, 1))],
                default => ['var', $body],
            };
            $pos = $m[0][1] + strlen($m[0][0]);
        }
        if ($pos < strlen($t)) $out[] = ['text', substr($t, $pos)];

        return $out;
    }

    /** @return array<int, array<string, mixed>> nodes: text, var, partial, if {cond, then, else}, f {filters, body} */
    private static function parse(array $tokens): array
    {
        $i = 0;
        [$nodes, $stop] = self::nodes($tokens, $i);
        if ($stop !== null) throw new \InvalidArgumentException('{{' . ($stop === 'endf' ? '/f' : ($stop === 'endif' ? '/if' : '#else')) . '}} without its opening block.');

        return $nodes;
    }

    /** The nodes up to a closing tag: [nodes, the closing kind or null at the end]. */
    private static function nodes(array $tokens, int &$i): array
    {
        $out = [];
        while ($i < count($tokens)) {
            [$kind, $body] = $tokens[$i++];
            if (in_array($kind, ['else', 'endif', 'endf'], true)) return [$out, $kind];
            if ($kind === 'if') {
                [$then, $stop] = self::nodes($tokens, $i);
                $else = [];
                if ($stop === 'else') [$else, $stop] = self::nodes($tokens, $i);
                if ($stop !== 'endif') throw new \InvalidArgumentException('{{#if ' . $body . '}} is not closed with {{/if}}.');
                $out[] = ['kind' => 'if', 'cond' => $body, 'then' => $then, 'else' => $else];
            } elseif ($kind === 'f') {
                [$inner, $stop] = self::nodes($tokens, $i);
                if ($stop !== 'endf') throw new \InvalidArgumentException('{{#f ' . $body . '}} is not closed with {{/f}}.');
                $out[] = ['kind' => 'f', 'filters' => $body, 'body' => $inner];
            } else {
                $out[] = ['kind' => $kind, 'body' => $body];
            }
        }

        return [$out, null];
    }

    /** Whether a template parses (the platform screen's check before a save); null or the problem. */
    public static function problem(string $template): ?string
    {
        try {
            self::parse(self::tokens(str_replace(["\r\n", "\r"], "\n", $template)));
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
        preg_match_all('/\{\{(.*?)\}\}/su', $template, $m);
        foreach ($m[1] as $body) {
            $body = trim($body);
            if (str_starts_with($body, '#if') || str_starts_with($body, '/') || $body === '#else' || str_starts_with($body, '>')) continue;
            $parts = self::split(str_starts_with($body, '#f ') ? '_|' . substr($body, 3) : $body);
            array_shift($parts);
            foreach ($parts as $f) {
                $name = explode(':', $f, 2)[0];
                if ($name !== '' && !in_array($name, self::FILTERS, true)) return 'Unknown filter: ' . $name . '.';
            }
        }

        return null;
    }

    public const FILTERS = ['upper', 'bold_sans', 'bold_serif', 'strike', 'punch', 'emoji_prefix', 'bang', 'take', 'emoji', 'strip', 'dot', 'pad'];

    // ---- Rendering ----

    private static function emit(array $nodes, array $vars, array $partials, array &$lines, array &$cur, int $depth): void
    {
        if ($depth > 8) throw new \InvalidArgumentException('Partials nest too deep.');
        foreach ($nodes as $n) {
            switch ($n['kind']) {
                case 'text':
                    $parts = explode("\n", $n['body']);
                    foreach ($parts as $i => $p) {
                        if ($i > 0) { $lines[] = $cur; $cur = ['text' => '', 'tag' => false, 'lit' => false]; }
                        if ($p !== '') { $cur['text'] .= $p; $cur['lit'] = true; }
                    }
                    break;
                case 'var':
                    $cur['tag'] = true;
                    $cur['text'] .= self::str(self::value($n['body'], $vars));
                    break;
                case 'partial':
                    $cur['tag'] = true;
                    $cur['text'] .= self::render((string) ($partials[$n['body']] ?? ''), $vars, $partials);
                    break;
                case 'if':
                    $cur['tag'] = true;
                    self::emit(self::truth($n['cond'], $vars) ? $n['then'] : $n['else'], $vars, $partials, $lines, $cur, $depth);
                    // The line the block ends on holds its {{/if}}: a tag line too, left out when nothing else is on it.
                    $cur['tag'] = true;
                    break;
                case 'f':
                    $cur['tag'] = true;
                    $subLines = [];
                    $sub = ['text' => '', 'tag' => false, 'lit' => false];
                    self::emit($n['body'], $vars, $partials, $subLines, $sub, $depth + 1);
                    $subLines[] = $sub;
                    $inner = implode("\n", array_column($subLines, 'text'));
                    $cur['text'] .= self::str(self::filters($inner, $n['filters']));
                    break;
            }
        }
    }

    /** A variable with its filters: "slot.hook|upper". */
    private static function value(string $expr, array $vars): mixed
    {
        $parts = self::split($expr);
        $name = trim((string) array_shift($parts));
        $v = $vars[$name] ?? '';
        if (is_bool($v)) $v = $v ? '1' : '';

        return self::filters($v, implode('|', $parts));
    }

    /** "a|b:x" split on | (a filter argument may hold ":" but not "|"). @return array<int, string> */
    private static function split(string $expr): array
    {
        return array_map('trim', explode('|', $expr));
    }

    private static function filters(mixed $v, string $chain): mixed
    {
        if (trim($chain) === '') return $v;
        foreach (self::split($chain) as $f) {
            if ($f === '') continue;
            [$name, $arg] = array_pad(explode(':', $f, 2), 2, '');
            $v = self::filter($v, $name, $arg);
        }

        return $v;
    }

    private static function filter(mixed $v, string $name, string $arg): mixed
    {
        $list = is_array($v);
        switch ($name) {
            case 'take': return array_slice(self::listOf($v), 0, max(0, (int) $arg));
            case 'emoji': $items = array_values(self::listOf($v)); foreach ($items as $i => $x) $items[$i] = self::bullet((string) $x, $i); return array_values(array_filter($items, fn ($x) => $x !== ''));
            case 'pad':
                $items = array_values(self::listOf($v));
                $fill = $arg === '' ? [] : explode(';', $arg);
                while (count($items) < count($fill)) $items[] = $fill[count($items)];
                return $items;
        }
        $one = fn (string $s) => match ($name) {
            'upper' => mb_strtoupper($s),
            'bold_sans' => self::bold($s, 0x1D5D4, 0x1D5EE, 0x1D7EC),
            'bold_serif' => self::bold($s, 0x1D400, 0x1D41A, 0x1D7CE),
            'strike' => implode('', array_map(fn ($c) => $c === ' ' ? ' ' : $c . "\u{0336}", mb_str_split($s))),
            'punch' => self::punch($s, max(1, (int) $arg)),
            'emoji_prefix' => preg_match('/\p{Extended_Pictographic}/u', $s) ? $s : $arg . ' ' . $s,
            'bang' => preg_match('/[!?]$/u', $s) ? $s : $s . '!',
            'strip' => (string) preg_replace('/^[' . preg_quote($arg, '/') . ']+\s*/u', '', $s),
            'dot' => '• ' . $s,
            default => throw new \InvalidArgumentException('Unknown filter: ' . $name),
        };
        if ($list) return array_map(fn ($x) => $one((string) $x), $v);

        return $one(self::str($v));
    }

    private static function truth(string $cond, array $vars): bool
    {
        foreach (explode('&&', $cond) as $c) {
            $c = trim($c);
            $not = str_starts_with($c, '!');
            $name = trim($not ? substr($c, 1) : $c);
            $v = $vars[$name] ?? '';
            $on = is_array($v) ? $v !== [] : (is_bool($v) ? $v : trim((string) $v) !== '');
            if ($on === $not) return false;
        }

        return true;
    }

    private static function listOf(mixed $v): array
    {
        if (is_array($v)) return array_values($v);
        $s = self::str($v);

        return $s === '' ? [] : [$s];
    }

    private static function str(mixed $v): string
    {
        return is_array($v) ? implode("\n", array_map('strval', $v)) : (string) $v;
    }

    // ---- The staff tool's own helpers, as written there ----

    /** unicodeBoldSans / unicodeBoldSerif: A-Z, a-z and 0-9 as Unicode bold letters. */
    public static function bold(string $s, int $upper, int $lower, int $digit): string
    {
        $out = '';
        foreach (mb_str_split($s) as $ch) {
            $c = mb_ord($ch);
            $out .= match (true) {
                $c >= 65 && $c <= 90 => mb_chr($upper + $c - 65),
                $c >= 97 && $c <= 122 => mb_chr($lower + $c - 97),
                $c >= 48 && $c <= 57 => mb_chr($digit + $c - 48),
                default => $ch,
            };
        }

        return $out;
    }

    /** shortPunchyLine: the first thought, without leading emoji, at most $max words, no trailing , : or -. */
    public static function punch(string $s, int $max): string
    {
        $x = self::jsTrim((string) preg_replace('/^[\s✨🔥😱⚡💥👉✅]+/u', '', self::jsTrim($s)));
        $first = preg_split('/(?:[.!?]|—|;|\n)/u', $x)[0] ?? '';
        $first = self::jsTrim($first !== '' ? $first : $x);
        $words = array_values(array_filter(preg_split('/\s+/u', $first) ?: [], fn ($w) => $w !== ''));
        $out = implode(' ', array_slice($words, 0, $max));

        return self::jsTrim((string) preg_replace('/[,:-]+$/u', '', $out));
    }

    /** ensureEmojiBullet: the line, with an emoji in front when it starts without one. */
    public static function bullet(string $x, int $i): string
    {
        $x = self::jsTrim($x);
        if ($x === '') return '';
        if (preg_match(self::BULLET_START, $x)) return $x;

        return self::BULLET_ICONS[$i % count(self::BULLET_ICONS)] . ' ' . $x;
    }

    /** JavaScript's trim(): white space and line ends, Unicode spaces included. */
    public static function jsTrim(string $s): string
    {
        return (string) preg_replace('/^[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+|[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+$/u', '', $s);
    }
}
