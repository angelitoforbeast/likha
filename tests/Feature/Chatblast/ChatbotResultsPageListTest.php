<?php

namespace Tests\Feature\Chatblast;

use App\Models\MacroOutput;
use App\Services\Chatbot\ChatbotResults;
use App\Services\Chatbot\ResultsPieces;
use App\Services\SiteRead\ResultsRead;
use App\Services\SiteRead\ResultsUnavailable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 360 P1 "Results scoped", on the real builder: a Page list builds from the listed Pages only. A list of one Page
 * equals the staff screen's one-Page filter, a list of every Page with data equals the whole site, and marker names
 * and numbers of an unlisted Page appear nowhere. Staff keys are the same as at c0ea78b0, the warm takes sets without a
 * list first, and the staff screen ignores page_ids.
 *
 * The seed is ChatbotResultsBackgroundTest's (three Pages, every bot, flows, versions, sequences, ads, orders,
 * deliveries, an unsubscribe), plus one Page 1002 send whose flow, sequence and ad carry markers.
 */
class ChatbotResultsPageListTest extends ChatblastTestCase
{
    private const RANGE = ['from' => '2026-10-14', 'to' => '2026-10-21'];

    private array $ids = [];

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
        if (!Schema::hasColumn('from_jnts', 'rts_reason')) Schema::table('from_jnts', fn ($t) => $t->string('rts_reason')->nullable());
        $this->travelTo('2026-10-21 09:00:00');
        $this->page('Page Uno', '1001');
        $this->page('Page Dos', '1002');
        Cache::flush();
        $this->seedPages();
    }

    private function seedPages(): void
    {
        $f1 = DB::table('chatbot_flows')->insertGetId(['name' => 'Main', 'graph' => '{"nodes":[],"edges":[]}']);
        $f2 = DB::table('chatbot_flows')->insertGetId(['name' => 'Other', 'graph' => '{"nodes":[],"edges":[]}']);
        $fb = DB::table('chatbot_flows')->insertGetId(['name' => 'MARK-FLOW-B', 'graph' => '{"nodes":[],"edges":[]}']);
        $v1 = DB::table('chatbot_flow_versions')->insertGetId(['flow_id' => $f2, 'graph' => '{}', 'note' => 'a', 'created_at' => '2026-10-10 08:00:00']);
        $v2 = DB::table('chatbot_flow_versions')->insertGetId(['flow_id' => $f2, 'graph' => '{}', 'note' => 'b', 'created_at' => '2026-10-16 08:00:00']);
        $s1 = DB::table('page_settings')->insertGetId(['page_name' => 'Page Uno', 'provider' => 'chatbot', 'key' => 'main_flow', 'value' => 'Hello v1', 'is_secret' => false,
            'active' => false, 'created_at' => '2026-10-10 08:00:00', 'updated_at' => '2026-10-15 08:00:00']);
        $s2 = DB::table('page_settings')->insertGetId(['page_name' => 'Page Uno', 'provider' => 'chatbot', 'key' => 'main_flow', 'value' => 'Hello v2', 'is_secret' => false,
            'active' => true, 'created_at' => '2026-10-15 08:00:00', 'updated_at' => '2026-10-15 08:00:00']);
        $seq = DB::table('chatbot_sequences')->insertGetId(['name' => 'SEQ', 'active' => true, 'exit_on_reply' => true, 'created_at' => now(), 'updated_at' => now()]);
        $seqB = DB::table('chatbot_sequences')->insertGetId(['name' => 'MARK-SEQ-B', 'active' => true, 'exit_on_reply' => true, 'created_at' => now(), 'updated_at' => now()]);

        $send = function (int $page, int $psid, string $at, ?int $seconds, array|string|null $tags, int $flow = 1, ?int $version = null, string $status = 'sent', string $kind = 'send', ?array $over = null) use ($s1, $s2, $seq) {
            $tags = is_string($tags) ? ['v' => 1, 'via' => $tags] : $tags;
            $setting = $psid % 3 === 0 ? null : ($psid % 2 ? $s1 : $s2);
            $sq = $psid % 4 === 0 ? [$seq, $psid % 8 ? 1 : 2] : [null, null];
            $row = ['page_id' => $page, 'psid' => $psid, 'flow_id' => $flow, 'flow_version_id' => $version, 'node_id' => 'n' . ($psid % 2), 'kind' => $kind,
                'content' => '[]', 'status' => $status, 'sent_at' => $at, 'replied_at' => $seconds === null ? null : date('Y-m-d H:i:s', strtotime($at) + $seconds),
                'reply_seconds' => $seconds, 'tags' => $tags === null ? null : json_encode($tags), 'via' => is_array($tags) ? ($tags['via'] ?? null) : null,
                'sequence_id' => $sq[0], 'sequence_step' => $sq[1], 'ad_id' => $psid % 5 === 0 ? null : 'AD' . ($psid % 2)];
            $id = DB::table('chatbot_replies')->insertGetId(($over ?? []) + $row);
            foreach ($psid % 2 ? [0] : [0, 1] as $m) {
                DB::table('chatbot_reply_tags')->insert(['reply_id' => $id, 'page_id' => $page, 'flow_id' => $over['flow_id'] ?? $flow, 'flow_version_id' => $version,
                    'node_id' => 'n' . ($psid % 2 + $m), 'message' => $m, 'botfield' => $setting ? 'main_flow' : null, 'setting_id' => $setting, 'sent_at' => $at]);
            }
            $this->ids[$psid][] = $id;
        };
        $send(1001, 24, '2026-10-21 00:30:00', 20, 'forbeast');
        $send(1002, 26, '2026-10-20 03:00:00', null, 'botcake');
        $send(1001, 11, '2026-10-14 10:00:00', 60, 'botcake');
        $send(1001, 11, '2026-10-15 10:00:00', null, 'forbeast');
        $send(1001, 12, '2026-10-15 11:00:00', 120, null);
        $send(1001, 13, '2026-10-16 10:00:00', null, ['v' => 1]);
        $send(1001, 14, '2026-10-16 12:00:00', 30, 'incepxionbot');
        $send(1001, 15, '2026-10-17 10:00:00', 45, 'forbeast', 2, $v2);
        $send(1001, 15, '2026-10-17 11:00:00', null, 'forbeast', 2, $v2);
        $send(1001, 16, '2026-10-18 10:00:00', null, 'something-else');
        $send(1001, 17, '2026-10-18 11:00:00', null, 'botcake', 1, null, 'failed');
        $send(1001, 18, '2026-10-18 12:00:00', 10, 'botcake', 1, null, 'sent', 'manual');
        $send(1001, 19, '2026-10-01 10:00:00', 10, 'botcake');
        $send(1002, 21, '2026-10-15 10:00:00', 90, 'forbeast');
        $send(1002, 21, '2026-10-16 10:00:00', null, 'botcake');
        $send(1002, 22, '2026-10-16 11:00:00', null, null, 2, $v1);
        $send(1002, 23, '2026-10-19 10:00:00', 15, 'forbeast', 2, $v1);
        $send(1003, 31, '2026-10-19 12:00:00', null, 'botcake');
        $send(1003, 32, '2026-10-20 15:30:00', 5, 'incepxionbot');
        // Page 1002 only: marker flow, sequence and ad.
        $send(1002, 41, '2026-10-18 10:00:00', 77, 'forbeast', $fb, null, 'sent', 'send', ['flow_id' => $fb, 'sequence_id' => $seqB, 'sequence_step' => 7, 'ad_id' => 'MARKADB']);

        $chat = fn (string $page, string $psid, string $at, array $payload) => DB::table('botcake_chats')->insert(['page_id' => $page, 'page_name' => 'X', 'psid' => $psid,
            'name' => 'Customer', 'message' => 'hi', 'payload' => json_encode($payload), 'received_at' => $at]);
        $chat('1001', '11', '2026-10-14 09:00:00', ['source' => 'gateway']);
        $chat('1001', '11', '2026-10-15 09:00:00', ['source' => 'default_reply']);
        $chat('1001', '12', '2026-10-15 09:30:00', []);
        $chat('1001', '14', '2026-10-16 09:00:00', ['source' => 'gateway', 'gateway' => 'incepxionbot']);
        $chat('1001', '15', '2026-10-17 09:00:00', ['source' => 'gateway', 'gateway' => 'forbeast']);
        $chat('1001', '15', '2026-10-17 09:05:00', ['source' => 'gateway', '_standby' => true]);
        $chat('1002', '21', '2026-10-15 09:00:00', ['source' => 'gateway']);
        $chat('1002', '22', '2026-10-16 09:00:00', ['source' => 'flow']);
        $chat('1002', '41', '2026-10-18 09:00:00', ['source' => 'gateway']);
        $chat('1003', '31', '2026-10-19 09:00:00', []);
        $chat('1001', '19', '2026-10-01 09:00:00', []);

        $order = fn (int $page, int $psid, string $at, array $detail, int $flow = 1) => DB::table('chatbot_events')->insert(['page_id' => $page, 'psid' => $psid,
            'flow_id' => $flow, 'node_id' => 'n9', 'type' => 'order', 'created_at' => $at, 'detail' => json_encode($detail)]);
        $order(1001, 11, '2026-10-14 12:00:00', ['via' => 'botcake', 'sends' => $this->ids[11], 'ad_id' => 'AD1']);
        $order(1001, 12, '2026-10-15 12:00:00', ['sends' => $this->ids[12]]);
        $order(1001, 14, '2026-10-16 13:00:00', ['via' => 'incepxionbot', 'sequence_id' => $seq, 'sequence_step' => 1, 'sends' => $this->ids[14]]);
        $order(1001, 15, '2026-10-17 12:00:00', ['via' => 'forbeast', 'flow_version' => $v2, 'sends' => $this->ids[15], 'ad_id' => 'AD1'], 2);
        $order(1002, 21, '2026-10-15 12:00:00', ['via' => 'forbeast', 'sequence_id' => $seq, 'sequence_step' => 2, 'sends' => $this->ids[21], 'ad_id' => 'AD9']);
        $order(1002, 23, '2026-10-19 12:00:00', ['via' => 'forbeast', 'flow_version' => $v1, 'sends' => $this->ids[23]], 2);
        $order(1002, 41, '2026-10-18 12:00:00', ['via' => 'forbeast', 'sequence_id' => $seqB, 'sequence_step' => 7, 'sends' => $this->ids[41], 'ad_id' => 'MARKADB'], $fb);
        $order(1009, 91, '2026-10-19 13:00:00', ['via' => 'botcake']);
        DB::table('chatbot_sequence_subscriptions')->insert(['sequence_id' => $seq, 'page_id' => 1001, 'psid' => 16, 'status' => 'unsubscribed', 'current_step' => 2,
            'exit_reason' => 'reply', 'created_at' => '2026-10-16 11:00:00', 'updated_at' => '2026-10-18 15:00:00']);
        DB::table('chatbot_sequence_subscriptions')->insert(['sequence_id' => $seqB, 'page_id' => 1002, 'psid' => 41, 'status' => 'unsubscribed', 'current_step' => 7,
            'exit_reason' => 'reply', 'created_at' => '2026-10-18 09:00:00', 'updated_at' => '2026-10-18 15:00:00']);
        if (Schema::hasTable('ads_manager_reports')) {
            DB::table('ads_manager_reports')->insert(['ad_id' => 'MARKADB', 'headline' => 'MARK-AD-NAME-B', 'day' => '2026-10-18']);
        }

        MacroOutput::create(['PAGE' => 'Page Uno', 'fb_name' => 'X', 'waybill' => 'W11', 'botcake_psid' => '11', 'ts_date' => '2026-10-14']);
        DB::table('from_jnts')->insert(['waybill_number' => 'W11', 'status' => 'Delivered', 'rts_reason' => '']);
        MacroOutput::create(['PAGE' => 'Page Dos', 'fb_name' => 'X', 'waybill' => 'W21', 'botcake_psid' => '21', 'ts_date' => '2026-10-15']);
        DB::table('from_jnts')->insert(['waybill_number' => 'W21', 'status' => 'Returned', 'rts_reason' => '']);
    }

    /** A copy built by the warm's own path (day pieces, then the copy), without the filters echo. */
    private function out(array $in): array
    {
        $out = app(ChatbotResults::class)->buildCopy($in)['out'];
        unset($out['filters']);

        return $out;
    }

    public function test_360_a_list_of_one_page_equals_the_staff_one_page_filter(): void
    {
        foreach ([self::RANGE, ['from' => '2026-10-15', 'to' => '2026-10-15'], []] as $range) {
            foreach (['1001', '1002', '1003'] as $p) {
                $this->assertEquals($this->out($range + ['page_id' => $p]), $this->out($range + ['page_ids' => $p]), json_encode($range) . ' page ' . $p);
            }
        }
    }

    public function test_360_a_list_of_every_page_with_data_equals_the_whole_site(): void
    {
        $this->assertEquals($this->out(self::RANGE), $this->out(self::RANGE + ['page_ids' => '1001,1002,1003,1009']));
        // An unknown Page in the list changes nothing.
        $this->assertEquals($this->out(self::RANGE + ['page_ids' => '1001']), $this->out(self::RANGE + ['page_ids' => '1001,5555,99999999999999999999']));
    }

    public function test_360_two_pages_with_known_data_asking_for_one_shows_none_of_the_others(): void
    {
        $a = $this->out(self::RANGE + ['page_ids' => '1001']);
        $b = $this->out(self::RANGE + ['page_ids' => '1002']);
        $ab = $this->out(self::RANGE + ['page_ids' => '1001,1002']);
        // Known numbers of Page Uno (1001) in the range: 9 bot sends sent, 2 of them failed/manual excluded.
        $this->assertSame(['Page Uno'], array_column($a['by_page']['rows'], 'page'));
        $this->assertSame(['Page Dos'], array_column($b['by_page']['rows'], 'page'));
        $this->assertSame(4, $a['funnel']['orders']);
        $this->assertSame(3, $b['funnel']['orders']);
        // Additive totals of the two lists make the pair, so nothing from 1003 or 1009 is in the pair either.
        foreach (['sent', 'replied', 'customers_sent', 'orders', 'chats', 'delivered', 'rts'] as $k) {
            $this->assertSame($a['funnel'][$k] + $b['funnel'][$k], $ab['funnel'][$k], $k);
        }
        // Page 1002's marker names, ad, sequence and step never reach Page 1001's answer, raw or after the API's field list.
        foreach ([json_encode($a), json_encode(ResultsRead::allowed(['built_at' => now()->toIso8601String(), 'out' => $a]))] as $json) {
            foreach (['MARK', '"Page Dos"', '"step":7'] as $m) $this->assertStringNotContainsString($m, $json, $m);
        }
        $this->assertStringContainsString('MARK-FLOW-B', json_encode($b));
        $this->assertStringContainsString('MARK-SEQ-B', json_encode($b));
        $this->assertSame([], array_values(array_filter($a['by_step'], fn ($s) => $s['sequence'] === 'MARK-SEQ-B')));
        $this->assertSame(1, array_values(array_filter($b['by_step'], fn ($s) => $s['sequence'] === 'MARK-SEQ-B'))[0]['unsubscribed']);
        $this->assertSame([], array_values(array_filter($a['by_ad'], fn ($r) => $r['ad_id'] === 'MARKADB')));
    }

    public function test_360_staff_keys_are_the_same_as_at_the_base(): void
    {
        // Computed at c0ea78b0 (before this change) with the same calls.
        $pins = [
            [['from' => '2026-12-01', 'to' => '2026-12-07'], 'aaef34ba9dc02d0b2eb245500027ff29', '01e63c5b3ef04cccca76a2c0247f6c91', '01e63c5b3ef04cccca76a2c0247f6c91',
                '5f5967ab7ff6e0bbcaefcd34db29677d', '9f8dc9400690c30be58e95ce7c1c0acc', '2026-12-01..2026-12-07'],
            [['page_id' => '1001', 'from' => '2026-12-01', 'to' => '2026-12-07'], '0fd846bd61f42ea05ae728e90803a39c', 'b06c3ea5bf3c44d578536f630bae0e14',
                'b06c3ea5bf3c44d578536f630bae0e14', '5e4049861c082f11503a15ae523ee6f3', '60677827baab24661424ec4ec4fd8b0d', '2026-12-01..2026-12-07 page 1001'],
            [['from' => '2026-12-01', 'to' => '2026-12-07', 'flow_id' => '3', 'via' => 'botcake', 'compare' => 'flow', 'a' => '5', 'b' => '6'], '6a651ff5d95485e247b3fdabda9dd6d3',
                '9ac7f057950d061bc4a7b2696c2dec9b', '01e63c5b3ef04cccca76a2c0247f6c91', '5f5967ab7ff6e0bbcaefcd34db29677d', '9f8dc9400690c30be58e95ce7c1c0acc',
                '2026-12-01..2026-12-07 flow 3 via botcake compare flow 5/6'],
        ];
        foreach ($pins as [$in, $id, $main, $base, $vflow, $field, $label]) {
            $f = ChatbotResults::filters($in);
            $this->assertSame($id, ChatbotResults::requestId($in));
            $this->assertSame($main, md5(json_encode(ResultsPieces::main($f))));
            $this->assertSame($base, md5(json_encode(ResultsPieces::base($f))));
            $this->assertSame($vflow, md5(json_encode(ResultsPieces::flowVersion($f, 5))));
            $this->assertSame($field, md5(json_encode(ResultsPieces::botfield($f, 9))));
            $this->assertSame($label, ChatbotResults::label($in));
        }
        // A list makes its own key and its own pieces; the log label carries the count only.
        $in = ['from' => '2026-12-01', 'to' => '2026-12-07', 'page_ids' => '1001,1002'];
        $this->assertNotSame('aaef34ba9dc02d0b2eb245500027ff29', ChatbotResults::requestId($in));
        $this->assertNotSame(ChatbotResults::requestId(['page_id' => '1001'] + $in), ChatbotResults::requestId(['page_ids' => '1001'] + $in));
        $this->assertSame('1001,1002', ResultsPieces::main(ChatbotResults::filters($in))['page_ids']);
        $this->assertSame('2026-12-01..2026-12-07 pages 2', ChatbotResults::label($in));
        // An invalid list is dropped by filters() (it clamps, it doesn't refuse); the API refuses it before (SiteReadPagesTest).
        $this->assertArrayNotHasKey('page_ids', ChatbotResults::filters(['page_ids' => '1002,1001']));
    }

    public function test_360_the_api_queues_a_list_the_warm_builds_it_and_the_api_reads_only_that_list(): void
    {
        $read = app(ResultsRead::class);
        $in = self::RANGE + ['page_ids' => '1001'];
        $this->assertSame([202, ['status' => 'building']], $read->readScoped($in, 'forbeast:77'));
        app(ChatbotResults::class)->warm();
        [$status, $data] = $read->readScoped($in, 'forbeast:77');
        $this->assertSame(200, $status);
        $this->assertSame(['Page Uno'], array_column($data['by_page']['rows'], 'page'));
        $this->assertStringNotContainsString('MARK', json_encode($data));
        $this->assertNotEquals(ResultsRead::allowed(app(ChatbotResults::class)->buildCopy(self::RANGE))['funnel'], $data['funnel']);
    }

    public function test_360_a_set_that_lost_its_list_is_refused_never_the_whole_site_copy(): void
    {
        $results = app(ChatbotResults::class);
        $results->buildCopy(self::RANGE);
        $this->expectException(ResultsUnavailable::class);
        // A malformed list would be dropped by filters(); the read must refuse instead of answering the whole site.
        app(ResultsRead::class)->readScoped(self::RANGE + ['page_ids' => '1001,1001'], 'forbeast:77');
    }

    public function test_360_the_whole_site_read_refuses_a_set_with_a_list(): void
    {
        app(ChatbotResults::class)->buildCopy(self::RANGE + ['page_ids' => '1001']);
        $this->expectException(ResultsUnavailable::class);
        // Scoped sets go through readScoped() only (its limits and checks); read() never answers one.
        app(ResultsRead::class)->read(self::RANGE + ['page_ids' => '1001']);
    }

    public function test_360_the_builder_refuses_pieces_without_the_sets_list(): void
    {
        $build = new \ReflectionMethod(ChatbotResults::class, 'build');
        $f = ChatbotResults::filters(self::RANGE + ['page_ids' => '1001']);
        // A list that is present but not a valid list never builds (and so never builds whole-site pieces under its key).
        $f['page_ids'] = '';
        $this->expectException(\LogicException::class);
        $build->invoke(app(ChatbotResults::class), $f);
    }

    public function test_360_the_warm_takes_sets_without_a_list_first_oldest_first_within_each(): void
    {
        $results = app(ChatbotResults::class);
        $results->buildCopy([], true);
        $scopedOld = self::RANGE + ['page_ids' => '1001'];
        $staffNew = ['from' => '2026-10-16', 'to' => '2026-10-20'];
        $staffNewer = ['from' => '2026-10-17', 'to' => '2026-10-20'];
        $scopedNew = self::RANGE + ['page_ids' => '1002'];
        $this->travelTo('2026-10-21 08:50:00');
        $results->want($scopedOld);
        $this->travelTo('2026-10-21 08:55:00');
        $results->want($staffNew);
        $this->travelTo('2026-10-21 08:56:00');
        $results->want($scopedNew);
        $results->want($staffNewer);
        $this->travelTo('2026-10-21 09:00:00');
        $r = $results->warm();
        $this->assertSame([ChatbotResults::label($staffNew), ChatbotResults::label($staffNewer), ChatbotResults::label($scopedOld)], array_column($r['built'], 0));
    }

    public function test_360_want_if_room_keeps_room_for_staff(): void
    {
        $results = app(ChatbotResults::class);
        for ($i = 1; $i <= 40; $i++) $results->want(['from' => '2026-10-01', 'to' => sprintf('2026-10-%02d', $i % 20 + 1), 'flow_id' => (string) $i]);
        $this->assertCount(40, $results->wanted());
        $this->assertSame('full', $results->wantIfRoom(self::RANGE + ['page_ids' => '1001'], fn () => true, 1.0, 40));
        $this->assertSame('added', $results->wantIfRoom(self::RANGE, fn () => true, 1.0));
        $this->assertCount(41, $results->wanted());
    }

    public function test_360_the_staff_screen_ignores_page_ids(): void
    {
        $this->actingAs($this->user('CEO', 'ceo360@example.test'));
        $this->get('/chatbot/results?' . http_build_query(self::RANGE + ['page_ids' => '1001']))->assertOk();
        $this->getJson('/chatbot/results.json?' . http_build_query(self::RANGE + ['page_ids' => '1002']))->assertStatus(202);
        $wanted = app(ChatbotResults::class)->wanted();
        $this->assertSame([ChatbotResults::requestId(self::RANGE)], array_keys($wanted));
        $this->assertArrayNotHasKey('page_ids', $wanted[ChatbotResults::requestId(self::RANGE)]['in']);
    }
}
