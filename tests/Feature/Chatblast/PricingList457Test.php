<?php

namespace Tests\Feature\Chatblast;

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
 * Spec 457: the "Pricing (AI)" column of the new Page settings list (/chatbot/pages, spec 421): each row carries the
 * stored pricing check (read with the rows the list already reads: no extra query per page, never an AI call), the
 * list script draws it, and a viewer sees their own company's pages only.
 */
class PricingList457Test extends ChatblastTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake(['api.openai.com/*' => fn () => $this->fail('the list called the AI')]);
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
    }

    private function s(): PageSettings
    {
        return app(PageSettings::class);
    }

    /** A stored analysis of $page (what PromoAi::run writes), with the pricing of spec 457 unless $pricing is false. */
    private function analysed(string $page, float $total = 318, bool $pricing = true, string $status = 'ok'): void
    {
        $a = fn ($v, $q = '') => ['amount' => $v, 'quote' => $q];
        $stage = fn ($price, $sf, $tot, $misc = null) => ['mark' => 'sf', 'price' => $price, 'sf' => $sf, 'misc_fee' => $misc, 'total' => $tot, 'quote' => '', 'source' => ''];
        $json = ['v' => PromoAi::VERSION, 'hash' => 'h', 'base' => 'b', 'at' => '2026-12-22 03:10', 'model' => 'm', 'status' => $status, 'first' => 'loop_1', 'promo' => '199 + SF 99 = 298',
            'stages' => ['loop_1' => $stage(199, 99, $total, 20)]];
        if ($status !== 'ok') $json = ['v' => PromoAi::VERSION, 'at' => '2026-12-22 03:10', 'status' => 'failed', 'error' => 'The AI did not answer.'];
        if ($pricing && $status === 'ok') $json['pricing'] = ['price' => $a(199, 'Only 199!'), 'sf' => $a(99), 'misc_fee' => $a(20, 'Handling 20'), 'total' => $a($total), 'first_shown' => 'loop_1'];
        $this->s()->set($page, PromoAi::PROVIDER, PromoAi::KEY, json_encode($json), false, null, true, 'auto');
    }

    private function list(): array
    {
        return collect($this->getJson('/chatbot/pages-api/list')->assertOk()->json('pages'))->keyBy('page')->all();
    }

    public function test_457_list_1_each_row_carries_its_pricing_check_and_the_states(): void
    {
        foreach (['Page Uno' => '1001', 'Page Dos' => '1002', 'Page Tres' => '1003', 'Page Cuatro' => '1004', 'Page Cinco' => '1005'] as $p => $id) $this->page($p, $id);
        $this->s()->set('Page Uno', 'chatbot', 'price', '318');
        $this->s()->set('Page Dos', 'chatbot', 'price', '299');
        $this->analysed('Page Uno');
        $this->analysed('Page Dos');
        $this->analysed('Page Tres', 318, false); // analysed before 457
        $this->analysed('Page Cuatro', 318, true, 'failed');
        $this->actingAs($this->user());

        $rows = $this->list();
        $uno = $rows['Page Uno']['pricing'];
        $this->assertSame(['ok', '199', '99', '20', '318', 'Loop 1', [], '2026-12-22 03:10'],
            [$uno['status'], $uno['price']['text'], $uno['sf']['text'], $uno['misc_fee']['text'], $uno['total']['text'], $uno['first_shown_label'], $uno['checks'], $uno['at']]);
        $this->assertSame(['Only 199!', 'Handling 20'], [$uno['price']['quote'], $uno['misc_fee']['quote']]);
        // The page's COD (PRICE) is 299: the check is red.
        $this->assertSame(['Total 318 ≠ COD 299'], $rows['Page Dos']['pricing']['checks']);
        $this->assertSame(['none', 'Not analysed yet'], [$rows['Page Tres']['pricing']['status'], $rows['Page Tres']['pricing']['text']]);
        $this->assertSame(['failed', 'Analysis failed'], [$rows['Page Cuatro']['pricing']['status'], $rows['Page Cuatro']['pricing']['text']]);
        $this->assertSame(['status' => 'none', 'text' => 'Not analysed yet'], $rows['Page Cinco']['pricing']);
        // The stored JSON itself (stage texts, hashes, groups) is not sent.
        $this->assertStringNotContainsString('"hash"', $this->getJson('/chatbot/pages-api/list')->getContent());
    }

    public function test_457_list_2_the_pricing_is_read_with_the_rows_no_query_per_page_and_no_ai_call(): void
    {
        $count = function (): int {
            $this->app->forgetScopedInstances();
            \Illuminate\Support\Facades\Cache::flush();
            $n = 0;
            DB::listen(function () use (&$n) { $n++; });
            $this->getJson('/chatbot/pages-api/list')->assertOk();
            app('events')->forget(\Illuminate\Database\Events\QueryExecuted::class);

            return $n;
        };
        for ($i = 1; $i <= 30; $i++) $this->page(sprintf('Shop %02d', $i), (string) (5000 + $i));
        $this->actingAs($this->user());
        $count(); // the first request of the process also reads what later ones keep (e.g. the table list)
        $none = $count();
        for ($i = 1; $i <= 30; $i++) $this->analysed(sprintf('Shop %02d', $i));
        $all = $count();

        $this->assertSame($none, $all, "the list with 30 analysed pages makes the same queries as with none ({$none} / {$all})");
        $this->assertSame('ok', $this->list()['Shop 07']['pricing']['status']);
        fwrite(STDERR, "\n[457 speed] /chatbot/pages-api/list, 30 pages: {$none} queries without results, {$all} with\n");
    }

    public function test_457_list_3_the_list_script_draws_the_pricing_column(): void
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $root = dirname(__DIR__, 3);
        $call = function (string $fn, array $args) use ($node, $root) {
            $p = new Process([$node, $root . '/tests/js/call-global.cjs', 'CbPagesList', $root . '/public/js/chatbot-pages-ui.js', $root . '/public/js/chatbot-pages-list.js']);
            $p->setInput(json_encode([['fn' => $fn, 'args' => $args]], JSON_UNESCAPED_UNICODE));
            $p->run();
            $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());
            $out = json_decode($p->getOutput(), true)[0];
            $this->assertArrayNotHasKey('error', $out, $out['error'] ?? '');

            return $out['value'];
        };
        $amt = fn ($text, $quote = '') => ['text' => $text, 'quote' => $quote];
        $ok = ['status' => 'ok', 'price' => $amt('199', 'Only 199!'), 'sf' => $amt('Free'), 'misc_fee' => $amt('—'), 'total' => $amt('199', 'Total 199'),
            'first_shown_label' => 'Loop 2', 'checks' => ['Total 199 ≠ COD 249'], 'at' => '2026-12-22 03:10'];

        $lines = $call('pricingLines', [$ok]);
        $this->assertSame(['Price 199', 'SF Free', 'Misc —', 'Total 199', 'First shown: Loop 2', 'Total 199 ≠ COD 249', 'Analysed 2026-12-22 03:10'], array_column($lines, 'text'));
        $this->assertSame(['"Only 199!"', 'No quote', 'Not stated', '"Total 199"'], array_slice(array_column($lines, 'title'), 0, 4), 'the hover shows the quote');
        $this->assertSame(PromoAi::NO_QUOTE, $call('pricingLines', [['sf' => $amt('99', PromoAi::NO_QUOTE)] + $ok])[1]['title']);
        $this->assertSame('red', $lines[5]['tone']);
        // Amendment 457-1: the stage-to-stage line is amber, after the red checks.
        $warned = $call('pricingLines', [['warnings' => ['Price differs: Loop 1 199 / Loop 3 549']] + $ok]);
        $this->assertSame([['Total 199 ≠ COD 249', 'red'], ['Price differs: Loop 1 199 / Loop 3 549', 'amber'], ['Analysed 2026-12-22 03:10', 'muted']],
            array_map(fn ($l) => [$l['text'], $l['tone']], array_slice($warned, 5)));
        $this->assertSame(['Not analysed yet'], array_column($call('pricingLines', [['status' => 'none', 'text' => 'Not analysed yet']]), 'text'));
        $failed = $call('pricingLines', [['status' => 'failed', 'text' => 'Analysis failed', 'error' => 'The AI did not answer.', 'at' => '2026-12-22 03:10']]);
        $this->assertSame([['Analysis failed', 'red'], ['Tried 2026-12-22 03:10', 'muted']], array_map(fn ($l) => [$l['text'], $l['tone']], $failed));
        $this->assertSame(['Not analysed yet'], array_column($call('pricingLines', [null]), 'text'), 'a bot that does not send it yet');

        // The column is in the header, the rows and the phone cards; the grid has one more track than before.
        $src = (string) file_get_contents($root . '/public/js/chatbot-pages-list.js');
        $this->assertSame(3, substr_count($src, 'Pricing (AI)'), 'header, phone card, and the help text');
        $this->assertStringContainsString('pricingCell(p.pricing)', $src);
        $this->assertStringContainsString("l.tone === 'amber' ? 'text-amber-800'", $src);
        preg_match("/var COLS = 'grid grid-cols-\\[([^\\]]+)\\]/", $src, $m);
        $this->assertCount(12, explode('_', $m[1]));
    }

    public function test_457_list_4_a_viewer_sees_the_pricing_of_their_own_company_pages_only(): void
    {
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        $this->twoCompanies();
        $this->s()->set('Shop L', 'chatbot', 'price', '318');
        $this->analysed('Shop L');
        Company::runAs('incepxion', fn () => $this->analysed('Shop I', 999));
        $user = $this->user('CEO', 'likha-ceo@example.test');
        $this->userOf((int) $user->id, 'likha');
        $this->actingAs($user);

        $rows = $this->list();
        $this->assertSame(['Shop L'], array_keys($rows));
        $this->assertSame('318', $rows['Shop L']['pricing']['total']['text']);
        $this->assertStringNotContainsString('999', $this->getJson('/chatbot/pages-api/list')->getContent());

        // /owner/private's read (PromoAi::pricingByPage) is the current company's pages only, too.
        $likha = Company::runAs('likha', fn () => PromoAi::pricingByPage());
        $this->assertSame([$this->s()->pageKey('Shop L')], array_keys($likha));
        $this->assertSame('318', $likha[$this->s()->pageKey('Shop L')]['total']['text']);
        $incepxion = Company::runAs('incepxion', fn () => PromoAi::pricingByPage());
        $this->assertSame([$this->s()->pageKey('Shop I')], array_keys($incepxion));
        $this->assertSame('999', $incepxion[$this->s()->pageKey('Shop I')]['total']['text']);
    }
}
