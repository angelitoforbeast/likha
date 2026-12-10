<?php

namespace Tests\Feature\Company;

use App\Models\AppSetting;
use App\Models\FeeSetting;
use App\Models\PhoneWhitelist;
use App\Services\Chatbot\ForbeastSite;
use App\Services\Chatbot\Gateways;
use App\Services\Jnt\JntPayloadBuilder;
use App\Services\OrderEncode\ForbeastOrders;
use App\Support\Company;
use App\Support\CompanyConfig;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Amendment 368-1, done when 3: two and three companies in one database. Each company gets its own keys, settings,
 * fees, lists and order reference prefix; the third company exists only as rows (no code names it).
 */
class ManyCompaniesTest extends CompanyTestCase
{
    /** The third company: rows only. */
    private const THIRD = 'acme';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_03_05_000001_create_fee_settings_table.php',
            'database/migrations/2026_03_06_000002_create_phone_whitelist_table.php',
        ]]);
        config(['services.forbeast_site.key' => 'today-key', 'order_encode.forbeast.site' => null]);
        $this->twoCompanies();
    }

    public static function setups(): array
    {
        return ['two companies' => [['likha', 'incepxion']], 'three companies' => [['likha', 'incepxion', self::THIRD]]];
    }

    /** @param array<int, string> $cos */
    private function companies(array $cos): void
    {
        if (in_array(self::THIRD, $cos, true)) {
            $this->companyRow(self::THIRD, 'name', 'Acme Store');
            $this->companyRow(self::THIRD, 'url', 'https://acme.example.test');
            $this->companyRow(self::THIRD, 'ref_prefix', 'ACME');
            $this->pageOf('Shop A', self::THIRD);
        }
        foreach ($cos as $i => $co) {
            $this->credential($co, 'services.forbeast_site.key', 'key-' . $co);
            Company::as($co, fn () => AppSetting::set('jnt_pickup_days_offset', (string) ($i + 1)));
            DB::table('fee_settings')->insert(['setting_key' => 'cod_fee_rate', 'setting_value' => ($i + 1) / 100, 'effective_date' => '2026-01-01', 'host_scope' => $co]);
            DB::table('phone_whitelist')->insert(['phone_number' => '0917000000' . $i, 'host_scope' => $co]);
        }
        Company::flush();
    }

    #[DataProvider('setups')]
    public function test_S_368_1_each_company_gets_its_own_keys_settings_fees_lists_and_ref_prefix(array $cos): void
    {
        $this->companies($cos);
        $this->assertSame($cos, array_keys(Company::companies()));

        $seen = [];
        foreach ($cos as $i => $co) {
            $seen[$co] = Company::as($co, fn () => [
                'key' => Gateways::config(Gateways::FORBEAST)['site_key'],
                'setting' => AppSetting::get('jnt_pickup_days_offset'),
                'fee' => FeeSetting::getRate('cod_fee_rate', Company::current(), '2026-12-01'),
                'list' => PhoneWhitelist::phonesFor(Company::current()),
                'ref' => strtok((string) JntPayloadBuilder::buildCreateFromMacroOutput(['id' => 7], ['sender_name' => 'Sender'])['txlogisticid'], '-'),
            ]);
            $this->assertSame([
                'key' => 'key-' . $co,
                'setting' => (string) ($i + 1),
                'fee' => ($i + 1) / 100,
                'list' => ['0917000000' . $i],
                'ref' => $co === self::THIRD ? 'ACME' : 'LIKHA',
            ], $seen[$co], $co);
        }
    }

    public function test_S_368_1_a_third_company_works_by_rows_only(): void
    {
        $this->companies(['likha', 'incepxion', self::THIRD]);
        $this->userOf(9, self::THIRD);

        $this->assertTrue(Company::valid(self::THIRD));
        $this->assertSame(self::THIRD, Company::ofPage('Shop A'));
        $this->assertSame(self::THIRD, Company::ofUser(9));
        $this->assertSame(['likha', 'incepxion', self::THIRD], Company::served());
        $this->assertSame('Acme Store', Company::name(self::THIRD));
        $this->assertSame('Acme Store', ForbeastSite::label(self::THIRD));
        $this->assertSame('acme.example.test', Company::host(self::THIRD));
        $this->assertSame(self::THIRD, Company::ofHost('acme.example.test'));
        $this->assertSame('acme-mo-12', ForbeastOrders::ref(12, 'Shop A'));
        $this->assertSame('key-' . self::THIRD, CompanyConfig::get('services.forbeast_site.key', null, self::THIRD));

        // Its own schedule entries, like any other company of the server.
        \Illuminate\Support\Facades\Schedule::swap($schedule = new Schedule());
        require base_path('routes/console.php');
        $mine = array_filter(array_map(fn ($e) => (string) $e->command, $schedule->events()), fn ($c) => str_contains($c, '--company=' . self::THIRD));
        $this->assertNotEmpty($mine);
        $this->assertSame(0, Artisan::call('company:check'));
    }

    public function test_S_368_1_a_company_without_rows_of_its_own_borrows_nothing(): void
    {
        $this->companies(['likha', 'incepxion']);
        $this->companyRow(self::THIRD, 'name', 'Acme Store');
        $this->assertSame('', Company::as(self::THIRD, fn () => Gateways::config(Gateways::FORBEAST)['site_key']));
        $this->assertSame('ACME', Company::refPrefix(self::THIRD), 'no ref_prefix row: the slug in capitals');
    }
}
