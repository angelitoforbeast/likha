<?php

namespace Tests\Feature\Chatblast;

use App\Models\PageSetting;
use App\Services\Chatbot\PageSettingsApi;
use App\Services\Chatbot\PromoAi;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Feature\Company\S368b\A\TwoCompanies;

require_once __DIR__ . '/../Company/368b/A/TwoCompanies.php';

/**
 * Spec 458: the history of a page's Pricing (AI) analysis (page_settings analyst.promo_ai, one row per analysis) on the
 * Page settings list: newest first, the pricing lines of each run as the 457 cell draws them, read only (no Restore),
 * the viewer's own company's pages only, and a bounded read.
 */
class PricingHistory458Test extends ChatblastTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake(['api.openai.com/*' => fn () => $this->fail('the history called the AI')]);
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
    }

    private function s(): PageSettings
    {
        return app(PageSettings::class);
    }

    /** One stored analysis of $page (what PromoAi::run writes): ok with the pricing of spec 457, or the failed state. */
    private function analysed(string $page, string $at, float $total = 318, string $status = 'ok'): void
    {
        $a = fn ($v, $q = '') => ['amount' => $v, 'quote' => $q];
        $stage = fn ($price, $sf, $tot, $misc, $quote) => ['mark' => 'sf', 'price' => $price, 'sf' => $sf, 'misc_fee' => $misc, 'total' => $tot, 'quote' => $quote, 'source' => 'Loop 1 botfield'];
        $json = ['v' => PromoAi::VERSION, 'hash' => 'h' . $at, 'base' => 'b', 'at' => $at, 'model' => 'gpt-x', 'status' => 'ok', 'first' => 'loop_1', 'promo' => '199 + SF 99 = ' . $total,
            'stages' => ['loop_1' => $stage(199, 99, $total, 20, 'Only 199 + SF 99, total ' . $total)],
            'pricing' => ['price' => $a(199, 'Only 199!'), 'sf' => $a(99), 'misc_fee' => $a(20, 'Handling 20'), 'total' => $a($total), 'first_shown' => 'loop_1']];
        if ($status !== 'ok') $json = ['v' => PromoAi::VERSION, 'at' => $at, 'status' => 'failed', 'error' => 'The AI did not answer.'];
        $this->s()->set($page, PromoAi::PROVIDER, PromoAi::KEY, json_encode($json), false, null, true, 'auto');
    }

    private function history(string $page): \Illuminate\Testing\TestResponse
    {
        return $this->getJson('/chatbot/pages-api/pricing-history?page=' . rawurlencode($page));
    }

    public function test_458_1_three_analyses_newest_first_with_the_pricing_lines_of_each_run(): void
    {
        $this->page('Page Uno', '1001');
        $this->s()->set('Page Uno', 'chatbot', 'price', '318');
        $this->analysed('Page Uno', '2026-12-20 03:10');
        $this->analysed('Page Uno', '2026-12-21 03:10', 318, 'failed');
        // The COD changes before the third run: each run is checked against the PRICE of its own time.
        $this->s()->set('Page Uno', 'chatbot', 'price', '299');
        $this->analysed('Page Uno', '2026-12-22 03:10');
        $this->actingAs($this->user());

        $res = $this->history('Page Uno')->assertOk();
        $e = $res->json('entries');
        $this->assertSame('Page Uno', $res->json('page'));
        $this->assertSame(50, $res->json('limit'));
        $this->assertCount(3, $e);
        $this->assertSame(['2026-12-22 03:10', '2026-12-21 03:10', '2026-12-20 03:10'], array_column($e, 'analysed_at'), 'newest first');
        $this->assertSame([true, false, false], array_column($e, 'current'));
        $this->assertTrue($e[0]['id'] > $e[1]['id'] && $e[1]['id'] > $e[2]['id']);
        $this->assertSame(['Analysis run', 'Analysis run', 'Analysis run'], array_column($e, 'by'));
        $this->assertSame('gpt-x', $e[0]['model']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d$/', $e[0]['saved_at']);

        // The 457 cell's data per run: amounts, first shown, the red checks (against the COD of that time), warnings.
        $this->assertSame(['ok', '199', '99', '20', '318', 'Loop 1'], [$e[0]['pricing']['status'], $e[0]['pricing']['price']['text'], $e[0]['pricing']['sf']['text'],
            $e[0]['pricing']['misc_fee']['text'], $e[0]['pricing']['total']['text'], $e[0]['pricing']['first_shown_label']]);
        $this->assertSame(['Total 318 ≠ COD 299'], $e[0]['pricing']['checks']);
        $this->assertSame([], $e[2]['pricing']['checks'], 'the first run was checked against the PRICE of its time (318)');
        $this->assertSame(['failed', 'Analysis failed', 'The AI did not answer.'], [$e[1]['pricing']['status'], $e[1]['pricing']['text'], $e[1]['pricing']['error']]);
        $this->assertSame([], $e[1]['stages']);
        // The stage quotes (shown on expand).
        $this->assertSame([['key' => 'loop_1', 'label' => 'Loop 1', 'mark' => 'sf', 'quote' => 'Only 199 + SF 99, total 318', 'source' => 'Loop 1 botfield']],
            array_map(fn ($s) => array_intersect_key($s, array_flip(['key', 'label', 'mark', 'quote', 'source'])), $e[0]['stages']));
        // The stored JSON itself (hashes) is not sent.
        $this->assertStringNotContainsString('"hash"', $res->getContent());

        // A page ID works as on the other actions; a page with no analysis has an empty history.
        $this->assertCount(3, $this->history('1001')->assertOk()->json('entries'));
        $this->page('Page Dos', '1002');
        $this->assertSame([], $this->history('Page Dos')->assertOk()->json('entries'));
        $this->assertSame('GET', PageSettingsApi::ACTIONS['pricing-history']);
        $this->postJson('/chatbot/pages-api/pricing-history', ['page' => 'Page Uno'])->assertStatus(405);
    }

    public function test_458_2_read_only_no_restore_of_an_analysis_row(): void
    {
        $this->page('Page Uno', '1001');
        $this->analysed('Page Uno', '2026-12-20 03:10', 300);
        $this->analysed('Page Uno', '2026-12-21 03:10');
        $this->actingAs($this->user());

        $content = $this->history('Page Uno')->assertOk()->getContent();
        $this->assertStringNotContainsStringIgnoringCase('restor', $content, 'no Restore for an analysis row');
        // The botfield Restore refuses the old analysis row, so the analysis stays as the run wrote it.
        $old = PageSetting::where('provider', PromoAi::PROVIDER)->where('key', PromoAi::KEY)->where('active', false)->value('id');
        $this->postJson('/chatbot/restore', ['id' => $old])->assertStatus(422);
        $this->assertSame('2026-12-21 03:10', app(PromoAi::class)->stored('Page Uno')['at']);
    }

    public function test_458_3_another_company_page_is_not_found(): void
    {
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        $this->twoCompanies();
        $this->analysed('Shop L', '2026-12-21 03:10');
        Company::runAs('incepxion', fn () => $this->analysed('Shop I', '2026-12-21 03:10', 999));
        $user = $this->user('CEO', 'likha-ceo@example.test');
        $this->userOf((int) $user->id, 'likha');
        $this->actingAs($user);

        $this->assertCount(1, $this->history('Shop L')->assertOk()->json('entries'));
        // As the page's other actions (page, values, row): not on the viewer's list = 404, by name or by page ID.
        $this->history('Shop I')->assertNotFound()->assertJsonMissing(['analysed_at' => '2026-12-21 03:10']);
        $this->history('2001')->assertNotFound();
        $this->getJson('/chatbot/pages-api/page?page=Shop%20I')->assertNotFound();
        $this->assertStringNotContainsString('999', $this->history('Shop I')->getContent());
    }

    public function test_458_4_the_read_is_bounded_latest_50_and_the_same_queries_for_3_or_60_runs(): void
    {
        $count = function (string $page): array {
            $this->app->forgetScopedInstances();
            \Illuminate\Support\Facades\Cache::flush();
            $n = 0;
            DB::listen(function () use (&$n) { $n++; });
            $e = $this->history($page)->assertOk()->json('entries');
            app('events')->forget(\Illuminate\Database\Events\QueryExecuted::class);

            return [$n, count($e), $e];
        };
        $this->page('Few', '1001');
        $this->page('Many', '1002');
        for ($i = 1; $i <= 3; $i++) $this->analysed('Few', sprintf('2026-12-%02d 03:10', $i));
        for ($i = 1; $i <= 60; $i++) {
            if ($i % 10 === 0) $this->s()->set('Many', 'chatbot', 'price', (string) (300 + $i));
            $this->analysed('Many', sprintf('2026-11-%02d %02d:10', 1 + intdiv($i, 3), $i % 24), 300 + $i);
        }
        $this->actingAs($this->user());
        $count('Few');

        [$few, $nFew] = $count('Few');
        [$many, $nMany, $e] = $count('Many');
        $this->assertSame(3, $nFew);
        $this->assertSame(PromoAi::HISTORY_LIMIT, $nMany, 'the latest 50 runs only');
        $this->assertSame(50, PromoAi::HISTORY_LIMIT);
        $this->assertSame($few, $many, "3 runs and 60 runs make the same queries ({$few} / {$many})");
        $this->assertSame('360', $e[0]['pricing']['total']['text']);
        $this->assertSame(['Price + SF + Misc = 318 ≠ Total 360'], $e[0]['pricing']['checks'], 'run 60 was checked against PRICE 360 (no COD line)');
        $this->assertSame('311', end($e)['pricing']['total']['text'], 'the oldest shown is run 11');
        $this->assertSame(['Total 311 ≠ COD 310', 'Price + SF + Misc = 318 ≠ Total 311'], end($e)['pricing']['checks']);
        fwrite(STDERR, "\n[458 speed] /chatbot/pages-api/pricing-history: {$few} queries for 3 runs, {$many} for 60\n");
    }

    public function test_458_5_the_list_cell_has_the_history_link_and_the_dialog_draws_each_run(): void
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $root = dirname(__DIR__, 3);
        $call = function (string $fn, array $args) use ($node, $root) {
            $p = new Process([$node, $root . '/tests/js/call-global.cjs', 'CbUi', $root . '/public/js/chatbot-pages-ui.js', $root . '/public/js/chatbot-pages-list.js']);
            $p->setInput(json_encode([['fn' => $fn, 'args' => $args]], JSON_UNESCAPED_UNICODE));
            $p->run();
            $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());
            $out = json_decode($p->getOutput(), true)[0];
            $this->assertArrayNotHasKey('error', $out, $out['error'] ?? '');

            return $out['value'];
        };

        // The link: on a page with a stored analysis (ok, failed or before 457), not on a page never analysed.
        $link = $call('pricingHistoryLink', [['page' => 'Page "Uno"', 'pricing' => ['status' => 'ok', 'at' => '2026-12-22 03:10']]]);
        $this->assertStringContainsString('data-pricing-history="Page &quot;Uno&quot;"', $link);
        $this->assertStringContainsString('>History<', $link);
        $this->assertStringContainsString('type="button"', $link);
        $this->assertNotSame('', $call('pricingHistoryLink', [['page' => 'P', 'pricing' => ['status' => 'failed', 'at' => '2026-12-22 03:10']]]));
        $this->assertNotSame('', $call('pricingHistoryLink', [['page' => 'P', 'pricing' => ['status' => 'none', 'text' => 'Not analysed yet', 'at' => '2026-12-22 03:10']]]));
        $this->assertSame('', $call('pricingHistoryLink', [['page' => 'P', 'pricing' => ['status' => 'none', 'text' => 'Not analysed yet']]]));
        $this->assertSame('', $call('pricingHistoryLink', [['page' => 'P']]), 'a bot that does not send pricing yet');

        // The dialog body: each run with its time, who, the 457 lines (red checks, amber warnings) and the quotes on expand.
        $amt = fn ($text, $quote = '') => ['text' => $text, 'quote' => $quote];
        $entries = [
            ['id' => 9, 'current' => true, 'analysed_at' => '2026-12-22 03:10', 'saved_at' => '2026-12-22 03:11', 'by' => 'Analysis run', 'model' => 'gpt-x',
                'pricing' => ['status' => 'ok', 'price' => $amt('199', 'Only 199!'), 'sf' => $amt('99'), 'misc_fee' => $amt('—'), 'total' => $amt('318'),
                    'first_shown_label' => 'Loop 1', 'checks' => ['Total 318 ≠ COD 299'], 'warnings' => ['Price differs: Loop 1 199 / Loop 3 549'], 'at' => '2026-12-22 03:10'],
                'stages' => [['key' => 'loop_1', 'label' => 'Loop 1', 'mark' => 'sf', 'quote' => 'Only <b>199</b>', 'source' => 'Loop 1 botfield']]],
            ['id' => 4, 'current' => false, 'analysed_at' => '2026-12-21 03:10', 'saved_at' => '2026-12-21 03:11', 'by' => 'Analysis run', 'model' => null,
                'pricing' => ['status' => 'failed', 'text' => 'Analysis failed', 'error' => 'The AI did not answer.', 'at' => '2026-12-21 03:10'], 'stages' => []],
        ];
        $html = $call('pricingHistoryHtml', [$entries, ['$fn' => 'window.CbPagesList.pricingLines']]);
        $this->assertLessThan(strpos($html, '2026-12-21 03:10'), strpos($html, '2026-12-22 03:10'), 'in the order given (newest first)');
        foreach (['Analysed 2026-12-22 03:10', 'Current', 'Analysis run', 'Price 199', 'SF 99', 'Misc —', 'Total 318', 'First shown: Loop 1', 'Total 318 ≠ COD 299',
            'Price differs: Loop 1 199 / Loop 3 549', 'Analysis failed', 'The AI did not answer.', '<details', 'Stage quotes', 'Loop 1 botfield'] as $want) {
            $this->assertStringContainsString($want, $html, $want);
        }
        $this->assertStringContainsString('Only &lt;b&gt;199&lt;/b&gt;', $html, 'the quotes are escaped');
        $this->assertStringContainsString('text-red-700', $html);
        $this->assertStringContainsString('text-amber-800', $html);
        $this->assertStringNotContainsStringIgnoringCase('restore', $html);
        $this->assertStringContainsString('No analysis yet.', $call('pricingHistoryHtml', [[], ['$fn' => 'window.CbPagesList.pricingLines']]));

        // The list draws the link after the pricing cell in the row and in the phone card, and opens the dialog.
        $src = (string) file_get_contents($root . '/public/js/chatbot-pages-list.js');
        $this->assertSame(2, substr_count($src, 'pricingCell(p.pricing) + U.pricingHistoryLink(p)'));
        $this->assertStringContainsString("U.hit(root, t, '[data-pricing-history]')", $src);
        $this->assertStringContainsString('U.pricingHistoryDialog(api, byName(x.dataset.pricingHistory), pricingLines)', $src);
        $ui = (string) file_get_contents($root . '/public/js/chatbot-pages-ui.js');
        $this->assertStringContainsString("api('pricing-history', 'GET'", $ui);
    }
}
