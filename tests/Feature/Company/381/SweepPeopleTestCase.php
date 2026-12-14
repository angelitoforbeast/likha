<?php

namespace Tests\Feature\Company\S381;

use App\Models\AppSetting;
use App\Models\User;
use App\Support\Company;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 (L23–L28): two companies in one database (Shop L likha, Shop I / Shop I2 incepxion), each with its own staff.
 * Staff Lina is a likha user, Staff Ivo an incepxion user; each has a role only they hold.
 */
abstract class SweepPeopleTestCase extends JntCompanyTestCase
{
    protected User $lina;

    protected User $ivo;

    protected function twoCompaniesWithStaff(): void
    {
        $this->twoCompanies();
        $this->lina = $this->staff('Staff Lina', 'likha', 'Role Lina');
        $this->ivo = $this->staff('Staff Ivo', 'incepxion', 'Role Ivo');
    }

    protected function staff(string $name, string $co, string $role): User
    {
        $user = User::create(['name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)) . '@example.test', 'password' => 'secret-password']);
        $user->employeeProfile()->update(['role' => $role, 'name' => $name]);
        AppSetting::set(Company::USER_PREFIX . $user->id, $co);
        Company::flush();

        return $user->fresh();
    }

    /** @return array{0: string, 1: string} [own staff name, other company's staff name] for a viewer of $co */
    protected function names(string $co): array
    {
        return $co === 'likha' ? ['Staff Lina', 'Staff Ivo'] : ['Staff Ivo', 'Staff Lina'];
    }
}
