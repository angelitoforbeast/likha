<?php

namespace Tests\Feature\Company\S368b\A;

use App\Models\MacroOutput;
use App\Services\Chatbot\PageContentCheck;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use App\Support\Company;
use App\Support\CompanyConfig;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.3/.4: the content check of a page (AI calls, background job or the page screen) runs as the
 * page's company, so its AI calls use that company's OpenAI key, whoever started it.
 */
class PageContentCheckCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['services.openai.key' => 'sk-likha-not-real']);
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php',
            'database/migrations/2026_11_02_106000_create_chatbot_content_answers_table.php',
        ]]);
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode(
            ['found_item' => 'NIGHT LAMP', 'same_product' => true, 'confidence' => 95, 'prices' => []])]]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]])]);
        foreach (['Shop L' => '1001', 'Shop I' => '2001'] as $page => $id) {
            $this->page($page, $id);
            app(PageSettings::class)->set($page, ChatbotFields::PROVIDER, 'main_flow', 'Our night lamp ' . $page, false, null, true);
            MacroOutput::create(['PAGE' => $page, 'ITEM_NAME' => 'NIGHT LAMP', 'COD' => '499', 'ts_date' => now('Asia/Manila')->toDateString()]);
        }
    }

    /** @return array<int, string> the bearer keys of the OpenAI calls */
    private function keys(): array
    {
        return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'api.openai.com'))
            ->map(fn ($p) => (string) ($p[0]->header('Authorization')[0] ?? ''))->values()->all();
    }

    public function test_S_368b_3_a_page_is_checked_as_its_own_company(): void
    {
        $this->twoCompanies();
        DB::table('app_settings')->updateOrInsert(['key' => CompanyConfig::rowKey('services.openai.key', 'incepxion')], ['value' => Crypt::encryptString('sk-incepxion-not-real')]);
        Company::flush();

        app(PageContentCheck::class)->run('Shop I', true);  // started as the server's default company (likha)
        app(PageContentCheck::class)->run('Shop L', true);

        $this->assertSame(['Bearer sk-incepxion-not-real', 'Bearer sk-likha-not-real'], $this->keys());
        $this->assertSame('likha', Company::current(), 'the company of the caller is back after the run');
    }

    public function test_S_368b_3_the_expected_item_reads_the_orders_of_the_company_being_checked(): void
    {
        $this->twoCompanies();
        MacroOutput::query()->where('PAGE', 'Shop I')->update(['ITEM_NAME' => 'DESK FAN']);
        $expected = app(\App\Services\Chatbot\PageExpectedItem::class); // one instance, as the check job keeps it
        DB::enableQueryLog();

        $this->assertSame('NIGHT LAMP', Company::as('likha', fn () => $expected->for('Shop L'))['item']);
        $this->assertSame('DESK FAN', Company::as('incepxion', fn () => $expected->for('Shop I'))['item']);
        $this->assertNull(Company::as('incepxion', fn () => $expected->for('Shop L')), 'another company\'s orders are not read');

        $orders = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_contains($q, 'from "macro_output"')));
        $this->assertCount(2, $orders, 'one read per company');
        // Spec 368c: page names match whatever their case and spaces; with two active companies (D9) each, the default
        // too, reads its own pages only.
        $this->assertStringContainsString("LOWER(TRIM(COALESCE(PAGE,''))) in (", $orders[0]);
        $this->assertStringContainsString("LOWER(TRIM(COALESCE(PAGE,''))) in (", $orders[1]);
    }

    public function test_S_368b_4_one_company_checks_with_todays_key(): void
    {
        app(PageContentCheck::class)->run('Shop I', true);

        $this->assertSame(['Bearer sk-likha-not-real'], $this->keys());
    }

    public function test_368c_D6_an_inactive_company_page_is_not_checked(): void
    {
        $this->twoCompanies();
        $this->deactivate();

        $this->assertSame([], app(\App\Services\Chatbot\PageContentCheck::class)->run('Shop I', true)['findings']);
        $this->assertSame([], $this->keys(), 'no AI asked');
        $this->assertSame(1, $this->inactiveSkips());
    }
}
