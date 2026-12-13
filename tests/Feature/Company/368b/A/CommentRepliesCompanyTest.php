<?php

namespace Tests\Feature\Company\S368b\A;

use App\Models\ChatbotCommentEvent;
use App\Services\Chatbot\CommentCheck;
use App\Services\Chatbot\CommentReplies;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A: a comment from the gateway is recorded and queued as the company of its page (S-368b.3), and the
 * comment Check names only the company's other pages (S-368b.1). S-368b.4: one company, as today.
 */
class CommentRepliesCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    private array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_11_08_100000_create_chatbot_comment_events_table.php']]);
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        Queue::fake();
        ChatbotCommentEvent::creating(function () { $this->seen[] = Company::current(); });
    }

    private function comment(string $pageId, string $page): string
    {
        return app(CommentReplies::class)->receive(['page_id' => $pageId, 'comment_id' => 'c' . $pageId, 'post_id' => $pageId . '_9', 'from_id' => '555',
            'is_reply' => false, 'is_page_author' => false], $page);
    }

    public function test_S_368b_3_a_comment_is_handled_as_its_page_company(): void
    {
        $this->twoCompanies();
        $this->assertSame('comment', $this->comment('2001', 'Shop I'));
        $this->assertSame('comment', $this->comment('1001', 'Shop L'));
        $this->assertSame(['incepxion', 'likha'], $this->seen);
        $this->assertSame('likha', Company::current());
    }

    public function test_S_368b_1_the_comment_check_names_only_the_company_pages(): void
    {
        $this->twoCompanies();
        app(PageSettings::class)->set('Shop L', 'chatbot', 'comment_reply_1', 'Salamat po sa Shop I at sa inyo');
        app(PageSettings::class)->set('Shop L', 'chatbot', 'comment_reply_2', 'Thank you po');
        $reasons = array_column(app(CommentCheck::class)->rules('Shop L'), 'reason');
        $this->assertSame([], array_values(array_filter($reasons, fn ($r) => str_contains($r, 'names another page'))));
    }

    public function test_S_368b_4_one_company_as_today(): void
    {
        $this->assertSame('comment', $this->comment('2001', 'Shop I'));
        $this->assertSame(['likha'], $this->seen);
        app(PageSettings::class)->set('Shop L', 'chatbot', 'comment_reply_1', 'Salamat po sa Shop I at sa inyo');
        app(PageSettings::class)->set('Shop L', 'chatbot', 'comment_reply_2', 'Thank you po');
        $this->assertContains('Comment Reply 1: names another page (Shop I)', array_column(app(CommentCheck::class)->rules('Shop L'), 'reason'));
    }

    public function test_368c_D6_a_comment_of_an_inactive_company_page_is_not_handled(): void
    {
        $this->twoCompanies();
        $this->deactivate();

        $this->assertSame('unknown_page', $this->comment('2001', 'Shop I'));
        $this->assertSame([], $this->seen);
        $this->assertSame(1, $this->inactiveSkips());
    }
}
