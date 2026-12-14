<?php

namespace Tests\Feature\Company\S381;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381, Guard 1 group 15: /chatblast/page-settings/customers with no page chosen lists the customers whose page is
 * blank. Those rows have no company page, so they are the server's own company's (Company::scope: '' = the default
 * company); another company sees none of them. Another company's page stays 404.
 */
class G15PageSettingsCustomersTest extends JntCompanyTestCase
{
    private function customer(string $page, string $psid): void
    {
        DB::table('botcake_psids')->insert(['source' => 'api', 'status' => 'available', 'page' => $page, 'fb_name' => 'Buyer ' . $psid,
            'psid' => $psid, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<int, string> the PSIDs the page lists */
    private function listed(string $query = ''): array
    {
        return collect($this->get('/chatblast/page-settings/customers' . $query)->assertOk()->viewData('customers')->items())->pluck('psid')->all();
    }

    public function test_S_381_1_G15_customers_without_a_page_are_not_shown_to_another_company(): void
    {
        $this->twoCompanies();
        $this->customer('', '900');
        $this->customer('Shop L', '901');
        $this->customer('Shop I', '902');

        $this->signIn('incepxion');
        $this->assertSame([], $this->listed());
        $this->assertSame(['902'], $this->listed('?page=Shop+I'));
        $this->get('/chatblast/page-settings/customers?page=Shop+L')->assertNotFound();

        $this->signIn('likha');
        $this->assertSame(['900'], $this->listed());
        $this->assertSame(['901'], $this->listed('?page=Shop+L'));
    }

    public function test_S_381_3_G15_one_company_list_is_unchanged(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->customer('', '900');
        $this->signIn('likha');
        $this->assertSame(['900'], $this->listed());
    }
}
