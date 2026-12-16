<?php

namespace Tests\Feature\Company\S368b\A;

use App\Services\Chatbot\ChatbotPageCheck;
use App\Services\Chatbot\ChatbotVars;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.1/.4: the page Check of /chatbot/pages knows the saved customer fields of the company's own
 * pages only (cached per company), and fingerprints the company's own pages when no page is given.
 */
class ChatbotPageCheckCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_11_02_106000_create_chatbot_content_answers_table.php',
        ]]);
        foreach ([1001 => 'likha_only_field', 2001 => 'incepxion_only_field'] as $page => $key) {
            DB::table('chatbot_customer_values')->insert(['page_id' => $page, 'psid' => 7001, 'key' => $key, 'value' => 'x', 'updated_at' => now()]);
        }
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
    }

    private function known(): array
    {
        $m = new \ReflectionMethod(ChatbotPageCheck::class, 'knownNames');

        return array_keys($m->invoke(app(ChatbotPageCheck::class), [], ['saved' => []]));
    }

    public function test_S_368b_1_each_company_knows_its_own_customer_fields(): void
    {
        $this->twoCompanies();
        [$l, $i] = [ChatbotVars::norm('likha_only_field'), ChatbotVars::norm('incepxion_only_field')];

        $likha = Company::as('likha', fn () => $this->known());
        $inc = Company::as('incepxion', fn () => $this->known());

        $this->assertContains($l, $likha);
        $this->assertNotContains($i, $likha);
        $this->assertContains($i, $inc);
        $this->assertNotContains($l, $inc);
        $this->assertNotNull(Cache::get('chatbot:page-check:customer-keys:incepxion'), 'cached under the company\'s key');
    }

    public function test_S_368b_1_the_fingerprints_cover_the_company_pages_only(): void
    {
        $this->twoCompanies();

        $pages = Company::as('incepxion', fn () => array_keys(app(ChatbotPageCheck::class)->prints()['pages']));

        $this->assertSame(['shop i'], $pages);
    }

    public function test_S_368b_4_one_company_reads_every_field_under_todays_key(): void
    {
        DB::enableQueryLog();
        $known = $this->known();

        $this->assertContains(ChatbotVars::norm('likha_only_field'), $known);
        $this->assertContains(ChatbotVars::norm('incepxion_only_field'), $known);
        $this->assertNotNull(Cache::get('chatbot:page-check:customer-keys'));
        // Spec 405: the read selects page_id (for its index) but filters nothing: no where clause on the table.
        $reads = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_contains($q, 'from "chatbot_customer_values"')));
        $this->assertNotEmpty($reads);
        foreach ($reads as $q) $this->assertStringNotContainsString(' where ', strtolower($q));
    }
}
