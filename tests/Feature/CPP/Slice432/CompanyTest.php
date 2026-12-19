<?php

namespace Tests\Feature\CPP\Slice432;

require_once dirname(__DIR__, 2) . '/Company/368d/C/SliceCTestCase.php';

use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 432: the COD of the Snapshot popup is each company's own. Every migration, two companies in one database (spec
 * 368b): Shop L is likha's (the server's default), Shop I incepxion's. Each has an old Dec 1 10AM snapshot (cods NULL)
 * and orders that day with its own COD.
 */
class CompanyTest extends SliceCTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:30:00', 'Asia/Manila'));
        $this->macro('Shop L', ['COD' => '111', 'ts_date' => '2026-12-01']);
        $this->macro('Shop I', ['COD' => '888', 'ts_date' => '2026-12-01']);
        foreach (['Shop L' => [], 'Shop I' => Company::hostColumns('incepxion')] as $page => $host) {
            DB::table('cpp_snapshots')->insert(['snapshot_date' => '2026-12-01', 'snapshot_bucket' => '10AM', 'snapshot_at' => '2026-12-01 10:05:00',
                'page_name' => $page, 'page_key' => strtolower(str_replace(' ', '', $page)), 'item_names' => 'Item ' . $page, 'amount_spent' => 10,
                'orders' => 1, 'proceed_orders' => 1, 'created_at' => now(), 'updated_at' => now()] + $host);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function actAs(string $co): void
    {
        $this->signIn($co);
        Company::flush();
        Cache::flush();
    }

    public function test_S_432_9_another_companys_snapshots_and_cods_never_appear(): void
    {
        $detail = fn () => $this->getJson('/ads_manager/cpp/timeline/detail?date=2026-12-01&bucket=10AM')->assertOk();

        $this->actAs('likha');
        $r = $detail();
        $this->assertSame([['Shop L', '111', true]], array_map(fn ($x) => [$x['page_name'], $x['cods'], $x['cods_from_orders']], $r->json('rows')));
        $this->assertStringNotContainsString('888', $r->getContent());

        $this->actAs('incepxion');
        $r = $detail();
        $this->assertSame([['Shop I', '888', true]], array_map(fn ($x) => [$x['page_name'], $x['cods'], $x['cods_from_orders']], $r->json('rows')));
        $this->assertStringNotContainsString('111', $r->getContent());

        // A save is the company's own row with its own CODs; the other company's row is untouched.
        $this->postJson('/ads_manager/cpp/snapshot')->assertOk()->assertJson(['pages_saved' => 1]);
        $this->assertSame(['Shop L' => null, 'Shop I' => '888'], DB::table('cpp_snapshots')->orderBy('id')->pluck('cods', 'page_name')->all());
        $this->assertSame([['Shop I', '888', false]], array_map(fn ($x) => [$x['page_name'], $x['cods'], $x['cods_from_orders']], $detail()->json('rows')));

        $this->actAs('likha');
        $this->assertSame([['Shop L', '111', true]], array_map(fn ($x) => [$x['page_name'], $x['cods'], $x['cods_from_orders']], $detail()->json('rows')));
    }
}
