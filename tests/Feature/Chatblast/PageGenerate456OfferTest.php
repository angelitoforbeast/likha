<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\GenerateOffer;
use App\Services\Chatbot\GenerateTemplate;
use App\Services\Chatbot\GenerateTemplates;
use Illuminate\Support\Facades\DB;

/**
 * Spec 456: the price modes (Current Setup, Flexible Offer, Pure Selling) give the staff tool's variables, so the texts,
 * the Loop 3 total and the COD amount agree; and where the shipping fee first shows (amendments 456-1..3).
 */
class PageGenerate456OfferTest extends ChatblastTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_21_456000_seed_generate_shipping_display.php';

    private static function form(array $over = []): array
    {
        return array_replace_recursive(['product_name' => 'Magic Mop', 'selling_points' => 'Madaling pigain', 'who_buys' => 'Nanay',
            'price_mode' => 'current', 'current' => ['per_piece' => '59', 'min_qty' => '2', 'shipping_fee' => '80', 'offer' => ''],
            'regular_price' => '₱399',
            // Amendment 456-4: a public company types its own rules (here the house wording); the house companies have them.
            'vars' => GenerateOffer::houseDefaults()], $over);
    }

    private function later(string $co): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => GenerateOffer::settingKey($co)], ['value' => 'later']);
    }

    /** @return array<string, string> every templated text of the offer, as Generate writes it */
    private static function texts(array $offer, array $form): array
    {
        $e = GenerateTemplates::entries();
        $p = GenerateTemplates::partials();
        $v = GenerateOffer::messageVars($offer, $form);
        $out = [];
        foreach (['main_flow', 'main_flow_2', 'loop_3_form'] as $k) $out[$k] = GenerateTemplate::render($e[$k], $v, $p);
        for ($i = 1; $i <= 20; $i++) $out['seq_' . $i] = GenerateTemplate::render($e['seq_' . $i], $v + ['default_cta' => GenerateTemplates::defaultCta($i)], $p);
        for ($n = 1; $n <= 3; $n++) $out['prompt_' . $n] = GenerateOffer::prompt($offer, $n);

        return $out;
    }

    /** Whether a text states the ₱80 fee (plain or in the bold letters of the Main Flow). */
    private static function statesFee(string $text): bool
    {
        return str_contains($text, '₱80') || str_contains($text, GenerateTemplate::bold('₱80', 0x1D400, 0x1D41A, 0x1D7CE));
    }

    public function test_S_456_3_current_setup_texts_loop_3_total_and_cod_agree(): void
    {
        $offer = GenerateOffer::of(self::form(), 'likha');
        $this->assertSame('₱198 - 2 PCS PROMO', $offer['price'], 'COD = ₱59 x 2 + ₱80');
        $this->assertSame('2', $offer['quantity']);
        $this->assertSame(['₱59', '2', '₱118', '₱118 for 2 pcs', '₱198', 'Shipping Fee: ₱80', '2 pcs', '2 PCS PROMO'],
            [$offer['vars']['LowerPrice'], $offer['vars']['Quantity'], $offer['vars']['F_PRICING'], $offer['vars']['PRICING'], $offer['vars']['Upload_Price'], $offer['vars']['Shipping_Fee'], $offer['vars']['BUNDLE_QTY'], $offer['vars']['CF_BUNDLE']]);
        $t = self::texts($offer, self::form());
        $this->assertStringContainsString("Promo Price: ₱118 + ₱80 Shipping Fee\nHandling Fee: FREE\nInsurance Fee: FREE\nTOTAL: ₱198", $t['loop_3_form']);
        $this->assertStringContainsString("Shipping Fee: ₱80\n𝐓𝐎𝐓𝐀𝐋: ₱198 (COD)", $t['prompt_3']);
        $this->assertStringContainsString('₱59 na lang po bawat isa, minimum of 2 pcs.', $t['prompt_1']);
        // Amendment 456-4 (3): only the flow's own {{first_name}} and {{CXD}} of the Loop 3 Form, filled when it is sent.
        foreach ($t as $k => $text) $this->assertDoesNotMatchRegularExpression('/\{\{[A-Za-z_]+\}\}/', str_replace(['{{first_name}}', '{{CXD}}'], '', $text), $k . ' has no variable left');
        // ShopDetails reads the COD from the first amount of the Price field.
        $this->assertSame(198.0, GenerateOffer::money($offer['price']));
    }

    public function test_S_456_3_flexible_offer_uses_the_tools_flexible_prompts_and_total(): void
    {
        $form = self::form(['price_mode' => 'flexible', 'flexible' => ['item_price' => '299', 'shipping_fee' => '80', 'quantity' => '3', 'offer' => 'Buy 2 Take 1']]);
        $this->assertSame([], GenerateOffer::errors($form, 'likha'));
        $offer = GenerateOffer::of($form, 'likha');
        $this->assertSame('₱379 - Buy 2 Take 1', $offer['price']);
        $this->assertSame('', $offer['basics']['per_piece'], 'no price per piece in a Flexible Offer');
        $t = self::texts($offer, $form);
        $this->assertStringContainsString('₱299 na lang po para sa 3 pcs', $t['prompt_1']);
        $this->assertStringContainsString("Promo Price: ₱299 for 3 pcs\nShipping Fee: ₱80\n𝐓𝐎𝐓𝐀𝐋: ₱379 (COD)", $t['prompt_3']);
        $this->assertStringContainsString('TOTAL: ₱379', $t['loop_3_form']);
        $this->assertStringNotContainsString('bawat isa', $t['main_flow']);
    }

    public function test_S_456_3_pure_selling_is_free_shipping_everywhere(): void
    {
        $form = self::form(['price_mode' => 'pure', 'pure' => ['promo_price' => '499', 'offer' => 'BUY 1 TAKE 1', 'bundle' => '2 pcs']]);
        $this->assertSame([], GenerateOffer::errors($form, 'likha'));
        $offer = GenerateOffer::of($form, 'likha');
        $this->assertSame('₱499 - BUY 1 TAKE 1', $offer['price']);
        $this->assertSame('BUY 1 TAKE 1 for ₱499 FREE SHIPPING po.', $offer['vars']['PURE_SELLING_LINE']);
        $t = self::texts($offer, $form);
        $this->assertStringContainsString('💰 𝐓𝐎𝐓𝐀𝐋: ₱499', $t['loop_3_form']);
        $this->assertStringContainsString('Shipping Fee: FREE', $t['loop_3_form']);
        $this->assertStringContainsString("PURE SELLING FORMAT:\nBUY 1 TAKE 1 for ₱499 FREE SHIPPING po.", $t['prompt_3']);
        $this->assertStringContainsString('🚚 FREE SHIPPING FEE NA!', $t['main_flow']);
    }

    public function test_S_456_3_a_form_with_a_missing_price_is_refused(): void
    {
        $this->assertSame(['price_mode'], array_keys(GenerateOffer::errors(['product_name' => 'X'], 'likha')));
        $this->assertSame(['per_piece', 'min_qty', 'shipping_fee'], array_keys(GenerateOffer::errors(self::form(['current' => ['per_piece' => 'abc', 'min_qty' => '0', 'shipping_fee' => '-1']]), 'likha')));
        $this->assertSame('Enter item price and shipping fee (0 or higher), and a whole quantity of at least 1.', GenerateOffer::errors(self::form(['price_mode' => 'flexible']), 'likha')['flexible']);
        $this->assertArrayHasKey('promo_price', GenerateOffer::errors(self::form(['price_mode' => 'pure', 'pure' => ['promo_price' => 'libre']]), 'likha'));
    }

    // ---- Amendments 456-1..3: where the fee first shows ----

    /**
     * Likha, one test per choice: before the chosen step no part prints the amount; from it on every part does; the Loop
     * 3 Form TOTAL always does.
     */
    private function assertFeeFrom(string $show, array $expect): void
    {
        $this->later('likha');
        $form = self::form(['shipping_show' => $show]);
        $this->assertSame([], GenerateOffer::errors($form, 'likha'));
        $offer = GenerateOffer::of($form, 'likha');
        $this->assertSame($show, $offer['show']);
        $this->assertSame('₱198 - 2 PCS PROMO', $offer['price'], 'the COD never changes with the choice');
        $t = self::texts($offer, $form);
        $this->assertTrue(self::statesFee($t['loop_3_form']), 'the Loop 3 Form TOTAL always shows the fee');
        $this->assertStringContainsString('TOTAL: ₱198', $t['loop_3_form']);
        $this->assertSame($expect['main_flow'], self::statesFee($t['main_flow']), 'main_flow');
        $this->assertSame($expect['main_flow'], self::statesFee($t['main_flow_2']), 'main_flow_2');
        $seqs = array_filter($t, fn ($k) => str_starts_with($k, 'seq_'), ARRAY_FILTER_USE_KEY);
        $this->assertSame($expect['main_flow'], (bool) array_filter($seqs, fn ($x) => self::statesFee($x)), 'the follow-ups');
        foreach ([1, 2, 3] as $n) $this->assertSame($expect['prompt_' . $n], self::statesFee($t['prompt_' . $n]), 'prompt_' . $n);
        if ($expect['prompt_1']) $this->assertStringContainsString('minimum of 2 pcs. Plus ₱80 shipping fee po. Promo price', $t['prompt_1']);
        else $this->assertStringContainsString('minimum of 2 pcs. Plus Express Delivery fee lang po. Promo price', $t['prompt_1']);
        if ($expect['main_flow']) {
            $this->assertStringContainsString('🚚 TOTAL: ₱198 (COD)', $t['main_flow']);
            foreach ($seqs as $k => $x) if (str_contains($x, '₱59 LANG BAWAT ISA')) $this->assertStringContainsString('₱59 LANG BAWAT ISA! + ₱80 shipping fee', $x, $k);
        } else {
            $this->assertStringContainsString('🚚 Plus Express Delivery', $t['main_flow']);
        }
    }

    public function test_S_456_3_likha_fee_from_the_main_flow(): void
    {
        $this->assertFeeFrom('main_flow', ['main_flow' => true, 'prompt_1' => true, 'prompt_2' => true, 'prompt_3' => true]);
    }

    public function test_S_456_3_likha_fee_from_loop_1(): void
    {
        $this->assertFeeFrom('loop_1', ['main_flow' => false, 'prompt_1' => true, 'prompt_2' => true, 'prompt_3' => true]);
    }

    public function test_S_456_3_likha_fee_from_loop_2(): void
    {
        $this->assertFeeFrom('loop_2', ['main_flow' => false, 'prompt_1' => false, 'prompt_2' => true, 'prompt_3' => true]);
    }

    public function test_S_456_3_likha_fee_from_loop_3_the_default(): void
    {
        $this->assertFeeFrom('loop_3', ['main_flow' => false, 'prompt_1' => false, 'prompt_2' => false, 'prompt_3' => true]);
        $this->assertSame('loop_3', GenerateOffer::of(self::form(), 'likha')['show'], 'no choice on the form: Loop 3');
    }

    public function test_S_456_3_a_company_not_allowed_is_fixed_to_the_main_flow_and_a_later_choice_is_refused(): void
    {
        $this->later('likha');
        $this->assertSame(['main_flow' => 'Main Flow'], GenerateOffer::choices('acme'));
        $this->assertSame('main_flow', GenerateOffer::defaultShow('acme'));
        foreach (['loop_1', 'loop_2', 'loop_3'] as $show) {
            $this->assertSame('This company shows the shipping fee in the Main Flow: the fee cannot be held back to a later step.',
                GenerateOffer::errors(self::form(['shipping_show' => $show]), 'acme')['shipping_show'] ?? null, $show);
        }
        $this->assertSame([], GenerateOffer::errors(self::form(['shipping_show' => 'main_flow']), 'acme'));
        $offer = GenerateOffer::of(self::form(), 'acme');
        $this->assertSame('main_flow', $offer['show']);
        $t = self::texts($offer, self::form());
        $this->assertStringContainsString('🚚 TOTAL: ₱198 (COD)', $t['main_flow'], 'a new company\'s Main Flow with a fee shows the amount');
        $this->assertArrayHasKey('shipping_show', GenerateOffer::errors(self::form(['shipping_show' => 'loop_9']), 'likha'));
        // A plain (unscoped) row never lets the hold-back reach another company.
        DB::table('app_settings')->insert(['key' => GenerateOffer::SETTING, 'value' => 'later']);
        $this->assertSame(GenerateOffer::UPFRONT, GenerateOffer::display('acme'));
    }

    public function test_S_456_2_the_migration_lets_likha_and_incepxion_pick_and_keeps_an_admins_value(): void
    {
        DB::table('app_settings')->insert(['key' => GenerateOffer::settingKey('incepxion'), 'value' => 'upfront']);
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => [self::MIGRATION]]);
        $this->assertSame(GenerateOffer::LATER, GenerateOffer::display('likha'));
        $this->assertSame(GenerateOffer::UPFRONT, GenerateOffer::display('incepxion'), 'a value already there is kept');
        $this->assertSame(GenerateOffer::UPFRONT, GenerateOffer::display('acme'));
        $this->assertSame(4, count(GenerateOffer::choices('likha')));
        (include base_path(self::MIGRATION))->up();
        $this->assertSame(2, DB::table('app_settings')->where('key', 'like', 'company.%.generate.shipping_display')->count(), 'a second run writes nothing');
        $this->assertNull(GenerateOffer::setDisplay('acme', 'later'));
        $this->assertSame(GenerateOffer::LATER, GenerateOffer::display('acme'));
        $this->assertNotNull(GenerateOffer::setDisplay('acme', 'sometimes'));
    }
}
