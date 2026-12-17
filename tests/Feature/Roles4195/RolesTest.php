<?php

namespace Tests\Feature\Roles4195;

use App\Support\AccountRoles;
use App\Support\Roles;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Spec 419-5 item 2: App\Support\Roles, the one rule for "a marketing role" and "an encoding role" on the screens that
 * were opened to a fixed list. The four roles of before 419 keep exactly their access; every other role of the
 * Marketing department gets Marketing Staff 1's (the Manager and any "- OIC" role: Marketing - OIC's); every role of the
 * Marketing Assistant and Data Encoder departments gets Data Encoder's ("- OIC": Data Encoder - OIC's).
 */
class RolesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Roles::forget();
    }

    protected function tearDown(): void
    {
        Roles::forget();
        parent::tearDown();
    }

    /** @return array<string, array{0: string, 1: ?string}> role => the role of before 419 whose access it gets */
    public static function accessAs(): array
    {
        return [
            'Marketing - OIC' => ['Marketing - OIC', AccountRoles::MARKETING_OIC],
            'Marketing - OIC, en dash, no spaces' => ["marketing\u{2013}oic",AccountRoles::MARKETING_OIC],
            'Marketing Staff 1' => ['Marketing Staff 1', AccountRoles::MARKETING],
            'old spelling Marketing' => ['Marketing', AccountRoles::MARKETING],
            'spaces and case' => ['  marketing   STAFF 1 ', AccountRoles::MARKETING],
            'Data Encoder' => ['Data Encoder', AccountRoles::DATA_ENCODER],
            'Data Encoder - OIC' => ['Data Encoder - OIC', AccountRoles::DATA_ENCODER_OIC],
            'Data Encoder - OIC, em dash' => [" data encoder \u{2014} oic",AccountRoles::DATA_ENCODER_OIC],
            'Marketing Staff 2' => ['Marketing Staff 2', AccountRoles::MARKETING],
            'Marketing Staff 3' => ['Marketing Staff 3', AccountRoles::MARKETING],
            'Senior Marketing' => ['Senior Marketing', AccountRoles::MARKETING],
            'Marketing Manager' => ['Marketing Manager', AccountRoles::MARKETING_OIC],
            'Marketing Assistant 1' => ['Marketing Assistant 1', AccountRoles::DATA_ENCODER],
            'Marketing Assistant 2' => ['Marketing Assistant 2', AccountRoles::DATA_ENCODER],
            'Marketing Assistant 3' => ['marketing assistant 3', AccountRoles::DATA_ENCODER],
            'Marketing Assistant - OIC' => ['Marketing Assistant - OIC', AccountRoles::DATA_ENCODER_OIC],
            'Data Encoder 2' => ['Data Encoder 2', AccountRoles::DATA_ENCODER],
            'Senior Data Encoder' => ['Senior Data Encoder', AccountRoles::DATA_ENCODER],
            'QA' => ['QA', null],
            'Senior QA' => ['Senior QA', null],
            'QA - OIC' => ['QA - OIC', null],
            'Admin' => ['Admin', null],
            'CEO' => ['CEO', null],
            'Owner' => ['Owner', null],
            'empty' => ['', null],
            'unknown, no roles table' => ['Sales', null],
            'Encoder - OIC (old, no department)' => ['Encoder - OIC', null],
        ];
    }

    #[DataProvider('accessAs')]
    public function test_each_role_gets_the_access_of_one_role_of_before_419(string $role, ?string $expected): void
    {
        $this->assertSame($expected, Roles::accessAs($role));
        $this->assertSame(in_array($expected, [AccountRoles::MARKETING, AccountRoles::MARKETING_OIC], true), Roles::isMarketing($role));
        $this->assertSame($expected === AccountRoles::MARKETING_OIC, Roles::isMarketingOic($role));
        $this->assertSame(in_array($expected, [AccountRoles::DATA_ENCODER, AccountRoles::DATA_ENCODER_OIC], true), Roles::isEncoding($role));
        $this->assertSame($expected === AccountRoles::DATA_ENCODER_OIC, Roles::isEncodingOic($role));
        $this->assertSame($expected === AccountRoles::DATA_ENCODER, Roles::isEncodingStaff($role));
    }

    public function test_the_code_s_roles_add_no_query(): void
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        foreach ([...AccountRoles::ALL, AccountRoles::MARKETING_BEFORE_419, ' marketing - oic '] as $role) Roles::accessAs($role);
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_a_role_only_in_the_roles_table_gets_its_department_s_access_read_once(): void
    {
        Artisan::call('migrate', ['--path' => ['database/migrations/2025_07_06_021724_create_permission_tables.php'], '--force' => true]);
        (require base_path('database/migrations/2026_12_17_419400_add_department_and_rank_to_roles.php'))->up();
        $add = fn (string $name, ?string $department) => DB::table('roles')->insert(['name' => $name, 'guard_name' => 'web', 'department' => $department, 'created_at' => now(), 'updated_at' => now()]);
        $add('Growth Lead', 'Marketing');
        $add('Growth - OIC', 'marketing');
        $add('Night Encoder', 'Data Encoder');
        $add('Night Encoder - OIC', 'Marketing Assistant');
        $add('Auditor', 'QA');
        $add('Driver', null);
        // A role of the code's list keeps the code's department even when its row says otherwise.
        DB::table('roles')->where('name', 'Marketing Staff 2')->update(['department' => 'QA']);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertSame(AccountRoles::MARKETING, Roles::accessAs('Growth Lead'));
        $this->assertSame(AccountRoles::MARKETING_OIC, Roles::accessAs('growth  -  oic'));
        $this->assertSame(AccountRoles::DATA_ENCODER, Roles::accessAs('Night Encoder'));
        $this->assertSame(AccountRoles::DATA_ENCODER_OIC, Roles::accessAs('Night Encoder - OIC'));
        $this->assertNull(Roles::accessAs('Auditor'));
        $this->assertNull(Roles::accessAs('Driver'));
        $this->assertNull(Roles::accessAs('Nobody'));
        $this->assertSame(AccountRoles::MARKETING, Roles::accessAs('Marketing Staff 2'));
        $this->assertCount(1, DB::getQueryLog(), 'the roles table is read once per process');
    }
}
