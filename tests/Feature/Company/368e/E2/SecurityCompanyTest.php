<?php

namespace Tests\Feature\Company\S368e\E2;

require_once __DIR__ . '/SliceE2TestCase.php';

use App\Models\AllowedIp;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368e E2.4 (review proofs AllowedIpCrossCompanyTest and PlaybookRolesCrossCompanyTest, roles part): the allowed
 * IPs (the server's login gate) and the roles are shared by every company on the server. With two or more active
 * companies only the owner may list, add, edit or delete them; anyone else gets 404. With one company: as before.
 * Amendment 368e-1 replaced this for the allowed IPs (each company has its own list); the roles stay owner-only.
 */
class SecurityCompanyTest extends SliceE2TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // roles.access_level comes from a MySQL-only migration; the roles screen and its saves use it.
        if (!\Illuminate\Support\Facades\Schema::hasColumn('roles', 'access_level')) {
            \Illuminate\Support\Facades\Schema::table('roles', fn ($t) => $t->integer('access_level')->nullable());
        }
    }

    private function role(string $name): int
    {
        return (int) DB::table('roles')->insertGetId(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
    }

    // The two allowed-IP owner-only tests were replaced by amendment 368e-1 (allowed IPs per company):
    // see tests/Feature/Company/368e/M/AllowedIpsCompanyTest.

    public function test_second_company_ceo_cannot_list_add_or_rename_roles(): void
    {
        $this->twoCompanies();
        $rid = $this->role('Encoder');

        $this->signIn('incepxion');
        $this->get('/roles/index')->assertNotFound();
        $this->post('/roles/store', ['name' => 'Added by incepxion'])->assertNotFound();
        $this->post('/roles/update/' . $rid, ['name' => 'Renamed by incepxion'])->assertNotFound();

        $this->assertSame('Encoder', DB::table('roles')->where('id', $rid)->value('name'));
        $this->assertFalse(DB::table('roles')->where('name', 'Added by incepxion')->exists());

        $this->signIn('likha');
        $this->get('/roles/index')->assertOk()->assertSee('Encoder');
        $this->post('/roles/update/' . $rid, ['name' => 'Renamed by the owner'])->assertRedirect();
        $this->assertSame('Renamed by the owner', DB::table('roles')->where('id', $rid)->value('name'));
    }

    public function test_one_company_allowed_ips_and_roles_are_unchanged(): void
    {
        foreach ([false, true] as $rows) {
            config(['company.rows' => $rows]);
            $this->pageOf('Shop L ' . (int) $rows, 'likha');
            $ip = '198.51.100.' . (20 + (int) $rows);

            // Today's rules: an OIC adds an IP and sees only theirs; only the CEO edits or deletes; the CEO manages roles.
            $oic = $this->signIn('likha', 'Data Encoder - OIC');
            $this->post('/allowed-ips', ['ip_address' => $ip])->assertRedirect();
            $row = AllowedIp::where('ip_address', $ip)->firstOrFail();
            $this->assertSame($oic->id, (int) $row->created_by);
            $this->get('/allowed-ips')->assertOk()->assertSee($ip);
            $this->delete('/allowed-ips/' . $row->id)->assertForbidden();

            $this->signIn('likha');
            $this->get('/allowed-ips')->assertOk()->assertSee($ip);
            $this->delete('/allowed-ips/' . $row->id)->assertRedirect();
            $this->assertFalse(AllowedIp::whereKey($row->id)->exists());

            $rid = $this->role('Role ' . (int) $rows);
            $this->get('/roles/index')->assertOk();
            $this->post('/roles/update/' . $rid, ['name' => 'Renamed ' . (int) $rows])->assertRedirect();
            $this->assertSame('Renamed ' . (int) $rows, DB::table('roles')->where('id', $rid)->value('name'));
            $this->signIn('likha', 'Marketing');
            $this->get('/roles/index')->assertForbidden();
        }
    }
}
