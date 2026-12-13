<?php

namespace Tests\Feature\Company\S368b\A;

use App\Models\MacroOutput;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\PancakePsid\PancakePsidTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A: the Pancake screens (Retrieve 2, Retrieve orders, page id mapping, subscription checker) show the
 * signed-in user's company only (S-368b.1); another company's mapping by id is 404 (S-368b.2). A conversation whose
 * Pancake page id has no mapping has no page, so it is the server's default company's (the APP_COMPANY rule).
 */
class PancakeCompanyTest extends PancakePsidTestCase
{
    use TwoCompanies;

    private const DAY = ['date_from' => '2026-10-20', 'date_to' => '2026-10-20'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-21 09:00:00');
        DB::connection()->getPdo()->sqliteCreateCollation('NOCASE', fn ($a, $b) => strcmp(mb_strtolower(rtrim((string) $a, ' ')), mb_strtolower(rtrim((string) $b, ' '))));
        $this->mapPage('Shop L', '5001');
        $this->mapPage('Shop I', '5002');
        foreach (['5001' => 'Ana Cruz', '5002' => 'Cara Lim', '5009' => 'Dino Unmapped'] as $id => $name) {
            DB::table('pancake_conversations')->insert(['pancake_page_id' => $id, 'full_name' => $name, 'customers_chat' => '0917 123 4567',
                'created_at' => '2026-10-20 10:00:00', 'updated_at' => '2026-10-20 10:00:00']);
        }
    }

    private function signIn(string $co, string $email): User
    {
        $user = $this->user('CEO', $email);
        $this->userOf((int) $user->id, $co);
        $this->actingAs($user);

        return $user;
    }

    /** @return array<int, string> the page column of the Retrieve 2 export */
    private function retrieved(): array
    {
        return collect($this->getJson('/pancake/retrieve2/export?' . http_build_query(self::DAY))->assertOk()->json('rows'))->pluck('page')->sort()->values()->all();
    }

    public function test_S_368b_1_retrieve2_lists_the_users_company_conversations(): void
    {
        $this->twoCompanies();

        $this->signIn('incepxion', 'i@example.test');
        $this->assertSame(['Shop I'], $this->retrieved());

        $this->signIn('likha', 'l@example.test');
        $this->assertSame(['5009', 'Shop L'], $this->retrieved());
    }

    public function test_S_368b_1_retrieve_orders_check_finds_the_users_company_orders_only(): void
    {
        $this->twoCompanies();
        MacroOutput::create(['PAGE' => 'Shop L', 'fb_name' => 'Ana Cruz', 'SHOP DETAILS' => 'L shop', 'ts_date' => '2026-10-20']);
        MacroOutput::create(['PAGE' => 'Shop I', 'fb_name' => 'Ana Cruz', 'SHOP DETAILS' => 'I shop', 'ts_date' => '2026-10-20']);

        $this->signIn('incepxion', 'i@example.test');
        $res = $this->postJson('/pancake/retrieve-orders/check', ['senders' => ['Ana Cruz']])->assertOk();
        $this->assertSame(['Shop I'], $res->json('pages.Ana Cruz'));
        $this->assertSame(['I shop'], $res->json('shops.Ana Cruz'));
    }

    public function test_S_368b_1_and_2_page_id_mapping_is_per_company(): void
    {
        $this->twoCompanies();
        $l = DB::table('pancake_id')->where('pancake_page_name', 'Shop L')->value('id');

        $this->signIn('incepxion', 'i@example.test');
        $view = $this->get('/pancake/page-id-mapping')->assertOk();
        $this->assertSame(['Shop I'], collect($view->viewData('mappings'))->pluck('pancake_page_name')->all());
        $this->assertCount(0, $view->viewData('unmapped')); // 5009 has no page: the default company's

        $this->put('/pancake/page-id-mapping/' . $l, ['pancake_page_id' => '5001', 'pancake_page_name' => 'Shop L'])->assertNotFound();
        $this->delete('/pancake/page-id-mapping/' . $l)->assertNotFound();
        $this->pageOf('Shop L2', 'likha');
        $this->post('/pancake/page-id-mapping', ['pancake_page_id' => '5003', 'pancake_page_name' => 'Shop L2'])->assertNotFound();
        $this->assertSame(2, DB::table('pancake_id')->count());

        $this->signIn('likha', 'l@example.test');
        $view = $this->get('/pancake/page-id-mapping')->assertOk();
        $this->assertSame(['Shop L'], collect($view->viewData('mappings'))->pluck('pancake_page_name')->all());
        $this->assertSame(['5009'], collect($view->viewData('unmapped'))->pluck('pancake_page_id')->all());
        $this->delete('/pancake/page-id-mapping/' . $l)->assertRedirect();
        $this->assertSame(1, DB::table('pancake_id')->count());
    }

    public function test_S_368b_1_subscription_checker_counts_the_users_company_pages(): void
    {
        if (!Schema::hasTable('ads_manager_reports')) {
            Schema::create('ads_manager_reports', function (Blueprint $t) {
                $t->id();
                $t->date('day')->nullable();
                $t->string('page_name')->nullable();
                $t->integer('purchases')->nullable();
                $t->timestamps();
            });
        }
        $this->twoCompanies();
        DB::table('ads_manager_reports')->insert([['day' => '2026-10-20', 'page_name' => 'Shop L', 'purchases' => 3], ['day' => '2026-10-20', 'page_name' => 'Shop I', 'purchases' => 5]]);
        MacroOutput::create(['PAGE' => 'Shop L', 'TIMESTAMP' => '10:00 20-10-2026']);
        MacroOutput::create(['PAGE' => 'Shop I', 'TIMESTAMP' => '11:00 20-10-2026']);

        $this->signIn('incepxion', 'i@example.test');
        $view = $this->get('/ads_manager/pancake-subscription-checker?from=2026-10-20&to=2026-10-20')->assertOk();
        $this->assertSame([['page' => 'Shop I', 'purchases' => 5, 'orders' => 1]], $view->viewData('rows'));
        $this->assertSame(['purchases' => 5, 'orders' => 1], $view->viewData('totals'));
    }

    public function test_S_368b_4_one_company_lists_every_conversation_with_todays_sql(): void
    {
        $this->actingAs($this->user());
        DB::enableQueryLog();
        $this->assertSame(['5009', 'Shop I', 'Shop L'], $this->retrieved());
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        $this->assertStringNotContainsString(' not in ', $sql);
        $this->assertStringNotContainsString("'site'", $sql);
    }
}
