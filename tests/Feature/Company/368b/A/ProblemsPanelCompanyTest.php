<?php

namespace Tests\Feature\Company\S368b\A;

use App\Services\ChatblastSetupCheck;
use App\Services\Chatbot\ProblemsPanel;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.1/.3: the problems banner. The background warm builds one stored panel per company (each
 * from its own pages' rows), and a user's banner shows only their company's pages.
 */
class ProblemsPanelCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    private const RESTRICTED = 'Botcake said "You are temporarily restricted from sending messages" (HTTP 200)';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_28_100000_create_chatbot_ai_requests_table.php',
            'database/migrations/2026_10_30_098000_add_raw_to_chatbot_replies.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
            'database/migrations/2026_11_06_100000_add_chat_index_to_chatbot_replies.php',
        ]]);
        $this->travelTo('2026-10-27 12:00:00');
        foreach (['Shop L' => '1001', 'Shop I' => '2001'] as $name => $id) {
            $this->page($name, $id);
            DB::table('page_settings')->insert(['page_name' => $name, 'provider' => 'chatbot', 'key' => 'flow_id', 'value' => '1', 'active' => true,
                'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00']);
            DB::table('macro_output')->insert(['PAGE' => $name, 'ts_date' => '2026-10-27']);
            // Three restricted failures of ten sends: a red "sends" line; and a setup check with an X.
            foreach (['11:20:00', '11:30:00', '11:40:00'] as $t) $this->send($id, $t, 'failed', self::RESTRICTED);
            for ($i = 0; $i < 7; $i++) $this->send($id, '11:4' . $i . ':30');
            app(PageSettings::class)->set($name, 'botcake', ChatblastSetupCheck::CHECK_KEY,
                json_encode(['at' => '2026-10-27 11:00:00', 'ok' => false, 'x' => ['No custom field named message in Botcake']]), false, null, true);
        }
    }

    private function send(string $id, string $at, string $status = 'sent', ?string $error = null): void
    {
        DB::table('chatbot_replies')->insert(['page_id' => (int) $id, 'psid' => 7001, 'node_id' => 'n1', 'kind' => 'send', 'status' => $status,
            'error' => $error, 'http' => $error ? 200 : null, 'sent_at' => '2026-10-27 ' . $at]);
    }

    /** @return array<int, string> the pages of the banner */
    private function pages(): array
    {
        return array_column(app(ProblemsPanel::class)->panel()['pages'] ?? [], 'page');
    }

    public function test_S_368b_3_the_warm_stores_one_panel_per_company_from_its_own_pages(): void
    {
        $this->twoCompanies();
        app(ProblemsPanel::class)->warm();

        $this->assertIsArray(Cache::get(ProblemsPanel::STORE));
        $this->assertIsArray(Cache::get(ProblemsPanel::STORE . ':incepxion'));
        $this->assertSame(['Shop L'], Company::as('likha', fn () => $this->pages()));
        $this->assertSame(['Shop I'], Company::as('incepxion', fn () => $this->pages()));
    }

    public function test_S_368b_1_a_user_sees_the_banner_of_their_company(): void
    {
        $this->twoCompanies();
        app(ProblemsPanel::class)->warm();

        $i = $this->user('CEO', 'ceo-i@example.test');
        $this->userOf((int) $i->id, 'incepxion');
        $this->actingAs($i);
        $this->assertSame(['Shop I'], $this->pages());
        $this->actingAs($this->user('CEO', 'ceo-l@example.test')); // no company row: the server's default (likha)
        $this->assertSame(['Shop L'], $this->pages());
    }

    public function test_S_368b_4_one_company_warms_one_panel_with_every_page(): void
    {
        $r = app(ProblemsPanel::class)->warm();

        $this->assertSame([], $r['failed']);
        $this->assertSame(['echo_health', 'sending', 'selling', 'advertising', ...ProblemsPanel::PARTS], array_keys($r['secs']));
        $this->assertEqualsCanonicalizing(['Shop L', 'Shop I'], $this->pages());
        $this->assertNull(Cache::get(ProblemsPanel::STORE . ':incepxion'));
    }
}
