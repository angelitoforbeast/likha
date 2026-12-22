<?php

namespace Tests\Feature\Settings462;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/CompanySettingsTestCase.php';

/**
 * Amendment 462-1 (S8): /jnt/accounts (with its mapping and /jnt/settings), /jnt/fee-settings and /import_gsheet/settings
 * open only for the Owner, a CEO, and a role that has the page's nav link visible (NavAccess). Admin gets nothing extra.
 * Everyone else: 403 on the page and on every write, nothing saved.
 */
class ScreenAccess4621Test extends CompanySettingsTestCase
{
    /** screen => [page url, the nav link url that opens it] */
    private const SCREENS = [
        'jnt_accounts' => ['/jnt/accounts', '/jnt/accounts'],
        'jnt_fees' => ['/jnt/fee-settings', '/jnt/fee-settings'],
        'gsheet_settings' => ['/import_gsheet/settings', '/import_gsheet/settings'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2025_06_26_041626_create_gsheet_settings_table.php',
            'database/migrations/2026_04_09_000003_add_force_uppercase_to_jnt_accounts.php',
            'database/migrations/2026_04_10_000002_add_use_item_sender_mapping_to_jnt_accounts.php',
            'database/migrations/2026_04_18_000001_add_pickup_days_offset_to_jnt_accounts.php'], '--force' => true]);
        if (!\Illuminate\Support\Facades\Schema::hasColumn('gsheet_settings', 'host_scope')) {
            \Illuminate\Support\Facades\Schema::table('gsheet_settings', fn ($t) => $t->string('host_scope', 64)->nullable());
        }
        // Staff sign in from an allowed address: the role decides here, not the IP gate.
        $this->allowIp('likha', '203.0.113.77');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77']);
    }

    public static function screens(): array
    {
        return array_map(fn ($s) => [$s], array_combine(array_keys(self::SCREENS), array_keys(self::SCREENS)));
    }

    /** $role sees the nav link of $url (the row is made when missing, as the CEO's "Add to nav"). */
    private function showLink(string $url, string $role): void
    {
        $id = DB::table('nav_links')->where('route_url', $url)->value('id');
        if ($id === null) {
            $id = DB::table('nav_links')->insertGetId(['key' => 'test_' . md5($url), 'label' => 'Test link', 'route_url' => $url, 'icon' => 'fa-solid fa-link',
                'active_pattern' => ltrim($url, '/') . '*', 'sort_order' => 999, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('nav_links')->where('id', $id)->update(['is_active' => true]);
        DB::table('nav_link_role_visibility')->where('nav_link_id', $id)->where('role', $role)->delete();
        DB::table('nav_link_role_visibility')->insert(['nav_link_id' => $id, 'role' => $role, 'is_visible' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function statusOf(User $user, string $url): int
    {
        $s = $this->actingAs($user)->get(self::INCEPXION . $url)->status();
        $this->signOut();

        return $s;
    }

    #[DataProvider('screens')]
    public function test_S8_owner_and_ceo_open_the_screen(string $screen): void
    {
        [$url] = self::SCREENS[$screen];
        $this->assertSame(200, $this->statusOf($this->person('likha', 'Owner'), $url));
        $this->assertSame(200, $this->statusOf($this->person('likha', 'CEO'), $url));
    }

    #[DataProvider('screens')]
    public function test_S8_a_role_with_the_nav_link_visible_opens_the_screen(string $screen): void
    {
        [$url, $link] = self::SCREENS[$screen];
        $this->showLink($link, 'Marketing - OIC');
        $this->assertSame(200, $this->statusOf($this->person('likha', 'Marketing - OIC'), $url));
    }

    #[DataProvider('screens')]
    public function test_S8_admin_without_the_nav_link_and_other_roles_get_403(string $screen): void
    {
        [$url] = self::SCREENS[$screen];
        $this->assertSame(403, $this->statusOf($this->person('likha', 'Admin'), $url));
        foreach (['Marketing', 'Marketing - OIC', 'Data Encoder'] as $role) {
            $this->assertSame(403, $this->statusOf($this->person('likha', $role, null, 'Active', $role . uniqid()), $url), $role);
        }
    }

    public function test_S8_jnt_account_writes_by_a_role_not_allowed_are_refused_and_change_nothing(): void
    {
        $id = DB::table('jnt_accounts')->insertGetId(['label' => 'Likha Main', 'eccompanyid' => 'EC1', 'customerid' => 'CU1', 'host_scope' => 'likha',
            'created_at' => now(), 'updated_at' => now()]);
        $before = DB::table('jnt_accounts')->get()->toArray();
        $offset = DB::table('app_settings')->where('key', 'like', '%jnt_pickup_days_offset%')->get()->toArray();
        $who = $this->person('likha', 'Marketing');
        $this->actingAs($who);
        $this->post(self::INCEPXION . '/jnt/accounts', ['label' => 'New', 'eccompanyid' => 'X', 'customerid' => 'Y'])->assertForbidden();
        $this->put(self::INCEPXION . "/jnt/accounts/{$id}", ['label' => 'Changed', 'eccompanyid' => 'X', 'customerid' => 'Y'])->assertForbidden();
        $this->delete(self::INCEPXION . "/jnt/accounts/{$id}")->assertForbidden();
        $this->post(self::INCEPXION . '/jnt/settings', ['jnt_pickup_days_offset' => 5])->assertForbidden();
        $this->get(self::INCEPXION . '/jnt/accounts/mapping')->assertForbidden();
        $this->post(self::INCEPXION . '/jnt/accounts/mapping', ['mapping' => []])->assertForbidden();
        $this->assertEquals($before, DB::table('jnt_accounts')->get()->toArray());
        $this->assertEquals($offset, DB::table('app_settings')->where('key', 'like', '%jnt_pickup_days_offset%')->get()->toArray());
    }

    public function test_S8_fee_writes_by_a_role_not_allowed_are_refused_and_change_nothing(): void
    {
        $this->seedFees('likha');
        $id = DB::table('fee_settings')->where('host_scope', 'likha')->value('id');
        $before = DB::table('fee_settings')->get()->toArray();
        $this->actingAs($this->person('likha', 'Admin'));
        $this->post(self::INCEPXION . '/jnt/fee-settings', ['setting_key' => 'cod_fee_rate', 'setting_value' => 0.5, 'effective_date' => '2026-12-20'])->assertForbidden();
        $this->put(self::INCEPXION . "/jnt/fee-settings/{$id}", ['setting_key' => 'cod_fee_rate', 'setting_value' => 0.5, 'effective_date' => '2026-12-01'])->assertForbidden();
        $this->delete(self::INCEPXION . "/jnt/fee-settings/{$id}")->assertForbidden();
        $this->assertEquals($before, DB::table('fee_settings')->get()->toArray());
    }

    public function test_S8_gsheet_settings_writes_by_a_role_not_allowed_are_refused_and_change_nothing(): void
    {
        DB::table('gsheet_settings')->insert(['sheet_id' => 'sheet-before', 'range' => 'Sheet1!A2:Z', 'host_scope' => 'likha', 'created_at' => now(), 'updated_at' => now()]);
        $before = DB::table('gsheet_settings')->get()->toArray();
        $this->actingAs($this->person('likha', 'Data Encoder'));
        $this->post(self::INCEPXION . '/import_gsheet/settings', ['sheet_id' => 'sheet-after', 'range' => 'A1:B2'])->assertForbidden();
        $this->assertEquals($before, DB::table('gsheet_settings')->get()->toArray());
    }

    public function test_S8_an_allowed_role_still_saves(): void
    {
        $this->showLink('/jnt/fee-settings', 'Marketing - OIC');
        $this->actingAs($this->person('likha', 'Marketing - OIC'));
        $this->post(self::INCEPXION . '/jnt/fee-settings', ['setting_key' => 'cod_fee_rate', 'setting_value' => 0.03, 'effective_date' => '2026-12-20'])->assertRedirect();
        $this->assertSame(1, DB::table('fee_settings')->where('host_scope', 'likha')->where('setting_key', 'cod_fee_rate')->count());
        $this->signOut();

        $this->actingAs($this->person('likha', 'CEO'));
        $this->post(self::INCEPXION . '/import_gsheet/settings', ['sheet_id' => 'sheet-ceo', 'range' => 'A1:B2'])->assertRedirect('/import_gsheet');
        $this->assertSame('sheet-ceo', DB::table('gsheet_settings')->where('host_scope', 'likha')->value('sheet_id'));
    }
}
