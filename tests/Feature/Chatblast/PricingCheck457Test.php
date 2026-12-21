<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\PromoAi;
use App\Services\PageSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 457: the pricing check of a page, from the same single Promo (AI) question: price, SF, misc fee and total (each
 * with its quote), where the SF or misc fee is first shown (Main flow, Loop 1, 2, 3), the red checks (total vs the
 * page's COD, the sum, different amounts per stage), and the stored states (not analysed yet, analysis failed).
 * The OpenAI answer is faked; no call goes out.
 */
class PricingCheck457Test extends ChatblastTestCase
{
    /** @var array<int, string> the user message of every AI question */
    private array $asked = [];
    /** @var array<int, string> the system prompt of every AI question */
    private array $prompts = [];
    /** @var array|string the next AI answer (array = JSON content, string = raw content) */
    private array|string $answer = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openai.key' => 'test-key']);
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_11_02_106000_create_chatbot_content_answers_table.php',
        ]]);
        Schema::create('ads_manager_reports', function (Blueprint $t) {
            $t->id();
            $t->date('day')->nullable();
            $t->string('page_name')->nullable();
            $t->string('page_id')->nullable();
            $t->string('ad_id')->nullable();
            $t->string('ad_set_id')->nullable();
            $t->string('campaign_id')->nullable();
            $t->string('headline')->nullable();
            $t->text('body_ad_settings')->nullable();
            $t->decimal('amount_spent_php', 12, 2)->nullable();
            $t->string('campaign_delivery')->nullable();
            $t->string('ad_set_delivery')->nullable();
        });
        Http::fake(['api.openai.com/*' => function (HttpRequest $request) {
            $this->prompts[] = (string) ($request->data()['messages'][0]['content'] ?? '');
            $this->asked[] = (string) ($request->data()['messages'][1]['content'][0]['text'] ?? '');
            $content = is_array($this->answer) ? json_encode($this->answer) : $this->answer;

            return Http::response(['choices' => [['message' => ['content' => $content]]], 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 100]]);
        }]);
        $this->travelTo('2026-12-22 10:00:00');
        $this->page('Page Uno', '1001');
        $this->values('Page Uno', [
            'price' => '318',
            'main_flow' => 'Hello! Our serum is only 199 pesos.',
            'prompt_1' => 'Price is 199 plus shipping 99 and a handling fee of 20, total 318.',
            'prompt_2' => 'Total is 318 with shipping.',
            'prompt_3' => 'Total is 318.',
        ]);
    }

    private function s(): PageSettings
    {
        return app(PageSettings::class);
    }

    private function values(string $page, array $values): void
    {
        foreach ($values as $k => $v) $this->s()->set($page, 'chatbot', $k, $v);
    }

    private static function stage($price, $sf, $total, bool $shown, string $quote, $misc = null): array
    {
        return ['price' => $price, 'sf' => $sf, 'misc_fee' => $misc, 'total' => $total, 'sf_shown' => $shown, 'quote' => $quote];
    }

    private static function amount($amount, string $quote = ''): array
    {
        return ['amount' => $amount, 'quote' => $quote];
    }

    /** The AI answer for Page Uno: the SF and the handling fee first in Loop 1, all totals 318. */
    private static function answer(array $stages = [], array $pricing = []): array
    {
        return [
            'stages' => array_merge([
                'main_flow' => self::stage(199, null, null, false, 'Hello! Our serum is only 199 pesos.'),
                'loop_1' => self::stage(199, 99, 318, true, 'Price is 199 plus shipping 99 and a handling fee of 20, total 318.', 20),
                'loop_2' => self::stage(null, null, 318, true, 'Total is 318 with shipping.'),
                'loop_3' => self::stage(null, null, 318, false, 'Total is 318.'),
            ], $stages),
            'pricing' => array_merge([
                'price' => self::amount(199, 'Hello! Our serum is only 199 pesos.'),
                'sf' => self::amount(99, 'Price is 199 plus shipping 99 and a handling fee of 20, total 318.'),
                'misc_fee' => self::amount(20, 'Price is 199 plus shipping 99 and a handling fee of 20, total 318.'),
                'total' => self::amount(318, 'Total is 318 with shipping.'),
            ], $pricing),
        ];
    }

    private function run457(): array
    {
        app(PromoAi::class)->run('Page Uno', 'force');

        return app(PromoAi::class)->stored('Page Uno');
    }

    public function test_457_1_the_same_single_question_asks_for_the_amounts_and_the_answer_is_stored_with_the_first_stage(): void
    {
        $this->answer = self::answer();
        $stored = $this->run457();

        $this->assertCount(1, $this->asked, 'one question per page, as before');
        $this->assertStringContainsString('"pricing"', $this->prompts[0]);
        $this->assertStringContainsString('misc_fee', $this->prompts[0]);
        $this->assertStringContainsString('handling, insurance, COD or service fee', $this->prompts[0]);
        $this->assertSame('p2', PromoAi::VERSION, 'a new answer shape asks every page once');
        $this->assertSame('ok', $stored['status']);
        // (stored as JSON: 199.0 reads back as 199)
        $this->assertEquals([
            'price' => ['amount' => 199.0, 'quote' => 'Hello! Our serum is only 199 pesos.'],
            'sf' => ['amount' => 99.0, 'quote' => 'Price is 199 plus shipping 99 and a handling fee of 20, total 318.'],
            'misc_fee' => ['amount' => 20.0, 'quote' => 'Price is 199 plus shipping 99 and a handling fee of 20, total 318.'],
            'total' => ['amount' => 318.0, 'quote' => 'Total is 318 with shipping.'],
            'first_shown' => 'loop_1',
        ], $stored['pricing']);
        // The per-stage misc fee is kept with the stage.
        $this->assertEquals(20, $stored['stages']['loop_1']['misc_fee']);
        // Logged with its cost, as before (the logged answer carries the pricing too, so a reuse has it).
        $log = json_decode(DB::table('chatbot_content_answers')->where('kind', 'promo')->value('answer'), true);
        $this->assertSame(318, (int) $log['pricing']['total']['amount']);

        $view = PromoAi::pricing($stored, '318');
        $this->assertSame(['ok', '199', '99', '20', '318', 'Loop 1', [], '2026-12-22 10:00'],
            [$view['status'], $view['price']['text'], $view['sf']['text'], $view['misc_fee']['text'], $view['total']['text'], $view['first_shown_label'], $view['checks'], $view['at']]);
        $this->assertSame('Total is 318 with shipping.', $view['total']['quote']);
    }

    public function test_457_2_a_bad_or_partial_answer_is_the_analysis_failed_state(): void
    {
        foreach ([
            'no pricing block' => array_diff_key(self::answer(), ['pricing' => true]),
            'pricing not an object' => ['pricing' => 'cheap'] + self::answer(),
            'an amount missing' => ['pricing' => array_diff_key(self::answer()['pricing'], ['misc_fee' => true])] + self::answer(),
            'amount as text' => self::answer([], ['total' => self::amount('₱318')]),
            'negative amount' => self::answer([], ['sf' => self::amount(-5)]),
            'amount not an object' => self::answer([], ['price' => 199]),
            'quote not text' => self::answer([], ['price' => ['amount' => 199, 'quote' => ['x']]]),
            'stage misc fee as text' => self::answer(['loop_1' => self::stage(199, 99, 318, true, 'x', 'twenty')]),
            'cut JSON' => substr(json_encode(self::answer()), 0, 120),
        ] as $why => $bad) {
            $this->answer = $bad;
            $stored = $this->run457();
            $this->assertSame('failed', $stored['status'], $why);
            $view = PromoAi::pricing($stored, '318');
            $this->assertSame(['failed', 'Analysis failed'], [$view['status'], $view['text']], $why);
            $this->assertSame('2026-12-22 10:00', $view['at'], $why);
        }
        $this->assertSame(0, DB::table('chatbot_content_answers')->count(), 'a bad answer is not logged for reuse');
        $this->assertNull(PromoAi::cleanPricing(null));
    }

    public function test_457_3_free_is_zero_and_the_misc_fee_is_every_other_charge(): void
    {
        $this->assertSame(['price' => ['amount' => 199.0, 'quote' => 'a'], 'sf' => ['amount' => 0.0, 'quote' => 'Free shipping!'],
            'misc_fee' => ['amount' => 0.0, 'quote' => ''], 'total' => ['amount' => null, 'quote' => '']],
            PromoAi::cleanPricing(['price' => self::amount('199', 'a'), 'sf' => self::amount('FREE', 'Free shipping!'), 'misc_fee' => self::amount('free'), 'total' => ['amount' => null]]));
        // A stage's SF "free" is 0 too; a misc fee the stage does not state is null.
        $stages = PromoAi::clean(['stages' => ['x' => ['price' => 199, 'sf' => 'Free', 'total' => null, 'sf_shown' => true, 'quote' => 'q']]], ['x']);
        $this->assertSame(['price' => 199.0, 'sf' => 0.0, 'total' => null, 'sf_shown' => true, 'quote' => 'q', 'misc_fee' => null], $stages['x']);

        $this->values('Page Uno', ['prompt_1' => 'Only 199, FREE shipping, COD fee 15.', 'price' => '214']);
        $quiet = ['loop_2' => self::stage(null, null, null, false, ''), 'loop_3' => self::stage(null, null, null, false, '')];
        $this->answer = self::answer(['loop_1' => self::stage(199, 'FREE', 214, true, 'Only 199, FREE shipping, COD fee 15.', 15)] + $quiet,
            ['sf' => self::amount('FREE', 'Only 199, FREE shipping, COD fee 15.'), 'misc_fee' => self::amount(15, 'Only 199, FREE shipping, COD fee 15.'), 'total' => self::amount(214, 'x')]);
        $view = PromoAi::pricing($this->run457(), '214');
        $this->assertSame(['Free', '15', '214', []], [$view['sf']['text'], $view['misc_fee']['text'], $view['total']['text'], $view['checks']]);
        // A quote that is not in any stage is not shown as one.
        $this->assertSame(PromoAi::NO_QUOTE, $view['total']['quote']);
        // No misc fee stated: "—", and price + SF is the sum.
        $this->answer = self::answer(['loop_1' => self::stage(199, 99, 298, true, 'x')] + $quiet, ['misc_fee' => self::amount(null), 'total' => self::amount(298)]);
        $view = PromoAi::pricing($this->run457(), '298');
        $this->assertSame(['—', null, []], [$view['misc_fee']['text'], $view['misc_fee']['amount'], $view['checks']]);
    }

    public function test_457_4_first_shown_is_the_earliest_of_main_flow_and_the_three_loops_with_an_sf_or_misc_amount(): void
    {
        $none = fn (array $over) => array_merge(['main_flow' => self::stage(199, null, null, false, ''), 'loop_1' => self::stage(null, null, null, false, ''),
            'loop_2' => self::stage(null, null, null, false, ''), 'loop_3' => self::stage(null, null, null, false, '')], $over);
        $this->assertSame('none', PromoAi::firstShown($none([])));
        $this->assertSame('loop_3', PromoAi::firstShown($none(['loop_3' => self::stage(null, 99, null, true, '')])));
        $this->assertSame('loop_2', PromoAi::firstShown($none(['loop_3' => self::stage(null, 99, null, true, ''), 'loop_2' => self::stage(null, null, null, false, '', 25)])), 'the misc fee alone counts');
        $this->assertSame('loop_1', PromoAi::firstShown($none(['loop_2' => self::stage(null, 99, null, true, ''), 'loop_1' => self::stage(null, 0.0, null, true, '')])), 'free shipping (0) is an amount');
        $this->assertSame('main_flow', PromoAi::firstShown($none(['main_flow' => self::stage(199, 99, null, true, ''), 'loop_1' => self::stage(null, 99, null, true, '')])));
        // "+SF" with no amount is not an amount; the ad, fill-up form and Loop 3 form are not among the four stages.
        $this->assertSame('none', PromoAi::firstShown($none(['loop_1' => self::stage(199, null, null, true, '+SF')]) + ['ad' => self::stage(199, 99, null, true, ''),
            'fill_up_form' => self::stage(null, 99, null, true, ''), 'loop_3_form' => self::stage(199, 99, 298, true, '')]));
        $this->assertSame(['Main flow', 'Loop 1', 'Loop 2', 'Loop 3', 'Not shown'], array_map(fn ($k) => PromoAi::firstShownLabel($k), ['main_flow', 'loop_1', 'loop_2', 'loop_3', 'none']));
    }

    public function test_457_5_each_red_check(): void
    {
        $view = fn (array $stages, array $pricing, string $cod) => PromoAi::pricing(['status' => 'ok', 'at' => '2026-12-22 10:00', 'stages' => $stages,
            'pricing' => $pricing + ['first_shown' => 'loop_1']], $cod)['checks'];
        $st = fn ($price, $sf, $total, $misc = null) => ['mark' => 'sf', 'price' => $price, 'sf' => $sf, 'misc_fee' => $misc, 'total' => $total, 'quote' => '', 'source' => ''];
        $p = fn ($price, $sf, $misc, $total) => ['price' => self::amount($price), 'sf' => self::amount($sf), 'misc_fee' => self::amount($misc), 'total' => self::amount($total)];

        // All agree: no line.
        $this->assertSame([], $view(['loop_1' => $st(199, 99, 318, 20)], $p(199, 99, 20, 318), '₱318'));
        // Total ≠ the page's COD (SHOP DETAILS PRICE).
        $this->assertSame(['Total 318 ≠ COD 299'], $view(['loop_1' => $st(199, 99, 318, 20)], $p(199, 99, 20, 318), '299'));
        // No total stated: price + SF + misc is the total compared with the COD.
        $this->assertSame(['Total 318 ≠ COD 299'], $view(['loop_1' => $st(199, 99, null, 20)], $p(199, 99, 20, null), '299'));
        // price + SF + misc ≠ total.
        $this->assertSame(['Price + SF + Misc = 318 ≠ Total 300'], $view(['loop_1' => $st(199, 99, 300, 20)], $p(199, 99, 20, 300), '300'));
        $this->assertSame(['Price + SF = 298 ≠ Total 300'], $view(['loop_1' => $st(199, 99, 300)], $p(199, 99, null, 300), '300'));
        // Different totals in different stages (spec 377's line, the misc fee counted in a stage's total).
        $this->assertSame(['Price differs: Loop 1 318 / Loop 3 299'], $view(['loop_1' => $st(199, 99, null, 20), 'loop_3' => $st(null, null, 299)], $p(199, 99, 20, 318), '318'));
        // All three at once, in this order.
        $this->assertSame(['Total 300 ≠ COD 250', 'Price + SF = 298 ≠ Total 300', 'Price differs: Loop 1 300 / Loop 2 299'],
            $view(['loop_1' => $st(199, 99, 300), 'loop_2' => $st(null, null, 299)], $p(199, 99, null, 300), '250'));
        // No COD on the page (or not a number): no COD line.
        $this->assertSame([], $view(['loop_1' => $st(199, 99, 298)], $p(199, 99, null, 298), ''));
        $this->assertSame([], $view(['loop_1' => $st(199, 99, 298)], $p(199, 99, null, 298), 'FREE'));
        $this->assertSame(['Total 298 ≠ COD 1299'], $view(['loop_1' => $st(199, 99, 298)], $p(199, 99, null, 298), '₱1,299'));
    }

    public function test_457_6_a_page_analysed_before_457_or_never_shows_not_analysed_yet(): void
    {
        $this->assertSame(['status' => 'none', 'text' => 'Not analysed yet'], PromoAi::pricing(null, '318'));
        // A spec 377 result: ok, no pricing.
        $old = ['v' => 'p1', 'status' => 'ok', 'at' => '2026-12-20 03:10', 'first' => 'loop_1', 'promo' => '199 + SF 99 = 298', 'stages' => []];
        $this->assertSame(['status' => 'none', 'text' => 'Not analysed yet', 'at' => '2026-12-20 03:10'], PromoAi::pricing($old, '318'));
        // The spec 377 view of the same row still works.
        $this->assertSame('ok', PromoAi::view($old)['status']);

        // Its next run fills it: the new version is not the stored one, so the daily run asks again even with the same text.
        $this->answer = self::answer();
        $this->s()->set('Page Uno', 'analyst', 'promo_ai', json_encode(['hash' => 'old', 'base' => 'old'] + $old), false, null, true, 'auto');
        $this->assertSame('saved', app(PromoAi::class)->run('Page Uno', 'daily'));
        $this->assertSame('ok', PromoAi::pricing(app(PromoAi::class)->stored('Page Uno'), '318')['status']);
        $this->assertSame('skipped', app(PromoAi::class)->run('Page Uno', 'daily'), 'and then not again');
        $this->assertCount(1, $this->asked);
    }
}
