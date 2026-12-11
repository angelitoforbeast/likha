<?php

namespace Tests\Feature\Company\S368e\M;

require_once dirname(__DIR__) . '/E2/SliceE2TestCase.php';

use App\Http\Middleware\AllowedIpMiddleware;
use App\Models\AllowedIp;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Company\S368e\E2\SliceE2TestCase;

/**
 * Spec 368e amendment 1: each company has its own allowed-IP list (likha is the server's company, incepxion the second).
 * A company's CEO and OICs work on their own list only; the owner sees and edits every list; the login gate checks a user
 * against their own company's list. This replaces E2 item 4's owner-only rule for the allowed IPs (roles stay owner-only).
 */
class AllowedIpsCompanyTest extends SliceE2TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    /** The gate's answer for $user coming from $ip: 200 when let through, else the abort status. */
    private function gate(User $user, string $ip): int
    {
        Auth::login($user);
        $request = Request::create('/dashboard', 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);
        try {
            // new, not app(): the test base binds a pass-through in its place (withoutMiddleware).
            (new AllowedIpMiddleware())->handle($request, fn () => response('ok'));

            return 200;
        } catch (HttpException $e) {
            return $e->getStatusCode();
        }
    }

    public function test_368e_a1_a_company_s_ceo_works_on_its_own_list_only_and_the_owner_on_all(): void
    {
        $owner = $this->signIn('likha');
        $old = AllowedIp::create(['ip_address' => '203.0.113.7', 'label' => 'Likha office', 'created_by' => $owner->id]); // NULL: the server's

        $this->signIn('incepxion');
        $this->post('/allowed-ips', ['ip_address' => '198.51.100.9', 'label' => 'Incepxion office'])->assertRedirect();
        $mine = AllowedIp::where('ip_address', '198.51.100.9')->firstOrFail();
        $this->assertSame('incepxion', $mine->host_scope);
        $this->get('/allowed-ips')->assertOk()->assertSee('198.51.100.9')->assertDontSee('203.0.113.7');
        $this->put('/allowed-ips/' . $old->id, ['ip_address' => '203.0.113.8', 'label' => 'Changed'])->assertNotFound();
        $this->delete('/allowed-ips/' . $old->id)->assertNotFound();
        $this->put('/allowed-ips/' . $mine->id, ['ip_address' => '198.51.100.10', 'label' => 'Incepxion 2'])->assertRedirect();
        $this->assertSame(['203.0.113.7', 'Likha office'], [$old->fresh()->ip_address, $old->fresh()->label]);

        // The owner (a CEO of the server's company) sees both lists and edits and deletes the second company's IP.
        $this->actingAs($owner->fresh());
        $this->get('/allowed-ips')->assertOk()->assertSee('203.0.113.7')->assertSee('198.51.100.10');
        $this->put('/allowed-ips/' . $mine->id, ['ip_address' => '198.51.100.11', 'label' => 'Set by the owner'])->assertRedirect();
        $this->assertSame('incepxion', $mine->fresh()->host_scope);
        $this->delete('/allowed-ips/' . $mine->id)->assertRedirect();
        $this->assertSame(['203.0.113.7'], AllowedIp::pluck('ip_address')->all());
    }

    public function test_368e_a1_an_oic_of_the_second_company_manages_its_own_list(): void
    {
        $l = $this->signIn('likha', 'Data Encoder - OIC');
        $this->post('/allowed-ips', ['ip_address' => '203.0.113.20'])->assertRedirect();

        $this->signIn('incepxion', 'Marketing - OIC');
        $this->post('/allowed-ips', ['ip_address' => '198.51.100.20', 'label' => 'Branch'])->assertRedirect();
        $row = AllowedIp::where('ip_address', '198.51.100.20')->firstOrFail();
        $this->assertSame('incepxion', $row->host_scope);
        $this->get('/allowed-ips')->assertOk()->assertSee('198.51.100.20')->assertDontSee('203.0.113.20');
        // Edit and delete stay the CEO's, as today.
        $this->delete('/allowed-ips/' . $row->id)->assertForbidden();
        $this->assertNull(AllowedIp::where('ip_address', '203.0.113.20')->value('host_scope'), 'the server company keeps NULL');
        $this->assertSame((int) $l->id, (int) AllowedIp::where('ip_address', '203.0.113.20')->value('created_by'));
    }

    public function test_368e_a1_the_gate_checks_a_user_against_their_own_company_s_list(): void
    {
        $owner = $this->signIn('likha');
        AllowedIp::create(['ip_address' => '203.0.113.30', 'created_by' => $owner->id]);                           // the server's (NULL)
        AllowedIp::create(['ip_address' => '203.0.113.31', 'created_by' => $owner->id, 'host_scope' => 'likha']);   // the server's, stamped
        AllowedIp::create(['ip_address' => '198.51.100.30', 'created_by' => $owner->id, 'host_scope' => 'incepxion']);
        $a = $this->person('likha', 'Marketing');
        $b = $this->person('incepxion', 'Marketing');

        $this->assertSame(200, $this->gate($a, '203.0.113.30'));
        $this->assertSame(200, $this->gate($a, '203.0.113.31'));
        $this->assertSame(403, $this->gate($a, '198.51.100.30'), "B's IP does not let A's staff in");
        $this->assertSame(200, $this->gate($b, '198.51.100.30'));
        $this->assertSame(403, $this->gate($b, '203.0.113.30'), "A's IP does not let B's staff in");
        $this->assertSame(403, $this->gate($b, '203.0.113.31'));
        $this->assertSame(403, $this->gate($b, '192.0.2.1'));
    }

    public function test_368e_a1_the_migration_is_one_instant_nullable_column_and_reruns(): void
    {
        $m = require database_path('migrations/2026_12_12_368620_add_host_scope_to_allowed_ips.php');
        $this->assertSame('ALTER TABLE `' . \Illuminate\Support\Facades\DB::getTablePrefix() . 'allowed_ips` ADD COLUMN `host_scope` VARCHAR(20) NULL, ALGORITHM=INSTANT', $m->addSql());
        $m->up(); // the column is there: nothing happens
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('allowed_ips', 'host_scope'));
        $m->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('allowed_ips', 'host_scope'));
        $m->up();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('allowed_ips', 'host_scope'));
    }
}
