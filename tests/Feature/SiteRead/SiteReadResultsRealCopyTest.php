<?php

namespace Tests\Feature\SiteRead;

use App\Services\Chatbot\ChatbotResults;
use App\Services\SiteRead\ResultsRead;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

/**
 * Spec 354, cases 354.6 and 354.8: a copy built by the real warm-run code (ChatbotResults::buildCopy) passes the read
 * API's allowed-field list with every type as declared, and none of its free text (template values, version notes,
 * staff names) or ids survive.
 */
class SiteReadResultsRealCopyTest extends ChatblastTestCase
{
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
            'database/migrations/2026_11_09_100000_add_via_to_chatbot_replies.php',
        ]]);
        if (!\Illuminate\Support\Facades\Schema::hasColumn('from_jnts', 'rts_reason')) \Illuminate\Support\Facades\Schema::table('from_jnts', fn ($t) => $t->string('rts_reason')->nullable());
        $this->travelTo('2026-12-05 09:00:00');
        Cache::flush();
    }

    public function test_354_6_a_real_built_copy_fits_the_allowed_fields(): void
    {
        DB::table('page_settings')->insert(['page_name' => 'Page Uno', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '1001', 'is_secret' => false, 'active' => true,
            'created_at' => now(), 'updated_at' => now()]);
        $flow = DB::table('chatbot_flows')->insertGetId(['name' => 'Main', 'graph' => '{"nodes":[],"edges":[]}']);
        $v = DB::table('chatbot_flow_versions')->insertGetId(['flow_id' => $flow, 'graph' => '{}', 'note' => 'MARK-VERSION-NOTE', 'created_at' => '2026-12-01 08:00:00']);
        $setting = DB::table('page_settings')->insertGetId(['page_name' => 'Page Uno', 'provider' => 'chatbot', 'key' => 'main_flow', 'value' => 'MARK-TEMPLATE-VALUE',
            'is_secret' => false, 'active' => true, 'created_at' => '2026-12-01 08:00:00', 'updated_at' => '2026-12-01 08:00:00']);
        $seq = DB::table('chatbot_sequences')->insertGetId(['name' => 'Follow up', 'active' => true, 'exit_on_reply' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[11, '2026-12-02 10:00:00', 30, 'botcake', null], [12, '2026-12-03 10:00:00', null, 'forbeast', [$seq, 1]], [13, '2026-12-04 10:00:00', 60, 'forbeast', null]] as [$psid, $at, $secs, $via, $s]) {
            $id = DB::table('chatbot_replies')->insertGetId(['page_id' => 1001, 'psid' => $psid, 'flow_id' => $flow, 'flow_version_id' => $v, 'node_id' => 'n1', 'kind' => 'send',
                'content' => json_encode([['type' => 'text', 'text' => 'MARK-SENT-TEXT']]), 'status' => 'sent', 'sent_at' => $at,
                'replied_at' => $secs === null ? null : date('Y-m-d H:i:s', strtotime($at) + $secs), 'reply_seconds' => $secs, 'tags' => json_encode(['v' => 1, 'via' => $via]),
                'via' => $via, 'sequence_id' => $s[0] ?? null, 'sequence_step' => $s[1] ?? null, 'ad_id' => 'MARKADID' . $psid]);
            DB::table('chatbot_reply_tags')->insert(['reply_id' => $id, 'page_id' => 1001, 'flow_id' => $flow, 'flow_version_id' => $v, 'node_id' => 'n1', 'message' => 0,
                'botfield' => 'main_flow', 'setting_id' => $setting, 'sent_at' => $at]);
            DB::table('botcake_chats')->insert(['page_id' => '1001', 'page_name' => 'X', 'psid' => (string) $psid, 'name' => 'MARK-CUSTOMER-NAME', 'message' => 'MARK-CUSTOMER-TEXT',
                'payload' => json_encode(['source' => 'gateway']), 'received_at' => date('Y-m-d H:i:s', strtotime($at) - 60)]);
        }
        DB::table('chatbot_events')->insert(['page_id' => 1001, 'psid' => 11, 'flow_id' => $flow, 'node_id' => 'n9', 'type' => 'order', 'created_at' => '2026-12-02 12:00:00',
            'detail' => json_encode(['via' => 'botcake', 'ad_id' => 'MARKADID11'])]);

        $results = app(ChatbotResults::class);
        foreach ([[], ['flow_id' => (string) $flow]] as $in) {
            $copy = $results->buildCopy($in, $in === []);
            $data = ResultsRead::allowed($copy);
            $json = json_encode($data);
            foreach (['MARK-', 'MARKADID', '"page_id"', '"flow_id"', '"value"', '"note"', '"by"', '"botfield"', '"filters"', '"compare"'] as $m) {
                $this->assertStringNotContainsString($m, $json, $m);
            }
            $this->assertSame(['funnel', 'by_via', 'by_page', 'by_message', 'by_step', 'by_ad', 'versions', 'built_at'], array_keys($data));
            $this->assertSame(3, $data['funnel']['sent']);
            $this->assertSame('Page Uno', $data['by_page']['rows'][0]['page']);
        }
        // The flow-filtered copy has versions; the API only reads the default and date views, so it never asks for this one.
        $this->assertSame([['id' => $v, 'at' => '2026-12-01 08:00']], $data['versions']);
        $default = ResultsRead::allowed($results->stored([]));
        $this->assertSame([], $default['versions']);
        $this->assertSame('Follow up', $default['by_step'][0]['sequence']);
        $this->assertNotEmpty($default['by_message']);
        $this->assertNotEmpty($default['by_ad']);
    }
}
