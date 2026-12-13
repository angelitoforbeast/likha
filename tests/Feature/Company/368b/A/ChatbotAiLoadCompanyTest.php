<?php

namespace Tests\Feature\Company\S368b\A;

use App\Services\Chatbot\ChatbotAiLoad;
use App\Support\Company;
use App\Support\CompanyConfig;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Chatblast\AiKeyPoolTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.3/.4: the AI load of Forbeast (chatbot:ai-load, and the load asked before an AI step) asks for
 * a company's own pages with that company's site key; a page's load is asked as the page's company.
 */
class ChatbotAiLoadCompanyTest extends AiKeyPoolTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-15 10:00:00');
        $this->page('Shop L', '3001');
        $this->page('Shop I', '2001');
        $this->onGateway('Shop L');
        $this->onGateway('Shop I');
        $this->forbeast = [];
    }

    private function credential(string $co, string $key, string $value): void
    {
        $stored = CompanyConfig::secret($key) ? Crypt::encryptString($value) : $value;
        DB::table('app_settings')->updateOrInsert(['key' => CompanyConfig::rowKey($key, $co)], ['value' => $stored]);
        Company::flush();
    }

    private function incepxion(): void
    {
        $this->twoCompanies();
        $this->credential('incepxion', 'services.forbeast_site.key', 'fbs_incepxion_site_key_not_real');
        $this->credential('incepxion', 'services.gateway.key', 'gw_incepxion_key_not_real');
    }

    /** @return array<int, array{0: string, 1: string}> [pages asked, bearer] of every ai-load call */
    private function loadCalls(): array
    {
        return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/v1/site/ai-load'))->map(function ($p) {
            parse_str((string) parse_url($p[0]->url(), PHP_URL_QUERY), $q);

            return [(string) ($q['pages'] ?? ''), (string) ($p[0]->header('Authorization')[0] ?? '')];
        })->values()->all();
    }

    public function test_S_368b_3_the_refresh_of_a_company_asks_its_own_pages_with_its_own_key(): void
    {
        $this->incepxion();

        Company::as('incepxion', fn () => app(ChatbotAiLoad::class)->refresh());
        Company::as('likha', fn () => app(ChatbotAiLoad::class)->refresh());

        $this->assertSame([['2001', 'Bearer fbs_incepxion_site_key_not_real'], ['3001', 'Bearer fbs_test_site_key_not_real']], $this->loadCalls());
        $this->assertSame(['forbeast' => ['2001']], Cache::get('chatbot-ai-load:pages:incepxion'));
        $this->assertSame(['forbeast' => ['3001']], Cache::get('chatbot-ai-load:pages'));
    }

    public function test_S_368b_3_a_page_load_is_asked_as_the_page_company(): void
    {
        $this->incepxion();

        $this->assertNull(app(ChatbotAiLoad::class)->stopped('Shop I', '2001'));

        $this->assertSame([['2001', 'Bearer fbs_incepxion_site_key_not_real']], $this->loadCalls(), 'asked with incepxion\'s key, its own pages only');
    }

    public function test_S_368b_4_one_company_asks_every_page_under_todays_keys(): void
    {
        app(ChatbotAiLoad::class)->refresh();

        $this->assertSame([['3001,2001', 'Bearer fbs_test_site_key_not_real']], $this->loadCalls());
        $this->assertSame(['forbeast' => ['3001', '2001']], Cache::get('chatbot-ai-load:pages'));
    }

    public function test_368c_D6_the_load_of_an_inactive_company_page_is_not_asked(): void
    {
        $this->incepxion();
        $this->deactivate();

        $this->assertNull(app(ChatbotAiLoad::class)->stopped('Shop I', '2001'));
        $this->assertSame([], $this->loadCalls());
        $this->assertSame(1, $this->inactiveSkips());
    }
}
