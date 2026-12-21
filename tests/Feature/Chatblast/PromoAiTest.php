<?php

namespace Tests\Feature\Chatblast;

use App\Jobs\RunPromoAnalysis;
use App\Models\ChatbotFlow;
use App\Services\Chatbot\AdGroups;
use App\Services\Chatbot\PromoAi;
use App\Services\Chatbot\PromoStages;
use App\Services\PageSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Spec 377: the "Promo (AI)" column of /chatbot/pages: the stage texts of a page, the AI answer (checked, or the failed
 * state), the hash skip, the colour and sort order, the ad groups, company scoping, and that the page itself never calls
 * the AI. The OpenAI answer is faked; no call goes out.
 */
class PromoAiTest extends ChatblastTestCase
{
    /** @var array<int, string> the user message of every AI question */
    private array $asked = [];
    /** @var array|string the next AI answer (array = JSON content, string = raw content) */
    private array|string $answer = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openai.key' => 'test-key']);
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php',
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
            $t->string('campaign_name')->nullable();
            $t->string('ad_set_name')->nullable();
            $t->string('headline')->nullable();
            $t->text('body_ad_settings')->nullable();
            $t->decimal('amount_spent_php', 12, 2)->nullable();
            $t->string('campaign_delivery')->nullable();
            $t->string('ad_set_delivery')->nullable();
        });
        Schema::create('ad_campaign_creatives', function (Blueprint $t) {
            $t->id();
            $t->string('ad_id')->nullable();
            $t->string('campaign_id')->nullable();
            $t->text('headline')->nullable();
            $t->text('body_ad_settings')->nullable();
            $t->text('welcome_message')->nullable();
            $t->text('quick_reply_1')->nullable();
            $t->text('quick_reply_2')->nullable();
            $t->text('quick_reply_3')->nullable();
            $t->string('ad_link')->nullable();
            $t->timestamps();
        });
        Http::fake(['api.openai.com/*' => function (HttpRequest $request) {
            $this->asked[] = (string) ($request->data()['messages'][1]['content'][0]['text'] ?? '');
            $content = is_array($this->answer) ? json_encode($this->answer) : $this->answer;

            return Http::response(['choices' => [['message' => ['content' => $content]]], 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 100]]);
        }]);
        $this->travelTo('2026-12-13 10:00:00');
        $this->page('Page Uno', '1001');
    }

    private function s(): PageSettings
    {
        return app(PageSettings::class);
    }

    private function values(string $page, array $values): void
    {
        foreach ($values as $k => $v) $this->s()->set($page, 'chatbot', $k, $v);
    }

    /** The owner's flow shape: LOOP 1 → phone step → AI {{Prompt 2}}, LOOP 2 → AI {{Prompt 3}}; no LOOP 3 branch. */
    private function flow(string $page): ChatbotFlow
    {
        $n = fn ($id, $type, $config = []) => ['id' => $id, 'type' => $type, 'x' => 0, 'y' => 0, 'config' => $config];
        $e = fn ($from, $port, $to) => ['from' => $from, 'port' => $port, 'to' => $to];
        $flow = ChatbotFlow::create(['name' => 'Main ' . $page, 'graph' => ['nodes' => [
            $n('n1', 'start'),
            $n('n2', 'condition', ['rows' => [
                ['variable' => 'CHAT STATUS', 'rule' => 'is_empty', 'value' => ''],
                ['variable' => 'CHAT STATUS', 'rule' => 'is', 'value' => 'LOOP 1'],
                ['variable' => '{{CHAT STATUS}}', 'rule' => 'is', 'value' => 'loop2'],
            ]]),
            $n('n3', 'send', ['items' => [['type' => 'text', 'value' => '{{Main Flow}}']]]),
            $n('n4', 'condition', ['rows' => [['variable' => 'USER INPUT', 'rule' => 'has_phone', 'value' => '']]]),
            $n('n5', 'ai', ['system' => 'Extract only the phone number.', 'save_to' => 'GPT PHONE']),
            $n('n6', 'ai', ['system' => '{{Prompt 2}}', 'save_to' => 'GPT INPUT', 'send' => true]),
            $n('n7', 'ai', ['system' => "Rules:\n{{prompt_3}}", 'save_to' => 'GPT INPUT', 'send' => true]),
            // Reached back through the dispatch: never followed.
            $n('n8', 'ai', ['system' => '{{Prompt 1}}', 'save_to' => 'X']),
        ], 'edges' => [
            $e('n1', 'next', 'n2'), $e('n2', 'row_1', 'n3'), $e('n3', 'continue', 'n2'), $e('n2', 'no', 'n8'),
            $e('n2', 'row_2', 'n4'), $e('n4', 'row_1', 'n5'), $e('n5', 'success', 'n6'),
            $e('n2', 'row_3', 'n7'),
        ]]]);
        $this->s()->set($page, 'chatbot', 'flow', $flow->name);
        $this->s()->set($page, 'chatbot', 'flow_id', (string) $flow->id, false, null, true);

        return $flow;
    }

    private function fullPage(string $page = 'Page Uno', string $pageId = '1001'): void
    {
        $this->values($page, [
            'price' => '199',
            'main_flow' => 'Hello! Our serum is only {{PRICE}} pesos.',
            'main_flow_2' => 'Order now!',
            'fill_up_form' => "Name:\nPhone:\nAddress:",
            'prompt_1' => 'You are a helper (prompt 1).',
            'prompt_2' => 'Price is 199 plus shipping 99, total 298.',
            'prompt_3' => 'Total is 299 with shipping.',
            'loop_3_form' => 'Your order is confirmed: 199 + SF 99 = 298.',
        ]);
        $this->flow($page);
        DB::table('ads_manager_reports')->insert([
            ['day' => '2026-12-12', 'page_name' => $page, 'page_id' => $pageId, 'ad_id' => '9001', 'ad_set_id' => '8001', 'campaign_id' => '7001', 'headline' => 'Report headline', 'body_ad_settings' => 'Report body', 'amount_spent_php' => 150, 'campaign_delivery' => 'Active', 'ad_set_delivery' => 'Active'],
            ['day' => '2026-12-12', 'page_name' => $page, 'page_id' => $pageId, 'ad_id' => '9002', 'ad_set_id' => '8002', 'campaign_id' => '7002', 'headline' => 'Paused one', 'body_ad_settings' => 'Old', 'amount_spent_php' => 0, 'campaign_delivery' => 'Off', 'ad_set_delivery' => 'Active'],
            ['day' => '2026-12-11', 'page_name' => $page, 'page_id' => $pageId, 'ad_id' => '9003', 'ad_set_id' => '8003', 'campaign_id' => '7003', 'headline' => 'Yesterday only', 'body_ad_settings' => 'Old', 'amount_spent_php' => 90, 'campaign_delivery' => 'Active', 'ad_set_delivery' => 'Active'],
        ]);
        DB::table('ad_campaign_creatives')->insert(['ad_id' => '9001', 'campaign_id' => '7001', 'headline' => 'Serum promo', 'body_ad_settings' => 'Only 199!', 'welcome_message' => 'Hi po', 'quick_reply_1' => 'How much?']);
    }

    /** The AI answer for the full page: SF first in Loop 1 (Prompt 2), totals 298 / 299. */
    private static function answer(array $over = []): array
    {
        $s = fn ($price, $sf, $total, $shown, $quote) => ['price' => $price, 'sf' => $sf, 'total' => $total, 'sf_shown' => $shown, 'quote' => $quote];

        return ['stages' => array_merge([
            'ad' => $s(199, null, null, false, 'Only 199!'),
            'main_flow' => $s(199, null, null, false, 'Hello! Our serum is only 199 pesos.'),
            'fill_up_form' => $s(null, null, null, false, ''),
            'loop_1' => $s(199, 99, 298, true, 'Price is 199 plus shipping 99, total 298.'),
            'loop_2' => $s(null, null, 299, true, 'Total is 299 with shipping.'),
            'loop_3' => $s(null, null, null, false, ''),
            'loop_3_form' => $s(199, 99, 298, true, 'Your order is confirmed: 199 + SF 99 = 298.'),
        ], $over), 'pricing' => self::PRICING];
    }

    /** Spec 457: the answer's pricing object (the same single question now asks for it; without it the answer is failed). */
    private const PRICING = ['price' => ['amount' => 199, 'quote' => ''], 'sf' => ['amount' => 99, 'quote' => ''],
        'misc_fee' => ['amount' => null, 'quote' => ''], 'total' => ['amount' => 298, 'quote' => '']];

    private function aiCalls(): int
    {
        return count($this->asked);
    }

    public function test_S_377_1_the_stages_of_one_page_come_from_its_botfields_graph_and_active_ads(): void
    {
        $this->fullPage();
        $st = app(PromoStages::class)->forPage('Page Uno');

        $this->assertSame(array_keys(PromoStages::STAGES), array_keys($st));
        $this->assertSame(['ad', 'main_flow', 'fill_up_form', 'loop_1', 'loop_2', 'loop_3', 'loop_3_form'], array_keys($st));
        // Ad: the active ad of the latest day only (not the Off one, not yesterday's), its creative over the report.
        $this->assertSame("Ad 9001:\nHeadline: Serum promo\nText: Only 199!\nWelcome message: Hi po\nQuick replies: How much?", $st['ad']['text']);
        $this->assertSame('1 active ad', $st['ad']['source']);
        // Main flow: both texts, the {{PRICE}} filled.
        $this->assertSame("Hello! Our serum is only 199 pesos.\n\nOrder now!", $st['main_flow']['text']);
        $this->assertSame("Name:\nPhone:\nAddress:", $st['fill_up_form']['text']);
        // Loops from the graph: LOOP 1 runs Prompt 2 (past the phone step), LOOP 2 runs Prompt 3; LOOP 3 is assumed.
        $this->assertSame(['Price is 199 plus shipping 99, total 298.', 'Prompt 2', false], [$st['loop_1']['text'], $st['loop_1']['source'], $st['loop_1']['assumed']]);
        $this->assertSame(['Total is 299 with shipping.', 'Prompt 3'], [$st['loop_2']['text'], $st['loop_2']['source']]);
        $this->assertSame(['Total is 299 with shipping.', 'Prompt 3 (assumed)', true], [$st['loop_3']['text'], $st['loop_3']['source'], $st['loop_3']['assumed']]);
        $this->assertSame(['Your order is confirmed: 199 + SF 99 = 298.', 'Loop 3 Form (order confirmation)'], [$st['loop_3_form']['text'], $st['loop_3_form']['source']]);

        // No flow: every loop is Prompt N, assumed.
        $this->s()->set('Page Dos', 'chatbot', 'prompt_1', 'P1 text');
        $st = app(PromoStages::class)->forPage('Page Dos');
        $this->assertSame(['P1 text', 'Prompt 1 (assumed)', true], [$st['loop_1']['text'], $st['loop_1']['source'], $st['loop_1']['assumed']]);
        $this->assertSame('', $st['ad']['text']);
    }

    public function test_S_377_2_loop_prompts_follow_the_chat_status_branch_and_a_condition_set_exit(): void
    {
        $labels = ['prompt_1' => 'Prompt 1', 'prompt_2' => 'Prompt 2', 'prompt_3' => 'Sales Prompt'];
        $graph = ['nodes' => [
            ['id' => 'a', 'type' => 'condition_set', 'config' => ['rows' => [['id' => 'rowloop3', 'variable' => 'chat_status', 'rule' => 'is', 'value' => 'LOOP 3', 'then' => 'exit']]]],
            ['id' => 'b', 'type' => 'ai', 'config' => ['system' => '{{Sales Prompt}} and {{Prompt 1}}']],
        ], 'edges' => [['from' => 'a', 'port' => 'exit_rowloop3', 'to' => 'b']]];

        $this->assertSame([3 => ['prompt_3', 'prompt_1']], PromoStages::loopPrompts($graph, $labels));
        $this->assertSame([], PromoStages::loopPrompts(null, $labels));
    }

    public function test_S_377_3_the_answer_is_stored_per_page_with_first_sf_promo_and_price_differs(): void
    {
        $this->fullPage();
        $this->answer = self::answer();

        $this->assertSame('saved', app(PromoAi::class)->run('Page Uno'));
        $this->assertSame(1, $this->aiCalls());
        // The page text went in as data between markers.
        $this->assertStringContainsString("<<<STAGE loop_1\nPrice is 199 plus shipping 99, total 298.\nSTAGE loop_1>>>", $this->asked[0]);
        $this->assertStringStartsWith('STAGES: ad, main_flow, fill_up_form, loop_1, loop_2, loop_3, loop_3_form', $this->asked[0]);

        $row = DB::table('page_settings')->where('provider', 'analyst')->where('key', 'promo_ai')->where('active', true)->first();
        $this->assertSame('Page Uno', $row->page_name);
        $stored = json_decode($row->value, true);
        $this->assertSame(['ok', 'loop_1', '199 + SF 99 = 298', '2026-12-13 10:00'], [$stored['status'], $stored['first'], $stored['promo'], $stored['at']]);
        $view = PromoAi::view($stored);
        $this->assertSame(['Loop 1', 'amber', 4], [$view['first_label'], $view['color'], $view['rank']]);
        $this->assertSame('Price differs: Loop 1 298 / Loop 2 299', $view['differs']);
        $this->assertSame(['price', 'price', 'none', 'sf', 'sf', 'none', 'sf'], array_column($view['stages'], 'mark'));
        $this->assertTrue($view['stages'][5]['assumed']);
        // The cost is logged with the answer.
        $log = DB::table('chatbot_content_answers')->where('kind', 'promo')->first();
        $this->assertSame(['Page Uno', 1000, 100], [$log->page_name, (int) $log->tokens_in, (int) $log->tokens_out]);
    }

    public function test_S_377_4_a_bad_answer_is_an_analysis_failed_state_and_clean_refuses_bad_shapes(): void
    {
        $this->fullPage();
        // Amendment 457-1: a wrong type fails (stages left out are no longer a failure: see the omitted case below).
        $this->answer = ['stages' => ['ad' => ['price' => '₱199']]];
        $this->assertSame('saved', app(PromoAi::class)->run('Page Uno'));
        $view = PromoAi::view(app(PromoAi::class)->stored('Page Uno'));
        $this->assertSame(['failed', null, 'The AI answer was not in the expected shape.'], [$view['status'], $view['rank'], $view['error']]);
        $this->assertSame(0, DB::table('chatbot_content_answers')->count(), 'a bad answer is not reused');
        // Only the ad answered: the other stages state nothing; the page is analysed, not failed.
        $this->answer = ['stages' => ['ad' => ['price' => 199]]];
        app(PromoAi::class)->run('Page Uno', 'force');
        $this->assertSame('ok', PromoAi::view(app(PromoAi::class)->stored('Page Uno'))['status']);
        DB::table('chatbot_content_answers')->delete();

        $this->answer = 'not json at all';
        app(PromoAi::class)->run('Page Uno', 'force');
        $this->assertSame('The AI did not answer.', PromoAi::view(app(PromoAi::class)->stored('Page Uno'))['error']);

        $ok = ['price' => '199', 'sf' => null, 'total' => 298.5, 'sf_shown' => 'true', 'quote' => "  a\n quote "];
        // Spec 457: each stage also carries its misc fee (null when the stage states none).
        $this->assertSame(['x' => ['price' => 199.0, 'sf' => null, 'total' => 298.5, 'sf_shown' => true, 'quote' => 'a quote', 'misc_fee' => null]], PromoAi::clean(['stages' => ['x' => $ok]], ['x']));
        // Amendment 457-1: a stage that is left out states nothing (it is no longer a failure); wrong types still fail.
        $this->assertSame(['x' => ['price' => null, 'sf' => null, 'total' => null, 'sf_shown' => false, 'quote' => '', 'misc_fee' => null]], PromoAi::clean(['stages' => []], ['x']));
        foreach ([
            'stage not an object' => ['stages' => ['x' => 'cheap']],
            'no stages' => ['x' => $ok],
            'text price' => ['stages' => ['x' => ['price' => '₱199'] + $ok]],
            'negative' => ['stages' => ['x' => ['sf' => -5] + $ok]],
            'sf_shown not bool' => ['stages' => ['x' => ['sf_shown' => 'yes'] + $ok]],
            'quote not text' => ['stages' => ['x' => ['quote' => ['a']] + $ok]],
        ] as $why => $bad) {
            $this->assertNull(PromoAi::clean($bad, ['x']), $why);
        }
    }

    public function test_S_377_5_the_same_text_is_not_asked_again_and_ads_change_only_in_the_daily_run(): void
    {
        $this->fullPage();
        $this->answer = self::answer();
        $ai = app(PromoAi::class);
        $this->assertSame('saved', $ai->run('Page Uno'));
        $this->assertSame('skipped', $ai->run('Page Uno'));
        $this->assertSame('skipped', $ai->run('Page Uno', 'changed'));
        $this->assertSame(1, $this->aiCalls());

        // New ad copy: the save sweep does not ask (ads are the daily run's), the daily run does.
        DB::table('ad_campaign_creatives')->where('ad_id', '9001')->update(['body_ad_settings' => 'Only 199 + free shipping!']);
        $this->assertSame('skipped', $ai->run('Page Uno', 'changed'));
        $this->assertSame('saved', $ai->run('Page Uno', 'daily'));
        $this->assertSame(2, $this->aiCalls());

        // A loop prompt saved: the sweep asks.
        $this->values('Page Uno', ['prompt_2' => 'Price is 199, SF 100, total 299.']);
        $this->assertSame('saved', $ai->run('Page Uno', 'changed'));
        $this->assertSame(3, $this->aiCalls());

        // Back to the earlier text: the logged answer is reused (no AI call); force asks again.
        $this->values('Page Uno', ['prompt_2' => 'Price is 199 plus shipping 99, total 298.']);
        $this->assertSame('saved', $ai->run('Page Uno', 'changed'));
        $this->assertSame(3, $this->aiCalls());
        // (the same answer in the same minute: the stored row is not rewritten)
        $this->assertSame('unchanged', $ai->run('Page Uno', 'force'));
        $this->assertSame(4, $this->aiCalls());

        // No key: nothing asked, nothing written.
        config(['services.openai.key' => '']);
        $this->values('Page Uno', ['prompt_2' => 'Changed again 250.']);
        $this->assertSame('no_key', $ai->run('Page Uno', 'changed'));
        $this->assertSame(4, $this->aiCalls());
    }

    public function test_S_377_6_colour_and_sort_rank_follow_the_journey(): void
    {
        $expect = ['ad' => ['green', 7], 'main_flow' => ['green', 6], 'fill_up_form' => ['amber', 5], 'loop_1' => ['amber', 4],
            'loop_2' => ['amber', 3], 'loop_3' => ['red', 2], 'loop_3_form' => ['red', 1], 'never' => ['red', 0]];
        foreach ($expect as $first => [$color, $rank]) {
            $stages = [];
            foreach (PromoStages::STAGES as $k => $l) $stages[$k] = ['mark' => $k === $first ? 'sf' : 'price', 'price' => 199.0, 'sf' => null, 'total' => null, 'quote' => '', 'source' => ''];
            $v = PromoAi::view(['status' => 'ok', 'first' => $first, 'stages' => $stages, 'at' => 'x']);
            $this->assertSame([$color, $rank], [$v['color'], $v['rank']], $first);
        }
        $this->assertSame(['never', 'loop_3_form', 'loop_3', 'loop_2', 'loop_1', 'fill_up_form', 'main_flow', 'ad'], array_keys(PromoAi::RANK));
        $this->assertSame(['status' => 'none', 'rank' => null], PromoAi::view(null));

        // The first stage with the SF counts, a total counts as SF shown, and "never" when none does.
        $r = PromoAi::result(['ad' => ['text' => 'x', 'source' => ''], 'main_flow' => ['text' => 'y', 'source' => '']],
            ['ad' => ['price' => 199.0, 'sf' => null, 'total' => null, 'sf_shown' => false, 'quote' => 'q'], 'main_flow' => ['price' => null, 'sf' => null, 'total' => 298.0, 'sf_shown' => false, 'quote' => 'q2']]);
        $this->assertSame(['main_flow', '298 total with SF'], [$r['first'], $r['promo']]);
        $r = PromoAi::result(['ad' => ['text' => 'x', 'source' => '']], ['ad' => ['price' => 199.0, 'sf' => 0.0, 'total' => null, 'sf_shown' => true, 'quote' => '']]);
        $this->assertSame(['ad', '199 + free SF = 199'], [$r['first'], $r['promo']]);
        $this->assertSame('never', PromoAi::result([], [])['first']);
        $this->assertNull(PromoAi::differs(['ad' => ['price' => 199.0, 'sf' => 99.0, 'total' => null], 'loop_1' => ['price' => 199.0, 'sf' => null, 'total' => 298.0]]));
        $this->assertSame('Price differs: Main flow 298 / Loop 3 299', PromoAi::differs(['main_flow' => ['price' => null, 'sf' => null, 'total' => 298.0], 'loop_3' => ['price' => 199.0, 'sf' => 100.0, 'total' => null]]));
    }

    public function test_S_377_7_ad_groups_that_override_a_stage_are_analysed_and_shown_in_one_line(): void
    {
        $this->fullPage();
        $groups = app(AdGroups::class);
        $groups->setMode('Page Uno', true);
        $this->assertTrue($groups->save('Page Uno', null, 'Toner', ['9001'], ['main_flow' => 'Toner only 249 + SF 50'])['ok']);
        $this->assertTrue($groups->save('Page Uno', null, 'Same as page', ['555'], [])['ok']); // overrides nothing: not analysed
        $this->answer = self::answer();
        app(PromoAi::class)->run('Page Uno');
        $this->assertSame(2, $this->aiCalls());
        $this->assertStringContainsString('Toner only 249 + SF 50', $this->asked[1]);
        $this->assertStringContainsString('Ad 9001', $this->asked[1], 'the group\'s own ad');

        $view = PromoAi::view(app(PromoAi::class)->stored('Page Uno'));
        $this->assertSame(['+1 ad group: SF first shown Loop 1', false, 'Toner: Loop 1 (199 + SF 99 = 298)'], [$view['groups']['text'], $view['groups']['red'], $view['groups']['hover']]);

        // A group that shows the SF later than the page turns the line red; the sort uses the page's own result.
        $this->values('Page Uno', ['loop_3_form' => 'Confirmed! Ships soon.']); // changes the text, so it is asked again
        $this->answer = self::answer(['loop_1' => ['price' => 199, 'sf' => null, 'total' => null, 'sf_shown' => false, 'quote' => ''],
            'loop_2' => ['price' => null, 'sf' => null, 'total' => null, 'sf_shown' => false, 'quote' => ''],
            'main_flow' => ['price' => 199, 'sf' => 99, 'total' => null, 'sf_shown' => true, 'quote' => 'x']]);
        app(PromoAi::class)->run('Page Uno');
        $stored = app(PromoAi::class)->stored('Page Uno');
        $stored['groups'][0]['first'] = 'loop_3_form';
        $view = PromoAi::view($stored);
        $this->assertSame(['main_flow', 6, true, '+1 ad group: SF first shown Loop 3 form'], [$view['first'], $view['rank'], $view['groups']['red'], $view['groups']['text']]);
    }

    public function test_S_377_8_the_list_shows_the_stored_result_and_never_calls_the_ai(): void
    {
        $this->page('Page Dos', '1002');
        $this->fullPage();
        $this->answer = self::answer();
        app(PromoAi::class)->run('Page Uno');
        $this->asked = [];
        Http::fake(['api.openai.com/*' => fn () => $this->fail('the page called the AI')]);
        $this->actingAs($this->user());

        $this->get('/chatbot/pages/table')->assertOk()->assertSee('Re-analyse promos');
        $data = $this->getJson('/chatbot/data')->assertOk()->json();
        $this->getJson('/chatbot/data?first=1')->assertOk();
        foreach (['stats', 'checks'] as $part) $this->getJson('/chatbot/data/extra?part=' . $part)->assertOk();
        $this->assertSame([], $this->asked);
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'openai'));

        $row = collect($data['rows'])->firstWhere('page', 'Page Uno');
        $this->assertSame(['ok', 'loop_1', 'SF first shown'], [$row['promo']['status'], $row['promo']['first'], 'SF first shown']);
        $this->assertTrue($data['promo_reanalyse']);
        $this->assertSame(['status' => 'none', 'rank' => null], collect($data['rows'])->firstWhere('page', 'Page Dos')['promo']);
        // The analysis is not a botfield: not a column, not in Changes.
        $this->assertNotContains('promo_ai', array_column($data['columns'], 'key'));
        $this->assertSame([], collect($this->getJson('/chatbot/changes')->json('entries'))->where('field', 'promo_ai')->all());
    }

    public function test_S_377_9_reanalyse_is_ceo_only_and_queued_for_the_page(): void
    {
        $this->fullPage();
        $this->answer = self::answer();
        $this->navLinkForMarketing();
        $this->actingAs($this->user('Marketing', 'mkt@example.test'));
        $this->postJson('/chatbot/promo', ['page_name' => 'Page Uno'])->assertForbidden();
        $this->assertSame(0, $this->aiCalls());
        $this->assertFalse($this->getJson('/chatbot/data')->assertOk()->json('promo_reanalyse'));

        $this->actingAs($this->user());
        $this->postJson('/chatbot/promo', ['page_name' => 'Nope'])->assertStatus(422);
        $this->postJson('/chatbot/promo', ['page_name' => 'Page Uno'])->assertOk()->assertJson(['status' => 'queued', 'pages' => 1]);
        $this->assertSame(1, $this->aiCalls()); // the sync queue of the tests ran it
        $this->postJson('/chatbot/promo', ['page_name' => 'Page Uno'])->assertOk();
        $this->assertSame(2, $this->aiCalls(), 'Re-analyse asks again even when nothing changed');
    }

    private function navLinkForMarketing(): void
    {
        if (!Schema::hasTable('nav_links')) Artisan::call('migrate', ['--path' => 'database/migrations/2026_05_18_140000_create_nav_links_and_visibility_tables.php', '--force' => true]);
        $id = DB::table('nav_links')->insertGetId(['key' => 'chatblast', 'label' => 'Chatblast', 'route_url' => '/chatblast', 'icon' => 'x', 'active_pattern' => 'chatblast*',
            'is_active' => true, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('nav_link_role_visibility')->insert(['nav_link_id' => $id, 'role' => 'Marketing', 'is_visible' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_S_377_10_runs_daily_and_on_saves_debounced(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'chatbot:promo-analyse'))->values();
        $this->assertCount(2, $events);
        $this->assertSame(['10 3 * * *', '*/2 * * * *'], $events->map(fn ($e) => $e->expression)->all());

        $this->fullPage();
        $this->answer = self::answer();
        app(PromoAi::class)->run('Page Uno'); // the sweep only looks at pages that have a result
        $this->asked = [];
        Cache::forget(PromoAi::CHANGED);
        $this->s()->set('Page Uno', 'botcake', 'token_status', 'ok', false, null, true);
        $this->assertNull(Cache::get(PromoAi::CHANGED), 'a non-stage setting does not mark');
        $this->values('Page Uno', ['prompt_2' => 'Price 199 SF 99.']);
        $this->assertNotNull(Cache::get(PromoAi::CHANGED));

        $this->artisan('chatbot:promo-analyse', ['--changed' => true])->assertExitCode(0);
        $this->assertSame(0, $this->aiCalls(), 'debounced: the save is too recent');
        $this->travel(PromoAi::DEBOUNCE + 1)->seconds();
        $this->artisan('chatbot:promo-analyse', ['--changed' => true])->assertExitCode(0);
        $this->assertSame(1, $this->aiCalls());
        $this->assertNull(Cache::get(PromoAi::CHANGED));
        $this->artisan('chatbot:promo-analyse', ['--changed' => true])->assertExitCode(0);
        $this->assertSame(1, $this->aiCalls(), 'nothing saved since');

        // A published graph marks too.
        ChatbotFlow::first()->update(['graph' => ['nodes' => [['id' => 'n1', 'type' => 'start', 'config' => []]], 'edges' => []]]);
        $this->assertNotNull(Cache::get(PromoAi::CHANGED));

        // The daily run: pages with the bot On only.
        $this->s()->set('Page Uno', 'chatbot', 'active', '0', false, null, true);
        $this->assertSame([], RunPromoAnalysis::pages($this->s()));
        $this->assertSame(['Page Uno'], RunPromoAnalysis::pages($this->s(), false));
    }

    /** The Node helpers of the page (between the markers), run with $script; returns what the script printed as JSON. */
    private function runHelper(string $marker, string $script): mixed
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        if (!auth()->check()) $this->actingAs($this->user());
        $html = $this->get('/chatbot/pages/table')->assertOk()->getContent();
        $this->assertSame(1, preg_match('~// ' . $marker . ':start(.*?)// ' . $marker . ':end~s', $html, $m), $marker . ' is on the page');
        $file = tempnam(sys_get_temp_dir(), 'pa') . '.mjs';
        file_put_contents($file, $m[1] . "\n" . $script);
        try {
            $p = new Process([$node, $file]);
            $p->run();
            $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

            return json_decode($p->getOutput(), true);
        } finally {
            @unlink($file);
        }
    }

    public function test_S_377_11_every_column_sorts_both_ways_with_unknown_values_last(): void
    {
        $out = $this->runHelper('pages-sort', <<<'JS'
            const rows = [
                {page: 'Beta', active: true, connected: ['Forbeast'], cells: {flow: 'Main', price: '1299'}, today: 5, last_chat: '2026-12-13 09:00', promo: {rank: 4}, bot: 'Forbeast', check: 'ok'},
                {page: 'alpha', active: false, connected: [], cells: {price: '199'}, today: 12, last_chat: '2026-12-13 10:30', promo: {rank: 0}, bot: 'Botcake', check: 'x'},
                {page: 'Gamma', active: true, connected: ['Botcake', 'Forbeast'], cells: {flow: 'Alt', price: ''}, promo: {status: 'none', rank: null}, bot: 'Botcake', check: 'Not checked'},
                {page: 'Delta', active: true, connected: ['Botcake'], cells: {flow: 'Main', price: '299'}, today: 0, last_chat: null, promo: {rank: 7}, bot: 'Forbeast', check: 'warn'},
            ];
            const ctx = {bot: r => r.bot, check: r => r.check};
            const by = (key, dir) => PagesSort.apply(rows, {key, dir}, (r, k) => PagesSort.value(r, k, ctx)).map(r => r.page);
            const out = {};
            for (const key of ['page', 'active', 'bot', 'connected', 'flow', 'check', 'today', 'last_chat', 'promo', 'col:price']) out[key] = [by(key, 'asc'), by(key, 'desc')];
            out.none = PagesSort.apply(rows, null, () => 0).map(r => r.page);
            out.cycle = [PagesSort.next(null, 'today'), PagesSort.next({key: 'today', dir: 'asc'}, 'today'), PagesSort.next({key: 'today', dir: 'desc'}, 'today'), PagesSort.next({key: 'today', dir: 'desc'}, 'page')];
            console.log(JSON.stringify(out));
            JS);

        $this->assertSame([
            'page' => [['alpha', 'Beta', 'Delta', 'Gamma'], ['Gamma', 'Delta', 'Beta', 'alpha']],
            'active' => [['alpha', 'Beta', 'Gamma', 'Delta'], ['Beta', 'Gamma', 'Delta', 'alpha']],
            'bot' => [['alpha', 'Gamma', 'Beta', 'Delta'], ['Beta', 'Delta', 'alpha', 'Gamma']],
            'connected' => [['Delta', 'Gamma', 'Beta', 'alpha'], ['Beta', 'Gamma', 'Delta', 'alpha']],
            'flow' => [['Gamma', 'Beta', 'Delta', 'alpha'], ['Beta', 'Delta', 'Gamma', 'alpha']],
            'check' => [['alpha', 'Delta', 'Beta', 'Gamma'], ['Beta', 'Delta', 'alpha', 'Gamma']],
            'today' => [['Delta', 'Beta', 'alpha', 'Gamma'], ['alpha', 'Beta', 'Delta', 'Gamma']],
            'last_chat' => [['Beta', 'alpha', 'Gamma', 'Delta'], ['alpha', 'Beta', 'Gamma', 'Delta']],
            'promo' => [['alpha', 'Beta', 'Delta', 'Gamma'], ['Delta', 'Beta', 'alpha', 'Gamma']],
            'col:price' => [['alpha', 'Delta', 'Beta', 'Gamma'], ['Beta', 'Delta', 'alpha', 'Gamma']],
            'none' => ['Beta', 'alpha', 'Gamma', 'Delta'],
            'cycle' => [['key' => 'today', 'dir' => 'asc'], ['key' => 'today', 'dir' => 'desc'], null, ['key' => 'page', 'dir' => 'asc']],
        ], $out);
    }

    public function test_S_377_12_the_rendered_cell_reads_line_by_line(): void
    {
        $this->fullPage();
        $this->answer = self::answer();
        app(PromoAi::class)->run('Page Uno');
        $this->actingAs($this->user());
        $promo = collect($this->getJson('/chatbot/data')->assertOk()->json('rows'))->firstWhere('page', 'Page Uno')['promo'];
        $out = $this->runHelper('promo-cell', 'const p = ' . json_encode($promo) . ";\nconsole.log(JSON.stringify({text: PromoCell.text(p), lines: PromoCell.lines(p), none: PromoCell.text({status: 'none'}), failed: PromoCell.text({status: 'failed', at: '2026-12-13 03:10', error: 'x'})}));");

        $this->assertSame(implode("\n", [
            'SF first shown: Loop 1',
            '199 + SF 99 = 298',
            'Ad            price only',
            'Main flow     price only',
            'Fill-up form  —',
            'Loop 1        ✓ SF',
            'Loop 2        ✓ SF',
            'Loop 3        —',
            'Loop 3 form   ✓ SF',
            'Price differs: Loop 1 298 / Loop 2 299',
            'Analysed 2026-12-13 10:00',
        ]), $out['text']);
        $stage = collect($out['lines'])->firstWhere('label', 'Loop 2');
        $this->assertSame("\"Total is 299 with shipping.\"\nFrom: Prompt 3", $stage['title']);
        $this->assertSame("No price or shipping fee in this stage.\nFrom: Prompt 3 (assumed)", collect($out['lines'])->firstWhere('label', 'Loop 3')['title']);
        $this->assertStringContainsString('order confirmation', collect($out['lines'])->firstWhere('label', 'Loop 3 form')['title']);
        $this->assertSame('text-amber-700', explode(' ', $out['lines'][0]['cls'])[1]);
        $this->assertSame('Not analysed yet', $out['none']);
        $this->assertSame("Analysis failed\nTried 2026-12-13 03:10", $out['failed']);

        // The page's whole script still parses (one syntax error would break the whole page).
        $html = $this->get('/chatbot/pages/table')->getContent();
        $script = collect(explode('<script>', $html))->first(fn ($part) => str_contains($part, 'pages-sort:start'));
        $file = tempnam(sys_get_temp_dir(), 'pap') . '.js';
        file_put_contents($file, explode('</script>', $script)[0]);
        $check = new Process([(new ExecutableFinder())->find('node'), '--check', $file]);
        $check->run();
        @unlink($file);
        $this->assertTrue($check->isSuccessful(), $check->getErrorOutput());
        $this->assertStringContainsString('Promo (AI)', $html);
    }
    // Review fixes

    public function test_S_377_16_the_sweep_ends_well_inside_its_lock_and_starts_no_call_after_its_deadline(): void
    {
        $sweep = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'chatbot:promo-analyse --changed'));
        $this->assertTrue($sweep->withoutOverlapping);
        // Worst case: the budget, one AI call started just before it, and a margin of 2 minutes for the reads.
        $this->assertLessThanOrEqual($sweep->expiresAt * 60, RunPromoAnalysis::budget('changed') + PromoAi::CALL_SECONDS + 120);
        $this->assertLessThanOrEqual((new RunPromoAnalysis())->timeout, RunPromoAnalysis::budget('daily') + PromoAi::CALL_SECONDS + 120);
        $ai = new \ReflectionClass(\App\Services\Chatbot\ContentAi::class);
        $this->assertSame(PromoAi::CALL_SECONDS, $ai->getConstant('CONNECT_TIMEOUT') + $ai->getConstant('TIMEOUT'));

        $this->fullPage();
        $this->answer = self::answer();
        $this->assertSame('deferred', app(PromoAi::class)->run('Page Uno', 'daily', null, microtime(true) - 1));
        $this->assertSame(0, $this->aiCalls());
        $this->assertNull(app(PromoAi::class)->stored('Page Uno'));
    }

    public function test_S_377_17_the_sweep_takes_bot_on_pages_with_a_result_only_and_queue_starts_the_daily_run(): void
    {
        $this->fullPage();
        $this->answer = self::answer();
        // No result yet: the sweep does not backfill.
        $this->assertSame(['skipped' => 1], (new RunPromoAnalysis(null, 'changed'))->handle($this->s()));
        $this->assertSame(0, $this->aiCalls());

        app(PromoAi::class)->run('Page Uno');
        $this->values('Page Uno', ['prompt_2' => 'Price 199 SF 99.']);
        $this->s()->set('Page Uno', 'chatbot', 'active', '0', false, null, true);
        $this->assertSame([], (new RunPromoAnalysis(null, 'changed'))->handle($this->s()), 'bot Off: not in the sweep');
        $this->assertSame(1, $this->aiCalls());
        $this->s()->set('Page Uno', 'chatbot', 'active', '1', false, null, true);
        $this->assertSame(['saved' => 1], (new RunPromoAnalysis(null, 'changed'))->handle($this->s()));

        \Illuminate\Support\Facades\Queue::fake();
        $this->artisan('chatbot:promo-analyse', ['--queue' => true])->assertExitCode(0);
        \Illuminate\Support\Facades\Queue::assertPushed(RunPromoAnalysis::class, fn ($j) => $j->page === null && $j->mode === 'daily' && $j->company === null);
        $this->artisan('chatbot:promo-analyse', ['--queue' => true, '--force' => true])->assertExitCode(1);
    }

    public function test_S_377_18_the_ads_are_read_by_the_newest_day_and_not_at_all_when_the_sweep_has_no_text_change(): void
    {
        $this->fullPage();
        $this->answer = self::answer();
        $sql = [];
        DB::listen(function ($e) use (&$sql) { $sql[] = $e->sql; });
        app(PromoAi::class)->run('Page Uno');
        $ads = array_values(array_filter($sql, fn ($q) => str_contains($q, '"ads_manager_reports"')));
        $this->assertNotEmpty($ads);
        $this->assertSame([], array_values(array_filter($ads, fn ($q) => stripos($q, 'max(') !== false)), 'no MAX over the rows');
        $this->assertStringContainsString('order by "day" desc limit 1', $ads[0]);

        // The sweep with nothing changed: no ad read.
        $sql = [];
        $this->assertSame(['skipped' => 1], (new RunPromoAnalysis(null, 'changed'))->handle($this->s()));
        $this->assertSame([], array_values(array_filter($sql, fn ($q) => str_contains($q, 'ads_manager_reports') || str_contains($q, 'ad_campaign_creatives'))));
    }

    public function test_S_377_19_promo_answers_do_not_change_the_check_fingerprint(): void
    {
        $this->fullPage();
        $check = app(\App\Services\Chatbot\ChatbotPageCheck::class);
        $before = $check->prints('Page Uno');
        $this->answer = self::answer();
        app(PromoAi::class)->run('Page Uno');
        $this->assertSame(1, DB::table('chatbot_content_answers')->where('kind', 'promo')->count());
        $after = $check->prints('Page Uno');
        $this->assertSame([$before['answers'], $before['answers_max']], [$after['answers'], $after['answers_max']]);
    }

    public function test_S_377_20_a_quote_that_is_not_in_the_stage_text_is_not_shown(): void
    {
        $stages = ['main_flow' => ['text' => "Hello!  Our SERUM\nis only 199.", 'source' => 'Main Flow']];
        $a = fn ($q) => ['main_flow' => ['price' => 199.0, 'sf' => null, 'total' => null, 'sf_shown' => false, 'quote' => $q]];
        $this->assertSame('our serum is only 199.', PromoAi::result($stages, $a('our serum is only 199.'))['stages']['main_flow']['quote']);
        $r = PromoAi::result($stages, $a('Our serum is only 149 with free shipping.'));
        $this->assertSame([PromoAi::NO_QUOTE, 'price', 199.0], [$r['stages']['main_flow']['quote'], $r['stages']['main_flow']['mark'], $r['stages']['main_flow']['price']]);
        $this->assertSame('', PromoAi::result($stages, $a(''))['stages']['main_flow']['quote']);
    }

    public function test_S_377_21_price_differs_goes_by_totals_first(): void
    {
        $s = fn ($price, $sf, $total) => ['price' => $price, 'sf' => $sf, 'total' => $total];
        // Two totals that agree: no line, even with different prices.
        $this->assertNull(PromoAi::differs(['ad' => $s(199.0, null, 298.0), 'loop_1' => $s(249.0, 49.0, null), 'loop_2' => $s(149.0, null, null)]));
        // Two totals that differ: the totals.
        $this->assertSame('Price differs: Ad 298 / Loop 1 299', PromoAi::differs(['ad' => $s(199.0, null, 298.0), 'loop_1' => $s(null, null, 299.0)]));
        // Fewer than two totals: the prices.
        $this->assertSame('Price differs: Ad 199 / Loop 2 149', PromoAi::differs(['ad' => $s(199.0, null, 298.0), 'loop_2' => $s(149.0, null, null)]));
        $this->assertNull(PromoAi::differs(['ad' => $s(199.0, null, null), 'loop_2' => $s(199.0, null, null)]));
    }

    public function test_S_377_22_reanalyse_adds_its_own_answer_row_and_keeps_the_shared_one(): void
    {
        $this->fullPage();
        $this->answer = self::answer();
        app(PromoAi::class)->run('Page Uno');
        $shared = DB::table('chatbot_content_answers')->where('kind', 'promo')->first();
        $this->answer = self::answer(['loop_2' => ['price' => null, 'sf' => null, 'total' => 300, 'sf_shown' => true, 'quote' => 'x']]);
        app(PromoAi::class)->run('Page Uno', 'force');
        $this->assertSame(2, DB::table('chatbot_content_answers')->where('kind', 'promo')->count());
        $this->assertSame($shared->answer, DB::table('chatbot_content_answers')->where('cache_key', $shared->cache_key)->value('answer'));
    }

    public function test_S_377_23_flow_sorts_by_the_label_the_cell_shows(): void
    {
        $out = $this->runHelper('pages-sort', <<<'JS'
            const rows = [
                {page: 'A', cells: {flow: 'Zeta flow'}},
                {page: 'B', cells: {}, flow_text: 'Alpha old text'},
                {page: 'C', cells: {}},
                {page: 'D', cells: {flow: 'Main'}},
            ];
            const by = dir => PagesSort.apply(rows, {key: 'flow', dir}, (r, k) => PagesSort.value(r, k, {bot: () => '', check: () => ''})).map(r => r.page);
            console.log(JSON.stringify([by('asc'), by('desc')]));
            JS);

        $this->assertSame([['D', 'B', 'A', 'C'], ['A', 'B', 'D', 'C']], $out);
    }
}
