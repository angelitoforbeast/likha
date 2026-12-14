<?php

namespace Tests\Feature\Company\S381;

use App\Jobs\ExportJntStatusToGsheet;
use App\Support\Company;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L12: the page column of the J&T status export comes from the exporting company's sender mappings
 * (host_scope), also when both companies map one sender name.
 */
class L12JntStatusExportCompanyTest extends JntCompanyTestCase
{
    /** @return array<int, array{0: string, 1: string}> waybill and page of the rows the job would write */
    private function rows(string $co): array
    {
        return Company::as($co, fn () => (new ExportJntStatusToGsheet('All', '2026-12-01 to 2026-12-01'))->rowsQuery()->get()
            ->map(fn ($r) => [$r->waybill_number, $r->page])->all());
    }

    public function test_S_381_1_L12_export_page_column_is_own_company_page(): void
    {
        $this->twoCompanies();
        $this->senderOf('Shop L', 'Same Sender');
        $this->senderOf('Shop I', 'Same Sender');
        $this->jnt('Same Sender', ['host_scope' => null, 'waybill_number' => 'WB-L']);
        $this->jnt('Same Sender', ['host_scope' => 'incepxion', 'waybill_number' => 'WB-I']);

        $this->assertSame([['WB-L', 'Shop L']], $this->rows('likha'));
        $this->assertSame([['WB-I', 'Shop I']], $this->rows('incepxion'));
    }
}
