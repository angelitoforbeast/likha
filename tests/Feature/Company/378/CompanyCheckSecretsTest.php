<?php

namespace Tests\Feature\Company\S378;

use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/SecondCompany.php';

/**
 * Spec 378 (review minor): company:check fails when two active companies share a site secret, on any gateway: a signed
 * call could then not tell the companies apart (GatewaySiteController and SiteReadGuard refuse a secret that matches two).
 */
class CompanyCheckSecretsTest extends ChatblastTestCase
{
    use SecondCompany;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.gateway.url' => 'https://gw.example.test/api', 'services.incepxionbot.url' => 'https://ixb.example.test/api',
            'services.forbeast_site.key' => 'fbs_incepxion', 'services.forbeast_site.secret' => 'incepxion-own-secret-378-check',
            'services.incepxionbot.site_key' => 'ibs_incepxion', 'services.incepxionbot.site_secret' => 'incepxion-own-ixb-secret-378-check']);
        $this->likhaOnIncepxion();
    }

    public function test_378_company_check_passes_when_every_company_has_its_own_site_secrets(): void
    {
        $this->artisan('company:check')->doesntExpectOutputToContain('share a site secret')->assertExitCode(0);
    }

    public function test_378_company_check_fails_when_two_companies_share_a_site_secret(): void
    {
        config(['services.incepxionbot.site_secret' => self::$likhaSecret]); // Incepxion's incepxionbot = Likha's forbeast

        $this->artisan('company:check')
            ->expectsOutput('Two active companies share a site secret: incepxion (incepxionbot) and likha (forbeast). Each company needs its own.')
            ->assertExitCode(1);
    }
}
