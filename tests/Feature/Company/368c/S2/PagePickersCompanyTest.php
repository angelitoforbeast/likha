<?php

namespace Tests\Feature\Company\S368c\S2;

use App\Http\Middleware\AllowedIpMiddleware;
use App\Models\BotcakeChat;
use App\Models\PageSetting;
use App\Models\User;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Spec 368c slice 2, #22: the page pickers of /chatbot/health, /speed, /live, /results and /speed/missed list only the
 * signed-in user's company's pages, and the Ad groups of another company's page are not found. Shop L (1001) is likha,
 * the server's default; Shop I (2001) is incepxion. A database built from every migration that runs on sqlite.
 */
class PagePickersCompanyTest extends TestCase
{
    public const SCREENS = ['chatbot/health', 'chatbot/speed', 'chatbot/live', 'chatbot/results', 'chatbot/speed/missed'];

    protected function setUp(): void
    {
        parent::setUp();
        $migrator = app('migrator');
        if (!$migrator->repositoryExists()) $migrator->getRepository()->createRepository();
        foreach (glob(base_path('database/migrations/*.php')) as $file) {
            try {
                $migrator->run([$file]);
            } catch (\Throwable) {
                // MySQL-only statements (data fixes, MODIFY, information_schema): not needed here.
            }
        }
        Http::preventStrayRequests();
        Http::fake();
        Bus::fake();
        Queue::fake();
        $this->withoutMiddleware(AllowedIpMiddleware::class);
        $this->travelTo('2026-10-21 12:30:00');
        foreach (['Shop L' => 1001, 'Shop I' => 2001, 'Shop A' => 3001] as $page => $id) {
            app(PageSettings::class)->set($page, 'botcake', 'page_id', $id);
        }
        BotcakeChat::forgetPageMap();
    }

    private function twoCompanies(): void
    {
        config(['company.default' => 'likha', 'company.rows' => true]);
        \Tests\Feature\Company\ActiveCompanies::activate('incepxion'); // spec 368c D6: activated before the tag (the tag guard)
        foreach (['Shop L' => 'likha', 'Shop I' => 'incepxion', 'Shop A' => 'likha'] as $page => $co) {
            PageSetting::create(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => $co, 'active' => true]);
        }
        Company::flush();
    }

    private function signIn(string $co): User
    {
        static $n = 0;
        $user = User::create(['name' => 'Boss ' . ++$n, 'email' => 'ceo' . $n . '@example.test', 'password' => 'secret-password']);
        $user->employeeProfile()->update(['role' => 'CEO']);
        if (config('company.rows')) {
            \App\Models\AppSetting::set(Company::USER_PREFIX . $user->id, $co);
            Company::flush();
        }
        $this->actingAs($user->fresh());

        return $user;
    }

    private function pickerOf(string $uri): array
    {
        $response = $this->get('/' . $uri);
        $this->assertSame(200, $response->getStatusCode(), $uri . ': ' . mb_substr((string) $response->getContent(), 0, 300));

        return (array) $response->viewData('pages');
    }

    public function test_368c_22_each_screen_lists_the_company_s_pages_only(): void
    {
        $this->twoCompanies();
        $this->signIn('likha');
        foreach (self::SCREENS as $uri) $this->assertSame(['Shop A' => 3001, 'Shop L' => 1001], $this->pickerOf($uri), $uri);

        $this->signIn('incepxion');
        foreach (self::SCREENS as $uri) $this->assertSame(['Shop I' => 2001], $this->pickerOf($uri), $uri);
    }

    public function test_368c_22_the_ad_groups_of_another_company_s_page_are_not_found(): void
    {
        $this->twoCompanies();

        $this->signIn('likha');
        $this->getJson('/chatbot/ad-groups?page=Shop%20I')->assertNotFound();
        $this->postJson('/chatbot/ad-groups/mode', ['page' => 'Shop I', 'mode' => 'ad'])->assertNotFound();
        $this->getJson('/chatbot/ad-groups?page=Shop%20L')->assertOk();

        $this->signIn('incepxion');
        $this->getJson('/chatbot/ad-groups?page=Shop%20I')->assertOk();
        $this->getJson('/chatbot/ad-groups?page=Shop%20L')->assertNotFound();
        $this->assertFalse(app(\App\Services\Chatbot\AdGroups::class)->adBased('Shop I'), 'the refused mode change wrote nothing');
    }

    public function test_368c_22_one_company_lists_every_page_with_today_s_reads(): void
    {
        $this->signIn('likha');
        DB::enableQueryLog();
        foreach (self::SCREENS as $uri) $this->assertSame(['Shop A' => 3001, 'Shop I' => 2001, 'Shop L' => 1001], $this->pickerOf($uri), $uri);
        $this->getJson('/chatbot/ad-groups?page=Shop%20I')->assertOk();

        // No company row is read (page_settings site/company, app_settings company.user.<id>): the picker is pageMap() as before.
        foreach (DB::getQueryLog() as $q) {
            $b = array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $q['bindings']);
            $this->assertFalse(in_array(Company::PROVIDER, $b, true) && in_array(Company::KEY, $b, true), $q['query']);
            foreach ($b as $v) $this->assertDoesNotMatchRegularExpression('/^company\.user\.\d+$/', $v);
        }
    }
}
