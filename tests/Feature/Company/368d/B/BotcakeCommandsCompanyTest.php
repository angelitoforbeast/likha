<?php

namespace Tests\Feature\Company\S368d\B;

require_once __DIR__ . '/../../368b/D/JntCompanyTestCase.php';

use App\Jobs\RunChatblastSetupCheck;
use App\Models\BotcakeChat;
use App\Models\BotcakePsidImportRun;
use App\Services\BotcakeAccounts;
use App\Services\BotcakeChatBlock;
use App\Services\BotcakeCustomerSync;
use App\Services\BotcakePageSetup;
use App\Services\Chatbot\ImageFlow;
use App\Services\Chatbot\PageCompany;
use App\Services\Chatbot\PageContentCheck;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

/**
 * Spec 368d slice B, item 2: the Botcake commands that walk every page with a token (sync-customers, setup-check,
 * image-flow-check, chat-setup, content-check) run each page as its company and skip (and count) a page with no company
 * or of an inactive company; the "Check all" job checks only the pressing company's pages; the accounts check runs once
 * per active company. Shop L is likha (the server's company), Shop I and Shop I2 incepxion, Shop X has no company row.
 */
class BotcakeCommandsCompanyTest extends JntCompanyTestCase
{
    /** @var array<int, array{0: string, 1: string}> [page, company] of every page the faked service ran for, in order */
    public static array $ran = [];

    private const PAGES = ['Shop L' => '1001', 'Shop I' => '2001', 'Shop I2' => '2002', 'Shop X' => '3001'];

    protected function setUp(): void
    {
        parent::setUp();
        self::$ran = [];
        $this->twoCompanies();
        $s = app(PageSettings::class);
        foreach (self::PAGES as $page => $id) {
            $s->set($page, 'botcake', 'page_id', $id);
            $s->set($page, 'botcake', 'token', 'tok-' . $id);
        }
        BotcakeChat::forgetPageMap();
        Company::flush();
    }

    public static function record(string $page): void
    {
        self::$ran[] = [$page, Company::current()];
    }

    /** One company on the server (no company rows read): today's servers. */
    private function oneCompany(): void
    {
        config(['company.rows' => false]);
        Company::flush();
        $this->assertTrue(Company::single());
    }

    private function deactivateIncepxion(): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => Company::activeKey('incepxion')], ['value' => '0']);
        Company::flush();
        BotcakeChat::forgetPageMap();
    }

    private function fakeSync(): void
    {
        $this->app->bind(BotcakeCustomerSync::class, fn ($app) => new class($app->make(PageSettings::class), $app->make(\App\Services\BotcakeCustomerMatcher::class), $app->make(\App\Support\BotcakeClock::class)) extends BotcakeCustomerSync {
            public function syncPage(string $page, bool $full = false, bool $allTime = false, int $sleepMs = 0): BotcakePsidImportRun
            {
                BotcakeCommandsCompanyTest::record($page);

                return (new BotcakePsidImportRun())->forceFill(['status' => 'done', 'last_message' => $page . ' ok', 'last_error' => null, 'stop_reason' => 'end']);
            }
        });
    }

    private function fakeSetup(): void
    {
        $this->mock(BotcakePageSetup::class, fn ($m) => $m->shouldReceive('check')->andReturnUsing(function (string $page) {
            self::record($page);

            return ['status' => 'ok', 'check' => ['status' => 'checked', 'ok' => true, 'x' => [], 'flow' => [], 'field' => []]];
        }));
    }

    // ---- botcake:sync-customers ----

    public function test_368d_b2_sync_customers_runs_each_page_as_its_company_and_skips_a_page_with_no_company(): void
    {
        $this->fakeSync();
        $this->artisan('botcake:sync-customers')->expectsOutputToContain('Skipped Shop X: the page has no company.')->assertSuccessful();

        $this->assertSame([['Shop I', 'incepxion'], ['Shop I2', 'incepxion'], ['Shop L', 'likha']], self::$ran);
        $this->assertSame(1, PageCompany::counts()[PageCompany::NO_COMPANY]);
        $this->assertSame('likha', Company::current(), 'the company is restored after each page');
    }

    public function test_368d_b2_sync_customers_skips_and_counts_the_pages_of_an_inactive_company(): void
    {
        $this->deactivateIncepxion();
        $this->fakeSync();
        $this->artisan('botcake:sync-customers --all-time')->assertSuccessful();

        // One active company: a page with no row is the server's company's again (D9 off); incepxion's pages wait (D6).
        $this->assertSame([['Shop L', 'likha'], ['Shop X', 'likha']], self::$ran);
        $this->assertSame(2, PageCompany::counts()[PageCompany::INACTIVE]);
    }

    public function test_368d_b2_one_company_sync_customers_runs_every_page_and_reads_nothing_more(): void
    {
        $this->oneCompany();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertSame(['Shop I' => 'likha', 'Shop L' => 'likha'], PageCompany::each(['Shop I', 'Shop L']));
        $this->assertSame([], DB::getQueryLog(), 'one company: no query to decide a page\'s company');
        DB::disableQueryLog();

        $this->fakeSync();
        $this->artisan('botcake:sync-customers')->assertSuccessful();
        $this->assertSame([['Shop I', 'likha'], ['Shop I2', 'likha'], ['Shop L', 'likha'], ['Shop X', 'likha']], self::$ran);
        $this->assertSame([PageCompany::NO_COMPANY => 0, PageCompany::INACTIVE => 0], PageCompany::counts());
    }

    // ---- botcake:setup-check, botcake:image-flow-check, botcake:chat-setup, chatbot:content-check ----

    public function test_368d_b2_setup_check_all_checks_each_page_as_its_company(): void
    {
        $this->fakeSetup();
        $this->artisan('botcake:setup-check --all')->assertSuccessful();

        $this->assertSame([['Shop I', 'incepxion'], ['Shop I2', 'incepxion'], ['Shop L', 'likha']], self::$ran);
        $this->assertSame(1, PageCompany::counts()[PageCompany::NO_COMPANY]);
    }

    public function test_368d_b2_image_flow_check_all_checks_each_page_as_its_company(): void
    {
        $this->mock(ImageFlow::class, fn ($m) => $m->shouldReceive('run')->andReturnUsing(function (string $page) {
            self::record($page);

            return ['status' => 'ok', 'ok' => true, 'reasons' => []];
        }));
        $this->artisan('botcake:image-flow-check --all')->expectsOutputToContain('Image flow: 3 via flow')->assertSuccessful();

        $this->assertSame([['Shop I', 'incepxion'], ['Shop I2', 'incepxion'], ['Shop L', 'likha']], self::$ran);
    }

    public function test_368d_b2_chat_setup_all_sets_up_each_page_as_its_company(): void
    {
        $this->mock(BotcakeChatBlock::class, fn ($m) => $m->shouldReceive('keyPlan')->andReturnUsing(function (string $page) {
            self::record($page);

            return 'keep';
        }));
        $this->artisan('botcake:chat-setup --all --dry-run')->expectsOutputToContain('Shop X (3001): skipped, the page has no company.')->assertSuccessful();

        $this->assertSame([['Shop I', 'incepxion'], ['Shop I2', 'incepxion'], ['Shop L', 'likha']], self::$ran);
    }

    public function test_368d_b2_content_check_checks_each_page_as_its_company(): void
    {
        $this->mock(PageContentCheck::class, fn ($m) => $m->shouldReceive('run')->andReturnUsing(function (string $page) {
            self::record($page);

            return [];
        }));
        $this->artisan('chatbot:content-check --sync')->assertSuccessful();

        $this->assertEqualsCanonicalizing([['Shop I', 'incepxion'], ['Shop I2', 'incepxion'], ['Shop L', 'likha']], self::$ran);
    }

    public function test_368d_b2_setup_delivered_checks_each_page_as_its_company(): void
    {
        $s = app(PageSettings::class);
        foreach (array_keys(self::PAGES) as $page) $s->set($page, 'botcake', \App\Services\ChatblastSetupCheck::DELIVERY_KEY, json_encode(['status' => 'pending']), false, null, true);
        $this->mock(\App\Services\ChatblastSetupCheck::class, fn ($m) => $m->shouldReceive('deliveryCheck')->andReturnUsing(function (string $page) {
            self::record($page);

            return 'delivered';
        }));
        $this->artisan('botcake:setup-delivered')->expectsOutput('Delivered check: delivered 3')->assertSuccessful();

        $this->assertEqualsCanonicalizing([['Shop I', 'incepxion'], ['Shop I2', 'incepxion'], ['Shop L', 'likha']], self::$ran);
        $this->assertSame(1, PageCompany::counts()[PageCompany::NO_COMPANY]);
    }

    // ---- "Check all" of /chatblast/page-settings (RunChatblastSetupCheck) ----

    public function test_368d_b2_check_all_checks_only_the_pressing_company_s_pages_with_its_own_progress(): void
    {
        $this->fakeSetup();
        Company::as('incepxion', function () {
            RunChatblastSetupCheck::queued(5);
            app()->call([new RunChatblastSetupCheck(5), 'handle']);
        });

        $this->assertSame([['Shop I', 'incepxion'], ['Shop I2', 'incepxion']], self::$ran);
        $this->assertSame(2, Cache::get(RunChatblastSetupCheck::PROGRESS . ':incepxion')['done']);
        $this->assertNull(Cache::get(RunChatblastSetupCheck::PROGRESS), 'the server\'s company\'s progress is untouched');
        $this->assertNull(RunChatblastSetupCheck::progress(), 'likha sees no run');
    }

    public function test_368d_b2_one_company_check_all_checks_every_page_with_today_s_progress_key(): void
    {
        $this->oneCompany();
        $this->fakeSetup();
        app()->call([new RunChatblastSetupCheck(5), 'handle']);

        $this->assertSame(4, count(self::$ran));
        $this->assertSame('chatblast:setup-check:progress', RunChatblastSetupCheck::progressKey());
        $this->assertSame(4, Cache::get('chatblast:setup-check:progress')['done']);
    }

    // ---- botcake:accounts-check ----

    public function test_368d_accounts_check_checks_each_active_company_s_saved_accounts(): void
    {
        $this->mock(BotcakeAccounts::class, fn ($m) => $m->shouldReceive('checkAll')->andReturnUsing(function () {
            self::record('-');

            return ['ok' => 1, 'failed' => 0];
        }));
        $this->artisan('botcake:accounts-check')->expectsOutput('Botcake accounts: 2 OK, 0 failed')->assertSuccessful();
        $this->assertSame([['-', 'likha'], ['-', 'incepxion']], self::$ran);

        self::$ran = [];
        $this->oneCompany();
        $this->artisan('botcake:accounts-check')->expectsOutput('Botcake accounts: 1 OK, 0 failed')->assertSuccessful();
        $this->assertSame([['-', 'likha']], self::$ran);
    }
}
