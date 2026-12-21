<?php

namespace Tests\Feature\Chatblast;

use App\Models\PageSetting;
use App\Services\Chatbot\GenerateOffer;
use App\Services\Chatbot\GenerateTemplate;
use App\Services\Chatbot\GenerateTemplates;
use App\Services\Chatbot\PageGenerate;
use App\Services\Chatbot\PageGenerateAi;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 456 through Generate itself: the house templates are filled from the form, the AI fills only named slots (its
 * word limits and forbidden list), the Loop prompts change only in their variables, the photos are picked, the form is
 * saved with the page, and where the shipping fee first shows is the company's to allow. The AI is a fake.
 */
class PageGenerate456Test extends ChatblastTestCase
{
    private const PHOTO = 'https://botcake.pro/i/p1.png';
    private const PHOTO_2 = 'https://botcake.pro/i/p2.png';

    /** @var array<int, array{system: string, user: string}> */
    public array $asked = [];
    /** The slots the fake AI answers, by field. */
    public array $slots = [];
    /** The product details the fake AI answers. */
    public array $details = [];

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => ['database/migrations/2026_11_12_100000_add_source_to_page_settings.php']]);
        Queue::fake();
        $this->page('Page Uno', '1001');
        $test = $this;
        $this->app->instance(PageGenerateAi::class, new class($test) extends PageGenerateAi {
            public function __construct(private PageGenerate456Test $test)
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
                if (str_contains($system, 'CONTENT SLOTS')) return $base + ['answer' => ['slots' => $this->test->slots]];
                if (str_contains($system, 'PRODUCT-DETAIL AUTOFILL')) return $base + ['answer' => $this->test->details];
                [$texts] = array_pad(explode('Pictures to word:', $user), 2, '');
                preg_match_all('/^- ([a-z0-9_]+):/m', $texts, $t);

                return $base + ['answer' => ['texts' => array_fill_keys($t[1], 'Salamat po {name}!'), 'images' => []]];
            }
        });
        Http::swap(new Factory());
        Http::preventStrayRequests();
        config(['services.image_host.key' => null]);
        $this->actingAs($this->user());
    }

    /**
     * Amendment 456-4: the rules a public company types itself (it has no house defaults). The test company types the
     * house wording, so the texts are the same as the house companies'. vars [] in $over: none typed.
     */
    public static function ownRules(): array
    {
        return GenerateOffer::houseDefaults();
    }

    private function form(array $over = []): array
    {
        if (!array_key_exists('vars', $over)) $over['vars'] = self::ownRules();
        elseif ($over['vars'] !== []) $over['vars'] += self::ownRules();

        return array_replace(['product_name' => 'Magic Mop', 'item_name' => 'MAGIC MOP', 'product_photos' => [self::PHOTO, self::PHOTO_2],
            'selling_points' => "Madaling pigain\nHindi na yuyuko", 'who_buys' => 'Nanay', 'language' => 'Taglish', 'regular_price' => '₱399',
            'price_mode' => 'current', 'current' => ['per_piece' => '59', 'min_qty' => '2', 'shipping_fee' => '80', 'offer' => '']], $over);
    }

    /** @return array{0: array, 1: array<string, array>} the result and its fields by key */
    private function generate(array $form, ?array $only = null): array
    {
        $body = ['page' => '1001', 'form' => $form] + ($only ? ['only' => $only] : []);
        $token = $this->postJson('/chatbot/pages-api/generate', $body)->assertOk()->json('token');
        $r = $this->getJson('/chatbot/pages-api/generate-status?token=' . $token)->assertOk()->json();
        $this->assertSame('done', $r['state'], json_encode($r));

        return [$r + ['token' => $token], collect($r['fields'])->keyBy('key')->all()];
    }

    private function later(): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => GenerateOffer::settingKey(Company::current())], ['value' => 'later']);
    }

    public function test_S_456_1_the_ai_fills_only_the_slots_with_their_limits_and_the_forbidden_list(): void
    {
        $this->slots = [
            'main_flow' => ['hook' => '**Grabe**, ang linis ng sahig mo! Sa isang punas lang talaga, wow', 'product_hook' => 'Linis agad sa isang punas',
                'benefits' => ['Madaling pigain', 'Sulit sa ₱59 lang!', 'Hindi na yuyuko'], 'closing' => 'FDA approved at garantisado'],
            'seq_1' => ['hook' => 'Pagod ka na ba sa mop?', 'intro' => 'Ang sagot: {{Prompt 1}} Magic Mop.', 'bullets' => ['Kayang abutin ang sulok'], 'cta' => 'Kunin na'],
        ];
        [, $f] = $this->generate($this->form());
        $mf = $f['main_flow']['new'];
        // The slot as written, without the markdown, cut at its word limit; the template's own lines around it.
        $this->assertStringStartsWith('😱 ' . GenerateTemplate::bold('GRABE, ANG LINIS NG SAHIG MO', 0x1D5D4, 0x1D5EE, 0x1D7EC), $mf);
        $this->assertStringContainsString("✨ Madaling pigain\n🔥 Hindi na yuyuko\n💯 Sulit para sa araw-araw", $mf, 'a bullet with a price is dropped, the house fallback fills');
        // The closing broke the forbidden list: the house line is used.
        $this->assertStringContainsString("\n🔥 " . GenerateTemplate::bold('ORDER NA HABANG NAKA-PROMO PA', 0x1D5D4, 0x1D5EE, 0x1D7EC) . "\n", $mf);
        $this->assertStringNotContainsString('FDA', $mf);
        $this->assertStringNotContainsString('**', $mf);
        // No {{variable}} from the AI reaches a message.
        $this->assertStringContainsString('Ang sagot: Prompt 1 Magic Mop.', $f['seq_1']['new']);
        // Fields without slots from the AI use the house fallbacks.
        $this->assertStringContainsString('Magic Mop para sa mas convenient at practical na paggamit.', $f['main_flow_2']['new']);
        // The question names each slot and its limit, and the follow-up's role.
        $q = collect($this->asked)->first(fn ($a) => str_contains($a['system'], 'CONTENT SLOTS'));
        $this->assertStringContainsString('- main_flow: hook (at most 10 words), product_hook (at most 9 words), benefits (a list of at most 6 short lines), closing (at most 8 words)', $q['user']);
        $this->assertStringContainsString('- seq_2: hook (at most 12 words), intro (at most 300 characters), product_line (at most 8 words), bullets (a list of at most 5 short lines), cta (at most 6 words); role of follow-up 2: conversational pain', $q['user']);
        $this->assertStringContainsString('Product: Magic Mop', $q['system']);
        $this->assertStringContainsString('Do not include prices, shipping', $q['system']);
        // The AI never writes the forms or the prompts.
        foreach ($this->asked as $a) foreach (['- fill_up_form:', '- loop_3_form:', '- prompt_1:'] as $no) $this->assertStringNotContainsString($no, $a['user']);
        $this->assertSame(GenerateTemplates::get('fill_up_form'), $f['fill_up_form']['new']);
    }

    public function test_S_456_6_the_loop_prompts_change_only_in_their_variables(): void
    {
        [, $f] = $this->generate($this->form());
        foreach ([1, 2, 3] as $n) {
            $p = $f['prompt_' . $n]['new'];
            $tpl = GenerateTemplates::prompt('prompt_' . $n, 'current');
            // Every line of the house text without a variable is in the prompt as it is.
            foreach (explode("\n", $tpl) as $line) if (!str_contains($line, '{{')) $this->assertStringContainsString($line, $p, 'prompt_' . $n);
            $this->assertStringNotContainsString('{{', $p);
            $this->assertStringContainsString('Magic Mop', $p);
        }
        $this->assertStringContainsString('₱59 na lang po bawat isa, minimum of 2 pcs. Plus ₱80 shipping fee po.', $f['prompt_1']['new']);
    }

    public function test_S_456_5_photos_are_picked_per_message_and_none_by_default(): void
    {
        [, $f] = $this->generate($this->form(['images' => ['picture' => '1', 'seq_2' => '0', 'seq_3' => '']]));
        $this->assertSame(self::PHOTO_2, $f['picture']['new']);
        $this->assertSame(self::PHOTO, $f['seq_img_2']['new']);
        foreach (['seq_img_1', 'seq_img_3', 'seq_img_8'] as $k) $this->assertArrayNotHasKey($k, $f, $k);
        Http::assertNothingSent();
        // A pick that is not one of the product photos is refused.
        $this->postJson('/chatbot/pages-api/generate', ['page' => '1001', 'form' => $this->form(['images' => ['picture' => '5']])])
            ->assertStatus(422)->assertJsonPath('errors.images', 'Pick a photo from the product photos, or none.');
    }

    public function test_S_456_2_the_form_is_saved_with_the_page_and_the_ai_fills_empty_details_when_asked(): void
    {
        $this->details = ['product_description' => 'Ang Magic Mop ay mop na madaling pigain.', 'fields' => ['PRODUCT_USES' => 'Sahig, tiles at kahoy', 'COURIER_NAME' => 'Not asked', 'PRODUCT_SPECS' => 'Consult a doctor first']];
        $form = $this->form(['ai_details' => true, 'shipping_show' => 'main_flow', 'vars' => ['PRODUCT_FEATURE' => 'May spinner', 'COURIER_NAME' => 'LBC']]);
        [$r, $f] = $this->generate($form);
        // Only the empty details are asked, and only those come back (a disclaimer is dropped).
        $q = collect($this->asked)->first(fn ($a) => str_contains($a['system'], 'PRODUCT-DETAIL AUTOFILL'));
        $this->assertStringContainsString('- PRODUCT_USES: Product uses', $q['user']);
        $this->assertStringNotContainsString('- PRODUCT_FEATURE:', $q['user']);
        $this->assertSame(['PRODUCT_DESCRIPTION' => 'Ang Magic Mop ay mop na madaling pigain.', 'PRODUCT_USES' => 'Sahig, tiles at kahoy'], $r['details']);
        $this->assertStringContainsString('Ang Magic Mop ay mop na madaling pigain.', $f['prompt_1']['new']);
        $this->assertStringContainsString('LBC', $f['prompt_3']['new']);
        // The form comes back as a field of the page: saved only with Save.
        $saved = json_decode($f[PageGenerate::INPUTS_KEY]['new'], true);
        $this->assertSame('current', $saved['price_mode']);
        $this->assertSame('main_flow', $saved['shipping_show']);
        $this->assertSame('59', $saved['current']['per_piece']);
        $this->assertSame('Sahig, tiles at kahoy', $saved['vars']['PRODUCT_USES']);
        $this->assertSame('LBC', $saved['vars']['COURIER_NAME']);
        $this->assertSame([self::PHOTO, self::PHOTO_2], $saved['product_photos']);
        $this->assertSame('product', $f[PageGenerate::INPUTS_KEY]['group']);
        $this->assertNull(app(PageSettings::class)->get('Page Uno', 'chatbot', PageGenerate::INPUTS_KEY));
        $this->postJson('/chatbot/pages-api/save', ['page' => '1001', 'changes' => [PageGenerate::INPUTS_KEY => ['value' => $f[PageGenerate::INPUTS_KEY]['new'], 'was' => '', 'generate' => $r['token']]]])->assertOk();
        $this->assertSame($saved, json_decode((string) app(PageSettings::class)->get('Page Uno', 'chatbot', PageGenerate::INPUTS_KEY), true));
        // Without the tick no details call.
        $this->asked = [];
        $this->generate($this->form());
        $this->assertFalse(collect($this->asked)->contains(fn ($a) => str_contains($a['system'], 'PRODUCT-DETAIL AUTOFILL')));
    }

    public function test_S_456_3_through_generate_a_company_that_holds_the_fee_back_prints_it_from_its_step(): void
    {
        $this->later();
        [$r, $f] = $this->generate($this->form(['shipping_show' => 'loop_2']));
        $this->assertSame('loop_2', $r['shipping_show']);
        $this->assertStringNotContainsString('₱80', $f['main_flow']['new']);
        $this->assertStringNotContainsString('₱80', $f['prompt_1']['new']);
        // Amendment 456-4 (was the tool's own 'Shipping Fee: Shipping Fee: ₱80'): the label once.
        $this->assertStringContainsString("\nShipping Fee: ₱80\n", $f['prompt_2']['new']);
        $this->assertStringContainsString('TOTAL: ₱198', $f['loop_3_form']['new']);
        $this->assertSame('₱198 - 2 PCS PROMO', $f['price']['new']);
        // No choice on the form: Loop 3.
        [$r] = $this->generate($this->form());
        $this->assertSame('loop_3', $r['shipping_show']);
    }

    public function test_S_456_3_through_generate_a_company_not_allowed_is_refused_a_later_step(): void
    {
        $this->postJson('/chatbot/pages-api/generate', ['page' => '1001', 'form' => $this->form(['shipping_show' => 'loop_1'])])
            ->assertStatus(422)->assertJsonPath('errors.shipping_show', 'This company shows the shipping fee in the Main Flow: the fee cannot be held back to a later step.');
        [$r, $f] = $this->generate($this->form());
        $this->assertSame('main_flow', $r['shipping_show']);
        $this->assertStringContainsString('🚚 TOTAL: ₱198 (COD)', $f['main_flow']['new']);
        // A form without a price mode (the old price options) is refused with the reason, before any AI call.
        $asked = count($this->asked);
        $this->postJson('/chatbot/pages-api/generate', ['page' => '1001', 'form' => ['product_name' => 'Magic Mop', 'prices' => [['label' => '1 pc', 'price' => '99']]]])
            ->assertStatus(422)->assertJsonPath('errors.price_mode', 'Pick a price mode: Current Setup, Flexible Offer or Pure Selling.');
        $this->assertCount($asked, $this->asked);
    }

    public function test_S_456_2_the_editor_gets_the_steps_this_company_may_pick_and_every_variable(): void
    {
        // With the estimate the dialog asks for when it opens; not on every page load.
        $this->assertArrayNotHasKey('generate_offer', $this->getJson('/chatbot/pages-api/page?page=1001')->assertOk()->json());
        $est = fn () => $this->postJson('/chatbot/pages-api/generate-estimate', ['page' => '1001', 'form' => []])->assertOk()->json('generate_offer');
        $o = $est();
        $this->assertSame(['main_flow'], $o['choices']);
        $this->assertSame('main_flow', $o['default_show']);
        $this->assertSame(['current' => 'Current Setup', 'flexible' => 'Flexible Offer', 'pure' => 'Pure Selling'], $o['modes']);
        // Amendment 456-4: a public company has no house default for the courier; it types its own.
        $this->assertSame(['key' => 'COURIER_NAME', 'label' => 'Courier name', 'group' => 'Payment & delivery', 'default' => '', 'required' => true], collect($o['business'])->firstWhere('key', 'COURIER_NAME'));
        $this->assertCount(count(GenerateOffer::DETAILS), $o['details']);
        $this->later();
        $o = $est();
        $this->assertSame(['main_flow', 'loop_1', 'loop_2', 'loop_3'], $o['choices']);
        $this->assertSame('loop_3', $o['default_show']);
        // The saved form is an editor-only field: never a grid or Sheets column.
        $this->assertContains(PageGenerate::INPUTS_KEY, \App\Services\ChatbotFields::INPUT_KEYS);
        $this->assertFalse(app(\App\Services\ChatbotFields::class)->isColumn(PageGenerate::INPUTS_KEY));
    }

    public function test_S_456_an_admins_template_edit_is_used_and_nothing_is_saved_until_save(): void
    {
        $before = PageSetting::count();
        $this->assertNull(GenerateTemplates::save('fill_up_form', "📩 Paki-fill out po:\n• Name:\n• Number:", 1));
        [, $f] = $this->generate($this->form(), ['fill_up_form']);
        $this->assertSame("📩 Paki-fill out po:\n• Name:\n• Number:", $f['fill_up_form']['new']);
        $this->assertSame($before + 1, PageSetting::count(), 'the template row only: no page row');
        $this->assertNull(app(PageSettings::class)->get('Page Uno', 'chatbot', 'fill_up_form'));
        // Reset: the house text again, the edit kept as history.
        $this->assertNull(GenerateTemplates::reset('fill_up_form', 1));
        [, $f] = $this->generate($this->form(), ['fill_up_form']);
        $this->assertSame(GenerateTemplates::file()['entries']['fill_up_form'], $f['fill_up_form']['new']);
        $this->assertSame(1, PageSetting::where('provider', GenerateTemplates::PROVIDER)->where('active', false)->count());
        // A template that cannot be read is refused.
        $this->assertNotNull(GenerateTemplates::save('main_flow', '{{#if paid}}open', 1));
    }

    /**
     * Amendment 456-4 (1): a value Generate never wrote (no generate row of that key) that differs from the new one is the
     * team's own: unticked, "Written by hand", and Select all leaves it (as 421b-2). A value Generate wrote and a person
     * then edited is hand under 456's rule, counted from that key's own last Generate.
     */
    public function test_S_456_4_1_the_teams_own_values_stay_unticked_and_generated_then_edited_ones_are_hand(): void
    {
        $this->later();
        $me = auth()->user();
        $s = app(PageSettings::class);
        $s->set('Page Uno', 'chatbot', 'seq_2', 'Our own follow-up');                       // never generated, differs
        $s->set('Page Uno', 'chatbot', 'product_name', 'Magic Mop');                        // never generated, the same
        $s->set('Page Uno', 'chatbot', 'seq_1', 'Old generated', false, null, false, PageGenerate::SOURCE);
        $s->set('Page Uno', 'chatbot', 'seq_1', 'Edited by a person', false, $me->id);     // generated, then edited
        $s->set('Page Uno', 'chatbot', 'seq_3', 'Generated, kept', false, null, false, PageGenerate::SOURCE);
        $s->set('Page Uno', 'chatbot', 'seq_4', 'Generated', false, null, false, PageGenerate::SOURCE);
        $s->set('Page Uno', 'chatbot', 'seq_4', 'Saved by the system', false, null);        // no person: not hand
        $s->set('Page Uno', 'chatbot', 'main_flow_2', 'Generated', false, null, false, PageGenerate::SOURCE);
        $s->set('Page Uno', 'chatbot', 'main_flow_2', 'Edited by a person', false, $me->id);
        $s->set('Page Uno', 'chatbot', 'seq_5', 'A later Generate of another field', false, null, false, PageGenerate::SOURCE);
        [, $f] = $this->generate($this->form());
        $pick = fn (string $k) => [$f[$k]['ticked'], $f[$k]['hand'], $f[$k]['keep']];
        $this->assertSame([false, true, true], $pick('seq_2'), 'the team\'s own text: unticked, kept by Select all');
        $this->assertSame([true, false, false], $pick('product_name'), 'the same value: nothing to ask');
        $this->assertSame([false, true, false], $pick('seq_1'), 'generated, then edited by a person');
        $this->assertSame([true, false, false], $pick('seq_3'));
        $this->assertSame([true, false, false], $pick('seq_4'));
        $this->assertSame([false, true, false], $pick('main_flow_2'), 'a later Generate of another field does not unmark it');
        $this->assertSame([true, false, false], $pick('fill_up_form'), 'empty: ticked');
    }

    /**
     * Amendment 456-4 (2): the staff tool's policy and persona defaults (warranty, raffle, refunds, the assistant's name …)
     * only for a company that may hold the fee back (Likha, Incepxion). Elsewhere they start empty and Generate asks for
     * them, so no invented policy reaches a public company's customers.
     */
    public function test_S_456_4_2_a_public_company_types_its_own_policies_and_never_gets_the_house_ones(): void
    {
        $own = GenerateOffer::houseOnly();
        $this->assertContains('WARRANTY_OFFER', $own);
        $this->assertContains('LOYALTY_REWARD_RESPONSE', $own);
        $this->assertContains('ASSISTANT_NAME', $own);
        $this->assertNotContains('PAYMENT_METHOD', $own, 'COD is the order\'s own payment: a default for every company');
        $r = $this->postJson('/chatbot/pages-api/generate', ['page' => '1001', 'form' => $this->form(['vars' => []])])->assertStatus(422);
        $this->assertSame('Fill in Warranty offer: this company has no default for it.', $r->json('errors')['vars.WARRANTY_OFFER']);
        $this->assertSame('Fill in Assistant name: this company has no default for it.', $r->json('errors')['vars.ASSISTANT_NAME']);
        $this->assertCount(count($own), array_filter(array_keys($r->json('errors')), fn ($k) => str_starts_with($k, 'vars.')));
        // The screen starts them empty and marks them needed.
        $b = collect(GenerateOffer::client()['business'])->keyBy('key');
        $this->assertSame(['', true], [$b['WARRANTY_OFFER']['default'], $b['WARRANTY_OFFER']['required']]);
        $this->assertSame(['Cash on Delivery (COD)', false], [$b['PAYMENT_METHOD']['default'], $b['PAYMENT_METHOD']['required']]);

        $vars = array_fill_keys($own, 'Wala po');
        $vars['WARRANTY_OFFER'] = '7-day replacement';
        $vars['ASSISTANT_NAME'] = 'Ana';
        [, $f] = $this->generate($this->form(['vars' => $vars]));
        $all = implode("\n", array_map(fn ($k) => $f[$k]['new'], ['prompt_1', 'prompt_2', 'prompt_3']));
        $this->assertStringContainsString('7-day replacement', $all);
        $this->assertStringContainsString('Ana', $all);
        // The tool's own text named the assistant and promised the raffle: those are the company's own now.
        $this->assertStringContainsString('You are Ana,', $all);
        $this->assertStringContainsString('Confirm the discounted promo price.', $all);
        foreach (['FREE Lifetime Warranty', 'raffle', 'Strictly no refunds', 'Mae', 'papalitan agad'] as $never) $this->assertStringNotContainsString($never, $all, $never);

        // Likha (may hold the fee back): the house defaults, nothing to type.
        $this->later();
        $this->assertSame('FREE Lifetime Warranty', collect(GenerateOffer::client()['business'])->firstWhere('key', 'WARRANTY_OFFER')['default']);
        [, $f] = $this->generate($this->form(['vars' => []]));
        $this->assertStringContainsString('You are Mae,', $f['prompt_3']['new']);
        $this->assertStringContainsString('Confirm the discounted promo price and raffle entry.', $f['prompt_1']['new']);
        $this->assertStringContainsString('FREE Lifetime Warranty', $f['prompt_1']['new']);
    }

    /**
     * Amendment 456-4 (3): the Loop 3 Form greets the customer by name and shows the details they confirm, before the
     * price lines, for every company and price mode (the one change to the staff tool's wording).
     */
    public function test_S_456_4_3_the_loop_3_form_has_the_customers_name_and_details(): void
    {
        $this->later();
        foreach ([$this->form(), $this->form(['price_mode' => 'pure', 'pure' => ['promo_price' => '299', 'offer' => 'BUY 1 TAKE 1']])] as $form) {
            [, $f] = $this->generate($form, ['loop_3_form']);
            $t = $f['loop_3_form']['new'];
            $this->assertSame(1, substr_count($t, '{{first_name}}'), $t);
            $this->assertSame(1, substr_count($t, '{{CXD}}'), $t);
            $this->assertLessThan(strpos($t, '{{CXD}}'), strpos($t, '{{first_name}}'));
            $this->assertLessThan(strpos($t, 'Promo Price'), strpos($t, '{{CXD}}'));
            $this->assertSame(2, preg_match_all('/\{\{/', $t), 'no other placeholder');
        }
    }

    /** Amendment 456-4 (4): Loop 2's shipping line has its label once, before and from the step that states the fee. */
    public function test_S_456_4_4_the_shipping_fee_label_shows_once(): void
    {
        $this->later();
        foreach (['loop_3' => 'Shipping Fee: Plus Express Delivery fee lang po.', 'loop_2' => 'Shipping Fee: ₱80'] as $show => $line) {
            [, $f] = $this->generate($this->form(['shipping_show' => $show]), ['prompt_2', 'prompt_3']);
            $this->assertStringNotContainsString('Shipping Fee: Shipping Fee:', $f['prompt_2']['new']);
            $this->assertStringContainsString("\n" . $line . "\n", $f['prompt_2']['new'], $show);
            // Loop 3's own lines are the value alone: its label is in the value, once.
            $this->assertStringContainsString("Shipping Fee: ₱80\n", $f['prompt_3']['new']);
            $this->assertStringNotContainsString('Shipping Fee: Shipping Fee:', $f['prompt_3']['new']);
        }
    }
}
