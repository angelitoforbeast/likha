<?php

namespace Tests\Feature\Company\S368b\A;

use App\Services\Chatbot\ChatbotConnections;
use App\Services\Chatbot\FacebookName;
use App\Services\Chatbot\ForbeastPageSetup;
use App\Support\Company;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.3/.4: the nightly chatbot:connections-check (once per server) tests every page's tokens and
 * looks up its Facebook name as the page's own company (its gateway keys and Meta app), never as the server's default.
 */
class ChatbotConnectionsCheckCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    /** @var array<string, array<string, string>> step => page => company seen */
    private array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        $record = function (string $step) {
            return function (string $page) use ($step) {
                $this->seen[$step][$page] = Company::current();

                return match ($step) { 'botcake' => ['body' => ['status' => 'bad']], 'forbeast' => 'tok', default => null };
            };
        };
        $this->mock(ChatbotConnections::class, fn ($m) => $m->shouldReceive('testBotcake')->andReturnUsing($record('botcake')));
        $this->mock(ForbeastPageSetup::class, function ($m) use ($record) {
            $m->shouldReceive('token')->andReturnUsing(fn (string $page) => '');
            $m->shouldReceive('retest')->never();
        });
        // Spec 430: the nightly run looks the name up through nightly() (lookup() without the Meta retry).
        $this->mock(FacebookName::class, fn ($m) => $m->shouldReceive('nightly')->andReturnUsing($record('facebook')));
    }

    public function test_S_368b_3_every_page_is_checked_as_its_own_company(): void
    {
        $this->twoCompanies();

        $this->artisan('chatbot:connections-check')->assertSuccessful();

        $this->assertSame(['Shop I' => 'incepxion', 'Shop L' => 'likha'], $this->sorted('botcake'));
        $this->assertSame(['Shop I' => 'incepxion', 'Shop L' => 'likha'], $this->sorted('facebook'));
        $this->assertSame('likha', Company::current());
    }

    public function test_S_368b_4_one_company_checks_every_page_as_the_server_company(): void
    {
        $this->artisan('chatbot:connections-check')->assertSuccessful();

        $this->assertSame(['Shop I' => 'likha', 'Shop L' => 'likha'], $this->sorted('botcake'));
    }

    private function sorted(string $step): array
    {
        $s = $this->seen[$step] ?? [];
        ksort($s);

        return $s;
    }

    public function test_368c_D6_an_inactive_company_page_is_not_checked(): void
    {
        $this->twoCompanies();
        $this->deactivate();

        $this->artisan('chatbot:connections-check')->assertSuccessful();

        $this->assertSame(['Shop L' => 'likha'], $this->sorted('botcake'));
        $this->assertSame(['Shop L' => 'likha'], $this->sorted('facebook'));
        $this->assertSame(1, $this->inactiveSkips());
    }
}
