<?php

namespace Tests\Feature\Company;

use App\Models\User;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\DB;

/** S-368.A page company, S-368.B user company, S-368.I no SQL change without company rows. */
class CompanyTest extends CompanyTestCase
{
    public function test_S_368_A_a_page_row_likha_is_likha_and_incepxion_is_incepxion(): void
    {
        config(['company.default' => 'incepxion']);
        $this->pageOf('Shop L', 'likha');
        $this->pageOf('Shop I', 'incepxion');

        $this->assertSame('likha', Company::ofPage('Shop L'));
        $this->assertSame('likha', Company::ofPage('  shop   l '), 'case and spaces as page_settings matches them');
        $this->assertSame('incepxion', Company::ofPage('Shop I'));
    }

    public function test_S_368_1_empty_app_company_is_logged_and_fails_the_check(): void
    {
        \Illuminate\Support\Facades\Log::spy();
        config(['company.default' => null, 'app.url' => 'https://incepxion.pro']);
        Company::reset();
        $this->assertSame('incepxion', Company::default(), 'the listed company in the host keeps the server running');
        \Illuminate\Support\Facades\Log::shouldHaveReceived('critical')->with('COMPANY_DEFAULT_MISSING', \Mockery::any())->once();
        $this->artisan('company:check')->expectsOutputToContain('APP_COMPANY is empty')->assertExitCode(1);

        config(['company.default' => 'likha', 'app.url' => 'https://incepxion.pro']);
        $this->assertSame('likha', Company::default(), 'APP_COMPANY wins');
        $this->artisan('company:check')->expectsOutputToContain('APP_COMPANY likha (Likha)')->assertExitCode(0);
    }

    public function test_S_368_A_a_page_with_no_row_is_the_default_company(): void
    {
        $this->assertSame('likha', Company::ofPage('No Row Page'));
        config(['company.default' => 'incepxion']);
        Company::reset();
        $this->assertSame('incepxion', Company::ofPage('No Row Page'));
    }

    public function test_S_368_1_an_unknown_app_company_is_not_replaced_quietly_and_fails_the_check(): void
    {
        config(['company.default' => 'acme']);
        $this->assertSame('acme', Company::default(), 'no quiet fallback to another company');
        $this->artisan('company:check')->expectsOutputToContain("APP_COMPANY 'acme' is not a company of the list (likha, incepxion)")->assertExitCode(1);
    }

    public function test_S_368_A_an_unknown_row_value_is_the_default_company(): void
    {
        // A row written before spec 368c's tag guard (the guard refuses it now): read as the default company.
        \Illuminate\Support\Facades\DB::table('page_settings')->insert(['page_name' => 'Odd', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'acme', 'active' => true]);
        Company::flush();
        $this->assertSame('likha', Company::ofPage('Odd'));
    }

    public function test_S_368_A_the_company_row_is_a_system_key_the_grid_cannot_edit(): void
    {
        $this->assertTrue(PageSettings::isSystemKey('site.company'));
    }

    public function test_S_368_A_a_page_id_maps_through_the_page_id_map(): void
    {
        $this->pageOf('Shop I', 'incepxion');
        $this->pageId('Shop I', '111');
        $this->pageId('Shop L', '222');

        $this->assertSame('incepxion', Company::ofPageId('111'));
        $this->assertNull(Company::ofPageId('999'), 'spec 368c D9: two active companies, an unmapped id has no company');
        $this->assertNull(Company::ofPageId('222'), 'D9: a page id whose page has no company row has no company');
        $this->assertSame(['111'], Company::pageIds('incepxion'));
        $this->assertSame(['111'], Company::foreignPageIds('likha'));

        \Illuminate\Support\Facades\DB::table('app_settings')->where('key', Company::activeKey('incepxion'))->delete();
        Company::flush();
        $this->assertSame('likha', Company::ofPageId('999'), 'one active company: an unmapped id is the default company, as before');
        $this->assertSame('likha', Company::ofPageId('222'));
    }

    public function test_S_368_B_a_user_row_decides_the_user_company_and_no_row_is_the_default(): void
    {
        $this->userOf(7, 'incepxion');
        $this->assertSame('incepxion', Company::ofUser(7));
        $this->assertSame('likha', Company::ofUser(8));

        $this->actingAs(new User(['name' => 'x']) ->forceFill(['id' => 7]));
        $this->assertSame('incepxion', Company::current());
    }

    public function test_S_368_B_the_context_wins_and_is_restored(): void
    {
        $this->assertSame('likha', Company::current());
        $inside = Company::as('incepxion', fn () => Company::current());
        $this->assertSame('incepxion', $inside);
        $this->assertSame('likha', Company::current());
    }

    public function test_S_368_B_the_request_host_never_decides(): void
    {
        $this->assertSame('likha', $this->withServerVariables(['HTTP_HOST' => 'incepxion.pro'])->app->call(fn () => Company::current()));
    }

    public function test_served_lists_the_default_and_the_companies_named_by_rows(): void
    {
        $this->assertSame(['likha'], Company::served());
        $this->pageOf('Shop I', 'incepxion');
        $this->assertSame(['likha', 'incepxion'], Company::served());
    }

    public function test_S_368_I_scope_adds_no_sql_without_company_rows(): void
    {
        $plain = DB::table('page_settings')->where('id', '>', 0);
        $scoped = Company::scope(DB::table('page_settings')->where('id', '>', 0), 'page_name');
        $this->assertSame($plain->toSql(), $scoped->toSql());
        $this->assertSame($plain->getBindings(), $scoped->getBindings());

        $plainId = DB::table('page_settings')->where('id', '>', 0);
        $this->assertSame($plainId->toSql(), Company::scope(DB::table('page_settings')->where('id', '>', 0), 'value', null, 'id')->toSql());
        $this->assertSame($plainId->toSql(), Company::scope(DB::table('page_settings')->where('id', '>', 0), 'value', null, 'sender')->toSql());
    }

    public function test_scope_keeps_the_rows_of_the_company_pages(): void
    {
        $this->twoCompanies();
        DB::table('page_sender_mappings')->insert([
            // Spec 368e item 4: a mapping is the company that saved it (an unstamped row is the server's).
            ['PAGE' => 'Shop L', 'SENDER_NAME' => 'L Sender', 'host_scope' => null], ['PAGE' => 'Shop I', 'SENDER_NAME' => ' I Sender ', 'host_scope' => 'incepxion'],
        ]);
        $names = fn (?string $co) => Company::scope(DB::table('page_settings'), 'page_name', $co)->orderBy('page_name')->distinct()->pluck('page_name')->all();

        $this->assertSame(['Shop L'], $names('likha'));
        $this->assertSame(['Shop I', 'Shop I2'], $names('incepxion'));
        $this->assertSame(['i sender'], Company::senders('incepxion'));
        $this->assertSame(['i sender'], Company::foreignSenders('likha'));
    }

    public function test_scope_host_null_is_the_default_company(): void
    {
        $sql = Company::scopeHost(DB::table('page_settings'), 'host_scope', 'likha')->toSql();
        $this->assertStringContainsString('"host_scope" is null', $sql);
        $this->assertStringNotContainsString('is null', Company::scopeHost(DB::table('page_settings'), 'host_scope', 'incepxion')->toSql());
        $this->assertNull(Company::hostValue('likha'));
        $this->assertSame('incepxion', Company::hostValue('incepxion'));
        $this->assertSame('', Company::cacheSuffix('likha'));
        $this->assertSame(':incepxion', Company::cacheSuffix('incepxion'));
        $this->assertSame('_all', Company::allPage('likha'));
        $this->assertSame('_all@incepxion', Company::allPage('incepxion'));
    }

    public function test_S_368_B_ensure_page_is_404_for_another_company_page(): void
    {
        $this->twoCompanies();
        Company::ensurePage('Shop L');
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        Company::ensurePage('Shop I');
    }
    public function test_S_368_I_with_the_rows_switch_off_no_company_row_is_read(): void
    {
        $this->twoCompanies();
        config(['company.rows' => false]);
        Company::flush();
        $n = 0;
        \Illuminate\Support\Facades\DB::listen(function () use (&$n) { $n++; });

        $this->assertSame('likha', Company::ofPage('Shop I'), 'off: every page is the server\'s company');
        $this->assertTrue(Company::single());
        $this->assertSame('localhost', Company::host());
        $this->assertSame(0, $n, 'no query and no database cache read');
    }
}
