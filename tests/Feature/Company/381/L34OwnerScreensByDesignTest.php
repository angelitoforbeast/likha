<?php

namespace Tests\Feature\Company\S381;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L34 and the owner's "No company" screen: the two owner screens Guard 1 flags for the server company's CEO
 * read every company's rows by design (CompanyNoOwner::isOwner); every other viewer sees only their own company's.
 */
class L34OwnerScreensByDesignTest extends JntCompanyTestCase
{
    public function test_S_381_1_L34_access_report_counts_only_own_people_except_for_the_owner(): void
    {
        $this->twoCompanies();
        $users = [];
        foreach (['likha', 'incepxion'] as $co) {
            $users[$co] = $this->signIn($co);
            DB::table('access_records')->insert(['day' => now('Asia/Manila')->toDateString(), 'user_id' => $users[$co]->id, 'role' => 'Role ' . $co,
                'path_pattern' => '/x', 'decision' => 'unmapped', 'hits' => 1, 'last_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->actingAs($users['incepxion']);
        $this->assertSame(['Role incepxion'], $this->get('/owner/access-report')->assertOk()->viewData('roles')->all());
        // The owner (a CEO of the server's own company) counts every company's people (spec 368d D12).
        $this->actingAs($users['likha']);
        $this->assertSame(['Role incepxion', 'Role likha'], $this->get('/owner/access-report')->assertOk()->viewData('roles')->all());
    }

    public function test_S_381_1_L34_no_company_screen_is_the_owners_only(): void
    {
        $this->twoCompanies();
        $this->signIn('incepxion');
        $this->get('/owner/no-company')->assertNotFound();
        $this->signIn('likha', 'Marketing');
        $this->get('/owner/no-company')->assertNotFound();
        $this->signIn('likha');
        $this->get('/owner/no-company')->assertOk();
    }
}
