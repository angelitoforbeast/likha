<?php

namespace Tests\Feature\Company\S368b\A;

use App\Services\Chatbot\AdGroups;
use App\Services\MetaAds\Connections;
use App\Support\Company;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.3/.4: an ad group lookup in Meta (a customer's ad not known yet) picks the Meta Ads connection
 * as the page's company (its connections and Meta app), whoever runs the reply.
 */
class AdGroupsCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    private array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(Connections::class, fn ($m) => $m->shouldReceive('all')->andReturnUsing(function () {
            $this->seen[] = Company::current();

            return [];
        }));
    }

    private function metaToken(string $page): array
    {
        $m = new \ReflectionMethod(AdGroups::class, 'metaToken');

        return $m->invoke(app(AdGroups::class), $page);
    }

    public function test_S_368b_3_the_meta_token_is_chosen_as_the_page_company(): void
    {
        $this->twoCompanies();

        $this->assertSame([null, false], $this->metaToken('Shop I'));
        $this->assertSame([null, false], $this->metaToken('Shop L'));

        $this->assertSame(['incepxion', 'likha'], $this->seen);
        $this->assertSame('likha', Company::current());
    }

    public function test_S_368b_4_one_company_reads_as_the_server_company(): void
    {
        $this->metaToken('Shop I');

        $this->assertSame(['likha'], $this->seen);
    }

    public function test_368c_D6_no_meta_token_for_an_inactive_company_page(): void
    {
        $this->twoCompanies();
        $this->deactivate();

        $this->assertSame([null, false], $this->metaToken('Shop I'));
        $this->assertSame([], $this->seen);
        $this->assertSame(1, $this->inactiveSkips());
    }
}
