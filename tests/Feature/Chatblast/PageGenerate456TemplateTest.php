<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\GenerateOffer;
use App\Services\Chatbot\GenerateTemplate;
use App\Services\Chatbot\GenerateTemplates;
use Tests\TestCase;

/**
 * Spec 456: the house templates (resources/generate/house.json) give exactly what the staff tool's builders give. The
 * builders are written here line by line as the tool has them (buildHouseMainFlow, buildHouseMainFlow2, exactLoop3Form,
 * buildHouseSequence), and both are run over the same inputs. The loop prompts are the tool's LOOP_TEMPLATES, byte for
 * byte (tests/Fixtures/456, checked against the tool's own SHA-256).
 */
class PageGenerate456TemplateTest extends TestCase
{
    /** The tool's TEMPLATE_HASHES. */
    private const HASHES = ['loop1' => '05c20f2b8803a4f9fcc609ee7b880bb2fb0a4b54cedb816a795ca0d71148860c', 'loop2' => 'cab7ead7e777ab1b1acf792bf819d99992c5460bb6c9cc0c53fc1d652323c62f', 'loop3' => '0f289ce294d67caf19b19b8143ffc92db46b30aac148a6be8871791f4bfcc66f'];

    private static function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/456/' . $name), true, 512, JSON_THROW_ON_ERROR);
    }

    // ---- The tool's builders, as written there ----

    private static function sans(string $s): string { return GenerateTemplate::bold($s, 0x1D5D4, 0x1D5EE, 0x1D7EC); }
    private static function serif(string $s): string { return GenerateTemplate::bold($s, 0x1D400, 0x1D41A, 0x1D7CE); }
    private static function strike(string $s): string { return implode('', array_map(fn ($c) => $c === ' ' ? ' ' : $c . "\u{0336}", mb_str_split($s))); }
    private static function up(string $s): string { return mb_strtoupper($s); }
    private static function emo(string $s): bool { return (bool) preg_match('/\p{Extended_Pictographic}/u', $s); }

    private static function qtyLabel(array $b): string { return $b['qty'] === '1' ? '1 PC' : $b['qty'] . ' PCS'; }

    private static function mainFlow(array $parts, array $b): string
    {
        $reg = $b['reg'];
        $promo = $b['promo'];
        $q = self::qtyLabel($b);
        $hook = GenerateTemplate::punch(($parts['hook'] ?? '') !== '' ? $parts['hook'] : $b['item'] . ' — SULIT NA PROMO!', 10);
        $productHook = GenerateTemplate::punch(($parts['product_hook'] ?? '') !== '' ? $parts['product_hook'] : 'SULIT AT PRAKTIKAL PARA SA ARAW-ARAW', 9);
        $bullets = array_map(fn ($x, $i) => GenerateTemplate::bullet($x, $i), $l = array_slice(array_values(array_filter($parts['benefits'] ?? [])), 0, 6), array_keys($l));
        $fallback = ['✨ Practical at convenient gamitin', '👌 Madaling gamitin', '💯 Sulit para sa araw-araw', '✅ Useful para sa target na pangangailangan'];
        while (count($bullets) < 4) $bullets[] = $fallback[count($bullets)];
        $lines = [];
        $lines[] = (self::emo($hook) ? '' : '😱 ') . self::sans(self::up($hook));
        $lines[] = '';
        $lines[] = 'PANALONG-PANALO KA SA PROMO NA ’TO!';
        // Amendment 456-4 (5): the tool's fixed "70% OFF" is the real discount, and both lines only when there is one.
        if ($off = GenerateOffer::discount((string) $reg, $b['promoSubtotal'])) {
            $lines[] = '🔥 ' . $off . '% OFF TODAY ONLY 🔥';
            $lines[] = '❌ ' . self::strike('Price Before: ' . $reg) . ' ❌';
        }
        $lines[] = '';
        if ($b['paid']) {
            $lines[] = '👉 ' . self::serif('NOW: ' . $b['promoSubtotal'] . ' LANG, ' . $q . ' NA!');
            if ($promo) $lines[] = '✅ ' . self::serif(self::up($promo));
            $lines[] = '🚚 Plus Express Delivery';
            if ($b['perPiece']) {
                $lines[] = '';
                $lines[] = 'Ibig sabihin…';
                $lines[] = '⚡ ' . self::serif($b['perPiece'] . ' LANG BAWAT ISA!');
                $lines[] = '✅ Minimum Order: ' . $b['qty'] . ' PCS';
            }
        } else {
            $lines[] = '👉 ' . self::serif('NOW: ' . $b['finalPay'] . ' LANG, ' . $q . ' NA!');
            if ($promo) $lines[] = '✅ ' . self::serif(self::up($promo));
            $lines[] = '🚚 FREE SHIPPING FEE NA!';
        }
        $lines[] = '';
        $lines[] = self::sans(self::up($productHook)) . (preg_match('/[!?]$/u', $productHook) ? '' : '!');
        $lines[] = '';
        array_push($lines, ...$bullets);
        $lines[] = '';
        $close = GenerateTemplate::punch(($parts['closing'] ?? '') !== '' ? $parts['closing'] : 'ORDER NA HABANG NAKA-PROMO PA!', 8);
        $lines[] = '🔥 ' . self::sans(self::up($close));
        $lines[] = '👉 ' . self::sans('ORDER NA HABANG NAKA-PROMO PA!');

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    private static function mainFlow2(array $parts, array $b): string
    {
        $promo = $b['promo'];
        $body = ($parts['body'] ?? '') !== '' ? $parts['body'] : $b['item'] . ' para sa mas convenient at practical na paggamit.';
        $first = self::sans('Hello po!') . ' 😊 Naka-PROMO po ngayon ang ' . $b['item'] . '! 🔥';
        if ($b['paid'] && $b['perPiece']) $first = self::sans('Hello po!') . ' 👋 Naka-special PROMO ngayon ang ' . $b['item'] . '! ' . $b['perPiece'] . ' bawat isa, minimum ' . $b['qty'] . ' PCS po ang order.'; // 456-4 (5): "2 PCS", not "2PCS"
        elseif ($promo) $first = self::sans('Hello po!') . ' 😊 Naka-PROMO po ngayon ang ' . $b['item'] . '! ' . self::sans(self::up($promo)) . ' 🔥';

        return $first . "\n\n" . $body;
    }

    private static function loop3Form(array $b): string
    {
        if (!$b['paid']) return "✅ 𝐎𝐑𝐃𝐄𝐑 𝐂𝐎𝐍𝐅𝐈𝐑𝐌𝐄𝐃!\n\nSalamat po sa inyong order! 🎉\nYour order is now being processed. Hintayin na lamang po ang aming shipping update shortly. 😊\n\n📦 𝐎𝐑𝐃𝐄𝐑 𝐃𝐄𝐓𝐀𝐈𝐋𝐒\nPromo Price: {$b['promoSubtotal']}\nShipping Fee: FREE\nHandling Fee: FREE\nInsurance Fee: FREE\n\n💰 𝐓𝐎𝐓𝐀𝐋: {$b['finalPay']}\n\n🎁 𝐆𝐨𝐨𝐝 𝐧𝐞𝐰𝐬 𝐩𝐨!\n✅ Sagot na po namin ang Shipping Fee\n✅ FREE Handling Fee\n✅ FREE Insurance Fee\n\nIf you have any questions, feel free to send us a message and we’ll gladly assist you. 😊";

        return "✅ Order Confirmed!\nSalamat po! Your order is now being processed. Hintayin lang ang shipping update namin shortly. 😊\n\nOrder Details 📦\nPromo Price: {$b['promoSubtotal']}" . ($b['shipping'] && $b['shipping'] !== 'FREE' ? ' + ' . $b['shipping'] : '') . "\nHandling Fee: FREE\nInsurance Fee: FREE\nTOTAL: {$b['finalPay']}\n\n🎁 𝐆𝐨𝐨𝐝 𝐧𝐞𝐰𝐬 𝐩𝐨!\n✅ Sagot na po namin ang ibang babayaran\n\nIf you have any questions, feel free to send us a message and we’ll gladly assist you.";
    }

    private static function sequence(array $part, array $b, int $n): string
    {
        $q = self::qtyLabel($b);
        $promoText = $b['promo'];
        $h = ($part['hook'] ?? '') !== '' ? $part['hook'] : $b['item'] . ' — DAPAT MAY GANITO SA BAHAY!';
        $hook = (self::emo($h) ? '' : '🔥 ') . self::sans(self::up($h));
        $intro = $part['intro'] ?? '';
        $bullets = array_map(fn ($x, $i) => GenerateTemplate::bullet($x, $i), $l = array_slice(array_values(array_filter($part['bullets'] ?? [])), 0, 5), array_keys($l));
        if ($b['paid']) $price = $b['perPiece'] ? '🔥 ' . $b['perPiece'] . ' LANG BAWAT ISA!' : '🔥 ' . $b['promoSubtotal'] . ' LANG!';
        else $price = '🔥 ' . $b['finalPay'] . ' LANG — ' . $q . '!';
        $promo = $promoText ? '🎁 ' . self::up($promoText) : '';
        $ship = $b['paid'] ? '🚚 Plus Express Delivery' : '🚚 FREE SHIPPING';
        $free = !$b['paid'];
        $defaults = ['HABOL HABANG NAKA-PROMO PA!', 'ORDER NA HABANG AVAILABLE PA!', 'MAG-ORDER NA!', 'HUWAG MAGPAHULI!', 'PROCESS NA NATIN HABANG MAY STOCK!', 'KUHA NA HABANG PROMO PA!'];
        $cta = fn () => '👉 ' . self::sans(self::up(($part['cta'] ?? '') !== '' ? $part['cta'] : $defaults[($n - 1) % 6]));
        $prod = fn ($icon) => $icon . ' ' . self::sans(self::up(($part['product_line'] ?? '') !== '' ? $part['product_line'] : self::up($b['item'])));
        $strip = fn (array $l, string $set) => array_map(fn ($x) => preg_replace('/^[' . preg_quote($set, '/') . ']+\s*/u', '', $x), $l);
        $L = [$hook, ''];
        $push = function (...$x) use (&$L) { array_push($L, ...$x); };
        switch ($n) {
            case 1: if ($intro) $push($intro, ''); $push($prod('🌿'), ''); if ($bullets) $push(...array_slice($bullets, 0, 3), ...['']); $push($price); if ($promo) $push($promo); $push($ship, '', $cta()); break;
            case 2: if ($intro) $push($intro, ''); if ($bullets) $push(...array_slice($bullets, 0, 2), ...['']); $push($price); if ($free) $push($ship); break;
            case 3: $push(...($bullets ? array_slice($bullets, 0, 4) : ['✅ Practical gamitin', '✅ Madaling gamitin', '✅ Sulit sa araw-araw']), ...['']); $push($price); if ($promo) $push($promo); if ($free) $push($ship); break;
            case 4: if ($intro) $push($intro, ''); if ($bullets) $push(...array_slice($bullets, 0, 3), ...['']); if ($promo) $push($promo); $push($ship, '', $cta()); break;
            case 5: if ($intro) $push($intro, ''); $push($prod('💥'), ''); if ($bullets) $push(...array_slice($bullets, 0, 4)); break;
            case 6: $push($prod('✨'), ''); if ($intro) $push($intro, ''); if ($bullets) $push(...array_slice($bullets, 0, 5), ...['']); if ($promo) $push($promo); if ($free) $push($ship); break;
            case 7: if ($intro) $push($intro, ''); if ($bullets) $push(...array_slice($bullets, 0, 2), ...['']); $push($price); if ($promo) $push($promo); break;
            case 8: if ($intro) $push($intro, ''); if ($bullets) $push(...array_slice($bullets, 0, 3), ...['']); $push($prod('⚡')); if ($free) $push($ship); $push('', $cta()); break;
            case 9: if ($intro) $push($intro, ''); $push($price); if ($promo) $push($promo); if ($free) $push($ship); break;
            case 10: $push($prod('💪'), ''); if ($bullets) $push(...array_slice($bullets, 0, 5)); break;
            case 11: $push($prod('🚨'), ''); if ($bullets) $push(...$strip(array_slice($bullets, 0, 4), '✅✨🔥💯👌🧽🚗🦵♨️🛋️🖤🌿'), ...['']); if ($promo) $push($promo); $push($ship, '', '⏳ ' . self::sans(self::up(($part['cta'] ?? '') !== '' ? $part['cta'] : 'LIMITED STOCK—HABOL NA!'))); break;
            case 12: if ($intro) $push($intro, ''); $push('Saan puwedeng gamitin?', ''); if ($bullets) $push(...array_slice($bullets, 0, 4), ...['']); if ($free) $push($ship); break;
            case 13: $push($prod('⚠️'), ''); if ($bullets) $push(...$strip(array_slice($bullets, 0, 4), '✅✨🔥💯👌'), ...['']); if ($intro) $push($intro); break;
            case 14: if ($intro) $push($intro, ''); if ($bullets) $push(...array_slice($bullets, 0, 4), ...['']); $push($prod('✅')); break;
            case 15: if ($intro) $push($intro, ''); $push('Bakit sulit mayroon nito?', ''); if ($bullets) $push(...array_slice($bullets, 0, 4), ...['']); $push($price); if ($promo) $push($promo); break;
            case 16: $push($prod('😲'), ''); if ($intro) $push($intro, ''); if ($bullets) $push(...array_slice($bullets, 0, 3), ...['']); if ($free) $push($ship); break;
            case 17: if ($intro) $push($intro, ''); $push($prod('🚨'), ''); if ($bullets) $push(...array_slice($bullets, 0, 3), ...['']); $push($ship); break;
            case 18: if ($intro) $push($intro, ''); $push($prod('✨'), ''); if ($bullets) $push(...array_map(fn ($x) => '• ' . $x, $strip(array_slice($bullets, 0, 4), '✅✨🔥💯👌'))); break;
            case 19: if ($intro) $push($intro, ''); $push($prod('😖'), ''); if ($bullets) $push(...array_slice($bullets, 0, 3), ...['']); $push($price); if ($promo) $push($promo); break;
            case 20: if ($intro) $push($intro, ''); $push($price); if (($part['cta'] ?? '') !== '') $push('', $cta()); break;
        }

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", array_filter($L, fn ($x) => $x !== ''))));
    }

    // ---- The same through the templates ----

    private static function vars(array $b, array $slots, int $n = 0): array
    {
        $v = ['item' => $b['item'], 'qty' => $b['qty'], 'qty_label' => self::qtyLabel($b), 'promo' => $b['promo'], 'promo_subtotal' => $b['promoSubtotal'],
            'final_pay' => $b['finalPay'], 'per_piece' => $b['perPiece'], 'shipping' => $b['shipping'], 'shipping_fee' => $b['paid'] ? '₱80' : '',
            'paid' => $b['paid'], 'free' => !$b['paid'], 'regular_price' => $b['reg'], 'fee_shown' => false,
            'discount' => GenerateOffer::discount((string) $b['reg'], $b['promoSubtotal']),
            'default_cta' => $n ? GenerateTemplates::defaultCta($n) : ''];
        foreach ($slots as $k => $x) $v['slot.' . $k] = $x;

        return $v;
    }

    /** @return array<string, array> the offers the tool can have: paid with per piece, paid flexible, free (Pure Selling) */
    private static function offers(): array
    {
        return [
            'current' => ['item' => 'Magic Mop', 'qty' => '2', 'promo' => '2 PCS PROMO', 'promoSubtotal' => '₱118', 'finalPay' => '₱198', 'perPiece' => '₱59', 'shipping' => '₱80 Shipping Fee', 'paid' => true, 'reg' => '₱399'],
            'flexible' => ['item' => 'Magic Mop', 'qty' => '3', 'promo' => '', 'promoSubtotal' => '₱299', 'finalPay' => '₱379', 'perPiece' => '', 'shipping' => '₱80 Shipping Fee', 'paid' => true, 'reg' => ''],
            'pure' => ['item' => 'Magic Mop', 'qty' => '1', 'promo' => 'BUY 1 TAKE 1', 'promoSubtotal' => '₱299', 'finalPay' => '₱299', 'perPiece' => '₱299', 'shipping' => 'FREE', 'paid' => false, 'reg' => '₱599'],
        ];
    }

    /** @return array<string, array> AI slots: full, empty, and with emoji and long sentences */
    private static function parts(): array
    {
        return [
            'full' => ['hook' => 'Grabe, ang linis ng sahig mo! Sa isang punas lang.', 'product_hook' => 'Linis agad sa isang punas', 'closing' => 'Kunin na habang mura pa',
                'benefits' => ['Madaling pigain', '🧽 Hindi na yuyuko', 'Matibay ang tela', 'Pang-araw-araw', 'Light at madaling dalhin', 'Pang-sulok din'],
                'body' => "Pagod ka na ba sa pagmo-mop?\n\nAng Magic Mop ang sagot po.",
                'intro' => 'Ilang beses ka na bang yumuko para maglinis?', 'product_line' => 'Magic Mop 360', 'bullets' => ['🧽 Kayang abutin ang sulok', 'Pigain gamit ang paa', 'Hindi na mabasa ang kamay', 'Mabilis matuyo', 'Pang-tiles at kahoy'], 'cta' => 'Order na po'],
            'empty' => [],
            'emoji' => ['hook' => '🔥 Ang mop na pinag-uusapan ngayon — sobrang sulit at madali, grabe talaga ito sa bahay', 'benefits' => ['Isa', 'Dalawa'], 'bullets' => ['Isa lang'], 'intro' => 'Isang linya.'],
        ];
    }

    public function test_S_456_1_house_messages_equal_the_staff_tools_builders_for_every_offer_and_slot_set(): void
    {
        $e = GenerateTemplates::entries();
        $parts = GenerateTemplates::partials();
        $n = 0;
        foreach (self::offers() as $oname => $b) {
            foreach (self::parts() as $pname => $p) {
                $slots = ['hook' => $p['hook'] ?? '', 'product_hook' => $p['product_hook'] ?? '', 'closing' => $p['closing'] ?? '', 'benefits' => array_slice($p['benefits'] ?? [], 0, 6), 'body' => $p['body'] ?? ''];
                $this->assertSame(self::mainFlow($p, $b), GenerateTemplate::render($e['main_flow'], self::vars($b, $slots), $parts), "main_flow $oname/$pname");
                $this->assertSame(self::mainFlow2($p, $b), GenerateTemplate::render($e['main_flow_2'], self::vars($b, $slots), $parts), "main_flow_2 $oname/$pname");
                $this->assertSame(self::withCustomer(self::loop3Form($b)), GenerateTemplate::render($e['loop_3_form'], self::vars($b, []) + ['first_name' => '{{first_name}}', 'CXD' => '{{CXD}}'], $parts), "loop_3_form $oname");
                for ($i = 1; $i <= 20; $i++) {
                    $sl = ['hook' => $p['hook'] ?? '', 'intro' => $p['intro'] ?? '', 'product_line' => $p['product_line'] ?? '', 'bullets' => array_slice($p['bullets'] ?? [], 0, 5), 'cta' => $p['cta'] ?? ''];
                    $this->assertSame(self::sequence($p, $b, $i), GenerateTemplate::render($e['seq_' . $i], self::vars($b, $sl, $i), $parts), "seq_$i $oname/$pname");
                    $n++;
                }
            }
        }
        $this->assertSame(180, $n);
        // The Fill-Up Form is the tool's exactFillUpForm, spaces included.
        $this->assertSame("📩 Paki-fill out nalang po nito 👇👇: \n\n• Full Name:\n• Phone Number: \n• Complete Address:\n• Landmark (Ex: Malapit sa School):", GenerateTemplate::render($e['fill_up_form'], []));
    }

    public function test_S_456_1_a_rendered_main_flow_reads_as_the_house_style(): void
    {
        $b = self::offers()['current'];
        $out = GenerateTemplate::render(GenerateTemplates::get('main_flow'), self::vars($b, ['hook' => 'Grabe, ang linis ng sahig mo! Sa isang punas lang.']), GenerateTemplates::partials());
        $lines = explode("\n", $out);
        $this->assertSame('😱 ' . self::sans('GRABE, ANG LINIS NG SAHIG MO'), $lines[0]);
        $this->assertSame('', $lines[1]);
        $this->assertSame('PANALONG-PANALO KA SA PROMO NA ’TO!', $lines[2]);
        $this->assertSame('🔥 70% OFF TODAY ONLY 🔥', $lines[3]);
        $this->assertSame("❌ P\u{0336}r\u{0336}i\u{0336}c\u{0336}e\u{0336} B\u{0336}e\u{0336}f\u{0336}o\u{0336}r\u{0336}e\u{0336}:\u{0336} ₱\u{0336}3\u{0336}9\u{0336}9\u{0336} ❌", $lines[4]);
        $this->assertSame('👉 𝐍𝐎𝐖: ₱𝟏𝟏𝟖 𝐋𝐀𝐍𝐆, 𝟐 𝐏𝐂𝐒 𝐍𝐀!', $lines[6]);
        $this->assertContains('🚚 Plus Express Delivery', $lines);
        $this->assertContains('✅ Minimum Order: 2 PCS', $lines);
        $this->assertStringNotContainsString('₱80', $out, 'the house Main Flow holds the fee back');
    }

    public function test_S_456_1_filters_and_blocks_work_as_written(): void
    {
        $this->assertSame('𝗔𝗕𝗖 𝟭𝟮 ñ', GenerateTemplate::bold('ABC 12 ñ', 0x1D5D4, 0x1D5EE, 0x1D7EC));
        $this->assertSame('Grabe, ang linis', GenerateTemplate::punch('✨ Grabe, ang linis! Sobra', 10));
        $this->assertSame('one two three', GenerateTemplate::punch('one two three four five', 3));
        $this->assertSame('🔥 Hi', GenerateTemplate::bullet('Hi', 1));
        $this->assertSame('🧽 Hi', GenerateTemplate::bullet('🧽 Hi', 0));
        // A line of tags only that comes out empty is left out; a blank line in the template stays.
        $this->assertSame("A\n\nB", GenerateTemplate::render("A\n{{x}}\n\n{{#if y}}\nY\n{{/if}}\nB", ['x' => '', 'y' => '']));
        $this->assertSame("A\nY\nB", GenerateTemplate::render("A\n{{#if y&&!z}}\nY\n{{#else}}\nN\n{{/if}}\nB", ['y' => '1', 'z' => '']));
        $this->assertSame('x ✨ a', GenerateTemplate::render('x {{l|emoji|take:1}}', ['l' => ['a', 'b']]));
        $this->assertSame("• a\n• b", GenerateTemplate::render('{{l|strip:✅|dot}}', ['l' => ['✅ a', 'b']]));
        $this->assertSame('😱 𝗛𝗜', GenerateTemplate::render('{{#f upper|bold_sans|emoji_prefix:😱}}{{#if a}}{{a}}{{#else}}hi{{/if}}{{/f}}', []));
        // Plain mode replaces only the variables given, as the tool's finalText().
        $this->assertSame('A ₱1 {{Other}} {{#if x}}', GenerateTemplate::plain('A {{PRICING}} {{Other}} {{#if x}}', ['PRICING' => '₱1']));
        $this->assertNull(GenerateTemplate::problem(GenerateTemplates::get('main_flow')));
        $this->assertNotNull(GenerateTemplate::problem('{{#if a}}open'));
        $this->assertNotNull(GenerateTemplate::problem('{{a|shout}}'));
        $this->assertSame(['hook', 'product_hook', 'benefits', 'closing'], GenerateTemplate::slots(GenerateTemplates::get('main_flow')));
        $this->assertEqualsCanonicalizing(['hook', 'intro', 'product_line', 'bullets', 'cta'], GenerateTemplate::slots(GenerateTemplates::get('seq_1'), GenerateTemplates::partials()));
    }

    /**
     * Amendment 456-4: the house text's changes to the staff tool's, each one a variable that renders the tool's own words
     * for Likha and Incepxion: the assistant's name (Loop 3) and the raffle entry promise (Loop 1); and the customer's
     * name and details in the Loop 3 Form.
     */
    public const HOUSE_CHANGES = ['prompt_1' => ['Confirm the discounted promo price{{RAFFLE_ENTRY_POINT}}.' => 'Confirm the discounted promo price and raffle entry.'],
        'prompt_2' => [], 'prompt_3' => ['You are {{ASSISTANT_NAME}},' => 'You are Mae,', 'Ako po si {{ASSISTANT_NAME}},' => 'Ako po si Mae,']];

    /** The tool's Loop 3 Form with the customer's name and details (amendment 456-4 (3)). */
    private static function withCustomer(string $form): string
    {
        return strtr($form, ['Salamat po sa inyong order! 🎉' => 'Salamat po sa inyong order, {{first_name}}! 🎉',
            "📦 𝐎𝐑𝐃𝐄𝐑 𝐃𝐄𝐓𝐀𝐈𝐋𝐒\nPromo Price:" => "📦 𝐎𝐑𝐃𝐄𝐑 𝐃𝐄𝐓𝐀𝐈𝐋𝐒\n{{CXD}}\n\nPromo Price:",
            'Salamat po! Your order is now being processed' => 'Salamat po, {{first_name}}! Your order is now being processed',
            "Order Details 📦\nPromo Price:" => "Order Details 📦\n{{CXD}}\n\nPromo Price:"]);
    }

    public function test_S_456_6_the_loop_prompts_are_the_staff_tools_templates_byte_for_byte(): void
    {
        $tool = self::fixture('loop_templates.json');
        $keys = self::fixture('loop_keys.json');
        foreach (['loop1' => 'prompt_1', 'loop2' => 'prompt_2', 'loop3' => 'prompt_3'] as $lid => $key) {
            $this->assertSame(self::HASHES[$lid], hash('sha256', $tool[$lid]), 'the fixture is the tool\'s own text');
            // Amendment 456-4: byte for byte once its variables for the assistant and the raffle are the tool's words.
            $this->assertSame($tool[$lid], strtr(GenerateTemplates::file()['entries'][$key], self::HOUSE_CHANGES[$key]), $key);
            $extra = ['prompt_1' => ['RAFFLE_ENTRY_POINT'], 'prompt_2' => [], 'prompt_3' => ['ASSISTANT_NAME']][$key];
            $this->assertSame([...$keys[$lid], 'PURE_SELLING_LINE', 'PURE_QTY_RULE', ...$extra], GenerateTemplates::loopKeys($key));
            // No {{…}} in the prompt other than the tool's own variables for it.
            preg_match_all('/\{\{([^}]+)\}\}/', $tool[$lid], $m);
            $this->assertSame([], array_values(array_diff(array_unique($m[1]), $keys[$lid])), $key);
        }
        // The Flexible Offer and Pure Selling texts are the tool's flexibleTemplate() / pureTemplate() of the same text:
        // only the named pricing sections differ, every other line is the base text.
        $e = GenerateTemplates::file()['entries'];
        $this->assertStringContainsString('{{F_PRICING}} na lang po para sa {{BUNDLE_QTY}}', $e['prompt_1@flexible']);
        $this->assertStringNotContainsString('{{LowerPrice}} na lang po bawat isa', $e['prompt_1@flexible']);
        $this->assertStringContainsString("Promo Price Inquiry\nUser Query: “Magkano ang promo?”", $e['prompt_1@flexible']);
        $this->assertStringContainsString('{{PURE_SELLING_LINE}}', $e['prompt_1@pure']);
        $this->assertStringContainsString("PURE SELLING FORMAT:\n{{PURE_SELLING_LINE}}", $e['prompt_3@pure']);
        // The tool's last rewrite: every "Promo Price / Shipping_Fee / TOTAL" block becomes the selling line.
        $this->assertDoesNotMatchRegularExpression('/Promo Price: \{\{F_PRICING\}\}\r?\n\{\{Shipping_Fee\}\}\s*\r?\n𝐓𝐎𝐓𝐀𝐋: \{\{Upload_Price\}\}/u', $e['prompt_3@pure']);
        $this->assertArrayNotHasKey('prompt_2@pure', $e, 'the tool changes nothing in Loop 2 per mode');
        foreach (['prompt_1@flexible' => 'prompt_1', 'prompt_1@pure' => 'prompt_1', 'prompt_3@flexible' => 'prompt_3', 'prompt_3@pure' => 'prompt_3'] as $variant => $base) {
            $a = explode("\n", $e[$base]);
            $b = explode("\n", $e[$variant]);
            $this->assertSame(array_slice($a, 0, 5), array_slice($b, 0, 5), $variant);
            $this->assertSame(array_slice($a, -5), array_slice($b, -5), $variant);
        }
    }

    public function test_S_456_6_loop_2_has_the_flows_exit_phrase_so_no_exception_is_needed(): void
    {
        $p2 = GenerateTemplates::prompt('prompt_2', 'current');
        // The flow leaves Loop 2 on "Your order is all set" (n41); the house Loop 2 closes with it, word for word.
        $this->assertStringContainsString('“Thank you po! Your order is all set. We\'ll keep you updated. Have a great day! 😊”', $p2);
        $this->assertStringContainsString(\App\Services\Chatbot\GenerateRoles::EXIT_PHRASE, $p2);
        foreach (['prompt_1', 'prompt_3'] as $k) foreach (['current', 'flexible', 'pure'] as $mode) {
            $this->assertDoesNotMatchRegularExpression('/your\s+order\s+is\s+all\s+set|order\s+confirmed/i', GenerateTemplates::prompt($k, $mode), "$k $mode");
        }
    }
}
