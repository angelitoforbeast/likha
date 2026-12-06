<?php

namespace Tests\Unit\SiteRead;

use App\Services\SiteRead\ReplyText;
use PHPUnit\Framework\TestCase;

/**
 * Spec 357, cases 357.13 and 357.14: the text of a Replies row, from the stored content only, with the row's psid forms
 * and links replaced, cut to 1,000 characters without splitting a character or a label.
 */
class ReplyTextTest extends TestCase
{
    private const PSID = '24680135791113';

    private function text(array|string|null $content, string $kind = 'send', ?string $psid = self::PSID): array
    {
        return ReplyText::build($kind, is_array($content) ? json_encode($content) : $content, $psid);
    }

    public function test_357_13_every_kind_and_item_type(): void
    {
        $this->assertSame(['Hello po', false], $this->text([['type' => 'text', 'text' => 'Hello po']]));
        $this->assertSame(['Hi', false], $this->text([['text' => 'Hi']]), 'type missing = text');
        $this->assertSame(['Manual reply', false], $this->text([['type' => 'text', 'text' => 'Manual reply']], 'manual'));
        $this->assertSame(['[Image]', false], $this->text([['type' => 'image', 'url' => 'https://IMG-MARKER.test/a.jpg']]));
        $this->assertSame(['[Sheet row]', false], $this->text(['sheet' => 'SHEET-MARKER', 'tab' => 'T', 'row' => ['CELL-MARKER']], 'sheet'));
        $this->assertSame(['[Message not shown]', false], $this->text([['type' => 'text', 'text' => 'x']], 'comment'), 'unknown kind');
        $this->assertSame(['[Message not shown]', false], $this->text([['type' => 'text', 'text' => 'x']], 'other'));
        $this->assertSame(["one\n[Image]\ntwo\n[Message not shown]", false], $this->text([
            ['type' => 'text', 'text' => 'one'], ['type' => 'image', 'url' => 'u'], ['type' => 'text', 'text' => 'two'], ['type' => 'video', 'url' => 'v'],
        ]), 'several items in order');
    }

    public function test_357_13_only_the_text_key_is_read(): void
    {
        [$t] = $this->text([['type' => 'text', 'text' => 'Shown', 'ai_text' => 'AI-MARKER', 'buttons' => [['title' => 'BUTTON-MARKER', 'payload' => 'P']],
            'quick_replies' => [['title' => 'QR-MARKER']], 'sender' => 'SENDER-MARKER', 'summary' => 'SUMMARY-MARKER', 'left_out' => true, 'text_cut' => true]]);
        $this->assertSame('Shown', $t);
        // Buttons-only and other shapes.
        $this->assertSame('[Message not shown]', $this->text([['type' => 'buttons', 'text' => 'BTN-TEXT', 'buttons' => []]])[0]);
    }

    public function test_357_13_twenty_items_are_used_and_the_twenty_first_is_cut(): void
    {
        $items = array_map(fn ($i) => ['type' => 'text', 'text' => 'i' . $i], range(1, 21));
        [$t20, $c20] = $this->text(array_slice($items, 0, 20));
        $this->assertSame(implode("\n", array_map(fn ($i) => 'i' . $i, range(1, 20))), $t20);
        $this->assertFalse($c20);
        [$t21, $c21] = $this->text($items);
        $this->assertSame($t20, $t21);
        $this->assertTrue($c21);
    }

    public function test_357_13_missing_empty_nested_non_list_and_wrong_type_content(): void
    {
        foreach ([null, '', '[]', '{}', 'null', '"text"', '5', 'not json', '{"type":"text","text":"x"}', '{"0":{"type":"text","text":"x"}}'] as $raw) {
            $this->assertSame(['[Message not shown]', false], ReplyText::build('send', $raw, self::PSID), (string) $raw);
        }
        $this->assertSame('[Message not shown]', $this->text([['type' => 'text', 'text' => ['nested' => 'NESTED-MARKER']]])[0]);
        $this->assertSame('[Message not shown]', $this->text([['type' => 'text', 'text' => 5]])[0]);
        $this->assertSame('[Message not shown]', $this->text([['type' => 'text']])[0]);
        $this->assertSame('[Message not shown]', $this->text([['type' => 5, 'text' => 'x']])[0]);
        $this->assertSame("[Message not shown]\n[Message not shown]\nok", $this->text(['plain string', [['type' => 'text', 'text' => 'list in list']], ['type' => 'text', 'text' => 'ok']])[0]);
        // A lone surrogate is invalid JSON text: the whole row shows the label, the request goes on.
        $this->assertSame(['[Message not shown]', false], ReplyText::build('send', '[{"type":"text","text":"\ud800"}]', self::PSID));
    }

    public function test_357_13_text_of_5000_characters_is_used_and_5001_shows_the_label(): void
    {
        [$t, $cut] = $this->text([['type' => 'text', 'text' => str_repeat('ñ', 5000)]]);
        $this->assertSame(str_repeat('ñ', 1000), $t);
        $this->assertTrue($cut, 'cut at 1,000');
        [$t, $cut] = $this->text([['type' => 'text', 'text' => str_repeat('a', 5001)]]);
        $this->assertSame('[Message not shown]', $t);
        $this->assertTrue($cut);
    }

    public function test_357_13_every_psid_form_is_hidden_at_the_start_middle_and_end(): void
    {
        $p = self::PSID;
        $once = implode('', array_map(fn ($c) => '%' . bin2hex($c), str_split($p)));
        $forms = [
            'exact' => $p,
            'encoded once' => strtoupper($once),
            'encoded once lowercase' => strtolower($once),
            'encoded twice' => str_replace('%', '%25', strtoupper($once)),
            'encoded twice lowercase' => str_replace('%', '%25', strtolower($once)),
            'spaces' => implode(' ', str_split($p)),
            'hyphens' => implode('-', str_split($p, 3)),
            'dots' => implode('.', str_split($p, 4)),
            'underscores' => implode('_', str_split($p, 2)),
            'line breaks' => implode("\n", str_split($p, 5)),
            'mixed' => '2468-0135 7911.13',
            'tab' => "2468\t0135791113",
            'no-break space' => "2468\u{00A0}0135791113",
            'narrow no-break space' => "2468\u{202F}0135791113",
            'line separator' => "2468\u{2028}0135791113",
            'paragraph separator' => "2468\u{2029}0135791113",
            'zero-width space' => "2468\u{200B}0135791113",
            'zero-width joiner' => "24680\u{200D}135791113",
            'byte order mark' => "2468\u{FEFF}0135791113",
            'inside a word' => 'psid' . $p . 'x',
        ];
        foreach ($forms as $why => $form) {
            foreach (['%s tail', 'head %s tail', 'head %s'] as $at) {
                [$t] = $this->text([['type' => 'text', 'text' => sprintf($at, $form)]]);
                $this->assertStringContainsString('[hidden ID]', $t, $why);
                $this->assertStringNotContainsString($p, str_replace([' ', '-', '.', '_', "\n"], '', rawurldecode(rawurldecode($t))), $why);
            }
        }
    }

    public function test_357_13_a_psid_split_across_items_or_control_characters_is_still_hidden(): void
    {
        $p = self::PSID;
        [$t] = $this->text([['type' => 'text', 'text' => 'id ' . substr($p, 0, 7)], ['type' => 'text', 'text' => substr($p, 7) . ' end']]);
        $this->assertStringContainsString('[hidden ID]', $t);
        $this->assertStringNotContainsString(substr($p, 0, 7), $t);
        [$t] = $this->text([['type' => 'text', 'text' => substr($p, 0, 5) . "\x00\x1b\x7f\u{0085}" . substr($p, 5)]]);
        $this->assertSame('[hidden ID]', $t);
    }

    public function test_357_13_a_psid_at_the_cut_is_hidden_before_the_text_is_cut(): void
    {
        $p = self::PSID;
        [$t, $cut] = $this->text([['type' => 'text', 'text' => str_repeat('a', 995) . $p . 'tail']]);
        $this->assertTrue($cut);
        $this->assertStringNotContainsString(substr($p, 0, 5), $t);
        $this->assertSame(str_repeat('a', 995), $t, 'the label does not fit and is never split');
        [$t] = $this->text([['type' => 'text', 'text' => str_repeat('a', 989) . $p]]);
        $this->assertSame(str_repeat('a', 989) . '[hidden ID]', $t, 'exactly 1,000 with the label');
    }

    public function test_357_13_empty_zero_and_short_psids(): void
    {
        $this->assertSame('call 12345', $this->text([['type' => 'text', 'text' => 'call 12345']], 'send', null)[0]);
        $this->assertSame('call 12345', $this->text([['type' => 'text', 'text' => 'call 12345']], 'send', '')[0]);
        // A psid of "0" is shorter than 6 characters like any other, so the whole text is withheld.
        $this->assertSame(['[Message not shown]', false], $this->text([['type' => 'text', 'text' => 'call 0']], 'send', '0'));
        $this->assertSame(['[Message not shown]', false], $this->text([['type' => 'text', 'text' => 'call 0']], 'send', ' 0 '));
        $this->assertSame(['[Message not shown]', false], $this->text([['type' => 'text', 'text' => 'x']], 'send', '12345'));
        $this->assertSame('[hidden ID]', $this->text([['type' => 'text', 'text' => '123456']], 'send', '123456')[0]);
    }

    public function test_357_13_chat_ids_prices_and_quantities_are_not_touched(): void
    {
        // chat_id is an internal row number, not masked: prices and quantities stay.
        $this->assertSame('Total 1,299 pesos for 2 pcs, order 7', $this->text([['type' => 'text', 'text' => 'Total 1,299 pesos for 2 pcs, order 7']])[0]);
    }

    public function test_357_13_a_failed_replacement_shows_the_whole_row_as_not_shown(): void
    {
        // Invalid UTF-8 can't come out of json_decode, so the pattern is made to fail directly.
        $this->assertNull(@ReplyText::hideId("bad \xff text", self::PSID));
        // A pattern hitting the PCRE limit returns null (JIT off and a psid not compiled before, so the limit applies).
        $limit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        ini_set('pcre.backtrack_limit', '1');
        ini_set('pcre.jit', '0');
        try {
            $this->assertSame(['[Message not shown]', false], $this->text([['type' => 'text', 'text' => str_repeat('9 7 5 3 ', 50)]], 'send', '97531975319753'));
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
            ini_set('pcre.jit', $jit);
        }
    }

    public function test_357_13_every_link_form_is_replaced(): void
    {
        foreach (['http://a.test/x', 'https://b.test/y?z=1', 'HTTPS://C.TEST', 'www.d.test/page', 'WWW.E.TEST', 'm.me/somepage', 'M.ME/Other'] as $link) {
            [$t] = $this->text([['type' => 'text', 'text' => 'see ' . $link . ' now']]);
            $this->assertSame('see [link] now', $t, $link);
        }
        // A link carrying the psid: gone either way.
        [$t] = $this->text([['type' => 'text', 'text' => 'https://m.me/x?psid=' . self::PSID]]);
        $this->assertSame('[link]', $t);
        // A link split across two items is joined first, then replaced whole (host and path included).
        [$t] = $this->text([['type' => 'text', 'text' => 'go https://'], ['type' => 'text', 'text' => 'evil.test/x?y=1 now']]);
        $this->assertSame('go [link] now', $t);
        [$t] = $this->text([['type' => 'text', 'text' => 'go https://evil'], ['type' => 'text', 'text' => '.test/path']]);
        $this->assertSame('go [link]', $t);
        // A plain next message stays.
        [$t] = $this->text([['type' => 'text', 'text' => 'Order: https://m.me/shop'], ['type' => 'text', 'text' => 'Salamat po']]);
        $this->assertSame("Order: [link]\nSalamat po", $t);
        // Known effect, recorded: a next word that looks like an address part goes with the link.
        [$t] = $this->text([['type' => 'text', 'text' => 'https://m.me/shop'], ['type' => 'text', 'text' => 'Thanks. Bye']]);
        $this->assertSame('[link] Bye', $t);
    }

    public function test_357_13_names_phones_and_addresses_stay_and_known_limits_are_recorded(): void
    {
        $text = 'Juan Dela Cruz, 0917 555 0123, 12 Mabini St, Brgy. San Roque, Pasig';
        $this->assertSame($text, $this->text([['type' => 'text', 'text' => $text]])[0]);
        // Known limits (not safe, only recorded): part of the psid, another customer's psid, the psid in words.
        $limits = ['part: 24680135', 'other: 99990000111122', 'words: two four six eight'];
        foreach ($limits as $l) $this->assertSame($l, $this->text([['type' => 'text', 'text' => $l]])[0]);
    }

    public function test_357_14_one_thousand_and_one_thousand_and_one_characters(): void
    {
        foreach (['a', 'ñ', '😀', 'é', "\u{2028}", "\u{2029}", '"', '/', '\\'] as $ch) {
            [$t, $cut] = $this->text([['type' => 'text', 'text' => str_repeat($ch, 1000)]]);
            $this->assertSame(1000, mb_strlen($t), bin2hex($ch));
            $this->assertFalse($cut);
            [$t, $cut] = $this->text([['type' => 'text', 'text' => str_repeat($ch, 1001)]]);
            $this->assertSame(1000, mb_strlen($t));
            $this->assertTrue($cut);
        }
        // Line breaks count as characters; tabs stay.
        [$t] = $this->text([['type' => 'text', 'text' => "a\tb"], ['type' => 'text', 'text' => 'c']]);
        $this->assertSame("a\tb\nc", $t);
    }

    public function test_357_14_never_cut_inside_a_combining_sequence_an_emoji_or_a_label(): void
    {
        // "e" + combining acute = 2 code points, one character on screen.
        [$t, $cut] = $this->text([['type' => 'text', 'text' => str_repeat('a', 999) . "e\u{0301}"]]);
        $this->assertSame(str_repeat('a', 999), $t);
        $this->assertTrue($cut);
        // A family emoji (ZWJ sequence, 5 code points).
        [$t] = $this->text([['type' => 'text', 'text' => str_repeat('a', 997) . "👨\u{200D}👩\u{200D}👧"]]);
        $this->assertSame(str_repeat('a', 997), $t);
        // A label that would cross 1,000.
        [$t] = $this->text([['type' => 'text', 'text' => str_repeat('a', 998)], ['type' => 'image', 'url' => 'x']]);
        $this->assertSame(str_repeat('a', 998) . "\n", $t);
        $this->assertTrue(mb_check_encoding($t, 'UTF-8'));
    }

    public function test_357_14_control_characters_go_and_line_breaks_stay(): void
    {
        [$t] = $this->text([['type' => 'text', 'text' => "a\r\nb\x00c\x1Fd\x7Fe\u{0080}f\u{009F}g\u{200B}h"]]);
        $this->assertSame("a\nbcdefg\u{200B}h", $t);
    }
}
