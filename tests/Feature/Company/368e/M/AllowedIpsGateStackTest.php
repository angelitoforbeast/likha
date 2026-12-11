<?php

namespace Tests\Feature\Company\S368e\M;

require_once dirname(__DIR__) . '/E2/SliceE2TestCase.php';

use App\Http\Middleware\AllowedIpMiddleware;
use App\Models\AllowedIp;
use App\Models\User;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\S368e\E2\SliceE2TestCase;

/**
 * Review 2 of 368e, from the reviewer's R2AllowedIpTest: the allowed-IP list per company and the login gate through the
 * real middleware stack (the test base's pass-through is forgotten). Blocker 1: two companies working from one office
 * both list its IP (UNIQUE(ip_address, host_key), migration 368630) and both staffs pass the gate.
 */
class AllowedIpsGateStackTest extends SliceE2TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->app->forgetInstance(AllowedIpMiddleware::class); // the real gate
    }

    /** Status of a gated page for $user from $ip: 403 + "IP is not allowed" = refused by the gate. */
    private function hit(User $user, string $ip): string
    {
        $res = $this->actingAs($user->fresh())->withServerVariables(['REMOTE_ADDR' => $ip])->get('/owner/no-company');
        $gate = $res->status() === 403 && str_contains($res->getContent(), 'IP is not allowed') ? ' GATE' : '';

        return $res->status() . $gate . ($res->isRedirect() ? ' ->' . $res->headers->get('Location') : '');
    }

    public function test_r2_b_ceo_cannot_see_edit_or_delete_a_ips_and_oic_manages_b_list(): void
    {
        $owner = $this->signIn('likha');
        $a = AllowedIp::create(['ip_address' => '203.0.113.7', 'label' => 'Likha office', 'created_by' => $owner->id]);
        $this->signIn('incepxion');
        $this->get('/allowed-ips')->assertOk()->assertDontSee('203.0.113.7')->assertDontSee('Likha office');
        $this->put('/allowed-ips/' . $a->id, ['ip_address' => '203.0.113.9'])->assertNotFound();
        $this->delete('/allowed-ips/' . $a->id)->assertNotFound();
        $this->assertSame('203.0.113.7', $a->fresh()->ip_address);
        $oic = $this->signIn('incepxion', 'Marketing - OIC');
        $this->post('/allowed-ips', ['ip_address' => '198.51.100.5'])->assertRedirect();
        $this->assertSame('incepxion', AllowedIp::where('ip_address', '198.51.100.5')->value('host_scope'));
        $this->get('/allowed-ips')->assertOk()->assertSee('198.51.100.5')->assertDontSee('203.0.113.7');
    }

    /** Both companies work from one office (one public IP): B cannot list it because A already has it. */
    public function test_r2_shared_office_ip_locks_b_out(): void
    {
        $owner = $this->signIn('likha');
        AllowedIp::create(['ip_address' => '203.0.113.7', 'label' => 'Shared office', 'created_by' => $owner->id]);
        $bCeo = $this->signIn('incepxion');
        $res = $this->from('/allowed-ips')->post('/allowed-ips', ['ip_address' => '203.0.113.7', 'label' => 'Our office']);
        $errors = session('errors')?->get('ip_address') ?? [];
        $listed = AllowedIp::where('ip_address', '203.0.113.7')->where('host_scope', 'incepxion')->exists();
        $bStaff = $this->person('incepxion', 'Marketing');
        $gate = $this->hit($bStaff, '203.0.113.7');
        $this->assertTrue($listed, "B's CEO could not add the office IP A already lists");
        $this->assertStringStartsNotWith('403', $gate, "B's staff are locked out at the shared office");
    }

    public function test_r2_gate_edge_cases(): void
    {
        $owner = $this->signIn('likha');
        AllowedIp::create(['ip_address' => '203.0.113.30', 'created_by' => $owner->id]);
        AllowedIp::create(['ip_address' => '198.51.100.30', 'created_by' => $owner->id, 'host_scope' => 'incepxion']);
        $noRow = User::create(['name' => 'No Row', 'email' => 'norow@example.test', 'password' => 'secret-password']);
        $noRow->employeeProfile()->update(['role' => 'Marketing']);
        $a = $this->person('likha', 'Marketing');
        $b = $this->person('incepxion', 'Marketing');
        $bCeo = $this->person('incepxion', 'CEO');
        Company::flush();

        $r = [
            'norow@A' => $this->hit($noRow, '203.0.113.30'),
            'norow@B' => $this->hit($noRow, '198.51.100.30'),
            'owner@none' => $this->hit($owner, '192.0.2.50'),
            'A@B' => $this->hit($a, '198.51.100.30'),
            'B@A' => $this->hit($b, '203.0.113.30'),
            'B@B' => $this->hit($b, '198.51.100.30'),
            'bCeo@none' => $this->hit($bCeo, '192.0.2.50'),
        ];
        // B goes inactive.
        DB::table('app_settings')->where('key', Company::activeKey('incepxion'))->update(['value' => '0']);
        Company::flush();
        $r['inactiveB@B'] = $this->hit($b, '198.51.100.30');
        $r['inactiveBCeo@none'] = $this->hit($bCeo, '192.0.2.50');
        $r['norow@A_oneco'] = $this->hit($noRow, '203.0.113.30');

        $this->assertStringStartsNotWith('403', $r['norow@A']);
        $this->assertSame('403 GATE', $r['norow@B']);
        $this->assertStringStartsNotWith('403', $r['owner@none']);
        $this->assertSame('403 GATE', $r['A@B']);
        $this->assertSame('403 GATE', $r['B@A']);
        $this->assertStringStartsNotWith('403', $r['B@B']);
        $this->assertStringStartsWith('302', $r['inactiveB@B']);
        $this->assertStringStartsWith('302', $r['inactiveBCeo@none']);
    }
}
