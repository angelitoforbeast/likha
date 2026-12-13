<?php

namespace Tests\Feature\Company\S378;

use App\Models\PageSetting;
use App\Services\Chatbot\FlowFields;
use App\Services\Chatbot\ForbeastPageSetup;
use App\Services\Chatbot\PageValues;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/SecondCompany.php';

/**
 * Spec 378 (the coordinator's rulings 2 and 3), on the Incepxion server with Likha as the second company:
 * - a new page Forbeast adopts with a company's secret gets that company's row (site/company), as + Page does;
 * - Forbeast's page values and flow calls (/api/gateway/pages/{id}/...) run as the page's company.
 * Shop L (1001) is Likha's, Shop I (2001) Incepxion's. The gateway connect is a fake.
 */
class AdoptAndValuesSecondCompanyTest extends ChatblastTestCase
{
    use SecondCompany;

    private const INCEPXION_SECRET = 'incepxion-env-site-secret-378-test';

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
        config(['services.gateway.url' => 'https://forbeast.example.test/api', 'services.forbeast_site.key' => 'fbs_incepxion',
            'services.forbeast_site.secret' => self::INCEPXION_SECRET, 'services.incepxionbot.url' => 'https://incepxionbot.example.test/api']);
        $this->app->instance(ForbeastPageSetup::class, new class(app(PageSettings::class)) extends ForbeastPageSetup {
            public function connect(string $page, ?int $userId = null): array
            {
                return ['status' => 'ok', 'name' => $page, 'error' => null, 'written' => []];
            }
        });
        $this->likhaOnIncepxion();
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        $this->tagPage('Shop L', 'likha');
        $this->tagPage('Shop I', 'incepxion');
    }

    private function adopt(string $host, string $pageId, string $name, string $secret)
    {
        $raw = json_encode(['name' => $name, 'token' => 'fbp_adopted_' . $pageId, 'mode' => 'transfer']);
        $ts = time();

        return $this->call('POST', 'https://' . $host . '/api/gateway/site/pages/' . $pageId . '/adopt', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_GATEWAY_TIMESTAMP' => (string) $ts, 'HTTP_X_GATEWAY_TRANSFER' => '77',
            'HTTP_X_GATEWAY_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $ts . '.' . $raw, $secret),
        ], $raw);
    }

    private function companyRow(string $page): ?string
    {
        return PageSetting::where('page_name', $page)->where('provider', Company::PROVIDER)->where('key', Company::KEY)->where('active', true)->value('value');
    }

    public function test_378_a_new_page_adopted_with_likhas_secret_is_likhas(): void
    {
        $this->adopt('likhaaitech.com', '3003', 'Shop New L', self::$likhaSecret)->assertOk();

        $this->assertSame('likha', $this->companyRow('Shop New L'));
        $this->assertSame('likha', Company::ofPage('Shop New L'), 'Likha staff see the page');
        $this->assertSame('3003', app(PageSettings::class)->get('Shop New L', 'botcake', 'page_id'));
        // A later signed call for it is Likha's.
        $this->adopt('likhaaitech.com', '3003', 'Shop New L', self::$likhaSecret)->assertOk();
        $this->assertSame(1, PageSetting::where('page_name', 'Shop New L')->where('provider', Company::PROVIDER)->count(), 'tagged once');
    }

    public function test_378_a_new_page_adopted_with_the_default_companys_secret_is_its(): void
    {
        $this->adopt('incepxion.pro', '3004', 'Shop New I', self::INCEPXION_SECRET)->assertOk();

        $this->assertSame('incepxion', $this->companyRow('Shop New I'));
    }

    public function test_378_an_existing_page_keeps_its_row_and_another_companys_name_is_refused(): void
    {
        $before = PageSetting::where('provider', Company::PROVIDER)->count();
        $this->adopt('likhaaitech.com', '1001', 'Shop L', self::$likhaSecret)->assertOk();
        $this->assertSame($before, PageSetting::where('provider', Company::PROVIDER)->count());

        // A name whose row says Incepxion (no page id yet) is never written as Likha's.
        $this->tagPage('Shop Z', 'incepxion');
        $this->adopt('likhaaitech.com', '3005', 'Shop Z', self::$likhaSecret)->assertStatus(409)->assertJson(['error' => 'name_taken']);
        $this->assertNull(app(PageSettings::class)->get('Shop Z', 'botcake', 'page_id'));
    }

    public function test_378_page_values_calls_run_as_the_pages_company(): void
    {
        $seen = [];
        $this->mock(FlowFields::class, function ($m) use (&$seen) {
            $m->shouldReceive('pageFlow')->andReturnUsing(function (string $page) use (&$seen) {
                $seen[$page] = Company::current();

                return null;
            });
        });
        $this->mock(ChatbotFields::class, fn ($m) => $m->shouldReceive('columns')->andReturn([]));
        $this->mock(PageValues::class, function ($m) {
            $m->shouldReceive('columns')->andReturn([]);
            $m->shouldReceive('read')->andReturn([]);
        });
        foreach (['Shop L' => 'hook-secret-l', 'Shop I' => 'hook-secret-i'] as $page => $secret) {
            app(PageSettings::class)->set($page, 'forbeast', 'webhook_secret', $secret, true, null, true);
        }
        $get = function (string $id, string $secret) {
            $ts = time();

            return $this->call('GET', '/api/gateway/pages/' . $id . '/values', [], [], [], [
                'HTTP_X_GATEWAY_TIMESTAMP' => (string) $ts, 'HTTP_X_GATEWAY_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $ts . '.', $secret)]);
        };

        $get('1001', 'hook-secret-l')->assertOk();
        $get('2001', 'hook-secret-i')->assertOk();
        $get('1001', 'hook-secret-i')->assertStatus(401);

        $this->assertSame(['Shop L' => 'likha', 'Shop I' => 'incepxion'], $seen);
        $this->assertSame('incepxion', Company::current(), 'the company is restored after the call');
    }

    /** Review fix 1: a shared channel name tagged to another company is no exemption; nothing of that page is written. */
    public function test_378_a_shared_channel_name_of_another_company_is_refused(): void
    {
        \App\Models\AppSetting::set(\App\Services\OrderEncode\OrderChannels::settingKey('likha'), 'tele');
        \App\Models\AppSetting::set(\App\Services\OrderEncode\OrderChannels::settingKey('incepxion'), 'tele');
        $this->tagPage('TELE Shop', 'incepxion');
        app(PageSettings::class)->set('TELE Shop', 'forbeast', 'token', 'fbp_incepxion_own', true, null, true);
        $this->assertTrue(Company::sharedChannel('TELE Shop', 'likha'));
        $rows = PageSetting::where('page_name', 'TELE Shop')->count();

        $this->adopt('likhaaitech.com', '3009', 'TELE Shop', self::$likhaSecret)->assertStatus(409)->assertJson(['error' => 'name_taken']);

        $this->assertSame($rows, PageSetting::where('page_name', 'TELE Shop')->count(), 'no row of the other company\'s page written');
        $this->assertSame('fbp_incepxion_own', app(PageSettings::class)->get('TELE Shop', 'forbeast', 'token'));
        $this->assertNull(app(PageSettings::class)->get('TELE Shop', 'botcake', 'page_id'));
    }

    /** Review fix 1 (minor): an untagged name that already has rows is refused; only a name with no rows is tagged. */
    public function test_378_an_untagged_name_with_rows_is_refused(): void
    {
        app(PageSettings::class)->set('Shop U', 'chatbot', 'active', '1', false, null, true);
        $rows = PageSetting::where('page_name', 'Shop U')->count();

        $this->adopt('likhaaitech.com', '3010', 'Shop U', self::$likhaSecret)->assertStatus(409)->assertJson(['error' => 'name_taken']);

        $this->assertSame($rows, PageSetting::where('page_name', 'Shop U')->count());
        $this->assertNull($this->companyRow('Shop U'), 'not tagged with the signer');
    }

    /** POST /import?part=values for $pageId, signed with $secret: the first step of a transfer (spec 164). */
    private function importValues(string $host, string $pageId, string $name, string $secret)
    {
        $raw = json_encode(['items' => [['key' => 'name', 'value' => $name], ['key' => 'active', 'value' => '1']]]);
        $ts = time();

        return $this->call('POST', 'https://' . $host . '/api/gateway/site/pages/' . $pageId . '/import?part=values', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_GATEWAY_TIMESTAMP' => (string) $ts, 'HTTP_X_GATEWAY_TRANSFER' => '78',
            'HTTP_X_GATEWAY_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $ts . '.' . $raw, $secret),
        ], $raw);
    }

    /** Review fix: the values import of a new page follows the adopt rule; a name of another company is 409, nothing written. */
    public function test_378_values_for_a_name_of_another_company_is_refused_and_writes_nothing(): void
    {
        $this->tagPage('Shop Z', 'incepxion');
        app(PageSettings::class)->set('Shop Z', 'chatbot', 'active', '0', false, null, true);
        $rows = PageSetting::where('page_name', 'Shop Z')->count();

        $this->importValues('likhaaitech.com', '3011', 'Shop Z', self::$likhaSecret)->assertStatus(409)->assertJson(['error' => 'name_taken']);

        $this->assertSame($rows, PageSetting::where('page_name', 'Shop Z')->count());
        $this->assertSame('0', app(PageSettings::class)->get('Shop Z', 'chatbot', 'active'));
        $this->assertNull(app(PageSettings::class)->get('Shop Z', 'botcake', 'page_id'));
    }

    /** Review fix: an untagged name that already has rows is refused by the values import too. */
    public function test_378_values_for_an_untagged_name_with_rows_is_refused(): void
    {
        app(PageSettings::class)->set('Shop U', 'chatbot', 'active', '0', false, null, true);
        $rows = PageSetting::where('page_name', 'Shop U')->count();

        $this->importValues('likhaaitech.com', '3012', 'Shop U', self::$likhaSecret)->assertStatus(409)->assertJson(['error' => 'name_taken']);

        $this->assertSame($rows, PageSetting::where('page_name', 'Shop U')->count());
        $this->assertNull($this->companyRow('Shop U'));
    }

    /** Review fix: a new page moved to Likha (values, then adopt) is Likha's from the values import on, so the adopt passes. */
    public function test_378_a_new_page_moved_to_likha_is_tagged_by_its_values_import(): void
    {
        $this->importValues('likhaaitech.com', '3013', 'Shop New V', self::$likhaSecret)->assertOk();
        $this->assertSame('likha', $this->companyRow('Shop New V'));
        $this->assertSame('3013', app(PageSettings::class)->get('Shop New V', 'botcake', 'page_id'));

        $this->adopt('likhaaitech.com', '3013', 'Shop New V', self::$likhaSecret)->assertOk();
        $this->assertSame(1, PageSetting::where('page_name', 'Shop New V')->where('provider', Company::PROVIDER)->count(), 'tagged once');
    }

    /** 378b fix 3: the name check and the tag write run under a per-name lock; a name being written elsewhere is 409. */
    public function test_378b_a_name_whose_lock_is_held_is_409_and_nothing_is_written(): void
    {
        $lock = \Illuminate\Support\Facades\Cache::lock('page-name:' . app(PageSettings::class)->pageKey('Shop New L'), 30);
        $this->assertTrue($lock->get());

        $this->adopt('likhaaitech.com', '3003', 'Shop New L', self::$likhaSecret)->assertStatus(409)->assertJson(['error' => 'name_busy']);
        $this->importValues('likhaaitech.com', '3003', 'Shop New L', self::$likhaSecret)->assertStatus(409)->assertJson(['error' => 'name_busy']);
        $this->assertSame(0, PageSetting::where('page_name', 'Shop New L')->count(), 'nothing written while another call holds the name');

        $lock->release();
        $this->importValues('likhaaitech.com', '3003', 'Shop New L', self::$likhaSecret)->assertOk();
        $this->adopt('likhaaitech.com', '3003', 'Shop New L', self::$likhaSecret)->assertOk();
        $this->assertSame('likha', $this->companyRow('Shop New L'));
        $this->assertTrue(\Illuminate\Support\Facades\Cache::lock('page-name:' . app(PageSettings::class)->pageKey('Shop New L'), 30)->get(), 'the lock is released after the call');
    }
}
