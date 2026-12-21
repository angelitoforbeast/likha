<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\GenerateOffer;
use App\Services\Chatbot\GenerateSlots;
use App\Services\Chatbot\GenerateTemplates;
use App\Services\Chatbot\PageGenerate;
use App\Services\Chatbot\PageGenerateAi;
use App\Services\Chatbot\ShopDetails;
use App\Support\Company;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Amendment 456-7 (the reviewer's decisions after an independent review): Pure Selling's promo price is a clean amount
 * and its quantity its own field; a fee held back to a later step never reaches a text written before it (the AI's
 * comment replies and own fields included); the forbidden list also catches "P299", bare amounts next to price words
 * and shipping phrases; a shipping fee of 0 is free shipping; templates are measured in bytes; the company's shipping
 * setting is read once per request. The AI is a fake.
 */
class PageGenerate456ReviewTest extends ChatblastTestCase
{
    /** @var array<int, array{system: string, user: string}> */
    public array $asked = [];
    /** What the fake AI writes for the main call's texts, by key (default 'Salamat po {name}!'). */
    public array $texts = [];

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => ['database/migrations/2026_11_12_100000_add_source_to_page_settings.php']]);
        Queue::fake();
        $this->page('Page Uno', '1001');
        $test = $this;
        $this->app->instance(PageGenerateAi::class, new class($test) extends PageGenerateAi {
            public function __construct(private PageGenerate456ReviewTest $test)
            {
            }

            public function choice(string $page): array
            {
                return ['openai', 'gpt-4.1-mini'];
            }

            public function ask(string $page, string $system, string $user): array
            {
                $this->test->asked[] = compact('system', 'user');
                $base = ['ok' => true, 'provider' => 'openai', 'model' => 'gpt-4.1-mini', 'tokens_in' => 100, 'tokens_out' => 100];
                if (str_contains($system, 'CONTENT SLOTS')) return $base + ['answer' => ['slots' => []]];
                if (str_contains($system, 'PRODUCT-DETAIL AUTOFILL')) return $base + ['answer' => []];
                [$texts] = array_pad(explode('Pictures to word:', $user), 2, '');
                preg_match_all('/^- ([a-z0-9_]+):/m', $texts, $t);
                $out = [];
                foreach ($t[1] as $k) $out[$k] = $this->test->texts[$k] ?? 'Salamat po {name}!';

                return $base + ['answer' => ['texts' => $out, 'images' => []]];
            }
        });
        Http::swap(new Factory());
        Http::preventStrayRequests();
        config(['services.image_host.key' => null]);
        $this->actingAs($this->user());
    }

    private static function form(array $over = []): array
    {
        return array_replace(['product_name' => 'Magic Mop', 'item_name' => 'MAGIC MOP', 'product_photos' => [], 'selling_points' => 'Madaling pigain',
            'who_buys' => 'Nanay', 'language' => 'Taglish', 'regular_price' => '₱399', 'vars' => GenerateOffer::houseDefaults(),
            'price_mode' => 'current', 'current' => ['per_piece' => '59', 'min_qty' => '2', 'shipping_fee' => '80', 'offer' => '']], $over);
    }

    private static function pure(array $o): array
    {
        return self::form(['price_mode' => 'pure', 'pure' => $o + ['promo_price' => '₱299', 'offer' => 'BUY 1 TAKE 1', 'bundle' => '', 'per_piece' => '', 'qty_rule' => '', 'selling_line' => '']]);
    }

    private function later(): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => GenerateOffer::settingKey(Company::current())], ['value' => 'later']);
        GenerateOffer::forget();
    }

    /** @return array<string, array> the result's fields by key */
    private function generate(array $form): array
    {
        $token = $this->postJson('/chatbot/pages-api/generate', ['page' => '1001', 'form' => $form])->assertOk()->json('token');
        $r = $this->getJson('/chatbot/pages-api/generate-status?token=' . $token)->assertOk()->json();
        $this->assertSame('done', $r['state'], json_encode($r));

        return collect($r['fields'])->keyBy('key')->all();
    }

    // ---- 1. Pure Selling: the promo price is a clean amount ----

    public function test_S_456_7_1_the_pure_promo_price_is_an_amount_and_the_cod_always_parses(): void
    {
        foreach (['Buy 1 Take 1 ₱299', '₱299 only', 'two hundred', '₱0', ''] as $bad) {
            $this->assertArrayHasKey('promo_price', GenerateOffer::errors(self::pure(['promo_price' => $bad])), $bad);
        }
        $this->assertStringContainsString('Type the promo price as an amount', GenerateOffer::errors(self::pure(['promo_price' => 'Buy 1 Take 1 ₱299']))['promo_price']);
        foreach (['299' => '₱299', '₱299' => '₱299', '₱1,299' => '₱1,299', '1299.50' => '₱1,299.5', ' ₱ 1,299 ' => '₱1,299'] as $typed => $amount) {
            $f = self::pure(['promo_price' => $typed]);
            $this->assertSame([], GenerateOffer::errors($f), $typed);
            $o = GenerateOffer::of($f);
            $this->assertSame($amount . ' - BUY 1 TAKE 1', $o['price'], $typed);
            $this->assertSame($amount, ShopDetails::price($o['price']), "$typed: SHOP DETAILS reads the COD");
        }
        // The % OFF uses that amount: ₱598 against ₱299 is 50%, never a digit of the offer's text.
        $f = self::pure(['promo_price' => '₱299', 'offer' => 'BUY 1 TAKE 1']) + ['regular_price' => '₱598'];
        $f['regular_price'] = '₱598';
        $this->assertSame('50', GenerateOffer::messageVars(GenerateOffer::of($f), $f)['discount']);
    }

    // ---- 2. Pure Selling: the quantity is its own field ----

    public function test_S_456_7_2_the_pure_quantity_is_its_own_field_not_a_digit_of_the_bundle(): void
    {
        $o = GenerateOffer::of(self::pure(['bundle' => 'BUY 1 TAKE 1', 'quantity' => '2']));
        $this->assertSame(['2', '2 PCS'], [$o['quantity'], $o['basics']['qty_label']], 'BUY 1 TAKE 1 is 2 pieces when the quantity says so');
        $o = GenerateOffer::of(self::pure(['bundle' => '3 pcs']));
        $this->assertSame(['1', '1 PC'], [$o['quantity'], $o['basics']['qty_label']], 'no quantity typed: 1, never the bundle\'s digit');
        $this->assertSame('1', GenerateOffer::of(self::pure(['quantity' => '']))['quantity']);
        foreach (['0', 'two', '1.5', '-2'] as $bad) $this->assertArrayHasKey('quantity', GenerateOffer::errors(self::pure(['quantity' => $bad])), $bad);
        $this->assertSame('Type the quantity per order: a whole number of at least 1.', GenerateOffer::errors(self::pure(['quantity' => '0']))['quantity']);
        // Saved with the form.
        $this->assertSame('2', PageGenerate::savedForm(self::pure(['quantity' => '2']))['pure']['quantity']);
    }

    // ---- 3. A fee held back is never in a text written before its step ----

    public function test_S_456_7_3_the_main_call_gets_the_price_without_a_held_back_fee_and_its_texts_are_checked(): void
    {
        $this->later();
        $this->texts = ['comment_pm' => 'Hi {name}! ₱198 na po with shipping, COD!', 'comment_reply_1' => 'Check inbox po! 198 lang lahat-lahat', 'comment_reply_2' => 'Plus ₱80 shipping fee po',
            'comment_reply_3' => 'Check inbox po, ₱118 lang para sa 2!'];
        $f = $this->generate(self::form(['shipping_show' => 'loop_3']));
        $q = collect($this->asked)->first(fn ($a) => str_contains($a['user'], 'Texts to write:'));
        $this->assertStringContainsString('Price: ₱118 for 2 PCS (COD; the shipping fee is added later: never state a shipping fee amount or a total with it)', $q['user']);
        $this->assertStringNotContainsString('₱198', $q['user']);
        foreach (['comment_pm', 'comment_reply_1', 'comment_reply_2'] as $k) {
            $this->assertSame('', $f[$k]['new'], $k);
            $this->assertSame('The AI stated the shipping fee before Loop 3: Regenerate it.', $f[$k]['error'], $k);
        }
        $this->assertSame('Check inbox po, ₱118 lang para sa 2!', $f['comment_reply_3']['new'], 'the price without the fee is fine');
        $this->assertNull($f['comment_reply_3']['error']);

        // From the Main Flow on the fee is everywhere: the total and the fee may be written.
        $this->asked = [];
        $f = $this->generate(self::form(['shipping_show' => 'main_flow']));
        $q = collect($this->asked)->first(fn ($a) => str_contains($a['user'], 'Texts to write:'));
        $this->assertStringContainsString('Price: ₱198 for 2 PCS (COD, shipping included)', $q['user']);
        $this->assertSame('Hi {name}! ₱198 na po with shipping, COD!', $f['comment_pm']['new']);
    }

    public function test_S_456_7_3_the_fee_check_reads_amounts_in_every_shape(): void
    {
        $this->later();
        $o = GenerateOffer::of(self::form(['shipping_show' => 'loop_1']));
        foreach (['₱198 lahat', 'P198 po', 'Php 198', 'total 198 po', '₱80 shipping', 'shipping fee 80 lang', 'SF: 80', '80 pesos shipping', '₱ 198.00'] as $t) {
            $this->assertTrue(GenerateOffer::leaksFee($t, $o), $t);
        }
        foreach (['₱118 lang para sa 2', 'Order na po!', '80% ng customers', '2 PCS PROMO', '₱59 bawat isa'] as $t) $this->assertFalse(GenerateOffer::leaksFee($t, $o), $t);
        $this->assertFalse(GenerateOffer::leaksFee('₱198 lahat', GenerateOffer::of(self::form(['shipping_show' => 'main_flow']))), 'shown from the Main Flow');
        $this->assertFalse(GenerateOffer::leaksFee('₱299', GenerateOffer::of(self::pure([]))), 'free shipping has no fee to hide');
    }

    // ---- 4. The forbidden list ----

    public function test_S_456_7_4_the_forbidden_list_catches_every_price_and_shipping_shape(): void
    {
        foreach (['Sulit sa P299!', 'P 299 lang', 'Php 299', 'php299', '299 lang po', '299 na lang', 'only 299', 'for 1,299', 'Libreng padala!', 'free delivery po',
            'May shipping', 'libreng delivery', 'delivery fee'] as $t) {
            $this->assertTrue(GenerateSlots::forbidden($t), $t);
        }
        foreach (['Isang pindot lang', 'Tatlong lakas ng hangin', '24 oras na presko', 'Presko na po', 'Pang-araw-araw'] as $t) $this->assertFalse(GenerateSlots::forbidden($t), $t);
        // A slot that breaks it is dropped (the template's fallback is used).
        $this->assertSame('', GenerateSlots::clean('main_flow', ['hook' => 'Sulit na sulit, 299 na lang!'])['hook']);
        // The details filter too.
        $d = GenerateSlots::details(['fields' => ['PRODUCT_DESCRIPTION' => 'Matibay na mop, P299 lang', 'PRODUCT_USES' => 'May libreng padala', 'PRODUCT_FEATURE' => 'Pigain gamit ang paa']],
            ['PRODUCT_DESCRIPTION', 'PRODUCT_USES', 'PRODUCT_FEATURE']);
        $this->assertSame(['PRODUCT_FEATURE' => 'Pigain gamit ang paa'], $d);
    }

    // ---- 5. A fee of 0 is free shipping ----

    public function test_S_456_7_5_a_shipping_fee_of_zero_is_free_shipping(): void
    {
        foreach (['current' => self::form(['current' => ['per_piece' => '59', 'min_qty' => '2', 'shipping_fee' => '0', 'offer' => '']]),
            'flexible' => self::form(['price_mode' => 'flexible', 'flexible' => ['item_price' => '118', 'shipping_fee' => '0', 'quantity' => '2', 'offer' => '']])] as $mode => $form) {
            $o = GenerateOffer::of($form);
            $b = $o['basics'];
            $this->assertSame([true, false, 'FREE', ''], [$b['free'], $b['paid'], $b['shipping'], $b['shipping_fee']], $mode);
            $this->assertSame('₱118 - 2 PCS PROMO', $o['price'], $mode);
            $mv = GenerateOffer::messageVars($o, $form);
            $texts = [];
            foreach (['main_flow', 'main_flow_2', 'loop_3_form', 'seq_1', 'seq_4', 'prompt_1', 'prompt_2', 'prompt_3'] as $k) $texts[$k] = PageGenerate::fill($k, $o, $mv, []);
            foreach ($texts as $k => $t) {
                $this->assertStringNotContainsString('₱0', $t, "$mode $k");
                $this->assertStringNotContainsString('Plus Express Delivery', $t, "$mode $k");
            }
            $this->assertStringContainsString('🚚 FREE SHIPPING FEE NA!', $texts['main_flow'], $mode);
            $this->assertStringContainsString('Shipping Fee: FREE', $texts['loop_3_form'], $mode);
        }
    }

    // ---- 456-8. The saved price is the all-in COD ----

    /** Amendment 456-8: a live page's price is item + shipping; typing ₱99 + ₱40 keeps its ₱139, and the review shows both. */
    public function test_S_456_8_typing_the_item_price_and_fee_of_an_all_in_page_keeps_its_cod(): void
    {
        $s = app(\App\Services\PageSettings::class);
        $s->set('Page Uno', 'chatbot', 'price', '₱139 - 1 pc');
        $s->set('Page Uno', 'chatbot', 'quantity', '1');
        $f = $this->generate(self::form(['current' => ['per_piece' => '99', 'min_qty' => '1', 'shipping_fee' => '40', 'offer' => '']]));
        $this->assertSame('₱139 - 1 pc', $f['price']['was']);
        $this->assertSame('₱139 - 1 PC PROMO', $f['price']['new']);
        $this->assertSame(ShopDetails::price($f['price']['was']), ShopDetails::price($f['price']['new']), 'the COD is the same ₱139');
        $this->assertSame('₱139', ShopDetails::price($f['price']['new']));
    }

    // ---- 7. Template size in bytes ----

    public function test_S_456_7_7_a_template_is_measured_in_bytes(): void
    {
        $this->assertNull(GenerateTemplates::save('fill_up_form', str_repeat('a', 60000), null));
        $this->assertSame('At most 60,000 bytes (bold letters and emoji count as 4): this text has 60,001.', GenerateTemplates::save('fill_up_form', str_repeat('a', 60001), null));
        // 20,000 bold letters: 20,000 characters but 80,000 bytes.
        $this->assertSame('At most 60,000 bytes (bold letters and emoji count as 4): this text has 80,000.', GenerateTemplates::save('fill_up_form', str_repeat('𝗔', 20000), null));
    }

    // ---- 9. The company's setting is read once per request ----

    public function test_S_456_7_9_the_shipping_setting_is_read_once_per_company(): void
    {
        DB::enableQueryLog();
        for ($i = 0; $i < 5; $i++) {
            GenerateOffer::display('likha');
            GenerateOffer::needed('likha');
            GenerateOffer::choices('likha');
            GenerateOffer::client('likha');
        }
        $reads = fn () => count(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'app_settings')));
        $this->assertSame(1, $reads());
        // A change is seen at once.
        $this->assertNull(GenerateOffer::setDisplay('likha', 'later'));
        $this->assertSame(GenerateOffer::LATER, GenerateOffer::display('likha'));
        // Many companies: one read for all.
        DB::flushQueryLog();
        GenerateOffer::forget();
        $this->assertSame(['likha' => 'later', 'acme' => 'upfront', 'beta' => 'upfront'], GenerateOffer::displays(['likha', 'acme', 'beta']));
        foreach (['likha', 'acme', 'beta'] as $co) GenerateOffer::display($co);
        $this->assertSame(1, $reads());
    }
}
