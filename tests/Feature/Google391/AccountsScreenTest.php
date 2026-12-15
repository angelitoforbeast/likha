<?php

namespace Tests\Feature\Google391;

use App\Support\Company;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/Google391TestCase.php';

/**
 * Spec 391 S-391.C: the accounts screen (/owner/users, extended): role, Gmail state, company (read-only) and the
 * person's place in the org chart; editing name, email and role, own company only.
 */
class AccountsScreenTest extends Google391TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class); // the allow-list is S-391.A.2's
    }

    public function test_C_1_the_screen_shows_role_gmail_state_company_and_org_level_and_team(): void
    {
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $lead = $this->person('likha', 'Marketing - OIC', 'lead@example.test', name: 'Lea Lead');
        $staff = $this->person('likha', 'Marketing', 'staff@example.test', name: 'Sam Staff');
        $this->person('incepxion', 'Marketing', 'ina@incepxion.test', name: 'Ina Other');
        DB::table('users')->where('id', $lead->id)->update(['google_subject' => 'lead-sub', 'google_email' => 'lea.lead@gmail.com']);
        DB::table('users')->where('id', $staff->id)->update(['google_pending_email' => 'sam.staff@gmail.com']);
        $top = $this->seat($ceo, 'Chief', $ceo);
        $team = $this->seat($ceo, 'Team Glow', $lead, $top);
        $this->chartWrite($ceo, 'PATCH', "chart/boxes/{$team}", ['level' => 'team-leader'])->assertOk();
        $this->chartWrite($ceo, 'PATCH', "chart/boxes/{$team}", ['team' => ['name' => 'Glow', 'pages' => 'all']])->assertOk();
        $seat = $this->seat($ceo, 'Glow Staff', $staff, $team);
        $this->chartWrite($ceo, 'PATCH', "chart/boxes/{$seat}", ['level' => 'staff'])->assertOk();

        $html = $this->actingAs($ceo)->get(self::LIKHA . '/owner/users')->assertOk()->getContent();
        foreach (['Lea Lead', 'Sam Staff', 'Marketing - OIC', 'data-gmail="linked"', 'le•••@gmail.com', 'data-gmail="pending"', 'sa•••@gmail.com',
            'data-company="likha"', Company::name('likha'), 'Team Leader · Team Glow', 'Marketing Staff · Team Glow',
            '/org-chart#box-' . $team, '/org-chart#box-' . $seat, 'data-edit="' . $staff->id . '"'] as $seen) {
            $this->assertStringContainsString($seen, $html);
        }
        $this->assertStringNotContainsString('Ina Other', $html);
        $this->assertStringNotContainsString('ina@incepxion.test', $html);
        $this->assertStringNotContainsString('lea.lead@gmail.com', $html);
        $this->assertStringNotContainsString('sam.staff@gmail.com', $html);
    }

    public function test_C_1_the_org_column_is_empty_while_the_chart_page_is_off(): void
    {
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $this->seat($ceo, 'Chief', $ceo);
        $this->identityOn(false);
        $html = $this->actingAs($ceo)->get(self::LIKHA . '/owner/users')->assertOk()->getContent();
        $this->assertStringNotContainsString('/org-chart', $html);
    }

    public function test_C_1_the_owner_and_a_ceo_edit_name_email_and_role_of_their_own_companys_people(): void
    {
        $owner = $this->person('likha', 'Owner', 'owner@example.test');
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $staff = $this->person('likha', 'Marketing', 'staff@example.test');

        $this->actingAs($ceo)->patchJson(self::LIKHA . "/owner/users/{$staff->id}", ['name' => 'Sam Renamed', 'email' => 'sam@example.test', 'role' => 'Marketing - OIC'])
            ->assertOk()->assertJsonPath('ok', true)->assertJsonPath('user.role', 'Marketing - OIC');
        $this->assertSame(['Sam Renamed', 'sam@example.test'], [DB::table('users')->where('id', $staff->id)->value('name'), DB::table('users')->where('id', $staff->id)->value('email')]);
        $this->assertSame('Marketing - OIC', DB::table('employee_profiles')->where('user_id', $staff->id)->value('role'));
        $this->actingAs($owner)->patchJson(self::LIKHA . "/owner/users/{$ceo->id}", ['name' => 'Boss Renamed'])->assertOk();
        $this->assertSame('Boss Renamed', DB::table('employee_profiles')->where('user_id', $ceo->id)->value('name'));

        // The identity API's rules and texts.
        $this->actingAs($ceo)->patchJson(self::LIKHA . "/owner/users/{$staff->id}", ['role' => 'Owner'])->assertStatus(403)->assertJsonPath('error', 'owner_protected');
        $this->actingAs($ceo)->patchJson(self::LIKHA . "/owner/users/{$owner->id}", ['name' => 'X'])->assertStatus(403)->assertJsonPath('error', 'owner_protected');
        $this->actingAs($ceo)->patchJson(self::LIKHA . "/owner/users/{$staff->id}", ['email' => 'BOSS@example.test'])->assertStatus(422)->assertJsonPath('error', 'email_taken');
        $this->actingAs($ceo)->patchJson(self::LIKHA . "/owner/users/{$staff->id}", ['email' => 'not an email'])->assertStatus(422)->assertJsonPath('error', 'invalid');
    }

    public function test_C_1_the_edit_offers_only_the_roles_the_viewer_may_give(): void
    {
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $staff = $this->person('likha', 'Marketing', 'staff@example.test');
        $html = $this->actingAs($ceo)->get(self::LIKHA . '/owner/users')->assertOk()->getContent();
        preg_match('/data-edit="' . $staff->id . '"\s*@click="openPerson\((.*?)\)"/s', $html, $m);
        $this->assertNotEmpty($m, 'the edit button of the staff row');
        $this->assertStringNotContainsString('Owner', html_entity_decode($m[1]));
        $this->assertStringContainsString('Data Encoder', html_entity_decode($m[1]));
    }

    public function test_C_1_another_companys_person_is_404_for_everyone_the_platform_owner_too(): void
    {
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $ina = $this->person('incepxion', 'Marketing', 'ina@incepxion.test');
        DB::table('app_settings')->insert(['key' => 'platform.owner_user_id', 'value' => (string) $ceo->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($ceo)->patchJson(self::LIKHA . "/owner/users/{$ina->id}", ['name' => 'Taken Over'])->assertNotFound();
        $this->actingAs($ceo)->postJson(self::LIKHA . "/owner/users/{$ina->id}/gmail", ['gmail' => 'ina.x@gmail.com'])->assertNotFound();
        $row = $this->row($ina);
        $this->assertSame('Marketing of incepxion', $row->name);
        $this->assertNull($row->google_pending_email);
        $this->actingAs($ceo)->patchJson(self::LIKHA . '/owner/users/999999', ['name' => 'X'])->assertNotFound();
    }

    public function test_C_1_people_who_dont_manage_accounts_cant_open_or_edit(): void
    {
        $staff = $this->person('likha', 'Marketing', 'staff@example.test');
        foreach (['Marketing - OIC', 'Marketing', 'Data Encoder'] as $role) {
            $actor = $this->person('likha', $role);
            $this->actingAs($actor)->get(self::LIKHA . '/owner/users')->assertNotFound();
            $this->actingAs($actor)->patchJson(self::LIKHA . "/owner/users/{$staff->id}", ['name' => 'X'])->assertNotFound();
            $this->actingAs($actor)->postJson(self::LIKHA . "/owner/users/{$staff->id}/gmail", ['gmail' => 'x.y@gmail.com'])->assertNotFound();
        }
        $this->assertSame('Marketing of likha', DB::table('users')->where('id', $staff->id)->value('name'));

        // An Admin (switch on) edits staff but not a CEO, and sees no edit button on the CEO's row.
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $admin = $this->person('likha', 'Admin');
        $this->actingAs($admin)->patchJson(self::LIKHA . "/owner/users/{$staff->id}", ['name' => 'By Admin'])->assertOk();
        $this->actingAs($admin)->patchJson(self::LIKHA . "/owner/users/{$ceo->id}", ['name' => 'X'])->assertStatus(403)->assertJsonPath('error', 'ceo_protected');
        $html = $this->actingAs($admin)->get(self::LIKHA . '/owner/users')->assertOk()->getContent();
        $this->assertStringContainsString('data-edit="' . $staff->id . '"', $html);
        $this->assertStringNotContainsString('data-edit="' . $ceo->id . '"', $html);
    }

    public function test_C_2_company_is_read_only_with_a_note_and_a_sent_company_is_ignored(): void
    {
        $owner = $this->person('likha', 'Owner', 'owner@example.test');
        $fresh = $this->person('likha', 'Marketing', 'fresh@example.test'); // no activity at all
        $html = $this->actingAs($owner)->get(self::LIKHA . '/owner/users')->assertOk()->getContent();
        $this->assertStringContainsString('Company is read-only: it is set when the account is made', $html);
        $this->assertDoesNotMatchRegularExpression('/name="company"|x-model="person\.company"/', $html);

        $this->actingAs($owner)->patchJson(self::LIKHA . "/owner/users/{$fresh->id}", ['company' => 'incepxion', 'company_id' => 2, 'name' => 'Fresh'])->assertOk();
        $this->assertSame('likha', DB::table('app_settings')->where('key', Company::USER_PREFIX . $fresh->id)->value('value'));
        Company::flush();
        $this->assertSame('likha', Company::ofUser($fresh->id));
    }
}
