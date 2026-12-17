<?php

namespace Tests\Feature\Owner385;

use App\Support\AccountRoles;
use Tests\Feature\SiteIdentity\SiteIdentityTestCase;

require_once __DIR__ . '/../SiteIdentity/SiteIdentityTestCase.php';

/**
 * Spec 385 E.1: the bot-facing identity endpoints (spec 379, /api/gateway/site/identity/…) serve the Owner as its own
 * role, Owner, not folded into CEO: sign-in, users/{id}, the users list, and GET roles (Owner first; offered only to an
 * Owner). The site-read API of spec 357 carries no roles.
 */
class OwnerSiteApiTest extends SiteIdentityTestCase
{
    public function test_S_385_E_1_sign_in_and_the_user_endpoints_return_owner_for_an_owner(): void
    {
        foreach (['likha', 'incepxion'] as $co) {
            $owner = $this->person($co, 'Owner', "owner.{$co}@example.test");
            $ceo = $this->person($co, 'CEO');

            $j = $this->signIn("owner.{$co}@example.test")->assertOk()->json();
            $this->assertSame('Owner', $j['user']['role']);
            $this->assertSame($co, $j['user']['company']);

            $this->assertSame('Owner', $this->api('GET', 'users/' . $owner->id, null, $owner)->assertOk()->json('user.role'));
            $this->assertSame('Owner', $this->api('GET', 'users/' . $owner->id, null, $ceo)->assertOk()->json('user.role'));
            $list = $this->api('GET', 'users', null, $ceo)->assertOk()->json('users');
            $this->assertSame('Owner', collect($list)->firstWhere('id', $owner->id)['role']);
            $this->assertSame('CEO', collect($list)->firstWhere('id', $ceo->id)['role']);
        }
    }

    public function test_S_385_E_1_get_roles_lists_owner_first_and_offers_it_only_to_an_owner(): void
    {
        $all = ['Owner', 'CEO', 'Admin', 'Marketing Manager', 'Marketing - OIC', 'Senior Marketing', 'Marketing Staff 1', 'Marketing Staff 2', 'Marketing Staff 3', 'Marketing Assistant - OIC', 'Marketing Assistant 1', 'Marketing Assistant 2', 'Marketing Assistant 3', 'Data Encoder - OIC', 'Senior Data Encoder', 'Data Encoder 2', 'Data Encoder', 'QA - OIC', 'Senior QA', 'QA'];
        foreach ([
            'Owner' => $all,
            'CEO' => array_slice($all, 1),
            'Marketing Staff 1' => [],
        ] as $role => $creatable) {
            $j = $this->api('GET', 'roles', null, $this->person('likha', $role))->assertOk()->json();
            $this->assertSame(['roles' => $all, 'creatable_by_actor' => $creatable], $j, $role);
        }
        $this->assertSame($all, AccountRoles::CONTRACT_ORDER);
    }

    public function test_S_385_E_1_an_owner_spelled_another_way_is_served_as_owner(): void
    {
        $owner = $this->person('likha', '  owner ');
        $this->assertSame('Owner', $this->api('GET', 'users/' . $owner->id, null, $owner)->assertOk()->json('user.role'));
    }
}
