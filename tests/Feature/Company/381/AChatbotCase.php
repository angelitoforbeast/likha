<?php

namespace Tests\Feature\Company\S381;

use App\Models\BotcakeChat;
use App\Models\ChatbotFlow;
use App\Models\PageSetting;
use App\Services\Chatbot\FlowGraph;
use App\Support\Company;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 (chatbot screens): every migration on sqlite, two companies. Shop L (Botcake id 1001) is likha, Shop I (2001)
 * incepxion. The chatbot flow library is shared; everything a page holds stays with its company.
 */
abstract class AChatbotCase extends JntCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /** Two companies with a Botcake page id each. */
    protected function chatbotPages(bool $two = true): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->setting('Shop L', 'botcake', 'page_id', '1001');
        if ($two) {
            $this->pageOf('Shop I', 'incepxion');
            $this->setting('Shop I', 'botcake', 'page_id', '2001');
        }
        Company::flush();
        BotcakeChat::forgetPageMap();
    }

    protected function setting(string $page, string $provider, string $key, string $value): PageSetting
    {
        $s = PageSetting::create(['page_name' => $page, 'provider' => $provider, 'key' => $key, 'value' => $value, 'active' => true]);
        BotcakeChat::forgetPageMap();

        return $s;
    }

    protected function flow(string $name = 'Shared flow'): ChatbotFlow
    {
        return ChatbotFlow::create(['name' => $name, 'graph' => FlowGraph::blank()]);
    }

    /** The flow on $page (chatbot.flow and chatbot.flow_id, as ChatbotPage::link writes them). */
    protected function useFlow(string $page, ChatbotFlow $flow): void
    {
        $this->setting($page, 'chatbot', 'flow', $flow->name);
        $this->setting($page, 'chatbot', 'flow_id', (string) $flow->id);
    }

    protected function chat(string $pageId, string $pageName, string $psid, string $name, array $attrs = []): int
    {
        return (int) DB::table('botcake_chats')->insertGetId(array_merge(['page_id' => $pageId, 'page_name' => $pageName, 'psid' => $psid,
            'name' => $name, 'message' => 'hi', 'received_at' => now()->subMinutes(5)], $attrs));
    }

    /** Saves a red run's output for the result. */
    protected static function redDir(): string
    {
        return 'C:/Users/Forbeast/AppData/Local/Temp/claude/2e760ef270dbe960/2fb52c53-4be0-43eb-aa8a-499578a21e95/scratchpad/381-red';
    }
}
