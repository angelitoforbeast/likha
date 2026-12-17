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

    /** Spec 419-6: adding an allowed IP stays with the roles that had it before 419; no new role gets it. */
    public function test_419_6_no_new_role_adds_an_allowed_ip(): void
    {
        foreach (['Marketing Manager', 'Marketing Assistant - OIC', 'Senior Marketing', 'QA - OIC', 'marketing - oic'] as $i => $role) {
            $this->signIn('likha', $role);
            $this->post('/allowed-ips', ['ip_address' => '203.0.113.' . (40 + $i)])->assertForbidden();
            $this->get('/allowed-ips')->assertOk()->assertDontSee('Add IP');
        }
        $this->assertSame(0, AllowedIp::count());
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
        $unique = require database_path('migrations/2026_12_12_368630_allowed_ips_unique_per_company.php');
        $unique->down(); // host_key (368630) reads host_scope: roll it back first
        $this->assertSame('ALTER TABLE `' . \Illuminate\Support\Facades\DB::getTablePrefix() . 'allowed_ips` ADD COLUMN `host_scope` VARCHAR(20) NULL, ALGORITHM=INSTANT', $m->addSql());
        $m->up(); // the column is there: nothing happens
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('allowed_ips', 'host_scope'));
        $m->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('allowed_ips', 'host_scope'));
        $m->up();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('allowed_ips', 'host_scope'));
    }

    // ---- choice 3 (confirmed): the unique key is per company (migration 368630) ----

    public function test_368e_a1_two_companies_list_the_same_ip_and_each_one_s_staff_pass_the_gate(): void
    {
        $owner = $this->signIn('likha');
        $this->post('/allowed-ips', ['ip_address' => '203.0.113.60', 'label' => 'Shared office'])->assertRedirect()->assertSessionHasNoErrors();
        $ceoI = $this->signIn('incepxion');
        $this->post('/allowed-ips', ['ip_address' => '203.0.113.60', 'label' => 'Shared office'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([null, 'incepxion'], AllowedIp::where('ip_address', '203.0.113.60')->pluck('host_scope')->all());

        // Within one company an IP is still listed once (the form and the key).
        $this->post('/allowed-ips', ['ip_address' => '203.0.113.60'])->assertSessionHasErrors('ip_address');
        $this->actingAs($owner->fresh());
        $this->post('/allowed-ips', ['ip_address' => '203.0.113.60'])->assertSessionHasErrors('ip_address');
        $this->assertSame(2, AllowedIp::where('ip_address', '203.0.113.60')->count());
        try {
            AllowedIp::create(['ip_address' => '203.0.113.60', 'host_scope' => 'incepxion']);
            $this->fail('the unique key (ip_address, host_key) refuses a second row of one company');
        } catch (\Illuminate\Database\QueryException) {
        }

        // Editing an IP checks the row's own company: the owner moves incepxion's row onto an IP likha has.
        $this->post('/allowed-ips', ['ip_address' => '203.0.113.61'])->assertSessionHasNoErrors();
        $rowI = AllowedIp::where('ip_address', '203.0.113.60')->where('host_scope', 'incepxion')->firstOrFail();
        $this->put('/allowed-ips/' . $rowI->id, ['ip_address' => '203.0.113.61'])->assertSessionHasNoErrors();
        $this->assertSame('203.0.113.61', $rowI->fresh()->ip_address);

        $a = $this->person('likha', 'Marketing');
        $b = $this->person('incepxion', 'Marketing');
        $this->assertSame(200, $this->gate($a, '203.0.113.60'));
        $this->assertSame(403, $this->gate($b, '203.0.113.60'), 'incepxion moved its row off this IP');
        $this->assertSame(200, $this->gate($a, '203.0.113.61'));
        $this->assertSame(200, $this->gate($b, '203.0.113.61'));
    }

    public function test_368e_a1_the_unique_migration_swaps_the_key_in_one_online_alter_and_reruns(): void
    {
        $m = require database_path('migrations/2026_12_12_368630_allowed_ips_unique_per_company.php');
        $p = \Illuminate\Support\Facades\DB::getTablePrefix();
        $this->assertSame("ALTER TABLE `{$p}allowed_ips` ADD COLUMN `host_key` VARCHAR(20) AS (COALESCE(`host_scope`, '')) VIRTUAL, ALGORITHM=INSTANT", $m->addHostKeySql());
        $this->assertSame("ALTER TABLE `{$p}allowed_ips` DROP INDEX `allowed_ips_ip_address_unique`, ADD UNIQUE `allowed_ips_ip_company_unique` (`ip_address`, `host_key`), ALGORITHM=INPLACE, LOCK=NONE", $m->swapUniqueSql());
        $this->assertSame([
            "ALTER TABLE `{$p}allowed_ips` DROP INDEX `allowed_ips_ip_company_unique`, ADD UNIQUE `allowed_ips_ip_address_unique` (`ip_address`), ALGORITHM=INPLACE, LOCK=NONE",
            "ALTER TABLE `{$p}allowed_ips` DROP COLUMN `host_key`, ALGORITHM=INPLACE, LOCK=NONE",
        ], $m->downSql());

        $names = fn () => collect(\Illuminate\Support\Facades\Schema::getIndexes('allowed_ips'))->pluck('name')->map(fn ($n) => strtolower($n))->all();
        $m->up(); // done already: nothing happens
        $this->assertContains('allowed_ips_ip_company_unique', $names());
        $this->assertNotContains('allowed_ips_ip_address_unique', $names());
        $m->down();
        $this->assertContains('allowed_ips_ip_address_unique', $names());
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('allowed_ips', 'host_key'));
        $this->assertSame([], $m->downSql());
        $m->up();
        $this->assertContains('allowed_ips_ip_company_unique', $names());
        $this->assertNotContains('allowed_ips_ip_address_unique', $names());
    }

    // ---- the owner's Company picker on add and edit (two or more companies) ----

    public function test_368e_a1_the_owner_picks_the_company_of_an_ip_and_others_cannot(): void
    {
        $owner = $this->signIn('likha');
        $this->get('/allowed-ips')->assertOk()->assertSee('name="company"', false)->assertSee('<option value="incepxion"', false);

        $this->post('/allowed-ips', ['ip_address' => '198.51.100.70', 'company' => 'incepxion'])->assertSessionHasNoErrors();
        $this->post('/allowed-ips', ['ip_address' => '198.51.100.71'])->assertSessionHasNoErrors(); // default: the owner's
        $this->post('/allowed-ips', ['ip_address' => '198.51.100.72', 'company' => 'nowhere'])->assertSessionHasErrors('company');
        $this->assertSame('incepxion', AllowedIp::where('ip_address', '198.51.100.70')->value('host_scope'));
        $this->assertNull(AllowedIp::where('ip_address', '198.51.100.71')->value('host_scope'));
        $this->assertFalse(AllowedIp::where('ip_address', '198.51.100.72')->exists());

        $a = $this->person('likha', 'Marketing');
        $b = $this->person('incepxion', 'Marketing');
        $this->assertSame(200, $this->gate($b, '198.51.100.70'));
        $this->assertSame(403, $this->gate($a, '198.51.100.70'));

        // Edit: the picker moves an IP; with no company sent it keeps its own.
        $this->actingAs($owner->fresh());
        $row = AllowedIp::where('ip_address', '198.51.100.70')->firstOrFail();
        $this->put('/allowed-ips/' . $row->id, ['ip_address' => '198.51.100.70', 'label' => 'Kept'])->assertSessionHasNoErrors();
        $this->assertSame('incepxion', $row->fresh()->host_scope);
        $this->put('/allowed-ips/' . $row->id, ['ip_address' => '198.51.100.70', 'company' => 'likha'])->assertSessionHasNoErrors();
        $this->assertNull($row->fresh()->host_scope);
        $this->assertSame(200, $this->gate($a, '198.51.100.70'));
        $this->assertSame(403, $this->gate($b, '198.51.100.70'));

        // Anyone else: no picker, and the company field is ignored (their own company).
        $this->signIn('incepxion');
        $this->get('/allowed-ips')->assertOk()->assertDontSee('name="company"', false);
        $this->post('/allowed-ips', ['ip_address' => '198.51.100.73', 'company' => 'likha'])->assertSessionHasNoErrors();
        $this->assertSame('incepxion', AllowedIp::where('ip_address', '198.51.100.73')->value('host_scope'));
        $own = AllowedIp::where('ip_address', '198.51.100.73')->firstOrFail();
        $this->put('/allowed-ips/' . $own->id, ['ip_address' => '198.51.100.73', 'company' => 'likha'])->assertSessionHasNoErrors();
        $this->assertSame('incepxion', $own->fresh()->host_scope);
        $this->signIn('likha', 'Data Encoder - OIC');
        $this->get('/allowed-ips')->assertOk()->assertDontSee('name="company"', false);
        $this->post('/allowed-ips', ['ip_address' => '198.51.100.74', 'company' => 'incepxion'])->assertSessionHasNoErrors();
        $this->assertNull(AllowedIp::where('ip_address', '198.51.100.74')->value('host_scope'));
    }
}
