<?php

namespace Tests\Feature\Company\S368b\A;

use App\Services\Chatbot\ResponseSpeed;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.1/.3/.4: /chatbot/speed. The background warm builds each company's day from its own pages,
 * and a company's screen reads its own stored day: Shop L (1001) has two answered chats, Shop I (2001) three.
 */
class ResponseSpeedCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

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
        $this->answered('1001', 2);
        $this->answered('2001', 3);
    }

    /** $n chats at 10:0x answered by Botcake 20 s later. */
    private function answered(string $page, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $at = '2026-10-21 10:0' . $i . ':00';
            DB::table('botcake_chats')->insert(['page_id' => $page, 'page_name' => 'x', 'psid' => (string) (7000 + $i), 'received_at' => $at, 'payload' => '{}']);
            $sent = '2026-10-21 10:0' . $i . ':20';
            DB::table('chatbot_replies')->insert(['page_id' => (int) $page, 'psid' => 7000 + $i, 'node_id' => 'n2', 'kind' => 'send', 'status' => 'sent',
                'sent_at' => $sent, 'via' => 'botcake', 'confirmed_at' => $sent, 'confirmed_status' => 'sent']);
        }
    }

    private function messages(): int
    {
        return app(ResponseSpeed::class)->output([])['hours'][10]['messages'];
    }

    public function test_S_368b_3_the_warm_builds_each_company_day_from_its_own_pages(): void
    {
        $this->twoCompanies();
        $r = app(ResponseSpeed::class)->warmDefault();

        $this->assertContains('2026-10-21', $r['warmed']);
        $this->assertContains('incepxion 2026-10-21', $r['warmed']);
        $this->assertSame([], $r['failed']);
        $this->assertSame(2, Company::as('likha', fn () => $this->messages()));
        $this->assertSame(3, Company::as('incepxion', fn () => $this->messages()));
        $this->assertIsArray(Cache::get(ResponseSpeed::DAY_KEY . '2026-10-21'));
        $this->assertIsArray(Cache::get(ResponseSpeed::DAY_KEY . 'incepxion:2026-10-21'));
    }

    public function test_S_368b_1_a_company_screen_never_reads_the_other_company_day(): void
    {
        $this->twoCompanies();
        Company::as('likha', fn () => [app(ResponseSpeed::class)->buildDay('2026-10-21'), app(ResponseSpeed::class)->buildDay('2026-10-20')]);

        // Shop I's day is not built yet: its screen waits for it, it never shows Shop L's numbers.
        $this->assertSame(2, Company::as('likha', fn () => $this->messages()));
        $this->assertTrue(Company::as('incepxion', fn () => app(ResponseSpeed::class)->stored(ResponseSpeed::filters([]))) === null);
    }

    /** Spec 368c merge of 370 (c1b8a67e): with one company the stored days are under 370's keys, unchanged. */
    public function test_368c_one_company_the_speed_keys_are_370s(): void
    {
        config(['company.rows' => false]);
        Company::flush();
        $this->assertTrue(Company::single());
        $this->assertSame(['response-speed:v7:', 'response-speed-day:v2:', 'response-speed-not-sent:v3:', 'response-speed-seq:v3:'],
            [ResponseSpeed::PAGE_KEY, ResponseSpeed::DAY_KEY, ResponseSpeed::NOT_SENT_KEY, ResponseSpeed::SEQUENCES_KEY]);
        Cache::flush();
        app(ResponseSpeed::class)->buildDay('2026-10-20');

        $this->assertTrue(Cache::has('response-speed-day:v2:2026-10-20'));
        $this->assertTrue(Cache::has('response-speed:v7:2026-10-20:'));
        $this->assertTrue(Cache::has('response-speed-not-sent:v3:2026-10-20:'));
    }

    public function test_S_368b_4_one_company_builds_every_page_with_todays_sql_and_keys(): void
    {
        DB::enableQueryLog();
        $r = app(ResponseSpeed::class)->warmDefault();
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));

        $this->assertNotContains('incepxion 2026-10-21', $r['warmed']);
        $this->assertSame(5, $this->messages());
        $this->assertStringNotContainsString(' not in ', $sql);
        $this->assertFalse(collect(DB::getQueryLog())->contains(fn ($q) => in_array(Company::PROVIDER, $q['bindings'], true) && in_array(Company::KEY, $q['bindings'], true)));
    }
}
