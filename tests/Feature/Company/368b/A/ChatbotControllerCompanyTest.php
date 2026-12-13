<?php

namespace Tests\Feature\Company\S368b\A;

use App\Models\BotcakeChat;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, /chatbot/pages: the list, its stats part and the change log show the company's pages only
 * (S-368b.1); a page of another company is not on the list for any action (S-368b.2). One company: as today (S-368b.4).
 */
class ChatbotControllerCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php', 'database/migrations/2026_10_23_100000_create_chatbot_tables.php']]);
        $this->travelTo('2026-10-19 12:00:00');
        foreach (['Shop L' => '1001', 'Shop I' => '2001'] as $p => $id) {
            $this->page($p, $id);
            app(PageSettings::class)->set($p, 'chatbot', 'price', '100');
            BotcakeChat::create(['page_id' => $id, 'page_name' => $p, 'psid' => '7001', 'name' => 'Ana', 'message' => 'Hi', 'payload' => [], 'received_at' => '2026-10-19 10:00:00']);
        }
        BotcakeChat::forgetPageMap();
    }

    private function signIn(string $co): void
    {
        $user = $this->user('CEO', $co . '-' . uniqid() . '@example.test');
        $this->userOf((int) $user->id, $co);
        $this->actingAs($user);
    }

    public function test_S_368b_1_the_pages_list_and_its_stats_are_the_company_pages(): void
    {
        $this->twoCompanies();
        $this->signIn('likha');
        $this->assertSame(['Shop L'], array_column($this->getJson('/chatbot/data')->assertOk()->json('rows'), 'page'));
        $this->assertSame(['Shop L'], array_keys($this->getJson('/chatbot/data/extra?part=stats')->assertOk()->json()));
        $this->assertSame(['Shop L'], array_values(array_unique(array_column($this->getJson('/chatbot/changes')->assertOk()->json('entries'), 'page'))));

        $this->signIn('incepxion');
        $rows = $this->getJson('/chatbot/data')->assertOk()->json('rows');
        $this->assertSame(['Shop I'], array_column($rows, 'page'));
        $this->assertSame(1, $rows[0]['today']);
        $this->assertSame(['Shop I'], array_keys($this->getJson('/chatbot/data/extra?part=stats')->assertOk()->json()));
    }

    public function test_S_368b_2_another_company_page_is_not_on_the_list(): void
    {
        $this->twoCompanies();
        $this->signIn('likha');
        $this->getJson('/chatbot/history?page_name=Shop%20I&key=active')->assertStatus(422)->assertJsonPath('error', 'This page is not on the chatbot list.');
        $this->getJson('/chatbot/history?page_name=Shop%20L&key=active')->assertOk();
        // Spec 368d item 6: refused with the reason (404 in 368b).
        $this->postJson('/chatbot/pages', ['page_name' => 'Shop I', 'page_id' => '2001', 'token' => 'x'])
            ->assertStatus(422)->assertJson(['error' => \App\Support\Company::PAGE_NAME_TAKEN]);
        $this->assertSame(0, DB::table('page_settings')->where('page_name', 'Shop I')->where('created_by', auth()->id())->count());
    }

    public function test_S_368b_1_the_change_log_shows_only_the_company_own_site_default(): void
    {
        $this->twoCompanies();
        $key = \App\Services\Chatbot\ChatbotAiSettings::keys()[0];
        foreach (['_all' => 'likha-ai', '_all@incepxion' => 'incepxion-ai'] as $p => $v) {
            DB::table('page_settings')->insert(['page_name' => $p, 'provider' => 'chatbot', 'key' => $key, 'value' => $v, 'active' => true,
                'created_at' => '2026-10-19 09:00:00', 'updated_at' => '2026-10-19 09:00:00']);
        }
        $site = fn () => array_values(array_filter($this->getJson('/chatbot/changes')->assertOk()->json('entries'), fn ($e) => $e['page'] === 'Site default'));

        $this->signIn('likha');
        $this->assertCount(1, $site());
        $this->signIn('incepxion');
        $this->assertCount(1, $site());
        $this->assertSame(['Shop I', 'Site default'], array_values(array_unique(array_column($this->getJson('/chatbot/changes')->json('entries'), 'page'))));
    }

    public function test_S_368b_2_a_botcake_id_of_another_company_page_is_not_named(): void
    {
        $this->twoCompanies();
        $this->pageOf('Shop L2', 'likha');
        $this->signIn('likha');
        $this->postJson('/chatbot/pages', ['page_name' => 'Shop L2', 'page_id' => '2001', 'token' => 'x'])->assertStatus(422)
            ->assertJsonPath('error', 'Botcake ID 2001 is already used by a page of another company.');
    }

    public function test_S_368b_4_one_company_lists_every_page_with_todays_cache_key(): void
    {
        $this->signIn('likha');
        $this->assertSame(['Shop I', 'Shop L'], array_column($this->getJson('/chatbot/data')->assertOk()->json('rows'), 'page'));
        $this->assertTrue(Cache::has('chatbot:chat-stats'));
    }
}
