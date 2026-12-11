<?php

namespace Tests\Feature\Company\S368b\A;

use App\Models\BotcakeChat;
use App\Models\BotcakePsid;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.3: a chat from Botcake (/api/botcake/chat) carries no user; the work it starts (Results mark,
 * the flow run) is queued as the page's company, so its jobs use that company's settings and keys.
 */
class BotcakeChatReceiveCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    private const KEY = 'chat-key-test-368b-a';

    /** @var array<int, ?string> the company of each queued job, in order */
    private array $companies = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['botcake.io/*' => Http::response(['success' => true])]);
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        config(['services.botcake.chat_key' => self::KEY]);
        Event::listen(JobProcessing::class, fn (JobProcessing $e) => $this->companies[] = $e->job->payload()['company'] ?? null);
    }

    private function chat(string $pageId, string $psid)
    {
        return $this->postJson('/api/botcake/chat', ['page_id' => $pageId, 'psid' => $psid, 'name' => 'Ana Cruz', 'message' => 'Hello po'], ['X-Chat-Key' => self::KEY]);
    }

    public function test_S_368b_3_the_work_of_a_chat_is_queued_as_its_pages_company(): void
    {
        $this->twoCompanies();
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        foreach (['Shop L' => '7001', 'Shop I' => '7002'] as $page => $psid) {
            BotcakePsid::create(['page' => $page, 'fb_name' => 'Ana Cruz', 'psid' => $psid, 'status' => 'available', 'source' => 'api']);
        }

        $this->chat('2001', '7002')->assertOk();
        $this->assertSame(['incepxion'], array_values(array_unique($this->companies)));

        $this->companies = [];
        $this->chat('1001', '7001')->assertOk();
        $this->assertSame(['likha'], array_values(array_unique($this->companies)));
        $this->assertSame(2, BotcakeChat::count());
    }

    public function test_368c_D6_a_chat_of_an_inactive_company_page_is_stored_but_not_run(): void
    {
        $this->twoCompanies();
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        BotcakePsid::create(['page' => 'Shop I', 'fb_name' => 'Ana Cruz', 'psid' => '7002', 'status' => 'available', 'source' => 'api']);
        $this->deactivate();

        $this->chat('2001', '7002')->assertOk();

        $this->assertSame([], $this->companies, 'no work queued');
        $this->assertSame(1, BotcakeChat::count());
        $this->assertSame(1, $this->inactiveSkips());
    }
}
