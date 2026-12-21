<?php

namespace Tests\Feature\Chatblast;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Spec 450, the browser side in node (tests/js/call-global.cjs): the Generate form reads the new price shape back into
 * its options (and the old one still), and a change put in from Generate carries its token to Save only while the
 * draft still holds that exact value. Without node: skipped.
 */
class PageGenerate450ScriptTest extends TestCase
{
    private static ?bool $node = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (self::$node === null) {
            try {
                $probe = new Process(['node', '--version']);
                $probe->run();
                self::$node = $probe->isSuccessful();
            } catch (\Throwable $e) {
                self::$node = false;
            }
        }
        if (!self::$node) $this->markTestSkipped('skipped: node not found');
    }

    private function call(string $fn, mixed ...$args): mixed
    {
        $root = dirname(__DIR__, 3);
        $process = new Process(['node', $root . '/tests/js/call-global.cjs', 'CbGenerate', $root . '/public/js/chatbot-page-generate.js']);
        $process->setInput(json_encode([['fn' => $fn, 'args' => $args]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'node: ' . trim($process->getErrorOutput()));
        $out = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)[0];
        $this->assertArrayNotHasKey('error', $out, $fn . ': ' . ($out['error'] ?? ''));

        return $out['value'];
    }

    public function test_S_450_4_the_generate_form_reads_both_price_shapes_into_its_options(): void
    {
        $want = [['label' => '1 box', 'price' => '499'], ['label' => '2 boxes', 'price' => '899']];
        $this->assertSame($want, $this->call('pricesFrom', '₱499 - 1 box / ₱899 - 2 boxes'));
        $this->assertSame($want, $this->call('pricesFrom', '1 box - 499 / 2 boxes - ₱899'));
        $this->assertSame([['label' => 'Buy 1 Take 1 Promo', 'price' => '1,299']], $this->call('pricesFrom', '₱1,299 - Buy 1 Take 1 Promo'));
        $this->assertSame([], $this->call('pricesFrom', '499'));
        // Review fix: a label that ends in a number is still read as Generate's shape when the part starts with ₱.
        $this->assertSame([['label' => '1', 'price' => '499'], ['label' => '2', 'price' => '899']], $this->call('pricesFrom', '₱499 - 1 / ₱899 - 2'));
        $this->assertSame([['label' => 'Promo - 3', 'price' => '999']], $this->call('pricesFrom', '₱999 - Promo - 3'));
        // formFrom (the dialog's form from the page's values) uses it. Spec 456 (was: the price options): a page without a
        // saved Generate form starts in Current Setup with the first amount as the price per piece.
        $form = $this->call('formFrom', ['$fn' => 'function (k) { return k === "price" ? "₱499 - 1 box / ₱899 - 2 boxes" : (k === "quantity" ? "2" : ""); }'], null);
        $this->assertSame('current', $form['price_mode']);
        // Amendment 456-8: the saved price is the all-in COD, so it is never the price per piece (was '499'); a hint.
        $this->assertSame(['per_piece' => '', 'min_qty' => '2', 'shipping_fee' => '', 'offer' => ''], $form['current']);
        $this->assertSame('₱499', $form['page_price']);
        $this->assertArrayNotHasKey('prices', $form);
    }

    /** Spec 456: the form starts from the last Generate's saved form; the fee step is one the company may pick. */
    public function test_S_456_the_form_starts_from_the_saved_generate_form_and_the_companys_steps(): void
    {
        $saved = json_encode(['price_mode' => 'flexible', 'flexible' => ['item_price' => '299', 'shipping_fee' => '80', 'quantity' => '3', 'offer' => ''],
            'shipping_show' => 'loop_2', 'vars' => ['COURIER_NAME' => 'LBC'], 'images' => ['picture' => '0'], 'ai_details' => true, 'regular_price' => '₱599'], JSON_UNESCAPED_UNICODE);
        $val = ['$fn' => 'function (k) { return {gen_inputs: ' . json_encode($saved) . ', product_name: "Magic Mop", seq_3: "x"}[k] || ""; }'];
        $later = ['default_show' => 'loop_3', 'choices' => ['main_flow', 'loop_1', 'loop_2', 'loop_3']];
        $f = $this->call('formFrom', $val, null, $later);
        $this->assertSame(['flexible', 'loop_2', 'LBC', '0', true, '₱599', 'Magic Mop', 3], [$f['price_mode'], $f['shipping_show'], $f['vars']['COURIER_NAME'], $f['images']['picture'], $f['ai_details'], $f['regular_price'], $f['product_name'], $f['steps']]);
        $this->assertTrue($this->call('hasPrice', $f));
        // A company fixed to the Main Flow: a saved later step is not kept.
        $f = $this->call('formFrom', $val, null, ['default_show' => 'main_flow', 'choices' => ['main_flow']]);
        $this->assertSame('main_flow', $f['shipping_show']);
        // No company settings known (bulk Generate): the site picks its default.
        $this->assertSame('', $this->call('formFrom', ['$fn' => 'function () { return ""; }'], null)['shipping_show']);
        $this->assertFalse($this->call('hasPrice', ['price_mode' => 'current', 'current' => ['per_piece' => '59', 'min_qty' => '2', 'shipping_fee' => '']]));
        $this->assertSame([], $this->call('inputsFrom', 'not json'));
    }

    /**
     * Amendment 456-6: the form is painted before the company's steps arrive, with a read-only "Main Flow" placeholder.
     * Once they arrive, the fee step is the saved one if the company may pick it, else the company's default: never the
     * placeholder's Main Flow.
     */
    public function test_S_456_6_the_fee_step_on_arrival_is_the_saved_one_or_the_companys_default(): void
    {
        $later = ['default_show' => 'loop_3', 'choices' => ['main_flow', 'loop_1', 'loop_2', 'loop_3']];
        $fixed = ['default_show' => 'main_flow', 'choices' => ['main_flow']];
        // Likha with no saved step (formFrom before the steps arrive gives ''): Loop 3.
        $this->assertSame('', $this->call('formFrom', ['$fn' => 'function () { return ""; }'], null)['shipping_show']);
        $this->assertSame('loop_3', $this->call('arrivedShow', '', $later));
        // A page's saved Loop 2 stays Loop 2.
        $val = ['$fn' => 'function (k) { return k === "gen_inputs" ? ' . json_encode(json_encode(['shipping_show' => 'loop_2'])) . ' : ""; }'];
        $this->assertSame('loop_2', $this->call('formFrom', $val, null)['shipping_show']);
        $this->assertSame('loop_2', $this->call('arrivedShow', 'loop_2', $later));
        $this->assertSame('main_flow', $this->call('arrivedShow', 'main_flow', $later), 'a saved Main Flow is the team\'s choice');
        // A company fixed to the Main Flow stays Main Flow, whatever was saved.
        $this->assertSame('main_flow', $this->call('arrivedShow', 'loop_2', $fixed));
        $this->assertSame('main_flow', $this->call('arrivedShow', '', $fixed));
        $this->assertSame('loop_3', $this->call('arrivedShow', 'nonsense', $later));
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/public/js/chatbot-page-generate.js');
        // The handler keeps the step from before the read and sets it after; read() never takes the placeholder select.
        $this->assertStringContainsString("var show = form.shipping_show;\n        if (state === 'form') read();\n        offer = r.data.generate_offer;\n        form.shipping_show = arrivedShow(show, offer);", $src);
        $this->assertStringContainsString("if (!offer && e.dataset.gf === 'shipping_show') return;", $src);
        $this->assertStringNotContainsString("if ((offer.choices || []).indexOf(form.shipping_show) === -1) form.shipping_show = offer.default_show;", $src);
    }

    /**
     * Amendment 456-7 (6): bulk Generate never sends a page that is sure to be refused. A page with a saved Generate
     * form (gen_inputs) starts from it; a page without one is skipped with the reason.
     */
    public function test_S_456_7_6_bulk_skips_a_page_without_a_saved_form_and_starts_from_the_saved_one(): void
    {
        $val = fn (array $v) => ['$fn' => 'function (k) { return (' . json_encode($v, JSON_UNESCAPED_UNICODE) . ')[k] || ""; }'];
        $old = ['product_name' => 'Magic Mop', 'price' => '₱499 - 1 box', 'quantity' => '1'];
        $f = $this->call('formFrom', $val($old), null);
        $this->assertSame('Open Generate on this page once to set its price mode.', $this->call('bulkSkip', $f, $old));
        $saved = json_encode(['price_mode' => 'current', 'current' => ['per_piece' => '59', 'min_qty' => '2', 'shipping_fee' => '80', 'offer' => ''], 'shipping_show' => 'loop_2'], JSON_UNESCAPED_UNICODE);
        $now = $old + ['gen_inputs' => $saved];
        $f = $this->call('formFrom', $val($now), null);
        $this->assertSame(['current', '59', 'loop_2'], [$f['price_mode'], $f['current']['per_piece'], $f['shipping_show']]);
        $this->assertSame('', $this->call('bulkSkip', $f, $now));
        // Saved but without a price or a name: the old reason.
        $f = $this->call('formFrom', $val(['gen_inputs' => $saved]), null);
        $this->assertSame('Fill in the product name and price first (open the page, then Generate).', $this->call('bulkSkip', $f, ['gen_inputs' => $saved]));
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/public/js/chatbot-page-generate.js');
        $this->assertStringContainsString("var why = bulkSkip(form, v.data.values || {});\n        if (why) { r.state = 'skipped'; r.note = why; paint(); next(i + 1); return; }", $src);
    }

    /**
     * Amendment 456-8: a page's saved price is the all-in COD (item + shipping). A page without a saved Generate form
     * never prefills the item price from it, so the fee cannot be added twice; the form shows it as a hint. The review
     * shows the COD before and after.
     */
    public function test_S_456_8_the_all_in_price_is_a_hint_never_the_item_price(): void
    {
        $val = ['$fn' => 'function (k) { return {price: "₱139 - 1 pc", quantity: "1", promo: "1 PC PROMO", product_name: "Mini Fan"}[k] || ""; }'];
        $f = $this->call('formFrom', $val, null);
        $this->assertSame(['', '1', ''], [$f['current']['per_piece'], $f['current']['min_qty'], $f['current']['shipping_fee']]);
        $this->assertSame(['', ''], [$f['flexible']['item_price'], $f['pure']['promo_price']]);
        $this->assertSame('₱139', $f['page_price']);
        $this->assertFalse($this->call('hasPrice', $f), 'the price fields are required');
        // With a saved form the saved amounts are used, as before.
        $saved = ['$fn' => 'function (k) { return {price: "₱139 - 1 pc", gen_inputs: ' . json_encode(json_encode(['price_mode' => 'current', 'current' => ['per_piece' => '99', 'min_qty' => '1', 'shipping_fee' => '40', 'offer' => '']])) . '}[k] || ""; }'];
        $this->assertSame('99', $this->call('formFrom', $saved, null)['current']['per_piece']);
        // The COD of the review, before and after.
        $this->assertSame(['was' => '₱139', 'new' => '₱139', 'changed' => false], $this->call('codChange', [['key' => 'price', 'was' => '₱139 - 1 pc', 'new' => '₱139 - 1 PC PROMO']]));
        $this->assertSame(['was' => '₱139', 'new' => '₱179', 'changed' => true], $this->call('codChange', [['key' => 'price', 'was' => '₱139 - 1 pc', 'new' => '₱179 - 1 PC PROMO']]));
        $this->assertNull($this->call('codChange', [['key' => 'seq_1', 'was' => 'a', 'new' => 'b']]));
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/public/js/chatbot-page-generate.js');
        $this->assertStringContainsString("'Current price on this page: ' + esc(form.page_price) + ' (all-in, used as COD). Type the item price and the shipping fee: the COD becomes their total.'", $src);
        $this->assertStringContainsString("'The COD changes from ' + esc(cod.was) + ' to ' + esc(cod.new) + '. Check the price before you Save.'", $src);
        $this->assertStringContainsString("'COD stays ' + esc(cod.new) + '.'", $src);
    }

    /** Amendment 456-7 (1, 2): Pure Selling's promo price is an amount and its quantity its own field (default 1). */
    public function test_S_456_7_pure_selling_has_an_amount_and_a_quantity(): void
    {
        $f = $this->call('formFrom', ['$fn' => 'function () { return ""; }'], null);
        $this->assertSame('1', $f['pure']['quantity']);
        $pure = fn (string $price) => ['price_mode' => 'pure', 'pure' => ['promo_price' => $price, 'quantity' => '1']];
        $this->assertTrue($this->call('hasPrice', $pure('₱1,299')));
        $this->assertFalse($this->call('hasPrice', $pure('Buy 1 Take 1 ₱299')), 'free text with a digit is not a price');
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/public/js/chatbot-page-generate.js');
        $this->assertStringContainsString("['quantity', 'Quantity per order', '1']", $src);
        $this->assertStringContainsString("['promo_price', 'Promo price, an amount (what the customer pays)', '299']", $src);
    }

    /** Spec 456: every field Generate wrote is listed (an unchanged one too); never an empty or failed one. */
    public function test_S_456_the_dialog_lists_every_field_and_select_all_ticks_all_but_the_teams_own(): void
    {
        $rows = [['key' => 'a', 'new' => 'x', 'was' => 'x', 'error' => null], ['key' => 'b', 'new' => 'y', 'was' => 'z', 'error' => null, 'hand' => true],
            ['key' => 'c', 'new' => '', 'was' => 'z', 'error' => 'Not uploaded'], ['key' => 'd', 'new' => '', 'was' => '', 'error' => null]];
        $this->assertSame(['a', 'b'], array_column($this->call('listed', $rows), 'key'));
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/public/js/chatbot-page-generate.js');
        // Amendment 456-4: but the team's own values Generate never wrote (keep), as 421b-2.
        $this->assertStringContainsString("if (t.closest('[data-gall]')) { var mass = shown().filter(function (f) { return !f.keep; }),", $src);
        $this->assertStringContainsString('Same as now', $src);
        $this->assertStringContainsString('data-gregen=', $src);
        // The fee step is read-only for a company fixed to the Main Flow.
        $this->assertStringContainsString("This company shows the shipping fee in the Main Flow (set by the platform).", $src);
    }

    public function test_S_450_7_a_change_from_generate_carries_its_token_only_while_the_value_is_unchanged(): void
    {
        $gen = ['value' => 'Prompt from Generate', 'token' => str_repeat('a', 32)];
        $this->assertSame(['value' => 'Prompt from Generate', 'was' => '', 'generate' => str_repeat('a', 32)], $this->call('changeFor', 'Prompt from Generate', '', $gen));
        $this->assertSame(['value' => 'Prompt from Generate, edited', 'was' => ''], $this->call('changeFor', 'Prompt from Generate, edited', '', $gen));
        $this->assertSame(['value' => 'Typed', 'was' => 'Old'], $this->call('changeFor', 'Typed', 'Old', null));
    }

    public function test_S_450_8_use_asks_before_it_replaces_values_written_by_hand(): void
    {
        $this->assertSame('Replace 2 values written by hand (Prompt 1, Price) with what Generate wrote?', $this->call('handAsk', ['Prompt 1', 'Price']));
        $this->assertSame('Replace 1 value written by hand (Prompt 1) with what Generate wrote?', $this->call('handAsk', ['Prompt 1']));
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/public/js/chatbot-page-generate.js');
        // Use asks first. Spec 456 (was: Select all left the hand-written rows as they are): Select all ticks every field.
        $this->assertStringContainsString('if (hand.length && !window.confirm(handAsk(', $src);
        $this->assertStringNotContainsString("var mass = changed().filter(function (f) { return !f.hand; })", $src);
    }
}
