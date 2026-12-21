<?php

namespace Tests\Feature\OwnerPrivate;

use App\Http\Controllers\OwnerColumnSettingsController;
use App\Services\Chatbot\PromoAi;
use App\Services\ItemAliasResolver;
use App\Services\PageSettings;
use App\Support\OwnerPrivateColumns;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 457: the "Pricing (AI)" column of the /owner/private Page Summary (`pricing_ai`, row fields `pricing_ai` and
 * `pricing_ai_checks`): the stored pricing check of each page's Promo (AI) analysis, read in one query for all rows
 * (never an AI call), picked per role in /owner/column-settings/owner-private, on for the CEO by default.
 * Same sqlite setup as AdspentOneDayTest (spec 386).
 */
class PricingColumn457Test extends OwnerPrivateTestCase
{
    private const START = '2026-10-08';
    private const END = '2026-10-09';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::fake(['api.openai.com/*' => fn () => $this->fail('the page called the AI')]);

        Schema::create('macro_output', function (Blueprint $t) {
            $t->id();
            $t->string('PAGE')->nullable();
            $t->string('ITEM_NAME')->nullable();
            $t->string('STATUS')->nullable();
            $t->string('COD')->nullable();
            $t->date('ts_date')->nullable();
            $t->timestamps();
        });
        Schema::create('ads_manager_reports', function (Blueprint $t) {
            $t->id();
            $t->date('day')->nullable();
            $t->string('page_name')->nullable();
            $t->string('amount_spent_php')->nullable();
        });
        Schema::create('page_item_settings', function (Blueprint $t) {
            $t->id();
            $t->string('page_name');
            $t->string('item_name');
            $t->decimal('rts_pct', 6, 2)->nullable();
            $t->date('effective_date');
            $t->string('comment')->nullable();
            $t->string('item_value_comment')->nullable();
            $t->string('promo')->nullable();
            $t->integer('mode_cod_int')->nullable();
            $t->timestamps();
        });
        Schema::create('cogs_ceo', function (Blueprint $t) {
            $t->id();
            $t->date('date');
            $t->string('item_name');
            $t->decimal('unit_cost', 12, 2)->nullable();
            $t->timestamps();
        });
        Schema::create('supply_excluded_pages', function (Blueprint $t) {
            $t->id();
            $t->string('page_name');
            $t->timestamps();
        });
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        DB::table('fee_settings')->insert([
            'setting_key' => 'shipping_fee_per_order', 'setting_value' => 33, 'effective_date' => '2025-01-01',
            'host_scope' => 'likha', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function migrationPaths(): array
    {
        return array_merge(parent::migrationPaths(), [
            'database/migrations/2025_09_08_134839_create_cogs_table.php',
            'database/migrations/2026_04_24_000009_create_daily_page_primary_item_table.php',
            'database/migrations/2026_03_05_000001_create_fee_settings_table.php',
            'database/migrations/2026_10_14_100000_seed_shipping_fee_per_order_m.php',
            'database/migrations/2026_10_17_100000_create_page_settings_table.php',
            'database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php',
            'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
        ]);
    }

    /** One page with one item on both days (as AdspentOneDayTest). */
    private function page(string $label, string $item, float $price = 599): void
    {
        foreach ([self::START, self::END] as $d) {
            DB::table('daily_page_primary_item')->insert([
                'ts_date' => $d, 'page_label' => $label, 'page_key' => strtolower($label),
                'primary_item' => $item, 'primary_item_key' => ItemAliasResolver::normalize($item),
                'primary_orders' => 3, 'total_orders_all' => 3, 'primary_mode_cod' => $price,
            ]);
            DB::table('macro_output')->insert(array_map(fn ($i) => ['PAGE' => $label, 'ITEM_NAME' => $item, 'STATUS' => 'Proceed', 'COD' => (string) $price, 'ts_date' => $d], range(0, 2)));
            DB::table('ads_manager_reports')->insert(['day' => $d, 'page_name' => $label, 'amount_spent_php' => '500']);
        }
        DB::table('cogs_ceo')->insert(['item_name' => $item, 'date' => '2026-10-01', 'unit_cost' => 180]);
        DB::table('cogs')->insert(['item_name' => $item, 'date' => '2026-10-01', 'unit_cost' => 170]);
    }

    /** The stored Promo (AI) analysis of $page with the spec 457 pricing, and its PRICE botfield. */
    private function analysed(string $page, float $total, string $cod, ?float $loop3 = null): void
    {
        $s = app(PageSettings::class);
        $a = fn ($v, $q = '') => ['amount' => $v, 'quote' => $q];
        $s->set($page, 'chatbot', 'price', $cod);
        $stages = ['loop_1' => ['mark' => 'sf', 'price' => 500, 'sf' => 99, 'misc_fee' => null, 'total' => $total, 'quote' => '', 'source' => '']];
        if ($loop3 !== null) $stages['loop_3'] = ['mark' => 'sf', 'price' => null, 'sf' => null, 'misc_fee' => null, 'total' => $loop3, 'quote' => '', 'source' => ''];
        $s->set($page, PromoAi::PROVIDER, PromoAi::KEY, json_encode(['v' => PromoAi::VERSION, 'status' => 'ok', 'at' => '2026-10-09 03:10', 'first' => 'loop_1',
            'stages' => $stages,
            'pricing' => ['price' => $a(500, 'Only 500!'), 'sf' => $a(99), 'misc_fee' => $a(null), 'total' => $a($total), 'first_shown' => 'loop_1']]), false, null, true, 'auto');
    }

    private function rows(string $role = 'CEO'): array
    {
        $email = strtolower(str_replace([' ', '-'], '', $role)) . '@example.test';
        $this->actingAs(\App\Models\User::where('email', $email)->first() ?? $this->user($role, $email));
        $res = $this->getJson('/owner/private/item-summary?' . http_build_query(['start_date' => self::START, 'end_date' => self::END]))->assertOk();

        return array_column($res->json('rows'), null, 'page_key');
    }

    private function saveCols(array $value): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => 'owner_private_cols'], ['value' => json_encode($value), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_457_op_1_each_page_row_carries_its_pricing_check(): void
    {
        $this->page('Pahina Alpha', '1 x Zorblat Lamp');
        $this->page('Pahina Beta', '1 x Quillex Fan');
        $this->page('Pahina Gamma', '1 x Brindle Cup');
        $this->analysed('Pahina Alpha', 599, '599', 1099);
        $this->analysed('Pahina Beta', 599, '649');

        $rows = $this->rows();
        // Amendment 457-1: a different total in another stage is an amber warning, not counted in the sort.
        $this->assertSame(['Price differs: Loop 1 599 / Loop 3 1099'], $rows['pahina alpha']['pricing_ai']['warnings']);
        $a = $rows['pahina alpha'];
        $this->assertSame(['ok', '500', '99', '—', '599', 'Loop 1', [], 0], [$a['pricing_ai']['status'], $a['pricing_ai']['price']['text'], $a['pricing_ai']['sf']['text'],
            $a['pricing_ai']['misc_fee']['text'], $a['pricing_ai']['total']['text'], $a['pricing_ai']['first_shown_label'], $a['pricing_ai']['checks'], $a['pricing_ai_checks']]);
        $this->assertSame('Only 500!', $a['pricing_ai']['price']['quote']);
        // Beta's COD is 649: red (its amounts add up: 500 + 99 = 599).
        $this->assertSame(['Total 599 ≠ COD 649'], $rows['pahina beta']['pricing_ai']['checks']);
        $this->assertSame(1, $rows['pahina beta']['pricing_ai_checks']);
        // Never analysed: "Not analysed yet", sorted with no number.
        $this->assertSame(['status' => 'none', 'text' => 'Not analysed yet'], $rows['pahina gamma']['pricing_ai']);
        $this->assertNull($rows['pahina gamma']['pricing_ai_checks']);
        // Marketing gets the same field (the column settings decide what each role sees).
        $this->assertSame('ok', $this->rows('Marketing Staff 1')['pahina alpha']['pricing_ai']['status']);
    }

    public function test_457_op_2_the_pricing_is_one_read_for_all_rows(): void
    {
        $count = function (): array {
            $sql = [];
            DB::listen(function ($q) use (&$sql) { $sql[] = $q->sql; });
            $this->rows();
            app('events')->forget(\Illuminate\Database\Events\QueryExecuted::class);

            // The pricing read: the analyses and PRICE botfields of the company's pages (the other page_settings reads are
            // the analyst RTS ones of before 457).
            $pricing = array_filter($sql, fn ($q) => str_contains($q, '"is_secret" from "page_settings"'));

            return [count($sql), count($pricing), count(array_filter($sql, fn ($q) => str_contains($q, '"page_settings"') && !str_contains($q, 'sqlite_master')))];
        };
        $this->page('Pahina Alpha', '1 x Zorblat Lamp');
        [$one, $pricing1, $reads1] = $count();
        foreach (['Pahina Beta' => '1 x Quillex Fan', 'Pahina Gamma' => '1 x Brindle Cup', 'Pahina Delta' => '1 x Lumo Mug'] as $p => $item) {
            $this->page($p, $item);
            $this->analysed($p, 599, '599');
        }
        [$four, $pricing4, $reads4] = $count();

        $this->assertSame([1, 1], [$pricing1, $pricing4], 'one pricing read for every row');
        // Amendment 457-1: the pricing read is one query, with no schema check before it.
        $sql = [];
        DB::listen(function ($q) use (&$sql) { $sql[] = $q->sql; });
        PromoAi::pricingByPage();
        app('events')->forget(\Illuminate\Database\Events\QueryExecuted::class);
        $this->assertCount(1, $sql);
        $this->assertStringContainsString('"is_secret" from "page_settings"', $sql[0]);
        $this->assertSame($reads1, $reads4, 'no page_settings read per row');
        fwrite(STDERR, "\n[457 speed] /owner/private/item-summary: 1 page {$one} queries ({$reads1} page_settings), 4 pages {$four} queries ({$reads4} page_settings)\n");
    }

    public function test_457_op_3_the_column_is_after_promo_on_for_the_ceo_and_picked_per_role(): void
    {
        $ids = array_column(OwnerColumnSettingsController::CATALOG['owner_private'], 'id');
        $this->assertSame('pricing_ai', $ids[array_search('promo', $ids, true) + 1]);
        $col = collect(OwnerPrivateColumns::COLUMNS)->firstWhere('id', 'pricing_ai');
        $this->assertSame(['Pricing (AI)', 'pricing_ai_checks'], [$col['label'], $col['sort']]);
        $this->assertArrayNotHasKey('ceo_only', $col);

        $ctl = new OwnerColumnSettingsController();
        // Nothing saved: on for the CEO, off for the roles.
        $this->assertContains('pricing_ai', OwnerColumnSettingsController::DEFAULT_VISIBLE['owner_private']);
        $this->assertNotContains('pricing_ai', $ctl->loadConfig('owner_private', 'CEO')['hidden']);
        foreach (OwnerColumnSettingsController::NON_CEO_ROLES as $role) $this->assertContains('pricing_ai', $ctl->loadConfig('owner_private', $role)['hidden'], $role);

        // A config saved before 457: right after Promo, the CEO sees it, the roles opt in.
        $this->saveCols(['order' => ['days_running', 'promo', 'price', 'adspent'], 'hidden' => ['price'],
            'visible_by_role' => ['Marketing Staff 1' => ['promo'], 'Marketing - OIC' => ['promo']]]);
        $this->assertSame(['days_running', 'promo', 'pricing_ai', 'price', 'adspent'], array_slice($ctl->loadConfig('owner_private', 'CEO')['order'], 0, 5));
        $this->assertNotContains('pricing_ai', $ctl->loadConfig('owner_private', 'CEO')['hidden']);
        $this->assertContains('pricing_ai', $ctl->loadConfig('owner_private', 'Marketing Staff 1')['hidden']);

        // Ticked for Marketing Staff 1 on the settings page: they see it; OIC does not.
        $this->actingAs($this->user());
        $this->postJson('/owner/column-settings/save', ['table' => 'owner_private',
            'visible_by_role' => ['Marketing Staff 1' => ['promo', 'pricing_ai'], 'Marketing - OIC' => ['promo']]])->assertOk();
        $this->assertNotContains('pricing_ai', $ctl->loadConfig('owner_private', 'Marketing Staff 1')['hidden']);
        $this->assertContains('pricing_ai', $ctl->loadConfig('owner_private', 'Marketing - OIC')['hidden']);
        // Hidden by the CEO: hidden for the CEO.
        $this->postJson('/owner/column-settings/save', ['table' => 'owner_private', 'hidden' => ['pricing_ai']])->assertOk();
        $this->assertContains('pricing_ai', $ctl->loadConfig('owner_private', 'CEO')['hidden']);

        // The settings page lists it (catalog-driven).
        $html = $this->get('/owner/column-settings/owner-private')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/const COL_CATALOG\s*=\s*(\{.*\});/', $html, $m));
        $this->assertContains('pricing_ai', array_column(json_decode($m[1], true)['owner_private'], 'id'));
    }

    public function test_457_op_4_the_page_draws_the_cell_and_sorts_by_the_number_of_checks(): void
    {
        $this->actingAs($this->user());
        $html = $this->get('/owner/private')->assertOk()->getContent();
        $this->assertStringContainsString("{ id:'pricing_ai', label:'Pricing (AI)', sort:'pricing_ai_checks', align:'left', minw:150 },", $html);
        $this->assertStringContainsString("<template x-if=\"col.id==='pricing_ai'\">", $html);
        $this->assertStringContainsString("case 'pricing_ai':    return row.pricing_ai_checks;", $html);

        // The page's own pricingLines() (from the rendered page) in Node.
        $node = (new \Symfony\Component\Process\ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $a = strpos($html, 'pricingLines(pr){');
        $b = strpos($html, "\n      },\n", (int) $a);
        $this->assertNotFalse($a);
        $amt = fn ($text, $quote = '') => ['text' => $text, 'quote' => $quote];
        $ok = ['status' => 'ok', 'price' => $amt('500', 'Only 500!'), 'sf' => $amt('99'), 'misc_fee' => $amt('—'), 'total' => $amt('599'),
            'first_shown_label' => 'Loop 1', 'checks' => ['Total 599 ≠ COD 649'], 'warnings' => ['Price differs: Loop 1 599 / Loop 3 1099'], 'at' => '2026-10-09 03:10'];
        $js = "const o = {\n  " . substr($html, $a, $b - $a) . "\n  },\n};\n"
            . 'console.log(JSON.stringify([o.pricingLines(' . json_encode($ok, JSON_UNESCAPED_UNICODE) . "), o.pricingLines(null), o.pricingLines({status: 'failed', text: 'Analysis failed', at: 'x'})]));\n";
        $file = tempnam(sys_get_temp_dir(), 'spec457') . '.cjs';
        file_put_contents($file, $js);
        $p = new \Symfony\Component\Process\Process([$node, $file]);
        $p->run();
        @unlink($file);
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());
        [$lines, $none, $failed] = json_decode($p->getOutput(), true);
        $this->assertSame(['Price 500', 'SF 99', 'Misc —', 'Total 599', 'First shown: Loop 1', 'Total 599 ≠ COD 649', 'Price differs: Loop 1 599 / Loop 3 1099', 'Analysed 2026-10-09 03:10'], array_column($lines, 'text'));
        $this->assertSame(['"Only 500!"', 'red', 'amber'], [$lines[0]['title'], $lines[5]['tone'], $lines[6]['tone']]);
        $this->assertStringContainsString("l.tone === 'amber' ? 'color:#b45309;'", $html);
        $this->assertSame(['Not analysed yet'], array_column($none, 'text'));
        $this->assertSame(['Analysis failed', 'Tried x'], array_column($failed, 'text'));
    }
}
