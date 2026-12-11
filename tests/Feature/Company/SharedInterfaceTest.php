<?php

namespace Tests\Feature\Company;

use App\Support\Company;
use App\Support\CompanyInactive;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Spec 368c, shared interface: active(), served(), isActive(), runAs(), forEachActive(), hidesUnowned() and the D9 rule of
 * ofPage()/ofPageId(). likha is the server's default; incepxion is listed by the seed rows but inactive until its
 * `company.incepxion.active` row says so.
 */
class SharedInterfaceTest extends CompanyTestCase
{
    private function setActive(string $co, string $value): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => Company::activeKey($co)], ['value' => $value]);
        Company::flush();
    }

    public function test_D6_only_the_default_is_active_until_a_row_activates_another(): void
    {
        $this->assertSame(['likha'], Company::active());
        $this->assertSame(['likha'], Company::served());
        $this->assertTrue(Company::isActive('likha'));
        $this->assertFalse(Company::isActive('incepxion'));

        $this->setActive('incepxion', '1');
        $this->assertSame(['likha', 'incepxion'], Company::active());
        $this->assertSame(Company::active(), Company::served());
        $this->assertTrue(Company::isActive(' Incepxion '));

        $this->setActive('incepxion', '0');
        $this->assertSame(['likha'], Company::active(), 'a row saying 0 is inactive');
    }

    public function test_D6_the_default_is_listed_first_and_an_unlisted_slug_never_counts(): void
    {
        config(['company.default' => 'incepxion']);
        $this->setActive('likha', '1');
        $this->setActive('acme', '1'); // no company.acme.name row: not a company
        $this->assertSame(['incepxion', 'likha'], Company::active());
        $this->assertFalse(Company::isActive('acme'));
    }

    public function test_D6_with_the_rows_switch_off_only_the_default_is_active_and_nothing_is_read(): void
    {
        $this->setActive('incepxion', '1');
        config(['company.rows' => false]);
        Company::flush();
        $n = 0;
        DB::listen(function () use (&$n) { $n++; });

        $this->assertSame(['likha'], Company::active());
        $this->assertSame(['likha'], Company::served());
        $this->assertFalse(Company::hidesUnowned());
        $this->assertTrue(Company::single());
        $this->assertSame('likha', Company::ofPage('Any Page'));
        $this->assertSame('likha', Company::ofPageId('123'));
        $this->assertSame(0, $n, 'no query and no database cache read');
    }

    public function test_one_company_the_interface_adds_no_query_after_the_rows_are_read(): void
    {
        $this->pageOf('Shop L', 'likha');
        Company::rows();
        Company::ofPage('Shop L');
        $sql = [];
        DB::listen(function ($q) use (&$sql) { $sql[] = $q->sql; });

        $this->assertSame(['likha'], Company::active());
        $this->assertTrue(Company::single());
        $this->assertFalse(Company::hidesUnowned());
        $this->assertSame('likha', Company::ofPage('Shop L'));
        $this->assertSame('likha', Company::ofPage('No Row'), 'one active company: a page with no row is the default, as today');
        $this->assertSame([], $sql);
    }

    public function test_D9_two_active_companies_hide_rows_with_no_owner(): void
    {
        $this->assertFalse(Company::hidesUnowned());
        $this->setActive('incepxion', '1');
        $this->assertTrue(Company::hidesUnowned());

        $this->pageOf('Shop L', 'likha');
        $this->pageOf('Shop I', 'incepxion');
        $this->pageId('Shop L', '1001');
        $this->pageId('Shop I', '2001');
        $this->pageId('Shop X', '3001');
        \App\Models\BotcakeChat::forgetPageMap();

        $this->assertSame('likha', Company::ofPage(' shop l '));
        $this->assertSame('incepxion', Company::ofPage('Shop I'));
        $this->assertNull(Company::ofPage('Shop X'), 'a page with no company row has no company');
        $this->assertNull(Company::ofPage(null));
        $this->assertSame('likha', Company::ofPageId('1001'));
        $this->assertSame('incepxion', Company::ofPageId('2001'));
        $this->assertNull(Company::ofPageId('3001'), 'a mapped id whose page has no company row');
        $this->assertNull(Company::ofPageId('9999'), 'an id not in the page map');
    }

    /** Amendment 368c-1 (slice 4): a J&T table's nullable `company` column works with the 368a host helpers. */
    public function test_368c_1_a_company_column_reads_and_writes_through_the_host_helpers(): void
    {
        $sql = fn ($q) => $q->toSql();
        $base = DB::table('from_jnts as j');
        $this->assertSame($sql(DB::table('from_jnts as j')), $sql(Company::scopeHost(clone $base, 'j.company')), 'one company: the SQL as today');
        $this->assertSame([], Company::hostColumns(null, 'company'), 'one company: inserts as today');

        $this->setActive('incepxion', '1');
        $this->assertSame(['company' => 'incepxion'], Company::hostColumns('incepxion', 'company'));
        $this->assertSame([], Company::hostColumns('likha', 'company'), 'the server\'s own company writes NULL');
        $this->assertStringContainsString('"j"."company" = ?', $sql(Company::scopeHost(clone $base, 'j.company', 'incepxion')));
        $this->assertStringContainsString('"j"."company" is null', $sql(Company::scopeHost(clone $base, 'j.company', 'likha')));
    }

    public function test_single_is_false_with_two_active_or_with_rows_of_an_inactive_company(): void
    {
        $this->assertTrue(Company::single());
        $this->setActive('incepxion', '1');
        $this->assertFalse(Company::single(), 'two active companies, even before any page row');

        $this->setActive('incepxion', '0');
        $this->assertTrue(Company::single());
        // A page row of an inactive company (data moved in before activation): its rows stay filtered.
        DB::table('page_settings')->insert(['page_name' => 'Moved', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'incepxion', 'active' => true]);
        Company::flush();
        $this->assertFalse(Company::single());
        $this->assertSame(['likha'], Company::served(), 'still not served');
    }

    public function test_run_as_sets_the_company_and_its_config_and_restores_both(): void
    {
        $this->setActive('incepxion', '1');
        $this->credential('incepxion', 'services.openai.key', 'sk-incepxion');
        config(['services.openai.key' => 'sk-today']);

        $seen = Company::runAs('incepxion', fn () => [Company::current(), config('services.openai.key')]);
        $this->assertSame(['incepxion', 'sk-incepxion'], $seen);
        $this->assertSame('likha', Company::current());
        $this->assertSame('sk-today', config('services.openai.key'));
    }

    public function test_run_as_restores_after_an_exception_and_nests(): void
    {
        $this->setActive('incepxion', '1');
        try {
            Company::runAs('incepxion', function () {
                $this->assertSame('likha', Company::runAs('likha', fn () => Company::current()), 'nested');
                $this->assertSame('incepxion', Company::current(), 'the outer company is back after the inner run');
                throw new \RuntimeException('boom');
            });
            $this->fail('the exception is not swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        $this->assertSame('likha', Company::current());
    }

    public function test_run_as_refuses_an_inactive_or_unknown_company(): void
    {
        $ran = false;
        try {
            Company::runAs('incepxion', function () use (&$ran) { $ran = true; });
            $this->fail('an inactive company runs nothing');
        } catch (CompanyInactive $e) {
            $this->assertSame('incepxion', $e->company);
        }
        $this->assertFalse($ran);

        $this->expectException(\InvalidArgumentException::class);
        Company::runAs('nope', fn () => null);
    }

    public function test_for_each_active_runs_once_per_active_company_and_goes_on_after_a_failure(): void
    {
        Log::spy();
        $seen = [];
        Company::forEachActive(function (string $co) use (&$seen) { $seen[] = [$co, Company::current()]; });
        $this->assertSame([['likha', 'likha']], $seen, 'an inactive company gets no run');

        $this->setActive('incepxion', '1');
        $seen = [];
        Company::forEachActive(function (string $co) use (&$seen) {
            if ($co === 'likha') throw new \RuntimeException('likha failed');
            $seen[] = [$co, Company::current()];
        });
        $this->assertSame([['incepxion', 'incepxion']], $seen, 'the next company still runs');
        $this->assertSame('likha', Company::current());
        Log::shouldHaveReceived('error')->with('COMPANY_RUN_FAILED', \Mockery::on(fn ($c) => $c['company'] === 'likha'
            && str_contains($c['error'], 'likha failed')))->once();
    }
}
