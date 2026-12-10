<?php

namespace Tests\Feature\Company;

use App\Services\Chatbot\Gateways;
use App\Support\Company;
use App\Support\CompanyConfig;

/** S-368.F: credentials per company from env lines with the company in the name; empty = today's config for the default company. */
class CompanyConfigTest extends CompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.forbeast_site.key' => 'today-key', 'services.forbeast_site.secret' => 'today-secret',
            'jnt.credentials' => ['eccompanyid' => 'EC-TODAY', 'customerid' => 'C-TODAY', 'secret' => 's', 'api_key' => 'k'],
            'jnt.queues.print' => 'jnt-print']);
    }

    public function test_S_368_I_no_company_env_lines_reads_todays_config(): void
    {
        config(['company.credentials' => ['likha' => [], 'incepxion' => []]]);
        $this->assertSame('today-key', Gateways::config(Gateways::FORBEAST)['site_key']);
        $this->assertSame(config('jnt.credentials'), CompanyConfig::get('jnt.credentials'));
        $this->assertSame('jnt-print', CompanyConfig::get('jnt.queues.print', 'default'));
    }

    public function test_S_368_F_each_company_reads_its_own_key(): void
    {
        config(['company.credentials.likha' => ['services.forbeast_site.key' => 'L-key', 'jnt.credentials.eccompanyid' => 'EC-L'],
            'company.credentials.incepxion' => ['services.forbeast_site.key' => 'I-key', 'jnt.credentials.eccompanyid' => 'EC-I', 'jnt.queues.print' => null]]);
        $this->assertSame('L-key', Gateways::config(Gateways::FORBEAST)['site_key']);
        $this->assertSame('I-key', Company::as('incepxion', fn () => Gateways::config(Gateways::FORBEAST)['site_key']));
        $this->assertSame('EC-I', Company::as('incepxion', fn () => CompanyConfig::get('jnt.credentials')['eccompanyid']));
        $this->assertSame('C-TODAY', CompanyConfig::get('jnt.credentials')['customerid'], 'an unmapped sub-key keeps today\'s value');
        $this->assertSame('jnt-print', Company::as('incepxion', fn () => CompanyConfig::get('jnt.queues.print', 'default')), 'queue names are shared');
    }

    public function test_S_368_F_another_company_never_borrows_the_default_companys_secret(): void
    {
        config(['company.credentials.incepxion' => ['services.forbeast_site.key' => null, 'services.forbeast_site.secret' => '']]);
        $this->assertSame('', Company::as('incepxion', fn () => Gateways::config(Gateways::FORBEAST)['site_key']));
        $this->assertSame('', Company::as('incepxion', fn () => Gateways::config(Gateways::FORBEAST)['site_secret']));
        $this->assertSame('today-key', Gateways::config(Gateways::FORBEAST)['site_key']);
    }

    public function test_S_368_F_an_order_of_a_page_goes_out_with_its_companys_key(): void
    {
        $this->twoCompanies();
        config(['company.credentials.likha' => ['services.telesms.url' => 'https://l.test', 'services.telesms.order_feed_key' => 'L'],
            'company.credentials.incepxion' => ['services.telesms.url' => 'https://i.test', 'services.telesms.order_feed_key' => 'I']]);
        $seen = [];
        foreach (['Shop L', 'Shop I'] as $page) {
            Company::as(Company::ofPage($page), function () use (&$seen) {
                $seen[] = CompanyConfig::get('services.telesms.order_feed_key') . '@' . CompanyConfig::get('services.telesms.url');
            });
        }
        $this->assertSame(['L@https://l.test', 'I@https://i.test'], $seen);
    }
}
