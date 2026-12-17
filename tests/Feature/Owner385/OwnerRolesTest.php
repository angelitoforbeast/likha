<?php

namespace Tests\Feature\Owner385;

use App\Support\AccountRoles;
use Tests\Feature\SiteIdentity\SiteIdentityTestCase;

require_once __DIR__ . '/../SiteIdentity/SiteIdentityTestCase.php';

/**
 * Spec 385: the one helper (AccountRoles::isCeoOrOwner) and the role rules: the Owner above the CEO, and (C.1) the
 * other roles' rules exactly as before 385 for every target that is not the Owner. The pages of the other roles are
 * held by the existing tests, which stay green.
 */
class OwnerRolesTest extends SiteIdentityTestCase
{
    private const OTHERS = ['Admin', 'Marketing - OIC', 'Marketing Staff 1', 'Data Encoder - OIC', 'Data Encoder'];

    public function test_S_385_A_2_the_helper_is_true_for_a_ceo_and_the_owner_only_in_any_spelling(): void
    {
        foreach (['CEO', 'ceo', ' Ceo ', 'Owner', 'owner', '  OWNER  '] as $role) {
            $this->assertTrue(AccountRoles::isCeoOrOwner($role), $role);
        }
        foreach ([null, '', 'CEO2', 'Co-Owner', 'Owner - OIC', ...self::OTHERS] as $role) {
            $this->assertFalse(AccountRoles::isCeoOrOwner($role), (string) $role);
        }
        $this->assertSame('CEO', AccountRoles::rowRole('owner'));
        $this->assertSame('Marketing Staff 1', AccountRoles::rowRole('Marketing Staff 1'));
        $this->assertFalse((new \App\Models\User())->isCeoOrOwner(), 'a user without a profile');
    }

    public function test_S_385_B_1_the_owner_alone_gives_the_owner_role_and_acts_on_the_owner(): void
    {
        $this->assertSame(AccountRoles::ALL, AccountRoles::creatableBy('Owner'));
        $this->assertNotContains('Owner', AccountRoles::creatableBy('CEO'));
        $this->assertNull(AccountRoles::giveRefusal('Owner', 'Owner'));
        $this->assertSame('owner_protected', AccountRoles::giveRefusal('CEO', 'Owner'));
        foreach (self::OTHERS as $actor) $this->assertSame('owner_protected', AccountRoles::giveRefusal($actor, 'Owner'), $actor);

        $this->assertNull(AccountRoles::mayActOn('Owner', 'Owner'));
        $this->assertNull(AccountRoles::mayActOn('Owner', 'CEO'));
        $this->assertSame('owner_protected', AccountRoles::mayActOn('CEO', 'Owner'));
        $this->assertSame('owner_protected', AccountRoles::mayActOn('Admin', 'Owner'));
        $this->assertSame('owner_protected', AccountRoles::mayActOn('Marketing - OIC', 'Owner'));
        $this->assertNull(AccountRoles::mayActOn('CEO', 'CEO'));
    }

    public function test_S_385_C_1_the_other_roles_keep_their_rules(): void
    {
        // Before 385, with the identity switch on (SiteIdentityTestCase): the lists and answers of AccountRoles at 76110f28.
        $creatable = [
            'CEO' => ['CEO', 'Admin', 'Marketing Manager', 'Marketing - OIC', 'Senior Marketing', 'Marketing Staff 1', 'Marketing Staff 2', 'Marketing Staff 3', 'Marketing Assistant - OIC', 'Marketing Assistant 1', 'Marketing Assistant 2', 'Marketing Assistant 3', 'Data Encoder - OIC', 'Senior Data Encoder', 'Data Encoder 2', 'Data Encoder', 'QA - OIC', 'Senior QA', 'QA'],
            'Admin' => ['Admin', 'Marketing Manager', 'Marketing - OIC', 'Senior Marketing', 'Marketing Staff 1', 'Marketing Staff 2', 'Marketing Staff 3', 'Marketing Assistant - OIC', 'Marketing Assistant 1', 'Marketing Assistant 2', 'Marketing Assistant 3', 'Data Encoder - OIC', 'Senior Data Encoder', 'Data Encoder 2', 'Data Encoder', 'QA - OIC', 'Senior QA', 'QA'],
            'Marketing - OIC' => ['Marketing - OIC', 'Senior Marketing', 'Marketing Staff 1', 'Marketing Staff 2', 'Marketing Staff 3', 'Marketing Assistant - OIC', 'Marketing Assistant 1', 'Marketing Assistant 2', 'Marketing Assistant 3', 'Data Encoder - OIC', 'Senior Data Encoder', 'Data Encoder 2', 'Data Encoder'],
            'Marketing Staff 1' => [], 'Data Encoder - OIC' => [], 'Data Encoder' => [],
        ];
        foreach ($creatable as $actor => $list) $this->assertSame($list, AccountRoles::creatableBy($actor), $actor);

        $targets = ['CEO', ...self::OTHERS];
        $before = [
            'Admin' => ['CEO' => 'ceo_protected'],
            'Marketing - OIC' => ['CEO' => 'ceo_protected', 'Admin' => 'forbidden', 'Marketing - OIC' => 'forbidden'],
            'Marketing Staff 1' => 'forbidden', 'Data Encoder - OIC' => 'forbidden', 'Data Encoder' => 'forbidden',
        ];
        foreach (self::OTHERS as $actor) {
            foreach ($targets as $target) {
                $expect = is_string($before[$actor]) ? $before[$actor] : ($before[$actor][$target] ?? null);
                $this->assertSame($expect, AccountRoles::mayActOn($actor, $target), "{$actor} on {$target}");
            }
            $this->assertFalse(AccountRoles::isCeoOrOwner($actor));
            $this->assertSame($actor, AccountRoles::rowRole($actor));
        }
        $this->assertTrue(AccountRoles::managesChart('Admin'));
        foreach (['Marketing - OIC', 'Marketing Staff 1', 'Data Encoder - OIC', 'Data Encoder'] as $r) $this->assertFalse(AccountRoles::managesChart($r), $r);
    }
}
