<?php

namespace Tests\Feature\Company;

use App\Services\Chatbot\Gateways;
use App\Support\Company;
use App\Support\CompanyConfig;
use Illuminate\Support\Facades\DB;

/**
 * S-368.F, amendment 368-1: a company's credentials and settings are its database rows (secrets encrypted). Read order:
 * the company's row, else today's env value (the server's default company only), else empty.
 */
class CompanyConfigTest extends CompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.forbeast_site.key' => 'today-key', 'services.forbeast_site.secret' => 'today-secret',
            'jnt.credentials' => ['eccompanyid' => 'EC-TODAY', 'customerid' => 'C-TODAY', 'secret' => 's', 'api_key' => 'k'],
            'jnt.queues.print' => 'jnt-print', 'services.openai.key' => 'today-openai']);
    }

    public function test_S_368_I_no_company_rows_reads_todays_config(): void
    {
        $this->assertSame('today-key', Gateways::config(Gateways::FORBEAST)['site_key']);
        $this->assertSame(config('jnt.credentials'), CompanyConfig::get('jnt.credentials'));
        $this->assertSame('jnt-print', CompanyConfig::get('jnt.queues.print', 'default'));
    }

    public function test_S_368_1_with_the_switch_off_the_default_company_reads_no_row(): void
    {
        $this->credential('likha', 'services.forbeast_site.key', 'L-row');
        config(['company.rows' => false]);
        DB::enableQueryLog();
        $this->assertSame('today-key', CompanyConfig::get('services.forbeast_site.key'));
        $this->assertSame([], DB::getQueryLog());
        config(['company.rows' => true]);
        $this->assertSame('L-row', CompanyConfig::get('services.forbeast_site.key'), 'switch on: the row comes first');
    }

    public function test_S_368_F_each_company_reads_its_own_key(): void
    {
        $this->credential('likha', 'services.forbeast_site.key', 'L-key');
        $this->credential('likha', 'jnt.credentials.eccompanyid', 'EC-L');
        $this->credential('incepxion', 'services.forbeast_site.key', 'I-key');
        $this->credential('incepxion', 'jnt.credentials.eccompanyid', 'EC-I');

        $this->assertSame('L-key', Gateways::config(Gateways::FORBEAST)['site_key']);
        $this->assertSame('I-key', Company::as('incepxion', fn () => Gateways::config(Gateways::FORBEAST)['site_key']));
        $this->assertSame('EC-I', Company::as('incepxion', fn () => CompanyConfig::get('jnt.credentials')['eccompanyid']));
        $this->assertSame('EC-L', CompanyConfig::get('jnt.credentials')['eccompanyid']);
        $this->assertSame('C-TODAY', CompanyConfig::get('jnt.credentials')['customerid'], 'no row: today\'s value for the default company');
        $this->assertSame('jnt-print', Company::as('incepxion', fn () => CompanyConfig::get('jnt.queues.print', 'default')), 'queue names are shared');
    }

    public function test_S_368_1_a_secret_row_is_encrypted_and_never_stored_plain(): void
    {
        $this->credential('incepxion', 'services.forbeast_site.secret', 'I-secret');
        $stored = (string) DB::table('app_settings')->where('key', 'company.incepxion.config.services.forbeast_site.secret')->value('value');
        $this->assertStringNotContainsString('I-secret', $stored);
        $this->assertSame('I-secret', Company::as('incepxion', fn () => Gateways::config(Gateways::FORBEAST)['site_secret']));
    }

    public function test_S_368_F_another_company_never_borrows_the_default_companys_secret(): void
    {
        $this->assertSame('', Company::as('incepxion', fn () => Gateways::config(Gateways::FORBEAST)['site_key']));
        $this->assertSame('', Company::as('incepxion', fn () => Gateways::config(Gateways::FORBEAST)['site_secret']));
        $this->assertNull(Company::as('incepxion', fn () => config('services.openai.key')), 'config() inside the company\'s work: no borrowed key');
        $this->assertSame('today-key', Gateways::config(Gateways::FORBEAST)['site_key']);
        $this->assertSame('today-openai', config('services.openai.key'), 'today\'s values come back after the work');
    }

    public function test_S_368_1_config_inside_a_companys_work_is_that_companys_value(): void
    {
        $this->credential('incepxion', 'services.openai.key', 'I-openai');
        $this->companyRow('incepxion', 'mail_from_address', 'orders@incepxion.example.test');
        $seen = Company::as('incepxion', fn () => [config('services.openai.key'), config('services.openai.order_encode_key'), config('mail.from.address')]);
        $this->assertSame(['I-openai', 'I-openai', 'orders@incepxion.example.test'], $seen, 'order_encode_key falls back to the company\'s own openai key');
        $this->assertSame('today-openai', config('services.openai.key'));
    }

    public function test_S_368_F_an_order_of_a_page_goes_out_with_its_companys_key(): void
    {
        $this->twoCompanies();
        foreach (['likha' => 'L', 'incepxion' => 'I'] as $co => $x) {
            $this->credential($co, 'services.telesms.url', "https://{$x}.test");
            $this->credential($co, 'services.telesms.order_feed_key', $x);
        }
        $seen = [];
        foreach (['Shop L', 'Shop I'] as $page) {
            Company::as(Company::ofPage($page), function () use (&$seen) {
                $seen[] = CompanyConfig::get('services.telesms.order_feed_key') . '@' . config('services.telesms.url');
            });
        }
        $this->assertSame(['L@https://L.test', 'I@https://I.test'], $seen);
    }
}
