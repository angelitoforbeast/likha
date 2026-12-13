<?php

namespace Tests\Feature\Company\S368e\M;

require_once dirname(__DIR__) . '/E2/SliceE2TestCase.php';

use App\Services\AiFollowups;
use App\Support\Company;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\S368e\E2\SliceE2TestCase;

/**
 * Review 2 of 368e, the minors (two companies; the one-company SQL of these is in OneCompanyMergeSqlTest and E1's tests):
 * - 4: another company's AI follow-up settings are the built-in defaults until it saves its own, never the server's;
 * - 5: `checklist:ai-followups` fails when a company's pass failed, after every company had its turn;
 * - 6: a page name used by an order stored with a trailing space is found by the index on MySQL (pageOrdersQuery).
 */
class Review2MinorsTest extends SliceE2TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    public function test_r2_another_company_s_followup_settings_are_the_defaults_not_the_server_s(): void
    {
        $this->signIn('likha');
        $this->postJson('/checklist/ai-followups/settings', ['monthly_cap_php' => 4321.5, 'php_per_usd' => 77.7, 'enabled' => true])->assertOk();

        $this->signIn('incepxion');
        $s = $this->postJson('/checklist/ai-followups/settings', ['auto_approve' => false])->assertOk()->json('settings');
        $d = AiFollowups::DEFAULTS;
        $this->assertEquals([(float) $d['monthly_cap_php'], (float) $d['php_per_usd'], false], [$s['monthly_cap_php'], $s['php_per_usd'], $s['enabled']]);
        $this->postJson('/checklist/ai-followups/settings', ['monthly_cap_php' => 100])->assertOk();
        $this->assertSame(100.0, Company::as('incepxion', fn () => AiFollowups::settings())['monthly_cap_php']);
        $l = Company::as('likha', fn () => AiFollowups::settings());
        $this->assertSame([4321.5, 77.7, true], [$l['monthly_cap_php'], $l['php_per_usd'], $l['enabled']], 'the server company keeps its own');
    }

    public function test_r2_the_followup_command_fails_when_a_company_s_pass_failed_and_still_runs_the_others(): void
    {
        // pinned before AiFollowups::LATEST_MINUTES (21:00): after it the pass has no window left and runs nothing to fail
        Carbon::setTestNow(Carbon::today()->setTime(10, 0));
        $this->person('likha', 'Marketing');
        $this->person('incepxion', 'Marketing');
        foreach (['likha', 'incepxion'] as $co) Company::as($co, fn () => AiFollowups::saveSettings(['enabled' => true]));
        // The server company's pass breaks on its staff read; incepxion's goes on.
        DB::listen(function ($q) {
            if (Company::current() === 'likha' && str_contains($q->sql, 'employee_profiles')) throw new \RuntimeException('boom');
        });
        $this->artisan('checklist:ai-followups')
            ->expectsOutputToContain('[incepxion] ai-followups:')
            ->expectsOutputToContain('ai-followups failed for: likha')
            ->assertExitCode(1);
    }

    public function test_r2_page_name_orders_match_a_stored_trailing_space_by_the_index_on_mysql(): void
    {
        $q = Company::pageOrdersQuery('Gone  Page ', true);
        $this->assertSame('select * from "macro_output" as "mo" where (("mo"."PAGE" like ? and TRIM(mo.PAGE) = ?) or ("mo"."PAGE" like ? and TRIM(mo.PAGE) = ?))', $q->toSql());
        $this->assertSame(['Gone  Page%', 'Gone  Page', 'Gone Page%', 'Gone Page'], $q->getBindings());
        $this->assertSame(['50\%\_off%', '50%_off'], Company::pageOrdersQuery('50%_off', true)->getBindings(), 'LIKE wildcards are taken as written');

        // sqlite (the tests' database): the trimmed lower-case key, as before; a stored "Gone Page " is found.
        $this->macro('Gone Page ', []);
        $this->assertTrue(Company::pageOrdersQuery('gone page', false)->exists());
        $this->assertTrue(Company::pageNameUsed('Gone Page', 'incepxion'));
    }
}
