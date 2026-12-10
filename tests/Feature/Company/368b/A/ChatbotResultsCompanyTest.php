<?php

namespace Tests\Feature\Company\S368b\A;

use App\Services\Chatbot\ChatbotResults;
use App\Services\Chatbot\ResultsPieces;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.1/.3/.4: /chatbot/results. The report, its day pieces and the warmed copies hold the current
 * company's pages only: Shop L (1001) has two sends and one order, Shop I (2001) three sends and two orders.
 */
class ChatbotResultsCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    private const RANGE = ['from' => '2026-10-14', 'to' => '2026-10-20'];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
        ]]);
        if (!Schema::hasTable('ads_manager_reports')) Schema::create('ads_manager_reports', function ($t) { $t->id(); $t->date('day')->nullable(); $t->string('page_name'); $t->string('campaign_name')->nullable(); $t->string('ad_set_name')->nullable(); $t->string('headline')->nullable(); $t->string('ad_id')->default(''); });
        if (!Schema::hasColumn('from_jnts', 'rts_reason')) Schema::table('from_jnts', fn ($t) => $t->string('rts_reason')->nullable());
        $this->travelTo('2026-10-21 09:00:00');
        foreach (['Shop L' => ['1001', 2, 1], 'Shop I' => ['2001', 3, 2]] as $name => [$id, $sends, $orders]) {
            $this->page($name, $id);
            for ($i = 0; $i < $sends; $i++) {
                $at = '2026-10-16 10:0' . $i . ':00';
                DB::table('botcake_chats')->insert(['page_id' => $id, 'page_name' => $name, 'psid' => (string) (100 + $i), 'received_at' => $at, 'payload' => '{}']);
                $reply = DB::table('chatbot_replies')->insertGetId(['page_id' => (int) $id, 'psid' => 100 + $i, 'node_id' => 'n1', 'kind' => 'send', 'status' => 'sent', 'sent_at' => $at]);
                DB::table('chatbot_reply_tags')->insert(['reply_id' => $reply, 'page_id' => (int) $id, 'node_id' => 'n1', 'message' => 0, 'sent_at' => $at]);
            }
            for ($i = 0; $i < $orders; $i++) {
                DB::table('chatbot_events')->insert(['page_id' => (int) $id, 'psid' => 100 + $i, 'type' => 'order', 'created_at' => '2026-10-16 11:00:00', 'detail' => '{}']);
            }
        }
    }

    private function report(): array
    {
        return app(ChatbotResults::class)->report(ChatbotResults::filters(self::RANGE));
    }

    public function test_S_368b_1_the_report_counts_the_company_pages_only(): void
    {
        $this->twoCompanies();

        $l = Company::as('likha', fn () => $this->report());
        $i = Company::as('incepxion', fn () => $this->report());

        $this->assertSame(2, $l['funnel']['sent']);
        $this->assertSame(1, $l['funnel']['orders']);
        $this->assertSame(3, $i['funnel']['sent']);
        $this->assertSame(2, $i['funnel']['orders']);
        $this->assertSame(['1001'], array_column($l['by_page']['rows'], 'page_id'));
        $this->assertSame(['2001'], array_column($i['by_page']['rows'], 'page_id'));
        // The day pieces are per company: the default company keeps today's key.
        $key = ResultsPieces::PREFIX . '2026-10-16:' . md5(json_encode(ResultsPieces::base(ChatbotResults::filters(self::RANGE))));
        $this->assertIsString(Cache::get($key));
        $this->assertIsString(Cache::get($key . ':incepxion'));
    }

    public function test_S_368b_3_the_warm_builds_each_company_default_copy(): void
    {
        $this->twoCompanies();
        $r = app(ChatbotResults::class)->warm();

        $this->assertSame(['default', 'incepxion default'], array_column($r['built'], 0));
        $this->assertSame([], $r['failed']);
        $default = ChatbotResults::request([]);
        $this->assertSame(2, Company::as('likha', fn () => app(ChatbotResults::class)->stored($default))['out']['funnel']['sent'] ?? null);
        $this->assertSame(3, Company::as('incepxion', fn () => app(ChatbotResults::class)->stored($default))['out']['funnel']['sent'] ?? null);
    }

    public function test_S_368b_4_one_company_reports_every_page_with_todays_sql(): void
    {
        DB::enableQueryLog();
        $out = $this->report();
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));

        $this->assertSame(5, $out['funnel']['sent']);
        $this->assertSame(3, $out['funnel']['orders']);
        $this->assertStringNotContainsString(' not in ', $sql);
        $this->assertStringNotContainsString('1 = 0', $sql);
    }
}
