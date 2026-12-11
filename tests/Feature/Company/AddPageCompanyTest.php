<?php

namespace Tests\Feature\Company;

use App\Models\PageSetting;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/368b/A/TwoCompanies.php';

/** Spec 368c #24: "+ Page" writes the adding user's company row for a new page; one company: no row, as today. */
class AddPageCompanyTest extends ChatblastTestCase
{
    use \Tests\Feature\Company\S368b\A\TwoCompanies;

    private const NEW_TOKEN = 'tok-add-page-company-9z8y';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        config(['app.url' => 'https://app.example.test']);
        Http::fake(self::setupOkFakes() + ['botcake.io/*' => Http::response(['success' => true, 'data' => []])]);
    }

    private function tagOf(string $page): ?string
    {
        return PageSetting::where('page_name', $page)->where('provider', Company::PROVIDER)->where('key', Company::KEY)->where('active', true)->value('value');
    }

    private function signInAs(string $co): void
    {
        $u = $this->user('CEO', $co . '-' . uniqid() . '@example.test');
        $this->userOf((int) $u->id, $co);
        $this->actingAs($u);
    }

    public function test_24_a_new_page_gets_the_adding_user_s_company(): void
    {
        $this->twoCompanies();
        $this->signInAs('incepxion');
        $this->postJson('/chatbot/pages', ['page_name' => 'Shop New', 'page_id' => '4004', 'token' => self::NEW_TOKEN])->assertOk();
        $this->assertSame('incepxion', $this->tagOf('Shop New'));
        $this->assertSame('incepxion', Company::ofPage('Shop New'));

        $this->signInAs('likha');
        $this->postJson('/chatbot/pages', ['page_name' => 'Shop New L', 'page_id' => '4005', 'token' => self::NEW_TOKEN])->assertOk();
        $this->assertSame('likha', $this->tagOf('Shop New L'), 'two companies: the default company\'s new page is tagged too (D9)');
    }

    /** Spec 368d item 6 (was 404 in 368c): another company's page name is refused with the reason. */
    public function test_24_a_page_of_another_company_is_refused(): void
    {
        $this->twoCompanies();
        $this->signInAs('likha');
        $this->postJson('/chatbot/pages', ['page_name' => 'Shop I', 'page_id' => '4006', 'token' => self::NEW_TOKEN])
            ->assertStatus(422)->assertJson(['error' => Company::PAGE_NAME_TAKEN]);
    }

    public function test_24_one_company_writes_no_company_row(): void
    {
        $this->actingAs($this->user());
        $this->postJson('/chatbot/pages', ['page_name' => 'Page Cuatro', 'page_id' => '4004', 'token' => self::NEW_TOKEN])->assertOk();
        $this->assertSame(0, PageSetting::where('provider', Company::PROVIDER)->count());
    }
}
