<?php

namespace Tests\Feature\Company\C368b;

use App\Models\AppSetting;
use App\Models\PageSetting;
use App\Support\Company;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368b slice C: a two-company test database on top of a slice's own test case. The server's default company is
 * likha; the pages named in companyPages() get a site/company row. Needs page_settings and app_settings.
 */
trait TwoCompanies
{
    /** @param array<string, string> $pages page name => company */
    protected function companyPages(array $pages): void
    {
        config(['company.default' => 'likha', 'company.rows' => true]);
        foreach ($pages as $page => $co) {
            PageSetting::create(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => $co, 'active' => true]);
            \Tests\Feature\Company\ActiveCompanies::activate($co);
        }
        Company::flush();
    }

    protected function userCompany(int $userId, string $co): void
    {
        AppSetting::set(Company::USER_PREFIX . $userId, $co);
        \Tests\Feature\Company\ActiveCompanies::activate($co);
        Company::flush();
    }

    /** Every SQL statement run by $work, lower case. @return list<string> */
    protected function sqlOf(callable $work): array
    {
        $sql = [];
        DB::listen(function ($q) use (&$sql) { $sql[] = strtolower($q->sql . ' | ' . json_encode($q->bindings)); });
        $work();

        return $sql;
    }

    /** S-368b.4: a one-company server reads no company row and adds no company clause. */
    protected function assertNoCompanySql(array $sql): void
    {
        $this->assertNotEmpty($sql);
        foreach ($sql as $s) {
            $this->assertStringNotContainsString('host_scope', $s, $s);
            $this->assertStringNotContainsString('company.', $s, $s);   // no company.user.<id> or company.<co>.<key> row read
            $this->assertStringNotContainsString('"company"', $s, $s);  // no page_settings site/company row read
            $this->assertStringNotContainsString('1 = 0', $s, $s);
        }
    }
}
