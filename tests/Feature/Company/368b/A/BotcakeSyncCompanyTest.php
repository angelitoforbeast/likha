<?php

namespace Tests\Feature\Company\S368b\A;

use App\Models\BotcakePsid;
use App\Models\BotcakePsidImportRun;
use App\Models\MacroOutput;
use App\Services\BotcakeCustomerMatcher;
use App\Services\BotcakeCustomerSync;
use App\Services\BotcakePsidMatcher;
use App\Services\BotcakeSyncAll;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Botcake\BotcakeApiTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.3: the Botcake customer work across pages (match of every page with a token, reorder copy,
 * the sync plans and "Sync all") runs for one company: a run for X never reads or writes Y's rows.
 */
class BotcakeSyncCompanyTest extends BotcakeApiTestCase
{
    use TwoCompanies;

    private function tokens(): void
    {
        $s = app(PageSettings::class);
        $s->set('Shop L', 'botcake', 'token', 'tok-l-368b');
        $s->set('Shop I', 'botcake', 'token', 'tok-i-368b');
    }

    private function apiCustomer(string $page, string $psid, string $name): void
    {
        BotcakePsid::create(['page' => $page, 'fb_name' => $name, 'psid' => $psid, 'status' => 'available', 'source' => 'api',
            'name_key' => mb_strtolower($name)]);
    }

    public function test_S_368b_3_matching_every_page_with_a_token_matches_the_companys_pages_only(): void
    {
        $this->twoCompanies();
        $this->tokens();
        $this->apiCustomer('Shop L', 'psid-l', 'Ana Cruz');
        $this->apiCustomer('Shop I', 'psid-i', 'Cara Lim');
        $l = $this->order('Shop L', 'Ana Cruz');
        $i = $this->order('Shop I', 'Cara Lim');

        $out = Company::as('incepxion', fn () => app(BotcakeCustomerMatcher::class)->matchPagesWithTokens());

        $this->assertSame(1, $out['by_name']);
        $this->assertSame('psid-i', $i->fresh()->botcake_psid);
        $this->assertNull($l->fresh()->botcake_psid);
    }

    public function test_S_368b_3_reorder_copy_touches_the_companys_pages_only(): void
    {
        $this->twoCompanies();
        $this->order('Shop L', 'Ana Cruz', null, 'psid-l');
        $l = $this->order('Shop L', 'Ana Cruz');
        $this->order('Shop I', 'Cara Lim', null, 'psid-i');
        $i = $this->order('Shop I', 'Cara Lim');

        $this->assertSame(1, Company::as('incepxion', fn () => app(BotcakePsidMatcher::class)->copyReorders()));
        $this->assertSame('psid-i', $i->fresh()->botcake_psid);
        $this->assertNull($l->fresh()->botcake_psid);
        $this->assertSame(1, Company::as('likha', fn () => app(BotcakePsidMatcher::class)->copyReorders()));
        $this->assertSame('psid-l', $l->fresh()->botcake_psid);
    }

    public function test_S_368b_3_sync_plans_read_the_companys_runs_only(): void
    {
        $this->twoCompanies();
        foreach (['Shop L', 'Shop I'] as $page) {
            BotcakePsidImportRun::create(['status' => 'done', 'source' => 'api', 'page_name' => $page, 'stop_reason' => 'end', 'read_kind' => 'window', 'start_batch' => 1,
                'subscribed_newest' => now()->toDateString()]);
        }

        $this->assertSame(['shop i'], array_keys(Company::as('incepxion', fn () => app(BotcakeCustomerSync::class)->plans())));
        $this->assertSame(['shop l'], array_keys(Company::as('likha', fn () => app(BotcakeCustomerSync::class)->plans())));
    }

    public function test_S_368b_3_sync_all_is_one_run_per_company_with_its_own_pages(): void
    {
        Queue::fake();
        $this->twoCompanies();
        $this->tokens();
        $all = fn () => app(BotcakeSyncAll::class);

        $this->assertSame('started', Company::as('likha', fn () => $all()->start(1))['status']);
        $this->assertNull(Company::as('incepxion', fn () => $all()->panel()));

        $res = Company::as('incepxion', fn () => $all()->start(2));
        $this->assertSame('started', $res['status']);
        $this->assertSame('Shop I', $res['sync_all']['current']);
        $this->assertCount(1, $res['sync_all']['history']);
        $this->assertSame('Shop L', Company::as('likha', fn () => $all()->panel())['current']);
        $this->assertSame(['Shop L'], BotcakePsidImportRun::where('source', BotcakeSyncAll::SOURCE)->orderBy('id')->first()->sync_state['pages']);
    }

    public function test_S_368b_4_one_company_sync_all_row_and_sql_are_todays(): void
    {
        Queue::fake();
        $this->tokens();
        $this->pageIdOf('Shop L', '1001');
        $this->pageIdOf('Shop I', '2001');

        \Illuminate\Support\Facades\DB::enableQueryLog();
        $res = app(BotcakeSyncAll::class)->start(1);
        $sql = implode("\n", array_column(\Illuminate\Support\Facades\DB::getQueryLog(), 'query'));

        $this->assertSame(['Shop I', 'Shop L'], collect(BotcakePsidImportRun::where('source', BotcakeSyncAll::SOURCE)->sole()->sync_state['pages'])->sort()->values()->all());
        $this->assertArrayNotHasKey('company', BotcakePsidImportRun::where('source', BotcakeSyncAll::SOURCE)->sole()->sync_state);
        $this->assertSame('started', $res['status']);
        $this->assertStringNotContainsString('json_extract', $sql);
    }
}
