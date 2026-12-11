<?php

namespace Tests\Feature\Company\S368e\E2;

require_once __DIR__ . '/../../368b/D/JntCompanyTestCase.php';

use App\Models\AppSetting;
use App\Models\User;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

/**
 * Spec 368e slice E2: two companies in one database (likha is the server's own company, incepxion the second one). The
 * owner is a CEO of likha; every other user sees only their own company's rows.
 */
abstract class SliceE2TestCase extends JntCompanyTestCase
{
    /** A user of $co with $role, not signed in. */
    protected function person(string $co, string $role = 'Marketing'): User
    {
        static $n = 0;
        $n++;
        $u = User::create(['name' => "Person {$co} {$n}", 'email' => "p{$n}.{$co}." . uniqid() . '@example.test', 'password' => 'secret-password']);
        $u->employeeProfile()->update(['role' => $role, 'name' => "Person {$co} {$n}"]);
        \Tests\Feature\Company\ActiveCompanies::activate($co);
        AppSetting::set(Company::USER_PREFIX . $u->id, $co);
        Company::flush();

        return $u->fresh();
    }

    /** A team task (tasks table) for $owner, made by $creator. */
    protected function teamTask(User $owner, ?User $creator, string $name): int
    {
        return (int) DB::table('tasks')->insertGetId(['user_id' => $owner->id, 'created_by' => $creator?->id, 'name' => $owner->name,
            'role_target' => 'Marketing', 'type' => 'manual', 'task_name' => $name, 'description' => 'x', 'status' => 'pending',
            'due_date' => now()->toDateString(), 'priority_score' => 50, 'created_at' => now(), 'updated_at' => now()]);
    }
}
