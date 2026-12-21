<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\GenerateOffer;
use App\Services\Chatbot\GenerateSlots;
use App\Services\Chatbot\GenerateTemplates;
use App\Services\Chatbot\PageGenerate;
use Illuminate\Support\Facades\DB;

/**
 * Amendment 456-4 (5): the quality sample. One product ("Rechargeable Mini Fan") in three cases, with AI slots written by
 * hand (tests/Fixtures/456/sample_slots.json, inside the slot limits and the forbidden list; no AI call), rendered with
 * the code Generate uses. Every text must read cleanly: no leftover placeholder, no doubled line or label, no empty
 * bullet, every amount one of the offer's own and the totals and COD in agreement. docs/specs/456-generate-samples.md is
 * that output (WRITE_456_SAMPLES=1 writes it again).
 */
class PageGenerate456SamplesTest extends ChatblastTestCase
{
    private const DOC = 'docs/specs/456-generate-samples.md';

    /** A new public company's own rules (it has no house defaults). */
    private const OWN_RULES = [
        'DELIVERY_TIMEFRAME' => '2–5 days', 'DELIVERY_COVERAGE' => 'Metro Manila at mga kalapit na probinsya',
        'DELIVERY_AREA_RESPONSE' => 'Opo, nagde-deliver po kami sa Metro Manila at mga kalapit na probinsya. 😊', 'COURIER_NAME' => 'LBC',
        'WARRANTY_OFFER' => '7-day replacement for factory defects', 'WARRANTY_CLAIM' => 'kapag may factory defect sa loob ng 7 araw, papalitan namin',
        'WARRANTY_RESPONSE' => 'May 7-day replacement po tayo para sa factory defects. 😊', 'REFUND_RETURN_POLICY' => 'Returns within 7 days for factory defects only.',
        'OPEN_POLICY_NAME' => 'Open Parcel Allowed', 'OPEN_BEFORE_PAYMENT_RULE' => 'Pwede pong buksan ang parcel bago magbayad.',
        'OPEN_BEFORE_PAYMENT_POLICY' => 'Pwede pong i-check ang item bago bayaran ang rider.', 'PREORDER_OPTION' => 'Wala pa pong pre-order sa ngayon.',
        'LEGITIMACY_RESPONSE' => 'Registered business po kami at may tracking number ang bawat order. 😊',
        'LOYALTY_REWARD_RESPONSE' => 'May discount code po kayo sa susunod ninyong order.', 'SPECIAL_OFFER_RESPONSE' => 'Ito na po ang promo namin ngayon.',
        'STOCK_URGENCY' => 'habang may stocks pa', 'ASSISTANT_NAME' => 'Bea',
    ];

    private const MESSAGES = ['main_flow' => 'Main Flow', 'main_flow_2' => 'Main Flow 2', 'fill_up_form' => 'Fill-Up Form', 'loop_3_form' => 'Loop 3 Form'];

    /** @return array<string, array{title: string, co: string, later: bool, form: array, amounts: list<string>, total: string, fee: ?string, off: ?string}> */
    private static function cases(): array
    {
        $base = ['product_name' => 'Rechargeable Mini Fan', 'item_name' => 'MINI FAN', 'language' => 'Taglish',
            'selling_points' => "Tahimik\nRechargeable\nMaliit at magaan", 'who_buys' => 'Commuters, nanay, office workers',
            'vars' => ['PRODUCT_DESCRIPTION' => 'Maliit na rechargeable fan na may tatlong lakas ng hangin at clip.',
                'PRODUCT_USES' => 'Sa bahay, opisina, biyahe at stroller.']];

        return [
            'likha-current' => ['title' => 'Likha, Current Setup, fee first shown at Loop 3', 'co' => 'likha', 'later' => true,
                'form' => $base + ['price_mode' => 'current', 'current' => ['per_piece' => '299', 'min_qty' => '2', 'shipping_fee' => '80', 'offer' => ''],
                    'regular_price' => '₱998', 'shipping_show' => 'loop_3'],
                'amounts' => ['₱299', '₱598', '₱678', '₱80', '₱998'], 'total' => '₱678', 'fee' => '₱80', 'off' => '40'],
            'likha-pure' => ['title' => 'Likha, Pure Selling (free shipping)', 'co' => 'likha', 'later' => true,
                'form' => $base + ['price_mode' => 'pure', 'pure' => ['promo_price' => '299', 'quantity' => '2', 'offer' => 'BUY 1 TAKE 1', 'bundle' => '2 pcs'], 'regular_price' => '₱598'],
                'amounts' => ['₱299', '₱598'], 'total' => '₱299', 'fee' => null, 'off' => '50'],
            'new-flexible' => ['title' => 'A new company, Flexible Offer, fee shown upfront', 'co' => 'acme', 'later' => false,
                'form' => ['vars' => $base['vars'] + self::OWN_RULES] + $base + ['price_mode' => 'flexible',
                    'flexible' => ['item_price' => '299', 'shipping_fee' => '80', 'quantity' => '2', 'offer' => '2 PCS PROMO']],
                'amounts' => ['₱299', '₱379', '₱80'], 'total' => '₱379', 'fee' => '₱80', 'off' => null],
        ];
    }

    /** @return array{offer: array, texts: array<string, string>, loops: array<int, list<string>>} */
    private function render(array $case): array
    {
        DB::table('app_settings')->where('key', GenerateOffer::settingKey($case['co']))->delete();
        if ($case['later']) GenerateOffer::setDisplay($case['co'], GenerateOffer::LATER);
        $this->assertSame([], GenerateOffer::errors($case['form'], $case['co']), $case['title']);
        $offer = GenerateOffer::of($case['form'], $case['co']);
        $mv = GenerateOffer::messageVars($offer, $case['form']);
        $slots = json_decode((string) file_get_contents(base_path('tests/Fixtures/456/sample_slots.json')), true);
        $texts = [];
        foreach ([...array_keys(self::MESSAGES), ...array_map(fn ($i) => 'seq_' . $i, range(1, 20))] as $key) {
            $clean = GenerateSlots::specs($key) ? GenerateSlots::clean($key, $slots[$key] ?? null) : [];
            // The fixture obeys the limits and the forbidden list: cleaning keeps every slot as written (nothing cut or dropped).
            foreach ($slots[$key] ?? [] as $slot => $value) $this->assertSame($value, $clean[$slot] ?? null, "$key.$slot was cut or dropped by the limits or the forbidden list");
            $texts[$key] = trim(PageGenerate::fill($key, $offer, $mv, $clean));
        }
        $loops = [];
        foreach ([1, 2] as $n) {
            $lines = array_values(array_unique(array_filter(array_map('trim', explode("\n", GenerateOffer::prompt($offer, $n))),
                fn ($l) => (bool) preg_match('/₱|shipping|delivery fee|free shipping/iu', $l))));
            $loops[$n] = $lines;
        }

        return compact('offer', 'texts', 'loops');
    }

    /** Bold and other mathematical digits as plain digits, so every amount can be read. */
    private static function plainDigits(string $s): string
    {
        return (string) preg_replace_callback('/[\x{1D7CE}-\x{1D7FF}]/u', fn ($m) => (string) ((mb_ord($m[0]) - 0x1D7CE) % 10), $s);
    }

    public function test_S_456_4_5_the_sample_texts_read_cleanly_and_agree(): void
    {
        foreach (self::cases() as $name => $case) {
            ['offer' => $offer, 'texts' => $texts, 'loops' => $loops] = $this->render($case);
            $this->assertStringStartsWith($case['total'] . ' - ', $offer['price'], "$name: the order's COD is the total");
            foreach ($texts as $key => $t) {
                $at = "$name $key";
                $this->assertNotSame('', $t, $at);
                preg_match_all('/\{\{[^}]*\}\}/', $t, $m);
                $this->assertSame($key === 'loop_3_form' ? ['{{first_name}}', '{{CXD}}'] : [], $m[0], "$at: placeholders");
                $lines = explode("\n", $t);
                foreach ($lines as $i => $line) {
                    $l = trim($line);
                    if ($l === '') continue;
                    $this->assertNotSame($l, trim($lines[$i + 1] ?? ''), "$at: a doubled line: $l");
                    $this->assertDoesNotMatchRegularExpression('/^[\p{So}\p{Sk}\p{P}\p{Cf}\p{Mn}\s]+$/u', $l, "$at: an empty bullet: $l");
                    $this->assertDoesNotMatchRegularExpression('/(\b[\p{L}][\p{L} ]{2,}):\s*\1\s*:/iu', $l, "$at: a doubled label: $l");
                    $this->assertDoesNotMatchRegularExpression('/ {2,}\S/u', rtrim($line), "$at: a double space: $l");
                    if ($key !== 'fill_up_form') $this->assertDoesNotMatchRegularExpression('/:$/u', $l, "$at: a label with no value: $l");
                }
                preg_match_all('/₱\d{1,3}(?:,\d{3})*(?:\.\d+)?/u', self::plainDigits($t), $p);
                foreach ($p[0] as $amount) $this->assertContains($amount, $case['amounts'], "$at: an amount not of the offer");
                if ($case['fee'] === null) $this->assertDoesNotMatchRegularExpression('/plus express delivery|shipping fee:? ₱/iu', $t, "$at: free shipping");
            }
            $this->assertMatchesRegularExpression('/(?:TOTAL|𝐓𝐎𝐓𝐀𝐋): ' . preg_quote($case['total'], '/') . '/u', self::plainDigits($texts['loop_3_form']), "$name: the Loop 3 Form total");
            if ($case['fee']) $this->assertStringContainsString($case['fee'], $texts['loop_3_form'], "$name: the Loop 3 Form states the fee");
            // The % OFF and the crossed-out price only for a real discount (none without a regular price).
            if ($case['off']) $this->assertStringContainsString('🔥 ' . $case['off'] . '% OFF TODAY ONLY 🔥', $texts['main_flow'], $name);
            else $this->assertDoesNotMatchRegularExpression('/% OFF|Price Before|P\x{0336}r/u', $texts['main_flow'], "$name: no discount claimed");
            $feeInMain = $case['fee'] !== null && str_contains(self::plainDigits($texts['main_flow']), $case['fee']);
            $this->assertSame(!$case['later'] && $case['fee'] !== null, $feeInMain, "$name: the fee in the Main Flow only when it shows upfront");
            foreach ($loops as $n => $lines) foreach ($lines as $l) {
                $this->assertStringNotContainsString('Shipping Fee: Shipping Fee', $l, "$name Loop $n");
                if ($case['fee'] === null) $this->assertDoesNotMatchRegularExpression('/plus express delivery/iu', $l, "$name Loop $n: free shipping");
                preg_match_all('/₱\d{1,3}(?:,\d{3})*(?:\.\d+)?/u', $l, $p);
                foreach ($p[0] as $amount) $this->assertContains($amount, $case['amounts'], "$name Loop $n: $l");
            }
        }
    }

    /** A slot over its word limit is cut on a word that can end the line (no dangling "ng", "sa", "and"). */
    public function test_S_456_4_5_a_slot_cut_at_its_word_limit_ends_on_a_whole_phrase(): void
    {
        $this->assertSame('Init na init na ba kayo kahit nasa loob', GenerateSlots::words('Init na init na ba kayo kahit nasa loob ng bahay?', 10));
        $this->assertSame('Fresh air for the whole family', GenerateSlots::words('Fresh air for the whole family and the office', 7));
        $this->assertSame('Presko, tahimik', GenerateSlots::words('Presko, tahimik, at rechargeable pa', 3));
        $this->assertSame('Isang pindot lang', GenerateSlots::words('Isang pindot lang', 10));
        $this->assertSame('Init na init na ba kayo kahit nasa loob', GenerateSlots::clean('main_flow', ['hook' => 'Init na init na ba kayo kahit nasa loob ng bahay?'])['hook']);
    }

    /** Amendment 456-4 (5): the Main Flow's "% OFF" only for a real discount, computed from the regular price. */
    public function test_S_456_4_5_the_discount_is_the_real_one_or_none(): void
    {
        $this->assertSame('40', GenerateOffer::discount('₱998', '₱598'));
        $this->assertSame('', GenerateOffer::discount('₱499', '₱598'), 'a regular price under the offer is no discount');
        $this->assertSame('', GenerateOffer::discount('', '₱598'));
        $this->assertSame('70', GenerateOffer::discount('₱1,999', '₱598'));
    }

    /** Amendment 456-5: the real percent rounded to the nearest 10 (an exact 5 rounds up), shown only from 10. */
    public function test_S_456_5_the_discount_is_rounded_to_the_nearest_ten(): void
    {
        // Price Before ₱1,000: the price gives the real percent exactly.
        foreach (['₱610' => '40', '₱590' => '40', '₱330' => '70', '₱280' => '70', '₱760' => '20', '₱740' => '30', '₱750' => '30',
            '₱650' => '40', '₱150' => '90', '₱950' => '10'] as $price => $off) {
            $this->assertSame($off, GenerateOffer::discount('₱1,000', $price), "₱1,000 → $price");
        }
        // Not at least 10 once rounded, or no discount at all: no % line.
        $this->assertSame('', GenerateOffer::discount('₱1,000', '₱960'), '4% rounds to 0');
        $this->assertSame('', GenerateOffer::discount('₱1,000', '₱1,000'), 'same price');
        $this->assertSame('', GenerateOffer::discount('₱900', '₱1,000'), 'Price Before under the price');
        $this->assertSame('', GenerateOffer::discount('', '₱1,000'), 'no Price Before');
        // In the Main Flow: "40% OFF" and the crossed-out price for 39%, neither line for 4%.
        $e = \App\Services\Chatbot\GenerateTemplates::entries();
        $v = ['paid' => true, 'promo_subtotal' => '₱610', 'qty_label' => '1 PC', 'final_pay' => '₱690', 'regular_price' => '₱1,000'];
        $out = \App\Services\Chatbot\GenerateTemplate::render($e['main_flow'], $v + ['discount' => GenerateOffer::discount('₱1,000', '₱610')], \App\Services\Chatbot\GenerateTemplates::partials());
        $this->assertStringContainsString('🔥 40% OFF TODAY ONLY 🔥', $out);
        $this->assertStringContainsString("P\u{0336}r\u{0336}i\u{0336}c\u{0336}e\u{0336}", $out);
        $out = \App\Services\Chatbot\GenerateTemplate::render($e['main_flow'], ['promo_subtotal' => '₱960', 'regular_price' => '₱1,000'] + $v + ['discount' => GenerateOffer::discount('₱1,000', '₱960')], \App\Services\Chatbot\GenerateTemplates::partials());
        $this->assertDoesNotMatchRegularExpression('/% OFF|P\x{0336}r/u', $out);
    }

    public function test_S_456_4_5_the_sample_file_is_the_current_output(): void
    {
        $md = "# 456 Generate samples\n\n"
            . "Amendment 456-4 (5). One product, **Rechargeable Mini Fan**, in three cases. The AI slots are written by hand in\n"
            . "`tests/Fixtures/456/sample_slots.json` (no AI call). Every other word comes from the house templates and the form.\n"
            . "This file is the output of `PageGenerate456SamplesTest`; the test fails when it is out of date\n"
            . "(`WRITE_456_SAMPLES=1` writes it again). `{{first_name}}` and `{{CXD}}` in the Loop 3 Form are the flow's own placeholders,\n"
            . "filled when the message is sent.\n";
        foreach (self::cases() as $case) {
            ['offer' => $offer, 'texts' => $texts, 'loops' => $loops] = $this->render($case);
            $md .= "\n## " . $case['title'] . "\n\n"
                . '- Price mode: ' . GenerateOffer::MODES[$offer['mode']] . '; shipping fee first shown: ' . GenerateOffer::SHOW[$offer['show']] . "\n"
                . '- SHOP DETAILS price (the order\'s COD): `' . $offer['price'] . '`; quantity: `' . $offer['quantity'] . "`\n";
            foreach ($texts as $key => $t) {
                $md .= "\n### " . (self::MESSAGES[$key] ?? 'Seq ' . substr($key, 4)) . "\n\n```text\n" . $t . "\n```\n";
            }
            foreach ($loops as $n => $lines) $md .= "\n### Loop $n prompt: the price and shipping lines\n\n```text\n" . implode("\n", $lines) . "\n```\n";
        }
        $path = base_path(self::DOC);
        if (getenv('WRITE_456_SAMPLES') === '1') file_put_contents($path, $md);
        $this->assertFileExists($path);
        $this->assertSame($md, str_replace("\r\n", "\n", (string) file_get_contents($path)), 'the sample file is out of date: run with WRITE_456_SAMPLES=1');
    }
}
