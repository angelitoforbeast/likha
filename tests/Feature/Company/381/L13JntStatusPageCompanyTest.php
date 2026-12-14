<?php

namespace Tests\Feature\Company\S381;

use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L13: the page column of /jnt/status comes from the viewer's company's sender mappings (host_scope), also when
 * both companies map one sender name.
 */
class L13JntStatusPageCompanyTest extends JntCompanyTestCase
{
    public function test_S_381_1_L13_jnt_status_page_column_is_own_company_page(): void
    {
        $this->twoCompanies();
        $this->senderOf('Shop L', 'Same Sender');
        $this->senderOf('Shop I', 'Same Sender');
        $this->jnt('Same Sender', ['host_scope' => null, 'waybill_number' => 'WB-L']);
        $this->jnt('Same Sender', ['host_scope' => 'incepxion', 'waybill_number' => 'WB-I']);

        foreach (['likha' => ['WB-L', 'Shop L'], 'incepxion' => ['WB-I', 'Shop I']] as $co => [$wb, $page]) {
            $this->signIn($co);
            $rows = collect($this->get('/jnt/status?date_range=2026-12-01+to+2026-12-01')->assertOk()->viewData('rows')->items());
            $this->assertSame([[$wb, $page]], $rows->map(fn ($r) => [$r->waybill_number, $r->page])->all(), $co);
        }
    }

    public function test_S_381_3_L13_one_company_page_column_unchanged(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->senderOf('Shop L', 'Sender L');
        $this->jnt('Sender L', ['waybill_number' => 'WB-L']);
        $this->signIn('likha');
        $rows = collect($this->get('/jnt/status?date_range=2026-12-01+to+2026-12-01')->assertOk()->viewData('rows')->items());
        $this->assertSame([['WB-L', 'Shop L']], $rows->map(fn ($r) => [$r->waybill_number, $r->page])->all());
    }
}
