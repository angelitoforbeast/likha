<?php

namespace Tests\Feature\SiteIdentity;

use Illuminate\Support\Facades\DB;

/**
 * Spec 379 review round 4: the fixes after the code review, one group per item.
 */
class ReviewRound4Test extends SiteIdentityTestCase
{
    // ---- Item 3: a Marketing - OIC changes roles only within Marketing, Data Encoder - OIC and Data Encoder ----

    public function test_item3_a_marketing_oic_cannot_raise_anyone_to_marketing_oic_or_above(): void
    {
        $oic = $this->person('likha', 'Marketing - OIC');
        $m = $this->person('likha', 'Marketing');
        foreach (['Marketing - OIC' => 'forbidden', 'Admin' => 'forbidden', 'CEO' => 'ceo_protected'] as $role => $code) {
            $this->assertError($this->api('PATCH', "users/{$m->id}", ['role' => $role], $oic), 403, $code);
            $this->assertSame('Marketing', DB::table('employee_profiles')->where('user_id', $m->id)->value('role'));
        }
    }

    public function test_item3_a_marketing_oic_moves_people_between_its_three_target_roles(): void
    {
        $oic = $this->person('likha', 'Marketing - OIC');
        $m = $this->person('likha', 'Marketing');
        $this->api('PATCH', "users/{$m->id}", ['role' => 'Data Encoder - OIC'], $oic)->assertOk()->assertJsonPath('user.role', 'Data Encoder - OIC');
        $this->api('PATCH', "users/{$m->id}", ['role' => 'Data Encoder'], $oic)->assertOk()->assertJsonPath('user.role', 'Data Encoder');
        $this->api('PATCH', "users/{$m->id}", ['role' => 'Marketing'], $oic)->assertOk()->assertJsonPath('user.role', 'Marketing');
    }
}
