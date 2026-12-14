<?php

namespace Tests\Feature\Company\S381;

use App\Services\Jnt\JntRows;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/** Spec 381 follow-up: Company::scopeHost treats an empty host_scope as the server's default company, as JntRows::owns does. */
class ScopeHostEmptyTest extends JntCompanyTestCase
{
    public function test_S_381_1_scope_host_reads_an_empty_host_scope_as_the_default_company(): void
    {
        $this->twoCompanies();
        foreach (['Null' => null, 'Empty' => '', 'Likha' => 'likha', 'Incepxion' => 'incepxion'] as $name => $host) {
            DB::table('suppliers')->insert(['name' => $name, 'opening_balance' => 0, 'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
        }

        foreach (['likha' => ['Empty', 'Likha', 'Null'], 'incepxion' => ['Incepxion']] as $co => $want) {
            $this->assertSame($want, Company::as($co, fn () => Company::table('suppliers')->orderBy('name')->pluck('name')->all()), $co);
            $owned = DB::table('suppliers')->orderBy('name')->get()->filter(fn ($r) => JntRows::owns($r->host_scope, $co))->pluck('name')->values()->all();
            $this->assertSame($want, $owned, "JntRows::owns agrees for {$co}");
        }
    }
}
