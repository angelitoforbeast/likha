<?php

namespace Tests\Feature\Company\S368b\A;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.3: the hand-run chatbot commands (failed-reasons, heal-send-confirmations, replies-via-backfill)
 * read and write the replies of one company: the server's default company, or the one named with --company.
 */
class ChatbotCommandsCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_22_100000_widen_source_on_botcake_psids.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_inbox_indexes.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_30_098000_add_raw_to_chatbot_replies.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
            'database/migrations/2026_11_06_100000_add_chat_index_to_chatbot_replies.php',
            'database/migrations/2026_11_09_100000_add_via_to_chatbot_replies.php',
            'database/migrations/2026_11_11_100000_add_real_send_to_chatbot_replies.php',
        ]]);
        $this->travelTo('2026-10-21 12:00:00');
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        // Shop L: 1 failed, 1 unconfirmed gateway send, 1 without via. Shop I: 2, 3 and 2.
        foreach (['1001' => [1, 1, 1], '2001' => [2, 3, 2]] as $page => [$failed, $unconfirmed, $noVia]) {
            for ($i = 0; $i < $failed; $i++) $this->reply($page, ['status' => 'failed', 'error' => 'Page token expired', 'http' => 400, 'via' => 'botcake']);
            for ($i = 0; $i < $unconfirmed; $i++) $this->reply($page, ['http' => 202, 'via' => 'forbeast', 'client_ref' => uniqid($page, true)]);
            for ($i = 0; $i < $noVia; $i++) $this->reply($page, ['via' => null, 'raw' => json_encode(['success' => true])]);
        }
    }

    private function reply(string $page, array $extra): void
    {
        DB::table('chatbot_replies')->insert($extra + ['page_id' => (int) $page, 'psid' => 7001, 'node_id' => 'n2', 'kind' => 'send', 'status' => 'sent',
            'sent_at' => '2026-10-21 11:00:00', 'content' => '[]']);
    }

    public function test_S_368b_3_failed_reasons_counts_the_company_replies(): void
    {
        $this->twoCompanies();

        $this->artisan('chatbot:failed-reasons', ['--since' => '-2 days'])->expectsOutputToContain('1 reasons, 1 failed sends')->assertSuccessful();
        $this->artisan('chatbot:failed-reasons', ['--since' => '-2 days', '--company' => 'incepxion'])->expectsOutputToContain('1 reasons, 2 failed sends')->assertSuccessful();
    }

    public function test_S_368b_3_heal_send_confirmations_reads_the_company_replies(): void
    {
        $this->twoCompanies();

        $this->artisan('chatbot:heal-send-confirmations')->expectsOutputToContain('last 24 h: 1 (forbeast 1)')->assertSuccessful();
        $this->artisan('chatbot:heal-send-confirmations', ['--company' => 'incepxion'])->expectsOutputToContain('last 24 h: 3 (forbeast 3)')->assertSuccessful();
    }

    public function test_S_368b_3_replies_via_backfill_writes_the_company_replies_only(): void
    {
        $this->twoCompanies();

        $this->artisan('chatbot:replies-via-backfill', ['--apply' => true, '--company' => 'incepxion'])->expectsOutputToContain('botcake: 2,')->assertSuccessful();
        $this->assertSame(1, DB::table('chatbot_replies')->whereNull('via')->count());
        $this->assertSame(0, DB::table('chatbot_replies')->whereNull('via')->where('page_id', 2001)->count());
    }

    public function test_S_368b_4_one_company_reads_every_page(): void
    {
        $this->artisan('chatbot:failed-reasons', ['--since' => '-2 days'])->expectsOutputToContain('1 reasons, 3 failed sends')->assertSuccessful();
        $this->artisan('chatbot:replies-via-backfill')->expectsOutputToContain('botcake: 3,')->assertSuccessful();
    }
}
