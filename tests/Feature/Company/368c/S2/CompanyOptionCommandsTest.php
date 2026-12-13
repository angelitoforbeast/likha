<?php

namespace Tests\Feature\Company\S368c\S2;

use App\Services\BotcakePsidSheet;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Chatblast\ChatblastTestCase;
use Tests\Feature\Company\S368b\A\TwoCompanies;

require_once __DIR__ . '/../../368b/A/TwoCompanies.php';

/**
 * Spec 368c slice 2, #15: `--company` on botcake:psid-page-id-backfill, botcake:chats-normalize, page-settings:import-botcake
 * and chatbot:sequence-tick (the send-pool upkeep resumePaused / settleInFlight). Shop L (1001) is likha, the server's
 * default; Shop I (2001) is incepxion.
 */
class CompanyOptionCommandsTest extends ChatblastTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_22_100000_widen_source_on_botcake_psids.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_25_100000_create_chatbot_waits_table.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php',
        ]]);
        $this->travelTo('2026-10-21 09:00:00');
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
    }

    private function artisanRun(string $command, array $args = []): array
    {
        $code = Artisan::call($command, $args);

        return [$code, Artisan::output()];
    }

    private function psid(string $page, string $psid): void
    {
        DB::table('botcake_psids')->insert(['page' => $page, 'fb_name' => 'Customer ' . $psid, 'psid' => $psid, 'status' => 'available',
            'source' => 'api', 'page_id' => null, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function psidIds(): array
    {
        return DB::table('botcake_psids')->orderBy('psid')->pluck('page_id', 'psid')->map(fn ($v) => $v === null ? null : (string) $v)->all();
    }

    private function photoChat(string $pageId, string $page): int
    {
        return (int) DB::table('botcake_chats')->insertGetId(['page_id' => $pageId, 'page_name' => $page, 'psid' => '7001', 'name' => 'Ana',
            'message' => 'https://scontent.xx.fbcdn.net/v/t39/photo.jpg', 'payload' => '{}', 'received_at' => now()]);
    }

    private function pausedSubs(): void
    {
        $seq = DB::table('chatbot_sequences')->insertGetId(['name' => 'Drip', 'active' => true, 'exit_on_reply' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([1001, 2001] as $page) {
            DB::table('chatbot_sequence_subscriptions')->insert(['sequence_id' => $seq, 'page_id' => $page, 'psid' => 7001, 'status' => 'paused',
                'exit_reason' => 'page off', 'current_step' => 1, 'next_send_at' => '2026-10-22 09:00:00', 'enrolled_via' => 'other',
                'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function subStatuses(): array
    {
        return DB::table('chatbot_sequence_subscriptions')->orderBy('page_id')->pluck('status', 'page_id')->all();
    }

    public function test_368c_15_the_psid_backfill_fills_the_company_s_rows_only(): void
    {
        $this->twoCompanies();
        $this->psid('Shop L', 'p1');
        $this->psid('Shop I', 'p2');

        [$code] = $this->artisanRun('botcake:psid-page-id-backfill', ['--sleep' => 0]);
        $this->assertSame(0, $code);
        $this->assertSame(['p1' => '1001', 'p2' => null], $this->psidIds(), 'default: the server\'s own company');

        [$code, $out] = $this->artisanRun('botcake:psid-page-id-backfill', ['--sleep' => 0, '--company' => 'incepxion']);
        $this->assertSame(0, $code);
        $this->assertSame(['p1' => '1001', 'p2' => '2001'], $this->psidIds());
        $this->assertStringContainsString('Left without page id: 0', $out);

        [$code, $out] = $this->artisanRun('botcake:psid-page-id-backfill', ['--company' => 'nobody']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Unknown company: nobody', $out);
    }

    public function test_368c_15_the_chat_fix_counts_and_changes_the_company_s_chats_only(): void
    {
        $this->twoCompanies();
        $l = $this->photoChat('1001', 'Shop L');
        $i = $this->photoChat('2001', 'Shop I');
        $message = fn (int $id) => DB::table('botcake_chats')->where('id', $id)->value('message');

        [, $out] = $this->artisanRun('botcake:chats-normalize');
        $this->assertStringContainsString('like: 0, photo: 1, untouched: 0', $out);
        [$code] = $this->artisanRun('botcake:chats-normalize', ['--apply' => true, '--expect' => '1']);
        $this->assertSame(0, $code);
        $this->assertSame('[Photo]', $message($l));
        $this->assertStringContainsString('fbcdn.net', $message($i));

        [, $out] = $this->artisanRun('botcake:chats-normalize', ['--company' => 'incepxion']);
        $this->assertStringContainsString('like: 0, photo: 1, untouched: 0', $out);
        $this->artisanRun('botcake:chats-normalize', ['--company' => 'incepxion', '--apply' => true, '--expect' => '1']);
        $this->assertSame('[Photo]', $message($i));
    }

    public function test_368c_15_the_settings_import_writes_the_company_s_pages_only(): void
    {
        $this->twoCompanies();
        $this->mock(BotcakePsidSheet::class, fn ($m) => $m->shouldReceive('readRange')->andReturn([
            ['Shop L', '', '1001', '5601'], ['Shop I', '', '2001', '5602'],
        ]));
        $flow = fn (string $page) => (string) app(PageSettings::class)->get($page, 'botcake', 'flow.shipping');

        [$code, $out] = $this->artisanRun('page-settings:import-botcake', ['spreadsheetId' => 'sheet-1', '--apply' => true]);
        $this->assertSame(0, $code);
        $this->assertSame('5601', $flow('Shop L'));
        $this->assertSame('5501', $flow('Shop I'));
        $this->assertStringContainsString('Row 3: Shop I | not a page of company likha, skipped', $out);

        [, $out] = $this->artisanRun('page-settings:import-botcake', ['spreadsheetId' => 'sheet-1', '--apply' => true, '--company' => 'incepxion']);
        $this->assertSame('5602', $flow('Shop I'));
        $this->assertStringContainsString('Row 2: Shop L | not a page of company incepxion, skipped', $out);
    }

    public function test_368c_15_the_tick_with_a_company_resumes_and_queues_that_company_s_pages_only(): void
    {
        $this->twoCompanies();
        Queue::fake();
        $this->pausedSubs();

        [$code] = $this->artisanRun('chatbot:sequence-tick', ['--company' => 'incepxion']);
        $this->assertSame(0, $code);
        $this->assertSame([1001 => 'paused', 2001 => 'active'], $this->subStatuses());
        $this->assertSame('likha', Company::current());

        $this->artisanRun('chatbot:sequence-tick'); // the schedule: every page of every company, as before
        $this->assertSame([1001 => 'active', 2001 => 'active'], $this->subStatuses());

        $this->assertSame(1, $this->artisanRun('chatbot:sequence-tick', ['--company' => 'nobody'])[0]);
    }

    public function test_368c_15_the_upkeep_with_a_company_settles_that_company_s_tickets_only(): void
    {
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_29_100000_create_botcake_send_requests_table.php',
            'database/migrations/2026_11_15_100000_add_send_request_to_chatbot_sequence_subscriptions.php']]);
        $this->twoCompanies();
        $ticket = fn (int $page) => DB::table(\App\Services\Chatbot\BotcakeSendQueue::TABLE)->insertGetId([
            'request_id' => 'req-' . $page, 'kind' => \App\Services\Chatbot\BotcakeSendQueue::SEQUENCE, 'priority' => \App\Services\Chatbot\BotcakeSendQueue::SEQUENCE_PRIORITY,
            'customer' => $page . ':7001', 'page_id' => $page, 'page_name' => $page === 1001 ? 'Shop L' : 'Shop I', 'psid' => '7001', 'payload' => '{}',
            'context' => '{}', 'status' => 'pending', 'deadline_at' => now()->addHour(), 'created_at' => now()->subMinutes(5), 'updated_at' => now()->subMinutes(5)]);
        [$l, $i] = [$ticket(1001), $ticket(2001)];
        $status = fn (int $id) => DB::table(\App\Services\Chatbot\BotcakeSendQueue::TABLE)->where('id', $id)->value('status');

        // No sequence pool is running: its unsent tickets are cancelled, here only incepxion's.
        app(\App\Services\Chatbot\ChatbotSequences::class)->settleInFlight('incepxion');
        $this->assertSame(['pending', 'resumed'], [$status($l), $status($i)]);

        app(\App\Services\Chatbot\ChatbotSequences::class)->settleInFlight(); // the schedule's upkeep: every page, as before
        $this->assertSame('resumed', $status($l));
    }

    public function test_368c_15_one_company_the_commands_read_as_today(): void
    {
        $this->psid('Shop L', 'p1');
        $this->psid('Shop I', 'p2');
        $this->photoChat('1001', 'Shop L');
        $this->photoChat('2001', 'Shop I');
        $this->pausedSubs();
        Queue::fake();

        DB::enableQueryLog();
        $this->artisanRun('botcake:psid-page-id-backfill', ['--sleep' => 0]);
        [, $normalize] = $this->artisanRun('botcake:chats-normalize');
        $this->artisanRun('chatbot:sequence-tick');
        $sql = array_column(DB::getQueryLog(), 'query');

        $this->assertSame(['p1' => '1001', 'p2' => '2001'], $this->psidIds());
        $this->assertStringContainsString('like: 0, photo: 2, untouched: 0', $normalize);
        $this->assertSame([1001 => 'active', 2001 => 'active'], $this->subStatuses());
        $this->assertContains('select "id", "page", "created_at" from "botcake_psids" where "page_id" is null and "id" > ? order by "id" asc limit 5000', $sql);
        $this->assertContains('select count(*) as aggregate from "botcake_psids" where "page_id" is null', $sql);
        $this->assertContains('select count(*) as aggregate from "botcake_chats"', $sql);
        $this->assertContains('select distinct "page_id" from "chatbot_sequence_subscriptions" where "status" = ? and "exit_reason" = ? limit 500', $sql);
        foreach ($sql as $q) $this->assertDoesNotMatchRegularExpression('/"page(_id)?" (not )?in \(|1 = 0/', $q);
    }
}
