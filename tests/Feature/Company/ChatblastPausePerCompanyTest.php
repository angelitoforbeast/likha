<?php

namespace Tests\Feature\Company;

use App\Jobs\ChatblastBuildJob;
use App\Jobs\SendChatblastMessage;
use App\Models\AppSetting;
use App\Models\BotcakeMessage;
use App\Services\Chatblast;
use App\Services\ChatblastSender;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/368b/A/TwoCompanies.php';

/**
 * Spec 368c #16: the chatblast pause, the build lock and the build slot/run keys are per company. The server's own
 * company keeps today's names (chatblast.paused, chatblast-build, chatblast-build-slot, chatblast-build-run).
 */
class ChatblastPausePerCompanyTest extends ChatblastTestCase
{
    use \Tests\Feature\Company\S368b\A\TwoCompanies;

    private function queued(string $page, string $waybill): int
    {
        return BotcakeMessage::create(['page_name' => $page, 'waybill' => $waybill, 'kind' => 'shipping', 'day' => 1, 'psid' => 'p-' . $waybill,
            'text' => 'Hi', 'status' => 'queued', 'is_test' => false, 'dedupe_key' => $waybill . '|shipping|1'])->id;
    }

    public function test_16_one_company_pauses_and_resumes_only_its_own_chatblast(): void
    {
        $this->twoCompanies();
        $l = $this->queued('Shop L', 'WL1');
        $i = $this->queued('Shop I', 'WI1');
        $sender = app(ChatblastSender::class);

        Company::as('incepxion', fn () => $sender->pause());
        $this->assertTrue(Company::as('incepxion', fn () => $sender->paused()));
        $this->assertFalse(Company::as('likha', fn () => $sender->paused()), 'the other company still sends');
        $this->assertNull(DB::table('app_settings')->where('key', 'chatblast.paused')->value('value'), 'the default company\'s row is untouched');
        $this->assertSame('1', DB::table('app_settings')->where('key', 'company.incepxion.chatblast.paused')->value('value'));

        Queue::fake();
        $this->assertSame(1, Company::as('incepxion', fn () => $sender->resume()));
        Queue::assertPushed(SendChatblastMessage::class, fn ($j) => $j->messageId === $i);
        Queue::assertNotPushed(SendChatblastMessage::class, fn ($j) => $j->messageId === $l);
        $this->assertFalse(Company::as('incepxion', fn () => $sender->paused()));
    }

    public function test_16_the_build_lock_slot_and_run_keys_are_per_company_with_todays_names_for_the_default(): void
    {
        $this->twoCompanies();
        $this->assertSame('chatblast-build', Chatblast::buildLock('likha'));
        $this->assertSame('chatblast-build:incepxion', Chatblast::buildLock('incepxion'));
        $this->assertSame('chatblast-build-slot', ChatblastBuildJob::slotKey('likha'));
        $this->assertSame('chatblast-build-run:incepxion', ChatblastBuildJob::runKey('incepxion'));

        Queue::fake();
        $this->assertNotNull(Company::as('incepxion', fn () => ChatblastBuildJob::start(null, null)));
        $this->assertNotNull(ChatblastBuildJob::start(null, null), 'the default company is not blocked by the other company\'s build');
        $this->assertNull(Company::as('incepxion', fn () => ChatblastBuildJob::start(null, null)), 'one build at a time per company');
        Queue::assertPushed(ChatblastBuildJob::class, fn ($j) => $j->company === 'incepxion');
    }

    public function test_16_one_company_keeps_todays_keys_and_sql(): void
    {
        config(['company.default' => 'likha', 'company.rows' => false]);
        Company::reset();
        $this->queued('Shop L', 'WL1');
        $sender = app(ChatblastSender::class);
        $sender->pause();
        $this->assertSame('1', DB::table('app_settings')->where('key', 'chatblast.paused')->value('value'));
        $this->assertSame('chatblast-build', Chatblast::buildLock());
        $this->assertSame('chatblast-build-slot', ChatblastBuildJob::slotKey());

        Queue::fake();
        DB::enableQueryLog();
        $this->assertSame(1, $sender->resume());
        $selects = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_starts_with($q, 'select "id" from "botcake_messages"')));
        $this->assertSame(['select "id" from "botcake_messages" where "status" = ? and "id" is not null order by "id" asc limit 500'], $selects, 'today\'s query (chunkById of status = queued)');
        $this->assertSame('0', AppSetting::get('chatblast.paused'));
    }
}
