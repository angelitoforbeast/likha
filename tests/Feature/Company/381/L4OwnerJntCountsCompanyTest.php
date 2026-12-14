<?php

namespace Tests\Feature\Company\S381;

use App\Services\OwnerPrivate\SummaryDays;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L4: the owner-private J&T counts per page take only the viewer's company's parcels (from_jnts.host_scope),
 * also when both companies ship under one sender name.
 */
class L4OwnerJntCountsCompanyTest extends JntCompanyTestCase
{
    private function sharedSender(): void
    {
        $this->senderOf('Shop L', 'Same Sender');
        $this->senderOf('Shop I', 'Same Sender');
        $this->jnt('Same Sender', ['host_scope' => null, 'status' => 'Delivered']);
        $this->jnt('Same Sender', ['host_scope' => 'incepxion', 'status' => 'Delivered']);
        $this->jnt('Same Sender', ['host_scope' => 'incepxion', 'status' => 'In Transit']);
    }

    /** @return array<string, int> page key => total */
    private function totals(string $co): array
    {
        return Company::as($co, fn () => SummaryDays::jntQuery('2026-12-01', '2026-12-01', $co)->get()
            ->groupBy('page_key')->map(fn ($g) => (int) $g->sum('total'))->all());
    }

    public function test_S_381_1_L4_owner_jnt_counts_take_own_parcels_only(): void
    {
        $this->twoCompanies();
        $this->sharedSender();

        $this->assertSame(['shop l' => 1], $this->totals('likha'));
        $this->assertSame(['shop i' => 2], $this->totals('incepxion'));
    }

    public function test_S_381_3_L4_one_company_counts_every_parcel(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->senderOf('Shop L', 'Same Sender');
        $this->jnt('Same Sender', ['host_scope' => null]);
        $this->jnt('Same Sender', ['host_scope' => null]);
        DB::enableQueryLog();
        $this->assertSame(['shop l' => 2], $this->totals('likha'));
        $this->assertStringNotContainsString('host_scope', collect(DB::getQueryLog())->pluck('query')->implode("\n"));
    }
}
