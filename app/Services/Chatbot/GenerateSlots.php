<?php

namespace App\Services\Chatbot;

/**
 * Spec 456: the AI's part of the house messages: only named slots (the staff tool's compactMarketingPrompt), each with
 * its word or character limit; the site adds the structure, prices, shipping, bold letters and CTAs (GenerateTemplates).
 * A slot that breaks the forbidden list (prices, shipping, quantities, medical or certification claims, disclaimers, photo
 * narration) is dropped, so the template's own fallback line is used. The optional product-details call (the tool's
 * autofillPrompt) fills only the empty product-detail variables.
 */
final class GenerateSlots
{
    /** slot => [kind, max characters, max words or items]: text, line (one line) or list. */
    public const SPECS = [
        'main_flow' => ['hook' => ['line', 120, 10], 'product_hook' => ['line', 100, 9], 'benefits' => ['list', 100, 6], 'closing' => ['line', 100, 8]],
        'main_flow_2' => ['body' => ['text', 700, 0]],
        'seq' => ['hook' => ['line', 120, 12], 'intro' => ['text', 300, 0], 'product_line' => ['line', 80, 8], 'bullets' => ['list', 100, 5], 'cta' => ['line', 60, 6]],
    ];

    /** What each follow-up is for (the tool's sequence roles). */
    public const SEQ_ROLES = [1 => 'classic problem, benefits and the full offer', 'conversational pain', 'benefit stack', 'action / demo', 'scenario and product reveal',
        'multiple use-cases', 'persuasive paragraph', 'how-to / action steps', 'frustration to solution', 'product checklist / versatility',
        'punchy fragments and urgency', 'where-to-use list', 'preparedness / curiosity', 'objection / Q&A', 'reasons to own', 'surprise / discovery',
        'everyday routine', 'lifestyle / story', 'pain and proof / benefits', 'ultra-short final punch'];

    /**
     * Prices and shipping in any shape (the slots and the product details): ₱, P or PHP with an amount ("P299", "Php
     * 299"), amounts in pesos, a bare amount next to a price word ("299 lang", "299 na lang", "only 299", "for 1,299"),
     * and shipping or payment words ("libreng padala", "free delivery", "shipping", "SF", "COD"). Amendment 456-7 (4).
     */
    public const PRICES = '₱|\bphp\.?\s*\d|\d\s*(?:pesos?|php)\b|\bp\.?\s?\d{2,}|\b\d{2,}(?:,\d{3})*(?:\.\d+)?\s*(?:na\s+)?lang\b|\d{2,}\s*only\b'
        . '|\b(?:only|for|presyo|price|halaga|halagang)\s*:?\s*\d[\d,]+|\bshipping\b|\bsf\b|\bcod\b|cash\s+on\s+delivery'
        . '|libreng\s+(?:padala|delivery|shipping|hatid)|free\s+(?:delivery|padala)|delivery\s+fee';

    /** The forbidden list: a slot that has any of these is not used. */
    public const FORBIDDEN = '/' . self::PRICES . '|\b\d+\s*(?:pcs|pc|pieces?|piraso|box(?:es)?)\b'
        . '|\bfda\b|\bcures?\b|\bcured\b|nagpapagaling|\bgamot\b|guarantee|garantisado|certified|certification|sertipikado'
        . '|consult|results\s+may\s+vary|walang\s+guarantee|hindi\s+kapalit|obserbahan'
        . '|the\s+(?:image|photo|picture|label)\s+(?:shows|says)|based\s+on\s+the\s+(?:image|photo|packaging)|larawan|makikita\s+sa|nakikita\s+sa|appears\s+to\s+be|mukhang/iu';

    /** The slots of a field (main_flow, main_flow_2, seq_N), or [] when the field has none. */
    public static function specs(string $key): array
    {
        return self::SPECS[$key] ?? (preg_match('/^seq_\d+$/', $key) ? self::SPECS['seq'] : []);
    }

    /** @return array{0: string, 1: string} the system and user parts of the slots call */
    public static function question(array $keys, array $vars, string $lang): array
    {
        $system = GenerateTemplate::plain(GenerateTemplates::get('ai.slots'), $vars)
            . "\n\nAnswer with one JSON object: {\"slots\": {<field key>: {<slot>: <text>, and a list of texts for benefits and bullets}}} with exactly the fields and slots asked."
            . "\nWrite the slots in {$lang}" . ($lang === 'Taglish' ? ' (casual Filipino mixed with English, polite with po/opo)' : '') . '.';
        $lines = [];
        foreach ($keys as $k) {
            $parts = [];
            foreach (self::specs($k) as $slot => [$kind, $chars, $n]) {
                $parts[] = $slot . ' (' . match ($kind) {
                    'list' => 'a list of at most ' . $n . ' short lines',
                    'line' => 'at most ' . $n . ' words',
                    default => 'at most ' . $chars . ' characters',
                } . ')';
            }
            $role = preg_match('/^seq_(\d+)$/', $k, $m) ? '; role of follow-up ' . $m[1] . ': ' . (self::SEQ_ROLES[(int) $m[1]] ?? 'a follow-up') : '';
            $lines[] = '- ' . $k . ': ' . implode(', ', $parts) . $role;
        }

        return [$system, "Fields and slots to fill:\n" . implode("\n", $lines)];
    }

    /** The AI's slots for $key, cleaned: a slot past the forbidden list or empty is left out (the template's fallback). */
    public static function clean(string $key, mixed $answer): array
    {
        $answer = is_array($answer) ? $answer : [];
        $out = [];
        foreach (self::specs($key) as $slot => [$kind, $chars, $n]) {
            $v = $answer[$slot] ?? null;
            if ($kind === 'list') {
                $items = [];
                foreach (is_array($v) ? $v : (is_string($v) ? explode("\n", $v) : []) as $item) {
                    $item = self::line(is_scalar($item) ? (string) $item : '', $chars);
                    $item = (string) preg_replace('/^[-*•]\s*/u', '', $item);
                    if ($item !== '' && !self::forbidden($item)) $items[] = $item;
                }
                $out[$slot] = array_slice($items, 0, $n);
                continue;
            }
            $text = is_scalar($v) ? (string) $v : '';
            $text = $kind === 'line' ? self::line($text, $chars) : self::text($text, $chars);
            if ($kind === 'line' && $n > 0) $text = self::words($text, $n);
            $out[$slot] = $text !== '' && !self::forbidden($text) ? $text : '';
        }

        return $out;
    }

    public static function forbidden(string $text): bool
    {
        return (bool) preg_match(self::FORBIDDEN, $text);
    }

    /** Words that cannot end a line cut short ("… NASA LOOB NG"). */
    private const DANGLING = ['ng', 'nang', 'sa', 'na', 'ang', 'mga', 'at', 'ay', 'o', 'ni', 'kay', 'para', 'kung', 'kasi', 'pero', 'dahil',
        'the', 'a', 'an', 'and', 'or', 'of', 'to', 'for', 'with', 'in', 'on'];

    /**
     * Amendment 456-4 (5): a line slot cut at its word limit here (the template would cut it at the same count), ending on
     * a whole word that can close a line: no dangling "ng", "sa", "and"… and no trailing comma.
     */
    public static function words(string $text, int $max): string
    {
        $w = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($w) <= $max) return trim($text);
        $w = array_slice($w, 0, $max);
        while (count($w) > 1 && in_array(mb_strtolower(rtrim((string) end($w), ',;:—–-')), self::DANGLING, true)) array_pop($w);

        return rtrim(implode(' ', $w), ',;:—–- ');
    }

    /** One line: no markdown, no {{variables}}, spaces collapsed, cut at $max characters. */
    public static function line(string $text, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', self::plain($text))), 0, $max);
    }

    public static function text(string $text, int $max): string
    {
        $t = str_replace(["\r\n", "\r"], "\n", self::plain($text));
        $t = (string) preg_replace("/[ \t]+/u", ' ', $t);
        $t = (string) preg_replace("/\n{3,}/", "\n\n", $t);

        return mb_substr(trim($t), 0, $max);
    }

    /** No markdown bold/headings/code and no {{ }}: the template adds its own bold letters. */
    private static function plain(string $text): string
    {
        $text = str_replace(['{{', '}}', '**', '__', '`'], '', $text);

        return (string) preg_replace('/^\s*#{1,6}\s*/mu', '', $text);
    }

    // ---- The product details (optional) ----

    /** @return array{0: string, 1: string} the details call: the tool's autofill question for the empty detail keys */
    public static function detailsQuestion(array $form, array $vars, array $keys): array
    {
        $fields = implode("\n", array_map(fn ($k) => '- ' . $k . ': ' . (GenerateOffer::DETAILS[$k] ?? $k), $keys));
        $system = GenerateTemplate::plain(GenerateTemplates::get('ai.details'), [
            'item' => $vars['Item_Name'] ?: '-', 'selling_points' => self::text((string) ($form['selling_points'] ?? ''), 2000) ?: '-',
            'who_buys' => self::text((string) ($form['who_buys'] ?? ''), 1000) ?: '-', 'PRODUCT_DESCRIPTION' => $vars['PRODUCT_DESCRIPTION'] ?: '-', 'fields' => $fields,
        ]);

        return [$system, "Fill these product details:\n" . $fields];
    }

    /** The details the AI filled: only the keys asked, past the forbidden disclaimers and claims, cut to size. @return array<string, string> */
    public static function details(mixed $answer, array $keys): array
    {
        $answer = is_array($answer) ? $answer : [];
        $given = is_array($answer['fields'] ?? null) ? $answer['fields'] : [];
        if (is_scalar($answer['product_description'] ?? null)) $given += ['PRODUCT_DESCRIPTION' => (string) $answer['product_description']];
        $out = [];
        foreach ($keys as $k) {
            $v = is_scalar($given[$k] ?? null) ? self::text((string) $given[$k], GenerateOffer::MAX_VAR) : '';
            // The details may talk of the product, never of prices or shipping (the business rules of the form).
            // Amendment 456-7 (4): the same prices and shipping as the slots.
            if ($v !== '' && !preg_match('/' . self::PRICES . '|\bfda\b|certified|certification|consult|results\s+may\s+vary|hindi\s+ito\s+gamot|walang\s+guarantee|the\s+(?:image|photo)\s+shows|larawan/iu', $v)) $out[$k] = $v;
        }

        return $out;
    }
}
