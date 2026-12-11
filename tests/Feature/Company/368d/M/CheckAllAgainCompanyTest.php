<?php

namespace Tests\Feature\Company\S368d\M;

require_once __DIR__ . '/../../368b/D/JntCompanyTestCase.php';

use App\Jobs\RunChatblastSetupCheck;
use App\Services\BotcakePageSetup;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

/**
 * Spec 368d merge (slice B, open point 3): "names changed, run again" of the /chatblast/page-settings "Check all" is
 * per company, as its progress is (slice B). A name change in one company queues one more Check all of that company's
 * pages only; the server's company keeps today's key and lock name.
 */
class CheckAllAgainCompanyTest extends JntCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $s = app(PageSettings::class);
        foreach (['Shop L' => '1001', 'Shop I' => '2001', 'Shop I2' => '2002'] as $page => $id) {
            $s->set($page, 'botcake', 'page_id', $id);
            $s->set($page, 'botcake', 'token', 'tok-' . $id);
        }
        Company::flush();
        $this->mock(BotcakePageSetup::class, fn ($m) => $m->shouldReceive('check')->andReturn(
            ['status' => 'ok', 'check' => ['status' => 'checked', 'ok' => true, 'x' => [], 'flow' => [], 'field' => []]]));
    }

    private function names(): array
    {
        return ['flow' => 'UPDATE SHIPPING STATUS 2026', 'field' => 'message', 'template' => 'post_order'];
    }

    public function test_368d_m_names_changed_during_one_company_s_run_queue_one_more_run_of_that_company_only(): void
    {
        Queue::fake();
        $incepxion = $this->signIn('incepxion');
        $this->postJson('/chatblast/page-settings/setup/check-all')->assertOk()->assertJsonPath('queued', true);
        $this->postJson('/chatblast/page-settings/setup', $this->names())->assertOk()->assertJsonPath('queued', false);
        Queue::assertPushed(RunChatblastSetupCheck::class, 1);

        $this->assertTrue((bool) Cache::get(RunChatblastSetupCheck::AGAIN . ':incepxion'), 'the flag is incepxion\'s');
        $this->assertNull(Cache::get(RunChatblastSetupCheck::AGAIN), 'the server\'s company\'s flag is untouched');

        // Likha's own Check all is not blocked by incepxion's run, and its end queues nothing more.
        $this->signIn('likha');
        $this->postJson('/chatblast/page-settings/setup/check-all')->assertOk()->assertJsonPath('queued', true);
        Queue::assertPushed(RunChatblastSetupCheck::class, 2);
        Company::as('likha', fn () => app()->call([new RunChatblastSetupCheck(1), 'handle']));
        Queue::assertPushed(RunChatblastSetupCheck::class, 2);

        // Incepxion's run ends: one more run of incepxion's pages, and the flag is spent.
        Company::as('incepxion', fn () => app()->call([new RunChatblastSetupCheck($incepxion->id), 'handle']));
        Queue::assertPushed(RunChatblastSetupCheck::class, 3);
        $this->assertNull(Cache::get(RunChatblastSetupCheck::AGAIN . ':incepxion'));
        $this->assertSame('queued', Company::as('incepxion', fn () => RunChatblastSetupCheck::progress()['status']));
    }

    public function test_368d_m_one_company_keeps_today_s_flag_key_and_lock_name(): void
    {
        config(['company.rows' => false]);
        Company::flush();
        $this->assertTrue(Company::single());

        $this->assertSame('chatblast:setup-check:again', RunChatblastSetupCheck::againKey());
        $this->assertSame('chatblast:setup-check:queue', RunChatblastSetupCheck::queueLockName());
        $this->assertSame('chatblast:setup-check:progress', RunChatblastSetupCheck::progressKey());
    }
}
