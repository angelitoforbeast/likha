<?php

namespace Tests\Feature\Company\S368d\A;

use App\Models\PageSetting;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/../../368b/A/TwoCompanies.php';

/**
 * Spec 368d slice A item 6: page_settings is unique on (page, provider, key), so two companies can't use one page name.
 * "+ Page" and the Page Settings first save refuse a name another company uses, whatever its case and spacing.
 */
class PageNameTakenTest extends ChatblastTestCase
{
    use \Tests\Feature\Company\S368b\A\TwoCompanies;

    private const TOKEN_NEW = 'tok-page-name-taken-7x6w';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        config(['app.url' => 'https://app.example.test']);
        Http::fake(self::setupOkFakes() + ['botcake.io/*' => Http::response(['success' => true, 'data' => []])]);
        $this->twoCompanies();
    }

    private function signInAs(string $co): void
    {
        $u = $this->user('CEO', $co . '-' . uniqid() . '@example.test');
        $this->userOf((int) $u->id, $co);
        $this->actingAs($u);
    }

    private function rowsOf(string $page): int
    {
        return PageSetting::whereRaw('LOWER(TRIM(page_name)) = ?', [mb_strtolower(trim($page))])->count();
    }

    public function test_item6_add_page_refuses_another_company_s_page_name(): void
    {
        $before = $this->rowsOf('Shop L');
        $this->signInAs('incepxion');
        $this->postJson('/chatbot/pages', ['page_name' => ' shop l ', 'page_id' => '4007', 'token' => self::TOKEN_NEW])
            ->assertStatus(422)->assertJson(['error' => Company::PAGE_NAME_TAKEN]);
        $this->assertSame($before, $this->rowsOf('Shop L'));
        $this->assertSame('likha', Company::ofPage('Shop L'));
    }

    public function test_item6_page_settings_first_save_refuses_another_company_s_page_name(): void
    {
        $before = $this->rowsOf('Shop L');
        $this->signInAs('incepxion');
        $this->postJson('/chatblast/page-settings/cell', ['page_name' => 'SHOP L', 'provider' => 'botcake', 'key' => 'flow.shipping', 'value' => '5590'])
            ->assertStatus(422)->assertJson(['error' => Company::PAGE_NAME_TAKEN]);
        $this->from('/chatblast/page-settings')->post('/chatblast/page-settings', ['page_name' => 'Shop  L', 'provider' => 'botcake', 'key' => 'flow.shipping', 'value' => '5591'])
            ->assertRedirect('/chatblast/page-settings')->assertSessionHasErrors(['page_name' => Company::PAGE_NAME_TAKEN]);
        $this->assertSame($before, $this->rowsOf('Shop L'));

        // The other way too, for the owner: incepxion's page name is not the owner's to reuse.
        $this->signInAs('likha');
        $this->postJson('/chatblast/page-settings/cell', ['page_name' => 'shop i', 'provider' => 'botcake', 'key' => 'flow.shipping', 'value' => '5592'])
            ->assertStatus(422)->assertJson(['error' => Company::PAGE_NAME_TAKEN]);
        // Its own page and a new name save as before.
        $this->postJson('/chatblast/page-settings/cell', ['page_name' => 'Shop L', 'provider' => 'botcake', 'key' => 'flow.shipping', 'value' => '5593'])->assertOk();
        $this->postJson('/chatblast/page-settings/cell', ['page_name' => 'Shop Fresh', 'provider' => 'botcake', 'key' => 'flow.shipping', 'value' => '5594'])->assertOk();
    }
}
