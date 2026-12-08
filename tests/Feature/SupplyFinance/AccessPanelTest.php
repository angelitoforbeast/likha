<?php

namespace Tests\Feature\SupplyFinance;

use App\Support\AccessRule;
use App\Support\NavMenu;
use Illuminate\Support\Facades\DB;

/** SA1: the CEO gives one user a level, changes it and takes it away; the link and the page-access rule follow. */
class AccessPanelTest extends SupplyFinanceTestCase
{
    public function test_ceo_grants_changes_and_removes_a_level(): void
    {
        $ceo = $this->ceo();
        $staff = $this->person('Data Encoder', 'Test Encoder');

        $this->actingAs($ceo)->post('/finance/supply/access', ['user_id' => $staff->id, 'level' => 'encode'])->assertRedirect();
        $this->assertSame('encode', DB::table('app_settings')->where('key', 'supply.access.user.' . $staff->id)->value('value'));

        $this->actingAs($ceo)->post('/finance/supply/access', ['user_id' => $staff->id, 'level' => 'full'])->assertRedirect();
        $this->assertSame('full', DB::table('app_settings')->where('key', 'supply.access.user.' . $staff->id)->value('value'));
        $this->assertSame(1, DB::table('app_settings')->where('key', 'like', 'supply.access.user.%')->count());

        $this->actingAs($ceo)->delete('/finance/supply/access/' . $staff->id)->assertRedirect();
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', 'supply.access.user.%')->count());

        $this->actingAs($staff->fresh())->get('/finance/supply')->assertNotFound();
    }

    public function test_grant_changes_are_logged_with_old_and_new_level(): void
    {
        $ceo = $this->ceo();
        $staff = $this->person('Data Encoder');

        $this->actingAs($ceo)->post('/finance/supply/access', ['user_id' => $staff->id, 'level' => 'view']);
        $this->actingAs($ceo)->post('/finance/supply/access', ['user_id' => $staff->id, 'level' => 'encode']);
        $this->actingAs($ceo)->delete('/finance/supply/access/' . $staff->id);

        $rows = $this->logRows(['entity' => 'access']);
        $this->assertSame(['access_granted', 'access_changed', 'access_removed'], $rows->pluck('action')->all());
        $this->assertSame([null, 'view', 'encode'], $rows->pluck('old_value')->all());
        $this->assertSame(['view', 'encode', null], $rows->pluck('new_value')->all());
        $this->assertSame([$staff->id, $staff->id, $staff->id], $rows->pluck('entity_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('CEO', $rows[0]->role);
    }

    public function test_invalid_level_and_unknown_user_are_refused(): void
    {
        $ceo = $this->ceo();
        $staff = $this->person('Data Encoder');

        $this->actingAs($ceo)->post('/finance/supply/access', ['user_id' => $staff->id, 'level' => 'admin'])->assertSessionHasErrors('level');
        $this->actingAs($ceo)->post('/finance/supply/access', ['user_id' => 999999, 'level' => 'view'])->assertSessionHasErrors('user_id');
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', 'supply.access.%')->count());
    }

    public function test_a_ceo_cannot_be_given_a_lower_level(): void
    {
        $ceo = $this->ceo();
        $other = $this->person('CEO', 'Test Second Owner');

        $this->actingAs($ceo)->post('/finance/supply/access', ['user_id' => $other->id, 'level' => 'view'])->assertSessionHasErrors('user_id');
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', 'supply.access.%')->count());
    }

    public function test_a_user_without_an_employee_profile_cannot_be_granted(): void
    {
        $ceo = $this->ceo();
        $staff = $this->person('Data Encoder');
        $staff->employeeProfile()->delete();

        $this->actingAs($ceo)->post('/finance/supply/access', ['user_id' => $staff->id, 'level' => 'view'])->assertSessionHasErrors('user_id');
    }

    public function test_access_panel_is_shown_to_the_ceo_only(): void
    {
        $ceo = $this->ceo();
        $staff = $this->granted('full');
        $this->person('CEO', 'Test Second Owner');

        // Spec 365 moved the panel from the index to Settings.
        $this->actingAs($ceo)->get('/finance/supply/settings')->assertOk()
            ->assertSee('data-section="access"', false)
            ->assertSee('Test Second Owner')
            ->assertSee($staff->name)
            ->assertSee('Add user');

        $this->actingAs($staff)->get('/finance/supply/settings')->assertOk()
            ->assertDontSee('data-section="access"', false);
    }

    public function test_the_nav_link_follows_the_grant(): void
    {
        $staff = $this->granted('view');
        $plain = $this->person('Data Encoder');

        $this->assertContains('supply_finance', NavMenu::links('Data Encoder', $staff->id)->pluck('key')->all());
        $this->assertNotContains('supply_finance', NavMenu::links('Data Encoder', $plain->id)->pluck('key')->all());
        $this->assertNotContains('supply_finance', NavMenu::links('Data Encoder')->pluck('key')->all());

        DB::table('app_settings')->where('key', 'supply.access.user.' . $staff->id)->delete();
        $this->assertNotContains('supply_finance', NavMenu::links('Data Encoder', $staff->id)->pluck('key')->all());
    }

    public function test_the_sidebar_shows_the_link_to_a_granted_user(): void
    {
        $staff = $this->granted('view');

        $this->actingAs($staff)->get('/finance/supply')->assertOk()->assertSee('href="/finance/supply"', false);
    }

    public function test_marketing_oic_no_longer_sees_the_link(): void
    {
        $this->assertNotContains('supply_finance', NavMenu::links('Marketing - OIC')->pluck('key')->all());
        $this->assertContains('supply_finance', NavMenu::links('CEO')->pluck('key')->all());
    }

    public function test_page_access_rule_allows_a_granted_user_and_records_nothing(): void
    {
        $staff = $this->granted('view');
        $plain = $this->person('Data Encoder');
        $rule = app(AccessRule::class);

        $this->assertSame(AccessRule::ALLOW, $rule->decideFor('Data Encoder', 'finance/supply', $staff->id));
        $this->assertSame(AccessRule::ALLOW, $rule->decideFor('Data Encoder', 'finance/supply/3', $staff->id));
        $this->assertSame(AccessRule::WOULD_BLOCK, $rule->decideFor('Data Encoder', 'finance/supply', $plain->id));
        $this->assertSame(AccessRule::WOULD_BLOCK, $rule->decide('Data Encoder', 'finance/supply'));

        $this->actingAs($staff)->get('/finance/supply')->assertOk();
        $this->assertSame(0, DB::table('access_records')->where('user_id', $staff->id)->count());
    }

    public function test_enforce_mode_lets_a_granted_user_in(): void
    {
        DB::table('app_settings')->insert(['key' => 'access.mode', 'value' => 'enforce', 'created_at' => now(), 'updated_at' => now()]);
        AccessRule::forget();

        $this->actingAs($this->granted('encode'))->get('/finance/supply')->assertOk();
    }

    public function test_a_grant_and_its_removal_reach_the_cached_page_access_rule_at_once(): void
    {
        DB::table('app_settings')->insert(['key' => 'access.mode', 'value' => 'enforce', 'created_at' => now(), 'updated_at' => now()]);
        AccessRule::forget();
        $ceo = $this->ceo();
        $staff = $this->person('Data Encoder');

        $this->actingAs($staff)->get('/finance/supply')->assertForbidden();   // warms the rule's cache without a grant

        $this->actingAs($ceo)->post('/finance/supply/access', ['user_id' => $staff->id, 'level' => 'view']);
        $this->actingAs($staff->fresh())->get('/finance/supply')->assertOk();

        $this->actingAs($ceo)->delete('/finance/supply/access/' . $staff->id);
        $this->actingAs($staff->fresh())->get('/finance/supply')->assertForbidden();
    }
}
