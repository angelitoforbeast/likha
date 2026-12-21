<?php

namespace Tests\Feature\Chatblast;

use App\Jobs\RunPromoAnalysis;
use App\Services\Chatbot\PromoAi;
use App\Services\Chatbot\PromoStages;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Company\S368b\A\TwoCompanies;

require_once __DIR__ . '/../Company/368b/A/TwoCompanies.php';

/**
 * Spec 377, company scoping of the Promo (AI) column: the list shows the viewer's company's pages only, Re-analyse refuses
 * another company's page and "all" means the viewer's company, each page is analysed as its own company, and the ad copy
 * read for a company is its own pages' only.
 */
class PromoAiCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    /** @var array<int, string> the company current at each AI call */
    private array $asAt = [];
    /** @var array<int, string> the key sent at each AI call */
    private array $keys = [];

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
        Http::fake(['api.openai.com/*' => function (\Illuminate\Http\Client\Request $r) {
            $this->asAt[] = Company::current();
            $this->keys[] = $r->header('Authorization')[0] ?? '';
            $s = ['price' => 199, 'sf' => 99, 'total' => 298, 'sf_shown' => true, 'quote' => 'Only 199 + SF 99'];

            // Spec 457: the answer carries the pricing object (without it the answer is the failed state).
            $a = fn ($v) => ['amount' => $v, 'quote' => ''];
            $pricing = ['price' => $a(199), 'sf' => $a(99), 'misc_fee' => $a(null), 'total' => $a(298)];

            return Http::response(['choices' => [['message' => ['content' => json_encode(['stages' => ['ad' => $s, 'main_flow' => $s], 'pricing' => $pricing])]]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]]);
        }]);
        foreach (['Shop L' => '1001', 'Shop I' => '2001'] as $p => $id) {
            $this->page($p, $id);
            app(PageSettings::class)->set($p, 'chatbot', 'main_flow', $p . ': only 199 + SF 99');
            DB::table('ads_manager_reports')->insert(['day' => '2026-12-12', 'page_name' => $p, 'page_id' => $id, 'ad_id' => $id . '9', 'ad_set_id' => $id . '8', 'campaign_id' => $id . '7',
                'headline' => $p . ' ad', 'body_ad_settings' => 'Buy', 'amount_spent_php' => 10, 'campaign_delivery' => 'Active', 'ad_set_delivery' => 'Active']);
        }
    }

    private function signIn(string $co, string $role = 'CEO'): void
    {
        $user = $this->user($role, $co . '-' . uniqid() . '@example.test');
        $this->userOf((int) $user->id, $co);
        $this->actingAs($user);
    }

    public function test_S_377_13_each_page_is_analysed_as_its_company_and_the_list_shows_the_company_pages(): void
    {
        $this->twoCompanies();
        DB::table('app_settings')->updateOrInsert(['key' => \App\Support\CompanyConfig::rowKey('services.openai.key', 'incepxion')], ['value' => \Illuminate\Support\Facades\Crypt::encryptString('sk-incepxion-not-real')]);
        (new RunPromoAnalysis())->handle(app(PageSettings::class));
        $this->assertEqualsCanonicalizing(['likha', 'incepxion'], $this->asAt);
        $this->assertEqualsCanonicalizing(['Bearer test-key', 'Bearer sk-incepxion-not-real'], $this->keys, 'each company\'s own key');

        $this->signIn('likha');
        $rows = $this->getJson('/chatbot/data')->assertOk()->json('rows');
        $this->assertSame(['Shop L'], array_column($rows, 'page'));
        $this->assertSame('ok', $rows[0]['promo']['status']);
        $this->signIn('incepxion');
        $this->assertSame(['Shop I'], array_column($this->getJson('/chatbot/data')->assertOk()->json('rows'), 'page'));
    }

    public function test_S_377_14_reanalyse_refuses_another_company_page_and_all_is_the_viewer_company(): void
    {
        $this->twoCompanies();
        $this->signIn('likha');
        $this->postJson('/chatbot/promo', ['page_name' => 'Shop I'])->assertStatus(422)->assertJson(['error' => 'This page is not on the chatbot list.']);
        $this->assertSame([], $this->asAt);

        $this->postJson('/chatbot/promo', [])->assertOk()->assertJson(['status' => 'queued', 'pages' => 1]);
        $this->assertSame(['likha'], $this->asAt);
        $this->assertNotNull(app(PromoAi::class)->stored('Shop L'));
        $this->assertNull(app(PromoAi::class)->stored('Shop I'));
    }

    public function test_S_377_15_the_ad_copy_read_for_a_company_is_its_own_pages_only(): void
    {
        $this->twoCompanies();
        $ads = Company::runAs('likha', fn () => app(PromoStages::class)->activeAds(['Shop L', 'Shop I']));
        $s = app(PageSettings::class);
        $this->assertSame([$s->pageKey('Shop L')], array_keys($ads));
        $this->assertSame('10019', $ads[$s->pageKey('Shop L')][0]['ad_id']);
    }
}
