<?php

namespace Tests\Feature\Company\S368b\A;

use App\Models\BotcakePsid;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Botcake\BotcakeApiTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A: the Botcake customers, PSID coverage and "+ Page" check of /chatblast/page-settings show only the
 * signed-in user's company (S-368b.1), and another company's page by URL is 404 (S-368b.2).
 */
class PageSettingsCustomersCompanyTest extends BotcakeApiTestCase
{
    use TwoCompanies;

    private function signIn(string $co, string $email): User
    {
        $user = $this->user('CEO', $email);
        $this->userOf((int) $user->id, $co);
        $this->actingAs($user);

        return $user;
    }

    private function orders(): void
    {
        $this->order('Shop L', 'Ana Cruz', null, 'psid-l');
        $this->order('Shop L', 'Ben Uy');
        $this->order('Shop I', 'Cara Lim', null, 'psid-i');
        BotcakePsid::create(['page' => 'Shop L', 'fb_name' => 'Ana Cruz', 'psid' => 'psid-l', 'status' => 'available', 'source' => 'api']);
        BotcakePsid::create(['page' => 'Shop I', 'fb_name' => 'Cara Lim', 'psid' => 'psid-i', 'status' => 'available', 'source' => 'api']);
    }

    public function test_S_368b_1_psid_coverage_summary_lists_the_users_company_pages_only(): void
    {
        $this->twoCompanies();
        $this->orders();

        $this->signIn('incepxion', 'i@example.test');
        $keys = collect($this->get('/chatblast/page-settings/psid-coverage')->assertOk()->viewData('summary'))->pluck('page_key')->all();
        $this->assertSame(['shop i'], $keys);

        $this->signIn('likha', 'l@example.test');
        $keys = collect($this->get('/chatblast/page-settings/psid-coverage')->assertOk()->viewData('summary'))->pluck('page_key')->all();
        $this->assertSame(['shop l'], $keys);
    }

    public function test_S_368b_2_another_companys_page_is_404_on_customers_and_coverage_orders(): void
    {
        $this->twoCompanies();
        $this->orders();
        $this->signIn('incepxion', 'i@example.test');

        $this->get('/chatblast/page-settings/customers?page=Shop%20L')->assertNotFound();
        $this->get('/chatblast/page-settings/psid-coverage/orders?page_name=Shop%20L')->assertNotFound();
        $this->get('/chatblast/page-settings/customers?page=Shop%20I')->assertOk();
        $this->get('/chatblast/page-settings/psid-coverage/orders?page_name=Shop%20I')->assertOk();
    }

    public function test_S_368b_1_page_check_finds_orders_of_the_users_company_only(): void
    {
        $this->twoCompanies();
        $this->orders();

        $this->signIn('incepxion', 'i@example.test');
        $this->getJson('/chatblast/page-settings/page-check?page_name=Shop%20L')->assertOk()->assertJsonPath('in_orders', false);
        $this->getJson('/chatblast/page-settings/page-check?page_name=Shop%20I')->assertOk()->assertJsonPath('in_orders', true);

        $this->signIn('likha', 'l@example.test');
        $this->getJson('/chatblast/page-settings/page-check?page_name=Shop%20L')->assertOk()->assertJsonPath('in_orders', true);
        $this->getJson('/chatblast/page-settings/page-check?page_name=Shop%20I')->assertOk()->assertJsonPath('in_orders', false);
    }

    public function test_S_368b_4_one_company_reads_with_todays_sql(): void
    {
        $this->orders();
        $this->actingAs($this->user());
        DB::enableQueryLog();
        $this->getJson('/chatblast/page-settings/page-check?page_name=Shop%20I')->assertOk()->assertJsonPath('in_orders', true);
        $summary = $this->get('/chatblast/page-settings/psid-coverage')->assertOk()->viewData('summary');
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));

        $this->assertCount(2, $summary);
        $this->assertStringNotContainsString(' not in ', $sql);
        $this->assertStringNotContainsString("'site'", $sql);
    }
}
