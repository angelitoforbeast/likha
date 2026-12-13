<?php

namespace Tests\Feature\Company\S378;

use App\Models\PageSetting;
use App\Services\Chatbot\ForbeastPageSetup;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

/**
 * Spec 378, one company on the server (today): adopting a new page writes exactly today's rows (no company row) and runs
 * the same queries as before (no company row is read or written).
 */
class AdoptOneCompanyTest extends ChatblastTestCase
{
    private const SECRET = 'site-secret-one-company-378-test';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php',
            'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
        ]]);
        config(['services.gateway.url' => 'https://forbeast.example.test/api', 'services.forbeast_site.key' => 'fbs_test', 'services.forbeast_site.secret' => self::SECRET]);
        $this->app->instance(ForbeastPageSetup::class, new class(app(PageSettings::class)) extends ForbeastPageSetup {
            public function connect(string $page, ?int $userId = null): array
            {
                return ['status' => 'ok', 'name' => $page, 'error' => null, 'written' => []];
            }
        });
    }

    public function test_378_one_company_adopt_writes_no_company_row_and_reads_none(): void
    {
        $this->assertFalse(Company::several());
        $raw = json_encode(['name' => 'Page Tres', 'token' => 'fbp_tres', 'mode' => 'transfer']);
        $ts = time();
        DB::enableQueryLog();

        $this->call('POST', '/api/gateway/site/pages/2002/adopt', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_GATEWAY_TIMESTAMP' => (string) $ts,
            'HTTP_X_GATEWAY_TRANSFER' => '77', 'HTTP_X_GATEWAY_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $ts . '.' . $raw, self::SECRET)], $raw)->assertOk();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNotEmpty($log);
        foreach ($log as $q) $this->assertNotContains(Company::PROVIDER, $q['bindings'], 'no company row read or written: ' . $q['query']);
        foreach ($log as $q) $this->assertStringNotContainsString('company.', $q['query']);
        $this->assertSame(0, PageSetting::where('provider', Company::PROVIDER)->count());
        $this->assertSame('2002', app(PageSettings::class)->get('Page Tres', 'botcake', 'page_id'));
    }

    public function test_378_one_company_values_import_of_a_new_page_writes_no_company_row_and_reads_none(): void
    {
        $raw = json_encode(['items' => [['key' => 'name', 'value' => 'Page Cuatro'], ['key' => 'active', 'value' => '1']]]);
        $ts = time();
        DB::enableQueryLog();

        $this->call('POST', '/api/gateway/site/pages/2004/import?part=values', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_GATEWAY_TIMESTAMP' => (string) $ts,
            'HTTP_X_GATEWAY_TRANSFER' => '78', 'HTTP_X_GATEWAY_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $ts . '.' . $raw, self::SECRET)], $raw)->assertOk();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNotEmpty($log);
        foreach ($log as $q) $this->assertNotContains(Company::PROVIDER, $q['bindings'], 'no company row read or written: ' . $q['query']);
        foreach ($log as $q) $this->assertStringNotContainsString('company.', $q['query']);
        $this->assertSame(0, PageSetting::where('provider', Company::PROVIDER)->count());
        $this->assertSame('2004', app(PageSettings::class)->get('Page Cuatro', 'botcake', 'page_id'));
    }

    /** 378b fix 3: one company takes no name lock; the adopt runs as today even while the lock key is held. */
    public function test_378b_one_company_takes_no_name_lock(): void
    {
        $this->assertTrue(\Illuminate\Support\Facades\Cache::lock('page-name:' . app(PageSettings::class)->pageKey('Page Cinco'), 30)->get());
        $raw = json_encode(['name' => 'Page Cinco', 'token' => 'fbp_cinco', 'mode' => 'transfer']);
        $ts = time();

        $this->call('POST', '/api/gateway/site/pages/2005/adopt', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_GATEWAY_TIMESTAMP' => (string) $ts,
            'HTTP_X_GATEWAY_TRANSFER' => '77', 'HTTP_X_GATEWAY_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $ts . '.' . $raw, self::SECRET)], $raw)->assertOk();
        $this->assertSame('2005', app(PageSettings::class)->get('Page Cinco', 'botcake', 'page_id'));
    }
}
