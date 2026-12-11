<?php

namespace Tests\Feature\Company\S368d\A;

require_once __DIR__ . '/../../368b/D/JntCompanyTestCase.php';

use App\Models\PageSetting;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

/**
 * Spec 368d slice A: with one company on the server nothing changes. The SQL of every screen and action slice A touches
 * (/owner/users and its password reset, /accounts, the order-encode settings save, the Page Settings first save, the
 * job company) equals the base (fixture recorded at 900d5c44, before the slice's changes), with the rows switch off and on.
 */
class OneCompanySqlTest extends JntCompanyTestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/one-company-sql.json';

    public function test_one_company_the_sql_equals_the_base(): void
    {
        $out = [];
        foreach ([false, true] as $rows) {
            config(['company.default' => 'likha', 'company.rows' => $rows]);
            if ($rows) PageSetting::create(['page_name' => 'Shop L', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'likha', 'active' => true]);
            Company::flush();
            $out[$rows ? 'rows' : 'no_rows'] = $this->measured($rows ? 'r' : 'n');
        }

        if (getenv('S368D_RECORD_FIXTURE') === '1') {
            file_put_contents(self::FIXTURE, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            $this->markTestSkipped('fixture recorded');
        }
        $this->assertSame(json_decode((string) file_get_contents(self::FIXTURE), true), $out);
    }

    /** @return array<string, array<int, string>> step => SQL */
    private function measured(string $tag): array
    {
        $other = $this->signIn('likha', 'Marketing');
        $this->signIn('likha');
        // Warm what a running server has cached (company rows, the page map).
        $this->get('/owner/users')->assertOk();

        $steps = [
            'owner_users' => fn () => $this->get('/owner/users')->assertOk(),
            'owner_password' => fn () => $this->postJson('/owner/users/' . $other->id . '/password', ['password' => 'new-pass-' . $tag])->assertOk(),
            'account' => fn () => $this->post('/accounts', ['name' => 'New ' . $tag, 'email' => 'new-' . $tag . '@example.test', 'role' => 'Marketing',
                'password' => 'secret1', 'password_confirmation' => 'secret1'])->assertRedirect(),
            'encode_settings' => fn () => $this->post('/order-encode/import-settings', ['switch' => 'on', 'cap' => 50, 'skip_pages' => 'Shop X',
                'rules' => 'improved', 'duplicate_hold' => 'on', 'spot_astra' => 'off'])->assertRedirect(),
            'page_cell_new' => fn () => $this->postJson('/chatblast/page-settings/cell', ['page_name' => 'Shop New ' . $tag, 'provider' => 'botcake',
                'key' => 'flow.shipping', 'value' => '5501'])->assertOk(),
            'page_store_new' => fn () => $this->post('/chatblast/page-settings', ['page_name' => 'Shop Store ' . $tag, 'provider' => 'botcake',
                'key' => 'flow.shipping', 'value' => '5502'])->assertRedirect(),
            'job_company' => function () {
                Company::enterJob('job-sql', 'likha');
                Company::current();
                Company::leaveJob('job-sql');
            },
        ];
        $out = [];
        foreach ($steps as $name => $fn) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $fn();
            $out[$name] = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();
        }

        return $out;
    }
}
