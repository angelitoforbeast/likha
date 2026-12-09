<?php

namespace Tests\Feature\Chatblast;

use App\Models\BotcakeChat;
use App\Services\Chatbot\ChatbotEvents;
use App\Services\Chatbot\ChatEchoes;
use App\Services\Chatbot\ForbeastWatch;
use App\Services\Chatbot\SendStatus;
use App\Services\PageSettings;
use App\Services\SiteRead\ReplyRows;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 366 S-366.G: every reader gives the same answer from the new place (echoed_at on our replies, kind = echo rows for
 * other senders), with old chatbot_events echoes still read during the overlap. Rewritten cases keep their numbers.
 */
class ReplyLifeReadersTest extends ChatblastTestCase
{
    use ReplyLifeSetup;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->migrateReplies();
        config(['services.chatbot.replies_enabled' => true]);
        $this->page('Page Uno', '1001');
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'gateway');
        $this->travelTo('2026-12-09 20:00:00');
        Queue::fake();
        Cache::put('chat-echoes:page:1001', now()->getTimestamp(), 86400);
    }

    private function said(string $psid, int $ago, string $message = 'Available po?'): void
    {
        BotcakeChat::create(['page_id' => '1001', 'page_name' => 'Page Uno', 'psid' => $psid, 'message' => $message, 'message_id' => 'm_in_' . $psid . '_' . $ago,
            'payload' => ['source' => 'gateway'], 'received_at' => now()->subSeconds($ago)]);
    }

    /** Our reply: $via forbeast (gateway) or botcake; times are seconds ago (null = not set). */
    private function bot(string $psid, int $sent, string $via = 'forbeast', ?int $echoed = null, ?int $confirmed = null, string $status = 'sent', array $more = []): int
    {
        $at = fn (?int $ago) => $ago === null ? null : now()->subSeconds($ago)->toDateTimeString();

        return DB::table('chatbot_replies')->insertGetId($more + ['page_id' => 1001, 'psid' => (int) $psid, 'node_id' => 'n2', 'kind' => 'send', 'status' => $status,
            'sent_at' => $at($sent), 'via' => $via, 'route' => $via === 'forbeast' ? 'forbeast' : null, 'echoed_at' => $at($echoed), 'confirmed_at' => $at($confirmed),
            'confirmed_status' => $confirmed === null ? null : 'sent', 'content' => json_encode([['type' => 'text', 'text' => 'Hi po']])]);
    }

    /** A row of another sender (kind echo). */
    private function other(string $psid, int $ago, string $sender, ?string $app = null, string $text = 'Opo'): int
    {
        $t = now()->subSeconds($ago)->toDateTimeString();

        return DB::table('chatbot_replies')->insertGetId(['page_id' => 1001, 'psid' => (int) $psid, 'kind' => 'echo', 'status' => 'sent', 'sender' => $sender,
            'sent_at' => $t, 'echoed_at' => $t, 'message_ids' => json_encode(['m_' . $psid . '_' . $ago]), 'content' => json_encode([['type' => 'text', 'text' => $text]])]
            + ($app !== null ? ['raw' => json_encode(['app_id' => $app])] : []));
    }

    /** An old echo row in chatbot_events (stored before the switch). */
    private function oldEcho(string $psid, int $ago, string $sender, string $app): void
    {
        DB::table('chatbot_events')->insert(['page_id' => 1001, 'psid' => (int) $psid, 'type' => 'echo', 'created_at' => now()->subSeconds($ago)->toDateTimeString(),
            'detail' => json_encode(['mid' => 'm_old_' . $psid, 'app_id' => $app, 'sender' => $sender, 'hash' => 'x', 'text' => 'Hi'])]);
    }

    private function health(): array
    {
        return collect(app(ChatEchoes::class)->warm()['pages'])->firstWhere('page_id', '1001') ?? [];
    }

    public function test_S_183_3_unanswered_counts_from_the_new_place_and_old_echoes_during_the_overlap(): void
    {
        $this->said('7001', 600);
        $this->said('7002', 600);
        // Answered: a gateway reply echoed in time, a person row, an old echo row (G7).
        $this->said('7004', 600);
        $this->bot('7004', 590, 'forbeast', 588);
        $this->said('7009', 600);
        $this->other('7009', 500, 'person');
        $this->said('7011', 600);
        $this->oldEcho('7011', 590, 'forbeast', '1115162827653315');
        // Answered after 6 minutes (Botcake reply, confirmed when written): still unanswered.
        $this->said('7007', 900);
        $this->bot('7007', 540, 'botcake', null, 540);
        // A gateway reply accepted and confirmed but never echoed is not an answer (the reviewer's answer 1).
        $this->said('7008', 600);
        $this->bot('7008', 595, 'forbeast', null, 594);

        $page = $this->health();

        $this->assertSame(4, $page['unanswered']);
    }

    public function test_S_183_4_a_double_reply_counts_from_the_new_place(): void
    {
        $this->bot('7001', 600, 'forbeast', 600);
        $this->bot('7001', 570, 'botcake', null, 570);
        // 90 s apart, and the same app twice: not doubles.
        $this->bot('7002', 600, 'forbeast', 600);
        $this->bot('7002', 510, 'botcake', null, 510);
        $this->bot('7003', 600, 'forbeast', 600);
        $this->bot('7003', 595, 'forbeast', 595);
        // A person and Chatbot Builder; two different unknown apps.
        $this->other('7005', 600, 'person');
        $this->other('7005', 590, 'chatbot_builder');
        $this->other('7006', 600, 'other', '111');
        $this->other('7006', 590, 'other', '222');

        $page = $this->health();

        $this->assertSame(3, $page['doubles']);
        $this->assertEqualsCanonicalizing(['Bot (Forbeast) + Botcake', 'Person + Chatbot Builder', 'Other app + Other app'], array_column($page['double_examples'], 'senders'));
    }

    public function test_S_366_G6_the_health_build_runs_the_same_number_of_queries_for_1_pair_and_for_40(): void
    {
        $this->bot('7001', 600, 'forbeast', 600);
        $this->bot('7001', 570, 'botcake', null, 570);
        $count = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(ChatEchoes::class)->warm();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $count(); // the first build also reads the schema once per app
        $one = $count();
        for ($i = 2; $i <= 40; $i++) {
            $this->bot((string) (7000 + $i), 600, 'forbeast', 600);
            $this->bot((string) (7000 + $i), 570, 'botcake', null, 570);
        }

        $this->assertSame(40, $this->health()['doubles']);
        $this->assertSame($one, $count());
    }

    public function test_S_366_G5_latest_returns_the_newest_answer_from_either_place(): void
    {
        $this->oldEcho('7001', 600, 'forbeast', '1115162827653315');
        $this->other('7001', 300, 'person');
        $this->oldEcho('7002', 300, 'botcake', '556376998159104');
        $this->bot('7002', 600, 'forbeast', 599);
        $this->bot('7003', 100, 'forbeast', 90);

        $this->assertSame(['sender' => 'person', 'label' => 'Person', 'at' => '2026-12-09 19:55:00'], ChatEchoes::latest('1001', '7001'));
        $this->assertSame(['botcake', 'Botcake'], array_values(array_slice(ChatEchoes::latest('1001', '7002'), 0, 2)));
        $this->assertSame(['sender' => 'forbeast', 'label' => 'Bot (Forbeast)', 'at' => '2026-12-09 19:58:30'], ChatEchoes::latest('1001', '7003'));
        $this->assertNull(ChatEchoes::latest('1001', '7099'));
    }

    public function test_S_366_G8_the_cbb_lookback_reads_chatbot_builder_rows_and_the_prune_leaves_replies(): void
    {
        $this->said('7001', 600);
        $this->said('7002', 600);
        $this->other('7001', 3 * 86400, 'chatbot_builder');
        $old = $this->other('7003', 40 * 86400, 'person');

        $this->assertSame(1, $this->health()['new_customers'], 'the customer CBB answered three days ago is not new');

        ChatbotEvents::prune();
        $this->assertNotNull(DB::table('chatbot_replies')->find($old));
    }

    public function test_S_183_6_forbeast_watch_evidence_counts_new_place_answers(): void
    {
        $this->bot('7001', 100, 'botcake', null, 100);
        $this->other('7002', 90, 'person');
        $this->bot('7003', 80, 'forbeast', null, null);
        $this->oldEcho('7004', 70, 'person', '263902037430900');

        $m = new \ReflectionMethod(ForbeastWatch::class, 'echoes');
        $times = $m->invoke(app(ForbeastWatch::class), '1001', now()->subMinutes(10));

        $this->assertEqualsCanonicalizing(['7001', '7002', '7004'], array_map('strval', array_keys($times)));
        $this->assertSame([now()->subSeconds(90)->getTimestamp()], collect($times['7002'])->values()->all());
    }

    public function test_S_366_G1_the_replies_tab_and_the_read_api_leave_echo_rows_out(): void
    {
        $this->bot('7001', 100, 'botcake', null, 100);
        $this->other('7001', 90, 'person');
        $this->actingAs($this->user());

        $this->assertSame(['send'], array_column($this->getJson('/chatbot/replies/data?date=2026-12-09')->assertOk()->json('rows'), 'kind'));
        $this->assertSame(['send'], array_column(app(ReplyRows::class)->fetch('2026-12-09', null, null, null), 'kind'));
    }

    public function test_S_366_G2_a_person_row_is_never_the_ai_marker_or_a_send_status_match(): void
    {
        $bot = $this->bot('7001', 100, 'forbeast', null, null);
        $person = $this->other('7001', 50, 'person');
        $fields = new \App\Services\Chatbot\CustomerFields(1001, 7001);
        $run = new \App\Services\Chatbot\FlowRun(1, [], 'Page Uno', '1001', [], $fields, 1, 'Hi', 'Ana', '2026-12-09 20:00');
        $run->forgetAi();
        $this->assertSame($bot, json_decode((string) $fields->get(\App\Services\Chatbot\CustomerFields::AI_SINCE), true)['reply']);

        DB::table('chatbot_replies')->where('id', $bot)->update(['status' => 'failed']);
        $result = app(SendStatus::class)->receive(['page_id' => '1001', 'psid' => '7001', 'send' => ['client_ref' => null, 'status' => 'sent',
            'accepted_at' => now()->subSeconds(50)->toIso8601String(), 'sent_at' => now()->toIso8601String(), 'message_count' => 1, 'sent_count' => 1,
            'error_code' => null, 'error_subcode' => null, 'error' => null]]);
        $this->assertSame('send_status_unknown', $result);
        $this->assertNull(DB::table('chatbot_replies')->where('id', $person)->value('confirmed_status'));
    }

    public function test_S_366_G3_the_thread_shows_each_other_sender_once_with_its_label_and_our_reply_as_bot(): void
    {
        $this->said('7001', 300, 'Magkano po?');
        $this->bot('7001', 290, 'forbeast', 289);
        $this->other('7001', 200, 'person', null, 'Ako na po');
        $this->other('7001', 100, 'chatbot_builder', null, 'CBB po');
        $this->other('7001', 90, 'other', '999', 'Other po');
        $this->oldEcho('7001', 80, 'botcake', '556376998159104');
        $this->actingAs($this->user());

        $out = collect($this->getJson('/chatbot/inbox/thread?page_id=1001&psid=7001')->assertOk()->json('items'))->where('side', 'out')->values();

        $this->assertSame(['Bot', 'Person', 'Chatbot Builder', 'Other app', 'Botcake'], $out->pluck('by')->all());
        $this->assertSame(['Bot (Forbeast)', 'Person', 'Chatbot Builder', 'Other app', 'Botcake'], $out->pluck('sender')->all());
        $this->assertSame([['type' => 'text', 'text' => 'Ako na po']], $out[1]['messages']);
    }

    public function test_S_366_G3_the_inbox_list_is_as_today_when_a_person_row_is_the_last_message(): void
    {
        $this->said('7001', 300, 'Magkano po?');
        $this->bot('7001', 290, 'forbeast', 289, null, 'failed');
        $this->other('7001', 100, 'person', null, 'Ako na po');
        $this->said('7002', 300, 'Hello');
        $this->bot('7002', 280, 'botcake', null, 280);
        $this->actingAs($this->user());
        $list = fn () => $this->getJson('/chatbot/inbox/conversations?page_id=1001')->assertOk()->json();

        $with = $list();
        DB::table('chatbot_replies')->where('kind', 'echo')->delete();
        $without = $list();

        $this->assertSame($without, $with, 'a person row changes nothing in the list');
        $row = collect($with['rows'])->firstWhere('psid', '7001');
        $this->assertSame(['out', true], [$row['from'], $row['waiting']], 'the failed bot reply is still the last out');
        $this->assertSame(1, $with['counts']['failed'] ?? null);
    }

    public function test_S_366_G10_the_health_reads_replies_through_the_page_and_time_index(): void
    {
        $plan = collect(DB::select('EXPLAIN QUERY PLAN ' . \App\Services\Chatbot\ReplyLife::answersQuery(['1001'], now()->subHour())->toSql(),
            \App\Services\Chatbot\ReplyLife::answersQuery(['1001'], now()->subHour())->getBindings()))->pluck('detail')->implode(' | ');

        $this->assertStringContainsString('chatbot_replies_page_id_sent_at_index', $plan);
    }

    /** Every SQL statement run by $fn. */
    private function statements(callable $fn): array
    {
        $sql = [];
        DB::listen(function ($q) use (&$sql) { $sql[] = $q->sql; });
        $fn();

        return $sql;
    }

    public function test_S_366_G1b_the_read_api_reads_the_day_bounds_from_the_covering_index_without_the_sender(): void
    {
        $this->bot('7001', 100, 'botcake', null, 100);
        $this->other('7001', 90, 'person');

        $rows = null;
        $sql = $this->statements(function () use (&$rows) { $rows = app(ReplyRows::class)->fetch('2026-12-09', null, null, null, ['1001']); });

        $bounds = collect($sql)->first(fn ($s) => str_contains($s, 'MIN(id)'));
        $page = collect($sql)->first(fn ($s) => str_contains($s, 'order by "id" desc'));
        $this->assertStringNotContainsString('sender', $bounds, 'a non-indexed column in the bounds query costs one primary-key read per row of the day');
        $this->assertStringContainsString('"sender" = ?', $page);
        $this->assertSame(['send'], array_column($rows, 'kind'));
    }

    public function test_S_366_G8b_the_cbb_lookback_names_the_customer_index_and_still_reads_without_it(): void
    {
        $this->said('7001', 600);
        $this->said('7002', 600);
        $this->other('7001', 3 * 86400, 'chatbot_builder');

        $sql = $this->statements(fn () => $this->assertSame(1, $this->health()['new_customers']));
        $this->assertTrue(collect($sql)->contains(fn ($s) => str_contains($s, 'indexed by chatbot_replies_page_id_psid_sent_at_index') && str_contains($s, '"kind" = ?')));

        DB::statement('DROP INDEX chatbot_replies_page_id_psid_sent_at_index');
        Cache::flush();
        Cache::put('chat-echoes:page:1001', now()->getTimestamp(), 86400);
        $this->assertSame(1, $this->health()['new_customers'], 'without the index the same customers are new');
    }

    public function test_S_366_G2b_the_ai_marker_reads_the_newest_bot_id_by_order_not_max(): void
    {
        $bot = $this->bot('7001', 100, 'forbeast');
        $this->other('7001', 50, 'person');
        $fields = new \App\Services\Chatbot\CustomerFields(1001, 7001);
        $run = new \App\Services\Chatbot\FlowRun(1, [], 'Page Uno', '1001', [], $fields, 1, 'Hi', 'Ana', '2026-12-09 20:00');

        $sql = $this->statements(fn () => $run->forgetAi());

        $marker = collect($sql)->filter(fn ($s) => str_contains($s, 'from "chatbot_replies"'))->values();
        $this->assertCount(1, $marker);
        $this->assertMatchesRegularExpression('/"sender" = \?.*order by "id" desc limit 1/', $marker[0]);
        $this->assertSame($bot, json_decode((string) $fields->get(\App\Services\Chatbot\CustomerFields::AI_SINCE), true)['reply']);
    }

    public function test_S_366_G4_our_reply_answers_at_echoed_at_else_confirmed_at_else_sent_at(): void
    {
        $this->bot('7001', 300, 'forbeast', 290, 295);
        $this->bot('7002', 300, 'botcake', null, 280);
        $this->bot('7003', 300, 'botcake');
        $this->bot('7004', 300, 'forbeast', null, 295);

        $at = ChatEchoes::answers(['1001'], now()->subHour())->mapWithKeys(fn ($a) => [$a["psid"] => now()->getTimestamp() - $a["at"]])->sortKeys()->all();

        $this->assertSame(['7001' => 290, '7002' => 280, '7003' => 300], $at, 'a gateway reply with no echo is not an answer');
    }

    public function test_S_366_G7_on_the_switch_day_old_and_new_answers_both_show_once(): void
    {
        // The same Botcake reply: an old echo row (stored before the switch) and its reply row, within 120 s.
        $this->oldEcho('7001', 600, 'botcake', '1677640142485993');
        $this->bot('7001', 650, 'botcake', null, 650);
        // Different answers: an old echo for one customer, a new person row for another, and a later Botcake reply.
        $this->oldEcho('7002', 500, 'person', '263902037430900');
        $this->other('7003', 400, 'person');
        $this->bot('7001', 100, 'botcake', null, 100);

        $answers = ChatEchoes::answers(['1001'], now()->subHour());

        $this->assertSame(['7001' => 2, '7002' => 1, '7003' => 1], $answers->countBy('psid')->sortKeys()->all());
        $this->assertSame([600, 100], $answers->where('psid', '7001')->map(fn ($a) => now()->getTimestamp() - $a['at'])->values()->all(), 'the old row is kept');
    }

    public function test_S_366_G9_counts_grouped_by_kind_never_add_echo_rows_to_the_sends(): void
    {
        $this->bot('7001', 100, 'botcake', null, 100);
        $this->other('7001', 90, 'person');
        $this->other('7002', 80, 'chatbot_builder');

        $m = new \ReflectionMethod(\App\Services\Chatbot\BotHealth::class, 'replies');
        $days = $m->invoke(app(\App\Services\Chatbot\BotHealth::class), now()->startOfDay()->toDateTimeString(), now()->endOfDay()->toDateTimeString(), null);

        $this->assertSame([1, 0], [$days['2026-12-09']['sent'], $days['2026-12-09']['failed']]);
    }

    public function test_S_366_G4b_answers_are_in_time_then_id_order_with_old_rows_first_in_a_second_and_exact_unix_times(): void
    {
        $late = $this->bot('7002', 100, 'botcake', null, 100);
        $early = $this->bot('7001', 100, 'botcake', null, 100);
        $this->oldEcho('7003', 100, 'person', '263902037430900');
        $this->oldEcho('7004', 100, 'chatbot_builder', '1234');
        $this->other('7005', 200, 'person');

        $answers = ChatEchoes::answers(['1001'], now()->subHour());

        $this->assertSame(['7005', '7003', '7004', '7002', '7001'], $answers->pluck('psid')->all(), 'time, then old rows (id 0) in their stored order, then reply id');
        $this->assertSame([now()->subSeconds(200)->getTimestamp(), now()->subSeconds(100)->getTimestamp()], $answers->pluck('at')->unique()->values()->all());
        $this->assertSame(['page', 'psid', 'at', 'app', 'sender', 'label'], array_keys($answers->first()));
        $this->assertTrue($late < $early);
    }
}
