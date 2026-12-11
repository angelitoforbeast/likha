<?php

namespace Tests\Feature\Company\S368c\S2;

use App\Services\Chatbot\ResponseSpeed;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/../../368b/A/TwoCompanies.php';

/**
 * Spec 368c (368b review): the /chatbot/speed warm of every company on the server shares one run time. Each company always
 * builds its today and due yesterday; the rest is left `pending` once the time is used, and the company cut short goes
 * first next run. One company: no limit, no pending list, no turn key.
 */
class ResponseSpeedWarmLimitTest extends ChatblastTestCase
{
    use \Tests\Feature\Company\S368b\A\TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php',
            'database/migrations/2026_10_28_100000_create_chatbot_ai_requests_table.php',
            'database/migrations/2026_10_30_098000_add_raw_to_chatbot_replies.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
            'database/migrations/2026_11_06_100000_add_chat_index_to_chatbot_replies.php',
            'database/migrations/2026_11_09_100000_add_via_to_chatbot_replies.php',
            'database/migrations/2026_11_11_100000_add_real_send_to_chatbot_replies.php',
        ]]);
        $this->travelTo('2026-10-21 12:30:00');
        foreach (['Shop L' => '1001', 'Shop I' => '2001'] as $name => $id) {
            $this->page($name, $id);
            DB::table('page_settings')->insert(['page_name' => $name, 'provider' => 'chatbot', 'key' => 'flow_id', 'value' => '1', 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00']);
        }
        Cache::flush();
    }

    public function test_a_used_up_run_time_leaves_the_rest_pending_and_moves_the_turn(): void
    {
        $this->twoCompanies();

        $r = app(ResponseSpeed::class)->warmDefault(0.0);

        $this->assertContains('2026-10-21', $r['warmed'], 'today is always built');
        $this->assertContains('incepxion 2026-10-21', $r['warmed']);
        $this->assertContains('2026-10-20', $r['warmed'], 'the due yesterday is always built');
        $this->assertContains('incepxion 2026-10-20', $r['warmed']);
        $this->assertContains('wanted days', $r['pending']);
        $this->assertContains('incepxion wanted days', $r['pending']);
        $this->assertContains('2026-10-21 sequences', $r['pending']);
        $this->assertNotContains('2026-10-19', $r['warmed'], 'the reference day waits for a later run');
        $this->assertSame('incepxion', Cache::get(ResponseSpeed::WARM_TURN_KEY), 'the other company goes first next run');
        $this->assertSame('likha', Company::current());

        app(ResponseSpeed::class)->warmDefault(0.0);
        $this->assertSame('likha', Cache::get(ResponseSpeed::WARM_TURN_KEY), 'and back');

        $r = app(ResponseSpeed::class)->warmDefault(600.0);
        $this->assertSame([], $r['pending'] ?? [], 'enough time: everything built');
        $this->assertContains('2026-10-19', $r['warmed']);
        $this->assertContains('incepxion 2026-10-19', $r['warmed']);
        $this->assertFalse(Cache::has(ResponseSpeed::WARM_TURN_KEY), 'nobody cut: the plain order again');
    }

    public function test_one_company_has_no_limit_no_pending_and_no_turn_key(): void
    {
        $r = app(ResponseSpeed::class)->warmDefault(0.0);

        $this->assertArrayNotHasKey('pending', $r);
        $this->assertContains('2026-10-19', $r['warmed'], 'everything built as before, whatever the budget');
        $this->assertFalse(Cache::has(ResponseSpeed::WARM_TURN_KEY));
    }
}
