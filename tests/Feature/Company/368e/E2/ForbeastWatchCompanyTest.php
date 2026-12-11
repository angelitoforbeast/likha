<?php

namespace Tests\Feature\Company\S368e\E2;

require_once __DIR__ . '/SliceE2TestCase.php';

use App\Services\Chatbot\PageCompany;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Spec 368e E2.1 (review proof ForbeastWatchInactiveTest): chatbot:forbeast-watch runs every minute over every page on
 * Forbeast. Each page now runs as its company (PageCompany::each / run); a page of an inactive company (D6) or with no
 * company while two companies are active (D9) is skipped, counted and printed. One company: every page, as before.
 */
class ForbeastWatchCompanyTest extends SliceE2TestCase
{
    /** @var array<string, array<int, string>> page id => the company current at each health call */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.gateway.url' => 'https://gw.example.test', 'services.gateway.key' => 'gwkey']);
        Http::fake(['*' => function ($request) {
            if (preg_match('#/v1/pages/(\d+)#', $request->url(), $m)) $this->calls[$m[1]][] = Company::current();

            return Http::response(['connected' => false, 'can_send' => false], 200);
        }]);
    }

    private function gatewayPage(string $page, string $id): void
    {
        $s = app(PageSettings::class);
        $s->set($page, 'botcake', 'page_id', $id);
        $s->set($page, 'chatbot', 'provider', 'gateway');
        $s->set($page, 'forbeast', 'token', 'tok-' . $id, true, null, true);
        Company::flush();
    }

    public function test_page_of_an_inactive_company_is_skipped_and_counted(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->pageOf('Shop I', 'incepxion');
        $this->gatewayPage('Shop L', '1001');
        $this->gatewayPage('Shop I', '2001');
        DB::table('app_settings')->where('key', Company::activeKey('incepxion'))->update(['value' => '0']);
        Company::flush();
        $before = PageCompany::counts()[PageCompany::INACTIVE];

        $this->artisan('chatbot:forbeast-watch')
            ->expectsOutput('Skipped Shop I: its company is not active on this site.')
            ->assertSuccessful();

        $this->assertArrayNotHasKey('2001', $this->calls, 'no health check of the inactive company\'s page');
        $this->assertNotEmpty($this->calls['1001'] ?? [], 'the server company\'s page is still checked');
        $this->assertGreaterThan($before, PageCompany::counts()[PageCompany::INACTIVE]);
    }

    public function test_page_with_no_company_is_skipped_while_two_companies_are_active(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->pageOf('Shop I', 'incepxion');
        $this->gatewayPage('Shop L', '1001');
        $this->gatewayPage('Shop X', '3001'); // no company row (D9)
        $before = PageCompany::counts()[PageCompany::NO_COMPANY];

        $this->artisan('chatbot:forbeast-watch')
            ->expectsOutput('Skipped Shop X: the page has no company.')
            ->assertSuccessful();

        $this->assertArrayNotHasKey('3001', $this->calls);
        $this->assertNotEmpty($this->calls['1001'] ?? []);
        $this->assertGreaterThan($before, PageCompany::counts()[PageCompany::NO_COMPANY]);
    }

    public function test_page_of_another_active_company_is_checked_as_that_company(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->pageOf('Shop I', 'incepxion');
        $this->gatewayPage('Shop L', '1001');
        $this->gatewayPage('Shop I', '2001');

        $this->artisan('chatbot:forbeast-watch')->doesntExpectOutputToContain('Skipped')->assertSuccessful();

        $this->assertSame(['incepxion'], array_values(array_unique($this->calls['2001'] ?? [])));
        $this->assertSame(['likha'], array_values(array_unique($this->calls['1001'] ?? [])));
        $this->assertSame('likha', Company::current(), 'the command ends as the server\'s company');
    }

    public function test_one_company_checks_every_page_as_before(): void
    {
        foreach ([false, true] as $rows) {
            config(['company.rows' => $rows]);
            Company::flush();
            $this->calls = [];
            $this->gatewayPage('Shop L', '1001');
            $this->gatewayPage('Shop Untagged', '1002'); // one company: a page with no row is the server's

            $this->artisan('chatbot:forbeast-watch')->doesntExpectOutputToContain('Skipped')->assertSuccessful();

            $this->assertNotEmpty($this->calls['1001'] ?? [], 'rows ' . var_export($rows, true));
            $this->assertNotEmpty($this->calls['1002'] ?? [], 'rows ' . var_export($rows, true));
            $this->assertSame(0, PageCompany::counts()[PageCompany::NO_COMPANY] + PageCompany::counts()[PageCompany::INACTIVE]);
        }
    }
}
